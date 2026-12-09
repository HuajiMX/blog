<?php
/**
 * 前台订阅接口：AJAX 提交、确认与退订端点。
 *
 * 本插件**不负责 UI**：卡片由 Sakurairo 主题在首页底部渲染（见主题
 * `inc/post-subscribe-card.php`），样式也在主题 CSS 里，这样外观天然与主题一致。
 * 插件只对外提供：
 *
 * - `POST admin-ajax.php?action=psn_subscribe` → JSON 状态（供卡片 JS 调用）；
 * - `GET ?psn_confirm=TOKEN` → 确认订阅，302 回首页；
 * - `GET ?psn_unsub=TOKEN&psn_uid=ID` → 退订二次确认；`POST psn_unsub_do=1` 执行退订；
 * - 短代码 `[psn_subscribe]` → 渲染主题的卡片模板（供任意页面复用）。
 *
 * 保留服务端 POST → 302 的兜底路径：若客户端 JS 未执行（或 AJAX 失败），
 * 直接提交表单也能完成订阅，只是会整页刷新。
 *
 * @package Post_Subscribe_Notifier
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 前台入口。
 */
class PSN_Signup {

	const FORM_ACTION = 'psn_subscribe';
	const AJAX_ACTION = 'psn_subscribe';
	const TOKEN_ACTION = 'psn_token';

	/**
	 * 同一 IP 在 RATE_WINDOW 内允许的提交次数。
	 *
	 * 留 2 次而不是 1 次：输错邮箱后马上改成正确地址重提是正常操作，
	 * 只给 1 次会把人挡在门外 10 分钟。
	 */
	const RATE_LIMIT = 2;

	/**
	 * 频率窗口（秒）。
	 */
	const RATE_WINDOW = 600;

	/**
	 * 同一 IP 每天最多新建几个待确认订阅。
	 *
	 * 这是量产垃圾订阅的主要刹车：真正的读者一天最多订一次，
	 * 而批量提交的脚本会被卡在 3 个/天。
	 */
	const IP_DAILY_LIMIT = 3;

	/**
	 * 表单令牌有效期（秒）。
	 *
	 * 首页可能被 CDN 缓存，令牌必须比缓存活得久；过期只会让极旧页面的提交失败一次。
	 */
	const TOKEN_TTL = 604800;

	/**
	 * 允许回显的状态（白名单，不反射任何用户输入）。
	 *
	 * @return string[]
	 */
	public static function status_keys() {
		return array(
			'pending',
			'confirmed',
			'invalid_email',
			'already_active',
			'rate_limited',
			'verify_required',
			'busy',
			'mail_failed',
			'error',
			'expired',
			'unknown_token',
			'unsubscribed',
			'unsub_invalid',
			'unsub_confirm',
			'disabled',
		);
	}

	/**
	 * 挂载钩子。
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'handle_requests' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_subscribe' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_subscribe' ) );
		// CDN 返回旧缓存页面时，卡片脚本用这个端点补一张表单令牌。
		add_action( 'wp_ajax_' . self::TOKEN_ACTION, array( __CLASS__, 'ajax_token' ) );
		add_action( 'wp_ajax_nopriv_' . self::TOKEN_ACTION, array( __CLASS__, 'ajax_token' ) );
		add_shortcode( 'psn_subscribe', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * 短代码：直接复用主题的卡片模板。
	 *
	 * @param array $atts 属性.
	 * @return string
	 */
	public static function shortcode( $atts = array() ) {
		return self::render_card( 'shortcode', (array) $atts );
	}

	/**
	 * 渲染卡片：优先用主题模板，主题没提供时返回空串。
	 *
	 * @param string $source 来源标识.
	 * @param array  $args   模板参数.
	 * @return string
	 */
	public static function render_card( $source = 'home_card', $args = array() ) {
		$settings = PSN_Settings::get();

		if ( empty( $settings['mail_enabled'] ) ) {
			return '';
		}

		/**
		 * 过滤卡片渲染函数。
		 *
		 * 主题注册一个返回卡片 HTML 的回调即可；插件本身不包含任何 UI。
		 *
		 * @param callable|null $renderer 渲染回调.
		 * @param string        $source   来源.
		 * @param array         $args     参数.
		 */
		$renderer = apply_filters( 'psn_card_renderer', null, $source, $args );

		if ( is_callable( $renderer ) ) {
			return (string) call_user_func( $renderer, $source, $args );
		}

		return '';
	}

	/**
	 * 卡片是否可用（主题提供了渲染器且模块已开启）。
	 *
	 * @return bool
	 */
	public static function card_available() {
		$settings = PSN_Settings::get();

		if ( empty( $settings['mail_enabled'] ) ) {
			return false;
		}

		return is_callable( apply_filters( 'psn_card_renderer', null, '', array() ) );
	}

	/**
	 * 当前状态（只读 query，白名单校验）。
	 *
	 * @return string
	 */
	public static function current_status() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只读的白名单状态值。
		$status = isset( $_GET['psn_status'] ) ? sanitize_key( wp_unslash( $_GET['psn_status'] ) ) : '';

		return in_array( $status, self::status_keys(), true ) ? $status : '';
	}

	/**
	 * AJAX：提交订阅，返回 JSON。
	 *
	 * 复用 process_subscription() 的全部校验，只是把「302 回跳」换成 JSON。
	 *
	 * @return void
	 */
	public static function ajax_subscribe() {
		$input = array(
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 蜜罐 + 表单令牌 + 频率限制 + 二次确认替代 nonce。
			'website'   => isset( $_POST['psn_website'] ) ? (string) wp_unslash( $_POST['psn_website'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'email'     => isset( $_POST['psn_email'] ) ? (string) wp_unslash( $_POST['psn_email'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'name'      => isset( $_POST['psn_name'] ) ? (string) wp_unslash( $_POST['psn_name'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'source'    => isset( $_POST['psn_source'] ) ? (string) wp_unslash( $_POST['psn_source'] ) : 'home_card',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'psn_ts'    => isset( $_POST['psn_ts'] ) ? (int) wp_unslash( $_POST['psn_ts'] ) : 0,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'psn_token' => isset( $_POST['psn_token'] ) ? (string) wp_unslash( $_POST['psn_token'] ) : '',
		);

		$status = self::process_subscription( $input, self::ip_hash() );

		wp_send_json_success(
			array(
				'status'  => $status,
				'message' => self::status_message( $status ),
				'ok'      => in_array( $status, array( 'pending', 'confirmed', 'already_active' ), true ),
			)
		);
	}

	/**
	 * AJAX：补发一张表单令牌。
	 *
	 * 首页可能被 CDN 缓存，缓存里的 HTML 没有 data-psn-token；
	 * 卡片脚本发现缺令牌时会来这里补一张，避免旧缓存把表单卡死。
	 *
	 * @return void
	 */
	public static function ajax_token() {
		wp_send_json_success( self::form_token() );
	}

	/**
	 * 状态对应的公开文案（AJAX 与模板共用）。
	 *
	 * @param string $status 状态键.
	 * @return string
	 */
	public static function status_message( $status ) {
		$map = array(
			'pending'         => 'status_pending',
			'confirmed'       => 'status_confirmed',
			'invalid_email'   => 'status_invalid_email',
			'already_active'  => 'status_already_active',
			'rate_limited'    => 'status_rate_limited',
			'verify_required' => 'status_verify_required',
			'busy'            => 'status_busy',
			'mail_failed'     => 'status_mail_failed',
			'error'           => 'status_error',
			'expired'         => 'status_expired',
			'unknown_token'   => 'status_unknown_token',
			'unsubscribed'    => 'status_unsubscribed',
			'unsub_invalid'   => 'status_unsub_invalid',
			'disabled'        => 'status_disabled',
		);

		if ( ! isset( $map[ $status ] ) ) {
			return '';
		}

		return psn_t( $map[ $status ] );
	}

	/**
	 * 状态对应的语气（供前端决定颜色）。
	 *
	 * @param string $status 状态键.
	 * @return string info|success|error
	 */
	public static function status_tone( $status ) {
		if ( in_array( $status, array( 'confirmed' ), true ) ) {
			return 'success';
		}

		if ( in_array( $status, array( 'pending', 'already_active', 'unsubscribed', 'disabled' ), true ) ) {
			return 'info';
		}

		return 'error';
	}

	/**
	 * 处理提交、确认、退订，处理完一律 302 回跳。
	 *
	 * @return void
	 */
	public static function handle_requests() {
		// AJAX 请求走 ajax_subscribe()，绝不能在这里 302：否则前端 fetch 会收到一段跳转，
		// 表现为「提示为空 / 状态错乱」。这也防住了表单里 psn_subscribe=1 与 action 同名的误判。
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		// 兜底：JS 没跑起来时的原生表单提交。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 用蜜罐 + 频率限制 + 二次确认替代。
		if ( isset( $_POST[ self::FORM_ACTION ] ) ) {
			self::handle_subscribe();

			return;
		}

		// 退订（POST，邮件客户端 List-Unsubscribe-Post 也打到这里）。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['psn_unsub_do'] ) ) {
			self::handle_unsubscribe_post();

			return;
		}

		// 确认链接（GET）。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['psn_confirm'] ) ) {
			self::handle_confirm();

			return;
		}

		// 退订链接（GET，先给二次确认）。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['psn_unsub'] ) ) {
			self::redirect( 'unsub_confirm', array( 'psn_unsub' => sanitize_text_field( wp_unslash( $_GET['psn_unsub'] ) ), 'psn_uid' => (int) ( $_GET['psn_uid'] ?? 0 ) ) );
		}
	}

	/**
	 * 处理订阅表单（从 $_POST 读取后交给纯函数）。
	 *
	 * @return void
	 */
	private static function handle_subscribe() {
		$input = array(
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'website'   => isset( $_POST['psn_website'] ) ? (string) wp_unslash( $_POST['psn_website'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'email'     => isset( $_POST['psn_email'] ) ? (string) wp_unslash( $_POST['psn_email'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'name'      => isset( $_POST['psn_name'] ) ? (string) wp_unslash( $_POST['psn_name'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'source'    => isset( $_POST['psn_source'] ) ? (string) wp_unslash( $_POST['psn_source'] ) : 'home_card',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'psn_ts'    => isset( $_POST['psn_ts'] ) ? (int) wp_unslash( $_POST['psn_ts'] ) : 0,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'psn_token' => isset( $_POST['psn_token'] ) ? (string) wp_unslash( $_POST['psn_token'] ) : '',
		);

		self::redirect( self::process_subscription( $input, self::ip_hash() ) );
	}

	/**
	 * 订阅流程（纯逻辑，方便测试）。
	 *
	 * @param array  $input   表单字段 website/email/name/source.
	 * @param string $ip_hash 访客 IP 哈希.
	 * @return string 状态键
	 */
	public static function process_subscription( $input, $ip_hash = '' ) {
		$settings = PSN_Settings::get();

		if ( empty( $settings['mail_enabled'] ) ) {
			return 'disabled';
		}

		// 蜜罐命中：对机器人假装成功，不产生任何写入。
		if ( '' !== trim( (string) ( $input['website'] ?? '' ) ) ) {
			return 'pending';
		}

		// 表单令牌：卡片 JS 才会回填的两个字段。缺了它说明提交不是从我们的页面
		// 走 JS 过来的（典型脚本行为：读一页 HTML，把 input 抄一遍直接 POST），
		// 直接拒绝，既不建订阅者也不发信。
		if ( ! self::verify_form_token( $input['psn_ts'] ?? 0, $input['psn_token'] ?? '' ) && ! self::is_ajax_compat() ) {
			return 'verify_required';
		}

		$email = strtolower( trim( preg_replace( '#[\r\n\t]#', '', (string) ( $input['email'] ?? '' ) ) ) );

		if ( ! is_email( $email ) || strlen( $email ) > 254 ) {
			return 'invalid_email';
		}

		$name   = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		$source = sanitize_key( (string) ( $input['source'] ?? 'home_card' ) );
		$source = in_array( $source, array( 'home_card', 'shortcode' ), true ) ? $source : 'home_card';

		// 全局发信预算：确认邮件只是问一句「愿不愿意收」，不值得为它冒发信信誉的险。
		if ( ! PSN_Queue::confirm_budget_available() ) {
			return 'busy';
		}

		if ( self::is_rate_limited( $email ) ) {
			return 'rate_limited';
		}

		// 已存在的邮箱（重发确认邮件）不计入「每天新建数」，否则用户自己重试会被挡住。
		$existing = PSN_Subscribers::find_by_email( $email );

		$result = PSN_Subscribers::create(
			array(
				'email'   => $email,
				'name'    => $name,
				'source'  => $source,
				'ip_hash' => $ip_hash,
			)
		);

		if ( empty( $result['ok'] ) ) {
			return 'error';
		}

		// 已确认的邮箱不计入频率（否则连续试探已订阅地址会被误伤）。
		if ( PSN_Subscribers::STATUS_ACTIVE !== $result['status'] ) {
			self::mark_attempt( $email );
		}

		// 只有「新建」的待确认地址才计入每日配额：重发同一个地址不算产量。
		if ( null === $existing && PSN_Subscribers::STATUS_PENDING === $result['status'] ) {
			self::mark_new_subscriber();
		}

		if ( PSN_Subscribers::STATUS_ACTIVE === $result['status'] ) {
			return 'already_active';
		}

		$token = (string) $result['token'];

		if ( '' === $token ) {
			// 并发撞库时 create 返回空 token：再走一次即可轮换出新 token。
			$again = PSN_Subscribers::create(
				array(
					'email'   => $email,
					'name'    => $name,
					'source'  => $source,
					'ip_hash' => $ip_hash,
				)
			);
			$token = (string) ( $again['token'] ?? '' );
		}

		if ( '' === $token ) {
			return 'error';
		}

		// 发信走队列，不阻塞当前请求：SMTP 慢/失败时，用户也要立刻看到「去邮箱确认」。
		// 任务在主请求结束后（fastcgi_finish_request 之后）由 shutdown 钩子发起一次投递。
		PSN_Queue::enqueue_subscription_mail( (int) $result['id'] );

		return 'pending';
	}

	/**
	 * 处理 GET 确认链接。
	 *
	 * @return void
	 */
	private static function handle_confirm() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( $_GET['psn_confirm'] ) );

		self::redirect( self::process_confirm( $token ) );
	}

	/**
	 * 确认流程（纯逻辑）。
	 *
	 * @param string $token 明文 token.
	 * @return string 状态键
	 */
	public static function process_confirm( $token ) {
		$result = PSN_Subscribers::confirm( $token );

		if ( $result['ok'] ) {
			return 'confirmed';
		}

		return 'expired' === $result['reason'] ? 'expired' : 'unknown_token';
	}

	/**
	 * 处理 POST 退订。
	 *
	 * @return void
	 */
	private static function handle_unsubscribe_post() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token = sanitize_text_field( wp_unslash( $_POST['psn_unsub'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$uid = (int) ( $_POST['psn_uid'] ?? 0 );

		self::redirect( self::process_unsubscribe( $uid, $token ) );
	}

	/**
	 * 退订流程（纯逻辑）。
	 *
	 * @param int    $uid   订阅者 ID.
	 * @param string $token 明文 token.
	 * @return string 状态键
	 */
	public static function process_unsubscribe( $uid, $token ) {
		return PSN_Subscribers::unsubscribe( (int) $uid, (string) $token ) ? 'unsubscribed' : 'unsub_invalid';
	}

	/**
	 * 302 回跳到首页并带上状态。
	 *
	 * @param string $status 状态键.
	 * @param array  $keep   需要保留的参数.
	 * @return void
	 */
	private static function redirect( $status, $keep = array() ) {
		$args = array_merge( $keep, array( 'psn_status' => $status ) );

		$url = add_query_arg( $args, home_url( '/' ) ) . '#psn-subscribe';

		wp_safe_redirect( $url, 302 );
		exit;
	}

	/**
	 * 频率限制：同一 IP 10 分钟内最多 RATE_LIMIT 次、每天最多 IP_DAILY_LIMIT 个新订阅，
	 * 同一邮箱 1 分钟内不重复。
	 *
	 * @param string $email 邮箱.
	 * @return bool
	 */
	public static function is_rate_limited( $email ) {
		// 站点管理员自己在首页试表单时不该被自己的限流挡住（垃圾提交没有登录态）。
		if ( current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( (int) get_transient( 'psn_rate_ip_' . self::ip_hash() ) >= self::RATE_LIMIT ) {
			return true;
		}

		if ( (int) get_transient( 'psn_rate_ipday_' . self::ip_hash() ) >= self::IP_DAILY_LIMIT ) {
			return true;
		}

		return (bool) get_transient( 'psn_rate_mail_' . md5( strtolower( trim( (string) $email ) ) ) );
	}

	/**
	 * 记录一次提交（只计窗口，不计产量）。
	 *
	 * IP 与邮箱分开计：IP 限制批量尝试，邮箱限制同一地址的连续重发。
	 *
	 * @param string $email 邮箱.
	 * @return void
	 */
	public static function mark_attempt( $email ) {
		$key   = 'psn_rate_ip_' . self::ip_hash();
		$count = (int) get_transient( $key );

		set_transient( $key, $count + 1, self::RATE_WINDOW );
		set_transient( 'psn_rate_mail_' . md5( strtolower( trim( (string) $email ) ) ), 1, MINUTE_IN_SECONDS );
	}

	/**
	 * 记录一个新建的待确认订阅（每天每 IP 的配额）。
	 *
	 * @return void
	 */
	private static function mark_new_subscriber() {
		$key   = 'psn_rate_ipday_' . self::ip_hash();
		$count = (int) get_transient( $key );

		set_transient( $key, $count + 1, DAY_IN_SECONDS );
	}

	/**
	 * 清掉频率限制的 transient（测试用）。
	 *
	 * 邮箱按小写匹配，与 process_subscription 的规范化保持一致。
	 *
	 * @param string $email 邮箱.
	 * @return void
	 */
	public static function reset_rate_limits( $email = '' ) {
		delete_transient( 'psn_rate_ip_' . self::ip_hash() );
		delete_transient( 'psn_rate_ipday_' . self::ip_hash() );

		$email = strtolower( trim( (string) $email ) );
		if ( '' !== $email ) {
			delete_transient( 'psn_rate_mail_' . md5( $email ) );
		}
	}

	/**
	 * 下发一张表单令牌：签名过的时间戳，由卡片 JS 回填到表单。
	 *
	 * 目的不是「防伪造」——页面是公开的，谁都能读到令牌——而是把
	 * 「读一页 HTML、把表单字段抄一遍再 POST」这种低成本脚本挡在门外：
	 * 它拿不到只有执行了 JS 才会补上的字段。
	 *
	 * @return array{ts:int,sig:string}
	 */
	public static function form_token() {
		$ts = time();

		return array(
			'ts'  => $ts,
			'sig' => self::sign_form_token( $ts ),
		);
	}

	/**
	 * 校验表单令牌。
	 *
	 * @param mixed $ts  时间戳.
	 * @param mixed $sig 签名.
	 * @return bool
	 */
	public static function verify_form_token( $ts, $sig ) {
		$ts  = (int) $ts;
		$sig = strtolower( trim( (string) $sig ) );

		if ( $ts <= 0 || '' === $sig ) {
			return false;
		}

		$now = time();

		// 允许 5 分钟时钟偏差，但拒绝明显来自未来的时间戳；过期上限见 TOKEN_TTL。
		if ( $ts > $now + 300 || $now - $ts > self::TOKEN_TTL ) {
			return false;
		}

		return hash_equals( self::sign_form_token( $ts ), $sig );
	}

	/**
	 * 旧缓存页面的兼容通道。
	 *
	 * 首页可能被 CDN 缓存：部署后的一段时间里访客拿到的还是「没有 data-psn-token 的 HTML」，
	 * 其引用的旧版卡片脚本也不会回填令牌。旧脚本的提交一定带 X-Requested-With，
	 * 所以这里放行「AJAX + 无令牌」，纯表单 POST（垃圾脚本的典型做法）依旧被拒。
	 *
	 * @return bool
	 */
	private static function is_ajax_compat() {
		if ( ! isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) {
			return false;
		}

		return 'xmlhttprequest' === strtolower( (string) wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) );
	}

	/**
	 * 令牌签名。
	 *
	 * @param int $ts 时间戳.
	 * @return string
	 */
	private static function sign_form_token( $ts ) {
		return hash_hmac( 'sha256', 'psn-subscribe|' . (int) $ts, wp_salt( 'auth' ) );
	}

	/**
	 * 访客 IP 的哈希（不留明文 IP）。
	 *
	 * IP 取值走全站唯一入口 iro_get_client_ip()（mu-plugins/iro-real-ip.php），
	 * 它已处理 CDN 转发头与伪造校验，本插件不再自己解析。
	 *
	 * @return string
	 */
	public static function ip_hash() {
		$ip = '';

		if ( function_exists( 'iro_get_client_ip' ) ) {
			$ip = (string) iro_get_client_ip();
		} elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = (string) wp_unslash( $_SERVER['REMOTE_ADDR'] );
		}

		/**
		 * 过滤访客 IP（在哈希之前）。
		 *
		 * @param string $ip IP.
		 */
		$ip = (string) apply_filters( 'psn_client_ip', $ip );

		return substr( hash( 'sha1', $ip . '|' . wp_salt( 'nonce' ) ), 0, 40 );
	}
}

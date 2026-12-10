<?php
/**
 * کلاس پنل تنظیمات پیشخوان وردپرس
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gharoon_Admin {

	/**
	 * @var Gharoon_API
	 */
	private $api;

	/**
	 * سازنده کلاس
	 *
	 * @param Gharoon_API $api نمونه کلاس API
	 */
	public function __construct( Gharoon_API $api ) {
		$this->api = $api;

		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'update_option_' . GHAROON_OPTION_NAME, array( $this, 'clear_cache_on_save' ), 10, 2 );
		add_action( 'admin_post_gharoon_refresh_prices', array( $this, 'handle_force_refresh' ) );
	}

	/**
	 * افزودن صفحه تنظیمات به منوی اصلی پیشخوان وردپرس همراه با آیکون اختصاصی
	 */
	public function add_settings_page() {
		add_menu_page(
			'تنظیمات قارون (GHAROON)',
			'قارون',
			'manage_options',
			'gharoon-settings',
			array( $this, 'render_settings_page' ),
			GHAROON_PLUGIN_URL . 'assets/images/gharoon-logo.jpg',
			58
		);
	}

	/**
	 * بارگذاری استایل آیکون منوی قارون و فونت صفحه تنظیمات
	 *
	 * @param string $hook_suffix پسوند صفحه پیشخوان
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		wp_register_style( 'gharoon-admin-menu', false, array(), GHAROON_VERSION );
		wp_enqueue_style( 'gharoon-admin-menu' );
		wp_add_inline_style(
			'gharoon-admin-menu',
			'#adminmenu .toplevel_page_gharoon-settings .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;border-radius:4px;object-fit:cover;opacity:1;}'
		);

		if ( 'toplevel_page_gharoon-settings' !== $hook_suffix ) {
			return;
		}
		wp_add_inline_style(
			'gharoon-admin-menu',
			'.toplevel_page_gharoon-settings .wrap, .toplevel_page_gharoon-settings .wrap * { font-family: "Vazirmatn", Vazir, Tahoma, sans-serif; } .toplevel_page_gharoon-settings code { font-family: monospace !important; }'
		);
	}

	/**
	 * ثبت تنظیمات در Settings API
	 */
	public function register_settings() {
		register_setting(
			'gharoon_settings_group',
			GHAROON_OPTION_NAME,
			array(
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);
	}

	/**
	 * پاک‌سازی و اعتبارسنجی ورودی‌های فرم تنظیمات
	 *
	 * @param array $input مقادیر ارسالی فرم
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$defaults = gharoon_get_default_settings();
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$clean = array();

		$get_str = static function ( $key, $default = '' ) use ( $input ) {
			return ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) ? (string) $input[ $key ] : $default;
		};

		$get_float = static function ( $key, $default = 0.0 ) use ( $input ) {
			return ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) ? floatval( $input[ $key ] ) : floatval( $default );
		};

		$get_absint = static function ( $key, $default = 0 ) use ( $input ) {
			return ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) ? absint( $input[ $key ] ) : absint( $default );
		};

		$clean['enabled']        = ! empty( $input['enabled'] ) ? 1 : 0;
		$clean['show_gold_18k']  = ! empty( $input['show_gold_18k'] ) ? 1 : 0;
		$clean['show_coin']      = ! empty( $input['show_coin'] ) ? 1 : 0;
		$clean['show_silver']    = ! empty( $input['show_silver'] ) ? 1 : 0;
		$clean['show_usd']       = ! empty( $input['show_usd'] ) ? 1 : 0;
		$clean['show_btc']       = ! empty( $input['show_btc'] ) ? 1 : 0;
		$clean['show_change']    = ! empty( $input['show_change'] ) ? 1 : 0;
		$clean['show_sparkline'] = ! empty( $input['show_sparkline'] ) ? 1 : 0;
		$clean['persian_digits'] = ! empty( $input['persian_digits'] ) ? 1 : 0;
		$clean['auto_usd_rate']  = ! empty( $input['auto_usd_rate'] ) ? 1 : 0;

		$position          = $get_str( 'position', $defaults['position'] );
		$clean['position'] = in_array( $position, array( 'top', 'bottom' ), true ) ? $position : $defaults['position'];

		$currency          = $get_str( 'currency', $defaults['currency'] );
		$clean['currency'] = in_array( $currency, array( 'toman', 'rial' ), true ) ? $currency : $defaults['currency'];

		$theme          = $get_str( 'theme', $defaults['theme'] );
		$clean['theme'] = in_array( $theme, array( 'dark', 'light' ), true ) ? $theme : $defaults['theme'];

		$source_mode          = $get_str( 'source_mode', $defaults['source_mode'] );
		$clean['source_mode'] = in_array( $source_mode, array( 'tgju', 'international', 'custom_api', 'manual' ), true )
			? $source_mode
			: $defaults['source_mode'];

		$clean['usd_to_toman'] = max( 1.0, $get_float( 'usd_to_toman', $defaults['usd_to_toman'] ) );
		$validated_url         = Gharoon_API::validate_custom_api_url( $get_str( 'custom_api_url', '' ) );
		$clean['custom_api_url'] = is_wp_error( $validated_url ) ? '' : $validated_url;

		$existing = gharoon_get_settings();
		if ( ! empty( $input['clear_custom_api_key'] ) ) {
			$clean['custom_api_key'] = '';
		} else {
			$new_api_key             = sanitize_text_field( $get_str( 'custom_api_key', '' ) );
			$clean['custom_api_key'] = '' !== $new_api_key ? $new_api_key : (string) ( $existing['custom_api_key'] ?? '' );
		}

		$header_raw   = sanitize_text_field( trim( $get_str( 'custom_api_header', $defaults['custom_api_header'] ) ) );
		$header_clean = preg_replace( '/[^A-Za-z0-9-]/', '', $header_raw );
		$forbidden    = array( 'host', 'content-length', 'transfer-encoding', 'connection', 'cookie' );
		if ( '' === $header_clean || in_array( strtolower( $header_clean ), $forbidden, true ) ) {
			$header_clean = $defaults['custom_api_header'];
		}
		$clean['custom_api_header'] = $header_clean;

		$clean['path_gold_18k'] = sanitize_text_field( $get_str( 'path_gold_18k', $defaults['path_gold_18k'] ) );
		$clean['path_coin']     = sanitize_text_field( $get_str( 'path_coin', $defaults['path_coin'] ) );
		$clean['path_silver']   = sanitize_text_field( $get_str( 'path_silver', $defaults['path_silver'] ) );
		$clean['path_usd']      = sanitize_text_field( $get_str( 'path_usd', $defaults['path_usd'] ) );
		$clean['path_btc']      = sanitize_text_field( $get_str( 'path_btc', $defaults['path_btc'] ) );

		$clean['manual_gold_18k'] = max( 0.0, $get_float( 'manual_gold_18k', $defaults['manual_gold_18k'] ) );
		$clean['manual_coin']     = max( 0.0, $get_float( 'manual_coin', $defaults['manual_coin'] ) );
		$clean['manual_silver']   = max( 0.0, $get_float( 'manual_silver', $defaults['manual_silver'] ) );
		$clean['manual_usd']      = max( 0.0, $get_float( 'manual_usd', $defaults['manual_usd'] ) );
		$clean['manual_btc']      = max( 0.0, $get_float( 'manual_btc', $defaults['manual_btc'] ) );

		$clean['cache_minutes']    = max( 1, $get_absint( 'cache_minutes', $defaults['cache_minutes'] ) );
		$refresh_raw               = $get_absint( 'auto_refresh_sec', $defaults['auto_refresh_sec'] );
		$clean['auto_refresh_sec'] = $refresh_raw > 0 ? max( 15, $refresh_raw ) : 0;

		return $clean;
	}

	/**
	 * پاک کردن کش هنگام ذخیره تنظیمات (و پاک‌سازی تاریخچه در صورت تغییر منبع قیمت)
	 *
	 * @param mixed $old_value تنظیمات قبلی
	 * @param mixed $new_value تنظیمات جدید
	 */
	public function clear_cache_on_save( $old_value = array(), $new_value = array() ) {
		delete_transient( GHAROON_CACHE_KEY );
		delete_transient( Gharoon_API::FETCH_LOCK_KEY );

		$old_source = is_array( $old_value ) && isset( $old_value['source_mode'] ) ? $old_value['source_mode'] : '';
		$new_source = is_array( $new_value ) && isset( $new_value['source_mode'] ) ? $new_value['source_mode'] : '';

		if ( $old_source !== $new_source ) {
			delete_option( Gharoon_API::LAST_KNOWN_OPTION );
			delete_option( Gharoon_API::HISTORY_OPTION );
		}

		// بازنشانی زمان‌بندی WP-Cron با تنظیمات جدید
		wp_clear_scheduled_hook( Gharoon_API::CRON_HOOK );
		if ( 'manual' !== $new_source ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'gharoon_interval', Gharoon_API::CRON_HOOK );
		}
	}

	/**
	 * هندلر دکمه بروزرسانی فوری قیمت‌ها
	 */
	public function handle_force_refresh() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		check_admin_referer( 'gharoon_refresh_nonce' );

		delete_transient( GHAROON_CACHE_KEY );
		$this->api->get_prices( true );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => 'gharoon-settings',
					'refreshed' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * رندر صفحه تنظیمات در پیشخوان
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings    = gharoon_get_settings();
		$prices      = $this->api->get_prices();
		$status_meta = Gharoon_API::get_status_meta( $prices['status'] ?? 'unavailable' );
		$refresh_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=gharoon_refresh_prices' ),
			'gharoon_refresh_nonce'
		);
		?>
		<div class="wrap" dir="rtl">
			<h1 style="display:flex; align-items:center; gap:12px;">
				<img src="<?php echo esc_url( GHAROON_PLUGIN_URL . 'assets/images/gharoon-plugin-icon.jpg' ); ?>" alt="آیکون افزونه قارون (GHAROON)" width="48" height="48" style="border-radius:12px; object-fit:cover; box-shadow:0 2px 8px rgba(0,0,0,0.2);" />
				<span>تنظیمات پلاگین قارون (GHAROON)</span>
			</h1>

			<?php if ( isset( $_GET['refreshed'] ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>قیمت‌ها با موفقیت از منبع بروزرسانی شدند.</p>
				</div>
			<?php endif; ?>

			<!-- باکس وضعیت فعلی قیمت‌ها -->
			<div class="card" style="max-width: 900px; margin-top: 15px; padding: 15px 20px;">
				<h2 style="margin-top:0;">پیش‌نمایش قیمت‌های فعلی</h2>
				<p>
					<strong>طلای ۱۸ عیار:</strong> <?php echo esc_html( Gharoon_API::format_price( $prices['gold_18k'], $settings ) . ' ' . $prices['unit_label'] ); ?> |
					<strong>سکه:</strong> <?php echo esc_html( Gharoon_API::format_price( $prices['coin'], $settings ) . ' ' . $prices['unit_label'] ); ?> |
					<strong>نقره:</strong> <?php echo esc_html( Gharoon_API::format_price( $prices['silver'], $settings ) . ' ' . $prices['unit_label'] ); ?> |
					<strong>دلار:</strong> <?php echo esc_html( Gharoon_API::format_price( $prices['usd'] ?? 0, $settings ) . ' ' . $prices['unit_label'] ); ?> |
					<strong>بیت‌کوین:</strong> <?php echo esc_html( Gharoon_API::format_price( $prices['btc'] ?? 0, $settings ) . ' ' . $prices['unit_label'] ); ?>
				</p>
				<?php if ( ! empty( $prices['xau_usd'] ) ) : ?>
					<p style="color:#555; font-size:12px;">
						انس جهانی طلا: <strong>$<?php echo esc_html( $prices['xau_usd'] ); ?></strong> |
						انس جهانی نقره: <strong>$<?php echo esc_html( $prices['xag_usd'] ); ?></strong> |
						نرخ دلار مبنا: <strong><?php echo esc_html( number_format( $prices['usd_rate'] ) ); ?> تومان</strong>
						(<?php echo ( 'nobitex' === ( $prices['usd_rate_source'] ?? '' ) ) ? 'خودکار از نوبیتکس' : 'نرخ دستی پنل'; ?>)
					</p>
				<?php endif; ?>
				<p style="color:#666;">
					وضعیت منبع:
					<strong><?php echo esc_html( $status_meta['label'] ); ?></strong>
					<span style="font-size:12px;">(<?php echo esc_html( $status_meta['title'] ); ?>)</span>
					|
					آخرین بروزرسانی: <?php echo esc_html( Gharoon_API::format_jalali( $prices['updated_at'], true, ! empty( $settings['persian_digits'] ) ) ); ?>
					<?php if ( ! empty( $prices['is_fallback'] ) ) : ?>
						<?php $fallback_msg = ! empty( $prices['error'] ) ? $prices['error'] : ( $prices['warning'] ?? '' ); ?>
						<?php if ( '' !== $fallback_msg ) : ?>
							<span style="color:#d63638;"> (خطا در اتصال به منبع: <?php echo esc_html( $fallback_msg ); ?>)</span>
						<?php endif; ?>
					<?php endif; ?>
				</p>
				<p>
					<a href="<?php echo esc_url( $refresh_url ); ?>" class="button button-secondary">بروزرسانی فوری قیمت‌ها</a>
				</p>
			</div>

			<form method="post" action="options.php" style="max-width: 900px; margin-top: 20px;">
				<?php settings_fields( 'gharoon_settings_group' ); ?>

				<h2>۱. تنظیمات نمایش در سایت</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">نوار قیمت در همه صفحات</th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[enabled]" value="1" <?php checked( 1, $settings['enabled'] ); ?> />
								نمایش خودکار نوار قیمت در تمام صفحات سایت
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">جایگاه نوار ثابت</th>
						<td>
							<select name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[position]">
								<option value="top" <?php selected( 'top', $settings['position'] ); ?>>ثابت در بالای صفحه</option>
								<option value="bottom" <?php selected( 'bottom', $settings['position'] ); ?>>ثابت در پایین صفحه</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">طراحی (تم)</th>
						<td>
							<select name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[theme]">
								<option value="dark" <?php selected( 'dark', $settings['theme'] ); ?>>تیره با حاشیه طلایی</option>
								<option value="light" <?php selected( 'light', $settings['theme'] ); ?>>روشن و مینیمال</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">واحد پول</th>
						<td>
							<select name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[currency]">
								<option value="toman" <?php selected( 'toman', $settings['currency'] ); ?>>تومان</option>
								<option value="rial" <?php selected( 'rial', $settings['currency'] ); ?>>ریال (×۱۰)</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">آیتم‌های قابل نمایش</th>
						<td>
							<label style="margin-left:15px;">
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_gold_18k]" value="1" <?php checked( 1, $settings['show_gold_18k'] ); ?> />
								طلای ۱۸ عیار
							</label>
							<label style="margin-left:15px;">
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_coin]" value="1" <?php checked( 1, $settings['show_coin'] ); ?> />
								سکه تمام
							</label>
							<label style="margin-left:15px;">
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_silver]" value="1" <?php checked( 1, $settings['show_silver'] ); ?> />
								نقره (گرم)
							</label>
							<label style="margin-left:15px;">
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_usd]" value="1" <?php checked( 1, $settings['show_usd'] ); ?> />
								دلار
							</label>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_btc]" value="1" <?php checked( 1, $settings['show_btc'] ); ?> />
								بیت‌کوین
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">نمودار و تغییر قیمت</th>
						<td>
							<label style="margin-left:15px;">
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_change]" value="1" <?php checked( 1, $settings['show_change'] ); ?> />
								نمایش فلش (▲/▼) و درصد تغییر با رنگ سبز و قرمز
							</label>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[show_sparkline]" value="1" <?php checked( 1, $settings['show_sparkline'] ); ?> />
								نمایش نمودار کوچک تاریخچه (Sparkline)
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">ارقام فارسی</th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[persian_digits]" value="1" <?php checked( 1, $settings['persian_digits'] ); ?> />
								نمایش اعداد با ارقام فارسی (۱۲۳)
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">بروزرسانی خودکار در مرورگر (ثانیه)</th>
						<td>
							<input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[auto_refresh_sec]" value="<?php echo esc_attr( $settings['auto_refresh_sec'] ); ?>" class="small-text" />
							<p class="description">هر چند ثانیه یک‌بار قیمت‌ها با AJAX در صفحه کاربر بروزرسانی شوند (۰ برای غیرفعال‌سازی).</p>
						</td>
					</tr>
				</table>

				<h2>۲. منبع دریافت قیمت و کش</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">منبع قیمت</th>
						<td>
							<select name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[source_mode]" id="gharoon_source_mode">
								<option value="tgju" <?php selected( 'tgju', $settings['source_mode'] ); ?>>TGJU — بازار واقعی ایران (رایگان و بدون کلید API)</option>
								<option value="international" <?php selected( 'international', $settings['source_mode'] ); ?>>API رایگان بین‌المللی (انس جهانی طلا و نقره)</option>
								<option value="custom_api" <?php selected( 'custom_api', $settings['source_mode'] ); ?>>API اختصاصی / ایرانی (JSON)</option>
								<option value="manual" <?php selected( 'manual', $settings['source_mode'] ); ?>>قیمت‌های دستی</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">مدت زمان کش (دقیقه)</th>
						<td>
							<input type="number" min="1" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[cache_minutes]" value="<?php echo esc_attr( $settings['cache_minutes'] ); ?>" class="small-text" />
							<p class="description">برای جلوگیری از کندی سایت و محدودیت API، قیمت‌ها برای این مدت کش می‌شوند.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">نرخ دلار/تتر لحظه‌ای</th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[auto_usd_rate]" value="1" <?php checked( 1, $settings['auto_usd_rate'] ); ?> />
								دریافت خودکار نرخ لحظه‌ای تتر/دلار از نوبیتکس (در صورت عدم دسترسی، از نرخ دستی زیر استفاده می‌شود)
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">نرخ دستی دلار به تومان (پشتیبان)</th>
						<td>
							<input type="number" min="1" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[usd_to_toman]" value="<?php echo esc_attr( $settings['usd_to_toman'] ); ?>" class="regular-text" />
							<p class="description">اگر دریافت خودکار خاموش باشد یا سرور شما خارج از ایران باشد، از این نرخ استفاده می‌شود.</p>
						</td>
					</tr>
				</table>

				<h3>تنظیمات API اختصاصی / ایرانی</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">آدرس API (URL)</th>
						<td>
							<input type="url" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[custom_api_url]" value="<?php echo esc_attr( $settings['custom_api_url'] ); ?>" class="regular-text" dir="ltr" placeholder="https://api.example.com/prices" />
						</td>
					</tr>
					<tr>
						<th scope="row">نام هدر و کلید API (اختیاری)</th>
						<td>
							<?php
							$has_api_key = ! empty( $settings['custom_api_key'] );
							$masked_key  = '';
							if ( $has_api_key ) {
								$raw_key    = (string) $settings['custom_api_key'];
								$masked_key = strlen( $raw_key ) > 6 ? ( '••••••••' . substr( $raw_key, -4 ) ) : '••••••••';
							}
							?>
							<input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[custom_api_header]" value="<?php echo esc_attr( $settings['custom_api_header'] ); ?>" class="regular-text" dir="ltr" placeholder="Authorization" style="width:180px;" />
							<input type="password" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[custom_api_key]" value="" class="regular-text" dir="ltr" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_api_key ? 'کلید ذخیره شده است (برای تغییر وارد کنید)' : 'Bearer YOUR_KEY' ); ?>" />
							<?php if ( $has_api_key ) : ?>
								<p class="description">
									کلید فعلی: <code dir="ltr"><?php echo esc_html( $masked_key ); ?></code>
									&nbsp;|&nbsp;
									<label>
										<input type="checkbox" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[clear_custom_api_key]" value="1" />
										حذف کلید فعلی
									</label>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">مسیر کلیدهای JSON (به تومان)</th>
						<td>
							<p>طلای ۱۸ عیار: <input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[path_gold_18k]" value="<?php echo esc_attr( $settings['path_gold_18k'] ); ?>" dir="ltr" class="regular-text" placeholder="gold_18k یا data.geram18.p" /></p>
							<p>سکه تمام: <input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[path_coin]" value="<?php echo esc_attr( $settings['path_coin'] ); ?>" dir="ltr" class="regular-text" placeholder="coin یا data.sekee.p" /></p>
							<p>نقره: <input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[path_silver]" value="<?php echo esc_attr( $settings['path_silver'] ); ?>" dir="ltr" class="regular-text" placeholder="silver یا data.silver.p" /></p>
							<p>دلار: <input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[path_usd]" value="<?php echo esc_attr( $settings['path_usd'] ); ?>" dir="ltr" class="regular-text" placeholder="usd" /></p>
							<p>بیت‌کوین: <input type="text" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[path_btc]" value="<?php echo esc_attr( $settings['path_btc'] ); ?>" dir="ltr" class="regular-text" placeholder="btc" /></p>
						</td>
					</tr>
				</table>

				<h3>قیمت‌های دستی / پشتیبان (به تومان)</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">طلای ۱۸ عیار (تومان)</th>
						<td><input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[manual_gold_18k]" value="<?php echo esc_attr( $settings['manual_gold_18k'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">سکه تمام (تومان)</th>
						<td><input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[manual_coin]" value="<?php echo esc_attr( $settings['manual_coin'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">نقره (تومان)</th>
						<td><input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[manual_silver]" value="<?php echo esc_attr( $settings['manual_silver'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">دلار (تومان)</th>
						<td><input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[manual_usd]" value="<?php echo esc_attr( $settings['manual_usd'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">بیت‌کوین (تومان)</th>
						<td><input type="number" min="0" name="<?php echo esc_attr( GHAROON_OPTION_NAME ); ?>[manual_btc]" value="<?php echo esc_attr( $settings['manual_btc'] ); ?>" class="regular-text" /></td>
					</tr>
				</table>

				<?php submit_button( 'ذخیره تنظیمات' ); ?>
			</form>

			<div class="card" style="max-width: 900px; margin-top: 20px; padding: 15px 20px;">
				<h2 style="margin-top:0;">راهنمای شورت‌کد (Shortcode)</h2>
				<p>علاوه بر نوار ثابت در همه صفحات، می‌توانید قیمت‌ها را در هر برگه، نوشته یا ابزارک با شورت‌کدهای زیر نمایش دهید:</p>
				<ul>
					<li><code>[gharoon_prices]</code> — نمایش به صورت نوار افقی</li>
					<li><code>[gharoon_prices layout="card"]</code> — نمایش به صورت کارت‌های زیبا</li>
				</ul>
				<hr />
				<p style="margin-bottom:0; color:#555;">توسعه‌دهنده: <strong>فاطمه براتی - علیرضا بیگلری</strong> | با افتخار ساخت ایران 🇮🇷</p>
			</div>
		</div>
		<?php
	}
}

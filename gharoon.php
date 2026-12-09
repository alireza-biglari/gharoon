<?php
/**
 * Plugin Name:       GHAROON (قارون)
 * Plugin URI:        https://github.com/alireza-biglari/gharoon
 * Description:       نمایش قیمت لحظه‌ای طلای ۱۸ عیار، سکه، نقره، دلار و بیت‌کوین به تومان یا ریال در نوار ثابت بالا/پایین همه صفحات سایت و از طریق شورت‌کد [gharoon_prices].
 * Version:           1.0.9
 * Author:            Alireza Biglari, Fatemeh Barati
 * Text Domain:       gharoon
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GHAROON_VERSION', '1.0.9' );
define( 'GHAROON_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GHAROON_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GHAROON_OPTION_NAME', 'gharoon_settings' );
define( 'GHAROON_CACHE_KEY', 'gharoon_cached_prices' );

require_once GHAROON_PLUGIN_DIR . 'includes/class-gharoon-api.php';
require_once GHAROON_PLUGIN_DIR . 'includes/class-gharoon-admin.php';
require_once GHAROON_PLUGIN_DIR . 'includes/class-gharoon-frontend.php';

/**
 * مقادیر پیش‌فرض تنظیمات پلاگین
 *
 * @return array
 */
function gharoon_get_default_settings() {
	return array(
		'enabled'            => 1,
		'position'           => 'top',        // top | bottom
		'currency'           => 'toman',      // toman | rial
		'show_gold_18k'      => 1,
		'show_coin'          => 1,
		'show_silver'        => 1,
		'show_usd'           => 1,
		'show_btc'           => 1,
		'show_change'        => 1,
		'show_sparkline'     => 1,
		'source_mode'        => 'tgju', // tgju | international | custom_api | manual
		'auto_usd_rate'      => 1,
		'usd_to_toman'       => 115000,
		'custom_api_url'     => '',
		'custom_api_key'     => '',
		'custom_api_header'  => 'Authorization',
		'path_gold_18k'      => 'gold_18k',
		'path_coin'          => 'coin',
		'path_silver'        => 'silver',
		'path_usd'           => 'usd',
		'path_btc'           => 'btc',
		'manual_gold_18k'    => 0,
		'manual_coin'        => 0,
		'manual_silver'      => 0,
		'manual_usd'         => 0,
		'manual_btc'         => 0,
		'cache_minutes'      => 5,
		'auto_refresh_sec'   => 60,
		'theme'              => 'dark',       // dark | light
		'persian_digits'     => 1,
	);
}

/**
 * دریافت تنظیمات ادغام‌شده با پیش‌فرض‌ها
 *
 * @return array
 */
function gharoon_get_settings() {
	$saved = get_option( GHAROON_OPTION_NAME, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, gharoon_get_default_settings() );
}

/**
 * هنگام فعال‌سازی پلاگین، تنظیمات اولیه و زمان‌بندی کرون را ثبت می‌کند
 */
function gharoon_activate_plugin() {
	if ( false === get_option( GHAROON_OPTION_NAME ) ) {
		add_option( GHAROON_OPTION_NAME, gharoon_get_default_settings() );
	}

	$settings = gharoon_get_settings();
	if ( 'manual' !== $settings['source_mode'] && ! wp_next_scheduled( Gharoon_API::CRON_HOOK ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'gharoon_interval', Gharoon_API::CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'gharoon_activate_plugin' );

/**
 * هنگام غیرفعال‌سازی پلاگین، کش قیمت‌ها و کرون پاک می‌شوند
 */
function gharoon_deactivate_plugin() {
	delete_transient( GHAROON_CACHE_KEY );
	delete_transient( Gharoon_API::FETCH_LOCK_KEY );
	wp_clear_scheduled_hook( Gharoon_API::CRON_HOOK );
}
register_deactivation_hook( __FILE__, 'gharoon_deactivate_plugin' );

/**
 * ثبت بازه زمانی سفارشی برای WP-Cron بر اساس تنظیمات کش
 *
 * @param array $schedules زمان‌بندی‌های موجود
 * @return array
 */
function gharoon_add_cron_interval( $schedules ) {
	$settings = gharoon_get_settings();
	$minutes  = max( 1, absint( $settings['cache_minutes'] ) );

	$schedules['gharoon_interval'] = array(
		'interval' => $minutes * MINUTE_IN_SECONDS,
		'display'  => sprintf( 'هر %d دقیقه (قارون)', $minutes ),
	);

	return $schedules;
}
add_filter( 'cron_schedules', 'gharoon_add_cron_interval' );

/**
 * اطمینان از فعال بودن رویداد کرون در صورت نیاز
 */
function gharoon_ensure_cron_scheduled() {
	$settings = gharoon_get_settings();
	if ( 'manual' === $settings['source_mode'] ) {
		if ( wp_next_scheduled( Gharoon_API::CRON_HOOK ) ) {
			wp_clear_scheduled_hook( Gharoon_API::CRON_HOOK );
		}
		return;
	}

	if ( ! wp_next_scheduled( Gharoon_API::CRON_HOOK ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'gharoon_interval', Gharoon_API::CRON_HOOK );
	}
}
add_action( 'init', 'gharoon_ensure_cron_scheduled' );

/**
 * راه‌اندازی کلاس‌های پلاگین
 */
function gharoon_init_plugin() {
	$api = new Gharoon_API();
	add_action( Gharoon_API::CRON_HOOK, array( $api, 'cron_refresh_prices' ) );

	if ( is_admin() ) {
		new Gharoon_Admin( $api );
	}

	new Gharoon_Frontend( $api );
}
add_action( 'plugins_loaded', 'gharoon_init_plugin' );

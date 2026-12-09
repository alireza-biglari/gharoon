<?php
/**
 * پاک‌سازی داده‌های پلاگین قارون هنگام حذف کامل از وردپرس
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'gharoon_settings' );
delete_option( 'gharoon_last_known_prices' );
delete_option( 'gharoon_price_history' );

delete_transient( 'gharoon_cached_prices' );
delete_transient( 'gharoon_fetch_lock' );

wp_clear_scheduled_hook( 'gharoon_cron_refresh_prices' );

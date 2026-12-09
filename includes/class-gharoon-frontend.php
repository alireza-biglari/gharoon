<?php
/**
 * کلاس نمایش قیمت‌ها در بخش کاربری سایت (نوار سراسری و شورت‌کد)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gharoon_Frontend {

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

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'body_class', array( $this, 'add_body_class' ) );
		add_action( 'wp_footer', array( $this, 'render_global_bar' ) );
		add_shortcode( 'gharoon_prices', array( $this, 'render_shortcode' ) );

		add_action( 'wp_ajax_gharoon_get_prices', array( $this, 'ajax_get_prices' ) );
		add_action( 'wp_ajax_nopriv_gharoon_get_prices', array( $this, 'ajax_get_prices' ) );
	}

	/**
	 * بارگذاری فایل‌های استایل و اسکریپت
	 */
	public function enqueue_assets() {
		$settings    = gharoon_get_settings();
		$load_fonts  = apply_filters( 'gharoon_load_google_fonts', false );
		$style_deps  = array();
		$refresh_raw = absint( $settings['auto_refresh_sec'] );
		$refresh_sec = $refresh_raw > 0 ? max( 15, $refresh_raw ) : 0;

		if ( $load_fonts ) {
			wp_register_style(
				'gharoon-vazirmatn',
				'https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;700&display=swap',
				array(),
				null
			);
			$style_deps[] = 'gharoon-vazirmatn';
		}

		wp_register_style(
			'gharoon-style',
			GHAROON_PLUGIN_URL . 'assets/css/gharoon-style.css',
			$style_deps,
			GHAROON_VERSION
		);

		wp_register_script(
			'gharoon-script',
			GHAROON_PLUGIN_URL . 'assets/js/gharoon-script.js',
			array(),
			GHAROON_VERSION,
			true
		);

		wp_localize_script(
			'gharoon-script',
			'gharoonConfig',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'refreshSec' => $refresh_sec,
			)
		);

		$has_shortcode = false;
		if ( is_singular() ) {
			$post = get_post();
			if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'gharoon_prices' ) ) {
				$has_shortcode = true;
			}
		}

		if ( ! empty( $settings['enabled'] ) || $has_shortcode ) {
			if ( $load_fonts ) {
				wp_enqueue_style( 'gharoon-vazirmatn' );
			}
			wp_enqueue_style( 'gharoon-style' );
			wp_enqueue_script( 'gharoon-script' );
		}
	}

	/**
	 * افزودن کلاس به تگ body برای ایجاد فاصله مناسب نوار ثابت
	 *
	 * @param array $classes کلاس‌های فعلی body
	 * @return array
	 */
	public function add_body_class( $classes ) {
		$settings = gharoon_get_settings();
		if ( ! empty( $settings['enabled'] ) ) {
			$classes[] = ( 'bottom' === $settings['position'] ) ? 'gharoon-has-bottom-bar' : 'gharoon-has-top-bar';
		}
		return $classes;
	}

	/**
	 * رندر نوار ثابت قیمت‌ها در همه صفحات سایت
	 */
	public function render_global_bar() {
		$settings = gharoon_get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$prices      = $this->api->get_prices();
		$status_meta = Gharoon_API::get_status_meta( $prices['status'] ?? 'unavailable' );
		$pos_cls     = ( 'bottom' === $settings['position'] ) ? 'gharoon-pos-bottom' : 'gharoon-pos-top';
		$thm_cls     = ( 'light' === $settings['theme'] ) ? 'gharoon-theme-light' : 'gharoon-theme-dark';
		?>
		<div id="gharoon-global-bar" class="gharoon-bar <?php echo esc_attr( $pos_cls . ' ' . $thm_cls ); ?>" dir="rtl" role="region" aria-label="قیمت لحظه‌ای قارون">
			<div class="gharoon-bar-inner">
				<div class="gharoon-bar-brand" title="قارون - قیمت لحظه‌ای">
					<img src="<?php echo esc_url( GHAROON_PLUGIN_URL . 'assets/images/gharoon-logo.jpg' ); ?>" alt="قارون" width="22" height="22" class="gharoon-bar-logo" />
					<span class="gharoon-status-badge <?php echo esc_attr( $status_meta['class'] ); ?>" data-gharoon-status title="<?php echo esc_attr( $status_meta['title'] ); ?>">
						<span class="gharoon-status-dot"></span>
						<span class="gharoon-status-text"><?php echo esc_html( $status_meta['label'] ); ?></span>
					</span>
				</div>
				<div class="gharoon-items">
					<?php echo $this->get_items_html( $prices, $settings ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
				<div class="gharoon-bar-actions">
					<span class="gharoon-updated-at" data-gharoon-time>
						<?php echo esc_html( Gharoon_API::format_jalali( $prices['updated_at'], false, ! empty( $settings['persian_digits'] ) ) ); ?>
					</span>
					<button type="button" class="gharoon-close-btn" aria-label="بستن نوار قیمت" title="بستن">&times;</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * رندر شورت‌کد [gharoon_prices]
	 *
	 * @param array $atts ویژگی‌های شورت‌کد
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		if ( apply_filters( 'gharoon_load_google_fonts', true ) ) {
			wp_enqueue_style( 'gharoon-vazirmatn' );
		}
		wp_enqueue_style( 'gharoon-style' );
		wp_enqueue_script( 'gharoon-script' );

		$atts = shortcode_atts(
			array(
				'layout' => 'bar', // bar | card
			),
			$atts,
			'gharoon_prices'
		);

		$settings   = gharoon_get_settings();
		$prices     = $this->api->get_prices();
		$thm_cls    = ( 'light' === $settings['theme'] ) ? 'gharoon-theme-light' : 'gharoon-theme-dark';
		$layout_cls = ( 'card' === $atts['layout'] ) ? 'gharoon-layout-card' : 'gharoon-layout-bar';

		ob_start();
		?>
		<div class="gharoon-shortcode-wrap <?php echo esc_attr( $thm_cls . ' ' . $layout_cls ); ?>" dir="rtl">
			<div class="gharoon-items">
				<?php echo $this->get_items_html( $prices, $settings ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * ساخت HTML آیتم‌های طلا، سکه و نقره
	 *
	 * @param array $prices   آرایه قیمت‌ها
	 * @param array $settings تنظیمات پلاگین
	 * @return string
	 */
	private function get_items_html( $prices, $settings ) {
		$items = array();

		if ( ! empty( $settings['show_gold_18k'] ) ) {
			$items[] = array(
				'key'   => 'gold_18k',
				'label' => 'طلای ۱۸ عیار',
				'icon'  => '●',
				'class' => 'gharoon-badge-gold',
				'value' => Gharoon_API::format_price( $prices['gold_18k'], $settings ),
			);
		}

		if ( ! empty( $settings['show_coin'] ) ) {
			$items[] = array(
				'key'   => 'coin',
				'label' => 'سکه تمام',
				'icon'  => '◆',
				'class' => 'gharoon-badge-coin',
				'value' => Gharoon_API::format_price( $prices['coin'], $settings ),
			);
		}

		if ( ! empty( $settings['show_silver'] ) ) {
			$items[] = array(
				'key'   => 'silver',
				'label' => 'نقره (گرم)',
				'icon'  => '●',
				'class' => 'gharoon-badge-silver',
				'value' => Gharoon_API::format_price( $prices['silver'], $settings ),
			);
		}

		if ( ! empty( $settings['show_usd'] ) ) {
			$items[] = array(
				'key'   => 'usd',
				'label' => 'دلار',
				'icon'  => '$',
				'class' => 'gharoon-badge-usd',
				'value' => Gharoon_API::format_price( $prices['usd'] ?? 0, $settings ),
			);
		}

		if ( ! empty( $settings['show_btc'] ) ) {
			$items[] = array(
				'key'   => 'btc',
				'label' => 'بیت‌کوین',
				'icon'  => '₿',
				'class' => 'gharoon-badge-btc',
				'value' => Gharoon_API::format_price( $prices['btc'] ?? 0, $settings ),
			);
		}

		$changes = isset( $prices['changes'] ) && is_array( $prices['changes'] ) ? $prices['changes'] : array();
		$history = isset( $prices['history'] ) && is_array( $prices['history'] ) ? $prices['history'] : array();

		ob_start();
		foreach ( $items as $item ) :
			$key    = $item['key'];
			$pct    = isset( $changes[ $key ] ) ? floatval( $changes[ $key ] ) : 0.0;
			$change = Gharoon_API::format_change( $pct, ! empty( $settings['persian_digits'] ) );
			$points = isset( $history[ $key ] ) && is_array( $history[ $key ] ) ? $history[ $key ] : array();
			?>
			<div class="gharoon-item" data-gharoon-item="<?php echo esc_attr( $key ); ?>">
				<div class="gharoon-item-head">
					<span class="gharoon-item-icon <?php echo esc_attr( $item['class'] ); ?>"><?php echo esc_html( $item['icon'] ); ?></span>
					<span class="gharoon-item-label"><?php echo esc_html( $item['label'] ); ?></span>
				</div>
				<div class="gharoon-item-body">
					<div class="gharoon-price-wrap">
						<strong class="gharoon-item-price" data-gharoon-price="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $item['value'] ); ?></strong>
						<span class="gharoon-item-unit"><?php echo esc_html( $prices['unit_label'] ); ?></span>
					</div>
					<div class="gharoon-meta-wrap">
						<?php if ( ! empty( $settings['show_change'] ) ) : ?>
							<span class="gharoon-change <?php echo esc_attr( $change['class'] ); ?>" data-gharoon-change="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $change['text'] ); ?></span>
						<?php endif; ?>
						<?php if ( ! empty( $settings['show_sparkline'] ) ) : ?>
							<span class="gharoon-sparkline" data-gharoon-spark="<?php echo esc_attr( $key ); ?>"><?php echo $this->render_sparkline_svg( $points, $change['class'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
						<?php endif; ?>
					</div>
				</div>
			</div>
			<?php
		endforeach;

		return ob_get_clean();
	}

	/**
	 * ساخت SVG اسپارک‌لاین کوچک از تاریخچه قیمت
	 *
	 * @param array  $points      آرایه نقاط قیمت
	 * @param string $trend_class کلاس روند (gharoon-up | gharoon-down | gharoon-flat)
	 * @return string
	 */
	private function render_sparkline_svg( $points, $trend_class = 'gharoon-flat' ) {
		$pts = array_values( array_filter( array_map( 'floatval', (array) $points ), function ( $v ) { return $v > 0; } ) );
		if ( count( $pts ) < 2 ) {
			$pts = count( $pts ) === 1 ? array( $pts[0], $pts[0] ) : array( 1, 1 );
		}

		$width  = 30;
		$height = 12;
		$pad    = 2;
		$min    = min( $pts );
		$max    = max( $pts );
		$range  = ( $max - $min ) > 0 ? ( $max - $min ) : 1;
		$step   = ( $width - 2 * $pad ) / ( count( $pts ) - 1 );

		$coords = array();
		foreach ( $pts as $i => $val ) {
			$x = round( $pad + ( $i * $step ), 1 );
			if ( $max === $min ) {
				$y = round( $height / 2, 1 );
			} else {
				$y = round( $height - $pad - ( ( ( $val - $min ) / $range ) * ( $height - 2 * $pad ) ), 1 );
			}
			$coords[] = $x . ',' . $y;
		}

		$stroke = '#94a3b8';
		if ( 'gharoon-up' === $trend_class ) {
			$stroke = '#22c55e';
		} elseif ( 'gharoon-down' === $trend_class ) {
			$stroke = '#ef4444';
		}

		return sprintf(
			'<svg width="%d" height="%d" viewBox="0 0 %d %d" fill="none" aria-hidden="true"><polyline fill="none" stroke="%s" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" points="%s"/></svg>',
			$width,
			$height,
			$width,
			$height,
			esc_attr( $stroke ),
			esc_attr( implode( ' ', $coords ) )
		);
	}

	/**
	 * پاسخ AJAX برای بروزرسانی زنده قیمت‌ها در مرورگر
	 */
	public function ajax_get_prices() {
		$settings       = gharoon_get_settings();
		$prices         = $this->api->get_prices();
		$persian_digits = ! empty( $settings['persian_digits'] );
		$changes_raw    = isset( $prices['changes'] ) && is_array( $prices['changes'] ) ? $prices['changes'] : array();
		$history_raw    = isset( $prices['history'] ) && is_array( $prices['history'] ) ? $prices['history'] : array();

		$changes_out      = array();
		$spark_points_out = array();
		foreach ( array( 'gold_18k', 'coin', 'silver', 'usd', 'btc' ) as $key ) {
			$pct                      = isset( $changes_raw[ $key ] ) ? floatval( $changes_raw[ $key ] ) : 0.0;
			$formatted_change         = Gharoon_API::format_change( $pct, $persian_digits );
			$changes_out[ $key ]      = $formatted_change;
			$pts                      = isset( $history_raw[ $key ] ) && is_array( $history_raw[ $key ] ) ? $history_raw[ $key ] : array();
			$spark_points_out[ $key ] = array_values(
				array_filter(
					array_map( 'floatval', $pts ),
					function ( $v ) {
						return $v > 0;
					}
				)
			);
		}

		$status_meta = Gharoon_API::get_status_meta( $prices['status'] ?? 'unavailable' );

		wp_send_json_success(
			array(
				'gold_18k'         => Gharoon_API::format_price( $prices['gold_18k'], $settings ),
				'coin'             => Gharoon_API::format_price( $prices['coin'], $settings ),
				'silver'           => Gharoon_API::format_price( $prices['silver'], $settings ),
				'usd'              => Gharoon_API::format_price( $prices['usd'] ?? 0, $settings ),
				'btc'              => Gharoon_API::format_price( $prices['btc'] ?? 0, $settings ),
				'changes'          => $changes_out,
				'sparkline_points' => $spark_points_out,
				'status'           => $status_meta,
				'unit_label'       => $prices['unit_label'],
				'updated_at'       => Gharoon_API::format_jalali( $prices['updated_at'], false, $persian_digits ),
			)
		);
	}
}

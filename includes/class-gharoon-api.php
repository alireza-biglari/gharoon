<?php
/**
 * کلاس دریافت، محاسبه و کش قیمت لحظه‌ای طلا و نقره
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Gharoon_API {

	const LAST_KNOWN_OPTION   = 'gharoon_last_known_prices';
	const HISTORY_OPTION      = 'gharoon_price_history';
	const FETCH_LOCK_KEY      = 'gharoon_fetch_lock';
	const CRON_HOOK           = 'gharoon_cron_refresh_prices';
	const ERROR_CACHE_SECONDS = 60;
	const LOCK_SECONDS        = 25;
	const MAX_HISTORY_POINTS  = 15;
	const TROY_OUNCE_GRAMS    = 31.1034768;
	const ASSET_KEYS          = array( 'gold_18k', 'coin', 'silver', 'usd', 'btc' );

	/**
	 * بروزرسانی پس‌زمینه‌ای قیمت‌ها توسط WP-Cron
	 */
	public function cron_refresh_prices() {
		$settings = gharoon_get_settings();
		if ( 'manual' === $settings['source_mode'] ) {
			return;
		}
		$this->get_prices( true );
	}

	/**
	 * دریافت قیمت‌ها (از کش یا منبع اصلی)
	 *
	 * @param bool $force_refresh اجبار به دریافت مجدد از منبع
	 * @return array
	 */
	public function get_prices( $force_refresh = false ) {
		$settings = gharoon_get_settings();

		if ( ! $force_refresh && 'manual' !== $settings['source_mode'] ) {
			$cached = get_transient( GHAROON_CACHE_KEY );
			if ( is_array( $cached ) && isset( $cached['gold_18k'] ) ) {
				if ( empty( $cached['status'] ) ) {
					$cached['status'] = ! empty( $cached['is_fallback'] ) ? 'delayed' : 'live';
				}
				return $this->apply_currency_unit( $cached, $settings );
			}

			// جلوگیری از هجوم هم‌زمان درخواست‌ها هنگام انقضای کش (Cache Stampede)
			if ( get_transient( self::FETCH_LOCK_KEY ) ) {
				$fallback = $this->build_fallback_response( $settings, 'در حال بروزرسانی قیمت از منبع...' );
				return $this->apply_currency_unit( $fallback, $settings );
			}
		}

		if ( 'manual' !== $settings['source_mode'] ) {
			set_transient( self::FETCH_LOCK_KEY, 1, self::LOCK_SECONDS );
		}

		$data = $this->fetch_from_source( $settings );

		if ( 'manual' !== $settings['source_mode'] ) {
			delete_transient( self::FETCH_LOCK_KEY );
		}

		if ( ! empty( $data['error'] ) ) {
			$fallback = $this->build_fallback_response( $settings, $data['error'] );

			// کش کوتاه‌مدت خطا (Negative Caching) برای جلوگیری از تکرار تایم‌اوت در هر درخواست
			if ( 'manual' !== $settings['source_mode'] ) {
				set_transient( GHAROON_CACHE_KEY, $fallback, self::ERROR_CACHE_SECONDS );
			}

			return $this->apply_currency_unit( $fallback, $settings );
		}

		$cache_minutes = max( 1, absint( $settings['cache_minutes'] ) );
		if ( 'manual' !== $settings['source_mode'] ) {
			if ( empty( $data['status'] ) ) {
				$data['status'] = ! empty( $data['is_fallback'] ) ? 'delayed' : 'live';
			}
			$evaluated_status = self::evaluate_data_status( $data, $settings );
			if ( 'unavailable' === $evaluated_status ) {
				$fallback = $this->build_fallback_response( $settings, 'هیچ قیمت معتبری برای نمایش یافت نشد.' );
				set_transient( GHAROON_CACHE_KEY, $fallback, self::ERROR_CACHE_SECONDS );
				return $this->apply_currency_unit( $fallback, $settings );
			}

			$data = $this->record_history_and_changes( $data );
			set_transient( GHAROON_CACHE_KEY, $data, $cache_minutes * MINUTE_IN_SECONDS );
			$this->save_last_known_prices( $data );
		} else {
			$data['status'] = self::evaluate_data_status( $data, $settings );
			$data           = $this->attach_existing_history( $data );
		}

		return $this->apply_currency_unit( $data, $settings );
	}

	/**
	 * ساخت پاسخ پشتیبان در زمان خطا یا قفل بودن دریافت هم‌زمان
	 *
	 * @param array  $settings  تنظیمات پلاگین
	 * @param string $error_msg پیام خطا
	 * @return array
	 */
	private function build_fallback_response( $settings, $error_msg ) {
		$fallback = get_option( self::LAST_KNOWN_OPTION );
		if ( is_array( $fallback ) ) {
			foreach ( self::ASSET_KEYS as $key ) {
				$valid            = self::validate_asset_price( $key, $fallback[ $key ] ?? null );
				$fallback[ $key ] = null !== $valid ? $valid : 0;
			}
			if ( self::has_valid_asset_price( $fallback, $settings ) && intval( $fallback['updated_at'] ?? 0 ) > 0 ) {
				$fallback['is_fallback'] = true;
				$fallback['status']      = 'delayed';
				$fallback['error']       = $error_msg;
				return $fallback;
			}
		}

		$manual                = $this->get_manual_prices( $settings );
		$manual['is_fallback'] = true;
		$manual['status']      = self::has_valid_asset_price( $manual, $settings ) ? 'delayed' : 'unavailable';
		$manual['error']       = $error_msg;
		return $manual;
	}

	/**
	 * ذخیره دارایی‌های معتبر در آخرین قیمت شناخته‌شده بدون بازنویسی مقادیر صفر یا نامعتبر
	 *
	 * @param array $data داده‌های قیمت
	 */
	private function save_last_known_prices( $data ) {
		$existing = get_option( self::LAST_KNOWN_OPTION );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$merged      = $existing;
		$has_updated = false;

		foreach ( self::ASSET_KEYS as $key ) {
			$valid = self::validate_asset_price( $key, $data[ $key ] ?? null );
			if ( null !== $valid ) {
				$merged[ $key ] = $valid;
				$has_updated    = true;
			} elseif ( isset( $existing[ $key ] ) ) {
				$prev_valid     = self::validate_asset_price( $key, $existing[ $key ] );
				$merged[ $key ] = null !== $prev_valid ? $prev_valid : 0;
			} else {
				$merged[ $key ] = 0;
			}
		}

		if ( ! $has_updated ) {
			return;
		}

		$merged['source']     = $data['source'] ?? ( $existing['source'] ?? '' );
		$merged['updated_at'] = intval( $data['updated_at'] ?? time() );
		if ( isset( $data['changes'] ) && is_array( $data['changes'] ) ) {
			$merged['changes'] = $data['changes'];
		}
		if ( isset( $data['history'] ) && is_array( $data['history'] ) ) {
			$merged['history'] = $data['history'];
		}
		$merged['is_fallback'] = ! empty( $data['is_fallback'] );

		update_option( self::LAST_KNOWN_OPTION, $merged, false );
	}

	/**
	 * دریافت قیمت از منبع انتخاب‌شده در تنظیمات
	 *
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function fetch_from_source( $settings ) {
		switch ( $settings['source_mode'] ) {
			case 'tgju':
				return $this->fetch_tgju_api( $settings );

			case 'custom_api':
				return $this->fetch_custom_api( $settings );

			case 'manual':
				return $this->get_manual_prices( $settings );

			case 'international':
			default:
				return $this->fetch_international_api( $settings );
		}
	}

	/**
	 * دریافت قیمت‌های واقعی بازار ایران از فید عمومی TGJU (بدون نیاز به کلید API)
	 *
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function fetch_tgju_api( $settings ) {
		$endpoints = array(
			'https://call.tgju.org/ajax.json',
			'https://call1.tgju.org/ajax.json',
		);

		$json       = null;
		$last_error = 'خطا در اتصال به سرور TGJU';

		foreach ( $endpoints as $url ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 5,
					'headers' => array(
						'Accept'     => 'application/json',
						'User-Agent' => 'Mozilla/5.0 (compatible; WordPress-GHAROON/1.0)',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$last_error = $response->get_error_message();
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				$last_error = sprintf( 'خطای HTTP %d از TGJU', $code );
				continue;
			}

			$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $decoded ) && isset( $decoded['current'] ) && is_array( $decoded['current'] ) ) {
				$json = $decoded['current'];
				break;
			}

			$last_error = 'ساختار پاسخ TGJU نامعتبر است.';
		}

		if ( ! is_array( $json ) ) {
			return array( 'error' => $last_error );
		}

		// مقادیر TGJU به ریال هستند -> تقسیم بر ۱۰ برای تبدیل به تومان و اعتبارسنجی مستقل هر دارایی
		$last_known   = get_option( self::LAST_KNOWN_OPTION );
		$gold_18k_raw = $this->parse_numeric_price( $json['geram18']['p'] ?? null );
		$coin_raw     = $this->parse_numeric_price( $json['sekee']['p'] ?? null );
		$usd_rial_raw = $this->parse_numeric_price( $json['price_dollar_rl']['p'] ?? null );

		$gold_18k_valid = ( null !== $gold_18k_raw && $gold_18k_raw > 0 ) ? self::validate_asset_price( 'gold_18k', round( $gold_18k_raw / 10 ) ) : null;
		$coin_valid     = ( null !== $coin_raw && $coin_raw > 0 ) ? self::validate_asset_price( 'coin', round( $coin_raw / 10 ) ) : null;
		$usd_valid      = ( null !== $usd_rial_raw && $usd_rial_raw > 0 ) ? self::validate_asset_price( 'usd', round( $usd_rial_raw / 10 ) ) : null;

		$usd_for_calc = $usd_valid
			?? ( is_array( $last_known ) ? self::validate_asset_price( 'usd', $last_known['usd'] ?? null ) : null )
			?? self::validate_asset_price( 'usd', $settings['usd_to_toman'] ?? null )
			?? 0;

		$silver_valid       = null;
		$silver_change_item = null;
		$silver_rial        = $this->parse_numeric_price( $json['silver']['p'] ?? null );
		if ( null !== $silver_rial && $silver_rial > 0 ) {
			$silver_valid = self::validate_asset_price( 'silver', round( $silver_rial / 10 ) );
			if ( null !== $silver_valid ) {
				$silver_change_item = $json['silver'];
			}
		}
		if ( null === $silver_valid && $usd_for_calc > 0 ) {
			$silver_ons = $this->parse_numeric_price( $json['ons_silver']['p'] ?? null );
			if ( null !== $silver_ons && $silver_ons > 0 ) {
				$silver_valid = self::validate_asset_price( 'silver', round( ( $silver_ons / self::TROY_OUNCE_GRAMS ) * $usd_for_calc ) );
				if ( null !== $silver_valid ) {
					$silver_change_item = $json['ons_silver'];
				}
			}
		}

		$btc_live  = ( $usd_for_calc > 0 ) ? $this->fetch_live_btc_toman( $usd_for_calc, 0 ) : 0;
		$btc_valid = self::validate_asset_price( 'btc', $btc_live );

		$raw_valid = array(
			'gold_18k' => $gold_18k_valid,
			'coin'     => $coin_valid,
			'silver'   => $silver_valid,
			'usd'      => $usd_valid,
			'btc'      => $btc_valid,
		);

		$values      = array();
		$valid_count = 0;
		$missing     = array();

		foreach ( self::ASSET_KEYS as $key ) {
			if ( null !== $raw_valid[ $key ] ) {
				$values[ $key ] = $raw_valid[ $key ];
				$valid_count++;
				continue;
			}

			if ( ! empty( $settings[ 'show_' . $key ] ) ) {
				$missing[] = $key;
			}

			$fallback_val   = is_array( $last_known ) ? self::validate_asset_price( $key, $last_known[ $key ] ?? null ) : null;
			$values[ $key ] = null !== $fallback_val ? $fallback_val : 0;
		}

		if ( 0 === $valid_count || ! self::has_valid_asset_price( $values, $settings ) ) {
			return array( 'error' => 'هیچ قیمت معتبری در پاسخ TGJU یافت نشد.' );
		}

		$is_partial = ! empty( $missing );

		$extract_tgju_change = function ( $item ) {
			if ( ! is_array( $item ) || ! isset( $item['dp'] ) ) {
				return null;
			}
			$pct = $this->parse_numeric_price( $item['dp'] );
			if ( null === $pct ) {
				return null;
			}
			$pct = abs( $pct );
			if ( isset( $item['dt'] ) && 'low' === $item['dt'] ) {
				$pct = -$pct;
			}
			return $pct;
		};

		$changes = array();
		if ( null !== ( $c = $extract_tgju_change( $json['geram18'] ?? null ) ) ) {
			$changes['gold_18k'] = $c;
		}
		if ( null !== ( $c = $extract_tgju_change( $json['sekee'] ?? null ) ) ) {
			$changes['coin'] = $c;
		}
		if ( null !== ( $c = $extract_tgju_change( $silver_change_item ) ) ) {
			$changes['silver'] = $c;
		}
		if ( null !== ( $c = $extract_tgju_change( $json['price_dollar_rl'] ?? null ) ) ) {
			$changes['usd'] = $c;
		}

		return array(
			'gold_18k'        => $values['gold_18k'],
			'coin'            => $values['coin'],
			'silver'          => $values['silver'],
			'usd'             => $values['usd'],
			'btc'             => $values['btc'],
			'changes'         => $changes,
			'source'          => 'tgju',
			'updated_at'      => time(),
			'is_fallback'     => $is_partial,
			'status'          => $is_partial ? 'delayed' : 'live',
			'partial_missing' => $missing,
			'warning'         => $is_partial ? 'برخی از قیمت‌ها در پاسخ TGJU نامعتبر یا غایب بودند.' : '',
			'error'           => '',
		);
	}

	/**
	 * دریافت انس جهانی طلا و نقره از API رایگان بین‌المللی و تبدیل به قیمت گرمی/سکه
	 *
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function fetch_international_api( $settings ) {
		$xau_usd = $this->request_gold_api_symbol( 'XAU' );
		$xag_usd = $this->request_gold_api_symbol( 'XAG' );

		if ( is_wp_error( $xau_usd ) && is_wp_error( $xag_usd ) ) {
			return array( 'error' => $xau_usd->get_error_message() );
		}

		$last_known      = get_option( self::LAST_KNOWN_OPTION );
		$usd_rate        = self::validate_asset_price( 'usd', $settings['usd_to_toman'] ?? null ) ?? 0;
		$usd_rate_source = 'manual';
		$usd_live_valid  = false;

		if ( ! empty( $settings['auto_usd_rate'] ) ) {
			$live_usd = $this->fetch_live_usd_toman();
			if ( ! is_wp_error( $live_usd ) ) {
				$validated_usd = self::validate_asset_price( 'usd', $live_usd );
				if ( null !== $validated_usd ) {
					$usd_rate        = $validated_usd;
					$usd_rate_source = 'nobitex';
					$usd_live_valid  = true;
				}
			}
		}

		if ( $usd_rate <= 0 && is_array( $last_known ) ) {
			$last_usd = self::validate_asset_price( 'usd', $last_known['usd'] ?? null );
			if ( null !== $last_usd ) {
				$usd_rate = $last_usd;
			}
		}

		if ( $usd_rate <= 0 ) {
			return array( 'error' => 'نرخ معتبر دلار برای محاسبه قیمت بین‌المللی در دسترس نیست.' );
		}

		$gold_18k_valid = null;
		$coin_valid     = null;
		if ( ! is_wp_error( $xau_usd ) ) {
			// قیمت یک گرم طلای ۲۴ عیار به تومان
			$gold_24k_per_gram = ( $xau_usd / self::TROY_OUNCE_GRAMS ) * $usd_rate;
			// طلای ۱۸ عیار = ۰.۷۵ خلوص
			$gold_18k_valid = self::validate_asset_price( 'gold_18k', round( $gold_24k_per_gram * 0.75 ) );
			// سکه تمام بهار آزادی: ۸.۱۳۳ گرم با عیار ۹۰۰ (معادل ۷.۳۱۹۷ گرم طلای خالص)
			$coin_valid = self::validate_asset_price( 'coin', round( $gold_24k_per_gram * 7.3197 ) );
		}

		$silver_valid = null;
		if ( ! is_wp_error( $xag_usd ) ) {
			$silver_valid = self::validate_asset_price( 'silver', round( ( $xag_usd / self::TROY_OUNCE_GRAMS ) * $usd_rate ) );
		}

		$btc_live  = $this->fetch_live_btc_toman( $usd_rate, 0 );
		$btc_valid = self::validate_asset_price( 'btc', $btc_live );

		$usd_valid = ( ! empty( $settings['auto_usd_rate'] ) && ! $usd_live_valid )
			? null
			: self::validate_asset_price( 'usd', round( $usd_rate ) );

		$raw_valid = array(
			'gold_18k' => $gold_18k_valid,
			'coin'     => $coin_valid,
			'silver'   => $silver_valid,
			'usd'      => $usd_valid,
			'btc'      => $btc_valid,
		);

		$values      = array();
		$valid_count = 0;
		$missing     = array();

		foreach ( self::ASSET_KEYS as $key ) {
			if ( null !== $raw_valid[ $key ] ) {
				$values[ $key ] = $raw_valid[ $key ];
				$valid_count++;
				continue;
			}

			if ( ! empty( $settings[ 'show_' . $key ] ) ) {
				$missing[] = $key;
			}

			$fallback_val   = is_array( $last_known ) ? self::validate_asset_price( $key, $last_known[ $key ] ?? null ) : null;
			$values[ $key ] = null !== $fallback_val ? $fallback_val : 0;
		}

		if ( 0 === $valid_count || ! self::has_valid_asset_price( $values, $settings ) ) {
			return array( 'error' => 'هیچ قیمت معتبری از منبع بین‌المللی دریافت نشد.' );
		}

		$is_partial = ! empty( $missing );

		return array(
			'gold_18k'        => $values['gold_18k'],
			'coin'            => $values['coin'],
			'silver'          => $values['silver'],
			'usd'             => $values['usd'],
			'btc'             => $values['btc'],
			'xau_usd'         => ! is_wp_error( $xau_usd ) ? round( $xau_usd, 2 ) : 0,
			'xag_usd'         => ! is_wp_error( $xag_usd ) ? round( $xag_usd, 2 ) : 0,
			'usd_rate'        => round( $usd_rate ),
			'usd_rate_source' => $usd_rate_source,
			'source'          => 'international',
			'updated_at'      => time(),
			'is_fallback'     => $is_partial,
			'status'          => $is_partial ? 'delayed' : 'live',
			'partial_missing' => $missing,
			'warning'         => $is_partial ? 'برخی از قیمت‌ها در دریافت بین‌المللی نامعتبر یا غایب بودند.' : '',
			'error'           => '',
		);
	}

	/**
	 * دریافت نرخ لحظه‌ای تتر به تومان از API عمومی نوبیتکس
	 *
	 * @return float|WP_Error
	 */
	private function fetch_live_usd_toman() {
		$response = wp_remote_get(
			'https://api.nobitex.ir/v2/orderbook/USDTIRT',
			array(
				'timeout' => 4,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'gharoon_nobitex_http', 'خطا در دریافت نرخ تتر' );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['lastTradePrice'] ) || ! is_numeric( $body['lastTradePrice'] ) ) {
			return new WP_Error( 'gharoon_nobitex_parse', 'ساختار پاسخ نوبیتکس نامعتبر است' );
		}

		// نوبیتکس قیمت USDTIRT را به ریال برمی‌گرداند؛ تقسیم بر ۱۰ برای تبدیل به تومان
		$usd_toman = floatval( $body['lastTradePrice'] ) / 10;
		$validated = self::validate_asset_price( 'usd', $usd_toman );
		if ( null === $validated ) {
			return new WP_Error( 'gharoon_nobitex_invalid', 'نرخ تتر دریافتی از نوبیتکس نامعتبر یا خارج از بازه است' );
		}

		return $validated;
	}

	/**
	 * دریافت قیمت لحظه‌ای بیت‌کوین به تومان (اول از نوبیتکس BTCIRT، سپس Coinbase ضربدر نرخ دلار)
	 *
	 * @param float $usd_rate نرخ دلار به تومان
	 * @param float $fallback مقدار پشتیبان دستی
	 * @return float
	 */
	private function fetch_live_btc_toman( $usd_rate, $fallback = 0 ) {
		$nobitex = wp_remote_get(
			'https://api.nobitex.ir/v2/orderbook/BTCIRT',
			array(
				'timeout' => 4,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( ! is_wp_error( $nobitex ) && 200 === wp_remote_retrieve_response_code( $nobitex ) ) {
			$body = json_decode( wp_remote_retrieve_body( $nobitex ), true );
			if ( is_array( $body ) && ! empty( $body['lastTradePrice'] ) && is_numeric( $body['lastTradePrice'] ) ) {
				$btc_toman = self::validate_asset_price( 'btc', round( floatval( $body['lastTradePrice'] ) / 10 ) );
				if ( null !== $btc_toman ) {
					return $btc_toman;
				}
			}
		}

		$coinbase = wp_remote_get(
			'https://api.coinbase.com/v2/prices/BTC-USD/spot',
			array(
				'timeout' => 4,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( ! is_wp_error( $coinbase ) && 200 === wp_remote_retrieve_response_code( $coinbase ) && $usd_rate > 0 ) {
			$body = json_decode( wp_remote_retrieve_body( $coinbase ), true );
			if ( is_array( $body ) && isset( $body['data']['amount'] ) && is_numeric( $body['data']['amount'] ) ) {
				$btc_usd = floatval( $body['data']['amount'] );
				if ( is_finite( $btc_usd ) && $btc_usd > 0 ) {
					$btc_toman = self::validate_asset_price( 'btc', round( $btc_usd * $usd_rate ) );
					if ( null !== $btc_toman ) {
						return $btc_toman;
					}
				}
			}
		}

		$fallback_valid = self::validate_asset_price( 'btc', $fallback );
		return null !== $fallback_valid ? $fallback_valid : 0;
	}

	/**
	 * درخواست قیمت یک نماد (XAU یا XAG) از api.gold-api.com
	 *
	 * @param string $symbol نماد فلز
	 * @return float|WP_Error
	 */
	private function request_gold_api_symbol( $symbol ) {
		$url      = 'https://api.gold-api.com/price/' . rawurlencode( $symbol );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 5,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'gharoon_http_error', sprintf( 'خطای HTTP %d در دریافت %s', $code, $symbol ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['price'] ) || ! is_numeric( $body['price'] ) ) {
			return new WP_Error( 'gharoon_parse_error', sprintf( 'ساختار پاسخ API برای %s نامعتبر است.', $symbol ) );
		}

		$price = floatval( $body['price'] );
		$min   = ( 'XAU' === $symbol ) ? 100.0 : 1.0;
		$max   = ( 'XAU' === $symbol ) ? 100000.0 : 10000.0;
		if ( ! is_finite( $price ) || $price < $min || $price > $max ) {
			return new WP_Error( 'gharoon_invalid_price', sprintf( 'قیمت دریافتی %s نامعتبر یا غیرعادی است.', $symbol ) );
		}

		return $price;
	}

	/**
	 * اعتبارسنجی امنیتی آدرس API اختصاصی (محدودیت HTTPS و کنترل مقصدهای مجاز برای مقابله با SSRF)
	 *
	 * @param string $raw_url آدرس خام
	 * @return string|WP_Error آدرس معتبر یا خطا
	 */
	public static function validate_custom_api_url( $raw_url ) {
		$raw_url = is_scalar( $raw_url ) ? trim( (string) $raw_url ) : '';
		$url     = esc_url_raw( $raw_url, array( 'https' ) );
		$scheme  = wp_parse_url( $url, PHP_URL_SCHEME );
		$host    = wp_parse_url( $url, PHP_URL_HOST );

		if ( empty( $url ) || 'https' !== strtolower( (string) $scheme ) || empty( $host ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return new WP_Error( 'gharoon_invalid_url', 'آدرس API اختصاصی باید با HTTPS و ساختار معتبر باشد.' );
		}

		$host_lower = strtolower( (string) $host );

		// مسدودسازی آدرس‌های IP مستقیم و هاست‌های داخلی/محلی
		if ( filter_var( $host_lower, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'gharoon_blocked_ip', 'استفاده از آدرس IP مستقیم در API اختصاصی مجاز نیست.' );
		}

		if ( 'localhost' === $host_lower || preg_match( '/\.(local|internal|localhost|lan|home)$/i', $host_lower ) ) {
			return new WP_Error( 'gharoon_blocked_host', 'مقصدهای داخلی و محلی در API اختصاصی مجاز نیستند.' );
		}

		$allowed_hosts = apply_filters( 'gharoon_custom_api_allowed_hosts', array() );
		if ( is_array( $allowed_hosts ) && ! empty( $allowed_hosts ) ) {
			$normalized_allowed = array_map( 'strtolower', array_filter( $allowed_hosts, 'is_string' ) );
			if ( ! in_array( $host_lower, $normalized_allowed, true ) ) {
				return new WP_Error( 'gharoon_host_not_allowed', 'دامنه API اختصاصی در فهرست مقصدهای مجاز نیست.' );
			}
		}

		return $url;
	}

	/**
	 * دریافت قیمت‌ها از API دلخواه (مثلاً API ایرانی یا اختصاصی)
	 *
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function fetch_custom_api( $settings ) {
		$url = self::validate_custom_api_url( $settings['custom_api_url'] ?? '' );
		if ( is_wp_error( $url ) ) {
			return array( 'error' => $url->get_error_message() );
		}

		$args = array(
			'timeout'            => 5,
			'reject_unsafe_urls' => true,
			'headers'            => array(
				'Accept' => 'application/json',
			),
		);

		if ( ! empty( $settings['custom_api_key'] ) && ! empty( $settings['custom_api_header'] ) ) {
			$header_name = sanitize_text_field( (string) $settings['custom_api_header'] );
			$forbidden   = array( 'host', 'content-length', 'transfer-encoding', 'connection', 'cookie' );
			if ( preg_match( '/^[A-Za-z0-9-]+$/', $header_name ) && ! in_array( strtolower( $header_name ), $forbidden, true ) ) {
				$args['headers'][ $header_name ] = sanitize_text_field( (string) $settings['custom_api_key'] );
			}
		}

		$response = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'error' => $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return array( 'error' => sprintf( 'خطای HTTP %d از API اختصاصی', $code ) );
		}

		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $json ) ) {
			return array( 'error' => 'خروجی API اختصاصی JSON معتبر نیست.' );
		}

		return $this->build_custom_api_payload( $json, $settings );
	}

	/**
	 * اعتبارسنجی مستقل هر دارایی در خروجی Custom API و اعمال سیاست داده ناقص
	 *
	 * @param array $json     آرایه JSON دریافت‌شده
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function build_custom_api_payload( $json, $settings ) {
		$last_known  = get_option( self::LAST_KNOWN_OPTION );
		$values      = array();
		$valid_count = 0;
		$missing     = array();

		foreach ( self::ASSET_KEYS as $key ) {
			$path      = trim( (string) ( $settings[ 'path_' . $key ] ?? '' ) );
			$is_shown  = ! empty( $settings[ 'show_' . $key ] );
			$extracted = '' !== $path ? $this->extract_by_dot_path( $json, $path ) : null;
			$validated = null !== $extracted ? self::validate_asset_price( $key, $extracted ) : null;

			if ( null !== $validated ) {
				$values[ $key ] = $validated;
				$valid_count++;
				continue;
			}

			// دارایی نمایشی با مسیر تعریف‌شده اگر در JSON نامعتبر/غایب باشد، داده ناقص محسوب می‌شود
			if ( $is_shown && '' !== $path ) {
				$missing[] = $key;
			}

			$fallback_val   = is_array( $last_known ) ? self::validate_asset_price( $key, $last_known[ $key ] ?? null ) : null;
			$values[ $key ] = null !== $fallback_val ? $fallback_val : 0;
		}

		if ( 0 === $valid_count || ! self::has_valid_asset_price( $values, $settings ) ) {
			return array( 'error' => 'هیچ‌کدام از کلیدهای JSON معتبر در پاسخ API پیدا نشدند.' );
		}

		$is_partial = ! empty( $missing );

		return array(
			'gold_18k'        => $values['gold_18k'],
			'coin'            => $values['coin'],
			'silver'          => $values['silver'],
			'usd'             => $values['usd'],
			'btc'             => $values['btc'],
			'source'          => 'custom_api',
			'updated_at'      => time(),
			'is_fallback'     => $is_partial,
			'status'          => $is_partial ? 'delayed' : 'live',
			'partial_missing' => $missing,
			'warning'         => $is_partial ? 'برخی از کلیدهای قیمت در پاسخ API اختصاصی یافت نشدند یا نامعتبر بودند.' : '',
			'error'           => '',
		);
	}

	/**
	 * خواندن مقدار از آرایه تو در تو با مسیر نقطه‌ای (مثل data.gold.price)
	 *
	 * @param array  $data آرایه JSON
	 * @param string $path مسیر کلید
	 * @return float|null
	 */
	private function extract_by_dot_path( $data, $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return null;
		}

		$segments = explode( '.', $path );
		$current  = $data;

		foreach ( $segments as $segment ) {
			if ( is_array( $current ) && array_key_exists( $segment, $current ) ) {
				$current = $current[ $segment ];
			} else {
				return null;
			}
		}

		$parsed = $this->parse_numeric_price( $current );
		return ( null !== $parsed && $parsed > 0 ) ? $parsed : null;
	}

	/**
	 * پارس ایمن عدد قیمت با پشتیبانی از ارقام فارسی/عربی و جداکننده هزارگان
	 *
	 * @param mixed $raw مقدار خام
	 * @return float|null
	 */
	private function parse_numeric_price( $raw ) {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$val = (float) $raw;
			return is_finite( $val ) ? $val : null;
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$normalized = self::to_english_digits( $raw );
		$normalized = str_replace( array( ',', '،', ' ', "\xC2\xA0" ), '', trim( $normalized ) );

		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return null;
		}

		$val = floatval( $normalized );
		return is_finite( $val ) ? $val : null;
	}

	/**
	 * دریافت قیمت‌های دستی از تنظیمات
	 *
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function get_manual_prices( $settings ) {
		return array(
			'gold_18k'    => self::validate_asset_price( 'gold_18k', $settings['manual_gold_18k'] ?? 0 ) ?? 0,
			'coin'        => self::validate_asset_price( 'coin', $settings['manual_coin'] ?? 0 ) ?? 0,
			'silver'      => self::validate_asset_price( 'silver', $settings['manual_silver'] ?? 0 ) ?? 0,
			'usd'         => self::validate_asset_price( 'usd', $settings['manual_usd'] ?? 0 ) ?? 0,
			'btc'         => self::validate_asset_price( 'btc', $settings['manual_btc'] ?? 0 ) ?? 0,
			'source'      => 'manual',
			'updated_at'  => time(),
			'is_fallback' => false,
			'error'       => '',
		);
	}

	/**
	 * تبدیل واحد تومان به ریال در صورت انتخاب ریال در تنظیمات
	 *
	 * @param array $data     داده‌های قیمت
	 * @param array $settings تنظیمات پلاگین
	 * @return array
	 */
	private function apply_currency_unit( $data, $settings ) {
		$multiplier = ( 'rial' === ( $settings['currency'] ?? 'toman' ) ) ? 10 : 1;
		$unit_label = ( 'rial' === ( $settings['currency'] ?? 'toman' ) ) ? 'ریال' : 'تومان';

		foreach ( self::ASSET_KEYS as $key ) {
			$valid        = self::validate_asset_price( $key, $data[ $key ] ?? 0 );
			$data[ $key ] = null !== $valid ? round( $valid * $multiplier ) : 0.0;
		}
		$data['unit_label'] = $unit_label;

		if ( ! isset( $data['changes'] ) || ! is_array( $data['changes'] ) ) {
			$data['changes'] = array();
		}
		if ( ! isset( $data['history'] ) || ! is_array( $data['history'] ) ) {
			$data = $this->attach_existing_history( $data );
		}

		$data['status'] = self::evaluate_data_status( $data, $settings );

		return $data;
	}

	/**
	 * دریافت بازه مجاز قیمت (بر حسب تومان) برای اعتبارسنجی مستقل هر دارایی
	 *
	 * @param string $asset کلید دارایی
	 * @return array{min: float, max: float}
	 */
	public static function get_asset_bounds( $asset ) {
		$defaults = array(
			'gold_18k' => array( 'min' => 50000.0, 'max' => 1000000000.0 ),
			'coin'     => array( 'min' => 500000.0, 'max' => 10000000000.0 ),
			'silver'   => array( 'min' => 1000.0, 'max' => 100000000.0 ),
			'usd'      => array( 'min' => 1000.0, 'max' => 100000000.0 ),
			'btc'      => array( 'min' => 1000000.0, 'max' => 1000000000000.0 ),
		);

		$bounds = $defaults[ $asset ] ?? array( 'min' => 1.0, 'max' => 1000000000000.0 );
		$bounds = apply_filters( 'gharoon_asset_price_bounds', $bounds, $asset );

		$min = isset( $bounds['min'] ) && is_numeric( $bounds['min'] ) ? max( 1.0, floatval( $bounds['min'] ) ) : 1.0;
		$max = isset( $bounds['max'] ) && is_numeric( $bounds['max'] ) ? max( $min, floatval( $bounds['max'] ) ) : 1000000000000.0;

		return array(
			'min' => $min,
			'max' => $max,
		);
	}

	/**
	 * اعتبارسنجی مستقل یک دارایی و برگرداندن مقدار معتبر یا null
	 *
	 * @param string $asset کلید دارایی
	 * @param mixed  $value مقدار خام
	 * @return float|null
	 */
	public static function validate_asset_price( $asset, $value ) {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return null;
		}

		$val = floatval( $value );
		if ( ! is_finite( $val ) || $val <= 0 ) {
			return null;
		}

		$bounds = self::get_asset_bounds( $asset );
		if ( $val < $bounds['min'] || $val > $bounds['max'] ) {
			return null;
		}

		return $val;
	}

	/**
	 * بررسی وجود حداقل یک قیمت معتبر در دارایی‌های قابل نمایش
	 *
	 * @param array $data     داده‌های قیمت (به تومان)
	 * @param array $settings تنظیمات پلاگین
	 * @return bool
	 */
	public static function has_valid_asset_price( $data, $settings = array() ) {
		if ( ! is_array( $data ) ) {
			return false;
		}

		$has_visibility_flags = false;
		foreach ( self::ASSET_KEYS as $key ) {
			if ( array_key_exists( 'show_' . $key, $settings ) ) {
				$has_visibility_flags = true;
				break;
			}
		}

		foreach ( self::ASSET_KEYS as $key ) {
			if ( $has_visibility_flags && empty( $settings[ 'show_' . $key ] ) ) {
				continue;
			}
			if ( null !== self::validate_asset_price( $key, $data[ $key ] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * دریافت آستانه تازگی داده (بر حسب ثانیه) برای هر منبع قیمت
	 *
	 * @param string $source   نام منبع
	 * @param array  $settings تنظیمات پلاگین
	 * @return int
	 */
	public static function get_freshness_threshold( $source, $settings = array() ) {
		switch ( $source ) {
			case 'international':
				$threshold = 600;
				break;

			case 'tgju':
			case 'custom_api':
			default:
				$threshold = 360;
				break;
		}

		return max( 60, absint( apply_filters( 'gharoon_freshness_threshold', $threshold, $source, $settings ) ) );
	}

	/**
	 * ارزیابی وضعیت واقعی داده بر اساس منبع، کامل بودن و سن واقعی (updated_at)
	 *
	 * @param array $data     داده‌های قیمت
	 * @param array $settings تنظیمات پلاگین
	 * @return string live | delayed | unavailable
	 */
	public static function evaluate_data_status( $data, $settings = array() ) {
		$has_visibility_flags = false;
		foreach ( self::ASSET_KEYS as $key ) {
			if ( array_key_exists( 'show_' . $key, $settings ) ) {
				$has_visibility_flags = true;
				break;
			}
		}

		$has_any_price = false;
		foreach ( self::ASSET_KEYS as $key ) {
			if ( $has_visibility_flags && empty( $settings[ 'show_' . $key ] ) ) {
				continue;
			}
			$val = floatval( $data[ $key ] ?? 0 );
			if ( is_finite( $val ) && $val > 0 ) {
				$has_any_price = true;
				break;
			}
		}

		$updated_at = intval( $data['updated_at'] ?? 0 );
		if ( ! $has_any_price || $updated_at <= 0 ) {
			return 'unavailable';
		}

		$source = (string) ( $data['source'] ?? '' );
		if ( 'manual' === $source ) {
			return 'delayed';
		}

		if ( ! empty( $data['is_fallback'] ) ) {
			return 'delayed';
		}

		$age       = max( 0, time() - $updated_at );
		$threshold = self::get_freshness_threshold( $source, $settings );

		return ( $age <= $threshold ) ? 'live' : 'delayed';
	}

	/**
	 * دریافت متادیتای وضعیت داده (Live / Delayed / Unavailable)
	 *
	 * @param string $status وضعیت داده
	 * @return array
	 */
	public static function get_status_meta( $status ) {
		switch ( $status ) {
			case 'live':
				return array(
					'status' => 'live',
					'label'  => 'زنده',
					'title'  => 'دریافت موفق و تازه از منبع قیمت',
					'class'  => 'gharoon-status-live',
				);

			case 'delayed':
				return array(
					'status' => 'delayed',
					'label'  => 'با تأخیر',
					'title'  => 'نمایش آخرین داده معتبر ذخیره‌شده',
					'class'  => 'gharoon-status-delayed',
				);

			case 'unavailable':
			default:
				return array(
					'status' => 'unavailable',
					'label'  => 'ناموجود',
					'title'  => 'هیچ داده معتبر قابل استفاده‌ای از منبع در دسترس نیست',
					'class'  => 'gharoon-status-unavailable',
				);
		}
	}

	/**
	 * ثبت تاریخچه قیمت‌ها و محاسبه درصد تغییر برای اسپارک‌لاین
	 *
	 * @param array $data داده‌های قیمت
	 * @return array
	 */
	private function record_history_and_changes( $data ) {
		$history = get_option( self::HISTORY_OPTION, array() );
		if ( ! is_array( $history ) ) {
			$history = array();
		}

		$changes = isset( $data['changes'] ) && is_array( $data['changes'] ) ? $data['changes'] : array();

		foreach ( self::ASSET_KEYS as $key ) {
			$val = self::validate_asset_price( $key, $data[ $key ] ?? null );
			if ( null === $val ) {
				continue;
			}

			if ( ! isset( $history[ $key ] ) || ! is_array( $history[ $key ] ) ) {
				$history[ $key ] = array();
			}

			$count = count( $history[ $key ] );
			$last  = $count > 0 ? floatval( $history[ $key ][ $count - 1 ] ) : null;

			if ( ! isset( $changes[ $key ] ) ) {
				if ( null !== $last && $last > 0 ) {
					$changes[ $key ] = round( ( ( $val - $last ) / $last ) * 100, 2 );
				} else {
					$changes[ $key ] = 0.0;
				}
			}

			// ثبت نقطه جدید در تاریخچه (حداکثر ۱۵ نقطه اخیر)
			$history[ $key ][] = $val;
			if ( count( $history[ $key ] ) > self::MAX_HISTORY_POINTS ) {
				$history[ $key ] = array_slice( $history[ $key ], -self::MAX_HISTORY_POINTS );
			}
		}

		update_option( self::HISTORY_OPTION, $history, false );

		$data['changes'] = $changes;
		$data['history'] = $history;

		return $data;
	}

	/**
	 * پیوست کردن تاریخچه موجود بدون ثبت نقطه جدید
	 *
	 * @param array $data داده‌های قیمت
	 * @return array
	 */
	private function attach_existing_history( $data ) {
		$history = get_option( self::HISTORY_OPTION, array() );
		$data['history'] = is_array( $history ) ? $history : array();
		if ( ! isset( $data['changes'] ) || ! is_array( $data['changes'] ) ) {
			$data['changes'] = array();
		}
		return $data;
	}

	/**
	 * تبدیل تاریخ میلادی به شمسی
	 *
	 * @param int $gy سال میلادی
	 * @param int $gm ماه میلادی
	 * @param int $gd روز میلادی
	 * @return array [سال، ماه، روز]
	 */
	public static function gregorian_to_jalali( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		$gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days  = 355666 + ( 365 * $gy ) + (int) ( ( $gy2 + 3 ) / 4 ) - (int) ( ( $gy2 + 99 ) / 100 ) + (int) ( ( $gy2 + 399 ) / 400 ) + $gd + $g_d_m[ $gm - 1 ];
		$jy    = -1595 + ( 33 * (int) ( $days / 12053 ) );
		$days %= 12053;
		$jy   += 4 * (int) ( $days / 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$jy  += (int) ( ( $days - 1 ) / 365 );
			$days = ( $days - 1 ) % 365;
		}
		if ( $days < 186 ) {
			$jm = 1 + (int) ( $days / 31 );
			$jd = 1 + ( $days % 31 );
		} else {
			$jm = 7 + (int) ( ( $days - 186 ) / 30 );
			$jd = 1 + ( ( $days - 186 ) % 30 );
		}
		return array( $jy, $jm, $jd );
	}

	/**
	 * قالب‌بندی تایم‌استمپ به تاریخ و ساعت شمسی
	 *
	 * @param int  $timestamp       زمان یونیکس (محلی وردپرس)
	 * @param bool $include_seconds نمایش ثانیه
	 * @param bool $persian_digits  تبدیل به ارقام فارسی
	 * @return string
	 */
	public static function format_jalali( $timestamp, $include_seconds = false, $persian_digits = true ) {
		$ts = intval( $timestamp );
		if ( $ts <= 0 ) {
			$ts = time();
		}

		$gy = (int) wp_date( 'Y', $ts );
		$gm = (int) wp_date( 'n', $ts );
		$gd = (int) wp_date( 'j', $ts );

		list( $jy, $jm, $jd ) = self::gregorian_to_jalali( $gy, $gm, $gd );

		$time_fmt  = $include_seconds ? 'H:i:s' : 'H:i';
		$formatted = sprintf( '%04d/%02d/%02d - %s', $jy, $jm, $jd, wp_date( $time_fmt, $ts ) );

		return $persian_digits ? self::to_persian_digits( $formatted ) : $formatted;
	}

	/**
	 * قالب‌بندی درصد تغییر قیمت همراه با فلش
	 *
	 * @param float $pct            درصد تغییر
	 * @param bool  $persian_digits تبدیل به ارقام فارسی
	 * @return array ['text' => string, 'class' => string]
	 */
	public static function format_change( $pct, $persian_digits = true ) {
		$val = round( floatval( $pct ), 2 );
		if ( $val > 0 ) {
			$arrow = '▲';
			$cls   = 'gharoon-up';
			$num   = '+' . number_format( $val, 2, '.', '' ) . '٪';
		} elseif ( $val < 0 ) {
			$arrow = '▼';
			$cls   = 'gharoon-down';
			$num   = '-' . number_format( abs( $val ), 2, '.', '' ) . '٪';
		} else {
			$arrow = '•';
			$cls   = 'gharoon-flat';
			$num   = '0.00٪';
		}

		$text = $arrow . ' ' . $num;
		if ( $persian_digits ) {
			$text = self::to_persian_digits( $text );
		}

		return array(
			'text'  => $text,
			'class' => $cls,
		);
	}

	/**
	 * قالب‌بندی عدد قیمت برای نمایش
	 *
	 * @param float $amount   مبلغ
	 * @param array $settings تنظیمات پلاگین
	 * @return string
	 */
	public static function format_price( $amount, $settings ) {
		$val = floatval( $amount );
		if ( $val <= 0 ) {
			return '—';
		}

		$formatted = number_format( $val, 0, '.', ',' );
		if ( ! empty( $settings['persian_digits'] ) ) {
			return self::to_persian_digits( $formatted );
		}
		return $formatted;
	}

	/**
	 * تبدیل ارقام انگلیسی به فارسی
	 *
	 * @param string $input رشته ورودی
	 * @return string
	 */
	public static function to_persian_digits( $input ) {
		$en = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );
		$fa = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
		return str_replace( $en, $fa, (string) $input );
	}

	/**
	 * تبدیل ارقام فارسی و عربی به انگلیسی
	 *
	 * @param string $input رشته ورودی
	 * @return string
	 */
	public static function to_english_digits( $input ) {
		$fa = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '٫' );
		$en = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.' );
		return str_replace( $fa, $en, (string) $input );
	}
}

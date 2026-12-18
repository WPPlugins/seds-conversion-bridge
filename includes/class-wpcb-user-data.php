<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Visitor & customer identity helpers for Meta CAPI Event Match Quality (EMQ).
 *
 * @package WP_Conversion_Bridge
 */
final class WPCB_User_Data {
	/** @var WPCB_Settings */
	private $settings;

	public function __construct( WPCB_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Initialize first-party attribution & visitor cookies early on init.
	 */
	public function maybe_capture_fbclid() {
		if ( ! WPCB_Bridge::instance()->should_track_current_visitor() ) {
			return;
		}

		$secure = is_ssl();
		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		// 1. Capture or refresh ?fbclid= into first-party _fbc cookie whenever a new click ID arrives.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public landing URL attribution parameter.
		if ( $this->settings->is_enabled( 'capture_fbclid_cookie' ) && ! empty( $_GET['fbclid'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$fbclid = sanitize_text_field( wp_unslash( $_GET['fbclid'] ) );
			if ( preg_match( '/^[A-Za-z0-9._-]{6,200}$/', $fbclid ) ) {
				$existing_fbc = isset( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '';
				if ( '' === $existing_fbc || ! str_ends_with( $existing_fbc, '.' . $fbclid ) ) {
					$fbc = 'fb.1.' . (int) round( microtime( true ) * 1000 ) . '.' . $fbclid;
					$this->set_first_party_cookie( '_fbc', $fbc, 90 * DAY_IN_SECONDS, $path, $domain, $secure );
				}
			}
		}

		// 2. Ensure first-party _fbp exists before async fbevents.js runs (Meta adopts matching format).
		if ( empty( $_COOKIE['_fbp'] ) ) {
			try {
				$rand = (string) random_int( 1000000000, 9999999999 );
			} catch ( Exception $e ) {
				$rand = (string) wp_rand( 1000000000, 9999999999 );
			}
			$fbp = 'fb.1.' . (int) round( microtime( true ) * 1000 ) . '.' . $rand;
			$this->set_first_party_cookie( '_fbp', $fbp, 90 * DAY_IN_SECONDS, $path, $domain, $secure );
		}

		// 3. Ensure persistent first-party guest visitor ID for external_id continuity.
		if ( empty( $_COOKIE['_wpcb_vid'] ) ) {
			$vid = str_replace( '-', '', wp_generate_uuid4() );
			$this->set_first_party_cookie( '_wpcb_vid', $vid, 365 * DAY_IN_SECONDS, $path, $domain, $secure );
		}
	}

	private function set_first_party_cookie( $name, $value, $ttl, $path, $domain, $secure, $httponly = false ) {
		if ( ! headers_sent() ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => time() + $ttl,
					'path'     => $path,
					'domain'   => $domain,
					'secure'   => $secure,
					'httponly' => (bool) $httponly,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ $name ] = $value;
	}

	/**
	 * Persist already SHA-256 hashed profile fields for consented returning visitors (no raw PII stored).
	 *
	 * @param array $ud CAPI user_data array containing hashed entries.
	 */
	public function persist_hashed_profile( $ud ) {
		if ( ! is_array( $ud ) || ! $this->settings->live() ) {
			return;
		}
		if ( class_exists( 'WPCB_Bridge' ) ) {
			$bridge = WPCB_Bridge::instance();
			if ( $bridge->is_excluded_user() || ! $bridge->has_consent() ) {
				return;
			}
		}

		$allowed = array( 'em', 'ph', 'fn', 'ln', 'ct', 'st', 'zp', 'country' );
		$clean   = $this->read_hashed_profile();
		$changed = false;

		foreach ( $allowed as $key ) {
			if ( empty( $ud[ $key ] ) || ! is_array( $ud[ $key ] ) ) {
				continue;
			}
			$hash = strtolower( trim( (string) $ud[ $key ][0] ) );
			if ( preg_match( '/^[a-f0-9]{64}$/', $hash ) && ( $clean[ $key ] ?? '' ) !== $hash ) {
				$clean[ $key ] = $hash;
				$changed       = true;
			}
		}

		if ( ! $changed || empty( $clean ) ) {
			return;
		}

		$payload = base64_encode( wp_json_encode( $clean ) );
		$sig     = substr( hash_hmac( 'sha256', 'wpcb_uh|' . $payload, wp_salt( 'auth' ) ), 0, 20 );
		$cookie  = $sig . '.' . $payload;
		$path    = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$domain  = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
		$this->set_first_party_cookie( '_wpcb_uh', $cookie, 90 * DAY_IN_SECONDS, $path, $domain, is_ssl(), true );
	}

	/**
	 * Read and verify returning consented guest SHA-256 profile hashes.
	 *
	 * @return array<string, string>
	 */
	public function read_hashed_profile() {
		if ( empty( $_COOKIE['_wpcb_uh'] ) ) {
			return array();
		}
		if ( class_exists( 'WPCB_Bridge' ) && ! WPCB_Bridge::instance()->has_consent() ) {
			return array();
		}
		$raw = sanitize_text_field( wp_unslash( $_COOKIE['_wpcb_uh'] ) );
		if ( false === strpos( $raw, '.' ) || strlen( $raw ) > 1500 ) {
			return array();
		}
		list( $sig, $payload ) = explode( '.', $raw, 2 );
		$expected              = substr( hash_hmac( 'sha256', 'wpcb_uh|' . $payload, wp_salt( 'auth' ) ), 0, 20 );
		if ( ! hash_equals( $expected, $sig ) ) {
			return array();
		}
		$decoded = json_decode( (string) base64_decode( $payload, true ), true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$allowed = array( 'em', 'ph', 'fn', 'ln', 'ct', 'st', 'zp', 'country' );
		$out     = array();
		foreach ( $allowed as $key ) {
			if ( ! empty( $decoded[ $key ] ) && is_string( $decoded[ $key ] ) && preg_match( '/^[a-f0-9]{64}$/', $decoded[ $key ] ) ) {
				$out[ $key ] = $decoded[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Build normalized, SHA-256 hashed user_data from the current HTTP request, session, and user.
	 */
	public function from_request( $override_fbp = '', $override_fbc = '', $override_vid = '' ) {
		$ud = array();

		$cookie_fbp = isset( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '';
		$fbp        = $this->valid_fb_cookie( $override_fbp ?: $cookie_fbp );
		if ( $fbp ) {
			$ud['fbp'] = $fbp;
		}
		$cookie_fbc = isset( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '';
		$fbc        = $this->valid_fb_cookie( $override_fbc ?: $cookie_fbc );
		if ( $fbc ) {
			$ud['fbc'] = $fbc;
		}

		$ip = $this->client_ip();
		if ( $ip ) {
			$ud['client_ip_address'] = $ip;
		}

		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$ud['client_user_agent'] = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 );
		}

		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( $user && $user->ID ) {
				$ud = $this->merge_wp_user( $ud, $user );
			}
		}

		if ( function_exists( 'WC' ) && WC()->customer ) {
			$c  = WC()->customer;
			$ud = $this->merge_raw_contact(
				$ud,
				array(
					'email'      => $c->get_billing_email(),
					'phone'      => $c->get_billing_phone(),
					'first_name' => $c->get_billing_first_name(),
					'last_name'  => $c->get_billing_last_name(),
					'city'       => $c->get_billing_city(),
					'state'      => $c->get_billing_state(),
					'postcode'   => $c->get_billing_postcode(),
					'country'    => $c->get_billing_country(),
				)
			);
		}

		// Fallback to returning consented guest SHA-256 profile hashes (no overwriting).
		foreach ( $this->read_hashed_profile() as $hkey => $hval ) {
			if ( empty( $ud[ $hkey ] ) ) {
				$ud[ $hkey ] = array( $hval );
			}
		}

		// Fallback to guest visitor ID for external_id if not already set from logged-in user.
		if ( empty( $ud['external_id'] ) ) {
			$cookie_vid = isset( $_COOKIE['_wpcb_vid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_wpcb_vid'] ) ) : '';
			$vid        = $this->valid_visitor_id( $override_vid ?: $cookie_vid );
			if ( $vid ) {
				$this->add_hashed_field( $ud, 'external_id', $vid );
			}
		}

		// Fallback to GeoIP / Cloudflare country header when billing country is not yet known.
		if ( empty( $ud['country'] ) ) {
			$geo_country = $this->detect_geo_country( $ip );
			if ( $geo_country ) {
				$this->add_hashed_field( $ud, 'country', strtolower( $geo_country ) );
			}
		}

		return $ud;
	}

	/**
	 * Return already-hashed Advanced Matching fields for browser fbq('init', id, userData).
	 * No raw PII is exposed to frontend HTML.
	 */
	public function browser_advanced_matching() {
		$ud  = $this->from_request();
		$out = array();
		foreach ( array( 'em', 'ph', 'fn', 'ln', 'ct', 'st', 'zp', 'country', 'external_id' ) as $key ) {
			if ( ! empty( $ud[ $key ] ) && is_array( $ud[ $key ] ) ) {
				$out[ $key ] = (string) $ud[ $key ][0];
			}
		}
		return $out;
	}

	/**
	 * Merge sanitized raw contact fields into CAPI user_data without overwriting existing values.
	 */
	public function merge_raw_contact( $ud, $contact ) {
		if ( ! is_array( $contact ) ) {
			return $ud;
		}
		$country_iso = strtoupper( trim( (string) ( $contact['country'] ?? '' ) ) );

		if ( empty( $ud['em'] ) && ! empty( $contact['email'] ) ) {
			$email = strtolower( trim( sanitize_email( (string) $contact['email'] ) ) );
			if ( is_email( $email ) ) {
				$ud['em'] = array( hash( 'sha256', $email ) );
			}
		}
		if ( empty( $ud['ph'] ) && ! empty( $contact['phone'] ) ) {
			$phone = $this->normalize_phone( (string) $contact['phone'], $country_iso );
			if ( $phone ) {
				$ud['ph'] = array( hash( 'sha256', $phone ) );
			}
		}
		if ( empty( $ud['fn'] ) && ! empty( $contact['first_name'] ) ) {
			$this->add_hashed_field( $ud, 'fn', $this->normalize_text( $contact['first_name'] ) );
		}
		if ( empty( $ud['ln'] ) && ! empty( $contact['last_name'] ) ) {
			$this->add_hashed_field( $ud, 'ln', $this->normalize_text( $contact['last_name'] ) );
		}
		if ( empty( $ud['ct'] ) && ! empty( $contact['city'] ) ) {
			$this->add_hashed_field( $ud, 'ct', $this->normalize_city( $contact['city'] ) );
		}
		if ( empty( $ud['st'] ) && ! empty( $contact['state'] ) ) {
			$this->add_hashed_field( $ud, 'st', $this->normalize_text( $contact['state'] ) );
		}
		if ( empty( $ud['zp'] ) && ! empty( $contact['postcode'] ) ) {
			$this->add_hashed_field( $ud, 'zp', $this->normalize_zip( $contact['postcode'] ) );
		}
		if ( empty( $ud['country'] ) && preg_match( '/^[A-Z]{2}$/', $country_iso ) ) {
			$this->add_hashed_field( $ud, 'country', strtolower( $country_iso ) );
		}
		return $ud;
	}

	/**
	 * Build normalized, SHA-256 hashed user_data from a WooCommerce order.
	 */
	public function from_order( $order ) {
		$ud = array();

		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( is_email( $email ) ) {
			$ud['em'] = array( hash( 'sha256', $email ) );
		}

		$country_iso = strtoupper( trim( (string) $order->get_billing_country() ) );
		if ( ! preg_match( '/^[A-Z]{2}$/', $country_iso ) && method_exists( $order, 'get_shipping_country' ) ) {
			$country_iso = strtoupper( trim( (string) $order->get_shipping_country() ) );
		}

		$raw_phone = (string) $order->get_billing_phone();
		if ( '' === trim( $raw_phone ) && method_exists( $order, 'get_shipping_phone' ) ) {
			$raw_phone = (string) $order->get_shipping_phone();
		}
		$phone = $this->normalize_phone( $raw_phone, $country_iso );
		if ( $phone ) {
			$ud['ph'] = array( hash( 'sha256', $phone ) );
		}

		$first_name = $this->normalize_text( $order->get_billing_first_name() );
		if ( '' === $first_name && method_exists( $order, 'get_shipping_first_name' ) ) {
			$first_name = $this->normalize_text( $order->get_shipping_first_name() );
		}
		$last_name = $this->normalize_text( $order->get_billing_last_name() );
		if ( '' === $last_name && method_exists( $order, 'get_shipping_last_name' ) ) {
			$last_name = $this->normalize_text( $order->get_shipping_last_name() );
		}
		if ( '' === $last_name && '' !== $first_name && false !== strpos( $first_name, ' ' ) ) {
			$name_parts = explode( ' ', $first_name, 2 );
			$first_name = trim( $name_parts[0] );
			$last_name  = trim( $name_parts[1] );
		}
		$this->add_hashed_field( $ud, 'fn', $first_name );
		$this->add_hashed_field( $ud, 'ln', $last_name );

		$city = $this->normalize_city( $order->get_billing_city() );
		if ( '' === $city && method_exists( $order, 'get_shipping_city' ) ) {
			$city = $this->normalize_city( $order->get_shipping_city() );
		}
		$state = $this->normalize_text( $order->get_billing_state() );
		if ( '' === $state && method_exists( $order, 'get_shipping_state' ) ) {
			$state = $this->normalize_text( $order->get_shipping_state() );
		}
		$zip = $this->normalize_zip( $order->get_billing_postcode() );
		if ( '' === $zip && method_exists( $order, 'get_shipping_postcode' ) ) {
			$zip = $this->normalize_zip( $order->get_shipping_postcode() );
		}
		$this->add_hashed_field( $ud, 'ct', $city );
		$this->add_hashed_field( $ud, 'st', $state );
		$this->add_hashed_field( $ud, 'zp', $zip );
		if ( preg_match( '/^[A-Z]{2}$/', $country_iso ) ) {
			$this->add_hashed_field( $ud, 'country', strtolower( $country_iso ) );
		}

		$customer_id = (int) $order->get_customer_id();
		$vid         = $this->valid_visitor_id( (string) $order->get_meta( '_wpcb_vid' ) );
		if ( ! $vid && ! is_admin() && ! empty( $_COOKIE['_wpcb_vid'] ) ) {
			$vid = $this->valid_visitor_id( sanitize_text_field( wp_unslash( $_COOKIE['_wpcb_vid'] ) ) );
		}
		if ( $customer_id > 0 ) {
			$this->add_hashed_field( $ud, 'external_id', (string) $customer_id );
		} elseif ( $vid ) {
			$this->add_hashed_field( $ud, 'external_id', $vid );
		} elseif ( is_email( $email ) ) {
			$this->add_hashed_field( $ud, 'external_id', $email );
		}

		$fbp = $this->valid_fb_cookie( (string) $order->get_meta( '_wpcb_fbp' ) );
		if ( ! $fbp ) {
			$fbp = $this->valid_fb_cookie( (string) $order->get_meta( '_nbcb_fbp' ) );
		}
		if ( ! $fbp && ! is_admin() && ! empty( $_COOKIE['_fbp'] ) ) {
			$fbp = $this->valid_fb_cookie( sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) );
		}
		if ( $fbp ) {
			$ud['fbp'] = $fbp;
		}

		$fbc = $this->valid_fb_cookie( (string) $order->get_meta( '_wpcb_fbc' ) );
		if ( ! $fbc ) {
			$fbc = $this->valid_fb_cookie( (string) $order->get_meta( '_nbcb_fbc' ) );
		}
		if ( ! $fbc && ! is_admin() && ! empty( $_COOKIE['_fbc'] ) ) {
			$fbc = $this->valid_fb_cookie( sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) );
		}
		if ( $fbc ) {
			$ud['fbc'] = $fbc;
		}

		$ip = (string) $order->get_customer_ip_address();
		if ( $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ud['client_ip_address'] = $ip;
		} else {
			$req_ip = $this->client_ip();
			if ( $req_ip ) {
				$ud['client_ip_address'] = $req_ip;
			}
		}

		if ( empty( $ud['country'] ) ) {
			$geo_country = $this->detect_geo_country( $ud['client_ip_address'] ?? '' );
			if ( $geo_country ) {
				$this->add_hashed_field( $ud, 'country', strtolower( $geo_country ) );
			}
		}

		$agent = substr( (string) $order->get_customer_user_agent(), 0, 500 );
		if ( $agent ) {
			$ud['client_user_agent'] = $agent;
		} elseif ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$ud['client_user_agent'] = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 );
		}

		return $ud;
	}

	/**
	 * Enrich user_data from a WP_User object (used for logged-in browsing and registration).
	 */
	public function merge_wp_user( $ud, $user ) {
		if ( ! $user || empty( $user->ID ) ) {
			return $ud;
		}
		$email = strtolower( trim( (string) $user->user_email ) );
		if ( is_email( $email ) ) {
			$ud['em'] = array( hash( 'sha256', $email ) );
		}
		$this->add_hashed_field( $ud, 'fn', $this->normalize_text( $user->first_name ) );
		$this->add_hashed_field( $ud, 'ln', $this->normalize_text( $user->last_name ) );
		$this->add_hashed_field( $ud, 'external_id', (string) $user->ID );

		$billing_phone   = get_user_meta( $user->ID, 'billing_phone', true );
		$billing_country = strtoupper( trim( (string) get_user_meta( $user->ID, 'billing_country', true ) ) );
		$phone           = $this->normalize_phone( (string) $billing_phone, $billing_country );
		if ( $phone ) {
			$ud['ph'] = array( hash( 'sha256', $phone ) );
		}
		$this->add_hashed_field( $ud, 'ct', $this->normalize_city( (string) get_user_meta( $user->ID, 'billing_city', true ) ) );
		$this->add_hashed_field( $ud, 'st', $this->normalize_text( (string) get_user_meta( $user->ID, 'billing_state', true ) ) );
		$this->add_hashed_field( $ud, 'zp', $this->normalize_zip( (string) get_user_meta( $user->ID, 'billing_postcode', true ) ) );
		if ( preg_match( '/^[A-Z]{2}$/', $billing_country ) ) {
			$this->add_hashed_field( $ud, 'country', strtolower( $billing_country ) );
		}
		return $ud;
	}

	public function valid_fb_cookie( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		$val = substr( sanitize_text_field( wp_unslash( $raw ) ), 0, 220 );
		return preg_match( '/^fb\.[0-9]+\.[0-9]+\.[A-Za-z0-9._-]{1,180}$/', $val ) ? $val : '';
	}

	public function valid_visitor_id( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}
		$val = substr( sanitize_text_field( wp_unslash( $raw ) ), 0, 64 );
		return preg_match( '/^[A-Za-z0-9_-]{12,64}$/', $val ) ? $val : '';
	}

	private function detect_geo_country( $ip = '' ) {
		if ( apply_filters( 'wpcb_trust_proxy_headers', false ) && ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$cf = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) );
			if ( preg_match( '/^[A-Z]{2}$/', $cf ) && ! in_array( $cf, array( 'XX', 'T1' ), true ) ) {
				return $cf;
			}
		}
		if ( class_exists( 'WC_Geolocation' ) ) {
			$geo = WC_Geolocation::geolocate_ip( $ip );
			if ( is_array( $geo ) && ! empty( $geo['country'] ) && preg_match( '/^[A-Z]{2}$/', (string) $geo['country'] ) ) {
				return (string) $geo['country'];
			}
		}
		return '';
	}

	/**
	 * Direct TCP peer IP from REMOTE_ADDR only (never spoofable via proxy headers).
	 * Used strictly for rate limiting.
	 */
	public function peer_ip() {
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return '';
	}

	/**
	 * Client IP for Meta CAPI matching. Only trusts proxy headers if explicitly opted in via filter.
	 */
	public function client_ip() {
		if ( apply_filters( 'wpcb_trust_proxy_headers', false ) ) {
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
				$cf_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
				if ( filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
					return $cf_ip;
				}
			}
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$parts = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
				if ( ! empty( $parts[0] ) && filter_var( trim( $parts[0] ), FILTER_VALIDATE_IP ) ) {
					return trim( $parts[0] );
				}
			}
		}
		return $this->peer_ip();
	}

	public function normalize_phone( $raw_phone, $country_iso = '' ) {
		$digits = preg_replace( '/\D+/', '', (string) $raw_phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( str_starts_with( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( str_starts_with( $digits, '0' ) ) {
			$calling_code = self::calling_code_for_country( $country_iso );
			if ( '' === $calling_code ) {
				$calling_code = (string) $this->settings->get( 'default_country_code' );
			}
			if ( '' === $calling_code && function_exists( 'wc_get_base_location' ) ) {
				$base         = wc_get_base_location();
				$calling_code = self::calling_code_for_country( $base['country'] ?? '' );
			}
			if ( '' !== $calling_code ) {
				$digits = $calling_code . ltrim( $digits, '0' );
			}
		}
		return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $digits : '';
	}

	public static function calling_code_for_country( $iso ) {
		$iso = strtoupper( trim( (string) $iso ) );
		$map = array(
			'US' => '1', 'CA' => '1', 'GB' => '44', 'AU' => '61', 'NZ' => '64',
			'BD' => '880', 'IN' => '91', 'PK' => '92', 'AE' => '971', 'SA' => '966',
			'SG' => '65', 'MY' => '60', 'ID' => '62', 'PH' => '63', 'TH' => '66',
			'DE' => '49', 'FR' => '33', 'ES' => '34', 'IT' => '39', 'NL' => '31',
			'BR' => '55', 'MX' => '52', 'JP' => '81', 'KR' => '82', 'TR' => '90',
			'ZA' => '27', 'NG' => '234', 'EG' => '20',
		);
		return isset( $map[ $iso ] ) ? $map[ $iso ] : '';
	}

	private function add_hashed_field( &$ud, $key, $normalized ) {
		if ( '' !== $normalized ) {
			$ud[ $key ] = array( hash( 'sha256', $normalized ) );
		}
	}

	private function normalize_text( $value ) {
		$value = strtolower( trim( (string) $value ) );
		return preg_replace( '/\s+/', ' ', $value );
	}

	private function normalize_city( $value ) {
		$value = strtolower( trim( (string) $value ) );
		return preg_replace( '/[^a-z0-9]/', '', $value );
	}

	private function normalize_zip( $value ) {
		$value = strtolower( trim( (string) $value ) );
		return preg_replace( '/[\s-]+/', '', $value );
	}
}

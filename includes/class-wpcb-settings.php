<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, legacy migration, and organized admin UI for SEDS Conversion Bridge.
 *
 * @package WP_Conversion_Bridge
 */
final class WPCB_Settings {
	const OPTION        = 'wpcb_options';
	const LEGACY_OPTION = 'nbcb_options';
	const LOG           = 'wpcb_event_log';
	const LEGACY_LOG    = 'nbcb_event_log';

	/** @var array|null */
	private $cache = null;

	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'admin_post_wpcb_test_capi', array( $this, 'handle_test_capi' ) );
		add_action( 'admin_post_wpcb_clear_logs', array( $this, 'handle_clear_logs' ) );

		if ( defined( 'WPCB_PLUGIN_BASENAME' ) ) {
			add_filter( 'plugin_action_links_' . WPCB_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
		}
	}

	/**
	 * Add quick Settings link on the WordPress Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=wpcb' ) ) . '">' . esc_html__( 'Settings', 'seds-conversion-bridge' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Enqueue admin styles and scripts only on the plugin settings screen.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function admin_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'settings_page_wpcb', 'woocommerce_page_wpcb' ), true ) ) {
			return;
		}
		if ( defined( 'WPCB_PLUGIN_URL' ) && defined( 'WPCB_VERSION' ) ) {
			wp_enqueue_style( 'wpcb-admin', WPCB_PLUGIN_URL . 'assets/admin.css', array(), WPCB_VERSION );
			wp_enqueue_script( 'wpcb-admin', WPCB_PLUGIN_URL . 'assets/admin.js', array(), WPCB_VERSION, true );
		}
	}

	/**
	 * Migrate legacy options once if upgrading from an earlier 1.x build.
	 */
	public function maybe_migrate_legacy() {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$legacy = get_option( self::LEGACY_OPTION, false );
		if ( is_array( $legacy ) ) {
			$migrated = wp_parse_args( $legacy, $this->defaults() );
			if ( empty( $migrated['default_country_code'] ) ) {
				$migrated['default_country_code'] = $this->detect_store_calling_code();
			}
			update_option( self::OPTION, $migrated, false );
		}
	}

	public function defaults() {
		return array(
			'enabled'                 => '0',
			'exclude_admins'          => '1',
			'gtm_id'                  => '',
			'gtm_noscript'            => '0',
			'default_currency'        => 'USD',
			'meta_pixel_id'           => '',
			'meta_extra_pixel_ids'    => '',
			'meta_token'              => '',
			'meta_browser'            => '0',
			'meta_capi'               => '0',
			'enable_server_funnel'    => '1',
			'capi_delivery_mode'      => 'queue',
			'test_event_code'         => '',
			'use_sku'                 => '0',
			'product_id_prefix'       => '',
			'purchase_statuses'       => array( 'processing', 'completed' ),
			'dedupe_browser_purchase' => '1',
			'track_post_viewcontent'  => '0',
			'track_forms_lead'        => '1',
			'lead_selectors'          => '',
			'track_user_registration' => '1',
			'default_country_code'    => '',
			'capture_fbclid_cookie'   => '1',
			'consent_gate'            => '1',
			'delete_data_uninstall'   => '0',
		);
	}

	public function all() {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		$stored      = get_option( self::OPTION, array() );
		$this->cache = wp_parse_args( is_array( $stored ) ? $stored : array(), $this->defaults() );
		return $this->cache;
	}

	public function get( $key ) {
		$all = $this->all();
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	public function is_enabled( $key ) {
		return '1' === $this->get( $key );
	}

	public function live() {
		return $this->is_enabled( 'enabled' );
	}

	public function pixel_ids() {
		$ids     = array();
		$primary = trim( (string) $this->get( 'meta_pixel_id' ) );
		if ( ctype_digit( $primary ) ) {
			$ids[] = $primary;
		}
		$extra = (string) $this->get( 'meta_extra_pixel_ids' );
		if ( '' !== $extra ) {
			foreach ( preg_split( '/[\s,]+/', $extra ) as $candidate ) {
				$candidate = trim( $candidate );
				if ( ctype_digit( $candidate ) && ! in_array( $candidate, $ids, true ) ) {
					$ids[] = $candidate;
				}
			}
		}
		return $ids;
	}

	public function token() {
		if ( defined( 'WPCB_META_ACCESS_TOKEN' ) && WPCB_META_ACCESS_TOKEN ) {
			return (string) WPCB_META_ACCESS_TOKEN;
		}
		if ( defined( 'NBCB_META_ACCESS_TOKEN' ) && NBCB_META_ACCESS_TOKEN ) {
			return (string) NBCB_META_ACCESS_TOKEN;
		}
		return (string) $this->get( 'meta_token' );
	}

	public function capi_active() {
		return $this->live() && $this->is_enabled( 'meta_capi' ) && ! empty( $this->pixel_ids() ) && '' !== $this->token();
	}

	public function currency() {
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			$wc_currency = get_woocommerce_currency();
			if ( is_string( $wc_currency ) && '' !== $wc_currency ) {
				return strtoupper( $wc_currency );
			}
		}
		$configured = strtoupper( trim( (string) $this->get( 'default_currency' ) ) );
		return preg_match( '/^[A-Z]{3}$/', $configured ) ? $configured : 'USD';
	}

	public function purchase_statuses() {
		$statuses = $this->get( 'purchase_statuses' );
		if ( ! is_array( $statuses ) || empty( $statuses ) ) {
			return array( 'processing', 'completed' );
		}
		$allowed = array( 'processing', 'completed', 'on-hold' );
		$clean   = array_values( array_intersect( $allowed, array_map( 'strval', $statuses ) ) );
		return ! empty( $clean ) ? $clean : array( 'processing', 'completed' );
	}

	public function register_settings() {
		register_setting(
			'wpcb_settings',
			self::OPTION,
			array(
				'type'              => 'array',
				'show_in_rest'      => false,
				'sanitize_callback' => array( $this, 'sanitize_options' ),
			)
		);
	}

	public function sanitize_options( $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->all();
		}
		$input = is_array( $input ) ? $input : array();
		$old   = $this->all();
		$new   = $this->defaults();

		$bool_keys = array(
			'enabled',
			'exclude_admins',
			'gtm_noscript',
			'meta_browser',
			'meta_capi',
			'enable_server_funnel',
			'use_sku',
			'dedupe_browser_purchase',
			'track_post_viewcontent',
			'track_forms_lead',
			'track_user_registration',
			'capture_fbclid_cookie',
			'consent_gate',
			'delete_data_uninstall',
		);
		foreach ( $bool_keys as $k ) {
			$new[ $k ] = ! empty( $input[ $k ] ) ? '1' : '0';
		}

		$gtm           = strtoupper( trim( sanitize_text_field( wp_unslash( $input['gtm_id'] ?? '' ) ) ) );
		$new['gtm_id'] = preg_match( '/^GTM-[A-Z0-9]+$/', $gtm ) ? $gtm : '';

		$curr                    = strtoupper( trim( sanitize_text_field( wp_unslash( $input['default_currency'] ?? 'USD' ) ) ) );
		$new['default_currency'] = preg_match( '/^[A-Z]{3}$/', $curr ) ? $curr : 'USD';

		$pixel                = trim( sanitize_text_field( wp_unslash( $input['meta_pixel_id'] ?? '' ) ) );
		$new['meta_pixel_id'] = ctype_digit( $pixel ) ? $pixel : '';

		$extra_raw = sanitize_text_field( wp_unslash( $input['meta_extra_pixel_ids'] ?? '' ) );
		$extra_ids = array();
		foreach ( preg_split( '/[\s,]+/', $extra_raw ) as $part ) {
			$part = trim( $part );
			if ( ctype_digit( $part ) && $part !== $new['meta_pixel_id'] && ! in_array( $part, $extra_ids, true ) ) {
				$extra_ids[] = $part;
			}
		}
		$new['meta_extra_pixel_ids'] = implode( ', ', $extra_ids );

		$mode                      = sanitize_key( wp_unslash( $input['capi_delivery_mode'] ?? 'queue' ) );
		$new['capi_delivery_mode'] = in_array( $mode, array( 'queue', 'immediate' ), true ) ? $mode : 'queue';

		$new['test_event_code']   = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) sanitize_text_field( wp_unslash( $input['test_event_code'] ?? '' ) ) );
		$new['product_id_prefix'] = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) sanitize_text_field( wp_unslash( $input['product_id_prefix'] ?? '' ) ) );
		$new['lead_selectors']    = sanitize_text_field( wp_unslash( $input['lead_selectors'] ?? '' ) );

		$cc                          = preg_replace( '/\D+/', '', (string) sanitize_text_field( wp_unslash( $input['default_country_code'] ?? '' ) ) );
		$new['default_country_code'] = ( strlen( $cc ) >= 1 && strlen( $cc ) <= 4 ) ? $cc : '';

		$allowed_statuses = array( 'processing', 'completed', 'on-hold' );
		$submitted_status = isset( $input['purchase_statuses'] ) && is_array( $input['purchase_statuses'] )
			? array_map( 'sanitize_key', wp_unslash( $input['purchase_statuses'] ) )
			: array();
		$filtered_status          = array_values( array_intersect( $allowed_statuses, $submitted_status ) );
		$new['purchase_statuses'] = ! empty( $filtered_status ) ? $filtered_status : array( 'processing', 'completed' );

		$new['meta_token'] = empty( $input['meta_token'] )
			? (string) $old['meta_token']
			: sanitize_text_field( wp_unslash( $input['meta_token'] ) );
		if ( ! empty( $input['clear_token'] ) ) {
			$new['meta_token'] = '';
		}

		$this->cache = $new;
		return $new;
	}

	public function admin_menu() {
		add_options_page(
			__( 'SEDS Conversion Bridge', 'seds-conversion-bridge' ),
			__( 'Conversion Bridge', 'seds-conversion-bridge' ),
			'manage_options',
			'wpcb',
			array( $this, 'render_admin_page' )
		);

		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page(
				'woocommerce',
				__( 'SEDS Conversion Bridge', 'seds-conversion-bridge' ),
				__( 'Conversion Bridge', 'seds-conversion-bridge' ),
				'manage_options',
				'wpcb',
				array( $this, 'render_admin_page' )
			);
		}
	}

	public function handle_test_capi() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpcb_test_capi' ) ) {
			wp_die( esc_html__( 'Not authorized', 'seds-conversion-bridge' ) );
		}
		if ( ! $this->capi_active() || ! $this->get( 'test_event_code' ) ) {
			wp_safe_redirect( admin_url( 'options-general.php?page=wpcb&tab=diagnostics&wpcb_notice=not_configured' ) );
			exit;
		}
		$capi  = new WPCB_CAPI( $this );
		$event = array(
			'event_name'       => 'PageView',
			'event_time'       => time(),
			'event_id'         => 'wpcb_test_' . wp_generate_uuid4(),
			'action_source'    => 'website',
			'event_source_url' => home_url( '/' ),
			'user_data'        => array(
				'external_id' => array( hash( 'sha256', 'wpcb-connectivity-test' ) ),
			),
		);
		$ok    = $capi->send( $event );
		wp_safe_redirect( admin_url( 'options-general.php?page=wpcb&tab=diagnostics&wpcb_notice=' . ( $ok ? 'test_sent' : 'test_failed' ) ) );
		exit;
	}

	public function handle_clear_logs() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpcb_clear_logs' ) ) {
			wp_die( esc_html__( 'Not authorized', 'seds-conversion-bridge' ) );
		}
		delete_option( self::LOG );
		wp_safe_redirect( admin_url( 'options-general.php?page=wpcb&tab=diagnostics&wpcb_notice=logs_cleared' ) );
		exit;
	}

	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o          = $this->all();
		$woo_active = class_exists( 'WooCommerce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation parameter.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		if ( ! in_array( $active_tab, array( 'settings', 'diagnostics', 'guide' ), true ) ) {
			$active_tab = 'settings';
		}

		echo '<div class="wrap wpcb-wrap">';
		$this->render_header_banner( $o, $woo_active );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice query parameter.
		if ( isset( $_GET['wpcb_notice'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notice = sanitize_key( wp_unslash( $_GET['wpcb_notice'] ) );
			$msg    = array(
				'not_configured' => __( 'Enable the bridge + Meta CAPI, enter Pixel ID, Access Token, and a Meta Test Events code before testing.', 'seds-conversion-bridge' ),
				'test_sent'      => __( 'Test event accepted by Meta Conversions API. Check Events Manager Test Events and diagnostics below.', 'seds-conversion-bridge' ),
				'test_failed'    => __( 'Test event failed. Check the delivery diagnostics table below.', 'seds-conversion-bridge' ),
				'logs_cleared'   => __( 'Delivery logs cleared.', 'seds-conversion-bridge' ),
			);
			if ( isset( $msg[ $notice ] ) ) {
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $msg[ $notice ] ) . '</p></div>';
			}
		}

		echo '<h2 class="nav-tab-wrapper">';
		echo '<a href="' . esc_url( admin_url( 'options-general.php?page=wpcb&tab=settings' ) ) . '" class="nav-tab ' . ( 'settings' === $active_tab ? 'nav-tab-active' : '' ) . '">' . esc_html__( 'Tracking & Server-Side', 'seds-conversion-bridge' ) . '</a>';
		echo '<a href="' . esc_url( admin_url( 'options-general.php?page=wpcb&tab=diagnostics' ) ) . '" class="nav-tab ' . ( 'diagnostics' === $active_tab ? 'nav-tab-active' : '' ) . '">' . esc_html__( 'Health, Test & Logs', 'seds-conversion-bridge' ) . '</a>';
		echo '<a href="' . esc_url( admin_url( 'options-general.php?page=wpcb&tab=guide' ) ) . '" class="nav-tab ' . ( 'guide' === $active_tab ? 'nav-tab-active' : '' ) . '">' . esc_html__( 'Setup & DataLayer Guide', 'seds-conversion-bridge' ) . '</a>';
		echo '</h2>';

		if ( 'diagnostics' === $active_tab ) {
			$this->render_diagnostics_tab( $o, $woo_active );
		} elseif ( 'guide' === $active_tab ) {
			$this->render_guide_tab();
		} else {
			$this->render_settings_tab( $o, $woo_active );
		}
		echo '</div>';
	}

	private function render_header_banner( $o, $woo_active ) {
		$bridge_on  = $this->live();
		$pixel_on   = $bridge_on && $this->is_enabled( 'meta_browser' ) && ! empty( $this->pixel_ids() );
		$capi_on    = $this->capi_active();
		$gtm_linked = $bridge_on && '' !== (string) $o['gtm_id'];

		echo '<div class="wpcb-header">';
		echo '<div>';
		echo '<h1 class="wpcb-header-title">' . esc_html__( 'SEDS Conversion Bridge', 'seds-conversion-bridge' ) . ' <span class="wpcb-version">v' . esc_html( WPCB_VERSION ) . '</span></h1>';
		echo '<p class="wpcb-header-sub">' . esc_html__( 'All-in-one GA4 dataLayer, GTM, Meta Pixel, and Direct WordPress Server-Side CAPI — no separate server required.', 'seds-conversion-bridge' ) . '</p>';
		echo '</div>';

		echo '<div class="wpcb-pills">';
		echo '<span class="wpcb-pill ' . ( $bridge_on ? 'is-on' : '' ) . '"><span class="wpcb-pill-dot"></span>' . esc_html( $bridge_on ? __( 'Bridge Active', 'seds-conversion-bridge' ) : __( 'Bridge Paused', 'seds-conversion-bridge' ) ) . '</span>';
		echo '<span class="wpcb-pill ' . ( $pixel_on ? 'is-on' : '' ) . '"><span class="wpcb-pill-dot"></span>' . esc_html( $pixel_on ? __( 'Browser Pixel On', 'seds-conversion-bridge' ) : __( 'Browser Pixel Off', 'seds-conversion-bridge' ) ) . '</span>';
		echo '<span class="wpcb-pill ' . ( $capi_on ? 'is-on' : '' ) . '"><span class="wpcb-pill-dot"></span>' . esc_html( $capi_on ? __( 'Server CAPI On', 'seds-conversion-bridge' ) : __( 'Server CAPI Off', 'seds-conversion-bridge' ) ) . '</span>';
		echo '<span class="wpcb-pill ' . ( $bridge_on ? 'is-info' : '' ) . '"><span class="wpcb-pill-dot"></span>' . esc_html( $gtm_linked ? __( 'dataLayer + GTM', 'seds-conversion-bridge' ) : __( 'dataLayer Ready', 'seds-conversion-bridge' ) ) . '</span>';
		echo '<span class="wpcb-pill is-info"><span class="wpcb-pill-dot"></span>' . esc_html( $woo_active ? __( 'WooCommerce Mode', 'seds-conversion-bridge' ) : __( 'WordPress Mode', 'seds-conversion-bridge' ) ) . '</span>';
		echo '</div>';
		echo '</div>';
	}

	private function render_settings_tab( $o, $woo_active ) {
		$auto_cc_hint = $this->detect_store_calling_code();

		echo '<div class="wpcb-subtabs" role="tablist">';
		echo '<button type="button" class="wpcb-subtab-btn is-active" data-wpcb-panel="core" role="tab" aria-selected="true">' . esc_html__( '1. Core & DataLayer / GTM', 'seds-conversion-bridge' ) . '</button>';
		echo '<button type="button" class="wpcb-subtab-btn" data-wpcb-panel="meta" role="tab" aria-selected="false">' . esc_html__( '2. Meta Pixel & Server CAPI', 'seds-conversion-bridge' ) . '</button>';
		echo '<button type="button" class="wpcb-subtab-btn" data-wpcb-panel="events" role="tab" aria-selected="false">' . esc_html__( '3. EMQ & WordPress Events', 'seds-conversion-bridge' ) . '</button>';
		echo '<button type="button" class="wpcb-subtab-btn" data-wpcb-panel="woo" role="tab" aria-selected="false">' . esc_html__( '4. WooCommerce & Cleanup', 'seds-conversion-bridge' ) . '</button>';
		echo '</div>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'wpcb_settings' );

		// Panel 1: Core & DataLayer / GTM.
		echo '<div class="wpcb-card wpcb-subtab-panel" data-wpcb-panel-id="core">';
		echo '<h2>' . esc_html__( 'Core Bridge & GA4 DataLayer / GTM', 'seds-conversion-bridge' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'enabled', __( 'Enable Conversion Bridge', 'seds-conversion-bridge' ), $o['enabled'], __( 'Master switch for dataLayer pushes, browser Pixel, and server-side CAPI.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'exclude_admins', __( 'Exclude Administrators & Shop Managers', 'seds-conversion-bridge' ), $o['exclude_admins'], __( 'Prevents admin browsing and testing from polluting Pixel & CAPI metrics.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'consent_gate', __( 'Require WP Consent API marketing consent', 'seds-conversion-bridge' ), $o['consent_gate'], __( 'Enforces wp_has_consent(\'marketing\') across frontend Pixel, tracking cookies, REST CAPI, registration, and order Purchase CAPI when WP Consent API is active.', 'seds-conversion-bridge' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Optional GTM Container ID', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[gtm_id]" value="' . esc_attr( $o['gtm_id'] ) . '" placeholder="GTM-XXXXXXX" autocomplete="off" /><p class="description">' . esc_html__( 'Optional. DataLayer events are pushed even if GTM ID is blank. Do not fire duplicate Meta Pixel tags inside GTM when native Meta Browser Pixel is enabled.', 'seds-conversion-bridge' ) . '</p></td></tr>';
		$this->checkbox_row( 'gtm_noscript', __( 'Output GTM noscript iframe', 'seds-conversion-bridge' ), $o['gtm_noscript'], __( 'Outputs the standard GTM noscript fallback via wp_body_open when a GTM ID is set.', 'seds-conversion-bridge' ) );

		if ( ! $woo_active ) {
			echo '<tr><th scope="row">' . esc_html__( 'Default Currency (ISO 4217)', 'seds-conversion-bridge' ) . '</th><td><input class="small-text" type="text" maxlength="3" name="' . esc_attr( self::OPTION ) . '[default_currency]" value="' . esc_attr( $o['default_currency'] ) . '" placeholder="USD" /><p class="description">' . esc_html__( 'Used on non-WooCommerce sites (WooCommerce stores automatically use the store currency).', 'seds-conversion-bridge' ) . '</p></td></tr>';
		}
		echo '</table></div>';

		// Panel 2: Meta Pixel & Server CAPI.
		echo '<div class="wpcb-card wpcb-subtab-panel" data-wpcb-panel-id="meta" hidden>';
		echo '<h2>' . esc_html__( 'Meta Browser Pixel + Direct Server-Side CAPI', 'seds-conversion-bridge' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'meta_browser', __( 'Enable Meta Browser Pixel', 'seds-conversion-bridge' ), $o['meta_browser'], __( 'Loads Meta fbevents.js and fires deduplicated browser events with matching eventID.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'meta_capi', __( 'Enable Meta Server-Side CAPI', 'seds-conversion-bridge' ), $o['meta_capi'], __( 'Sends server events directly from WordPress to graph.facebook.com — no sGTM or Stape server needed.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'enable_server_funnel', __( 'Send Funnel Events via CAPI', 'seds-conversion-bridge' ), $o['enable_server_funnel'], __( 'Includes ViewContent, Search, AddToCart, InitiateCheckout, AddPaymentInfo, and Lead via CAPI (in addition to PageView, CompleteRegistration, and Purchase).', 'seds-conversion-bridge' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Primary Meta Pixel / Dataset ID', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[meta_pixel_id]" value="' . esc_attr( $o['meta_pixel_id'] ) . '" autocomplete="off" placeholder="123456789012345" /></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Additional Meta Pixel IDs (Optional)', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[meta_extra_pixel_ids]" value="' . esc_attr( $o['meta_extra_pixel_ids'] ) . '" autocomplete="off" placeholder="987654321098765" /><p class="description">' . esc_html__( 'Comma-separated extra Pixel IDs sharing the same Business CAPI access token.', 'seds-conversion-bridge' ) . '</p></td></tr>';

		$token_placeholder = '' !== $this->token()
			? __( 'Token configured (leave blank to keep)', 'seds-conversion-bridge' )
			: __( 'Paste Meta CAPI access token here', 'seds-conversion-bridge' );

		echo '<tr><th scope="row">' . esc_html__( 'Meta CAPI Access Token', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="password" name="' . esc_attr( self::OPTION ) . '[meta_token]" value="" autocomplete="new-password" placeholder="' . esc_attr( $token_placeholder ) . '" /> <label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[clear_token]" value="1"> ' . esc_html__( 'Clear saved token', 'seds-conversion-bridge' ) . '</label><p class="description">' . wp_kses_post( __( 'For extra security, you can define <code>define(\'WPCB_META_ACCESS_TOKEN\', \'...\');</code> inside <code>wp-config.php</code>.', 'seds-conversion-bridge' ) ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Server Delivery Mode', 'seds-conversion-bridge' ) . '</th><td><select name="' . esc_attr( self::OPTION ) . '[capi_delivery_mode]">';
		echo '<option value="queue" ' . selected( $o['capi_delivery_mode'], 'queue', false ) . '>' . esc_html__( 'Background Queue (Action Scheduler / WP-Cron with retry) — Recommended', 'seds-conversion-bridge' ) . '</option>';
		echo '<option value="immediate" ' . selected( $o['capi_delivery_mode'], 'immediate', false ) . '>' . esc_html__( 'Immediate Direct Send (Use if WP-Cron / Action Scheduler is disabled)', 'seds-conversion-bridge' ) . '</option>';
		echo '</select></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Meta Test Events Code', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[test_event_code]" value="' . esc_attr( $o['test_event_code'] ) . '" placeholder="TEST12345" autocomplete="off" /><p class="description">' . esc_html__( 'Enter during staging QA to verify events in Meta Test Events. Clear this field before going live.', 'seds-conversion-bridge' ) . '</p></td></tr>';
		echo '</table></div>';

		// Panel 3: EMQ & WordPress Events.
		echo '<div class="wpcb-card wpcb-subtab-panel" data-wpcb-panel-id="events" hidden>';
		echo '<h2>' . esc_html__( 'Event Match Quality (EMQ) & WordPress Events', 'seds-conversion-bridge' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'capture_fbclid_cookie', __( 'First-party _fbc capture from ?fbclid=', 'seds-conversion-bridge' ), $o['capture_fbclid_cookie'], __( 'Captures fbclid into a first-party _fbc cookie from WordPress and JS so ad blockers do not drop attribution.', 'seds-conversion-bridge' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Default Phone Calling Code', 'seds-conversion-bridge' ) . '</th><td><input class="small-text" type="text" name="' . esc_attr( self::OPTION ) . '[default_country_code]" value="' . esc_attr( $o['default_country_code'] ) . '" placeholder="' . esc_attr( $auto_cc_hint ?: '1' ) . '" /><p class="description">' . wp_kses_post( __( 'Optional fallback digits (e.g. <code>1</code>, <code>44</code>, <code>880</code>, <code>91</code>) used only when a local phone starts with <code>0</code>. Leave blank to auto-detect from WooCommerce billing country.', 'seds-conversion-bridge' ) ) . '</p></td></tr>';
		$this->checkbox_row( 'track_post_viewcontent', __( 'Track ViewContent on Posts & Pages', 'seds-conversion-bridge' ), $o['track_post_viewcontent'], __( 'Fires ViewContent (Meta + dataLayer) on standard WordPress posts, landing pages, and custom post types.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'track_forms_lead', __( 'Auto-track Lead on Form Submissions', 'seds-conversion-bridge' ), $o['track_forms_lead'], __( 'Supports Contact Form 7, WPForms, Elementor Forms, Fluent Forms, Gravity Forms, and Ninja Forms.', 'seds-conversion-bridge' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Custom Lead CSS Selectors', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[lead_selectors]" value="' . esc_attr( $o['lead_selectors'] ) . '" placeholder="a[href^=&quot;tel:&quot;], a[href*=&quot;wa.me&quot;], .cta-lead" /><p class="description">' . wp_kses_post( __( 'Optional comma-separated CSS selectors that trigger <code>generate_lead</code> dataLayer + Meta <code>Lead</code> on click or submit.', 'seds-conversion-bridge' ) ) . '</p></td></tr>';
		$this->checkbox_row( 'track_user_registration', __( 'Track CompleteRegistration on Signup', 'seds-conversion-bridge' ), $o['track_user_registration'], __( 'Fires server-side CAPI CompleteRegistration when a new WordPress user registers.', 'seds-conversion-bridge' ) );
		echo '</table></div>';

		// Panel 4: WooCommerce & Cleanup.
		echo '<div class="wpcb-card wpcb-subtab-panel" data-wpcb-panel-id="woo" hidden>';
		echo '<h2>' . esc_html__( 'WooCommerce & Plugin Data Settings', 'seds-conversion-bridge' ) . '</h2>';
		if ( ! $woo_active ) {
			echo '<p class="description">' . esc_html__( 'WooCommerce is not currently active on this site. These settings will apply automatically if you install WooCommerce later.', 'seds-conversion-bridge' ) . '</p>';
		}
		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'use_sku', __( 'Use SKU instead of Product ID', 'seds-conversion-bridge' ), $o['use_sku'], __( 'Must match your Meta Commerce Catalog retailer ID scheme.', 'seds-conversion-bridge' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Optional Product ID Prefix', 'seds-conversion-bridge' ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( self::OPTION ) . '[product_id_prefix]" value="' . esc_attr( $o['product_id_prefix'] ) . '" placeholder="wc_post_id_" /><p class="description">' . esc_html__( 'Optional prefix prepended to product IDs/SKUs (leave blank for raw IDs).', 'seds-conversion-bridge' ) . '</p></td></tr>';

		$saved_statuses = $this->purchase_statuses();
		echo '<tr><th scope="row">' . esc_html__( 'Purchase CAPI Trigger Statuses', 'seds-conversion-bridge' ) . '</th><td class="wpcb-status-list">';
		$status_labels = array(
			'processing' => __( 'Processing (paid / standard gateway)', 'seds-conversion-bridge' ),
			'completed'  => __( 'Completed', 'seds-conversion-bridge' ),
			'on-hold'    => __( 'On-Hold (useful for COD / manual payment)', 'seds-conversion-bridge' ),
		);
		foreach ( $status_labels as $st_key => $st_label ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[purchase_statuses][]" value="' . esc_attr( $st_key ) . '" ' . checked( in_array( $st_key, $saved_statuses, true ), true, false ) . ' /> ' . esc_html( $st_label ) . '</label>';
		}
		echo '</td></tr>';

		$this->checkbox_row( 'dedupe_browser_purchase', __( 'Deduplicate Thank-You Page Reloads', 'seds-conversion-bridge' ), $o['dedupe_browser_purchase'], __( 'Prevents double browser Purchase events when a customer refreshes the order-received page.', 'seds-conversion-bridge' ) );
		$this->checkbox_row( 'delete_data_uninstall', __( 'Delete Settings & Logs on Uninstall', 'seds-conversion-bridge' ), $o['delete_data_uninstall'], __( 'Removes plugin options when the plugin is deleted. Historical WooCommerce order meta is preserved.', 'seds-conversion-bridge' ) );
		echo '</table></div>';

		echo '<div class="wpcb-submit-bar">';
		echo '<span class="description">' . esc_html__( 'Changes across all 4 sections are saved together.', 'seds-conversion-bridge' ) . '</span>';
		submit_button( __( 'Save Bridge Settings', 'seds-conversion-bridge' ), 'primary', 'submit', false );
		echo '</div>';
		echo '</form>';
	}

	private function render_diagnostics_tab( $o, $woo_active ) {
		$pixel_ids = $this->pixel_ids();
		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'System & Connectivity Health Checks', 'seds-conversion-bridge' ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';
		echo '<tr><td><strong>' . esc_html__( 'Bridge Status', 'seds-conversion-bridge' ) . '</strong></td><td>' . ( $this->live() ? '<span class="wpcb-badge wpcb-badge-ok">' . esc_html__( 'Enabled', 'seds-conversion-bridge' ) . '</span>' : '<span class="wpcb-badge wpcb-badge-err">' . esc_html__( 'Disabled', 'seds-conversion-bridge' ) . '</span>' ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Site Mode', 'seds-conversion-bridge' ) . '</strong></td><td>' . esc_html( $woo_active ? __( 'WordPress + WooCommerce (Classic & Blocks)', 'seds-conversion-bridge' ) : __( 'Standard WordPress (Lead / Content Mode)', 'seds-conversion-bridge' ) ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Currency', 'seds-conversion-bridge' ) . '</strong></td><td>' . esc_html( $this->currency() ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'HTTPS Active', 'seds-conversion-bridge' ) . '</strong></td><td>' . ( is_ssl() ? '<span class="wpcb-badge wpcb-badge-ok">' . esc_html__( 'Yes', 'seds-conversion-bridge' ) . '</span>' : '<span class="wpcb-badge wpcb-badge-warn">' . esc_html__( 'No (HTTPS recommended)', 'seds-conversion-bridge' ) . '</span>' ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Meta Pixel ID(s)', 'seds-conversion-bridge' ) . '</strong></td><td>' . ( ! empty( $pixel_ids ) ? esc_html( implode( ', ', $pixel_ids ) ) : esc_html__( 'Not configured', 'seds-conversion-bridge' ) ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Meta CAPI Token', 'seds-conversion-bridge' ) . '</strong></td><td>' . ( '' !== $this->token() ? '<span class="wpcb-badge wpcb-badge-ok">' . esc_html__( 'Configured', 'seds-conversion-bridge' ) . '</span>' : '<span class="wpcb-badge wpcb-badge-warn">' . esc_html__( 'Missing', 'seds-conversion-bridge' ) . '</span>' ) . ( defined( 'WPCB_META_ACCESS_TOKEN' ) ? ' (wp-config.php)' : '' ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'GTM Container', 'seds-conversion-bridge' ) . '</strong></td><td>' . ( ! empty( $o['gtm_id'] ) ? esc_html( $o['gtm_id'] ) : esc_html__( 'Not configured (dataLayer still active)', 'seds-conversion-bridge' ) ) . '</td></tr>';

		$cron_note = function_exists( 'as_enqueue_async_action' )
			? __( 'Action Scheduler available', 'seds-conversion-bridge' )
			: ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
				? __( 'WP-Cron disabled — switch Delivery Mode to Immediate or enable server cron', 'seds-conversion-bridge' )
				: __( 'WP-Cron available', 'seds-conversion-bridge' ) );
		echo '<tr><td><strong>' . esc_html__( 'Delivery Engine', 'seds-conversion-bridge' ) . '</strong></td><td>' . esc_html( $o['capi_delivery_mode'] . ' (' . $cron_note . ')' ) . '</td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'REST Endpoint', 'seds-conversion-bridge' ) . '</strong></td><td><code>' . esc_html( rest_url( 'wpcb/v1/event' ) ) . '</code></td></tr>';
		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'Test Meta Server-Side CAPI Connectivity', 'seds-conversion-bridge' ) . '</h2>';
		echo '<p>' . esc_html__( 'Note: Meta Test Events Code only shows Server (CAPI) events. To see Browser Pixel events in Meta Test Events, paste your website URL into Meta\'s "Test browser events" box and click "Open Website" (with Ad Blocker disabled).', 'seds-conversion-bridge' ) . '</p>';
		echo '<p>' . esc_html__( 'Sends a synthetic PageView directly from WordPress to Meta CAPI using your Meta Test Events Code. No customer PII is sent.', 'seds-conversion-bridge' ) . '</p>';
		echo '<div class="wpcb-actions-row">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wpcb_test_capi" />';
		wp_nonce_field( 'wpcb_test_capi' );
		submit_button( __( 'Send CAPI Test Event', 'seds-conversion-bridge' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wpcb_clear_logs" />';
		wp_nonce_field( 'wpcb_clear_logs' );
		submit_button( __( 'Clear Logs', 'seds-conversion-bridge' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';

		echo '<h2>' . esc_html__( 'Recent Server-Side Delivery Diagnostics (Last 50)', 'seds-conversion-bridge' ) . '</h2>';
		$entries = get_option( self::LOG, array() );
		if ( ! is_array( $entries ) || empty( $entries ) ) {
			echo '<p>' . esc_html__( 'No server-side events logged yet.', 'seds-conversion-bridge' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'UTC Time', 'seds-conversion-bridge' ) . '</th><th>' . esc_html__( 'Event', 'seds-conversion-bridge' ) . '</th><th>' . esc_html__( 'Pixel', 'seds-conversion-bridge' ) . '</th><th>' . esc_html__( 'Event ID', 'seds-conversion-bridge' ) . '</th><th>' . esc_html__( 'Status', 'seds-conversion-bridge' ) . '</th><th>' . esc_html__( 'Details', 'seds-conversion-bridge' ) . '</th></tr></thead><tbody>';
			foreach ( array_reverse( $entries ) as $entry ) {
				$status      = (string) ( $entry['status'] ?? '' );
				$badge_class = 'sent' === $status ? 'wpcb-badge-ok' : 'wpcb-badge-err';
				echo '<tr>';
				echo '<td>' . esc_html( $entry['time'] ?? '' ) . '</td>';
				echo '<td>' . esc_html( $entry['event'] ?? '' ) . '</td>';
				echo '<td>' . esc_html( $entry['pixel'] ?? '' ) . '</td>';
				echo '<td><code>' . esc_html( $entry['event_id'] ?? '' ) . '</code></td>';
				echo '<td><span class="wpcb-badge ' . esc_attr( $badge_class ) . '">' . esc_html( $status ) . '</span></td>';
				echo '<td>' . esc_html( $entry['detail'] ?? '' ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	private function render_guide_tab() {
		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'Quick Start Manual (Meta Pixel + Direct Server-Side CAPI)', 'seds-conversion-bridge' ) . '</h2>';
		echo '<p>' . esc_html__( 'SEDS Conversion Bridge runs browser tracking (Meta Pixel & GA4 dataLayer) and server-side Meta Conversions API (CAPI) directly from WordPress — no external sGTM, Stape, or proxy server is required.', 'seds-conversion-bridge' ) . '</p>';
		echo '<ol class="wpcb-guide-list">';
		echo '<li>' . wp_kses_post( __( '<strong>Remove duplicate trackers:</strong> Disable any other Meta Pixel / CAPI plugins or GTM Facebook Pixel tags on your site to avoid double-counting.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Get your Pixel / Dataset ID:</strong> In Meta Events Manager &rarr; Data Sources &rarr; Settings, copy your numeric Dataset / Pixel ID.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Generate a CAPI Access Token:</strong> In Meta Events Manager &rarr; Settings &rarr; Conversions API &rarr; click <em>Generate access token</em>.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Configure the plugin:</strong> Go to <em>Tracking &amp; Server-Side</em>. Enable <em>Conversion Bridge</em> (tab 1), enable <em>Meta Browser Pixel</em> + <em>Meta Server-Side CAPI</em>, paste your Pixel ID &amp; Access Token (tab 2), and click <strong>Save Bridge Settings</strong>.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Verify with Test Events, then go live:</strong> Enter your Meta <code>TESTxxxx</code> code during QA, verify events under <em>Health, Test &amp; Logs</em> and Meta Test Events, then <strong>clear the Test Events code</strong> and save before live traffic.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '</ol>';
		echo '</div>';

		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'Tracked Events & Deduplication Matrix', 'seds-conversion-bridge' ) . '</h2>';
		echo '<p>' . esc_html__( 'Every event generates one shared unique event ID (sent to Browser Pixel as eventID and to Meta CAPI as event_id) so Meta automatically deduplicates matching browser + server hits.', 'seds-conversion-bridge' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'dataLayer Event', 'seds-conversion-bridge' ) . '</th>';
		echo '<th>' . esc_html__( 'Meta Browser & CAPI', 'seds-conversion-bridge' ) . '</th>';
		echo '<th>' . esc_html__( 'When It Fires', 'seds-conversion-bridge' ) . '</th>';
		echo '</tr></thead><tbody>';
		$rows = array(
			array( 'wpcb_page_view', 'PageView', __( 'Every public page load (with first-party _fbp and visitor external_id).', 'seds-conversion-bridge' ) ),
			array( 'view_item_list', '—', __( 'WooCommerce Shop, Category, and Tag archive pages.', 'seds-conversion-bridge' ) ),
			array( 'view_item / view_content', 'ViewContent', __( 'WooCommerce product pages (and standard Posts/Pages when enabled).', 'seds-conversion-bridge' ) ),
			array( 'search', 'Search', __( 'WordPress & WooCommerce search results pages.', 'seds-conversion-bridge' ) ),
			array( 'add_to_cart', 'AddToCart', __( 'Classic AJAX, non-AJAX page reload, and WooCommerce Blocks Store API.', 'seds-conversion-bridge' ) ),
			array( 'view_cart / remove_from_cart', '—', __( 'WooCommerce Cart page views and cart item removals.', 'seds-conversion-bridge' ) ),
			array( 'begin_checkout', 'InitiateCheckout', __( 'WooCommerce Classic & Block Checkout pages.', 'seds-conversion-bridge' ) ),
			array( 'add_payment_info', 'AddPaymentInfo', __( 'Checkout form submission with live billing field enrichment.', 'seds-conversion-bridge' ) ),
			array( 'purchase', 'Purchase', __( 'Server CAPI on selected order statuses + Browser Pixel on Thank-You page.', 'seds-conversion-bridge' ) ),
			array( 'generate_lead', 'Lead', __( 'CF7, WPForms, Elementor, Fluent Forms, Gravity Forms, Ninja Forms & custom CSS selectors.', 'seds-conversion-bridge' ) ),
			array( '—', 'CompleteRegistration', __( 'Server CAPI when a new WordPress user account registers.', 'seds-conversion-bridge' ) ),
		);
		foreach ( $rows as $r ) {
			echo '<tr><td><code>' . esc_html( $r[0] ) . '</code></td><td><strong>' . esc_html( $r[1] ) . '</strong></td><td>' . esc_html( $r[2] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'WooCommerce, COD Orders & Testing Checklist', 'seds-conversion-bridge' ) . '</h2>';
		echo '<ul class="wpcb-guide-bullets">';
		echo '<li>' . wp_kses_post( __( '<strong>Cash on Delivery (COD) / Manual Gateways:</strong> If your COD orders enter <em>On-Hold</em> status instead of <em>Processing</em>, check <strong>On-Hold</strong> under <em>4. WooCommerce &amp; Cleanup &rarr; Purchase CAPI Trigger Statuses</em>.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Catalog ID Matching:</strong> Choose numeric Product ID or WooCommerce SKU (plus optional prefix) to match the exact <code>id</code> used in your Meta Commerce Catalog.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Queue vs Immediate Delivery:</strong> <em>Background Queue</em> uses Action Scheduler / WP-Cron with automatic retries. Switch to <em>Immediate Direct Send</em> if <code>DISABLE_WP_CRON</code> is enabled on your host.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Testing Browser + Server Together:</strong> A <code>TESTxxxx</code> code only tags Server CAPI events. To see Browser Pixel events in Meta Test Events, paste your site URL into Meta&rsquo;s <em>Test browser events</em> box and click <strong>Open Website</strong> with Ad Blocker / Brave Shields disabled.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Page Caching:</strong> After installing updates or changing settings, purge your cache plugin (LiteSpeed Cache, WP Rocket, Cloudflare). Always exclude Cart, Checkout, and Order-Received pages from full-page caching.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '</ul>';
		echo '</div>';

		echo '<div class="wpcb-card">';
		echo '<h2>' . esc_html__( 'Optional GTM / GA4 DataLayer & Developer Reference', 'seds-conversion-bridge' ) . '</h2>';
		echo '<p>' . esc_html__( 'Meta Pixel and Meta CAPI work directly without Google Tag Manager. Enable GTM only if you want to route the GA4 dataLayer to Google Analytics 4, Google Ads, or other GTM tags.', 'seds-conversion-bridge' ) . '</p>';
		echo '<ol class="wpcb-guide-list">';
		echo '<li>' . wp_kses_post( __( '<strong>Connect GTM:</strong> Enter your <code>GTM-XXXXXXX</code> container ID under <em>1. Core &amp; DataLayer / GTM</em> and save.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( '<strong>Create GA4 Tag in GTM:</strong> Add a <em>Google Analytics: GA4 Event</em> tag, set Event Name to <code>{{Event}}</code>, enable <em>Send Ecommerce data</em> (Data Layer), and trigger on Custom Event (Regex): <code>view_item_list|view_item|view_content|add_to_cart|remove_from_cart|view_cart|begin_checkout|add_payment_info|purchase|search|generate_lead</code>.', 'seds-conversion-bridge' ) ) . '</li>';
		echo '</ol>';
		echo '<h3>' . esc_html__( 'Consent & Filtering Hooks (PHP)', 'seds-conversion-bridge' ) . '</h3>';
		echo '<div class="wpcb-code-box">// Store CAPI token securely in wp-config.php instead of the database:<br>define( \'WPCB_META_ACCESS_TOKEN\', \'YOUR_META_CAPI_TOKEN\' );<br><br>// Optional PHP consent / exclusion filters:<br>add_filter( \'wpcb_allow_tracking\', function( $allow ) { return $allow; } );<br>add_filter( \'wpcb_allow_order_tracking\', function( $allow, $order ) { return $allow; }, 10, 2 );</div>';
		echo '<h3>' . esc_html__( 'Browser Console Diagnostics & Custom JS API', 'seds-conversion-bridge' ) . '</h3>';
		echo '<div class="wpcb-code-box">// Inspect live Pixel IDs, fbp/fbc/vid cookies, Advanced Matching &amp; dataLayer events:<br>window.WPConversionBridge.debug();<br><br>// Push custom dataLayer + optional Meta Custom Event with shared eventID:<br>window.WPConversionBridge.pushCustomEvent( \'brochure_download\', { file: \'catalog.pdf\' }, \'Lead\' );<br><br>// Trigger a manual GA4 generate_lead + Meta Lead event:<br>window.WPConversionBridge.trackLead( \'Header WhatsApp CTA\' );</div>';
		echo '</div>';
	}

	private function checkbox_row( $key, $label, $value, $desc = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="1" ' . checked( $value, '1', false ) . ' /> ' . esc_html__( 'Enabled', 'seds-conversion-bridge' ) . '</label>';
		if ( '' !== $desc ) {
			echo '<p class="description">' . wp_kses_post( $desc ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function detect_store_calling_code() {
		if ( ! function_exists( 'wc_get_base_location' ) ) {
			return '';
		}
		$base = wc_get_base_location();
		$cc   = isset( $base['country'] ) ? strtoupper( (string) $base['country'] ) : '';
		return WPCB_User_Data::calling_code_for_country( $cc );
	}
}

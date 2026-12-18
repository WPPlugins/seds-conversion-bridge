<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core coordinator: frontend assets, dataLayer context, WooCommerce & WordPress hooks, and REST beacon.
 */
final class WPCB_Bridge {
	const REST_NS = 'wpcb/v1';

	/** @var WPCB_Bridge|null */
	private static $instance = null;

	/** @var WPCB_Settings */
	private $settings;

	/** @var WPCB_User_Data */
	private $user_data;

	/** @var WPCB_CAPI */
	private $capi;

	/** @var array|null */
	private $last_atc_event = null;

	public static function boot() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function instance() {
		return self::$instance ?: self::boot();
	}

	private function __construct() {
		$this->settings  = new WPCB_Settings();
		$this->user_data = new WPCB_User_Data( $this->settings );
		$this->capi      = new WPCB_CAPI( $this->settings );

		$this->settings->maybe_migrate_legacy();
		$this->settings->register_hooks();

		add_action( 'template_redirect', array( $this->user_data, 'maybe_capture_fbclid' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'frontend_assets' ), 15 );
		add_action( 'wp_body_open', array( $this, 'gtm_noscript' ), 1 );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Background queue handlers.
		add_action( WPCB_CAPI::HOOK_EVENT, array( $this->capi, 'deliver_queued_event' ), 10, 1 );
		add_action( WPCB_CAPI::HOOK_PURCH, array( $this->capi, 'deliver_purchase' ), 10, 1 );

		// General WordPress registration & verified form plugin Lead hooks.
		add_action( 'user_register', array( $this, 'capture_user_registration' ), 10, 1 );
		add_action( 'wpcf7_mail_sent', array( $this, 'capture_cf7_lead' ), 10, 1 );
		add_action( 'wpforms_process_complete', array( $this, 'capture_wpforms_lead' ), 10, 4 );
		add_action( 'gform_after_submission', array( $this, 'capture_gf_lead' ), 10, 2 );
		add_action( 'fluentform/submission_inserted', array( $this, 'capture_fluent_lead' ), 10, 3 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'capture_elementor_lead' ), 10, 2 );
		add_action( 'ninja_forms_after_submission', array( $this, 'capture_ninja_lead' ), 10, 1 );

		// WooCommerce hooks (only registered when WooCommerce is active).
		if ( class_exists( 'WooCommerce' ) ) {
			add_action( 'woocommerce_checkout_create_order', array( $this, 'capture_order_meta_early' ), 10, 2 );
			add_action( 'woocommerce_after_checkout_validation', array( $this, 'capture_classic_add_payment_info' ), 10, 2 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'capture_block_order_early' ), 10, 2 );
			add_action( 'woocommerce_new_order', array( $this, 'capture_new_order_fallback' ), 10, 2 );
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'capture_classic_checkout' ), 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_block_checkout' ), 10, 1 );
			add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_queue_purchase_on_status' ), 10, 4 );
			add_action( 'woocommerce_add_to_cart', array( $this, 'capture_cart_addition' ), 10, 6 );
			add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'attach_atc_fragment' ), 10, 1 );
			add_filter( 'rest_post_dispatch', array( $this, 'attach_store_api_atc_header' ), 10, 3 );
		}
	}

	public function user_data() {
		return $this->user_data;
	}

	public function is_excluded_user() {
		return $this->settings->is_enabled( 'exclude_admins' ) && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
	}

	public function has_consent() {
		if ( $this->settings->is_enabled( 'consent_gate' ) && function_exists( 'wp_has_consent' ) ) {
			if ( ! wp_has_consent( 'marketing' ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'wpcb_allow_tracking', true );
	}

	public function should_track_current_visitor() {
		if ( ! $this->settings->live() || is_admin() ) {
			return false;
		}
		if ( $this->is_excluded_user() || ! $this->has_consent() ) {
			return false;
		}
		return true;
	}

	public function frontend_assets() {
		if ( ! $this->should_track_current_visitor() ) {
			return;
		}

		wp_enqueue_script(
			'wpcb-bridge',
			WPCB_PLUGIN_URL . 'assets/bridge.js',
			array(),
			WPCB_VERSION,
			true
		);

		$context   = $this->resolve_page_context();
		$carry     = $this->pop_pending_cart_events();
		$pixel_ids = $this->settings->pixel_ids();

		$config = array(
			'pixelIds'           => $pixel_ids,
			'pixelId'            => ! empty( $pixel_ids ) ? $pixel_ids[0] : '',
			'metaBrowser'        => $this->settings->is_enabled( 'meta_browser' ),
			'metaCapi'           => $this->settings->capi_active(),
			'metaServerFunnel'   => $this->settings->is_enabled( 'enable_server_funnel' ) && $this->settings->capi_active(),
			'useSku'             => $this->settings->is_enabled( 'use_sku' ),
			'productIdPrefix'    => (string) $this->settings->get( 'product_id_prefix' ),
			'gtmId'              => (string) $this->settings->get( 'gtm_id' ),
			'restUrl'            => esc_url_raw( rest_url( self::REST_NS . '/event' ) ),
			'wooActive'          => class_exists( 'WooCommerce' ),
			'currency'           => $this->settings->currency(),
			'captureFbclid'      => $this->settings->is_enabled( 'capture_fbclid_cookie' ),
			'trackPostView'      => $this->settings->is_enabled( 'track_post_viewcontent' ),
			'trackFormsLead'     => $this->settings->is_enabled( 'track_forms_lead' ),
			'leadSelectors'      => (string) $this->settings->get( 'lead_selectors' ),
			'advancedMatching'   => $this->user_data->browser_advanced_matching(),
			'context'            => $context,
			'pendingCart'        => $carry,
		);

		wp_add_inline_script(
			'wpcb-bridge',
			'window.WPCB_CONFIG=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}

	public function gtm_noscript() {
		if ( ! $this->should_track_current_visitor() || ! $this->settings->is_enabled( 'gtm_noscript' ) ) {
			return;
		}
		$gtm = (string) $this->settings->get( 'gtm_id' );
		if ( ! $gtm ) {
			return;
		}
		echo '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . esc_attr( $gtm ) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>';
	}

	private function resolve_page_context() {
		$context = array(
			'type'      => 'other',
			'ecommerce' => array(),
		);

		if ( class_exists( 'WooCommerce' ) ) {
			if ( function_exists( 'is_product' ) && is_product() ) {
				$product = wc_get_product( get_queried_object_id() );
				if ( $product ) {
					return array(
						'type'    => 'product',
						'product' => $this->item( $product, 1 ),
					);
				}
			} elseif ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
				$order_id = absint( get_query_var( 'order-received' ) );
				$order    = $order_id ? wc_get_order( $order_id ) : false;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce order-received key verified via hash_equals below.
				$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
				if ( $order && $key && hash_equals( (string) $order->get_order_key(), $key )
					&& in_array( $order->get_status(), $this->settings->purchase_statuses(), true ) ) {
					$already_fired = $this->settings->is_enabled( 'dedupe_browser_purchase' ) && 'yes' === $order->get_meta( '_wpcb_browser_purchase_fired' );
					if ( ! $already_fired ) {
						if ( $this->settings->is_enabled( 'dedupe_browser_purchase' ) ) {
							$order->update_meta_data( '_wpcb_browser_purchase_fired', 'yes' );
							$order->save();
						}
						return array(
							'type'      => 'purchase',
							'ecommerce' => $this->order_snapshot( $order ),
							'event_id'  => $this->purchase_id( $order ),
						);
					}
					return $context;
				}
			} elseif ( function_exists( 'is_checkout' ) && is_checkout() && ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) ) {
				$snapshot = $this->cart_snapshot();
				$event_id = 'wpcb_ic_' . wp_generate_uuid4();
				if ( ! empty( $snapshot['items'] ) && $this->settings->capi_active() && $this->settings->is_enabled( 'enable_server_funnel' ) ) {
					$this->dispatch_server_funnel_event(
						'InitiateCheckout',
						$event_id,
						$this->current_request_url(),
						$this->user_data->from_request(),
						WPCB_CAPI::meta_custom_data( $snapshot, $this->settings->currency() )
					);
				}
				return array(
					'type'      => 'checkout',
					'ecommerce' => $snapshot,
					'event_id'  => $event_id,
				);
			} elseif ( function_exists( 'is_cart' ) && is_cart() ) {
				return array(
					'type'      => 'cart',
					'ecommerce' => $this->cart_snapshot(),
				);
			} elseif ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_category' ) && is_product_category() ) || ( function_exists( 'is_product_tag' ) && is_product_tag() ) ) {
				$list_name = 'Shop';
				if ( is_product_category() || is_product_tag() ) {
					$term      = get_queried_object();
					$list_name = ( $term && ! empty( $term->name ) ) ? $term->name : 'Product archive';
				}
				return array(
					'type'      => 'listing',
					'list_name' => $list_name,
				);
			}
		}

		if ( is_search() ) {
			return array(
				'type' => 'search',
				'term' => get_search_query(),
			);
		}

		if ( $this->settings->is_enabled( 'track_post_viewcontent' ) && is_singular() && ! is_front_page() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && 'product' !== $post->post_type ) {
				return array(
					'type'    => 'content',
					'content' => array(
						'content_id'   => (string) $post->ID,
						'content_name' => get_the_title( $post ),
						'content_type' => $post->post_type,
					),
				);
			}
		}

		return $context;
	}

	private function current_request_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return home_url( $uri );
	}

	private function dispatch_server_funnel_event( $name, $event_id, $source_url, $user_data, $custom_data = null ) {
		$key = 'wpcb_evt_' . $event_id;
		if ( get_transient( $key ) ) {
			return;
		}
		$event = array(
			'event_name'       => $name,
			'event_id'         => $event_id,
			'event_time'       => time(),
			'event_source_url' => $this->same_site_url( $source_url ),
			'action_source'    => 'website',
			'user_data'        => $user_data,
		);
		if ( null !== $custom_data ) {
			$event['custom_data'] = $custom_data;
		}
		set_transient( $key, $event, 30 * MINUTE_IN_SECONDS );
		$this->capi->enqueue_event( $key, $event );
	}

	private function pop_pending_cart_events() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || wp_doing_ajax() ) {
			return array();
		}
		$carry = WC()->session->get( 'wpcb_pending_cart', array() );
		WC()->session->__unset( 'wpcb_pending_cart' );
		return is_array( $carry ) ? array_slice( $carry, 0, 10 ) : array();
	}

	private function product_id_for( $product ) {
		$prefix = (string) $this->settings->get( 'product_id_prefix' );
		if ( $this->settings->is_enabled( 'use_sku' ) && $product->get_sku() ) {
			return $prefix . (string) $product->get_sku();
		}
		return $prefix . (string) $product->get_id();
	}

	public function item( $product, $qty = 1 ) {
		if ( ! $product ) {
			return null;
		}
		$parent  = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		$cats    = $parent ? wp_get_post_terms( $parent->get_id(), 'product_cat', array( 'fields' => 'names' ) ) : array();
		$variant = $product->is_type( 'variation' ) ? implode( ' / ', array_values( array_map( 'strval', $product->get_attributes() ) ) ) : '';
		return array(
			'item_id'       => $this->product_id_for( $product ),
			'item_name'     => $product->get_name(),
			'item_category' => ( ! is_wp_error( $cats ) && ! empty( $cats ) ) ? sanitize_text_field( $cats[0] ) : '',
			'item_variant'  => $variant,
			'price'         => (float) wc_get_price_to_display( $product ),
			'quantity'      => max( 1, (int) $qty ),
			'wp_product_id' => (int) $product->get_id(),
		);
	}

	public function cart_snapshot() {
		$items = array();
		$value = 0.0;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $entry ) {
				$product = $entry['data'] ?? null;
				if ( ! $product ) {
					continue;
				}
				$qty  = max( 1, (int) $entry['quantity'] );
				$item = $this->item( $product, $qty );
				if ( ! $item ) {
					continue;
				}
				$line_subtotal = (float) ( $entry['line_subtotal'] ?? 0 );
				if ( $line_subtotal > 0 ) {
					$item['price'] = round( $line_subtotal / $qty, 2 );
					$value        += $line_subtotal;
				} else {
					$value += $item['price'] * $qty;
				}
				$items[] = $item;
			}
		}
		return array(
			'currency' => $this->settings->currency(),
			'value'    => round( $value, 2 ),
			'items'    => $items,
		);
	}

	public function order_snapshot( $order ) {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $line ) {
			$product = $line->get_product();
			if ( ! $product ) {
				continue;
			}
			$qty        = max( 1, (int) $line->get_quantity() );
			$i          = $this->item( $product, $qty );
			$i['price'] = round( (float) $line->get_total() / $qty, 2 );
			$items[]    = $i;
		}
		return array(
			'currency'       => $order->get_currency(),
			'value'          => (float) $order->get_total(),
			'shipping'       => (float) $order->get_shipping_total(),
			'tax'            => (float) $order->get_total_tax(),
			'transaction_id' => (string) $order->get_id(),
			'coupon'         => implode( ',', $order->get_coupon_codes() ),
			'items'          => $items,
		);
	}

	public function purchase_id( $order ) {
		return 'wpcb_p_' . substr( hash_hmac( 'sha256', (string) $order->get_id(), wp_salt( 'auth' ) ), 0, 32 );
	}

	public function capture_order_meta_early( $order, $data = array() ) {
		$this->stamp_order_tracking_meta( $order, false );
	}

	public function capture_classic_add_payment_info( $data, $errors ) {
		if ( ( is_object( $errors ) && method_exists( $errors, 'has_errors' ) && $errors->has_errors() ) || ! $this->settings->capi_active() || ! $this->settings->is_enabled( 'enable_server_funnel' ) ) {
			return;
		}
		if ( $this->is_excluded_user() || ! $this->has_consent() ) {
			return;
		}
		$snapshot = $this->cart_snapshot();
		if ( empty( $snapshot['items'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs inside WooCommerce checkout validation after WooCommerce nonce check.
		$raw_id   = isset( $_POST['wpcb_api_event_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wpcb_api_event_id'] ) ) : '';
		$event_id = preg_match( '/^wpcb_[a-zA-Z0-9_-]{12,80}$/', $raw_id ) ? $raw_id : 'wpcb_api_' . wp_generate_uuid4();

		$ud = $this->user_data->from_request();
		if ( is_array( $data ) ) {
			$ud = $this->user_data->merge_raw_contact(
				$ud,
				array(
					'email'      => $data['billing_email'] ?? '',
					'phone'      => $data['billing_phone'] ?? '',
					'first_name' => $data['billing_first_name'] ?? '',
					'last_name'  => $data['billing_last_name'] ?? '',
					'city'       => $data['billing_city'] ?? '',
					'state'      => $data['billing_state'] ?? '',
					'postcode'   => $data['billing_postcode'] ?? '',
					'country'    => $data['billing_country'] ?? '',
				)
			);
			$this->user_data->persist_hashed_profile( $ud );
		}

		$this->dispatch_server_funnel_event(
			'AddPaymentInfo',
			$event_id,
			function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' ),
			$ud,
			WPCB_CAPI::meta_custom_data( $snapshot, $this->settings->currency() )
		);
	}

	public function capture_block_order_early( $order, $request = null ) {
		if ( ! $this->stamp_order_tracking_meta( $order, false ) ) {
			return;
		}
		if ( $this->settings->capi_active() && $this->settings->is_enabled( 'enable_server_funnel' ) ) {
			$raw_id   = ( is_object( $request ) && method_exists( $request, 'get_header' ) )
				? sanitize_text_field( (string) $request->get_header( 'x-wpcb-api-event-id' ) )
				: '';
			$event_id = preg_match( '/^wpcb_[a-zA-Z0-9_-]{12,80}$/', $raw_id ) ? $raw_id : 'wpcb_api_' . wp_generate_uuid4();
			$snapshot = $this->order_snapshot( $order );
			if ( ! empty( $snapshot['items'] ) ) {
				$this->dispatch_server_funnel_event(
					'AddPaymentInfo',
					$event_id,
					function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' ),
					$this->user_data->from_order( $order ),
					WPCB_CAPI::meta_custom_data( $snapshot, $this->settings->currency() )
				);
			}
		}
	}

	public function capture_new_order_fallback( $order_id, $order = null ) {
		if ( is_admin() ) {
			return;
		}
		$order = $order ?: wc_get_order( $order_id );
		if ( $order && '' === (string) $order->get_meta( '_wpcb_consent_granted' ) ) {
			$this->stamp_order_tracking_meta( $order, true );
		}
	}

	public function capture_classic_checkout( $order_id, $posted_data, $order ) {
		$this->mark_order( $order ?: wc_get_order( $order_id ) );
	}

	public function capture_block_checkout( $order ) {
		$this->mark_order( $order );
	}

	private function stamp_order_tracking_meta( $order, $save = false ) {
		if ( ! $this->settings->live() || ! $order ) {
			return false;
		}
		if ( $this->is_excluded_user() || ! $this->has_consent() || ! apply_filters( 'wpcb_allow_order_tracking', true, $order ) ) {
			$order->update_meta_data( '_wpcb_consent_granted', 'no' );
			if ( $save ) {
				$order->save();
			}
			return false;
		}
		$order->update_meta_data( '_wpcb_consent_granted', 'yes' );
		$order->update_meta_data( '_wpcb_tracking_enabled', 'yes' );
		foreach ( array( '_fbp' => '_wpcb_fbp', '_fbc' => '_wpcb_fbc' ) as $cookie => $field ) {
			if ( ! empty( $_COOKIE[ $cookie ] ) ) {
				$valid = $this->user_data->valid_fb_cookie( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) );
				if ( $valid ) {
					$order->update_meta_data( $field, $valid );
				}
			}
		}
		if ( ! empty( $_COOKIE['_wpcb_vid'] ) ) {
			$vid = $this->user_data->valid_visitor_id( sanitize_text_field( wp_unslash( $_COOKIE['_wpcb_vid'] ) ) );
			if ( $vid ) {
				$order->update_meta_data( '_wpcb_vid', $vid );
			}
		}
		if ( $save ) {
			$order->save();
		}
		$this->user_data->persist_hashed_profile( $this->user_data->from_order( $order ) );
		return true;
	}

	private function mark_order( $order ) {
		if ( ! $this->stamp_order_tracking_meta( $order, true ) ) {
			return;
		}
		if ( in_array( $order->get_status(), $this->settings->purchase_statuses(), true ) ) {
			$this->capi->queue_purchase( $order->get_id() );
		}
	}

	public function maybe_queue_purchase_on_status( $order_id, $old_status, $new_status, $order ) {
		if ( in_array( $new_status, $this->settings->purchase_statuses(), true ) ) {
			$this->capi->queue_purchase( $order_id );
		}
	}

	/**
	 * Handle all WooCommerce AddToCart paths (non-AJAX, classic AJAX, and Store API) server-side.
	 */
	public function capture_cart_addition( $cart_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( ! $this->should_track_current_visitor() ) {
			return;
		}
		$product = wc_get_product( $variation_id ?: $product_id );
		if ( ! $product ) {
			return;
		}
		$qty      = max( 1, (int) $quantity );
		$item     = $this->item( $product, $qty );
		$event_id = 'wpcb_a_' . wp_generate_uuid4();

		$this->last_atc_event = array(
			'eventId' => $event_id,
			'item'    => $item,
		);

		if ( $this->settings->capi_active() && $this->settings->is_enabled( 'enable_server_funnel' ) ) {
			$snapshot = array(
				'items'    => array( $item ),
				'currency' => $this->settings->currency(),
				'value'    => round( (float) $item['price'] * $qty, 2 ),
			);
			$ref_url = wp_get_referer() ?: $this->current_request_url();
			$this->dispatch_server_funnel_event(
				'AddToCart',
				$event_id,
				$ref_url,
				$this->user_data->from_request(),
				WPCB_CAPI::meta_custom_data( $snapshot, $this->settings->currency() )
			);
		}

		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce internal AJAX marker check.
		if ( ! wp_doing_ajax() && ! isset( $_REQUEST['wc-ajax'] ) && ! $is_rest && function_exists( 'WC' ) && WC()->session ) {
			$events   = WC()->session->get( 'wpcb_pending_cart', array() );
			$events[] = $this->last_atc_event;
			WC()->session->set( 'wpcb_pending_cart', array_slice( $events, -10 ) );
		}
	}

	public function attach_atc_fragment( $fragments ) {
		if ( is_array( $fragments ) && is_array( $this->last_atc_event ) ) {
			$fragments['span.wpcb-atc-meta'] = '<span class="wpcb-atc-meta" data-wpcb-atc="' . esc_attr( wp_json_encode( $this->last_atc_event ) ) . '" style="display:none"></span>';
		}
		return $fragments;
	}

	public function attach_store_api_atc_header( $result, $server, $request ) {
		if ( is_array( $this->last_atc_event ) && $result instanceof WP_REST_Response && $request instanceof WP_REST_Request ) {
			$route = (string) $request->get_route();
			if ( false !== strpos( $route, '/wc/store/' ) && false !== strpos( $route, '/cart/add-item' ) ) {
				$result->header( 'X-WPCB-Event-Id', (string) $this->last_atc_event['eventId'] );
			}
		}
		return $result;
	}

	public function capture_user_registration( $user_id ) {
		if ( ! $this->settings->capi_active() || ! $this->settings->is_enabled( 'track_user_registration' ) ) {
			return;
		}
		if ( $this->is_excluded_user() || ! $this->has_consent() ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$ud    = $this->user_data->from_request();
		$ud    = $this->user_data->merge_wp_user( $ud, $user );
		$id    = 'wpcb_reg_' . substr( hash_hmac( 'sha256', (string) $user_id, wp_salt( 'auth' ) ), 0, 24 );
		$this->dispatch_server_funnel_event(
			'CompleteRegistration',
			$id,
			home_url( '/' ),
			$ud,
			array( 'status' => true )
		);
	}

	public function capture_cf7_lead( $contact_form ) {
		$title = ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) ? 'CF7 #' . $contact_form->id() : 'CF7';
		$this->dispatch_verified_lead( $title );
	}

	public function capture_wpforms_lead( $fields, $entry, $form_data, $entry_id ) {
		$id = is_array( $form_data ) && ! empty( $form_data['id'] ) ? 'WPForms #' . absint( $form_data['id'] ) : 'WPForms';
		$this->dispatch_verified_lead( $id );
	}

	public function capture_gf_lead( $entry, $form ) {
		$id = is_array( $form ) && ! empty( $form['id'] ) ? 'Gravity Form #' . absint( $form['id'] ) : 'Gravity Form';
		$this->dispatch_verified_lead( $id );
	}

	public function capture_fluent_lead( $insert_id, $form_data, $form ) {
		$this->dispatch_verified_lead( 'Fluent Form' );
	}

	public function capture_elementor_lead( $record, $handler ) {
		$this->dispatch_verified_lead( 'Elementor Form' );
	}

	public function capture_ninja_lead( $form_data ) {
		$this->dispatch_verified_lead( 'Ninja Form' );
	}

	private function dispatch_verified_lead( $label ) {
		if ( ! $this->settings->capi_active() || ! $this->settings->is_enabled( 'enable_server_funnel' ) || ! $this->settings->is_enabled( 'track_forms_lead' ) ) {
			return;
		}
		if ( $this->is_excluded_user() || ! $this->has_consent() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Fired strictly inside verified form plugin submission hooks.
		$raw_id   = isset( $_POST['wpcb_lead_eid'] ) ? sanitize_text_field( wp_unslash( $_POST['wpcb_lead_eid'] ) ) : '';
		$event_id = preg_match( '/^wpcb_[a-zA-Z0-9_-]{12,80}$/', $raw_id ) ? $raw_id : 'wpcb_lead_' . wp_generate_uuid4();

		$this->dispatch_server_funnel_event(
			'Lead',
			$event_id,
			wp_get_referer() ?: home_url( '/' ),
			$this->user_data->from_request(),
			array(
				'content_name' => substr( sanitize_text_field( (string) $label ), 0, 120 ),
				'currency'     => $this->settings->currency(),
				'value'        => 0.0,
			)
		);
	}

	public function register_rest_routes() {
		register_rest_route(
			self::REST_NS,
			'/event',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_event' ),
				'permission_callback' => array( $this, 'rest_event_permission' ),
			)
		);
	}

	/**
	 * Public beacon permission check for cached page views (PageView, ViewContent, Search only).
	 * Uses strictly REMOTE_ADDR (never proxy headers) plus a global cap to block flooding.
	 */
	public function rest_event_permission( $req ) {
		if ( ! $this->settings->capi_active() ) {
			return new WP_Error( 'wpcb_disabled', 'Server-side tracking is unavailable', array( 'status' => 403 ) );
		}
		if ( $this->is_excluded_user() ) {
			return new WP_Error( 'wpcb_excluded', 'Excluded user role', array( 'status' => 403 ) );
		}
		if ( ! $this->has_consent() ) {
			return new WP_Error( 'wpcb_no_consent', 'Tracking consent not granted', array( 'status' => 403 ) );
		}

		$name    = (string) $req->get_param( 'event_name' );
		$allowed = array( 'PageView', 'ViewContent', 'Search' );
		if ( ! in_array( $name, $allowed, true ) ) {
			return new WP_Error( 'wpcb_name', 'Unsupported beacon event', array( 'status' => 403 ) );
		}
		if ( 'PageView' !== $name && ! $this->settings->is_enabled( 'enable_server_funnel' ) ) {
			return new WP_Error( 'wpcb_disabled', 'Funnel events are disabled', array( 'status' => 403 ) );
		}

		$peer = $this->user_data->peer_ip();
		if ( '' !== $peer ) {
			$rate_key = 'wpcb_rate_' . md5( wp_salt( 'nonce' ) . $peer );
			if ( (int) get_transient( $rate_key ) >= 20 ) {
				return new WP_Error( 'wpcb_limit', 'Rate limited', array( 'status' => 429 ) );
			}
		}
		if ( (int) get_transient( 'wpcb_global_rate' ) >= 250 ) {
			return new WP_Error( 'wpcb_global_limit', 'Global rate limit reached', array( 'status' => 429 ) );
		}

		return true;
	}

	public function rest_event( $req ) {
		$peer = $this->user_data->peer_ip();
		if ( '' !== $peer ) {
			$rate_key = 'wpcb_rate_' . md5( wp_salt( 'nonce' ) . $peer );
			set_transient( $rate_key, (int) get_transient( $rate_key ) + 1, MINUTE_IN_SECONDS );
		}
		set_transient( 'wpcb_global_rate', (int) get_transient( 'wpcb_global_rate' ) + 1, MINUTE_IN_SECONDS );

		$name = (string) $req->get_param( 'event_name' );
		$id   = (string) $req->get_param( 'event_id' );
		if ( ! preg_match( '/^[a-zA-Z0-9_-]{12,100}$/', $id ) ) {
			return new WP_Error( 'wpcb_id', 'Invalid event id', array( 'status' => 400 ) );
		}

		$event_payload = $this->build_rest_event_payload( $req, $name, $id );
		if ( is_wp_error( $event_payload ) ) {
			return $event_payload;
		}

		$key = 'wpcb_evt_' . $id;
		if ( get_transient( $key ) ) {
			return rest_ensure_response( array( 'status' => 'already_queued' ) );
		}
		set_transient( $key, $event_payload, 30 * MINUTE_IN_SECONDS );
		$this->capi->enqueue_event( $key, $event_payload );

		return rest_ensure_response( array( 'status' => 'queued' ) );
	}

	private function build_rest_event_payload( $req, $name, $id ) {
		$pid      = absint( $req->get_param( 'product_id' ) );
		$snapshot = null;
		$custom   = null;

		if ( 'PageView' === $name ) {
			$custom = null;
		} elseif ( 'Search' === $name ) {
			$term   = sanitize_text_field( (string) $req->get_param( 'search_term' ) );
			$custom = array( 'search_string' => substr( $term, 0, 200 ) );
		} elseif ( 'ViewContent' === $name && 0 === $pid && $this->settings->is_enabled( 'track_post_viewcontent' ) ) {
			$content_id = absint( $req->get_param( 'content_id' ) );
			$post       = $content_id ? get_post( $content_id ) : null;
			if ( ! $post || 'publish' !== $post->post_status ) {
				return new WP_Error( 'wpcb_post', 'Content unavailable', array( 'status' => 400 ) );
			}
			$custom = array(
				'content_type' => 'article',
				'content_ids'  => array( (string) $post->ID ),
				'content_name' => substr( sanitize_text_field( get_the_title( $post ) ), 0, 150 ),
			);
		} else {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return new WP_Error( 'wpcb_woo', 'WooCommerce inactive', array( 'status' => 400 ) );
			}
			$product = wc_get_product( $pid );
			if ( ! $product || ! $product->is_visible() || 'publish' !== $product->get_status() ) {
				return new WP_Error( 'wpcb_product', 'Product unavailable', array( 'status' => 400 ) );
			}
			$item     = $this->item( $product, 1 );
			$snapshot = array(
				'items'    => array( $item ),
				'currency' => $this->settings->currency(),
				'value'    => round( (float) $item['price'], 2 ),
			);
		}

		$ud = $this->user_data->from_request(
			(string) $req->get_param( 'fbp' ),
			(string) $req->get_param( 'fbc' ),
			(string) $req->get_param( 'vid' )
		);

		$event = array(
			'event_name'       => $name,
			'event_id'         => $id,
			'event_time'       => time(),
			'event_source_url' => $this->same_site_url( (string) $req->get_param( 'page_url' ) ),
			'action_source'    => 'website',
			'user_data'        => $ud,
		);
		if ( null !== $snapshot ) {
			$event['custom_data'] = WPCB_CAPI::meta_custom_data( $snapshot, $this->settings->currency() );
		} elseif ( null !== $custom ) {
			$event['custom_data'] = $custom;
		}
		return $event;
	}

	private function same_site_url( $url ) {
		if ( ! $url || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) {
			return home_url( '/' );
		}
		return esc_url_raw( remove_query_arg( array( 'key', 'order_key', 'token', 'session', 'auth' ), $url ) );
	}
}

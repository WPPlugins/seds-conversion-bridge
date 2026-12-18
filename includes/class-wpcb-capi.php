<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Direct WordPress-to-Meta Conversions API (CAPI) sender and queue manager.
 */
final class WPCB_CAPI {
	const API_VERSION = 'v26.0';
	const HOOK_EVENT  = 'wpcb_send_server_event';
	const HOOK_PURCH  = 'wpcb_send_purchase';

	/** @var WPCB_Settings */
	private $settings;

	public function __construct( WPCB_Settings $settings ) {
		$this->settings = $settings;
	}

	public function enqueue_event( $transient_key, $event ) {
		if ( 'immediate' === $this->settings->get( 'capi_delivery_mode' ) ) {
			if ( $this->send( $event ) ) {
				delete_transient( $transient_key );
				return;
			}
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_EVENT, array( $transient_key ), 'wpcb' );
		} elseif ( ! wp_next_scheduled( self::HOOK_EVENT, array( $transient_key ) ) ) {
			wp_schedule_single_event( time() + 3, self::HOOK_EVENT, array( $transient_key ) );
		}
	}

	public function deliver_queued_event( $transient_key ) {
		if ( ! $this->settings->capi_active() ) {
			return;
		}
		$event = get_transient( $transient_key );
		if ( ! is_array( $event ) ) {
			return;
		}
		if ( $this->send( $event ) ) {
			delete_transient( $transient_key );
			return;
		}
		$retry_key = $transient_key . '_retry';
		if ( ! get_transient( $retry_key ) ) {
			set_transient( $retry_key, 'yes', 30 * MINUTE_IN_SECONDS );
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 120, self::HOOK_EVENT, array( $transient_key ), 'wpcb' );
			} elseif ( ! wp_next_scheduled( self::HOOK_EVENT, array( $transient_key ) ) ) {
				wp_schedule_single_event( time() + 120, self::HOOK_EVENT, array( $transient_key ) );
			}
		}
	}

	public function queue_purchase( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->settings->capi_active() || 'yes' === $order->get_meta( '_wpcb_capi_sent' ) ) {
			return;
		}
		if ( 'yes' !== $order->get_meta( '_wpcb_consent_granted' ) || ! apply_filters( 'wpcb_allow_order_tracking', true, $order ) ) {
			return;
		}
		if ( 'immediate' === $this->settings->get( 'capi_delivery_mode' ) ) {
			$this->deliver_purchase( $order_id );
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_PURCH, array( $order_id ), 'wpcb' );
		} elseif ( ! wp_next_scheduled( self::HOOK_PURCH, array( $order_id ) ) ) {
			wp_schedule_single_event( time() + 10, self::HOOK_PURCH, array( $order_id ) );
		}
	}

	public function deliver_purchase( $order_id, $snapshot = null, $user_data = null, $event_id = '' ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->settings->capi_active() || 'yes' === $order->get_meta( '_wpcb_capi_sent' ) ) {
			return;
		}
		if ( 'yes' !== $order->get_meta( '_wpcb_consent_granted' ) || ! apply_filters( 'wpcb_allow_order_tracking', true, $order ) ) {
			return;
		}
		if ( null === $snapshot || null === $user_data || '' === $event_id ) {
			$bridge    = WPCB_Bridge::instance();
			$snapshot  = $bridge->order_snapshot( $order );
			$user_data = $bridge->user_data()->from_order( $order );
			$event_id  = $bridge->purchase_id( $order );
		}
		$event = array(
			'event_name'       => 'Purchase',
			'event_time'       => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time(),
			'event_id'         => $event_id,
			'action_source'    => 'website',
			'event_source_url' => remove_query_arg( array( 'key', 'order_key', 'token' ), $order->get_checkout_order_received_url() ),
			'user_data'        => $user_data,
			'custom_data'      => self::meta_custom_data( $snapshot, $this->settings->currency() ),
		);
		if ( $this->send( $event ) ) {
			$order->update_meta_data( '_wpcb_capi_sent', 'yes' );
			$order->save();
			return;
		}
		$tries = (int) $order->get_meta( '_wpcb_tries' ) + 1;
		$order->update_meta_data( '_wpcb_tries', $tries );
		$order->save();
		if ( $tries < 3 ) {
			$delay = $tries * 120;
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK_PURCH, array( $order_id ), 'wpcb' );
			} elseif ( ! wp_next_scheduled( self::HOOK_PURCH, array( $order_id ) ) ) {
				wp_schedule_single_event( time() + $delay, self::HOOK_PURCH, array( $order_id ) );
			}
		}
	}

	/**
	 * Send an event payload to all configured Meta Pixel IDs.
	 */
	public function send( $event ) {
		$pixel_ids = $this->settings->pixel_ids();
		$token     = $this->settings->token();
		if ( empty( $pixel_ids ) || '' === $token ) {
			return false;
		}

		$api_version = apply_filters( 'wpcb_meta_api_version', self::API_VERSION );
		$body        = array(
			'data'         => array( $event ),
			'access_token' => $token,
		);
		$test_code   = $this->settings->get( 'test_event_code' );
		if ( '' !== $test_code ) {
			$body['test_event_code'] = $test_code;
		}
		$encoded = wp_json_encode( $body );

		$all_ok = true;
		foreach ( $pixel_ids as $pixel ) {
			$url      = 'https://graph.facebook.com/' . rawurlencode( $api_version ) . '/' . rawurlencode( $pixel ) . '/events';
			$response = wp_remote_post(
				$url,
				array(
					'timeout'     => 12,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array( 'Content-Type' => 'application/json' ),
					'body'        => $encoded,
				)
			);

			$pixel_mask = '...' . substr( $pixel, -4 );
			$event_id   = isset( $event['event_id'] ) ? (string) $event['event_id'] : '';

			if ( is_wp_error( $response ) ) {
				$this->log( $event['event_name'], $pixel_mask, $event_id, 'error', $response->get_error_message() );
				$all_ok = false;
				continue;
			}

			$code   = (int) wp_remote_retrieve_response_code( $response );
			$ok     = ( $code >= 200 && $code < 300 );
			$detail = $ok ? 'Accepted by Graph API' : $this->extract_error_detail( wp_remote_retrieve_body( $response ), $code );
			$this->log( $event['event_name'], $pixel_mask, $event_id, $ok ? 'sent' : 'http_' . $code, $detail );
			if ( ! $ok ) {
				$all_ok = false;
			}
		}

		return $all_ok;
	}

	public static function meta_custom_data( $data, $fallback_currency = 'USD' ) {
		$items    = $data['items'] ?? array();
		$contents = array();
		$ids      = array();
		foreach ( $items as $i ) {
			$ids[]      = (string) $i['item_id'];
			$contents[] = array(
				'id'         => (string) $i['item_id'],
				'quantity'   => (int) $i['quantity'],
				'item_price' => (float) $i['price'],
			);
		}
		$out = array(
			'currency'     => (string) ( $data['currency'] ?? $fallback_currency ),
			'value'        => (float) ( $data['value'] ?? 0 ),
			'content_type' => 'product',
			'content_ids'  => $ids,
			'contents'     => $contents,
			'num_items'    => array_sum( array_column( $items, 'quantity' ) ),
		);
		if ( isset( $data['transaction_id'] ) ) {
			$out['order_id'] = (string) $data['transaction_id'];
		}
		return $out;
	}

	private function extract_error_detail( $raw_body, $code ) {
		$decoded = json_decode( (string) $raw_body, true );
		if ( is_array( $decoded ) && isset( $decoded['error']['message'] ) ) {
			return 'HTTP ' . $code . ': ' . substr( (string) $decoded['error']['message'], 0, 140 );
		}
		return 'Graph API rejected request (HTTP ' . $code . ')';
	}

	private function log( $name, $pixel_mask, $event_id, $status, $detail ) {
		$entries = get_option( WPCB_Settings::LOG, array() );
		if ( ! is_array( $entries ) ) {
			$entries = array();
		}
		$entries[] = array(
			'time'     => gmdate( 'Y-m-d H:i:s' ),
			'event'    => sanitize_text_field( (string) $name ),
			'pixel'    => sanitize_text_field( (string) $pixel_mask ),
			'event_id' => sanitize_text_field( (string) $event_id ),
			'status'   => sanitize_key( (string) $status ),
			'detail'   => sanitize_text_field( (string) $detail ),
		);
		update_option( WPCB_Settings::LOG, array_slice( $entries, -50 ), false );
	}
}

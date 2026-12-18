<?php
/**
 * Uninstall cleanup for SEDS Conversion Bridge.
 *
 * @package SEDS_Conversion_Bridge
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$wpcb_options = get_option( 'wpcb_options', array() );
if ( is_array( $wpcb_options ) && ! empty( $wpcb_options['delete_data_uninstall'] ) && '1' === (string) $wpcb_options['delete_data_uninstall'] ) {
	delete_option( 'wpcb_options' );
	delete_option( 'wpcb_event_log' );
}

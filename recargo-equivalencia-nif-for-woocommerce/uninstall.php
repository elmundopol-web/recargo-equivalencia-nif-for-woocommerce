<?php
/**
 * Uninstall handler for Recargo de Equivalencia y NIF/CIF for WooCommerce.
 *
 * Removes plugin options and custom user role only if the administrator
 * explicitly enabled 'delete_data_on_uninstall' in settings.
 *
 * @package Recargo_Equivalencia_NIF_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$rfes_settings = get_option( 'rfes_settings', array() );

if ( is_array( $rfes_settings ) && isset( $rfes_settings['delete_data_on_uninstall'] ) && 'yes' === $rfes_settings['delete_data_on_uninstall'] ) {
	delete_option( 'rfes_settings' );
	remove_role( 'rfes_minorista_re' );
}

<?php
/**
 * Removes the plugin's own options and the saved previous versions. Never touches Elementor data.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'openvault_cg_settings' );
delete_option( 'openvault_cg_log' );
delete_option( 'openvault_cg_allow_until' );
delete_post_meta_by_key( '_openvault_cg_prev' );

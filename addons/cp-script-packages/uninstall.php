<?php
/**
 * Removes the plugin's settings when it is deleted.
 *
 * @package CP_Script_Packages
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'cpsp_groups' );

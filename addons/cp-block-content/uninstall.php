<?php
/**
 * Uninstall handler.
 *
 * The plugin never writes to post content, so there is nothing to unwind. Only
 * the generated CSS cache needs clearing.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'cpbc_generated_css' );
delete_option( 'cpbc_generated_css_key' );

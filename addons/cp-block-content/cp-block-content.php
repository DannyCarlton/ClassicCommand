<?php
/**
 * Plugin Name:       Block Content for ClassicPress
 * Plugin URI:        https://dannycarlton.org/
 * Description:       Renders block-editor content on ClassicPress. Parses block markup left behind by WordPress, expands theme block patterns, rebuilds the CSS custom properties and @font-face rules declared in theme.json, and supplies the core block stylesheet ClassicPress does not ship.
 * Version:           1.1.1
 * Requires PHP:      7.4
 * Author:            Danny Carlton
 * Author URI:        https://dannycarlton.org/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cp-block-content
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CPBC_VERSION', '1.1.1' );
define( 'CPBC_FILE', __FILE__ );
define( 'CPBC_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPBC_URL', plugin_dir_url( __FILE__ ) );

/*
 * Loaded here rather than in cpbc_bootstrap() because a theme can address a
 * block registry class from functions.php, and because the failure it prevents
 * is a fatal error that takes the admin down with it. Every class inside is
 * guarded with class_exists(), so this is inert wherever the real ones exist.
 */
require_once CPBC_DIR . 'includes/class-cpbc-registry-shims.php';

/**
 * Whether block markup will fail to render in this environment.
 *
 * Do NOT test function_exists( 'do_blocks' ). ClassicPress 2.x defines a
 * polyfill for do_blocks() in wp-includes/classicpress/class-wp-compat.php that
 * returns an empty string, alongside stubs for register_block_type(),
 * parse_blocks(), has_blocks(), register_block_pattern() and others. Those stubs
 * exist to stop block-aware themes throwing fatal errors, not to render
 * anything, so their presence proves nothing about block support.
 *
 * classicpress_version() is the documented way to detect ClassicPress. The
 * do_blocks() fallback covers an environment with no block layer at all, such as
 * ClassicPress with Blocks Compatibility switched off, where the polyfills are
 * never defined.
 *
 * @return bool
 */
function cpbc_needs_block_layer() {
	static $result = null;

	if ( null === $result ) {
		$result = function_exists( 'classicpress_version' ) || ! function_exists( 'do_blocks' );
	}

	/**
	 * Filters whether the plugin should take over block rendering.
	 *
	 * @param bool $result True when block markup will not otherwise render.
	 */
	return (bool) apply_filters( 'cpbc_needs_block_layer', $result );
}

/**
 * Load and wire up the plugin.
 */
function cpbc_bootstrap() {
	require_once CPBC_DIR . 'includes/class-cpbc-parser.php';
	require_once CPBC_DIR . 'includes/class-cpbc-patterns.php';
	require_once CPBC_DIR . 'includes/class-cpbc-dynamic-blocks.php';
	require_once CPBC_DIR . 'includes/class-cpbc-renderer.php';
	require_once CPBC_DIR . 'includes/class-cpbc-theme-json.php';
	require_once CPBC_DIR . 'includes/class-cpbc-layout.php';
	require_once CPBC_DIR . 'includes/class-cpbc-assets.php';

	// Callbacks register on every platform so the admin status screen can
	// report accurately even where the plugin itself stands aside.
	CPBC_Renderer::register_callbacks();

	if ( is_admin() ) {
		require_once CPBC_DIR . 'includes/class-cpbc-admin.php';
		CPBC_Admin::init();
	}

	// The admin screen loads on WordPress too, so it can explain why nothing
	// is happening. Everything else stays off.
	if ( ! cpbc_needs_block_layer() ) {
		return;
	}

	CPBC_Renderer::init();
	CPBC_Layout::init();
	CPBC_Assets::init();
}
add_action( 'plugins_loaded', 'cpbc_bootstrap' );

/**
 * Clear generated CSS whenever the active theme or the plugin changes.
 */
function cpbc_flush_cache() {
	delete_option( 'cpbc_generated_css' );
	delete_option( 'cpbc_generated_css_key' );
}
add_action( 'switch_theme', 'cpbc_flush_cache' );
add_action( 'upgrader_process_complete', 'cpbc_flush_cache' );
register_activation_hook( __FILE__, 'cpbc_flush_cache' );
register_deactivation_hook( __FILE__, 'cpbc_flush_cache' );

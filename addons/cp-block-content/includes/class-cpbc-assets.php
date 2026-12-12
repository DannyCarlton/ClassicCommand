<?php
/**
 * Stylesheet loading.
 *
 * Two stylesheets are needed. The first is the core block stylesheet, which
 * ClassicPress does not ship at all - wp-includes/css/dist/block-library/ does
 * not exist - so every .wp-block-* class in a page's markup is unstyled. The
 * second is generated from the active theme's theme.json.
 *
 * Both load at priority 5 so a theme enqueueing at the default priority of 10
 * can still override them.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Assets {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 5 );
	}

	/**
	 * Path to the block stylesheet to use.
	 *
	 * If block-library.css is present it wins. That file is not shipped with
	 * this plugin - drop in the copy from any WordPress install's
	 * wp-includes/css/dist/block-library/style.css for complete coverage of
	 * every core block. It is GPLv2, so redistributing it is fine.
	 *
	 * Otherwise the bundled blocks.css is used, which covers the layout and
	 * typography blocks that appear on ordinary sites.
	 *
	 * @return array {
	 *     @type string $path Absolute path.
	 *     @type string $url  Public URL.
	 *     @type bool   $core Whether the official core stylesheet is in use.
	 * }
	 */
	public static function block_stylesheet() {
		$core = CPBC_DIR . 'assets/css/block-library.css';

		if ( is_readable( $core ) ) {
			return array(
				'path' => $core,
				'url'  => CPBC_URL . 'assets/css/block-library.css',
				'core' => true,
			);
		}

		return array(
			'path' => CPBC_DIR . 'assets/css/blocks.css',
			'url'  => CPBC_URL . 'assets/css/blocks.css',
			'core' => false,
		);
	}

	/**
	 * Enqueue everything.
	 */
	public static function enqueue() {
		$sheet = self::block_stylesheet();

		if ( is_readable( $sheet['path'] ) ) {
			wp_enqueue_style(
				'cpbc-blocks',
				$sheet['url'],
				array(),
				filemtime( $sheet['path'] )
			);

			// Layout rules are generated rather than shipped, because the
			// content and wide widths come from the theme's theme.json.
			wp_add_inline_style( 'cpbc-blocks', CPBC_Layout::css() );
		}

		$css = self::generated_css();

		if ( '' === $css ) {
			return;
		}

		// Registered with no src so the generated CSS can be attached inline.
		// Writing to disk would need filesystem permissions this plugin should
		// not assume it has.
		wp_register_style( 'cpbc-theme-json', false, array( 'cpbc-blocks' ), CPBC_VERSION );
		wp_enqueue_style( 'cpbc-theme-json' );
		wp_add_inline_style( 'cpbc-theme-json', $css );
	}

	/**
	 * Generated theme.json CSS, cached in an option.
	 *
	 * The cache key includes the stylesheet name and the modification time of
	 * every theme.json involved, so editing a theme.json invalidates it without
	 * any manual step.
	 *
	 * @return string
	 */
	public static function generated_css() {
		$key = self::cache_key();

		if ( get_option( 'cpbc_generated_css_key' ) === $key ) {
			$cached = get_option( 'cpbc_generated_css' );

			if ( is_string( $cached ) ) {
				return $cached;
			}
		}

		$css = CPBC_Theme_JSON::css();

		update_option( 'cpbc_generated_css', $css, false );
		update_option( 'cpbc_generated_css_key', $key, false );

		return $css;
	}

	/**
	 * Build a cache key from the active theme and its theme.json timestamps.
	 *
	 * @return string
	 */
	private static function cache_key() {
		$parts = array( CPBC_VERSION, get_stylesheet() );

		$dirs = array( get_template_directory(), get_stylesheet_directory() );

		foreach ( array_unique( $dirs ) as $dir ) {
			$file    = trailingslashit( $dir ) . 'theme.json';
			$parts[] = is_readable( $file ) ? (string) filemtime( $file ) : '0';
		}

		return md5( implode( '|', $parts ) );
	}
}

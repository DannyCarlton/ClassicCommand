<?php
/**
 * Theme block pattern registry.
 *
 * WordPress 6.x auto-registers every PHP file in a theme's /patterns directory
 * by reading the docblock header at the top of it. ClassicPress does not scan
 * that directory at all, and stubs register_block_pattern() to return false, so
 * a page whose content is a pattern reference renders as nothing whatsoever.
 *
 * This scans the same directories and renders the same files.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Patterns {

	/**
	 * Slug => absolute file path.
	 *
	 * @var array|null
	 */
	private static $map = null;

	/**
	 * Build the slug map by reading each pattern file's header.
	 *
	 * Child theme wins on slug collisions, matching how template overrides work.
	 *
	 * @return array
	 */
	public static function map() {
		if ( null !== self::$map ) {
			return self::$map;
		}

		self::$map = array();

		$dirs = array( get_stylesheet_directory() );

		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$dirs[] = get_template_directory();
		}

		/**
		 * Filters the directories scanned for pattern files.
		 *
		 * @param array $dirs Absolute directory paths, highest priority first.
		 */
		$dirs = apply_filters( 'cpbc_pattern_directories', $dirs );

		foreach ( $dirs as $dir ) {
			$path = trailingslashit( $dir ) . 'patterns';

			if ( ! is_dir( $path ) ) {
				continue;
			}

			$files = glob( $path . '/*.php' );

			if ( empty( $files ) ) {
				continue;
			}

			foreach ( $files as $file ) {
				$header = file_get_contents( $file, false, null, 0, 2048 ); // phpcs:ignore

				if ( false === $header ) {
					continue;
				}

				if ( ! preg_match( '#^\s*\*?\s*Slug:\s*(\S+)#mi', $header, $m ) ) {
					continue;
				}

				$slug = trim( $m[1] );

				// First directory to claim a slug keeps it.
				if ( ! isset( self::$map[ $slug ] ) ) {
					self::$map[ $slug ] = $file;
				}
			}
		}

		return self::$map;
	}

	/**
	 * Render a pattern by slug.
	 *
	 * Pattern files contain live PHP - esc_url(), get_template_directory_uri(),
	 * esc_html_e() and so on - so they must be included and buffered, not read
	 * as text.
	 *
	 * @param string $slug Pattern slug, e.g. "prespa/hero-image".
	 * @return string Rendered HTML, or an empty string if the slug is unknown.
	 */
	public static function render( $slug ) {
		$map = self::map();

		if ( empty( $map[ $slug ] ) || ! is_readable( $map[ $slug ] ) ) {
			return '';
		}

		ob_start();
		include $map[ $slug ];
		$output = ob_get_clean();

		/**
		 * Filters a rendered pattern.
		 *
		 * @param string $output Rendered HTML.
		 * @param string $slug   Pattern slug.
		 */
		return apply_filters( 'cpbc_render_pattern', $output, $slug );
	}

	/**
	 * Pattern titles keyed by slug, for the admin status screen.
	 *
	 * @return array
	 */
	public static function titles() {
		$titles = array();

		foreach ( self::map() as $slug => $file ) {
			$header = file_get_contents( $file, false, null, 0, 2048 ); // phpcs:ignore
			$title  = $slug;

			if ( $header && preg_match( '#^\s*\*?\s*Title:\s*(.+)$#mi', $header, $m ) ) {
				$title = trim( $m[1] );
			}

			$titles[ $slug ] = $title;
		}

		return $titles;
	}

	/**
	 * Reset the cached map. Used when the theme changes mid-request.
	 */
	public static function flush() {
		self::$map = null;
	}
}

<?php
/**
 * theme.json reader and CSS generator.
 *
 * ClassicPress ships no WP_Theme_JSON class, so a theme's theme.json is never
 * read. Every --wp--preset--* and --wp--custom--* reference in the theme's own
 * stylesheets resolves to nothing, and any @font-face declared through
 * settings.typography.fontFamilies[].fontFace is never emitted - which leaves
 * the theme's bundled font files sitting on disk, used by nothing.
 *
 * This reads the same file and generates the equivalent CSS. It is not a
 * reimplementation of WP_Theme_JSON, which runs to several thousand lines. It
 * covers presets, font faces, and the subset of "styles" that real classic
 * themes actually rely on.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Theme_JSON {

	/**
	 * Merged theme.json data, parent under child.
	 *
	 * @var array|null
	 */
	private static $data = null;

	/**
	 * Absolute path => URL for each theme dir that supplied a theme.json.
	 *
	 * @var array
	 */
	private static $sources = array();

	/**
	 * Read and merge theme.json from parent and child themes.
	 *
	 * @return array
	 */
	public static function data() {
		if ( null !== self::$data ) {
			return self::$data;
		}

		self::$data    = array();
		self::$sources = array();

		$dirs = array();

		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$dirs[ get_template_directory() ] = get_template_directory_uri();
		}

		$dirs[ get_stylesheet_directory() ] = get_stylesheet_directory_uri();

		foreach ( $dirs as $dir => $uri ) {
			$file = trailingslashit( $dir ) . 'theme.json';

			if ( ! is_readable( $file ) ) {
				continue;
			}

			$json = json_decode( file_get_contents( $file ), true ); // phpcs:ignore

			if ( ! is_array( $json ) ) {
				continue;
			}

			self::$sources[ $dir ] = $uri;
			self::$data            = self::merge( self::$data, $json );
		}

		return self::$data;
	}

	/**
	 * Whether any theme.json was found.
	 *
	 * @return bool
	 */
	public static function exists() {
		self::data();

		return ! empty( self::$sources );
	}

	/**
	 * Recursive array merge where later values win and lists are replaced
	 * wholesale rather than concatenated.
	 *
	 * @param array $base     Base array.
	 * @param array $override Overriding array.
	 * @return array
	 */
	private static function merge( $base, $override ) {
		foreach ( $override as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list( $value ) ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}

		return $base;
	}

	/**
	 * Whether an array is a sequential list rather than a map.
	 *
	 * @param array $array Array to test.
	 * @return bool
	 */
	private static function is_list( $array ) {
		return array_keys( $array ) === range( 0, count( $array ) - 1 );
	}

	/**
	 * Convert a camelCase or mixed key to the kebab-case form WordPress uses in
	 * custom property names.
	 *
	 * @param string $input Key.
	 * @return string
	 */
	private static function kebab( $input ) {
		$output = preg_replace( '/([a-z0-9])([A-Z])/', '$1-$2', (string) $input );
		$output = preg_replace( '/([A-Z])([A-Z][a-z])/', '$1-$2', $output );
		$output = str_replace( array( ' ', '_', '.' ), '-', $output );
		$output = preg_replace( '/-+/', '-', $output );

		return strtolower( trim( $output, '-' ) );
	}

	/**
	 * Fetch a nested value using dot notation.
	 *
	 * @param array  $data    Source array.
	 * @param string $path    Dot separated path.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	private static function get( $data, $path, $default = null ) {
		$keys = explode( '.', $path );

		foreach ( $keys as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return $default;
			}
			$data = $data[ $key ];
		}

		return $data;
	}

	/* --------------------------------------------------------------------
	 * CSS generation
	 * ----------------------------------------------------------------- */

	/**
	 * Generate the whole stylesheet.
	 *
	 * @return string
	 */
	public static function css() {
		$data = self::data();

		if ( empty( $data ) ) {
			return '';
		}

		$css = array();

		$css[] = self::font_faces();
		$css[] = self::root_variables();
		$css[] = self::utility_classes();
		$css[] = self::style_rules();

		return implode( "\n", array_filter( $css ) );
	}

	/**
	 * @font-face rules from settings.typography.fontFamilies[].fontFace.
	 *
	 * @return string
	 */
	private static function font_faces() {
		$families = self::get( self::data(), 'settings.typography.fontFamilies', array() );

		if ( empty( $families ) ) {
			return '';
		}

		$out = array();

		foreach ( $families as $family ) {
			if ( empty( $family['fontFace'] ) || ! is_array( $family['fontFace'] ) ) {
				continue;
			}

			foreach ( $family['fontFace'] as $face ) {
				if ( empty( $face['src'] ) ) {
					continue;
				}

				$srcs = array();

				foreach ( (array) $face['src'] as $src ) {
					$url = self::resolve_font_url( $src );

					if ( ! $url ) {
						continue;
					}

					$format = self::font_format( $url );
					$srcs[] = 'url("' . $url . '")' . ( $format ? ' format("' . $format . '")' : '' );
				}

				if ( empty( $srcs ) ) {
					continue;
				}

				$rule = "@font-face{\n";

				$name  = ! empty( $face['fontFamily'] ) ? $face['fontFamily'] : $family['fontFamily'];
				$rule .= "\tfont-family:" . $name . ";\n";
				$rule .= "\tfont-style:" . ( ! empty( $face['fontStyle'] ) ? $face['fontStyle'] : 'normal' ) . ";\n";
				$rule .= "\tfont-weight:" . ( ! empty( $face['fontWeight'] ) ? $face['fontWeight'] : '400' ) . ";\n";
				$rule .= "\tfont-display:" . ( ! empty( $face['fontDisplay'] ) ? $face['fontDisplay'] : 'fallback' ) . ";\n";
				$rule .= "\tsrc:" . implode( ',', $srcs ) . ";\n";

				if ( ! empty( $face['unicodeRange'] ) ) {
					$rule .= "\tunicode-range:" . $face['unicodeRange'] . ";\n";
				}

				$rule .= '}';

				$out[] = $rule;
			}
		}

		return implode( "\n", $out );
	}

	/**
	 * Turn a theme.json font src into a usable URL.
	 *
	 * Paths written as "file:./assets/fonts/x.woff2" are relative to the theme
	 * that declared them, so each candidate theme directory is checked.
	 *
	 * @param string $src Source string.
	 * @return string
	 */
	private static function resolve_font_url( $src ) {
		$src = trim( (string) $src );

		if ( 0 === strpos( $src, 'http' ) || 0 === strpos( $src, '//' ) ) {
			return esc_url_raw( $src );
		}

		if ( 0 === strpos( $src, 'file:' ) ) {
			$relative = ltrim( substr( $src, 5 ), './' );

			// Child theme first, so a child can override a parent's font file.
			foreach ( array_reverse( self::$sources, true ) as $dir => $uri ) {
				if ( file_exists( trailingslashit( $dir ) . $relative ) ) {
					return esc_url_raw( trailingslashit( $uri ) . $relative );
				}
			}

			return '';
		}

		return esc_url_raw( $src );
	}

	/**
	 * Guess the CSS font format keyword from a file extension.
	 *
	 * @param string $url Font URL.
	 * @return string
	 */
	private static function font_format( $url ) {
		$ext = strtolower( pathinfo( wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );

		$map = array(
			'woff2' => 'woff2',
			'woff'  => 'woff',
			'ttf'   => 'truetype',
			'otf'   => 'opentype',
			'eot'   => 'embedded-opentype',
			'svg'   => 'svg',
		);

		return isset( $map[ $ext ] ) ? $map[ $ext ] : '';
	}

	/**
	 * Core's default colour palette.
	 *
	 * WordPress merges this underneath the theme's own palette, so slugs like
	 * "white" and "black" resolve on every site whether or not the theme
	 * declared them. ClassicPress has no theme.json layer at all, so without
	 * this a class like has-white-color matches nothing and the text quietly
	 * inherits whatever colour its parent had.
	 *
	 * Suppressed when the theme sets settings.color.defaultPalette to false.
	 *
	 * @return array
	 */
	public static function palette() {
		$theme = self::get( self::data(), 'settings.color.palette', array() );

		if ( false === self::get( self::data(), 'settings.color.defaultPalette', true ) ) {
			return $theme;
		}

		$defaults = array(
			array( 'slug' => 'black', 'color' => '#000000' ),
			array( 'slug' => 'cyan-bluish-gray', 'color' => '#abb8c3' ),
			array( 'slug' => 'white', 'color' => '#ffffff' ),
			array( 'slug' => 'pale-pink', 'color' => '#f78da7' ),
			array( 'slug' => 'vivid-red', 'color' => '#cf2e2e' ),
			array( 'slug' => 'luminous-vivid-orange', 'color' => '#ff6900' ),
			array( 'slug' => 'luminous-vivid-amber', 'color' => '#fcb900' ),
			array( 'slug' => 'light-green-cyan', 'color' => '#7bdcb5' ),
			array( 'slug' => 'vivid-green-cyan', 'color' => '#00d084' ),
			array( 'slug' => 'pale-cyan-blue', 'color' => '#8ed1fc' ),
			array( 'slug' => 'vivid-cyan-blue', 'color' => '#0693e3' ),
			array( 'slug' => 'vivid-purple', 'color' => '#9b51e0' ),
		);

		return self::under( $defaults, $theme );
	}

	/**
	 * Font size presets, core's defaults underneath the theme's.
	 *
	 * @return array
	 */
	public static function font_sizes() {
		$theme = self::get( self::data(), 'settings.typography.fontSizes', array() );

		if ( false === self::get( self::data(), 'settings.typography.defaultFontSizes', true ) ) {
			return $theme;
		}

		$defaults = array(
			array( 'slug' => 'small', 'size' => '13px' ),
			array( 'slug' => 'medium', 'size' => '20px' ),
			array( 'slug' => 'large', 'size' => '36px' ),
			array( 'slug' => 'x-large', 'size' => '42px' ),
		);

		return self::under( $defaults, $theme );
	}

	/**
	 * Spacing presets.
	 *
	 * Themes usually leave settings.spacing.spacingSizes empty and let core
	 * generate the scale, which is why patterns reference var:preset|spacing|70
	 * without anything in theme.json defining it. These are the values core's
	 * default scale produces.
	 *
	 * @return array
	 */
	public static function spacing_sizes() {
		$theme = self::get( self::data(), 'settings.spacing.spacingSizes', array() );

		$defaults = array(
			array( 'slug' => '20', 'size' => '0.44rem' ),
			array( 'slug' => '30', 'size' => '0.67rem' ),
			array( 'slug' => '40', 'size' => '1rem' ),
			array( 'slug' => '50', 'size' => '1.5rem' ),
			array( 'slug' => '60', 'size' => '2.25rem' ),
			array( 'slug' => '70', 'size' => '3.38rem' ),
			array( 'slug' => '80', 'size' => '5.06rem' ),
		);

		return self::under( $defaults, $theme );
	}

	/**
	 * Merge two preset lists, keyed on slug, with the second winning.
	 *
	 * @param array $defaults Core defaults.
	 * @param array $theme    Theme presets.
	 * @return array
	 */
	private static function under( $defaults, $theme ) {
		$out = array();

		foreach ( array_merge( (array) $defaults, (array) $theme ) as $item ) {
			if ( empty( $item['slug'] ) ) {
				continue;
			}

			$out[ $item['slug'] ] = $item;
		}

		return array_values( $out );
	}

	/**
	 * All the --wp--preset--*, --wp--custom--* and --wp--style--* variables.
	 *
	 * @return string
	 */
	private static function root_variables() {
		$data = self::data();
		$vars = array();

		// Colours.
		foreach ( self::palette() as $item ) {
			if ( isset( $item['slug'], $item['color'] ) ) {
				$vars[ '--wp--preset--color--' . self::kebab( $item['slug'] ) ] = $item['color'];
			}
		}

		// Gradients.
		foreach ( self::get( $data, 'settings.color.gradients', array() ) as $item ) {
			if ( isset( $item['slug'], $item['gradient'] ) ) {
				$vars[ '--wp--preset--gradient--' . self::kebab( $item['slug'] ) ] = $item['gradient'];
			}
		}

		// Font sizes.
		foreach ( self::font_sizes() as $item ) {
			if ( isset( $item['slug'], $item['size'] ) ) {
				$vars[ '--wp--preset--font-size--' . self::kebab( $item['slug'] ) ] = $item['size'];
			}
		}

		// Font families.
		foreach ( self::get( $data, 'settings.typography.fontFamilies', array() ) as $item ) {
			if ( isset( $item['slug'], $item['fontFamily'] ) ) {
				$vars[ '--wp--preset--font-family--' . self::kebab( $item['slug'] ) ] = $item['fontFamily'];
			}
		}

		// Spacing scale.
		foreach ( self::spacing_sizes() as $item ) {
			if ( isset( $item['slug'], $item['size'] ) ) {
				$vars[ '--wp--preset--spacing--' . self::kebab( $item['slug'] ) ] = $item['size'];
			}
		}

		// Shadows.
		foreach ( self::get( $data, 'settings.shadow.presets', array() ) as $item ) {
			if ( isset( $item['slug'], $item['shadow'] ) ) {
				$vars[ '--wp--preset--shadow--' . self::kebab( $item['slug'] ) ] = $item['shadow'];
			}
		}

		// settings.custom, flattened to --wp--custom--path--to--key.
		$custom = self::get( $data, 'settings.custom', array() );

		if ( is_array( $custom ) ) {
			self::flatten_custom( $custom, '--wp--custom-', $vars );
		}

		// Layout.
		$content = self::get( $data, 'settings.layout.contentSize' );
		$wide    = self::get( $data, 'settings.layout.wideSize' );

		if ( $content ) {
			$vars['--wp--style--global--content-size'] = $content;
		}

		if ( $wide ) {
			$vars['--wp--style--global--wide-size'] = $wide;
		}

		$gap = self::get( $data, 'styles.spacing.blockGap' );

		if ( $gap ) {
			$vars['--wp--style--block-gap'] = $gap;
		}

		if ( empty( $vars ) ) {
			return '';
		}

		$lines = array();

		foreach ( $vars as $name => $value ) {
			$lines[] = "\t" . $name . ':' . $value . ';';
		}

		return ":root{\n" . implode( "\n", $lines ) . "\n}";
	}

	/**
	 * Flatten settings.custom into custom property names.
	 *
	 * @param array  $data   Nested array.
	 * @param string $prefix Accumulated prefix.
	 * @param array  $vars   Output, by reference.
	 */
	private static function flatten_custom( $data, $prefix, &$vars ) {
		foreach ( $data as $key => $value ) {
			$name = $prefix . '-' . self::kebab( $key );

			if ( is_array( $value ) ) {
				self::flatten_custom( $value, $name, $vars );
			} else {
				$vars[ $name ] = is_bool( $value ) ? ( $value ? '1' : '0' ) : $value;
			}
		}
	}

	/**
	 * The .has-*-color / .has-*-background-color / .has-*-font-size classes
	 * WordPress generates from the palette.
	 *
	 * @return string
	 */
	private static function utility_classes() {
		$data  = self::data();
		$rules = array();

		foreach ( self::palette() as $item ) {
			if ( empty( $item['slug'] ) ) {
				continue;
			}

			$slug = self::kebab( $item['slug'] );
			$var  = 'var(--wp--preset--color--' . $slug . ')';

			$rules[] = '.has-' . $slug . '-color{color:' . $var . ' !important;}';
			$rules[] = '.has-' . $slug . '-background-color{background-color:' . $var . ' !important;}';
			$rules[] = '.has-' . $slug . '-border-color{border-color:' . $var . ' !important;}';
		}

		foreach ( self::get( $data, 'settings.color.gradients', array() ) as $item ) {
			if ( empty( $item['slug'] ) ) {
				continue;
			}

			$slug    = self::kebab( $item['slug'] );
			$rules[] = '.has-' . $slug . '-gradient-background{background:var(--wp--preset--gradient--' . $slug . ') !important;}';
		}

		foreach ( self::font_sizes() as $item ) {
			if ( empty( $item['slug'] ) ) {
				continue;
			}

			$slug    = self::kebab( $item['slug'] );
			$rules[] = '.has-' . $slug . '-font-size{font-size:var(--wp--preset--font-size--' . $slug . ') !important;}';
		}

		foreach ( self::get( $data, 'settings.typography.fontFamilies', array() ) as $item ) {
			if ( empty( $item['slug'] ) ) {
				continue;
			}

			$slug    = self::kebab( $item['slug'] );
			$rules[] = '.has-' . $slug . '-font-family{font-family:var(--wp--preset--font-family--' . $slug . ') !important;}';
		}

		return implode( "\n", $rules );
	}

	/**
	 * The subset of "styles" that classic themes actually depend on: global
	 * typography and colour, element styles, and per-block styles.
	 *
	 * @return string
	 */
	private static function style_rules() {
		$data  = self::data();
		$rules = array();

		// Global.
		$global = self::declarations(
			array(
				'color'      => self::get( $data, 'styles.color', array() ),
				'typography' => self::get( $data, 'styles.typography', array() ),
				'spacing'    => self::get( $data, 'styles.spacing', array() ),
			)
		);

		if ( $global ) {
			$rules[] = 'body{' . $global . '}';
		}

		// Elements.
		$element_map = array(
			'h1'      => 'h1',
			'h2'      => 'h2',
			'h3'      => 'h3',
			'h4'      => 'h4',
			'h5'      => 'h5',
			'h6'      => 'h6',
			'link'    => 'a:where(:not(.wp-element-button))',
			'button'  => '.wp-element-button,.wp-block-button__link',
			'caption' => 'figcaption',
			'heading' => 'h1,h2,h3,h4,h5,h6',
		);

		foreach ( self::get( $data, 'styles.elements', array() ) as $element => $styles ) {
			if ( ! isset( $element_map[ $element ] ) ) {
				continue;
			}

			$decl = self::declarations( $styles );

			if ( $decl ) {
				$rules[] = $element_map[ $element ] . '{' . $decl . '}';
			}

			// Nested link styles, e.g. styles.elements.button.elements.link.
			if ( ! empty( $styles['elements']['link'] ) ) {
				$nested = self::declarations( $styles['elements']['link'] );

				if ( $nested ) {
					$rules[] = $element_map[ $element ] . ' a{' . $nested . '}';
				}
			}
		}

		// Blocks.
		foreach ( self::get( $data, 'styles.blocks', array() ) as $block => $styles ) {
			$selector = self::block_selector( $block );

			if ( ! $selector ) {
				continue;
			}

			$decl = self::declarations( $styles );

			if ( $decl ) {
				$rules[] = $selector . '{' . $decl . '}';
			}

			if ( ! empty( $styles['elements']['link'] ) ) {
				$nested = self::declarations( $styles['elements']['link'] );

				if ( $nested ) {
					$rules[] = $selector . ' a{' . $nested . '}';
				}
			}
		}

		return implode( "\n", $rules );
	}

	/**
	 * Map a block name to the CSS selector its markup uses.
	 *
	 * @param string $block Block name, e.g. "core/button".
	 * @return string
	 */
	private static function block_selector( $block ) {
		$special = array(
			'core/button'       => '.wp-block-button__link,.wp-element-button',
			'core/site-title'   => '.wp-block-site-title',
			'core/post-title'   => '.wp-block-post-title,.entry-title',
			'core/paragraph'    => 'p',
			'core/heading'      => 'h1,h2,h3,h4,h5,h6',
			'core/list'         => 'ul,ol',
			'core/quote'        => 'blockquote,.wp-block-quote',
			'core/pullquote'    => '.wp-block-pullquote',
			'core/separator'    => 'hr,.wp-block-separator',
			'core/code'         => 'pre,code',
			'core/table'        => '.wp-block-table',
			'core/image'        => '.wp-block-image',
		);

		if ( isset( $special[ $block ] ) ) {
			return $special[ $block ];
		}

		if ( 0 !== strpos( $block, 'core/' ) ) {
			return '';
		}

		return '.wp-block-' . self::kebab( substr( $block, 5 ) );
	}

	/**
	 * Turn a theme.json style object into CSS declarations.
	 *
	 * @param array $styles Style object.
	 * @return string
	 */
	private static function declarations( $styles ) {
		if ( ! is_array( $styles ) ) {
			return '';
		}

		$out = array();

		// Colour.
		if ( ! empty( $styles['color']['background'] ) ) {
			$out[] = 'background-color:' . $styles['color']['background'];
		}

		if ( ! empty( $styles['color']['text'] ) ) {
			$out[] = 'color:' . $styles['color']['text'];
		}

		if ( ! empty( $styles['color']['gradient'] ) ) {
			$out[] = 'background:' . $styles['color']['gradient'];
		}

		// Typography.
		$typography = array(
			'fontFamily'     => 'font-family',
			'fontSize'       => 'font-size',
			'fontStyle'      => 'font-style',
			'fontWeight'     => 'font-weight',
			'letterSpacing'  => 'letter-spacing',
			'lineHeight'     => 'line-height',
			'textDecoration' => 'text-decoration',
			'textTransform'  => 'text-transform',
		);

		foreach ( $typography as $key => $property ) {
			if ( isset( $styles['typography'][ $key ] ) && '' !== $styles['typography'][ $key ] ) {
				$out[] = $property . ':' . $styles['typography'][ $key ];
			}
		}

		// Spacing.
		foreach ( array( 'padding', 'margin' ) as $box ) {
			if ( empty( $styles['spacing'][ $box ] ) ) {
				continue;
			}

			$value = $styles['spacing'][ $box ];

			if ( is_string( $value ) ) {
				$out[] = $box . ':' . $value;
				continue;
			}

			foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
				if ( isset( $value[ $side ] ) && '' !== $value[ $side ] ) {
					$out[] = $box . '-' . $side . ':' . $value[ $side ];
				}
			}
		}

		// Border.
		if ( ! empty( $styles['border'] ) ) {
			$border = $styles['border'];

			if ( isset( $border['radius'] ) ) {
				if ( is_string( $border['radius'] ) ) {
					$out[] = 'border-radius:' . $border['radius'];
				} else {
					$corners = array(
						'topLeft'     => 'border-top-left-radius',
						'topRight'    => 'border-top-right-radius',
						'bottomLeft'  => 'border-bottom-left-radius',
						'bottomRight' => 'border-bottom-right-radius',
					);

					foreach ( $corners as $key => $property ) {
						if ( isset( $border['radius'][ $key ] ) ) {
							$out[] = $property . ':' . $border['radius'][ $key ];
						}
					}
				}
			}

			foreach ( array( 'width' => 'border-width', 'style' => 'border-style', 'color' => 'border-color' ) as $key => $property ) {
				if ( isset( $border[ $key ] ) && '' !== $border[ $key ] ) {
					$out[] = $property . ':' . $border[ $key ];
				}
			}
		}

		// Shadow.
		if ( ! empty( $styles['shadow'] ) ) {
			$out[] = 'box-shadow:' . $styles['shadow'];
		}

		return implode( ';', $out ) . ( $out ? ';' : '' );
	}
}

<?php
/**
 * Block layout support.
 *
 * WordPress does not store layout information as CSS. A group block records
 * {"layout":{"type":"flex","justifyContent":"center"}} in its attributes, and
 * at render time core adds is-layout-flex and is-content-justification-center
 * to the wrapper, then supplies the rules those classes match. ClassicPress
 * does neither, so every constrained group loses its max-width and centring and
 * every flex group stops being a flex container - the markup is all there, and
 * it stacks full-width down the page.
 *
 * This adds the same classes at render time and generates the same base rules,
 * reading contentSize and wideSize from theme.json.
 *
 * Selectors use :where() to keep specificity at zero, exactly as core does, so
 * a theme stylesheet or an inline style always wins.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Layout {

	/**
	 * Blocks whose own wrapper carries the layout classes.
	 *
	 * @var array
	 */
	private static $wrappers = array(
		'core/group',
		'core/buttons',
		'core/columns',
		'core/column',
		'core/post-content',
	);

	/**
	 * Hook up.
	 */
	public static function init() {
		add_filter( 'cpbc_render_block', array( __CLASS__, 'apply' ), 10, 2 );
	}

	/**
	 * Add layout classes to a rendered block.
	 *
	 * @param string $output Rendered HTML.
	 * @param array  $block  Parsed block.
	 * @return string
	 */
	public static function apply( $output, $block ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';

		if ( '' === $name || '' === trim( (string) $output ) ) {
			return $output;
		}

		$attrs  = isset( $block['attrs'] ) ? $block['attrs'] : array();
		$layout = isset( $attrs['layout'] ) && is_array( $attrs['layout'] ) ? $attrs['layout'] : array();

		if ( 'core/cover' === $name ) {
			/*
			 * A cover's layout applies to its inner container, not to the
			 * cover itself - the cover is the positioned frame.
			 */
			return self::inject(
				$output,
				self::classes( $layout ),
				'wp-block-cover__inner-container'
			);
		}

		if ( ! in_array( $name, self::$wrappers, true ) ) {
			return $output;
		}

		return self::inject( $output, self::classes( $layout ) );
	}

	/**
	 * The classes core would have added for a layout attribute.
	 *
	 * @param array $layout Layout attribute.
	 * @return array
	 */
	public static function classes( $layout ) {
		$type = isset( $layout['type'] ) ? $layout['type'] : 'default';

		switch ( $type ) {
			case 'constrained':
				$classes = array( 'is-layout-constrained' );
				break;

			case 'flex':
				$classes = array( 'is-layout-flex' );

				if ( isset( $layout['orientation'] ) && 'vertical' === $layout['orientation'] ) {
					$classes[] = 'is-vertical';
				}

				if ( isset( $layout['flexWrap'] ) && 'nowrap' === $layout['flexWrap'] ) {
					$classes[] = 'is-nowrap';
				}

				if ( ! empty( $layout['justifyContent'] ) ) {
					$classes[] = 'is-content-justification-' . sanitize_html_class( $layout['justifyContent'] );
				}

				if ( ! empty( $layout['verticalAlignment'] ) ) {
					$classes[] = 'is-vertical-alignment-' . sanitize_html_class( $layout['verticalAlignment'] );
				}
				break;

			case 'grid':
				$classes = array( 'is-layout-grid' );
				break;

			default:
				$classes = array( 'is-layout-flow' );
				break;
		}

		return $classes;
	}

	/**
	 * Add classes to an element's class attribute.
	 *
	 * Without $target the first opening tag is used, which is the block's own
	 * wrapper. With it, the first tag carrying that class is used instead.
	 *
	 * @param string $html    Rendered HTML.
	 * @param array  $classes Classes to add.
	 * @param string $target  Optional class name to search for.
	 * @return string
	 */
	private static function inject( $html, $classes, $target = '' ) {
		if ( empty( $classes ) ) {
			return $html;
		}

		$added = implode( ' ', $classes );

		if ( '' === $target ) {
			$pattern = '/<([a-z][a-z0-9]*)\b([^>]*)>/i';
		} else {
			$pattern = '/<([a-z][a-z0-9]*)\b([^>]*\bclass=(["\'])[^"\']*\b' . preg_quote( $target, '/' ) . '\b[^"\']*\3[^>]*)>/i';
		}

		$done = false;

		$result = preg_replace_callback(
			$pattern,
			function ( $m ) use ( $added, &$done ) {
				if ( $done ) {
					return $m[0];
				}

				$done = true;

				$tag   = $m[1];
				$attrs = $m[2];

				// Existing class attribute: append inside the quotes.
				$updated = preg_replace(
					'/\bclass=(["\'])(.*?)\1/i',
					'class=$1$2 ' . $added . '$1',
					$attrs,
					1,
					$count
				);

				if ( $count ) {
					return '<' . $tag . $updated . '>';
				}

				return '<' . $tag . $attrs . ' class="' . $added . '">';
			},
			$html,
			-1
		);

		return null === $result ? $html : $result;
	}

	/**
	 * Base layout rules.
	 *
	 * @return string
	 */
	public static function css() {
		$data = CPBC_Theme_JSON::data();

		$content = isset( $data['settings']['layout']['contentSize'] ) ? $data['settings']['layout']['contentSize'] : '';
		$wide    = isset( $data['settings']['layout']['wideSize'] ) ? $data['settings']['layout']['wideSize'] : '';

		$css = '';

		$css .= ':where(.is-layout-flow) > :first-child{margin-block-start:0;}';
		$css .= ':where(.is-layout-flow) > :last-child{margin-block-end:0;}';
		$css .= ':where(.is-layout-flow) > *{margin-block-start:24px;margin-block-end:0;}';

		if ( '' !== $content ) {
			/*
			 * The :not() chain has to sit inside :where(), not beside it. A bare
			 * :not(.alignleft):not(.alignright):not(.alignfull) carries the
			 * specificity of its arguments - three classes - which would outrank
			 * the .alignwide rule below and clamp wide blocks to the content
			 * width. Wrapping it drops the whole selector to zero.
			 */
			$css .= ':where(.is-layout-constrained) > :where(:not(.alignleft):not(.alignright):not(.alignfull))';
			$css .= '{max-width:' . $content . ';margin-left:auto;margin-right:auto;}';
		}

		if ( '' !== $wide ) {
			$css .= ':where(.is-layout-constrained) > .alignwide{max-width:' . $wide . ';}';
		}

		$css .= ':where(.is-layout-constrained) > .alignfull{max-width:none;}';
		$css .= ':where(.is-layout-constrained) > :first-child{margin-block-start:0;}';
		$css .= ':where(.is-layout-constrained) > :last-child{margin-block-end:0;}';
		$css .= ':where(.is-layout-constrained) > *{margin-block-start:24px;margin-block-end:0;}';

		$css .= ':where(.is-layout-flex){display:flex;flex-wrap:wrap;align-items:center;gap:0.5em;}';
		$css .= ':where(.is-layout-flex) > *{margin:0;}';
		$css .= '.is-layout-flex.is-nowrap{flex-wrap:nowrap;}';
		$css .= '.is-layout-flex.is-vertical{flex-direction:column;align-items:flex-start;}';
		$css .= '.is-layout-flex.is-content-justification-left{justify-content:flex-start;}';
		$css .= '.is-layout-flex.is-content-justification-right{justify-content:flex-end;}';
		$css .= '.is-layout-flex.is-content-justification-center{justify-content:center;}';
		$css .= '.is-layout-flex.is-content-justification-space-between{justify-content:space-between;}';
		$css .= '.is-layout-flex.is-vertical-alignment-top{align-items:flex-start;}';
		$css .= '.is-layout-flex.is-vertical-alignment-center{align-items:center;}';
		$css .= '.is-layout-flex.is-vertical-alignment-bottom{align-items:flex-end;}';

		$css .= ':where(.is-layout-grid){display:grid;gap:0.5em;}';

		/**
		 * Filters the generated layout CSS.
		 *
		 * @param string $css Layout rules.
		 */
		return (string) apply_filters( 'cpbc_layout_css', $css );
	}
}

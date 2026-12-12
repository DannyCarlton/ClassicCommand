<?php
/**
 * Renders a parsed block tree back into HTML.
 *
 * Static blocks already carry their markup between the delimiters, so rendering
 * them is a matter of reassembling innerContent. Dynamic blocks carry nothing -
 * WordPress ran a PHP callback at display time - so each one needs a callback
 * registered here or its output is simply gone.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Renderer {

	/**
	 * Registered dynamic block callbacks, keyed by block name.
	 *
	 * @var array
	 */
	private static $callbacks = array();

	/**
	 * Whether wpautop was suspended for the current post.
	 *
	 * @var bool
	 */
	private static $suspended = false;

	/**
	 * Hook up.
	 */
	public static function init() {
		// Priority 8 keeps this ahead of wpautop, which runs at 10.
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 8 );
		add_filter( 'widget_text', array( __CLASS__, 'filter_content' ), 8 );
	}

	/**
	 * Register the built-in callbacks.
	 *
	 * Called unconditionally, including on WordPress, so the admin status screen
	 * can report accurately on what would and would not render.
	 */
	public static function register_callbacks() {
		CPBC_Dynamic_Blocks::register();

		/**
		 * Fires once dynamic block callbacks can be registered.
		 *
		 * Use CPBC_Renderer::register_block( 'core/foo', 'my_callback' ).
		 */
		do_action( 'cpbc_register_blocks' );
	}

	/**
	 * Register a render callback for a dynamic block.
	 *
	 * @param string   $name     Block name, e.g. "core/latest-posts".
	 * @param callable $callback Receives ( array $attrs, string $content, array $block ).
	 */
	public static function register_block( $name, $callback ) {
		self::$callbacks[ $name ] = $callback;
	}

	/**
	 * Whether a block has a render callback.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	public static function has_callback( $name ) {
		return isset( self::$callbacks[ $name ] );
	}

	/**
	 * All registered block names.
	 *
	 * @return array
	 */
	public static function registered_blocks() {
		return array_keys( self::$callbacks );
	}

	/**
	 * Render a string of block markup.
	 *
	 * The entry point for anything that is not post content - a pattern file, a
	 * template part, a theme template. Unlike filter_content() this leaves
	 * wpautop alone, because none of those sources ever passes through it.
	 *
	 * @param string $markup Block markup.
	 * @return string
	 */
	public static function render_markup( $markup ) {
		if ( ! is_string( $markup ) || '' === $markup ) {
			return '';
		}

		if ( false === strpos( $markup, '<!-- wp:' ) && false === strpos( $markup, '<!--wp:' ) ) {
			return $markup;
		}

		$output = '';

		foreach ( CPBC_Parser::parse( $markup ) as $block ) {
			$output .= self::render( $block );
		}

		return $output;
	}

	/**
	 * Turn block markup in post content into HTML.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}

		$blocks = CPBC_Parser::parse( $content );
		$output = '';

		foreach ( $blocks as $block ) {
			$output .= self::render( $block );
		}

		/*
		 * Block markup carries its own <p> tags. wpautop would wrap the
		 * surrounding divs in stray paragraphs, and a <p> holding a <div> is
		 * invalid enough that browsers close it early and orphan the content.
		 * Suspend it for this post only and restore it afterwards so other
		 * posts in the same request are unaffected.
		 */
		if ( ! self::$suspended ) {
			self::$suspended = true;
			remove_filter( 'the_content', 'wpautop' );
			add_filter( 'the_content', array( __CLASS__, 'restore_wpautop' ), 99 );
		}

		return $output;
	}

	/**
	 * Put wpautop back after the current post has been rendered.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function restore_wpautop( $content ) {
		add_filter( 'the_content', 'wpautop' );
		remove_filter( 'the_content', array( __CLASS__, 'restore_wpautop' ), 99 );
		self::$suspended = false;

		return $content;
	}

	/**
	 * Render a single parsed block.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	public static function render( $block ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : null;

		// Freeform content between blocks.
		if ( null === $name ) {
			return isset( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		}

		$attrs = isset( $block['attrs'] ) ? $block['attrs'] : array();

		// Reassemble inner content, substituting rendered inner blocks for the
		// null placeholders the parser left behind.
		$inner = '';
		$index = 0;

		if ( ! empty( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $chunk ) {
				if ( null === $chunk ) {
					if ( isset( $block['innerBlocks'][ $index ] ) ) {
						$inner .= self::render( $block['innerBlocks'][ $index ] );
					}
					$index++;
				} else {
					$inner .= $chunk;
				}
			}
		}

		$output = null;

		if ( isset( self::$callbacks[ $name ] ) && is_callable( self::$callbacks[ $name ] ) ) {
			$output = call_user_func( self::$callbacks[ $name ], $attrs, $inner, $block );
		} elseif ( self::is_dynamic( $name ) ) {
			/*
			 * A dynamic block with no callback produced its markup in PHP at
			 * display time. Nothing was stored, so there is nothing to recover.
			 * Emit a comment rather than failing silently, so the gap is
			 * findable in page source.
			 */
			$output = sprintf(
				"<!-- cp-block-content: no renderer for %s -->",
				esc_html( $name )
			);
		} else {
			// Static block. Its markup is the inner content.
			$output = $inner;
		}

		/**
		 * Filters the rendered output of a single block.
		 *
		 * @param string $output Rendered HTML.
		 * @param array  $block  Parsed block.
		 */
		return apply_filters( 'cpbc_render_block', $output, $block );
	}

	/**
	 * Whether a block stores no markup of its own.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private static function is_dynamic( $name ) {
		return in_array( $name, self::dynamic_blocks(), true );
	}

	/**
	 * Blocks that store no markup in post_content.
	 *
	 * Used to decide between "leave the inner HTML alone" and "report a missing
	 * renderer", and by the admin status screen.
	 *
	 * @return array
	 */
	public static function dynamic_blocks() {
		$dynamic = array(
			'core/archives',
			'core/avatar',
			'core/block',
			'core/calendar',
			'core/categories',
			'core/comment-author-name',
			'core/comment-content',
			'core/comment-date',
			'core/comment-template',
			'core/comments',
			'core/comments-pagination',
			'core/latest-comments',
			'core/latest-posts',
			'core/loginout',
			'core/navigation',
			'core/page-list',
			'core/pattern',
			'core/post-author',
			'core/post-comments-form',
			'core/post-content',
			'core/post-date',
			'core/post-excerpt',
			'core/post-featured-image',
			'core/post-navigation-link',
			'core/post-template',
			'core/post-terms',
			'core/post-title',
			'core/query',
			'core/query-pagination',
			'core/query-title',
			'core/read-more',
			'core/rss',
			'core/search',
			'core/site-logo',
			'core/site-tagline',
			'core/site-title',
			'core/tag-cloud',
			'core/template-part',
			'core/term-description',
		);

		/**
		 * Filters the list of blocks treated as dynamic.
		 *
		 * @param array $dynamic Block names.
		 */
		return (array) apply_filters( 'cpbc_dynamic_blocks', $dynamic );
	}
}

<?php
/**
 * Render callbacks for dynamic blocks.
 *
 * A dynamic block stores no HTML in post_content. WordPress ran a PHP callback
 * every time the page was displayed, so there is nothing in the database to
 * recover and each block has to be rebuilt by hand.
 *
 * The blocks covered here are the ones that actually turn up on ordinary sites.
 * Query Loop, the post-* family and template parts are deliberately absent -
 * they belong to full site editing, which has no equivalent in ClassicPress.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Dynamic_Blocks {

	/**
	 * Register every callback this class provides.
	 */
	public static function register() {
		$blocks = array(
			'core/pattern'         => 'render_pattern',
			'core/template-part'   => 'render_template_part',
			'core/navigation'      => 'render_navigation',
			'core/navigation-link' => 'render_navigation_link',
			'core/navigation-submenu' => 'render_navigation_link',
			'core/home-link'       => 'render_home_link',
			'core/shortcode'       => 'render_shortcode',
			'core/latest-posts'    => 'render_latest_posts',
			'core/latest-comments' => 'render_latest_comments',
			'core/archives'        => 'render_archives',
			'core/categories'      => 'render_categories',
			'core/tag-cloud'       => 'render_tag_cloud',
			'core/calendar'        => 'render_calendar',
			'core/search'          => 'render_search',
			'core/page-list'       => 'render_page_list',
			'core/loginout'        => 'render_loginout',
			'core/site-title'      => 'render_site_title',
			'core/site-tagline'    => 'render_site_tagline',
			'core/site-logo'       => 'render_site_logo',
			'core/block'           => 'render_reusable',
		);

		foreach ( $blocks as $name => $method ) {
			CPBC_Renderer::register_block( $name, array( __CLASS__, $method ) );
		}
	}

	/* --------------------------------------------------------------------
	 * Helpers
	 * ----------------------------------------------------------------- */

	/**
	 * Build a class attribute from the alignment and className attributes
	 * WordPress writes into most blocks.
	 *
	 * @param array  $attrs Block attributes.
	 * @param string $base  Base class name.
	 * @return string
	 */
	private static function classes( $attrs, $base ) {
		$classes = array( $base );

		if ( ! empty( $attrs['align'] ) ) {
			$classes[] = 'align' . sanitize_html_class( $attrs['align'] );
		}

		if ( ! empty( $attrs['textAlign'] ) ) {
			$classes[] = 'has-text-align-' . sanitize_html_class( $attrs['textAlign'] );
		}

		if ( ! empty( $attrs['className'] ) ) {
			foreach ( preg_split( '/\s+/', $attrs['className'] ) as $class ) {
				if ( '' !== $class ) {
					$classes[] = sanitize_html_class( $class );
				}
			}
		}

		return implode( ' ', array_filter( array_unique( $classes ) ) );
	}

	/* --------------------------------------------------------------------
	 * Callbacks
	 * ----------------------------------------------------------------- */

	/**
	 * core/pattern - a reference to a pattern file in the theme.
	 *
	 * This is the block that leaves a page completely blank on ClassicPress,
	 * because it is self-closing and carries no markup at all.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_pattern( $attrs ) {
		if ( empty( $attrs['slug'] ) ) {
			return '';
		}

		static $rendering = array();

		$slug = $attrs['slug'];

		// A pattern that references itself, directly or through another
		// pattern, would recurse until PHP ran out of stack.
		if ( isset( $rendering[ $slug ] ) ) {
			return '';
		}

		$rendering[ $slug ] = true;

		/*
		 * A pattern file emits block markup, not finished HTML. Its static
		 * blocks would survive being returned as-is, because their markup sits
		 * between the delimiters, but any dynamic block inside it - a site
		 * title, a navigation, a latest-posts list - carries nothing and would
		 * silently vanish. Render the output rather than returning it.
		 */
		$output = CPBC_Renderer::render_markup( CPBC_Patterns::render( $slug ) );

		unset( $rendering[ $slug ] );

		return $output;
	}

	/**
	 * core/template-part - a reference to an HTML file in the theme's /parts.
	 *
	 * Block themes are out of scope for this plugin as a whole, but a classic
	 * theme built over one still needs to pull in the odd part, and a pattern
	 * can reference a part directly.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_template_part( $attrs ) {
		if ( empty( $attrs['slug'] ) ) {
			return '';
		}

		static $rendering = array();

		$slug = $attrs['slug'];

		if ( isset( $rendering[ $slug ] ) ) {
			return '';
		}

		$dirs = array( get_stylesheet_directory() );

		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$dirs[] = get_template_directory();
		}

		$markup = null;

		foreach ( $dirs as $dir ) {
			$file = trailingslashit( $dir ) . 'parts/' . $slug . '.html';

			if ( is_readable( $file ) ) {
				$markup = file_get_contents( $file ); // phpcs:ignore
				break;
			}
		}

		if ( null === $markup || false === $markup ) {
			return '';
		}

		$rendering[ $slug ] = true;

		$output = CPBC_Renderer::render_markup( $markup );

		unset( $rendering[ $slug ] );

		$tag = ! empty( $attrs['tagName'] ) ? sanitize_key( $attrs['tagName'] ) : '';

		if ( '' !== $tag ) {
			$output = '<' . $tag . ' class="wp-block-template-part">' . $output . '</' . $tag . '>';
		}

		return $output;
	}

	/**
	 * core/navigation - a menu stored as a wp_navigation post.
	 *
	 * The block itself is self-closing when it carries a ref. The menu items
	 * live in the referenced post's content as core/navigation-link and
	 * core/navigation-submenu blocks, which is recoverable. Without a ref the
	 * items are inline and the inner content is already rendered.
	 *
	 * @param array  $attrs   Block attributes.
	 * @param string $content Inner content.
	 * @return string
	 */
	public static function render_navigation( $attrs, $content = '' ) {
		$items = trim( (string) $content );

		if ( '' === $items && ! empty( $attrs['ref'] ) ) {
			$menu = get_post( (int) $attrs['ref'] );

			if ( $menu && 'wp_navigation' === $menu->post_type && 'publish' === $menu->post_status ) {
				$items = CPBC_Renderer::render_markup( $menu->post_content );
			}
		}

		if ( '' === trim( $items ) ) {
			return '';
		}

		return sprintf(
			'<nav class="%s"><ul class="wp-block-navigation__container">%s</ul></nav>',
			esc_attr( self::classes( $attrs, 'wp-block-navigation' ) ),
			$items
		);
	}

	/**
	 * core/navigation-link and core/navigation-submenu - one menu item.
	 *
	 * @param array  $attrs   Block attributes.
	 * @param string $content Rendered child items, for a submenu.
	 * @return string
	 */
	public static function render_navigation_link( $attrs, $content = '' ) {
		if ( empty( $attrs['label'] ) ) {
			return '';
		}

		$url = ! empty( $attrs['url'] ) ? $attrs['url'] : '';

		$children = trim( (string) $content );
		$classes  = $children ? 'wp-block-navigation-item has-child' : 'wp-block-navigation-item';

		$link = sprintf(
			'<a class="wp-block-navigation-item__content" href="%s">%s</a>',
			esc_url( $url ),
			esc_html( $attrs['label'] )
		);

		if ( '' !== $children ) {
			$children = '<ul class="wp-block-navigation__submenu-container">' . $children . '</ul>';
		}

		return '<li class="' . esc_attr( $classes ) . '">' . $link . $children . '</li>';
	}

	/**
	 * core/home-link - a menu item pointing at the front page.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_home_link( $attrs ) {
		$label = ! empty( $attrs['label'] ) ? $attrs['label'] : __( 'Home', 'cp-block-content' );

		return sprintf(
			'<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="%s">%s</a></li>',
			esc_url( home_url( '/' ) ),
			esc_html( $label )
		);
	}

	/**
	 * core/shortcode - inner text is a shortcode to be expanded.
	 *
	 * @param array  $attrs   Block attributes.
	 * @param string $content Inner content.
	 * @return string
	 */
	public static function render_shortcode( $attrs, $content ) {
		return do_shortcode( $content );
	}

	/**
	 * core/block - a reusable block stored as a wp_block post.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_reusable( $attrs ) {
		if ( empty( $attrs['ref'] ) ) {
			return '';
		}

		$post = get_post( (int) $attrs['ref'] );

		if ( ! $post || 'wp_block' !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}

		// Guard against a reusable block that references itself.
		static $rendering = array();

		if ( isset( $rendering[ $post->ID ] ) ) {
			return '';
		}

		$rendering[ $post->ID ] = true;

		$blocks = CPBC_Parser::parse( $post->post_content );
		$output = '';

		foreach ( $blocks as $block ) {
			$output .= CPBC_Renderer::render( $block );
		}

		unset( $rendering[ $post->ID ] );

		return $output;
	}

	/**
	 * core/latest-posts
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_latest_posts( $attrs ) {
		$args = array(
			'posts_per_page'      => isset( $attrs['postsToShow'] ) ? (int) $attrs['postsToShow'] : 5,
			'post_status'         => 'publish',
			'order'               => ! empty( $attrs['order'] ) ? $attrs['order'] : 'desc',
			'orderby'             => ! empty( $attrs['orderBy'] ) ? $attrs['orderBy'] : 'date',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		);

		if ( ! empty( $attrs['categories'] ) ) {
			$ids = array();

			foreach ( (array) $attrs['categories'] as $cat ) {
				$ids[] = is_array( $cat ) && isset( $cat['id'] ) ? (int) $cat['id'] : (int) $cat;
			}

			$args['category__in'] = array_filter( $ids );
		}

		if ( ! empty( $attrs['selectedAuthor'] ) ) {
			$args['author'] = (int) $attrs['selectedAuthor'];
		}

		$query = new WP_Query( $args );

		if ( ! $query->have_posts() ) {
			return '';
		}

		$is_grid  = ! empty( $attrs['postLayout'] ) && 'grid' === $attrs['postLayout'];
		$classes  = self::classes( $attrs, 'wp-block-latest-posts__list wp-block-latest-posts' );
		$classes .= $is_grid ? ' is-grid' : '';

		if ( $is_grid && ! empty( $attrs['columns'] ) ) {
			$classes .= ' columns-' . (int) $attrs['columns'];
		}

		$items = '';

		foreach ( $query->posts as $post ) {
			$title = get_the_title( $post );
			$title = $title ? $title : __( '(no title)', 'cp-block-content' );

			$item = '<li>';

			if ( ! empty( $attrs['displayFeaturedImage'] ) && has_post_thumbnail( $post ) ) {
				$size  = ! empty( $attrs['featuredImageSizeSlug'] ) ? $attrs['featuredImageSizeSlug'] : 'thumbnail';
				$item .= '<div class="wp-block-latest-posts__featured-image">';
				$item .= '<a href="' . esc_url( get_permalink( $post ) ) . '">';
				$item .= get_the_post_thumbnail( $post, $size );
				$item .= '</a></div>';
			}

			$item .= '<a class="wp-block-latest-posts__post-title" href="' . esc_url( get_permalink( $post ) ) . '">';
			$item .= esc_html( $title );
			$item .= '</a>';

			if ( ! empty( $attrs['displayAuthor'] ) ) {
				$item .= '<div class="wp-block-latest-posts__post-author">';
				/* translators: %s: author name */
				$item .= sprintf( esc_html__( 'by %s', 'cp-block-content' ), esc_html( get_the_author_meta( 'display_name', $post->post_author ) ) );
				$item .= '</div>';
			}

			if ( ! empty( $attrs['displayPostDate'] ) ) {
				$item .= '<time datetime="' . esc_attr( get_the_date( 'c', $post ) ) . '" class="wp-block-latest-posts__post-date">';
				$item .= esc_html( get_the_date( '', $post ) );
				$item .= '</time>';
			}

			if ( ! empty( $attrs['displayPostContent'] ) ) {
				$words   = isset( $attrs['excerptLength'] ) ? (int) $attrs['excerptLength'] : 55;
				$excerpt = wp_trim_words( strip_shortcodes( $post->post_content ), $words );

				$item .= '<div class="wp-block-latest-posts__post-excerpt">' . esc_html( $excerpt ) . '</div>';
			}

			$item .= '</li>';

			$items .= $item;
		}

		return '<ul class="' . esc_attr( $classes ) . '">' . $items . '</ul>';
	}

	/**
	 * core/latest-comments
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_latest_comments( $attrs ) {
		$comments = get_comments(
			array(
				'number'      => isset( $attrs['commentsToShow'] ) ? (int) $attrs['commentsToShow'] : 5,
				'status'      => 'approve',
				'post_status' => 'publish',
			)
		);

		if ( empty( $comments ) ) {
			return '';
		}

		$items = '';

		foreach ( $comments as $comment ) {
			$items .= '<li class="wp-block-latest-comments__comment">';

			if ( ! empty( $attrs['displayAvatar'] ) ) {
				$items .= get_avatar( $comment, 48, '', '', array( 'class' => 'wp-block-latest-comments__comment-avatar' ) );
			}

			$items .= '<article><footer class="wp-block-latest-comments__comment-meta">';
			$items .= '<span class="wp-block-latest-comments__comment-author">' . esc_html( $comment->comment_author ) . '</span> ';
			$items .= esc_html__( 'on', 'cp-block-content' ) . ' ';
			$items .= '<a class="wp-block-latest-comments__comment-link" href="' . esc_url( get_comment_link( $comment ) ) . '">';
			$items .= esc_html( get_the_title( $comment->comment_post_ID ) );
			$items .= '</a>';

			if ( ! empty( $attrs['displayDate'] ) ) {
				$items .= '<time datetime="' . esc_attr( get_comment_date( 'c', $comment ) ) . '" class="wp-block-latest-comments__comment-date">';
				$items .= esc_html( get_comment_date( '', $comment ) );
				$items .= '</time>';
			}

			$items .= '</footer>';

			if ( ! empty( $attrs['displayExcerpt'] ) ) {
				$items .= '<div class="wp-block-latest-comments__comment-excerpt">';
				$items .= wpautop( esc_html( wp_trim_words( $comment->comment_content, 20 ) ) );
				$items .= '</div>';
			}

			$items .= '</article></li>';
		}

		return '<ol class="' . esc_attr( self::classes( $attrs, 'wp-block-latest-comments' ) ) . '">' . $items . '</ol>';
	}

	/**
	 * core/archives
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_archives( $attrs ) {
		$args = array(
			'type'            => ! empty( $attrs['type'] ) ? $attrs['type'] : 'monthly',
			'show_post_count' => ! empty( $attrs['showPostCounts'] ),
			'echo'            => 0,
		);

		if ( ! empty( $attrs['displayAsDropdown'] ) ) {
			$args['format'] = 'option';

			$options = wp_get_archives( $args );

			if ( ! $options ) {
				return '';
			}

			return '<div class="' . esc_attr( self::classes( $attrs, 'wp-block-archives' ) ) . '">'
				. '<label class="screen-reader-text" for="cpbc-archives">' . esc_html__( 'Archives', 'cp-block-content' ) . '</label>'
				. '<select id="cpbc-archives" onchange="if(this.value)document.location.href=this.value;">'
				. '<option value="">' . esc_html__( 'Select Month', 'cp-block-content' ) . '</option>'
				. $options
				. '</select></div>';
		}

		$args['format'] = 'html';
		$items          = wp_get_archives( $args );

		if ( ! $items ) {
			return '';
		}

		return '<ul class="' . esc_attr( self::classes( $attrs, 'wp-block-archives' ) ) . '">' . $items . '</ul>';
	}

	/**
	 * core/categories
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_categories( $attrs ) {
		$args = array(
			'echo'         => 0,
			'hide_empty'   => true,
			'hierarchical' => ! empty( $attrs['showHierarchy'] ),
			'show_count'   => ! empty( $attrs['showPostCounts'] ),
			'title_li'     => '',
		);

		if ( ! empty( $attrs['displayAsDropdown'] ) ) {
			$args['show_option_none'] = __( 'Select Category', 'cp-block-content' );
			$dropdown                 = wp_dropdown_categories(
				array_merge(
					$args,
					array(
						'id'   => 'cpbc-categories',
						'name' => 'cpbc-categories',
					)
				)
			);

			return '<div class="' . esc_attr( self::classes( $attrs, 'wp-block-categories' ) ) . '">' . $dropdown . '</div>';
		}

		$items = wp_list_categories( $args );

		if ( ! $items ) {
			return '';
		}

		return '<ul class="' . esc_attr( self::classes( $attrs, 'wp-block-categories wp-block-categories-list' ) ) . '">' . $items . '</ul>';
	}

	/**
	 * core/tag-cloud
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_tag_cloud( $attrs ) {
		$cloud = wp_tag_cloud(
			array(
				'taxonomy'   => ! empty( $attrs['taxonomy'] ) ? $attrs['taxonomy'] : 'post_tag',
				'show_count' => ! empty( $attrs['showTagCounts'] ),
				'number'     => isset( $attrs['numberOfTags'] ) ? (int) $attrs['numberOfTags'] : 45,
				'smallest'   => isset( $attrs['smallestFontSize'] ) ? (float) $attrs['smallestFontSize'] : 8,
				'largest'    => isset( $attrs['largestFontSize'] ) ? (float) $attrs['largestFontSize'] : 22,
				'unit'       => 'pt',
				'echo'       => 0,
			)
		);

		if ( ! $cloud ) {
			return '';
		}

		return '<p class="' . esc_attr( self::classes( $attrs, 'wp-block-tag-cloud' ) ) . '">' . $cloud . '</p>';
	}

	/**
	 * core/calendar
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_calendar( $attrs ) {
		$calendar = get_calendar( true, false );

		if ( ! $calendar ) {
			return '';
		}

		return '<div class="' . esc_attr( self::classes( $attrs, 'wp-block-calendar' ) ) . '">' . $calendar . '</div>';
	}

	/**
	 * core/search
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_search( $attrs ) {
		$label       = isset( $attrs['label'] ) ? $attrs['label'] : __( 'Search', 'cp-block-content' );
		$button_text = isset( $attrs['buttonText'] ) ? $attrs['buttonText'] : __( 'Search', 'cp-block-content' );
		$placeholder = isset( $attrs['placeholder'] ) ? $attrs['placeholder'] : '';
		$id          = 'cpbc-search-' . wp_rand( 1000, 9999 );
		$hide_label  = isset( $attrs['showLabel'] ) && ! $attrs['showLabel'];

		$html  = '<form role="search" method="get" class="' . esc_attr( self::classes( $attrs, 'wp-block-search' ) ) . '" action="' . esc_url( home_url( '/' ) ) . '">';
		$html .= '<label for="' . esc_attr( $id ) . '" class="wp-block-search__label' . ( $hide_label ? ' screen-reader-text' : '' ) . '">' . esc_html( $label ) . '</label>';
		$html .= '<div class="wp-block-search__inside-wrapper">';
		$html .= '<input type="search" id="' . esc_attr( $id ) . '" class="wp-block-search__input" name="s" value="' . esc_attr( get_search_query() ) . '"';
		$html .= $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '';
		$html .= ' required />';

		if ( empty( $attrs['buttonPosition'] ) || 'no-button' !== $attrs['buttonPosition'] ) {
			$html .= '<button type="submit" class="wp-block-search__button wp-element-button">' . esc_html( $button_text ) . '</button>';
		}

		$html .= '</div></form>';

		return $html;
	}

	/**
	 * core/page-list
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_page_list( $attrs ) {
		$items = wp_list_pages(
			array(
				'title_li' => '',
				'echo'     => 0,
				'sort_column' => 'menu_order,post_title',
			)
		);

		if ( ! $items ) {
			return '';
		}

		return '<ul class="' . esc_attr( self::classes( $attrs, 'wp-block-page-list' ) ) . '">' . $items . '</ul>';
	}

	/**
	 * core/loginout
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_loginout( $attrs ) {
		$redirect = ! empty( $attrs['redirectToCurrent'] ) ? get_permalink() : '';

		return '<div class="' . esc_attr( self::classes( $attrs, 'wp-block-loginout' ) ) . '">'
			. wp_loginout( $redirect, false )
			. '</div>';
	}

	/**
	 * core/site-title
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_site_title( $attrs ) {
		$title = get_bloginfo( 'name' );

		if ( ! $title ) {
			return '';
		}

		$tag = isset( $attrs['level'] ) && (int) $attrs['level'] > 0
			? 'h' . (int) $attrs['level']
			: 'h1';

		$link = ( ! isset( $attrs['isLink'] ) || $attrs['isLink'] )
			? '<a href="' . esc_url( home_url( '/' ) ) . '" rel="home">' . esc_html( $title ) . '</a>'
			: esc_html( $title );

		return '<' . $tag . ' class="' . esc_attr( self::classes( $attrs, 'wp-block-site-title' ) ) . '">' . $link . '</' . $tag . '>';
	}

	/**
	 * core/site-tagline
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_site_tagline( $attrs ) {
		$tagline = get_bloginfo( 'description' );

		if ( ! $tagline ) {
			return '';
		}

		return '<p class="' . esc_attr( self::classes( $attrs, 'wp-block-site-tagline' ) ) . '">' . esc_html( $tagline ) . '</p>';
	}

	/**
	 * core/site-logo
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	public static function render_site_logo( $attrs ) {
		$logo_id = get_theme_mod( 'custom_logo' );

		if ( ! $logo_id ) {
			return '';
		}

		$width = isset( $attrs['width'] ) ? (int) $attrs['width'] : 0;
		$image = wp_get_attachment_image(
			$logo_id,
			'full',
			false,
			array(
				'class' => 'custom-logo',
				'style' => $width ? 'width:' . $width . 'px;height:auto;' : '',
			)
		);

		if ( ! $image ) {
			return '';
		}

		if ( ! isset( $attrs['isLink'] ) || $attrs['isLink'] ) {
			$image = '<a href="' . esc_url( home_url( '/' ) ) . '" class="custom-logo-link" rel="home">' . $image . '</a>';
		}

		return '<div class="' . esc_attr( self::classes( $attrs, 'wp-block-site-logo' ) ) . '">' . $image . '</div>';
	}
}

=== Block Content for ClassicPress ===
Contributors: dannycarlton
Tags: classicpress, blocks, gutenberg, migration, theme-json
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Renders block-editor content on ClassicPress. For sites migrated from WordPress
where pages now come up blank.

== Description ==

Move a WordPress site to ClassicPress and pages built in the block editor can
render as nothing at all. No error, no warning, no broken layout - just an empty
content area.

The reason is that ClassicPress 2.x ships no block layer. `wp-includes/` has no
`blocks/` directory, no `class-wp-block.php`, no `class-wp-theme-json.php`, and
`wp-includes/css/` has no `dist/block-library/`. Three things follow:

1. **Block markup is never parsed.** Static blocks survive by accident, because
   their HTML sits between the comment delimiters. Dynamic and self-closing
   blocks - a pattern reference, a Latest Posts list, a search form - stored no
   markup at all, so they render as nothing.

2. **theme.json is never read.** Every `--wp--preset--*` and `--wp--custom--*`
   reference in your theme's stylesheets resolves to nothing, and any
   `@font-face` the theme declared through `theme.json` is never emitted. The
   theme's bundled font files sit on disk, used by nothing.

3. **The core block stylesheet is absent**, so every `.wp-block-*` class in your
   content is unstyled.

This plugin fixes all three.

= What it does =

* Parses block markup and renders it, reimplementing the block grammar that
  ClassicPress stubs out.
* Finds and renders theme block patterns from the theme's `/patterns` directory,
  which ClassicPress never scans. Child theme overrides parent.
* Reads `theme.json` from parent and child themes, merges them, and generates
  the CSS custom properties, `@font-face` rules, utility classes and element
  styles WordPress would have produced.
* Supplies a core block stylesheet.
* Defines the block registry classes ClassicPress leaves out -
  `WP_Block_Pattern_Categories_Registry`, `WP_Block_Patterns_Registry`,
  `WP_Block_Styles_Registry` and `WP_Block_Type_Registry`. ClassicPress stubs
  the block functions but not these, and a block theme that addresses one
  directly throws a fatal error on `init`, before the admin can load.
* Provides render callbacks for the dynamic blocks that turn up on ordinary
  sites: Pattern, Shortcode, Reusable Block, Latest Posts, Latest Comments,
  Archives, Categories, Tag Cloud, Calendar, Search, Page List, Login/out, Site
  Title, Site Tagline and Site Logo.
* Reports, under Tools -> Block Content, exactly which blocks your content uses
  and which of them cannot be rendered.

= What it cannot do =

Be clear about this before you rely on it.

* **Query Loop and the post-\* block family cannot be recovered.** They belong to
  full site editing. Their output was generated in PHP at display time and
  nothing was stored, and ClassicPress has no equivalent to rebuild them
  against.
* **Block themes and template parts are out of scope.** This plugin fixes
  content, not templates.
* **The theme.json reader is not a reimplementation of `WP_Theme_JSON`**, which
  runs to several thousand lines in WordPress. It covers presets, font faces,
  element styles and block styles - the parts classic themes actually depend on.
  Unusual settings may not carry across.
* **Third-party plugin blocks** will not render unless that plugin still
  functions on ClassicPress.

The Tools screen lists any dynamic block in your content that has no renderer,
so you can see what is missing rather than discovering it on a live page.

= Complete block styling =

The bundled `assets/css/blocks.css` covers common blocks. For every core block,
copy `wp-includes/css/dist/block-library/style.css` out of any WordPress install
and save it as `assets/css/block-library.css` in this plugin's folder. The plugin
will load that instead. It is GPLv2, so redistributing it is permitted - it is
not bundled here only to keep the plugin's own licensing unambiguous.

= For developers =

Register a renderer for a block this plugin does not cover:

    add_action( 'cpbc_register_blocks', function () {
        CPBC_Renderer::register_block( 'core/rss', function ( $attrs, $content, $block ) {
            return '...';
        } );
    } );

Filters: `cpbc_needs_block_layer`, `cpbc_dynamic_blocks`, `cpbc_render_block`,
`cpbc_render_pattern`, `cpbc_pattern_directories`.

== Installation ==

1. Upload the `cp-block-content` folder to `wp-content/plugins/`.
2. Activate it.
3. Visit Tools -> Block Content to see what was detected.

On WordPress the plugin detects a working block layer and does nothing at all,
so it is safe to leave installed on a site you might migrate back.

== Frequently Asked Questions ==

= Why not just check whether do_blocks() exists? =

Because it does exist. ClassicPress defines a polyfill for it in
`wp-includes/classicpress/class-wp-compat.php` that returns an empty string,
alongside stubs for `register_block_type()`, `parse_blocks()`, `has_blocks()`
and others. Those stubs exist to stop block-aware themes throwing fatal errors,
not to render anything. Feature-detecting on them gives you the wrong answer.
This plugin uses `classicpress_version()`, which is the documented way to detect
ClassicPress.

= My page is still blank. =

Check Tools -> Block Content. If a dynamic block in your content is listed as
"not rendered", that is your answer. If the page uses a pattern reference and no
patterns are listed, the theme's `/patterns` files have no `Slug:` header for
the plugin to match on.

= Does this convert my content? =

No. Nothing is written to the database. Rendering happens on `the_content` at
display time, so deactivating the plugin returns the site to exactly where it
was.

== Changelog ==

= 1.0.0 =
* Initial release.

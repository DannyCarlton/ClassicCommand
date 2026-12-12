<?php
/**
 * Admin status screen.
 *
 * The failure mode this plugin exists to fix is silent: a page renders as
 * nothing at all and there is no error anywhere. So the plugin reports what it
 * detected, what it found, and - most usefully - which dynamic blocks are in use
 * on the site that it cannot render.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Admin {

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CPBC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the Tools submenu page.
	 */
	public static function menu() {
		add_management_page(
			__( 'Block Content', 'cp-block-content' ),
			__( 'Block Content', 'cp-block-content' ),
			'manage_options',
			'cp-block-content',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Add a Status link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'tools.php?page=cp-block-content' );

		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Status', 'cp-block-content' ) . '</a>' );

		return $links;
	}

	/**
	 * Scan published content for block usage.
	 *
	 * @return array Block name => count.
	 */
	private static function scan() {
		global $wpdb;

		$rows = $wpdb->get_col(
			"SELECT post_content FROM {$wpdb->posts}
			 WHERE post_status IN ('publish','draft','private')
			 AND post_type NOT IN ('revision','attachment')
			 AND post_content LIKE '%<!-- wp:%'
			 LIMIT 500"
		);

		$counts = array();

		foreach ( $rows as $content ) {
			if ( ! preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)/', $content, $m, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $m as $match ) {
				$name = ( '' !== $match[1] ) ? $match[1] . $match[2] : 'core/' . $match[2];

				$counts[ $name ] = isset( $counts[ $name ] ) ? $counts[ $name ] + 1 : 1;
			}
		}

		arsort( $counts );

		return $counts;
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'cp-block-content' ) );
		}

		$active   = cpbc_needs_block_layer();
		$sheet    = class_exists( 'CPBC_Assets' ) ? CPBC_Assets::block_stylesheet() : array( 'core' => false );
		$patterns = class_exists( 'CPBC_Patterns' ) ? CPBC_Patterns::titles() : array();
		$counts   = self::scan();

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Block Content for ClassicPress', 'cp-block-content' ); ?></h1>

			<?php if ( ! $active ) : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'This site has a working block layer, so the plugin is standing aside and doing nothing. That is the correct behaviour on WordPress.', 'cp-block-content' ); ?></p>
				</div>
			<?php else : ?>
				<div class="notice notice-success inline">
					<p><?php esc_html_e( 'No block layer detected. The plugin is rendering block content.', 'cp-block-content' ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'cp-block-content' ); ?></h2>
			<table class="widefat striped" style="max-width:60em">
				<tbody>
					<tr>
						<td><strong><?php esc_html_e( 'Platform', 'cp-block-content' ); ?></strong></td>
						<td>
							<?php
							echo function_exists( 'classicpress_version' )
								? 'ClassicPress ' . esc_html( classicpress_version() )
								: 'WordPress ' . esc_html( get_bloginfo( 'version' ) );
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'theme.json found', 'cp-block-content' ); ?></strong></td>
						<td>
							<?php
							echo class_exists( 'CPBC_Theme_JSON' ) && CPBC_Theme_JSON::exists()
								? esc_html__( 'Yes - presets and font faces are being generated from it.', 'cp-block-content' )
								: esc_html__( 'No. The active theme does not ship one, so no presets are needed.', 'cp-block-content' );
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Block stylesheet', 'cp-block-content' ); ?></strong></td>
						<td>
							<?php if ( ! empty( $sheet['core'] ) ) : ?>
								<?php esc_html_e( 'Using the official WordPress block stylesheet you supplied.', 'cp-block-content' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Using the bundled fallback, which covers common blocks only.', 'cp-block-content' ); ?>
								<br>
								<span class="description">
									<?php
									printf(
										/* translators: %s: file path */
										esc_html__( 'For complete coverage, copy wp-includes/css/dist/block-library/style.css out of any WordPress install and save it as %s', 'cp-block-content' ),
										'<code>' . esc_html( 'cp-block-content/assets/css/block-library.css' ) . '</code>'
									);
									?>
								</span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Theme patterns found', 'cp-block-content' ); ?></strong></td>
						<td><?php echo (int) count( $patterns ); ?></td>
					</tr>
				</tbody>
			</table>

			<?php if ( ! empty( $patterns ) ) : ?>
				<h2><?php esc_html_e( 'Theme patterns', 'cp-block-content' ); ?></h2>
				<p class="description"><?php esc_html_e( 'These can be rendered by slug. Use the shortcode shown, or leave the pattern reference in your page content and it will be expanded automatically.', 'cp-block-content' ); ?></p>
				<table class="widefat striped" style="max-width:60em">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Title', 'cp-block-content' ); ?></th>
							<th><?php esc_html_e( 'Slug', 'cp-block-content' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $patterns as $slug => $title ) : ?>
							<tr>
								<td><?php echo esc_html( $title ); ?></td>
								<td><code><?php echo esc_html( $slug ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Blocks used in your content', 'cp-block-content' ); ?></h2>

			<?php if ( empty( $counts ) ) : ?>
				<p><?php esc_html_e( 'No block markup found in any post or page.', 'cp-block-content' ); ?></p>
			<?php else : ?>
				<p class="description">
					<?php esc_html_e( 'Static blocks store their own markup and always render. Dynamic blocks stored nothing - WordPress generated their output in PHP each time a page loaded - so each one needs a renderer. Anything marked "not rendered" will be missing from the page.', 'cp-block-content' ); ?>
				</p>
				<table class="widefat striped" style="max-width:60em">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Block', 'cp-block-content' ); ?></th>
							<th><?php esc_html_e( 'Occurrences', 'cp-block-content' ); ?></th>
							<th><?php esc_html_e( 'Status', 'cp-block-content' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $counts as $name => $count ) : ?>
							<?php
							$handled = class_exists( 'CPBC_Renderer' ) && CPBC_Renderer::has_callback( $name );
							$dynamic = class_exists( 'CPBC_Renderer' )
								&& in_array( $name, CPBC_Renderer::dynamic_blocks(), true );
							?>
							<tr>
								<td><code><?php echo esc_html( $name ); ?></code></td>
								<td><?php echo (int) $count; ?></td>
								<td>
									<?php if ( $handled ) : ?>
										<span style="color:#046b02"><?php esc_html_e( 'Rendered', 'cp-block-content' ); ?></span>
									<?php elseif ( $dynamic ) : ?>
										<span style="color:#b32d2e"><strong><?php esc_html_e( 'Not rendered - no renderer for this dynamic block', 'cp-block-content' ); ?></strong></span>
									<?php else : ?>
										<span><?php esc_html_e( 'Static - markup is in the content', 'cp-block-content' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Known limits', 'cp-block-content' ); ?></h2>
			<ul class="ul-disc" style="max-width:60em">
				<li><?php esc_html_e( 'Query Loop and the post-* block family belong to full site editing. Their content was never stored, and there is no ClassicPress equivalent to rebuild it against. They cannot be recovered.', 'cp-block-content' ); ?></li>
				<li><?php esc_html_e( 'Template parts and block themes are out of scope entirely. This plugin fixes content, not templates.', 'cp-block-content' ); ?></li>
				<li><?php esc_html_e( 'The theme.json reader covers presets, font faces, element styles and block styles. It is not a full reimplementation of WordPress\'s theme.json engine, so unusual settings may not carry across.', 'cp-block-content' ); ?></li>
				<li><?php esc_html_e( 'Blocks from third-party plugins that registered their own render callbacks will not render unless that plugin still works on ClassicPress.', 'cp-block-content' ); ?></li>
			</ul>
		</div>
		<?php
	}
}

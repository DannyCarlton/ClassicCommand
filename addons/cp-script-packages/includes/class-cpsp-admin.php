<?php
/**
 * Settings, Script Packages: switch groups on and off, and see which scripts each group
 * registers, which ones something else already registered, and which active plugins ask
 * for them.
 *
 * @package CP_Script_Packages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPSP_Admin {

	const SLUG = 'cp-script-packages';

	public static function hook() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CPSP_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function menu() {
		$hook = add_options_page( 'Script Packages', 'Script Packages', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'save' ) );
		}
	}

	/** Saves the form before the page is drawn, then reloads it, so the page shows the new state. */
	public static function save() {
		if ( ! isset( $_POST['cpsp_save'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'cpsp_save' );
		$data = CPSP_Loader::instance()->data();
		$want = isset( $_POST['cpsp_group'] ) && is_array( $_POST['cpsp_group'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['cpsp_group'] ) ) : array();
		$opt  = array();
		foreach ( array_keys( $data['groups'] ) as $key ) {
			$opt[ $key ] = in_array( $key, $want, true );
		}
		update_option( CPSP_Loader::OPTION, $opt );
		wp_safe_redirect( add_query_arg( 'saved', '1', admin_url( 'options-general.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">Settings</a>' );
		return $links;
	}

	/**
	 * Script handles the active plugins list as dependencies in their *.asset.php files,
	 * handle => plugin names. Read as text, not run. Kept for an hour per set of active plugins.
	 *
	 * @return array
	 */
	public static function asked_for() {
		$active = (array) get_option( 'active_plugins', array() );
		sort( $active );
		$key    = 'cpsp_asked_' . md5( implode( '|', $active ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$asked = array();
		$skip  = array( 'node_modules', '.git', 'vendor', 'tests', 'test' );
		foreach ( $active as $file ) {
			$dir = dirname( WP_PLUGIN_DIR . '/' . $file );
			if ( dirname( $file ) === '.' || ! is_dir( $dir ) || 'cp-script-packages' === dirname( $file ) ) {
				continue;
			}
			$info  = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
			$name  = '' !== $info['Name'] ? $info['Name'] : dirname( $file );
			$count = 0;
			try {
				$it = new RecursiveIteratorIterator(
					new RecursiveCallbackFilterIterator(
						new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
						function ( $f ) use ( $skip ) {
							return ! ( $f->isDir() && in_array( $f->getFilename(), $skip, true ) );
						}
					)
				);
				foreach ( $it as $f ) {
					if ( ++$count > 5000 ) {
						break;
					}
					if ( ! $f->isFile() || '.asset.php' !== substr( $f->getFilename(), -10 ) || $f->getSize() > 20000 ) {
						continue;
					}
					$text = (string) file_get_contents( $f->getPathname() );
					if ( ! preg_match( "~dependencies'[[:space:]]*=>[[:space:]]*(array[(]|[[])([^])]*)~", $text, $m ) ) {
						continue;
					}
					preg_match_all( "~'([a-z0-9-]+)'~", $m[2], $deps );
					foreach ( $deps[1] as $h ) {
						$asked[ $h ][ $name ] = true;
					}
				}
			} catch ( Exception $e ) {
				continue;
			}
		}
		foreach ( $asked as $h => $names ) {
			$asked[ $h ] = array_keys( $names );
		}
		set_transient( $key, $asked, HOUR_IN_SECONDS );
		return $asked;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$loader = CPSP_Loader::instance();
		$data   = $loader->data();
		$saved  = ! empty( $_GET['saved'] );

		$on    = $loader->enabled();
		$asked = self::asked_for();
		wp_scripts();
		$needed_by = array();
		foreach ( $data['groups'] as $key => $g ) {
			foreach ( $g['requires'] as $need ) {
				$needed_by[ $need ][] = $g['label'];
			}
		}
		?>
		<div class="wrap">
			<h1>Script Packages for ClassicPress</h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Saved.</p></div>
			<?php endif; ?>
			<p>
				ClassicPress leaves out the JavaScript packages WordPress uses for its block editor. Some plugins build their own settings pages with them too, and WordPress skips a script whose packages are missing, so those pages come up blank.
				This plugin registers WordPress <?php echo esc_html( $data['wordpress'] ); ?>&rsquo;s copies of them. Registering loads nothing: a script is only sent to the browser on a page that asks for it.
				A script that ClassicPress or another plugin already registers is left alone.
			</p>
			<form method="post">
				<?php wp_nonce_field( 'cpsp_save' ); ?>
				<?php foreach ( $data['groups'] as $key => $g ) : ?>
					<?php
					$kb = 0;
					foreach ( $g['scripts'] as $s ) {
						$kb += $s['bytes'];
					}
					foreach ( $g['styles'] as $s ) {
						$kb += $s['bytes'];
					}
					$kb    = (int) round( $kb / 1024 );
					$users = array();
					foreach ( array_keys( $g['scripts'] ) as $h ) {
						if ( isset( $asked[ $h ] ) ) {
							$users = array_merge( $users, $asked[ $h ] );
						}
					}
					$users = array_unique( $users );
					sort( $users );
					$saved_opt = get_option( CPSP_Loader::OPTION, array() );
					$checked   = ! is_array( $saved_opt ) || ! isset( $saved_opt[ $key ] ) || $saved_opt[ $key ];
					?>
					<h2 style="margin-top:1.6em;">
						<label>
							<input type="checkbox" name="cpsp_group[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $checked ); ?>>
							<?php echo esc_html( $g['label'] ); ?>
						</label>
						<span style="font-weight:normal;font-size:13px;color:#646970;">
							&middot; <?php echo count( $g['scripts'] ); ?> scripts<?php echo $g['styles'] ? ', ' . count( $g['styles'] ) . ' styles' : ''; ?>, <?php echo esc_html( number_format_i18n( $kb ) ); ?> KB
							&middot; <?php echo ! empty( $on[ $key ] ) ? '<strong style="color:#00a32a;">on</strong>' : 'off'; ?>
						</span>
					</h2>
					<p style="max-width:60em;"><?php echo esc_html( $g['description'] ); ?></p>
					<?php if ( ! empty( $needed_by[ $key ] ) ) : ?>
						<p><em><?php echo esc_html( implode( ', ', $needed_by[ $key ] ) ); ?> needs this group, so it stays on while <?php echo 1 === count( $needed_by[ $key ] ) ? 'that one is' : 'those are'; ?> on.</em></p>
					<?php endif; ?>
					<p>
						<?php if ( $users ) : ?>
							Active plugins that ask for scripts in this group: <strong><?php echo esc_html( implode( ', ', $users ) ); ?></strong>.
						<?php else : ?>
							No active plugin lists a script in this group in its build files (some load them another way).
						<?php endif; ?>
					</p>
					<details>
						<summary>Scripts</summary>
						<table class="widefat striped" style="max-width:60em;margin-top:.5em;">
							<thead><tr><th>Handle</th><th>Size</th><th>State</th><th>Asked for by</th></tr></thead>
							<tbody>
							<?php foreach ( $g['scripts'] as $h => $s ) : ?>
								<tr>
									<td><code><?php echo esc_html( $h ); ?></code></td>
									<td><?php echo esc_html( number_format_i18n( max( 1, round( $s['bytes'] / 1024 ) ) ) ); ?> KB</td>
									<td>
										<?php
										if ( isset( $loader->added[ $h ] ) ) {
											echo 'Registered by this plugin';
										} elseif ( isset( $loader->skipped[ $h ] ) ) {
											echo 'Already registered elsewhere, left alone';
										} else {
											echo 'Off';
										}
										?>
									</td>
									<td><?php echo isset( $asked[ $h ] ) ? esc_html( implode( ', ', $asked[ $h ] ) ) : ''; ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</details>
				<?php endforeach; ?>
				<p class="submit"><button type="submit" name="cpsp_save" value="1" class="button button-primary">Save</button></p>
			</form>
			<p style="color:#646970;">
				Files from WordPress <?php echo esc_html( $data['wordpress'] ); ?>, built <?php echo esc_html( $data['built'] ); ?> by tools/build-script-packages.php in Classic Command.
				Scripts made only for the block editor (wp-blocks, wp-block-editor, wp-edit-post and others) are not included: ClassicPress has no block editor for them to run in.
			</p>
		</div>
		<?php
	}
}

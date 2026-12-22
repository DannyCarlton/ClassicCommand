<?php
/**
 * Classic Command: one page for every WordPress / ClassicPress site
 * running the Classic Command Agent.
 *
 * @package ClassicCommand
 * @author  Danny Carlton <https://dannycarlton.com>
 * @license GPL-2.0-or-later
 * @link    https://github.com/DannyCarlton/ClassicCommand
 */

require __DIR__ . '/lib/functions.php';

header( 'X-Frame-Options: DENY' );
header( 'X-Content-Type-Options: nosniff' );
header( 'Referrer-Policy: no-referrer' );
header( 'Cache-Control: no-store' );

// A just-installed update asks this address whether the new code loads (see
// cpm_update_selfcheck()). No login: it only answers with the version, and only to
// the random one-time token the updater stored a moment earlier.
if ( isset( $_GET['selfcheck'] ) && cpm_config( 'configured' ) ) {
	header( 'Content-Type: application/json; charset=utf-8' );
	$cpm_sc = cpm_store()->get( 'selfcheck' );
	$cpm_ok = is_array( $cpm_sc ) && $cpm_sc['expires'] > time() && hash_equals( (string) $cpm_sc['token'], (string) $_GET['selfcheck'] );
	echo json_encode( $cpm_ok ? array( 'ok' => true, 'version' => CPM_VERSION ) : array( 'ok' => false ) );
	exit;
}

session_name( 'cpmanager' );
session_set_cookie_params( array(
	'lifetime' => 0,
	'path'     => rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' ) . '/',
	'secure'   => ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'],
	'httponly' => true,
	'samesite' => 'Strict',
) );
session_start();

function h( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

/**
 * A message for the next page view. Long actions close the session while they
 * run (so other tabs and the progress window keep working); this reopens it.
 */
function cpm_flash( $type, $text, array $log = array() ) {
	if ( PHP_SESSION_ACTIVE !== session_status() ) {
		@session_start();
	}
	$_SESSION['flash'][] = array( 'type' => $type, 'text' => $text, 'log' => $log );
	session_write_close();
}

function cpm_redirect() {
	// Keep the page being viewed (?site=ID or ?view=NAME), so a form sent from it comes back to it.
	$to = strtok( $_SERVER['REQUEST_URI'], '?' );
	if ( isset( $_GET['site'] ) && is_string( $_GET['site'] ) && '' !== $_GET['site'] ) {
		$to .= '?site=' . rawurlencode( $_GET['site'] );
	} elseif ( isset( $_GET['view'] ) && is_string( $_GET['view'] ) && preg_match( '/^[a-z]+$/', $_GET['view'] ) ) {
		$to .= '?view=' . $_GET['view'];
	}
	header( 'Location: ' . $to );
	exit;
}

function cpm_csrf() {
	if ( empty( $_SESSION['csrf'] ) ) {
		$_SESSION['csrf'] = bin2hex( random_bytes( 16 ) );
	}
	return $_SESSION['csrf'];
}

/** Every site's id and name, for the page to ask for each site in its own request. */
function cpm_site_labels_json() {
	$out = array();
	foreach ( cpm_sites() as $id => $site ) {
		$out[] = array( 'id' => (string) $id, 'label' => (string) $site['label'] );
	}
	return json_encode( $out, JSON_INVALID_UTF8_SUBSTITUTE );
}

function cpm_when( $ts ) {
	return $ts ? date( 'M j, g:i a', (int) $ts ) : '';
}

/* ----------------------------------------------------------------------
 * First-run setup: storage, password, time zone. Writes config.php.
 * Shown only while there is no config.php with a password in it.
 * To run it again later, rename config.php; stored data is kept.
 * -------------------------------------------------------------------- */

if ( ! cpm_config( 'configured' ) ) {
	$avail    = CPM_Store::available();
	$defaults = cpm_config_defaults();
	$f        = array(
		'storage'  => $avail['sqlite'] ? 'sqlite' : 'files',
		'data_dir' => $defaults['data_dir'],
		'timezone' => $defaults['timezone'],
		'db'       => $defaults['db'],
		'import'   => true,
	);
	$err    = null;
	$manual = null;

	if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['setup'] ) ) {
		$f['storage']  = isset( $_POST['storage'] ) ? (string) $_POST['storage'] : 'files';
		// In Docker the data folder is the volume; anything kept elsewhere is lost when the container is recreated.
		$f['data_dir'] = cpm_in_docker() ? $defaults['data_dir'] : trim( isset( $_POST['data_dir'] ) ? (string) $_POST['data_dir'] : '' );
		$f['timezone'] = isset( $_POST['timezone'] ) ? (string) $_POST['timezone'] : 'UTC';
		$f['import']   = ! empty( $_POST['import'] );
		foreach ( array( 'host', 'port', 'name', 'user', 'pass', 'prefix' ) as $k ) {
			$f['db'][ $k ] = trim( isset( $_POST[ 'db_' . $k ] ) ? (string) $_POST[ 'db_' . $k ] : '' );
		}
		$pw  = isset( $_POST['pw'] ) ? (string) $_POST['pw'] : '';
		$pw2 = isset( $_POST['pw2'] ) ? (string) $_POST['pw2'] : '';

		try {
			if ( ! isset( $_POST['csrf'] ) || ! hash_equals( cpm_csrf(), (string) $_POST['csrf'] ) ) {
				throw new RuntimeException( 'The form expired. Please try again.' );
			}
			if ( empty( $avail[ $f['storage'] ] ) ) {
				throw new RuntimeException( 'That storage type is not available in this PHP.' );
			}
			if ( strlen( $pw ) < 10 ) {
				throw new RuntimeException( 'The password needs at least 10 characters.' );
			}
			if ( $pw !== $pw2 ) {
				throw new RuntimeException( 'The two passwords don\'t match.' );
			}
			if ( '' === $f['data_dir'] ) {
				throw new RuntimeException( 'Enter a data folder.' );
			}
			if ( ! in_array( $f['timezone'], timezone_identifiers_list(), true ) ) {
				throw new RuntimeException( 'Pick a time zone from the list.' );
			}
			if ( 'mysql' === $f['storage'] && ( '' === $f['db']['name'] || '' === $f['db']['user'] ) ) {
				throw new RuntimeException( 'Enter the database name and user.' );
			}
			if ( ! preg_match( '/^[A-Za-z0-9_]*$/', $f['db']['prefix'] ) ) {
				throw new RuntimeException( 'The table prefix may only use letters, numbers and underscores.' );
			}

			$cfg                  = $defaults;
			$cfg['password_hash'] = password_hash( $pw, PASSWORD_DEFAULT );
			$cfg['storage']       = $f['storage'];
			$cfg['data_dir']      = rtrim( str_replace( '\\', '/', $f['data_dir'] ), '/' );
			$cfg['timezone']      = $f['timezone'];
			if ( 'mysql' === $f['storage'] ) {
				$cfg['db'] = $f['db'];
			}
			if ( 'sqlite' === $f['storage'] ) {
				$existing = glob( $cfg['data_dir'] . '/cpm-*.sqlite' );
				// A random name, so the file can't be guessed on a server that ignores .htaccess.
				$cfg['sqlite_file'] = $existing ? str_replace( '\\', '/', $existing[0] ) : $cfg['data_dir'] . '/cpm-' . bin2hex( random_bytes( 8 ) ) . '.sqlite';
			}

			// Connects (and creates the tables) or throws with the reason.
			$store = CPM_Store::make( $cfg );

			$copied = 0;
			if ( $f['import'] && 'files' !== $cfg['storage'] && is_file( $cfg['data_dir'] . '/sites.php' ) ) {
				$copied = $store->import_from( new CPM_Store_Files( $cfg['data_dir'] ) );
			}
			$store->log( 'Setup finished: storage ' . $cfg['storage'] . ( $copied ? ", copied $copied site(s) from the data files" : '' ) );

			$php = "<?php\n// Classic Command settings, written by the setup screen on " . date( 'Y-m-d H:i' ) . ".\n"
				. "// See config.sample.php for what each setting does. Rename this file to run setup again.\n"
				. 'return ' . var_export( $cfg, true ) . ";\n";
			if ( false === @file_put_contents( CPM_ROOT . '/config.php', $php ) ) {
				$manual = $php;
			} else {
				header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
				exit;
			}
		} catch ( Exception $e ) {
			$err = $e->getMessage();
		}
	}

	$has_files = is_file( rtrim( str_replace( '\\', '/', $f['data_dir'] ), '/' ) . '/sites.php' );
	cpm_page_start( 'Set up' );
	?>
	<form method="post" class="card setup" autocomplete="off">
		<h2>Set up Classic Command</h2>
		<?php if ( $err ) : ?><p class="flash bad"><?php echo h( $err ); ?></p><?php endif; ?>
		<?php if ( $manual ) : ?>
			<div class="flash bad">
				<p>Setup worked, but this folder isn't writable, so config.php couldn't be saved. Create a file named config.php in <?php echo h( CPM_ROOT ); ?> with exactly this text, then reload the page:</p>
				<textarea readonly rows="14" class="mono" onclick="this.select()"><?php echo h( $manual ); ?></textarea>
			</div>
		<?php endif; ?>

		<fieldset>
			<legend>Where should the manager keep its data?</legend>
			<label class="choice"><input type="radio" name="storage" value="files" <?php echo 'files' === $f['storage'] ? 'checked' : ''; ?>>
				<b>Files</b>: no database. Fine for a few dozen sites.</label>
			<label class="choice <?php echo $avail['sqlite'] ? '' : 'muted'; ?>"><input type="radio" name="storage" value="sqlite" <?php echo 'sqlite' === $f['storage'] ? 'checked' : ''; ?> <?php echo $avail['sqlite'] ? '' : 'disabled'; ?>>
				<b>SQLite</b>: a single database file in the data folder, nothing to set up.<?php echo $avail['sqlite'] ? '' : ' (This PHP has no pdo_sqlite.)'; ?></label>
			<label class="choice <?php echo $avail['mysql'] ? '' : 'muted'; ?>"><input type="radio" name="storage" value="mysql" <?php echo 'mysql' === $f['storage'] ? 'checked' : ''; ?> <?php echo $avail['mysql'] ? '' : 'disabled'; ?>>
				<b>MariaDB or MySQL</b>: uses a database you create first.<?php echo $avail['mysql'] ? '' : ' (This PHP has no pdo_mysql.)'; ?></label>
		</fieldset>

		<fieldset id="dbfields">
			<legend>MariaDB / MySQL connection</legend>
			<div class="grid">
				<label>Host <input name="db_host" value="<?php echo h( $f['db']['host'] ); ?>"></label>
				<label>Port <input name="db_port" value="<?php echo h( $f['db']['port'] ); ?>" placeholder="3306"></label>
				<label>Database name <input name="db_name" value="<?php echo h( $f['db']['name'] ); ?>"></label>
				<label>Table prefix <input name="db_prefix" value="<?php echo h( $f['db']['prefix'] ); ?>"></label>
				<label>User <input name="db_user" value="<?php echo h( $f['db']['user'] ); ?>" autocomplete="off"></label>
				<label>Password <input type="password" name="db_pass" value="<?php echo h( $f['db']['pass'] ); ?>" autocomplete="new-password"></label>
			</div>
			<p class="small muted">The manager creates its three tables (<?php echo h( $f['db']['prefix'] ? $f['db']['prefix'] : 'cpm_' ); ?>sites, values, log) if they aren't there yet.</p>
		</fieldset>

		<fieldset>
			<legend>Data folder</legend>
			<?php if ( cpm_in_docker() ) : ?>
				<label><input name="data_dir" value="<?php echo h( $f['data_dir'] ); ?>" class="mono" readonly></label>
				<p class="small muted">This is the container's data volume (cpm-data in docker-compose.yml). It holds config.php, the agent download and, for Files or SQLite, the stored data, and the web server never serves it. It can't be changed here: anything kept outside the volume would be lost when the container is recreated.</p>
			<?php else : ?>
				<label><input name="data_dir" value="<?php echo h( $f['data_dir'] ); ?>" class="mono"></label>
				<p class="small muted">Holds the agent download and, for Files or SQLite, the stored data. A folder outside the web root is safest; this one blocks web access with .htaccess.</p>
			<?php endif; ?>
			<?php if ( $has_files ) : ?>
				<label class="choice"><input type="checkbox" name="import" value="1" <?php echo $f['import'] ? 'checked' : ''; ?>>
					Copy the sites already stored in this folder's data files into SQLite or MariaDB/MySQL.</label>
			<?php endif; ?>
		</fieldset>

		<fieldset>
			<legend>Manager password and time zone</legend>
			<div class="grid">
				<label>Password (10+ characters) <input type="password" name="pw" minlength="10" required autocomplete="new-password"></label>
				<label>Password again <input type="password" name="pw2" minlength="10" required autocomplete="new-password"></label>
			</div>
			<label>Time zone
				<select name="timezone">
					<?php foreach ( timezone_identifiers_list() as $tz ) : ?>
						<option <?php echo $tz === $f['timezone'] ? 'selected' : ''; ?>><?php echo h( $tz ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</fieldset>

		<input type="hidden" name="csrf" value="<?php echo h( cpm_csrf() ); ?>">
		<button class="btn primary" name="setup" value="1">Save and continue</button>
	</form>
	<script>
	(function () {
		var box = document.getElementById('dbfields');
		function show() {
			var c = document.querySelector('input[name=storage]:checked');
			box.style.display = c && c.value === 'mysql' ? '' : 'none';
		}
		document.querySelectorAll('input[name=storage]').forEach(function (r) { r.addEventListener('change', show); });
		show();
	})();
	</script>
	<?php
	cpm_page_end();
	exit;
}

/* ----------------------------------------------------------------------
 * Log in / out
 * -------------------------------------------------------------------- */

if ( isset( $_GET['logout'] ) ) {
	$_SESSION = array();
	session_destroy();
	header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
	exit;
}

if ( empty( $_SESSION['auth'] ) ) {
	// Passkey login: the page asks for a challenge, the browser signs it, the page sends the answer.
	if ( isset( $_GET['passkey'] ) ) {
		header( 'Content-Type: application/json; charset=utf-8' );
		try {
			$pk_why = cpm_pk_unavailable();
			if ( '' !== $pk_why ) {
				throw new RuntimeException( $pk_why );
			}
			if ( 'options' === $_GET['passkey'] ) {
				echo json_encode( cpm_pk_request_options() );
				exit;
			}
			if ( 'login' !== $_GET['passkey'] || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
				throw new RuntimeException( 'Unknown passkey request.' );
			}
			$pk_name = cpm_pk_login( $_POST );
			session_regenerate_id( true );
			$_SESSION['auth']     = true;
			$_SESSION['auth_via'] = 'passkey';
			cpm_log( 'Logged in with the passkey "' . $pk_name . '"' );
			echo json_encode( array( 'ok' => true ) );
		} catch ( Exception $e ) {
			sleep( 1 );
			echo json_encode( array( 'error' => $e->getMessage() ) );
		}
		exit;
	}
	$bad   = false;
	$pw_ok = cpm_password_login_allowed();
	if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['password'] ) ) {
		if ( $pw_ok && password_verify( $_POST['password'], cpm_config( 'password_hash' ) ) ) {
			session_regenerate_id( true );
			$_SESSION['auth']     = true;
			$_SESSION['auth_via'] = 'password';
			cpm_redirect();
		}
		sleep( 2 );
		$bad = true;
	}
	$pk_why  = cpm_pk_unavailable();
	$pk_here = cpm_pk_creds_here();
	$pk_rps  = array();
	foreach ( cpm_pk_data()['creds'] as $c ) {
		$pk_rps[ $c['rp'] ] = true;
	}
	cpm_page_start( 'Log in' );
	?>
	<form method="post" class="card narrow">
		<h2>Log in</h2>
		<?php if ( $bad ) : ?><p class="bad"><?php echo $pw_ok ? 'Wrong password.' : 'Password login is turned off. Use a passkey.'; ?></p><?php endif; ?>
		<?php if ( $pw_ok ) : ?>
			<label>Password <input type="password" name="password" autofocus required autocomplete="current-password"></label>
			<button class="btn primary">Log in</button>
		<?php endif; ?>
		<?php if ( '' === $pk_why && $pk_here ) : ?>
			<button type="button" class="btn<?php echo $pw_ok ? '' : ' primary'; ?> pk-login" id="pk-login">Log in with a passkey</button>
			<p class="small bad" id="pk-msg" role="alert" hidden></p>
		<?php elseif ( ! $pw_ok ) : ?>
			<p class="bad small"><?php echo h( 'Password login is turned off, and no passkey can be used here. ' . ( '' !== $pk_why ? $pk_why : 'This manager has passkeys for ' . implode( ', ', array_keys( $pk_rps ) ) . ', not for ' . cpm_pk_host() . '.' ) . ' Open the manager at the address your passkeys belong to.' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $pw_ok ) : ?>
			<p class="small muted">Lost every passkey? On the server, open config.php in the manager's folder and add the line <span class="mono">'password_login' =&gt; true,</span> just above its last line (the line above it must end with a comma). Then log in with your password, add a new passkey on the Login and passkeys page, and remove that line again.</p>
		<?php endif; ?>
	</form>
	<?php if ( '' === $pk_why && $pk_here ) : ?>
	<script>
	(function () {
		<?php echo cpm_pk_js(); ?>
		var b = document.getElementById('pk-login'), msg = document.getElementById('pk-msg');
		var say = function (t) { msg.textContent = t; msg.hidden = false; };
		if (!window.PublicKeyCredential || !navigator.credentials) { b.disabled = true; say('This browser can not use passkeys.'); return; }
		b.addEventListener('click', function () {
			msg.hidden = true;
			b.disabled = true;
			fetch('?passkey=options', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (o) {
				if (o.error) { throw new Error(o.error); }
				o.challenge = pkDec(o.challenge);
				return navigator.credentials.get({ publicKey: o });
			}).then(function (c) {
				var f = new FormData();
				f.append('id', pkEnc(c.rawId));
				f.append('client', pkEnc(c.response.clientDataJSON));
				f.append('auth', pkEnc(c.response.authenticatorData));
				f.append('sig', pkEnc(c.response.signature));
				if (c.response.userHandle) { f.append('user', pkEnc(c.response.userHandle)); }
				return fetch('?passkey=login', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
			}).then(function (r) {
				if (r.error) { throw new Error(r.error); }
				location.replace(location.pathname + location.search);
			}).catch(function (e) {
				b.disabled = false;
				say(pkWhy(e));
			});
		});
	})();
	</script>
	<?php endif; ?>
	<?php
	cpm_page_end();
	exit;
}

/* ----------------------------------------------------------------------
 * Progress of a running job (read by the update window every 1.5 seconds)
 * -------------------------------------------------------------------- */

if ( isset( $_GET['progress'] ) ) {
	session_write_close();
	header( 'Content-Type: application/json; charset=utf-8' );
	$report = cpm_job_report( (string) $_GET['progress'] );
	echo json_encode( $report ? $report : array( 'none' => true ) );
	exit;
}

/* ----------------------------------------------------------------------
 * Agent plugin download
 * -------------------------------------------------------------------- */

if ( isset( $_GET['download'] ) && 'agent' === $_GET['download'] ) {
	try {
		$zip = cpm_build_agent_zip();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="cp-guard-agent.zip"' );
		header( 'Content-Length: ' . filesize( $zip ) );
		readfile( $zip );
		exit;
	} catch ( Exception $e ) {
		cpm_flash( 'bad', $e->getMessage() );
		cpm_redirect();
	}
}

/* ----------------------------------------------------------------------
 * Adding a passkey (the Login and passkeys page asks for options, then sends the new key)
 * -------------------------------------------------------------------- */

if ( isset( $_GET['passkey'] ) ) {
	header( 'Content-Type: application/json; charset=utf-8' );
	try {
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['csrf'] ) || ! hash_equals( cpm_csrf(), (string) $_POST['csrf'] ) ) {
			throw new RuntimeException( 'The page expired. Reload it and try again.' );
		}
		$pk_why = cpm_pk_unavailable();
		if ( '' !== $pk_why ) {
			throw new RuntimeException( $pk_why );
		}
		if ( 'reg_options' === $_GET['passkey'] ) {
			echo json_encode( cpm_pk_creation_options() );
			exit;
		}
		if ( 'reg_finish' !== $_GET['passkey'] ) {
			throw new RuntimeException( 'Unknown passkey request.' );
		}
		$pk_name = cpm_pk_register( $_POST );
		cpm_log( 'Passkey added: "' . $pk_name . '" for ' . cpm_pk_rp_id() );
		cpm_flash( 'good', 'Passkey "' . $pk_name . '" added. Log out and log in with it to be sure it works.' );
		echo json_encode( array( 'ok' => true ) );
	} catch ( Exception $e ) {
		echo json_encode( array( 'error' => $e->getMessage() ) );
	}
	exit;
}

/* ----------------------------------------------------------------------
 * Actions
 * -------------------------------------------------------------------- */

if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
	if ( ! isset( $_POST['csrf'] ) || ! hash_equals( cpm_csrf(), (string) $_POST['csrf'] ) ) {
		cpm_flash( 'bad', 'The form expired. Please try again.' );
		cpm_redirect();
	}
	@set_time_limit( 0 );
	ignore_user_abort( true );
	// Let go of the session so other tabs and the progress window aren't kept waiting.
	session_write_close();
	$ajax = ! empty( $_SERVER['HTTP_X_CPM_AJAX'] );

	$action = isset( $_POST['action'] ) ? $_POST['action'] : '';
	$id     = isset( $_POST['site'] ) ? (string) $_POST['site'] : '';
	$sites  = cpm_sites();
	$site   = isset( $sites[ $id ] ) ? $sites[ $id ] : null;
	$label  = $site ? $site['label'] : '';
	$failed = null;

	try {
		switch ( $action ) {
			case 'add':
				$c  = cpm_parse_connection( isset( $_POST['connection'] ) ? $_POST['connection'] : '' );
				$id = substr( hash( 'sha256', $c['worker'] ), 0, 12 );
				$nick = ! empty( $sites[ $id ]['nickname'] ) ? $sites[ $id ]['nickname'] : '';
				cpm_save_site( $id, array(
					'label'    => '' !== $nick ? $nick : ( $c['name'] ? $c['name'] : $c['url'] ),
					'nickname' => $nick,
					'url'     => $c['url'],
					'worker'  => $c['worker'],
					'key'     => $c['key'],
					'added'   => time(),
					'managed' => isset( $sites[ $id ]['managed'] ) ? $sites[ $id ]['managed'] : false,
					'alerts'  => array(),
				) );
				try {
					cpm_refresh( $id );
					$st = cpm_sites()[ $id ]['status'];
					cpm_flash( 'good', 'Added ' . cpm_sites()[ $id ]['label'] . ': ' . $st['software'] . ' ' . ( $st['cp_version'] ? $st['cp_version'] : $st['wp_version'] ) . '.' );
					cpm_log( cpm_sites()[ $id ]['label'] . ': added' );
				} catch ( Exception $e ) {
					cpm_flash( 'bad', 'Saved the site, but the first check failed: ' . $e->getMessage() );
				}
				$_GET = array( 'site' => $id ); // show the new site's own page next
				break;

			case 'rename':
				if ( ! $site ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				// Collapse whitespace and keep it short; an empty name goes back to the site's own title.
				$nick = trim( preg_replace( '/\s+/u', ' ', isset( $_POST['nickname'] ) ? (string) $_POST['nickname'] : '' ) );
				$nick = function_exists( 'mb_substr' ) ? mb_substr( $nick, 0, 80 ) : substr( $nick, 0, 80 );
				$own  = ! empty( $site['status']['name'] ) ? $site['status']['name'] : $site['url'];
				$site['nickname'] = $nick;
				$site['label']    = '' !== $nick ? $nick : $own;
				cpm_save_site( $id, $site );
				cpm_log( $label . ': renamed in the manager to ' . $site['label'] );
				cpm_flash( 'good', '' !== $nick ? 'Renamed ' . $label . ' to ' . $nick . ' in Classic Command. The site\'s own title is unchanged.' : $label . ' is shown by its own title again: ' . $own . '.' );
				$_GET = array( 'site' => $id );
				break;

			case 'remove':
				cpm_delete_site( $id );
				cpm_log( $label . ': removed from the manager (the agent and lock stay on the site)' );
				cpm_flash( 'good', 'Removed ' . $label . ' from the manager. The agent and its lock are still on the site.' );
				break;

			case 'refresh':
				if ( $ajax ) {
					// One step of Check all sites: the page asks for each site in its own request, so a
					// long list never runs into the web server's time limit (504 Gateway Timeout).
					try {
						$alerts = cpm_refresh( $id );
					} catch ( Exception $e ) {
						$failed = $e->getMessage();
						if ( $site ) {
							$s          = cpm_sites()[ $id ];
							$s['error'] = $failed;
							cpm_save_site( $id, $s );
						}
					}
					break;
				}
				$alerts = cpm_refresh( $id );
				cpm_flash( $alerts ? 'bad' : 'good', $label . ': checked.' . ( $alerts ? ' New alerts below.' : '' ), $alerts );
				break;

			case 'refresh_all':
				$lines = array();
				foreach ( array_keys( $sites ) as $sid ) {
					try {
						foreach ( cpm_refresh( $sid ) as $a ) {
							$lines[] = $sites[ $sid ]['label'] . ': ' . $a;
						}
					} catch ( Exception $e ) {
						$s          = cpm_sites()[ $sid ];
						$s['error'] = $e->getMessage();
						cpm_save_site( $sid, $s );
						$lines[] = $sites[ $sid ]['label'] . ': ' . $e->getMessage();
					}
				}
				cpm_flash( $lines ? 'bad' : 'good', 'Checked ' . count( $sites ) . ' site(s).', $lines );
				break;

			case 'install':
				if ( $site && ! empty( $site['keep_wp'] ) && isset( $site['status']['software'] ) && 'WordPress' === $site['status']['software'] ) {
					throw new RuntimeException( 'This site is set to stay on WordPress. Click Allow converting first.' );
				}
				cpm_log( $label . ': install ClassicPress started' );
				$log = cpm_install( $id );
				cpm_flash( 'good', $label . ': ClassicPress installed and locked.', $log );
				break;

			case 'lock':
				$out = cpm_call( $site, 'lock' );
				$s   = cpm_sites()[ $id ];
				$s['managed'] = true;
				cpm_save_site( $id, $s );
				cpm_refresh( $id );
				cpm_log( $label . ': locked' );
				cpm_flash( 'good', $label . ': locked.', $out['log'] );
				break;

			case 'unlock':
				$hours = max( 0.25, min( 72, (float) ( isset( $_POST['hours'] ) ? $_POST['hours'] : cpm_config( 'unlock_hours' ) ) ) );
				$out   = cpm_call( $site, 'unlock', array( 'hours' => $hours ) );
				cpm_refresh( $id );
				cpm_log( $label . ': unlocked for ' . $hours . ' hour(s)' );
				cpm_flash( 'good', $label . ': unlocked for ' . $hours . ' hour(s).', $out['log'] );
				break;

			case 'keep_wp':
			case 'allow_convert':
				if ( ! $site ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				$s = cpm_sites()[ $id ];
				if ( 'keep_wp' === $action ) {
					$s['keep_wp'] = true;
				} else {
					unset( $s['keep_wp'] );
				}
				cpm_save_site( $id, $s );
				cpm_log( $label . ': ' . ( 'keep_wp' === $action ? 'set to stay on WordPress' : 'converting allowed again' ) );
				cpm_flash( 'good', $label . ': ' . ( 'keep_wp' === $action ? 'kept on WordPress. The Convert button and conversion warnings are hidden, and Auto-convert back leaves it alone.' : 'converting is allowed again.' ) );
				break;

			case 'clear_alerts':
				$s           = cpm_sites()[ $id ];
				$s['alerts'] = array();
				cpm_save_site( $id, $s );
				break;

			case 'settings':
				$settings = array(
					'blocked_plugins' => cpm_clean_slugs( isset( $_POST['blocked_plugins'] ) ? $_POST['blocked_plugins'] : '' ),
					'auto_reconvert'  => ! empty( $_POST['auto_reconvert'] ),
				);
				cpm_save_settings( $settings );
				cpm_log( 'Settings saved: blocked plugins ' . ( $settings['blocked_plugins'] ? implode( ', ', $settings['blocked_plugins'] ) : 'none' ) . '; auto-convert back ' . ( $settings['auto_reconvert'] ? 'on' : 'off' ) );
				if ( $ajax ) {
					break; // the page sends them to each site next, one request per site
				}
				$lines = array();
				foreach ( array_keys( $sites ) as $sid ) {
					try {
						foreach ( cpm_refresh( $sid ) as $a ) {
							$lines[] = $sites[ $sid ]['label'] . ': ' . $a;
						}
					} catch ( Exception $e ) {
						$lines[] = $sites[ $sid ]['label'] . ': ' . $e->getMessage();
					}
				}
				cpm_flash( 'good', 'Settings saved and sent to ' . count( $sites ) . ' site(s).', $lines );
				break;

			case 'passkey_remove':
				$pk_name = cpm_pk_remove( isset( $_POST['passkey'] ) ? (string) $_POST['passkey'] : '' );
				cpm_log( 'Passkey removed: "' . $pk_name . '"' );
				cpm_flash( 'good', 'Passkey "' . $pk_name . '" removed.' . ( cpm_pk_data()['creds'] ? '' : ' It was the last one, so password login is on again.' ) );
				break;

			case 'password_off':
				if ( ! cpm_pk_creds_here() ) {
					throw new RuntimeException( 'Add a passkey for ' . cpm_pk_rp_id() . ' first.' );
				}
				if ( empty( $_SESSION['auth_via'] ) || 'passkey' !== $_SESSION['auth_via'] ) {
					throw new RuntimeException( 'Log out and log in with a passkey first, so you know one works. Then turn off password login.' );
				}
				cpm_pk_set_password_off( true );
				cpm_log( 'Password login turned off' );
				cpm_flash( 'good', 'Password login is off. Only passkeys can log in now.' . ( cpm_pk_password_forced() ? " (config.php still forces it on with 'password_login' => true; remove that line for this to take effect.)" : '' ) );
				break;

			case 'password_on':
				cpm_pk_set_password_off( false );
				cpm_log( 'Password login turned back on' );
				cpm_flash( 'good', 'Password login is on again.' );
				break;

			case 'plugins':
				$report = cpm_plugins_refresh( $id );
				$counts = cpm_plugin_counts( $report );
				cpm_flash( 'good', $label . ': ' . count( $report['plugins'] ) . ' plugins; ' . $counts['ready'] . ' update' . ( 1 === $counts['ready'] ? '' : 's' ) . ' ready' . ( $counts['held'] ? ', ' . $counts['held'] . ' held back' : '' ) . '.' );
				break;

			case 'plugin_update':
				$log  = cpm_plugin_update( $id, isset( $_POST['plugin'] ) ? (string) $_POST['plugin'] : '' );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'plugin updated.' ), $log );
				break;

			case 'agent_update':
				$log  = cpm_agent_update( $id );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'agent updated.' ), $log );
				break;

			case 'plugin_scan':
				$log  = cpm_plugin_scan( $id );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'plugins scanned.' ), $log );
				break;

			case 'plugin_update_all':
				$log = cpm_plugin_update_all( $id );
				$job = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'plugins updated.' ), $log );
				break;

			case 'themes':
				if ( ! $site ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				if ( ! cpm_agent_has_themes( $site ) ) {
					throw new RuntimeException( cpm_agent_needs( 'theme' ) );
				}
				$report = cpm_themes_refresh( $id );
				$counts = cpm_ext_counts( $report, 'theme' );
				cpm_flash( 'good', $label . ': ' . count( $report['themes'] ) . ' themes; ' . $counts['ready'] . ' update' . ( 1 === $counts['ready'] ? '' : 's' ) . ' ready' . ( $counts['held'] ? ', ' . $counts['held'] . ' held back' : '' ) . '.' );
				break;

			case 'theme_update':
				$log  = cpm_theme_update( $id, isset( $_POST['theme'] ) ? (string) $_POST['theme'] : '' );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'theme updated.' ), $log );
				break;

			case 'theme_remove':
			case 'themes_remove_unused':
				if ( ! $site ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				$slugs = 'theme_remove' === $action
					? array( isset( $_POST['theme'] ) ? (string) $_POST['theme'] : '' )
					: array_keys( cpm_unused_themes( $site ) );
				if ( ! $slugs ) {
					throw new RuntimeException( 'There are no unused themes to remove.' );
				}
				$res = cpm_theme_remove( $id, $slugs );
				cpm_flash( 'good', $label . ': removed ' . implode( ', ', $res['removed'] ) . '. Each was moved to wp-content/cpga-data/theme-backups on the site, so it can be put back.', $res['log'] );
				break;

			case 'plugin_remove':
			case 'plugins_remove_inactive':
				if ( ! $site ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				$files = 'plugin_remove' === $action
					? array( isset( $_POST['plugin'] ) ? (string) $_POST['plugin'] : '' )
					: array_keys( cpm_inactive_plugins( $site ) );
				if ( ! array_filter( $files ) ) {
					throw new RuntimeException( 'There are no inactive plugins to remove.' );
				}
				$res = cpm_plugin_remove( $id, $files );
				cpm_flash( 'good', $label . ': removed ' . implode( ', ', $res['removed'] ) . '. Each was moved to wp-content/cpga-data/plugin-backups on the site, so it can be put back.', $res['log'] );
				break;

			case 'addon_install':
				$log  = cpm_addon_install( $id );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'Block Content for ClassicPress installed.' ), $log );
				break;

			case 'theme_add_cp':
				$log  = cpm_theme_add_cp( $id );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'The ClassicPress Theme added.' ), $log );
				break;

			case 'theme_update_all':
				$log  = cpm_theme_update_all( $id );
				$job  = cpm_job( $id );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $label . ': ' . ( $last ? $last['text'] : 'themes updated.' ), $log );
				break;

			case 'trust_cert':
				cpm_trust_cert( $id );
				cpm_refresh( $id );
				cpm_flash( 'good', $label . ': certificate trusted, and the site answered.' );
				break;

			case 'untrust_cert':
				cpm_untrust_cert( $id );
				cpm_flash( 'good', $label . ': stopped trusting its certificate. From the next check on, the site needs a certificate this computer can verify.' );
				break;

			case 'release':
				$rel = cpm_release( true );
				$msg = 'Latest ClassicPress release: ' . $rel['version'] . '.';
				try {
					$mr   = cpm_manager_release( true );
					$msg .= ' ' . ( cpm_manager_update_available( $mr )
						? 'Classic Command ' . $mr['version'] . ' is available (this is ' . CPM_VERSION . ').'
						: ( $mr['version'] ? 'Classic Command ' . CPM_VERSION . ' is up to date.' : 'No Classic Command release is published on GitHub yet.' ) );
				} catch ( Exception $e ) {
					$msg .= ' ' . $e->getMessage();
				}
				cpm_flash( 'good', $msg );
				break;

			case 'manager_update':
				$log  = cpm_manager_update();
				$job  = cpm_job( 'manager' );
				$last = $job ? end( $job['lines'] ) : null;
				cpm_flash( 'good', $last ? $last['text'] : 'The manager was updated.', $log );
				break;

			case 'reorder':
				// The whole list, from dragging or the arrow keys on the page.
				cpm_save_site_order( explode( ',', isset( $_POST['order'] ) ? (string) $_POST['order'] : '' ) );
				break;

			case 'move_site':
				// One step up or down (the arrow buttons; the page does this without reloading when it can).
				$ids = array_map( 'strval', array_keys( $sites ) );
				$pos = array_search( $id, $ids, true );
				if ( false === $pos ) {
					throw new RuntimeException( 'Unknown site.' );
				}
				$to = ( isset( $_POST['dir'] ) && 'up' === $_POST['dir'] ) ? $pos - 1 : $pos + 1;
				if ( $to >= 0 && $to < count( $ids ) ) {
					$ids[ $pos ] = $ids[ $to ];
					$ids[ $to ]  = $id;
					cpm_save_site_order( $ids );
				}
				break;
		}
	} catch ( Exception $e ) {
		$failed = $e->getMessage();
		$log    = $e instanceof CPM_Agent_Error ? $e->agent_log : array();
		cpm_log( ( $label ? $label . ': ' : '' ) . 'ERROR ' . $e->getMessage() );
		cpm_flash( 'bad', ( $label ? $label . ': ' : '' ) . $e->getMessage(), $log );
	}
	if ( $ajax ) {
		header( 'Content-Type: application/json; charset=utf-8' );
		echo json_encode( array( 'done' => true, 'error' => $failed, 'alerts' => isset( $alerts ) ? array_values( $alerts ) : array(), 'job' => in_array( $action, array( 'install', 'plugin_update', 'plugin_update_all', 'plugin_scan', 'theme_update', 'theme_update_all', 'theme_add_cp', 'addon_install', 'agent_update', 'manager_update' ), true ) ? cpm_job_report( $id ) : null ) );
		exit;
	}
	cpm_redirect();
}

/* ----------------------------------------------------------------------
 * Page
 * -------------------------------------------------------------------- */

$sites   = cpm_sites();
$release = null;
$rel_err = null;
try {
	$release = cpm_release();
} catch ( Exception $e ) {
	$rel_err = $e->getMessage();
}
$flash = isset( $_SESSION['flash'] ) ? $_SESSION['flash'] : array();
unset( $_SESSION['flash'] );
$csrf = cpm_csrf();

$count = array( 'ClassicPress' => 0, 'WordPress' => 0, 'wp_open' => 0, 'locked' => 0, 'alerts' => 0, 'down' => 0 );
foreach ( $sites as $s ) {
	if ( ! empty( $s['health']['problem'] ) ) {
		$count['down']++;
	}
	if ( isset( $s['status']['software'] ) ) {
		$count[ $s['status']['software'] ]++;
		if ( 'WordPress' === $s['status']['software'] && empty( $s['keep_wp'] ) ) {
			$count['wp_open']++;
		}
		if ( 'locked' === $s['status']['lock']['state'] ) {
			$count['locked']++;
		}
	}
	$count['alerts'] += empty( $s['alerts'] ) ? 0 : count( $s['alerts'] );
}

// Versions, shown in the sidebar: the latest ClassicPress release, and this manager with any newer release.
$mrel     = null;
$mrel_err = null;
try {
	$mrel = cpm_manager_release();
} catch ( Exception $e ) {
	$mrel_err = $e->getMessage();
}
$versions = array(
	'release'  => $release,
	'rel_err'  => $rel_err,
	'mrel'     => $mrel,
	'mrel_err' => $mrel_err,
	'm_avail'  => cpm_manager_update_available( $mrel ),
	'm_block'  => cpm_self_update_blocker(),
	'git'      => file_exists( CPM_ROOT . '/.git' ),
	'csrf'     => $csrf,
);

// How much a site needs attention: 0 broken or unreachable, 1 unprotected or alerts, 2 updates waiting, 3 fine.
// Used by "needs attention first" and by the dot beside each site in the menu.
function cpm_site_attn( array $s, $release ) {
	$st    = isset( $s['status'] ) ? $s['status'] : null;
	$lock  = $st ? $st['lock'] : null;
	$is_wp = $st && 'WordPress' === $st['software'];
	$older = $st && ! $is_wp && $release && version_compare( preg_replace( '/\+.*$/', '', (string) $st['cp_version'] ), $release['version'], '<' );
	if ( ! $st || ( $is_wp && empty( $s['keep_wp'] ) ) || ! empty( $s['health']['problem'] ) || ! empty( $s['cert_problem'] ) || ! empty( $s['error'] ) ) {
		return 0;
	}
	if ( ! empty( $s['alerts'] ) || ! empty( $s['convert_blocked'] ) || ( $lock && 'locked' !== $lock['state'] ) ) {
		return 1;
	}
	if ( $older || in_array( cpm_agent_state( $s ), array( 'outdated', 'manual' ), true )
		|| ( ! empty( $s['plugins']['plugins'] ) && cpm_plugin_counts( $s['plugins'] )['ready'] )
		|| ( ! empty( $s['themes']['themes'] ) && cpm_ext_counts( $s['themes'], 'theme' )['ready'] ) ) {
		return 2;
	}
	return 3;
}

// What a site's dot means, in words, for the tooltip on the site in the menu: the same
// checks as cpm_site_attn(), worst first. An empty list means everything is fine.
function cpm_site_concerns( array $s, $release ) {
	$st    = isset( $s['status'] ) ? $s['status'] : null;
	$lock  = $st && isset( $st['lock'] ) ? $st['lock'] : null;
	$is_wp = $st && 'WordPress' === $st['software'];
	$out   = array();
	$short = function ( $t, $max = 90 ) {
		$t = trim( preg_replace( '/\s+/u', ' ', (string) $t ) );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $t ) > $max : strlen( $t ) > $max ) {
			$t = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $max - 1 ) : substr( $t, 0, $max - 1 ) ) . '…';
		}
		return $t;
	};
	if ( ! empty( $s['cert_problem'] ) ) {
		$out[] = 'changed' === $s['cert_problem']['kind'] ? 'HTTPS certificate changed since you trusted it' : 'HTTPS certificate can\'t be verified';
	} elseif ( ! empty( $s['error'] ) ) {
		$out[] = 'Last check failed: ' . $short( $s['error'] );
	}
	if ( ! $st ) {
		if ( empty( $s['error'] ) && empty( $s['cert_problem'] ) ) {
			$out[] = 'Not checked yet';
		}
		return $out;
	}
	if ( ! empty( $s['health']['problem'] ) ) {
		$out[] = 'Not working: ' . $short( $s['health']['problem'] );
	}
	if ( $is_wp && empty( $s['keep_wp'] ) ) {
		$out[] = 'Running WordPress ' . preg_replace( '/\+.*$/', '', (string) $st['wp_version'] ) . ', not ClassicPress';
	}
	if ( ! empty( $s['convert_blocked'] ) ) {
		$out[] = 'Last conversion to ClassicPress ' . $s['convert_blocked']['version'] . ' was undone';
	}
	if ( $lock && 'locked' !== $lock['state'] ) {
		$lk    = array( 'unlocked' => 'Unlocked until ' . cpm_when( isset( $lock['unlocked_until'] ) ? $lock['unlocked_until'] : 0 ), 'partial' => 'Partly locked', 'none' => 'Not locked' );
		$out[] = isset( $lk[ $lock['state'] ] ) ? $lk[ $lock['state'] ] : 'Not locked';
	}
	if ( ! empty( $s['alerts'] ) ) {
		$al = array_reverse( $s['alerts'] );
		foreach ( array_slice( $al, 0, 3 ) as $a ) {
			$out[] = 'Alert: ' . $short( $a['text'] );
		}
		if ( count( $al ) > 3 ) {
			$out[] = '…and ' . ( count( $al ) - 3 ) . ' more alerts';
		}
	}
	if ( ! $is_wp && $release && version_compare( preg_replace( '/\+.*$/', '', (string) $st['cp_version'] ), $release['version'], '<' ) ) {
		$out[] = 'ClassicPress ' . $release['version'] . ' available (has ' . preg_replace( '/\+.*$/', '', (string) $st['cp_version'] ) . ')';
	}
	$ag = cpm_agent_state( $s );
	if ( 'outdated' === $ag ) {
		$out[] = 'Agent update available';
	} elseif ( 'manual' === $ag ) {
		$out[] = 'Agent needs a one-time manual update';
	}
	$pn = ! empty( $s['plugins']['plugins'] ) ? cpm_plugin_counts( $s['plugins'] )['ready'] : 0;
	$tn = ! empty( $s['themes']['themes'] ) ? cpm_ext_counts( $s['themes'], 'theme' )['ready'] : 0;
	if ( $pn ) {
		$out[] = $pn . ' plugin update' . ( 1 === $pn ? '' : 's' );
	}
	if ( $tn ) {
		$out[] = $tn . ' theme update' . ( 1 === $tn ? '' : 's' );
	}
	return $out;
}

$attn_of  = array();
$site_nav = array();
foreach ( $sites as $id => $s ) {
	$id             = (string) $id;
	$attn_of[ $id ] = cpm_site_attn( $s, $release );
	$site_nav[]     = array(
		'id'     => $id,
		'label'  => (string) $s['label'],
		'icon'   => isset( $s['icon']['data'] ) ? (string) $s['icon']['data'] : '',
		'attn'   => $attn_of[ $id ],
		'alerts' => empty( $s['alerts'] ) ? 0 : count( $s['alerts'] ),
		'tip'    => cpm_site_concerns( $s, $release ),
	);
}
// One site at a time (?site=ID) shows that site with all its details; without it, the
// list shows every site's main row only.
$selected = ( isset( $_GET['site'] ) && is_string( $_GET['site'] ) && isset( $sites[ $_GET['site'] ] ) ) ? $_GET['site'] : '';
$page_url = strtok( $_SERVER['REQUEST_URI'], '?' );

// The main column shows one page at a time: the sites (all of them, or one with ?site=ID),
// or a manager page (?view=where, add, protection or log). Everything is printed; the pages
// not shown are hidden, so the menu can switch between them without reloading.
$views = array(
	'sites'      => array( 'Sites', 'shield' ),
	'where'      => array( 'Where this manager runs', 'server' ),
	'add'        => array( 'Add a site', 'add' ),
	'protection' => array( 'Protection settings', 'shield' ),
	'login'      => array( 'Login and passkeys', 'key' ),
	'log'        => array( 'Manager log', 'log' ),
);
$view = ( ! $selected && isset( $_GET['view'] ) && is_string( $_GET['view'] ) && isset( $views[ $_GET['view'] ] ) ) ? $_GET['view'] : 'sites';
if ( ! $sites && ! isset( $_GET['view'] ) ) {
	$view = 'add'; // nothing to list yet
}
$hide = function ( $v ) use ( $view ) {
	return $v === $view ? '' : ' hidden';
};
?>
<?php
$net        = cpm_network();
$docker     = cpm_in_docker();
$docker_min = $docker ? cpm_docker_check_minutes() : 0;
$last_check = cpm_store()->get( 'last_check' );
$check_age  = $last_check ? time() - (int) $last_check['time'] : null;
// Elsewhere the check is late after an hour. The container runs it on its own schedule, so
// there it's late only after missing a whole run (its loop has stopped).
$check_due  = ( $docker && $docker_min > 0 ) ? $docker_min * 120 + 120 : 3600;
$check_ok   = null !== $check_age && $check_age < $check_due;
$check_text = null === $check_age ? 'has never run' : 'last ran ' . ( $check_age < 120 ? 'just now' : ( $check_age < 7200 ? round( $check_age / 60 ) . ' minutes ago' : ( $check_age < 172800 ? round( $check_age / 3600 ) . ' hours ago' : round( $check_age / 86400 ) . ' days ago' ) ) );
if ( $docker && $docker_min > 0 && null === $check_age ) {
	// Before setup the check can't run, so a new container waits for its first run after setup.
	$check_ok   = time() - (int) @filemtime( CPM_ROOT . '/config.php' ) < $check_due;
	$check_text = 'hasn\'t run yet';
}
if ( $docker && 0 === $docker_min ) {
	$check_ok   = false;
	$check_text = 'is turned off';
}
$https      = ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'];
$windows    = 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) );
$is_local   = 'local' === $net['type'];
$net_label  = 'unset' === $net['type'] ? '' : ( $is_local ? 'private network (home or office)' : 'public server' );
$where_text = $docker ? 'Docker container' . ( $net_label ? ', ' . $net_label : '' ) : $net_label;
?>
<?php
// The Where page holds warnings that used to open its panel; now the menu item shows a mark.
$where_warn = ! $check_ok || 'unset' === $net['type'] || ( ! $is_local && ! $https );
$settings   = cpm_settings();

cpm_page_start( $views[ $view ][0], array( 'shell' => true, 'alerts' => $count['alerts'], 'versions' => $versions, 'site_nav' => $site_nav, 'selected' => $selected, 'page_url' => $page_url, 'view' => $view, 'where_warn' => $where_warn ) );
?>
<div class="view" data-view="sites" data-title="Sites"<?php echo $hide( 'sites' ); ?>>
<div class="crumbs"><a href="./">Classic Command</a> / Sites</div>
<div class="page-head">
	<h1><span class="title-icon"><?php echo cpm_icon( 'shield' ); ?></span>Sites</h1>
	<div class="chips">
		<span class="chip"><?php echo count( $sites ); ?> site<?php echo 1 === count( $sites ) ? '' : 's'; ?></span>
		<span class="chip <?php echo $count['ClassicPress'] ? 'good' : ''; ?>"><?php echo $count['ClassicPress']; ?> ClassicPress</span>
		<span class="chip <?php echo $count['wp_open'] ? 'bad' : ''; ?>"<?php echo $count['WordPress'] > $count['wp_open'] ? ' title="' . h( ( $count['WordPress'] - $count['wp_open'] ) . ' kept on WordPress on purpose' ) . '"' : ''; ?>><?php echo $count['WordPress']; ?> WordPress</span>
		<span class="chip"><?php echo $count['locked']; ?> locked</span>
		<?php if ( $count['down'] ) : ?><span class="chip bad"><?php echo $count['down']; ?> not working</span><?php endif; ?>
		<?php if ( $count['alerts'] ) : ?><span class="chip bad"><?php echo $count['alerts']; ?> alert<?php echo 1 === $count['alerts'] ? '' : 's'; ?></span><?php endif; ?>
	</div>
</div>
</div>
<?php foreach ( $views as $v => $vinfo ) :
	if ( 'sites' === $v ) {
		continue;
	}
	?>
<div class="view" data-view="<?php echo h( $v ); ?>" data-title="<?php echo h( $vinfo[0] ); ?>"<?php echo $hide( $v ); ?>>
	<div class="crumbs"><a href="./">Classic Command</a> / <?php echo h( $vinfo[0] ); ?></div>
	<div class="page-head">
		<h1><span class="title-icon"><?php echo cpm_icon( $vinfo[1] ); ?></span><?php echo h( $vinfo[0] ); ?></h1>
		<div class="chips">
		<?php if ( 'where' === $v ) : ?>
			<?php if ( $where_text ) : ?><span class="chip"><?php echo h( $where_text ); ?></span><?php endif; ?>
			<span class="chip <?php echo $check_ok ? 'good' : 'bad'; ?>">scheduled check <?php echo h( $check_text ); ?></span>
		<?php elseif ( 'login' === $v ) :
			$pk_n = count( cpm_pk_data()['creds'] );
			$pw_l = cpm_password_login_allowed();
			?>
			<span class="chip <?php echo $pk_n ? 'good' : ''; ?>"><?php echo $pk_n; ?> passkey<?php echo 1 === $pk_n ? '' : 's'; ?></span>
			<span class="chip <?php echo $pw_l ? '' : 'good'; ?>">password login: <?php echo $pw_l ? 'on' : 'off'; ?></span>
		<?php elseif ( 'protection' === $v ) : ?>
			<span class="chip">blocked plugins: <?php echo h( $settings['blocked_plugins'] ? implode( ', ', $settings['blocked_plugins'] ) : 'none' ); ?></span>
			<span class="chip <?php echo $settings['auto_reconvert'] ? 'good' : ''; ?>">auto-convert back: <?php echo $settings['auto_reconvert'] ? 'on' : 'off'; ?></span>
		<?php endif; ?>
		</div>
	</div>
</div>
<?php endforeach; ?>

<?php foreach ( $flash as $f ) :
	$bad = 'bad' === $f['type'];
	?>
	<div class="flash notice <?php echo h( $f['type'] ); ?>" role="<?php echo $bad ? 'alert' : 'status'; ?>">
		<span class="flash-ico" aria-hidden="true"><?php if ( $bad ) : ?><svg viewBox="0 0 16 16"><path d="M8 4.2v4.6" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="8" cy="11.6" r="1.15" fill="#fff"/></svg><?php else : ?><svg viewBox="0 0 16 16"><path d="M4.4 8.3l2.4 2.4 4.8-5" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><?php endif; ?></span>
		<div class="flash-body">
			<p><?php echo h( $f['text'] ); ?></p>
			<?php if ( $f['log'] ) : ?><ul><?php foreach ( $f['log'] as $line ) : ?><li><?php echo h( $line ); ?></li><?php endforeach; ?></ul><?php endif; ?>
		</div>
		<button type="button" class="flash-x" aria-label="Dismiss this notice" title="Dismiss"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
	</div>
<?php endforeach; ?>


<?php
// The panels below (where, add a site, protection) are printed after the sites table,
// so the table comes first on the page.
ob_start();
?>
<section class="card where view" id="where" data-view="where"<?php echo $hide( 'where' ); ?>>
	<?php if ( $docker ) : ?>
		<p class="small muted">This manager runs in a Docker container. The address it sees for itself<?php echo ! empty( $_SERVER['SERVER_ADDR'] ) ? ' (' . h( $_SERVER['SERVER_ADDR'] ) . ')' : ''; ?> is the container's own, so it says nothing about where the computer running Docker is.<?php echo 'unset' !== $net['type'] ? ' Private network or public server: ' . h( $net['why'] ) . '.' : ''; ?></p>
		<?php if ( 'unset' === $net['type'] ) : ?>
			<p class="small"><b>Say where the computer running Docker is.</b> In docker-compose.yml, under environment, set CPM_NETWORK to "local" (a computer at home or in an office) or "public" (a server on the internet), then run docker compose up -d. Until then this page can't show which advice applies.</p>
		<?php endif; ?>
		<?php if ( 0 === $docker_min ) : ?>
			<p class="small bad">The container's scheduled check is turned off (CPM_CHECK_MINUTES is 0 in docker-compose.yml), so nothing watches your sites between visits to this page. Set it to "15" and run docker compose up -d.</p>
		<?php elseif ( ! $check_ok ) : ?>
			<p class="small bad">The container should run the check every <?php echo (int) $docker_min; ?> minute<?php echo 1 === $docker_min ? '' : 's'; ?> (CPM_CHECK_MINUTES), but it <?php echo h( $check_text ); ?>. Its loop may have stopped: run docker compose restart, then look at docker compose logs.</p>
		<?php else : ?>
			<p class="small muted">The container runs the check every <?php echo (int) $docker_min; ?> minute<?php echo 1 === $docker_min ? '' : 's'; ?> (CPM_CHECK_MINUTES in docker-compose.yml) and writes a line to docker compose logs each time.</p>
		<?php endif; ?>
	<?php else : ?>
		<p class="small muted">Detected: <?php echo h( $net['why'] ); ?>. If that's wrong, set 'network' to 'local' or 'public' in config.php.</p>
	<?php endif; ?>
	<?php if ( ! $check_ok && ! $docker ) : ?>
		<p class="small bad">Nothing is watching your sites between visits to this page. Schedule check.php to run every 15 minutes (<?php echo $windows ? 'Windows Task Scheduler: program php.exe, argument check.php with its full path' : 'cron: */15 * * * * php ' . h( CPM_ROOT ) . '/check.php'; ?>). See the README.</p>
	<?php endif; ?>
	<?php if ( 'unset' !== $net['type'] ) : ?>
	<div class="where-grid">
	<?php if ( $is_local ) : ?>
		<div>
			<h4>Works the same as on a public server</h4>
			<ul class="small">
				<li>Managing live sites: every command goes out from here, so the sites never need to reach this computer.</li>
				<li>Converting, locking, unlocking, blocked plugins, Auto-convert back, backups.</li>
				<li>The lock on each site works on its own, even while this computer is off.</li>
				<li>Safer: there is no login page on the internet guarding keys to all your sites.</li>
			</ul>
		</div>
		<div>
			<h4>Limited here</h4>
			<ul class="small">
				<li>Checks, alerts and Auto-convert back only happen while this computer is on and the scheduled check is running.</li>
				<li>Sites can't contact this computer, so a problem is found at the next check (up to <?php echo ( $docker && $docker_min > 0 ) ? (int) $docker_min . ( 1 === $docker_min ? ' minute' : ' minutes' ) : '15 minutes'; ?>), not the moment it happens.</li>
				<li>You can't open this page away from this network without a VPN or remote desktop.</li>
				<li>Every command comes from your home address. If a host's firewall blocks it, the error shows on the site's row; ask the host to allow that address.</li>
				<?php if ( $docker ) : ?>
					<?php // Email from the container is covered in the Docker notes below. ?>
				<?php elseif ( cpm_config( 'alert_email' ) && $windows ) : ?>
					<li>Alert email uses PHP's mail(), which on Windows only works if php.ini names an SMTP server.</li>
				<?php elseif ( ! cpm_config( 'alert_email' ) ) : ?>
					<li>No alert email is set (alert_email in config.php), so alerts only show on this page and in check.php's output.</li>
				<?php endif; ?>
			</ul>
		</div>
		<div>
			<h4>Could be added (not built yet)</h4>
			<ul class="small">
				<li>Phone push or SMTP email alerts (ntfy, Pushover, any mail server): outgoing, so they work from here.</li>
				<li>Self-repair in the agent: a site converts itself back without waiting for this computer, so protection doesn't depend on it being on.</li>
			</ul>
		</div>
	<?php else : ?>
		<div>
			<h4>Advantages of a public server</h4>
			<ul class="small">
				<li>Always on, so checks and Auto-convert back run around the clock.</li>
				<li>You can open this page from anywhere.</li>
			</ul>
		</div>
		<div>
			<h4>Risks to handle</h4>
			<ul class="small">
				<?php if ( ! $https && $docker ) : ?><li class="bad">This page isn't using HTTPS, so your password and site keys cross the internet unencrypted. Put an HTTPS reverse proxy (Caddy, Traefik, nginx) in front of the container and set CPM_BEHIND_PROXY to "1" before adding sites.</li>
				<?php elseif ( ! $https ) : ?><li class="bad">This page isn't using HTTPS, so your password and site keys cross the internet unencrypted. Turn on HTTPS before adding sites.</li><?php endif; ?>
				<li>This login page guards the keys to every site. Log in with a passkey (Login and passkeys) or a long password, and consider a second lock: the folder protected with .htpasswd, or access limited to your IP address.</li>
				<li>Don't run it on the same hosting account as the sites it manages: anything that reaches that account (including the host's own tools) reaches the manager and its keys too.</li>
				<?php if ( ! $docker ) : ?><li>Keep data_dir outside the web root if the host allows it.</li><?php endif; ?>
			</ul>
		</div>
		<div>
			<h4>Could be added (not built yet)</h4>
			<ul class="small">
				<li>Instant alerts: agents report to the manager the moment something happens, instead of waiting for the next check (only possible when sites can reach the manager).</li>
				<li>Phone push or SMTP email alerts.</li>
			</ul>
		</div>
	<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php if ( $docker ) : ?>
		<h4>Docker notes</h4>
		<ul class="small">
			<li>To update: docker compose pull, then docker compose up -d. Settings and sites stay in the cpm-data volume.</li>
			<li>The data folder is the cpm-data volume (<?php echo h( cpm_data_dir() ); ?>). Keep everything there: anything stored elsewhere in the container is lost when it's recreated.</li>
			<li>Alert email can't be sent from the container yet (the image has no mail program for PHP's mail()), so alerts show only on this page and in docker compose logs.</li>
			<li>config.php is in the volume. To edit it, copy it out with docker compose cp (see the README, "Running in Docker").</li>
		</ul>
	<?php endif; ?>
</section>

<section class="card view" id="add" data-view="add"<?php echo $hide( 'add' ); ?>>
	<ol>
		<li><a href="?download=agent">Download the agent plugin</a> and install it on the site (Plugins &gt; Add New &gt; Upload Plugin), then activate it.</li>
		<li>On the site, open <b>Tools &gt; Classic Command</b> and copy the connection key.</li>
		<li>Paste it here.</li>
	</ol>
	<form method="post">
		<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
		<textarea name="connection" rows="3" class="mono" placeholder="cpga1...." required></textarea>
		<button class="btn primary" name="action" value="add">Add site</button>
	</form>
</section>

<section class="card view" id="protection" data-view="protection"<?php echo $hide( 'protection' ); ?>>
	<form method="post" class="js-each-site" data-title="Sending the settings to all sites" data-first="settings" data-sites="<?php echo h( cpm_site_labels_json() ); ?>">
		<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
		<label>Blocked plugins (folder names in wp-content/plugins, one per line)
			<textarea name="blocked_plugins" rows="3" class="mono"><?php echo h( implode( "\n", $settings['blocked_plugins'] ) ); ?></textarea>
		</label>
		<p class="small muted">On every site with the agent, these plugins never load, even if the host reinstalls and reactivates them. Their folders are moved to wp-content/cpga-data/quarantine, and you get an alert whenever one comes back.</p>
		<label class="choice"><input type="checkbox" name="auto_reconvert" value="1" <?php echo $settings['auto_reconvert'] ? 'checked' : ''; ?>>
			<b>Auto-convert back</b>: when the scheduled check finds a locked site turned into WordPress, convert it back to ClassicPress right away (backup first; at most one try per site per hour).</label>
		<button class="btn primary" name="action" value="settings">Save and send to all sites</button>
	</form>
</section>

<section class="card view" id="login" data-view="login"<?php echo $hide( 'login' ); ?>>
<?php
$pk_why   = cpm_pk_unavailable();
$pk_all   = cpm_pk_data()['creds'];
$pk_here  = cpm_pk_creds_here();
$pk_rp    = cpm_pk_rp_id();
$pk_off   = cpm_pk_password_switched_off();
$pk_force = cpm_pk_password_forced();
$pk_via   = isset( $_SESSION['auth_via'] ) ? $_SESSION['auth_via'] : '';
$pk_fix   = "On the server, open config.php in the manager's folder (" . CPM_ROOT . ") and add this line just above its last line (the line above it must end with a comma):" . chr( 10 ) . chr( 10 ) . "'password_login' => true," . chr( 10 ) . chr( 10 ) . 'Log in with your password, add a new passkey here, then remove that line again.';
?>
	<h3>Passkeys</h3>
	<p class="small muted">A passkey logs you in with your device's fingerprint, face, PIN or security key instead of a password. It can't be guessed or phished, and the manager keeps only its public key. Passkeys made here belong to <b><?php echo h( $pk_rp ); ?></b><?php echo $pk_rp !== cpm_pk_host() ? ' (set by passkey_domain in config.php), so they also work on its other addresses' : '. To use one passkey on several addresses under one domain, set passkey_domain in config.php (see config.sample.php)'; ?>.</p>
	<?php if ( '' !== $pk_why ) : ?><p class="bad small"><?php echo h( $pk_why ); ?></p><?php endif; ?>
	<?php if ( $pk_all ) : ?>
		<table class="pk-table">
			<tr><th>Name</th><th>Added</th><th>Last used</th><th></th></tr>
			<?php foreach ( $pk_all as $pk_id => $pk ) : ?>
				<tr>
					<td><b><?php echo h( $pk['name'] ); ?></b><?php if ( $pk['rp'] !== $pk_rp ) : ?> <span class="muted small">(for <?php echo h( $pk['rp'] ); ?>)</span><?php endif; ?></td>
					<td class="small"><?php echo h( cpm_when( $pk['created'] ) ); ?></td>
					<td class="small"><?php echo $pk['used'] ? h( cpm_when( $pk['used'] ) ) : 'never'; ?></td>
					<td class="right">
						<form method="post" data-confirm="<?php echo h( json_encode( 'Remove the passkey "' . $pk['name'] . '"?' . chr( 10 ) . chr( 10 ) . ( 1 === count( $pk_all ) ? 'It is the last one, so password login comes back on.' : 'It will no longer log in here. The passkey stays on your device until you delete it there.' ) ) ); ?>">
							<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
							<input type="hidden" name="passkey" value="<?php echo h( $pk_id ); ?>">
							<button class="btn small ghost" name="action" value="passkey_remove">Remove</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted">No passkeys yet.</p>
	<?php endif; ?>
	<?php if ( '' === $pk_why ) : ?>
		<div class="pk-add">
			<label>Name for the new passkey <input id="pk-name" maxlength="60" placeholder="for example: laptop fingerprint" autocomplete="off"></label>
			<button type="button" class="btn primary" id="pk-add">Add a passkey</button>
		</div>
		<p class="small" id="pk-msg" role="status" hidden></p>
	<?php endif; ?>

	<h3>Password login</h3>
	<?php if ( $pk_force ) : ?>
		<p><b>On</b>, because config.php has <span class="mono">'password_login' =&gt; true</span>. <?php echo $pk_off ? 'Without that line it would be off. Either add a new passkey and remove the line (only passkeys will log in), or turn password login back on here and then remove the line.' : 'Remove that line once you no longer need it.'; ?></p>
		<?php if ( $pk_off ) : ?>
			<form method="post">
				<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
				<button class="btn small" name="action" value="password_on">Turn password login back on</button>
			</form>
		<?php endif; ?>
	<?php elseif ( $pk_off ) : ?>
		<p><b>Off.</b> Only passkeys can log in.</p>
		<form method="post">
			<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
			<button class="btn small" name="action" value="password_on">Turn password login back on</button>
		</form>
	<?php else : ?>
		<p><b>On.</b> The login page takes your password<?php echo $pk_here ? ' or a passkey' : ''; ?>.</p>
		<?php if ( ! $pk_here ) : ?>
			<p class="small muted">To turn it off, add a passkey first.</p>
		<?php elseif ( 'passkey' !== $pk_via ) : ?>
			<p class="small muted">To turn it off, log out and log in with a passkey first, so you know one works.</p>
		<?php else : ?>
			<form method="post" data-confirm="<?php echo h( json_encode( 'Turn off password login?' . chr( 10 ) . chr( 10 ) . "After this, only passkeys can log in. Keep at least two (on two devices, or a synced passkey and a security key), so losing one device doesn't lock you out." . chr( 10 ) . chr( 10 ) . 'If you ever lose every passkey: ' . $pk_fix ) ); ?>">
				<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
				<button class="btn small danger" name="action" value="password_off">Turn off password login</button>
			</form>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $pk_all ) : ?>
		<div class="certbox pk-lost">
			<b>If you lose every passkey</b>
			<p class="small" style="white-space:pre-line"><?php echo h( $pk_fix . ' Running setup again (rename config.php and open the manager) also turns password login back on, with a new password.' ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( '' === $pk_why ) : ?>
	<script>
	(function () {
		<?php echo cpm_pk_js(); ?>
		var b = document.getElementById('pk-add'), msg = document.getElementById('pk-msg');
		var say = function (t, bad) { msg.textContent = t; msg.className = 'small ' + (bad ? 'bad' : 'muted'); msg.hidden = false; };
		if (!window.PublicKeyCredential || !navigator.credentials) { b.disabled = true; say('This browser can not make passkeys.', true); return; }
		var post = function (what, data) {
			var f = new FormData();
			f.append('csrf', <?php echo json_encode( $csrf ); ?>);
			Object.keys(data || {}).forEach(function (k) { f.append(k, data[k]); });
			return fetch('?passkey=' + what, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
		};
		b.addEventListener('click', function () {
			b.disabled = true;
			say('Follow your browser or device to make the passkey.', false);
			post('reg_options').then(function (o) {
				if (o.error) { throw new Error(o.error); }
				o.challenge = pkDec(o.challenge);
				o.user.id = pkDec(o.user.id);
				o.excludeCredentials = o.excludeCredentials.map(function (c) { return { type: c.type, id: pkDec(c.id) }; });
				return navigator.credentials.create({ publicKey: o });
			}).then(function (c) {
				return post('reg_finish', { id: pkEnc(c.rawId), client: pkEnc(c.response.clientDataJSON), attestation: pkEnc(c.response.attestationObject), name: document.getElementById('pk-name').value });
			}).then(function (r) {
				if (r.error) { throw new Error(r.error); }
				location.reload();
			}).catch(function (e) {
				b.disabled = false;
				say(pkWhy(e), true);
			});
		});
	})();
	</script>
	<?php endif; ?>
</section>

<?php $cpm_panels = ob_get_clean(); ?>

<?php if ( $sites ) : ?>
<section class="card table-card view<?php echo $selected ? ' one-site' : ''; ?>" id="sites" data-view="sites"<?php echo $hide( 'sites' ); ?>>
<div class="panel-hdr"><h2 class="all-only">Sites</h2><a class="one-only back-all" href="<?php echo h( $page_url ); ?>" data-site="">&larr; All sites</a><span class="muted small all-only">Click a site's name (here or in the menu) to see its details. Type in the search box above (or press /) to filter.<?php echo count( $sites ) > 1 ? ' Drag a site by its grip to move it.' : ''; ?></span>
	<span id="order-state" class="small" role="status"></span>
	<?php if ( count( $sites ) > 1 ) : ?>
		<label class="sort-by all-only">Show
			<select id="site-sort" title="Only changes what you see here; your order stays saved.">
				<option value="custom">in your order</option>
				<option value="name">by name</option>
				<option value="attention">needs attention first</option>
			</select>
		</label>
	<?php endif; ?>
</div>
<div class="table-wrap"><div class="sites-grid">
<div class="sites-head" aria-hidden="true"><div class="c-site">Site</div><div class="c-status"><span class="h-sw">Software</span><span class="h-db">Database</span><span class="h-lk">Lock</span><span class="h-st">Status</span></div><div class="c-act">Actions</div></div>
<div class="sites sites-list">
	<?php foreach ( $sites as $id => $s ) :
		$id   = (string) $id;
		$st   = isset( $s['status'] ) ? $s['status'] : null;
		$lock = $st ? $st['lock'] : null;
		$is_wp = $st && 'WordPress' === $st['software'];
		$kept  = $is_wp && ! empty( $s['keep_wp'] );
		// Ignore build details after '+' (2.7.4+migration.20261021 is 2.7.4), as version numbers should.
		$older = $st && ! $is_wp && $release && version_compare( preg_replace( '/\+.*$/', '', (string) $st['cp_version'] ), $release['version'], '<' );
		$attn = $attn_of[ $id ];
		$move = function ( $dir ) use ( $csrf, $id, $s ) {
			$up = 'up' === $dir;
			return '<form method="post" class="move-form"><input type="hidden" name="csrf" value="' . h( $csrf ) . '"><input type="hidden" name="site" value="' . h( $id ) . '"><input type="hidden" name="dir" value="' . $dir . '">'
				. '<button class="mv mv-' . $dir . '" name="action" value="move_site" title="Move ' . $dir . '" aria-label="' . h( 'Move ' . $s['label'] . ' ' . $dir ) . '">'
				. '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="' . ( $up ? 'M4 10l4-4 4 4' : 'M4 6l4 4 4-4' ) . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button></form>';
		};
		?>
	<div class="site-group<?php echo $id === $selected ? ' sel' : ''; ?>" data-id="<?php echo h( $id ); ?>" data-name="<?php echo h( $s['label'] ); ?>" data-attn="<?php echo (int) $attn; ?>">
		<div class="site-row<?php echo $is_wp && ! $kept ? ' row-wp' : ''; ?>">
			<div class="c-site">
				<div class="site-cell">
					<div class="mover">
						<?php echo $move( 'up' ); ?>
						<button type="button" class="grip" title="Drag to move this site (or focus it and use the up and down arrow keys)" aria-label="<?php echo h( 'Reorder ' . $s['label'] . ': use the up and down arrow keys' ); ?>"><svg viewBox="0 0 16 16" aria-hidden="true"><g fill="currentColor"><circle cx="6" cy="4" r="1.25"/><circle cx="10" cy="4" r="1.25"/><circle cx="6" cy="8" r="1.25"/><circle cx="10" cy="8" r="1.25"/><circle cx="6" cy="12" r="1.25"/><circle cx="10" cy="12" r="1.25"/></g></svg></button>
						<?php echo $move( 'down' ); ?>
					</div>
					<?php $icon = isset( $s['icon']['data'] ) ? (string) $s['icon']['data'] : ''; ?>
					<?php if ( 0 === strpos( $icon, 'data:image/' ) ) : ?>
						<img class="site-ico" src="<?php echo h( $icon ); ?>" alt="" width="24" height="24">
					<?php else : ?>
						<span class="site-ico letter" aria-hidden="true"><?php echo h( function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( (string) $s['label'], 0, 1, 'UTF-8' ), 'UTF-8' ) : strtoupper( substr( (string) $s['label'], 0, 1 ) ) ); ?></span>
					<?php endif; ?>
					<div class="site-text">
						<a class="site-open" href="?site=<?php echo h( rawurlencode( $id ) ); ?>" data-site="<?php echo h( $id ); ?>" title="Show this site's details"><b><?php echo h( $s['label'] ); ?></b></a><br>
						<a href="<?php echo h( $s['url'] ); ?>" target="_blank" rel="noopener" class="muted"><?php echo h( preg_replace( '~^https?://~', '', $s['url'] ) ); ?></a>
						<?php $agent_state = cpm_agent_state( $s ); ?>
						<div class="muted small">Checked <?php echo h( cpm_when( isset( $s['checked'] ) ? $s['checked'] : 0 ) ); ?><?php echo $st ? ' · agent ' . h( $st['agent'] ) . ( in_array( $agent_state, array( 'outdated', 'manual' ), true ) ? ' <span class="warn">(update ready)</span>' : '' ) . ' · PHP ' . h( $st['php'] ) : ''; ?></div>
						<?php if ( 'outdated' === $agent_state ) :
							$av  = cpm_agent_version();
							$avl = version_compare( $av, (string) $st['agent'], '!=' ) ? 'Update agent to ' . $av : 'Update agent (' . $av . ', newer files)';
							?>
							<form method="post" class="inline js-job agent-up" data-action="agent_update" data-title="<?php echo h( 'Updating the agent on ' . $s['label'] . ' to ' . $av ); ?>" data-confirm="<?php echo h( json_encode( $avl . ' on ' . $s['label'] . "?\n\nThe agent checks the new files, backs itself up, swaps them in and makes sure the new version answers. If it doesn't, the old agent goes back on its own. Takes a few seconds." ) ); ?>">
								<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
								<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
								<button class="btn small" name="action" value="agent_update"><?php echo h( $avl ); ?></button>
							</form>
						<?php elseif ( 'newer' === $agent_state ) : ?>
							<div class="small muted agent-up">This site's agent is newer than this manager's copy (<?php echo h( cpm_agent_version() ); ?>). Update this manager to send it agent updates again.</div>
						<?php elseif ( 'manual' === $agent_state ) : ?>
							<div class="small muted agent-up">This agent can't update itself. <a href="?download=agent">Download agent <?php echo h( cpm_agent_version() ); ?></a> and install it on the site once (by FTP or the host's file manager if the site is locked); after that it updates from here.</div>
						<?php endif; ?>
						<?php if ( ! empty( $s['error'] ) && empty( $s['cert_problem'] ) ) : ?><div class="bad small"><?php echo h( $s['error'] ); ?></div><?php endif; ?>
					</div>
				</div>
			</div>
			<div class="c-status">
			<div class="sw">
				<?php if ( $st ) : ?>
					<?php $full_ver = (string) ( $is_wp ? $st['wp_version'] : $st['cp_version'] ); ?>
					<span class="badge <?php echo $is_wp ? ( $kept ? 'wp-kept' : 'wp' ) : 'cp'; ?>" title="<?php echo h( $st['software'] . ' ' . $full_ver . ( $kept ? ' (kept on WordPress on purpose)' : '' ) ); ?>"><?php
						// Short version on the badge (the title has it all): no build details after '+',
						// and a development build like 7.0-alpha-61327 shows as 7.0 alpha.
						$short_ver = preg_replace( '/\+.*$/', '', $full_ver );
						if ( false !== strpos( $short_ver, '-' ) ) {
							list( $base_ver, $pre_ver ) = explode( '-', $short_ver, 2 );
							$short_ver = $base_ver . ' ' . preg_replace( '/[^a-z].*$/i', '', $pre_ver );
						}
						echo h( $st['software'] . ' ' . trim( $short_ver ) );
						?></span>
					<?php if ( $older ) : ?><div class="small">Update available: <?php echo h( $release['version'] ); ?></div><?php endif; ?>
				<?php else : ?>?<?php endif; ?>
			</div>
			<div class="small db">
				<?php if ( $st ) :
					if ( $st['db_error'] ) {
						echo '<span class="bad">' . h( $st['db_error'] ) . '</span>';
					} elseif ( (int) $st['db_option'] === (int) $st['db_files'] ) {
						echo '<span class="nowrap">OK (' . h( $st['db_option'] ) . ')</span>';
					} else {
						echo '<span class="bad">Needs update: ' . h( $st['db_option'] ) . ' vs ' . h( $st['db_files'] ) . '</span>';
					}
				endif; ?>
			</div>
			<div class="lk">
				<?php if ( $lock ) :
					$labels = array( 'locked' => 'Locked', 'unlocked' => 'Unlocked', 'partial' => 'Partly locked', 'none' => 'Not locked' );
					$tips   = array(
						'locked'   => 'Locked: all three layers are in place.',
						'unlocked' => 'Unlocked until ' . cpm_when( $lock['unlocked_until'] ) . '. Core updates stay blocked; the site locks itself again then.',
						'partial'  => 'Partly locked. Click Lock to put every layer back.',
						'none'     => 'Not locked. Click Lock to protect this site.',
					);
					?>
					<span class="tip" tabindex="0" aria-describedby="lock-tip-<?php echo h( $id ); ?>">
						<span class="badge lock-<?php echo h( $lock['state'] ); ?>"><?php echo h( $labels[ $lock['state'] ] ); ?></span>
						<span class="tip-box" role="tooltip" id="lock-tip-<?php echo h( $id ); ?>">
							<b><?php echo h( $tips[ $lock['state'] ] ); ?></b>
							<ul><?php foreach ( cpm_lock_parts( $lock ) as $part ) : ?><li class="<?php echo $part[0] ? 'yes' : 'no'; ?>"><?php echo h( $part[1] ); ?></li><?php endforeach; ?></ul>
						</span>
					</span>
					<?php if ( 'unlocked' === $lock['state'] ) : ?><div class="small muted">until <?php echo h( cpm_when( $lock['unlocked_until'] ) ); ?></div><?php endif; ?>
					<?php if ( 'partial' === $lock['state'] ) :
						$miss = array();
						if ( 'locked' !== $lock['guard'] ) {
							$miss[] = $lock['guard'] ? 'wp-config.php lock' : 'wp-config.php settings';
						}
						if ( ! $lock['mu'] ) {
							$miss[] = 'guard plugin';
						}
						if ( ! $lock['core_readonly'] ) {
							$miss[] = 'read-only core';
						}
						?>
						<div class="small muted lk-miss"><?php echo h( $miss ? 'Missing: ' . implode( ', ', $miss ) : cpm_lock_detail( $lock ) ); ?></div>
					<?php endif; ?>
				<?php endif; ?>
			</div>
			</div>
			<div class="actions">
				<form method="post">
					<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
					<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
					<button class="btn small" name="action" value="refresh">Check</button>
					<?php if ( $lock && 'locked' !== $lock['state'] ) : ?>
						<button class="btn small primary" name="action" value="lock">Lock</button>
					<?php endif; ?>
				</form>
				<?php if ( $lock && 'locked' === $lock['state'] ) : ?>
					<form method="post" class="unlock-group">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<span class="tip tip-end">
							<select name="hours" aria-label="Unlock for how long" aria-describedby="unlock-tip-<?php echo h( $id ); ?>">
								<?php foreach ( array( 1, 4, 12, 24 ) as $hrs ) : ?>
									<option value="<?php echo $hrs; ?>" <?php echo (int) cpm_config( 'unlock_hours' ) === $hrs ? 'selected' : ''; ?>><?php echo $hrs; ?> h</option>
								<?php endforeach; ?>
							</select>
							<span class="tip-box" role="tooltip" id="unlock-tip-<?php echo h( $id ); ?>">
								<b>How long to unlock the site</b>
								Pick 1, 4, 12 or 24 hours, then click Unlock. For that time, plugins and themes can be installed and updated from the site's own dashboard. Core updates stay blocked the whole time. When the time is up, the site locks itself again, and the scheduled check re-locks it too if it hasn't.
								<span class="tip-note">While a site is locked, its dashboard doesn't show plugin or theme updates at all, so it can look up to date when it isn't. Unlocking shows them again.</span>
								<span class="tip-note">The preselected length is unlock_hours in config.php (now <?php echo (int) cpm_config( 'unlock_hours' ); ?> h).</span>
							</span>
						</span>
						<button class="btn small" name="action" value="unlock" title="Allow plugin and theme updates from the site's dashboard. Core stays blocked.">Unlock</button>
					</form>
				<?php endif; ?>
				<?php if ( $st && ( ( $is_wp && ! $kept ) || $older ) && $release ) : ?>
					<form method="post" class="js-install" data-title="<?php echo h( ( $is_wp ? 'Converting ' : 'Updating ' ) . $s['label'] . ' to ClassicPress ' . $release['version'] ); ?>" data-confirm="<?php echo h( json_encode( ( $is_wp ? 'Convert ' : 'Update ' ) . $s['label'] . ' to ClassicPress ' . $release['version'] . "?\n\nThe agent backs up the database and the current core first, swaps in ClassicPress and runs the database update. The manager then loads the home page and login page: if they worked before and don't now, the old core goes back at once. Otherwise the site is locked. Takes a minute or two; a window shows each step as it happens." ) ); ?>">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<button class="btn small danger" name="action" value="install"><?php echo $is_wp ? 'Convert to ClassicPress ' : 'Update to '; ?><?php echo h( $release['version'] ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( $is_wp ) : ?>
					<form method="post" class="keep-wp"<?php echo $kept ? '' : ' data-confirm="' . h( json_encode( 'Keep ' . $s['label'] . ' on WordPress?' . chr( 10 ) . chr( 10 ) . 'The Convert button and the warnings about converting go away, and Auto-convert back never converts this site. Checks, the lock and updates work as before. Allow converting undoes this.' ) ) . '"'; ?>>
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<?php if ( $kept ) : ?>
							<span class="small muted">Kept on WordPress</span>
							<button class="btn small ghost" name="action" value="allow_convert" title="Show the Convert button and the warnings about converting again">Allow converting</button>
						<?php else : ?>
							<button class="btn small ghost" name="action" value="keep_wp" title="For a site that should stay on WordPress: hide the Convert button and the warnings about converting">Keep on WordPress</button>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
		$notes = array();
		if ( ! empty( $s['alerts'] ) ) {
			$notes['Alerts'] = array_map( function ( $a ) {
				return cpm_when( $a['time'] ) . ': ' . $a['text'];
			}, array_reverse( $s['alerts'] ) );
		}
		if ( $st && ! empty( $st['theme']['block'] ) && ! $kept ) {
			$notes['Theme'] = array( 'The active theme (' . $st['theme']['name'] . ') is a block theme. ClassicPress cannot display block themes, so the front end will be blank after converting. Switch to a classic theme first.' );
		} elseif ( $st && ! empty( $st['theme']['missing'] ) ) {
			$notes['Theme'] = array( 'The active theme (' . $st['theme']['name'] . ') is missing from wp-content/themes.' );
		}
		if ( $st && $st['plugin_warnings'] && ! $kept ) {
			$notes['Plugins that ask for a newer WordPress than ClassicPress reports'] = $st['plugin_warnings'];
		}
		$sc_notes = $kept ? array() : cpm_scan_notes( $s );
		if ( $sc_notes ) {
			$notes[ 'Plugins the scan says may not work on ClassicPress (scanned ' . cpm_when( $s['plugin_scan']['checked'] ) . ')' ] = $sc_notes;
		}
		if ( $st && ! empty( $st['blocked']['quarantined'] ) ) {
			$notes['In quarantine (wp-content/cpga-data/quarantine)'] = $st['blocked']['quarantined'];
		}
		if ( $st && $st['suspects'] ) {
			$notes['Plugins known to replace core, and other must-use plugins'] = $st['suspects'];
		}
		?>
		<div class="details-row">
			<div class="details-cell">
				<?php if ( ! empty( $s['convert_blocked'] ) ) : ?>
					<div class="certbox">
						<b>The last conversion was undone.</b> <?php echo h( 'On ' . cpm_when( $s['convert_blocked']['time'] ) . ', converting to ClassicPress ' . $s['convert_blocked']['version'] . ' broke the site, so the manager put the old core back. Reason: ' . $s['convert_blocked']['problem'] . '.' ); ?>
						<div class="small">Fix or remove the plugin or theme the error names, then click Convert again. Until then, Auto-convert back leaves this site alone.</div>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $s['health']['problem'] ) ) : ?>
					<div class="downbox" role="alert">
						<b>The site isn&rsquo;t working:</b> <?php echo h( $s['health']['problem'] ); ?>.
						<span class="muted small"><?php echo h( 'Since ' . cpm_when( $s['health']['since'] ) . ', last checked ' . cpm_when( $s['health']['checked'] ) . '.' ); ?></span>
						<div class="small">The agent still answers, because it doesn&rsquo;t load WordPress. Usually a plugin or theme that only works on WordPress is to blame. If the message names one, rename its folder in wp-content (by FTP or the host&rsquo;s file manager) or fix it, then click Check.</div>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $s['cert_problem'] ) ) :
					$cp      = $s['cert_problem'];
					$changed = 'changed' === $cp['kind'];
					?>
					<div class="certbox">
						<b><?php echo $changed ? 'This site&rsquo;s HTTPS certificate has changed since you trusted it.' : 'This site&rsquo;s HTTPS certificate can&rsquo;t be verified by this computer.'; ?></b>
						<p><?php echo $changed
							? 'If you replaced the certificate yourself (a renewed mkcert or self-signed certificate, or a new one from the host), trust the new one. If you didn&rsquo;t, don&rsquo;t: something may be intercepting the connection. Commands to this site are stopped until then.'
							: 'That&rsquo;s normal for local test sites and self-signed or mkcert certificates. If this is your certificate, trust it: the manager will then accept this certificate&rsquo;s key for this site only, and warn you if it ever changes.'; ?></p>
						<?php if ( ! empty( $cp['error'] ) ) : ?>
							<p class="bad"><?php echo h( $cp['error'] ); ?></p>
						<?php else : ?>
							<dl>
								<dt>Issued to</dt><dd><?php echo h( $cp['subject'] ); ?></dd>
								<dt>Issued by</dt><dd><?php echo h( $cp['self_signed'] ? 'itself (self-signed)' : $cp['issuer'] ); ?></dd>
								<?php if ( $cp['names'] ) :
									$cp_host = substr( $cp['host'], 0, strrpos( $cp['host'], ':' ) );
									$cn      = cpm_cert_names_for( $cp['names'], $cp_host );
									?>
									<dt>Covers</dt><dd>
										<?php if ( $cn['match'] ) : ?>
											<?php echo h( implode( ', ', $cn['match'] ) ); ?> (matches <?php echo h( $cp_host ); ?>)<?php echo $cn['other'] ? h( ' and ' . count( $cn['other'] ) . ' other name' . ( 1 === count( $cn['other'] ) ? '' : 's' ) ) : ''; ?>
										<?php else : ?>
											<span class="bad">None of its <?php echo count( $cp['names'] ); ?> name(s) is <?php echo h( $cp_host ); ?>.</span> <?php echo h( implode( ', ', array_slice( $cp['names'], 0, 6 ) ) . ( count( $cp['names'] ) > 6 ? ' and ' . ( count( $cp['names'] ) - 6 ) . ' more' : '' ) ); ?>
										<?php endif; ?>
									</dd>
								<?php endif; ?>
								<dt>Valid</dt><dd><?php echo h( date( 'M j, Y', $cp['valid_from'] ) . ' to ' . date( 'M j, Y', $cp['valid_to'] ) ); ?><?php echo $cp['valid_to'] < time() ? ' <span class="bad">(expired)</span>' : ''; ?></dd>
								<dt>SHA-256 fingerprint</dt><dd class="mono"><?php echo h( $cp['fingerprint'] ); ?></dd>
							</dl>
							<p class="muted">To be sure this is your certificate, compare the fingerprint with the one your browser shows for <?php echo h( preg_replace( '/:443$/', '', $cp['host'] ) ); ?> (site information icon in the address bar &gt; certificate details).</p>
						<?php endif; ?>
						<form method="post" class="inline">
							<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
							<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
							<?php if ( empty( $cp['error'] ) ) : ?>
								<button class="btn small primary" name="action" value="trust_cert"><?php echo $changed ? 'Trust the new certificate' : 'Trust this certificate'; ?></button>
							<?php endif; ?>
							<button class="btn small" name="action" value="refresh">Check again</button>
						</form>
					</div>
				<?php endif; ?>
				<?php if ( $st ) :
					$pl       = isset( $s['plugins'] ) ? $s['plugins'] : null;
					$pl_ok    = version_compare( (string) $st['agent'], '1.2.0', '>=' );
					$pl_rm    = $pl && cpm_agent_feature( $s, 'plugin_remove' );
					// With plugin removal, list every plugin (on first, then by name); otherwise only those with updates.
					$pl_rows  = $pl ? ( $pl_rm ? $pl['plugins'] : array_filter( $pl['plugins'], function ( $p ) { return ! empty( $p['update'] ); } ) ) : array();
					if ( $pl_rm ) {
						usort( $pl_rows, function ( $a, $b ) {
							return $a['active'] !== $b['active'] ? ( $a['active'] ? -1 : 1 ) : strnatcasecmp( $a['name'], $b['name'] );
						} );
					}
					$pl_idle  = $pl_rm ? cpm_inactive_plugins( $s ) : array();
					$pl_count = $pl ? cpm_plugin_counts( $pl ) : null;
					?>
					<?php $pl_fold = $pl_ok && $pl_rows; ?>
					<<?php echo $pl_fold ? 'details' : 'div'; ?> class="plugbox"<?php echo $pl_fold ? ' data-fold="plugins-' . h( $id ) . '"' : ''; ?>>
						<<?php echo $pl_fold ? 'summary' : 'div'; ?> class="plughead"<?php echo $pl_fold ? ' title="Show or hide the list"' : ''; ?>>
							<b>Plugins</b>
							<span class="muted small"><?php
							if ( ! $pl_ok ) {
								echo h( 'Updating plugins from here needs agent 1.2.0 or later; this site has ' . $st['agent'] . '.' );
							} elseif ( ! $pl ) {
								echo 'Not checked yet.';
							} else {
								echo h( count( $pl['plugins'] ) . ' installed · ' . ( $pl_count['ready'] ? $pl_count['ready'] . ' update' . ( 1 === $pl_count['ready'] ? '' : 's' ) . ' ready' : 'nothing to update' ) . ( $pl_count['held'] ? ' · ' . $pl_count['held'] . ' held back' : '' ) . ' · checked ' . cpm_when( $pl['checked'] ) );
							}
							if ( ! empty( $s['plugin_scan']['checked'] ) && ! $kept ) {
								echo ' &middot; ' . h( 'scanned ' . cpm_when( $s['plugin_scan']['checked'] ) . ': ' . cpm_scan_counts_text( cpm_scan_counts( $s ) ) );
							}
							?></span>
							<?php if ( $pl_ok ) : ?>
								<form method="post" class="inline plugcheck">
									<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
									<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
									<button class="btn small" name="action" value="plugins">Check plugin updates</button>
								</form>
								<?php if ( cpm_agent_feature( $s, 'plugin_scan' ) && ! $kept ) : ?>
									<form method="post" class="inline js-job" data-action="plugin_scan" data-title="<?php echo h( 'Scanning the plugins on ' . $s['label'] . ' for ClassicPress problems' ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small" name="action" value="plugin_scan" title="Read every plugin's files, without running them, for functions, classes and scripts ClassicPress doesn't have. Plugins scanned before are only read again when their version changed.">Scan for ClassicPress problems</button>
									</form>
								<?php endif; ?>
								<?php $offer = cpm_addon_offer( $s ); ?>
								<?php if ( $offer ) :
									$ov    = cpm_addon_version();
									$olbl  = array(
										'install'  => 'Add Block Content for ClassicPress' . ( ! empty( $offer['optional'] ) ? ' (optional)' : '' ),
										'update'   => 'Update Block Content for ClassicPress to ' . $ov,
										'activate' => 'Switch on Block Content for ClassicPress',
									);
									$oask  = array(
										'install'  => 'Add Block Content for ClassicPress ' . $ov . ' to ' . $s['label'] . ' and switch it on?',
										'update'   => 'Update Block Content for ClassicPress on ' . $s['label'] . ' from ' . $offer['have'] . ' to ' . $ov . '?',
										'activate' => 'Switch on Block Content for ClassicPress on ' . $s['label'] . '? (This sends the manager\'s copy, ' . $ov . ', and switches it on.)',
									);
									$otext = $oask[ $offer['action'] ] . ( '' !== $offer['why'] ? "\n\n" . $offer['why'] : '' )
										. "\n\nThe plugin renders block-editor content, block patterns and theme.json styles on ClassicPress. It doesn't make block themes display. Nothing in the database changes, so switching it off puts the site back exactly as it was. The home and login pages are checked before and after; if it breaks the site, it is taken out again.";
									?>
									<form method="post" class="inline js-job" data-action="addon_install" data-title="<?php echo h( $olbl[ $offer['action'] ] . ' on ' . $s['label'] ); ?>" data-confirm="<?php echo h( json_encode( $otext ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small" name="action" value="addon_install" title="<?php echo h( '' !== $offer['why'] ? $offer['why'] : 'A newer version is in this manager.' ); ?>"><?php echo h( $olbl[ $offer['action'] ] ); ?></button>
									</form>
								<?php endif; ?>
								<?php if ( $pl_idle ) : ?>
									<form method="post" class="inline" data-confirm="<?php echo h( json_encode( 'Remove ' . count( $pl_idle ) . ' inactive plugin' . ( 1 === count( $pl_idle ) ? '' : 's' ) . ' from ' . $s['label'] . "?\n\n" . implode( "\n", $pl_idle ) . "\n\nEach is moved to wp-content/cpga-data/plugin-backups on the site (3 kept per plugin), not deleted. Their settings stay in the database. The site's home and login pages are checked before and after; if the site breaks, the plugins go back." ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small" name="action" value="plugins_remove_inactive" title="Every plugin that is switched off">Remove inactive (<?php echo count( $pl_idle ); ?>)</button>
									</form>
								<?php endif; ?>
								<?php if ( $pl && $pl_count['ready'] >= 2 ) : ?>
									<form method="post" class="inline js-job" data-action="plugin_update_all" data-title="<?php echo h( 'Updating ' . $pl_count['ready'] . ' plugins on ' . $s['label'] ); ?>" data-confirm="<?php echo h( json_encode( 'Update all ' . $pl_count['ready'] . ' plugins on ' . $s['label'] . "?\n\nThey are updated one at a time, each backed up first and followed by a check that the site still loads. If one breaks the site, its old version goes back and the rest are left alone. Takes about 10 to 20 seconds per plugin." ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small primary" name="action" value="plugin_update_all">Update all (<?php echo (int) $pl_count['ready']; ?>)</button>
									</form>
								<?php endif; ?>
							<?php endif; ?>
						</<?php echo $pl_fold ? 'summary' : 'div'; ?>>
						<?php if ( $pl_ok && $pl_rows ) : ?>
							<table class="plugtable">
								<?php foreach ( $pl_rows as $p ) :
									$u = $p['update'];
									?>
									<tr class="<?php echo $p['active'] ? '' : 'theme-idle'; ?>">
										<td><b><?php echo h( $p['name'] ); ?></b><?php echo $p['active'] ? '' : ' <span class="muted small">(inactive)</span>'; ?><?php if ( ! $kept ) : foreach ( cpm_scan_tags( $s, $p['file'] ) as $sc_tag ) : ?> <span class="tag<?php echo '' !== $sc_tag[0] ? ' ' . h( $sc_tag[0] ) : ''; ?>" title="<?php echo h( $sc_tag[2] ); ?>"><?php echo h( $sc_tag[1] ); ?></span><?php endforeach; endif; ?></td>
										<td class="nowrap"><?php echo h( $u ? $p['version'] . ' → ' . $u['version'] : $p['version'] ); ?></td>
										<td class="small">
											<?php if ( ! $u ) : ?>
												<span class="muted">No update found.</span>
											<?php elseif ( $u['ok'] ) : ?>
												<span class="muted"><?php echo h( 'Needs WordPress ' . ( $u['requires'] ? $u['requires'] : '(not stated)' ) . ( $u['requires_php'] ? ' and PHP ' . $u['requires_php'] : '' ) . '; fits this site.' ); ?></span>
											<?php else : ?>
												<span class="bad">Held back:</span> <?php echo h( $u['why'] ); ?>
											<?php endif; ?>
										</td>
										<td class="right nowrap">
											<?php if ( $pl_rm ) : ?>
												<form method="post" class="inline" data-confirm="<?php echo h( json_encode( ( $p['active'] ? 'Switch off and remove ' : 'Remove ' ) . $p['name'] . ' from ' . $s['label'] . "?\n\nIt's moved to wp-content/cpga-data/plugin-backups on the site (3 kept per plugin), not deleted. Its settings stay in the database." . ( $p['active'] ? "\n\nIt's switched on now. The site's home and login pages are checked before and after; if the site breaks, the plugin goes back and is switched on again." : '' ) ) ); ?>">
													<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
													<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
													<input type="hidden" name="plugin" value="<?php echo h( $p['file'] ); ?>">
													<button class="btn small ghost" name="action" value="plugin_remove">Remove</button>
												</form>
											<?php endif; ?>
											<?php if ( $u && $u['ok'] ) : ?>
												<form method="post" class="js-job inline" data-action="plugin_update" data-title="<?php echo h( 'Updating ' . $p['name'] . ' on ' . $s['label'] . ' (' . $p['version'] . ' → ' . $u['version'] . ')' ); ?>">
													<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
													<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
													<input type="hidden" name="plugin" value="<?php echo h( $p['file'] ); ?>">
													<button class="btn small primary" name="action" value="plugin_update">Update</button>
												</form>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</table>
						<?php endif; ?>
					</<?php echo $pl_fold ? 'details' : 'div'; ?>>
				<?php endif; ?>
				<?php if ( $st ) :
					$th       = isset( $s['themes'] ) ? $s['themes'] : null;
					$th_ok    = cpm_agent_has_themes( $s );
					$th_count = $th ? cpm_ext_counts( $th, 'theme' ) : null;
					$th_rows  = $th ? $th['themes'] : array();
					$th_name  = '';
					// The active theme first, then its parent, then the rest by name.
					usort( $th_rows, function ( $a, $b ) {
						$ra = $a['active'] ? 0 : ( $a['parent_of_active'] ? 1 : 2 );
						$rb = $b['active'] ? 0 : ( $b['parent_of_active'] ? 1 : 2 );
						return $ra !== $rb ? $ra - $rb : strnatcasecmp( $a['name'], $b['name'] );
					} );
					foreach ( $th_rows as $tr ) {
						if ( $tr['active'] ) {
							$th_name = $tr['name'];
						}
					}
					$th_fold        = $th_ok && $th_rows;
					$th_block_needs = cpm_theme_block_needs( $s );
					$th_addon_on    = cpm_addon_active( $s );
					?>
					<<?php echo $th_fold ? 'details' : 'div'; ?> class="plugbox"<?php echo $th_fold ? ' data-fold="themes-' . h( $id ) . '"' : ''; ?>>
						<<?php echo $th_fold ? 'summary' : 'div'; ?> class="plughead"<?php echo $th_fold ? ' title="Show or hide the list"' : ''; ?>>
							<b>Themes</b>
							<span class="muted small"><?php
							if ( ! $th_ok ) {
								echo h( cpm_agent_needs( 'theme' ) );
							} elseif ( ! $th ) {
								echo 'Not checked yet.';
							} else {
								echo h( count( $th['themes'] ) . ' installed' . ( '' !== $th_name ? ' · active: ' . $th_name : '' ) . ' · ' . ( $th_count['ready'] ? $th_count['ready'] . ' update' . ( 1 === $th_count['ready'] ? '' : 's' ) . ' ready' : 'nothing to update' ) . ( $th_count['held'] ? ' · ' . $th_count['held'] . ' held back' : '' ) . ' · checked ' . cpm_when( $th['checked'] ) );
							}
							?></span>
							<?php if ( $th_ok ) : ?>
								<form method="post" class="inline plugcheck">
									<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
									<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
									<button class="btn small" name="action" value="themes">Check theme updates</button>
								</form>
								<?php
								$th_unused = cpm_agent_feature( $s, 'theme_remove' ) && $th && isset( $th['themes'][0]['is_default'] ) ? cpm_unused_themes( $s ) : array();
								$th_keep   = array();
								foreach ( $th_rows as $tr ) {
									if ( ! isset( $th_unused[ $tr['stylesheet'] ] ) ) {
										$th_keep[] = $tr['name'];
									}
								}
								?>
								<?php if ( cpm_cp_theme_missing( $s ) && cpm_agent_feature( $s, 'theme_install_cp' ) ) : ?>
									<form method="post" class="inline js-job" data-action="theme_add_cp" data-title="<?php echo h( 'Adding The ClassicPress Theme to ' . $s['label'] ); ?>" data-confirm="<?php echo h( json_encode( 'Add The ClassicPress Theme to ' . $s['label'] . "?\n\nIt's ClassicPress's default theme, and the one ClassicPress falls back to if the active theme ever goes missing. This site doesn't have it, because converting from WordPress replaces only the core files.\n\nThe agent takes it from the ClassicPress " . ( $release ? $release['version'] . ' ' : '' ) . "release on GitHub and puts it in wp-content/themes. It isn't switched on: the site keeps its current theme." ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small" name="action" value="theme_add_cp" title="ClassicPress's default and fallback theme is missing on this site">Add The ClassicPress Theme</button>
									</form>
								<?php endif; ?>
								<?php if ( $th_unused ) : ?>
									<form method="post" class="inline" data-confirm="<?php echo h( json_encode( 'Remove ' . count( $th_unused ) . ' unused theme' . ( 1 === count( $th_unused ) ? '' : 's' ) . ' from ' . $s['label'] . "?\n\n" . implode( "\n", $th_unused ) . "\n\nEach is moved to wp-content/cpga-data/theme-backups on the site (3 kept per theme), not deleted. These stay: " . implode( ', ', $th_keep ) . '.' ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small" name="action" value="themes_remove_unused" title="Every theme except the active theme, its parent and WordPress's fallback theme">Remove unused (<?php echo count( $th_unused ); ?>)</button>
									</form>
								<?php endif; ?>
								<?php if ( $th && $th_count['ready'] >= 2 ) : ?>
									<form method="post" class="inline js-job" data-action="theme_update_all" data-title="<?php echo h( 'Updating ' . $th_count['ready'] . ' themes on ' . $s['label'] ); ?>" data-confirm="<?php echo h( json_encode( 'Update all ' . $th_count['ready'] . ' themes on ' . $s['label'] . "?\n\nThey are updated one at a time (parent themes before child themes), each backed up first and followed by a check that the site still loads. If one breaks the site, or turns the theme in use into a block theme, its old version goes back and the rest are left alone." ) ); ?>">
										<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
										<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
										<button class="btn small primary" name="action" value="theme_update_all">Update all (<?php echo (int) $th_count['ready']; ?>)</button>
									</form>
								<?php endif; ?>
							<?php endif; ?>
						</<?php echo $th_fold ? 'summary' : 'div'; ?>>
						<?php if ( $th_fold ) : ?>
							<table class="plugtable">
								<?php foreach ( $th_rows as $tr ) :
									$u    = $tr['update'];
									$used = $tr['active'] || $tr['parent_of_active'];
									?>
									<tr class="<?php echo $used ? '' : 'theme-idle'; ?>">
										<td>
											<b><?php echo h( $tr['name'] ); ?></b>
											<?php if ( $tr['active'] ) : ?><span class="tag good">Active</span><?php endif; ?>
											<?php if ( $tr['parent_of_active'] ) : ?><span class="tag" title="The active theme is a child of this theme, so the site uses this theme's files too.">Parent of the active theme</span><?php endif; ?>
											<?php if ( $tr['parent'] ) : ?><span class="tag" title="<?php echo h( 'Child theme: it uses ' . $tr['parent_name'] . ' for anything it doesn\'t override.' ); ?>">Child of <?php echo h( $tr['parent_name'] ); ?></span><?php endif; ?>
											<?php
											// ClassicPress uses WordPress's older theme check, which calls any theme without
											// index.php broken. For a block theme that's expected, not damage, so say so.
											$block_err = $tr['block'] && ! empty( $tr['error'] );
											$block_tip = $tr['parent_of_active']
												? 'Built from HTML templates with no index.php. It works here only as the parent of the active child theme, which supplies the PHP templates. On its own, ClassicPress can\'t display it.'
												: 'Built from HTML templates with no index.php. ClassicPress can\'t display it: the front end comes out blank. Block Content for ClassicPress doesn\'t render block templates yet, so installing it won\'t make this theme display.';
											$th_needs  = isset( $th_block_needs[ $tr['stylesheet'] ] ) && ! $tr['block'] && ! $th_addon_on ? $th_block_needs[ $tr['stylesheet'] ] : null;
											if ( $kept ) {
												$block_tip = 'Built from HTML templates. Fine on WordPress, where this site stays; ClassicPress could not display it.';
											}
											if ( $block_err && ! empty( $tr['wporg'] ) ) {
												$block_tip .= " ClassicPress counts a theme without index.php as broken and doesn't check it for updates, so the agent asks WordPress.org directly.";
											} elseif ( $block_err ) {
												$block_tip .= ' ClassicPress counts a theme without index.php as broken (it reports: ' . $tr['error'] . ') and doesn\'t check it for updates.';
											}
											?>
											<?php if ( $tr['block'] ) : ?><span class="tag<?php echo $tr['parent_of_active'] || $kept ? '' : ' bad'; ?>" title="<?php echo h( $block_tip ); ?>">Block theme</span><?php endif; ?>
											<?php if ( ! empty( $tr['error'] ) && ! $block_err ) : ?><span class="tag bad" title="<?php echo h( 'WordPress reports: ' . $tr['error'] . ' WordPress doesn\'t check broken themes for updates.' ); ?>">WordPress calls it broken</span><?php endif; ?>
											<?php if ( ! empty( $tr['is_default'] ) ) : ?><span class="tag" title="WordPress switches to this theme if the active theme ever goes missing, so Remove unused keeps it.">Fallback</span><?php endif; ?>
											<?php if ( $th_needs ) : ?><span class="tag warn" title="<?php echo h( 'This theme uses ' . $th_needs['what'] . ', which ClassicPress never loads. ' . ( $tr['active'] ? 'Its colors, fonts or patterns are missing until Block Content for ClassicPress is installed and switched on (see the Plugins box).' : 'If you switch to it, install Block Content for ClassicPress first (Plugins box), or its colors, fonts or patterns will be missing.' ) ); ?>">Needs Block Content</span><?php endif; ?>
											<?php if ( ! $used ) : ?><span class="muted small">(not in use)</span><?php endif; ?>
										</td>
										<td class="nowrap"><?php echo h( $u ? $tr['version'] . ' → ' . $u['version'] : $tr['version'] ); ?></td>
										<td class="small">
											<?php if ( $u && $u['ok'] && ! empty( $u['wporg'] ) ) : ?>
												<span class="muted" title="ClassicPress doesn't check block themes for updates, so the agent asked WordPress.org directly. ClassicPress doesn't run block themes itself, so the theme's WordPress version requirement doesn't apply here."><?php echo h( 'Found on WordPress.org' . ( $u['requires_php'] ? '; needs PHP ' . $u['requires_php'] . ', which this site has.' : '.' ) ); ?></span>
											<?php elseif ( $u && $u['ok'] ) : ?>
												<span class="muted"><?php echo h( 'Needs WordPress ' . ( $u['requires'] ? $u['requires'] : '(not stated)' ) . ( $u['requires_php'] ? ' and PHP ' . $u['requires_php'] : '' ) . '; fits this site.' ); ?></span>
											<?php elseif ( $u ) : ?>
												<span class="bad">Held back:</span> <?php echo h( $u['why'] ); ?>
											<?php elseif ( $block_err && ! empty( $tr['wporg'] ) && empty( $tr['wporg']['error'] ) ) : ?>
												<span class="muted" title="<?php echo h( "ClassicPress doesn't check block themes for updates, so the agent asked WordPress.org directly" . ( ! empty( $tr['wporg']['checked'] ) ? ' (' . cpm_when( $tr['wporg']['checked'] ) . ').' : '.' ) ); ?>">Up to date.</span>
											<?php elseif ( $block_err && ! empty( $tr['wporg']['error'] ) ) : ?>
												<span class="warn"><?php echo h( 'Not checked for updates: ' . $tr['wporg']['error'] ); ?></span>
											<?php elseif ( ! empty( $tr['error'] ) || $tr['too_new'] ) : ?>
												<span class="warn"><?php echo h( trim(
													( $block_err ? 'Not checked for updates: ClassicPress doesn\'t check block themes.' : ( ! empty( $tr['error'] ) ? 'Not checked for updates: WordPress skips themes it calls broken.' : 'Up to date.' ) )
													. ( $tr['too_new'] ? ' This version asks for WordPress ' . $tr['requires'] . '; ClassicPress reports ' . $th['wp_version'] . '.' : '' )
												) ); ?></span>
											<?php else : ?>
												<span class="muted">Up to date.</span>
											<?php endif; ?>
										</td>
										<td class="right nowrap">
											<?php
											$kids = array();
											foreach ( $th_rows as $other ) {
												if ( $other['parent'] === $tr['stylesheet'] ) {
													$kids[] = $other['name'];
												}
											}
											?>
											<?php if ( ! $used && cpm_agent_feature( $s, 'theme_remove' ) ) : ?>
												<?php if ( $kids ) : ?>
													<span class="muted small" title="<?php echo h( 'Remove ' . implode( ', ', $kids ) . ' first, or use Remove unused to remove them together.' ); ?>">parent of <?php echo h( implode( ', ', $kids ) ); ?></span>
												<?php else : ?>
													<form method="post" class="inline" data-confirm="<?php echo h( json_encode( 'Remove ' . $tr['name'] . ' from ' . $s['label'] . "?\n\nIt's moved to wp-content/cpga-data/theme-backups on the site, not deleted." . ( ! empty( $tr['is_default'] ) ? "\n\nThis is WordPress's fallback theme: if the active theme ever goes missing, WordPress switches to it. Without it, the site would show a blank page instead." : '' ) ) ); ?>">
														<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
														<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
														<input type="hidden" name="theme" value="<?php echo h( $tr['stylesheet'] ); ?>">
														<button class="btn small ghost" name="action" value="theme_remove">Remove</button>
													</form>
												<?php endif; ?>
											<?php endif; ?>
											<?php if ( $u && $u['ok'] ) : ?>
												<form method="post" class="js-job inline" data-action="theme_update" data-title="<?php echo h( 'Updating ' . $tr['name'] . ' on ' . $s['label'] . ' (' . $tr['version'] . ' → ' . $u['version'] . ')' ); ?>">
													<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
													<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
													<input type="hidden" name="theme" value="<?php echo h( $tr['stylesheet'] ); ?>">
													<button class="btn small primary" name="action" value="theme_update">Update</button>
												</form>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</table>
						<?php endif; ?>
					</<?php echo $th_fold ? 'details' : 'div'; ?>>
				<?php endif; ?>
				<?php if ( ! empty( $notes['Alerts'] ) ) : ?>
					<div class="alerts">
						<?php foreach ( $notes['Alerts'] as $a ) : ?><div><?php echo h( $a ); ?></div><?php endforeach; ?>
						<form method="post" class="inline"><input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>"><input type="hidden" name="site" value="<?php echo h( $id ); ?>"><button class="btn small ghost" name="action" value="clear_alerts">Clear alerts</button></form>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $notes['Theme'] ) ) : ?>
					<div class="alerts"><?php echo h( $notes['Theme'][0] ); ?></div>
				<?php endif; ?>
				<details>
					<summary class="small">Details</summary>
					<h4>Name in Classic Command</h4>
					<form method="post" class="inline">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<input type="text" name="nickname" maxlength="80" style="width:22em" value="<?php echo h( ! empty( $s['nickname'] ) ? $s['nickname'] : '' ); ?>" placeholder="<?php echo h( ! empty( $st['name'] ) ? $st['name'] : $s['label'] ); ?>">
						<button class="btn small" name="action" value="rename">Save name</button>
					</form>
					<p class="small muted">Only changes how this site is listed here, for example to tell a mirror from the live site. The site's own title<?php echo ! empty( $st['name'] ) ? ' (' . h( $st['name'] ) . ')' : ''; ?> stays as it is. Leave the box empty to go back to that title.</p>
					<?php unset( $notes['Alerts'], $notes['Theme'] ); foreach ( $notes as $title => $items ) : ?>
						<h4><?php echo h( $title ); ?></h4>
						<ul class="small"><?php foreach ( $items as $i ) : ?><li><?php echo h( $i ); ?></li><?php endforeach; ?></ul>
					<?php endforeach; ?>
					<?php if ( ! empty( $s['pin_info'] ) ) :
						$pi = $s['pin_info'];
						?>
						<h4>Trusted certificate</h4>
						<p class="small pin">Accepted by its key, not by a certificate authority: issued to <?php echo h( $pi['subject'] ); ?> by <?php echo h( $pi['issuer'] ); ?>, valid until <?php echo h( date( 'M j, Y', $pi['valid_to'] ) ); ?><?php echo $pi['valid_to'] < time() ? ' <span class="bad">(expired; still accepted because the key matches)</span>' : ''; ?>. Trusted <?php echo h( cpm_when( $pi['trusted'] ) ); ?>.<br>SHA-256 <span class="mono"><?php echo h( $pi['fingerprint'] ); ?></span></p>
						<form method="post" data-confirm="<?php echo h( json_encode( 'Stop trusting this certificate for ' . $s['label'] . '? Until it has a certificate this computer can verify, checks will stop and the row will offer the certificate for review again.' ) ); ?>">
							<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
							<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
							<button class="btn small ghost" name="action" value="untrust_cert">Stop trusting this certificate</button>
						</form>
					<?php endif; ?>
					<?php if ( $st ) : ?>
						<h4>Backups on the site (wp-content/cpga-data/backups)</h4>
						<p class="small"><?php echo $st['backups'] ? h( implode( ', ', $st['backups'] ) ) : 'None yet.'; ?></p>
						<h4>Guard log (newest last)</h4>
						<pre class="log"><?php echo $st['guard_log_tail'] ? h( implode( "\n", $st['guard_log_tail'] ) ) : 'Empty.'; ?></pre>
					<?php endif; ?>
					<form method="post" data-confirm="<?php echo h( json_encode( 'Remove ' . $s['label'] . ' from the manager? The agent and its lock stay on the site.' ) ); ?>">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<button class="btn small ghost" name="action" value="remove">Remove from manager</button>
					</form>
				</details>
			</div>
		</div>
	</div>
	<?php endforeach; ?>
</div>
</div></div>
</section>
<?php else : ?>
<section class="card view" data-view="sites"<?php echo $hide( 'sites' ); ?>>
	<p>No sites yet. <a href="?view=add" data-view-link="add">Add a site</a> to start.</p>
</section>
<?php endif; ?>

<?php echo $cpm_panels; ?>

<section class="card view" id="log" data-view="log"<?php echo $hide( 'log' ); ?>>
	<pre class="log"><?php echo h( implode( "\n", cpm_log_tail( 200 ) ) ); ?></pre>
</section>

<p class="muted small foot">Classic Command <?php echo h( CPM_VERSION ); ?> by <a href="https://dannycarlton.com" target="_blank" rel="noopener">Danny Carlton</a> · <a href="https://github.com/DannyCarlton/ClassicCommand" target="_blank" rel="noopener">GitHub</a> · GPL-2.0-or-later<br>An independent project: not made, endorsed or supported by <a href="https://www.classicpress.net/" target="_blank" rel="noopener">ClassicPress</a>.</p>
<?php
cpm_page_end();

/* ----------------------------------------------------------------------
 * Layout
 *
 * Original code. The arrangement (menu down the left, top bar with search,
 * white panels with a header strip) follows a common admin-dashboard pattern;
 * colors are ClassicPress's brand colors (Primary Aqua #057f99, Deep Violet
 * #361946). The ClassicPress feather logo is not used: ClassicPress doesn't
 * allow third parties to use it. Icons are drawn here as simple SVG strokes.
 * -------------------------------------------------------------------- */

/** A small line icon. */
function cpm_icon( $name ) {
	$paths = array(
		'mark'     => '<path d="M12 2.8 19.5 6v5.4c0 4.6-3.1 8.4-7.5 9.9-4.4-1.5-7.5-5.3-7.5-9.9V6z"/><path d="m8.6 12.2 2.4 2.4 4.6-4.8"/>',
		'sites'    => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
		'add'      => '<circle cx="12" cy="12" r="8.5"/><path d="M12 8v8M8 12h8"/>',
		'shield'   => '<path d="M12 2.8 19.5 6v5.4c0 4.6-3.1 8.4-7.5 9.9-4.4-1.5-7.5-5.3-7.5-9.9V6z"/>',
		'server'   => '<rect x="3.5" y="4" width="17" height="6.5" rx="1.8"/><rect x="3.5" y="13.5" width="17" height="6.5" rx="1.8"/><path d="M7.5 7.25h.01M7.5 16.75h.01"/>',
		'log'      => '<path d="M9 6.5h11M9 12h11M9 17.5h11M4.5 6.5h.01M4.5 12h.01M4.5 17.5h.01"/>',
		'download' => '<path d="M12 3.5v11M7.5 10.5l4.5 4.5 4.5-4.5M4.5 19.5h15"/>',
		'help'     => '<circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.4a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.2-2.4 3.7M12 16.8h.01"/>',
		'logout'   => '<path d="M14 4.5h3.5a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H14M10 8l-4 4 4 4M6 12h9.5"/>',
		'refresh'  => '<path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3M19.5 4.5v4.2h-4.2"/>',
		'search'   => '<circle cx="10.8" cy="10.8" r="6.3"/><path d="m15.5 15.5 4 4"/>',
		'toggle'   => '<path d="M14.5 6.5 9 12l5.5 5.5"/>',
		'close'    => '<path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/>',
		'key'      => '<circle cx="8" cy="15.5" r="4.5"/><path d="m11.3 12.2 8.2-8.2M16.2 7.3l2.6 2.6M13.9 9.6l2 2"/>',
		'gear'     => '<path d="M12.22 2.5h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73v.18a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4.5a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
		'tag'      => '<path d="M3.5 12.2V4.5a1 1 0 0 1 1-1h7.7l8.3 8.3a1.4 1.4 0 0 1 0 2l-6.2 6.2a1.4 1.4 0 0 1-2 0z"/><circle cx="8" cy="8" r="1.3"/>',
	);
	return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
		. ( isset( $paths[ $name ] ) ? $paths[ $name ] : '' ) . '</svg>';
}

/** The logo (a hand holding a quill), read from logo.svg so there is one copy of it. */
function cpm_logo() {
	static $svg = null;
	if ( null === $svg ) {
		$svg = preg_replace( '/<!--.*?-->\s*/s', '', (string) @file_get_contents( CPM_ROOT . '/logo.svg' ) );
		$svg = str_replace( 'role="img" aria-label="Classic Command"', 'aria-hidden="true"', $svg );
		if ( false === strpos( $svg, '<svg' ) ) {
			$svg = cpm_icon( 'mark' );
		}
	}
	return $svg;
}

/**
 * Page top. $opts: shell (true for the main page: menu and top bar), alerts (count shown on Sites).
 */
function cpm_page_start( $title, array $opts = array() ) {
	$GLOBALS['cpm_shell'] = ! empty( $opts['shell'] );
	?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo h( $title ); ?> · Classic Command</title>
<link rel="icon" type="image/svg+xml" href="logo.svg">
<link rel="preconnect" href="https://fonts.bunny.net">
<link rel="stylesheet" href="https://fonts.bunny.net/css?family=poppins:400,500,600&amp;display=swap">
<style>
:root{
	/* ClassicPress brand colors */
	--cp-aqua:#057f99;--cp-aqua-dark:#046a80;--cp-aqua-light:#6fd3e8;--cp-violet:#361946;--cp-violet-2:#4b2063;--cp-text:#040402;
	--grad:linear-gradient(135deg,var(--cp-aqua) 0%,var(--cp-violet-2) 100%);
	/* Frame (menu, top bar, page background) */
	--chrome:#24102f;--chrome-ink:rgba(255,255,255,.74);--chrome-line:rgba(255,255,255,.09);
	--canvas:var(--cp-violet);--canvas-ink:#f1ecf4;--canvas-muted:rgba(241,236,244,.62);
	/* Panels */
	--card:#fff;--card-hdr:#f3f1f5;--ink:var(--cp-text);--muted:#6b6475;--line:#e4e0e9;--line-strong:rgba(0,0,0,.2);
	--good:#1e8e4e;--bad:#c0392b;--warn:#b7791f;
	--radius:12px;--side:250px;--side-mini:68px;--top:64px;
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;font:14px/1.5 Poppins,"Segoe UI",Roboto,Arial,sans-serif;color:var(--ink);background:var(--canvas)}
[id]{scroll-margin-top:calc(var(--top) + 16px)}
a{color:var(--cp-aqua)}
h2{font-size:18px;margin-top:0;font-weight:600;color:var(--cp-violet)}
h4{margin:12px 0 4px;font-size:13.5px;font-weight:600;color:var(--cp-violet-2)}
svg{display:block}

/* Menu */
html{scrollbar-color:rgba(255,255,255,.24) var(--canvas)}
.side{position:fixed;inset:0 auto 0 0;width:var(--side);background:var(--chrome);display:flex;flex-direction:column;z-index:30;transition:width .18s,transform .18s;overflow-x:hidden;overflow-y:auto;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.18) transparent}
.side > *{flex:none}
.brand{height:var(--top);flex:none;display:flex;align-items:center;gap:10px;padding:0 20px;color:#fff;text-decoration:none;font-size:16.5px;font-weight:600;white-space:nowrap;border-bottom:1px solid var(--chrome-line)}
.brand .mark{width:32px;height:32px;flex:none}
.brand .mark svg{width:32px;height:32px}
.side .side-sites{flex:1 1 auto;min-height:0;display:flex;flex-direction:column;padding:14px 12px 8px}
.side .side-foot{padding:10px 12px 14px;border-top:1px solid var(--chrome-line)}
.side .side-ver{display:block;margin:8px 10px 0;font-size:12px;line-height:1.4;color:rgba(255,255,255,.6);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.side .section{font-size:11px;font-weight:500;letter-spacing:.09em;text-transform:uppercase;color:rgba(255,255,255,.42);margin:6px 10px 8px;white-space:nowrap}
.side .item{display:flex;align-items:center;gap:13px;padding:8px 10px;margin-bottom:2px;border-radius:8px;color:var(--chrome-ink);font-size:14px;font-weight:600;text-decoration:none;white-space:nowrap}
.side .item svg{width:18px;height:18px;flex:none;color:rgba(255,255,255,.5)}
.side .item:hover{background:rgba(255,255,255,.06);color:#fff}
.side .item:hover svg{color:#fff}
.side .item.active{background:rgba(5,127,153,.24);color:#fff;box-shadow:inset 3px 0 0 var(--cp-aqua-light)}
.side .item.active svg{color:var(--cp-aqua-light)}
.side .count{margin-left:auto;background:var(--bad);color:#fff;border-radius:99px;font-size:11px;font-weight:600;padding:0 7px;line-height:18px}

/* Top bar */
.wrap{margin-left:var(--side);min-height:100vh;display:flex;flex-direction:column;transition:margin .18s}
.topbar{position:sticky;top:0;z-index:20;height:var(--top);flex:none;background:var(--chrome);display:flex;align-items:center;gap:16px;padding:0 24px;border-bottom:3px solid transparent;border-image:var(--grad) 1}
.icon-btn{width:34px;height:34px;flex:none;display:inline-grid;place-items:center;padding:0;border:1px solid rgba(255,255,255,.2);border-radius:8px;background:transparent;color:rgba(255,255,255,.75);cursor:pointer}
.icon-btn:hover{color:#fff;border-color:rgba(255,255,255,.4)}
.icon-btn svg{width:16px;height:16px;transition:transform .18s}
.search{position:relative;flex:1;max-width:440px;margin:0 auto}
.search svg{position:absolute;left:12px;top:50%;width:15px;height:15px;transform:translateY(-50%);color:rgba(255,255,255,.5);pointer-events:none}
.search input{display:block;width:100%;margin:0;padding:8px 36px;color:#fff;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.16);border-radius:9px}
.search input::placeholder{color:rgba(255,255,255,.5)}
.search input:focus{outline:none;border-color:var(--cp-aqua-light);background:rgba(255,255,255,.1)}
.search kbd{position:absolute;right:9px;top:50%;transform:translateY(-50%);font:11px/1.6 inherit;padding:0 6px;border:1px solid rgba(255,255,255,.28);border-radius:4px;color:rgba(255,255,255,.6)}
.topbar .right{display:flex;align-items:center;gap:8px}
.btn.on-dark{background:transparent;color:#fff;border-color:rgba(255,255,255,.28)}
.btn.on-dark:hover{border-color:var(--cp-aqua-light);color:var(--cp-aqua-light)}
main{width:100%;max-width:1400px;padding:22px 28px 40px}

/* Narrow menu (desktop) and slide-in menu (small screens) */
/* Small screens: a close button in the menu, and a dimmed backdrop that closes it when tapped */
.side-close{display:none;position:absolute;top:calc((var(--top) - 34px) / 2);right:12px;z-index:1}
.side-backdrop{display:none;position:fixed;inset:0;z-index:29;background:rgba(10,4,16,.55)}
/* Handle on the menu's right edge for changing its width (not in the narrow menu or on small screens) */
.side-resize{position:fixed;top:0;bottom:0;left:calc(var(--side) - 4px);width:8px;z-index:35;cursor:col-resize;touch-action:none;outline:none}
.side-resize::after{content:"";position:absolute;top:0;bottom:0;left:3px;width:2px;background:transparent;transition:background .15s}
.side-resize:hover::after,.side-resize:focus-visible::after,body.side-resizing .side-resize::after{background:var(--cp-aqua-light)}
body.side-resizing{cursor:col-resize;user-select:none}
body.side-resizing .side,body.side-resizing .wrap{transition:none}
body.side-mini .side-resize{display:none}
body.side-mini .side{width:var(--side-mini)}
body.side-mini .wrap{margin-left:var(--side-mini)}
body.side-mini .side .label,body.side-mini .side .section,body.side-mini .side .count,body.side-mini .brand .name{display:none}
body.side-mini .side .item{justify-content:center;padding:9px 0}
body.side-mini .brand{padding:0;justify-content:center}
body.side-mini #side-toggle svg{transform:rotate(180deg)}
@media (max-width:900px){
	.side{transform:translateX(-100%);width:var(--side)}
	body.side-open .side{transform:none;box-shadow:0 0 40px rgba(0,0,0,.5)}
	.side{width:min(max(var(--side),290px),85vw)}
	.side-close{display:inline-grid}
	.brand{padding-right:56px}
	.brand .name{min-width:0;overflow:hidden;text-overflow:ellipsis}
	body.side-open .side-backdrop{display:block}
	.wrap,body.side-mini .wrap{margin-left:0}
	.side-resize{display:none}
	body.side-mini .side .label,body.side-mini .side .section,body.side-mini .brand .name{display:initial}
	.topbar{padding:0 14px}
	main{padding:18px 14px 30px}
}

/* Page heading */
.crumbs{font-size:13px;color:var(--canvas-muted);margin-bottom:8px}
.crumbs a{color:var(--cp-aqua-light);text-decoration:none}
.page-head{display:flex;flex-wrap:wrap;align-items:center;gap:12px 22px;margin-bottom:18px}
.page-head h1{display:flex;align-items:center;gap:13px;margin:0;color:#fff;font-size:28px;font-weight:500;line-height:1.2}
.title-icon{width:42px;height:42px;border-radius:50%;background:var(--grad);display:grid;place-items:center;color:#fff;box-shadow:0 0 0 3px rgba(255,255,255,.08)}
.title-icon svg{width:22px;height:22px}
.chips{display:flex;flex-wrap:wrap;gap:6px}
.chip{font-size:12px;font-weight:500;padding:3px 11px;border-radius:99px;color:var(--canvas-ink);background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.14)}
.chip.good{color:#dcf7e7;background:rgba(30,142,78,.35);border-color:rgba(30,142,78,.7)}
.chip.bad{color:#ffe3df;background:rgba(192,57,43,.4);border-color:rgba(192,57,43,.75)}

/* Panels */
.card{background:var(--card);color:var(--ink);border:1px solid var(--line-strong);border-radius:var(--radius);box-shadow:0 2px 14px rgba(0,0,0,.12);padding:14px 16px;margin-bottom:18px}
.panel-hdr,details.card>summary{display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;min-height:46px;margin:-14px -16px 14px;padding:10px 16px;background:var(--card-hdr);border-bottom:1px solid var(--line);border-radius:var(--radius) var(--radius) 0 0}
.panel-hdr h2{margin:0;font-size:14px}
details.card>summary{cursor:pointer;list-style:none}
details.card>summary::-webkit-details-marker{display:none}
details.card>summary b{font-size:14px;font-weight:600;color:var(--cp-violet)}
details.card>summary::after{content:"";flex:none;margin-left:auto;width:28px;height:28px;border:1px solid var(--line-strong);border-radius:7px;background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M4 8h8' stroke='%236b6475' stroke-width='1.7' stroke-linecap='round'/%3E%3C/svg%3E") center/14px no-repeat}
details.card:not([open]){padding-bottom:0}
details.card:not([open])>summary{margin-bottom:0;border-bottom:0;border-radius:var(--radius)}
details.card:not([open])>summary::after{background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M4 8h8M8 4v8' stroke='%236b6475' stroke-width='1.7' stroke-linecap='round'/%3E%3C/svg%3E")}
details.card>summary:hover::after{border-color:var(--cp-aqua)}
/* Top bar menus (Versions, Settings): same look as the sidebar */
details.menu{position:relative}
details.menu>summary{position:relative;list-style:none}
details.menu>summary::-webkit-details-marker{display:none}
details.menu[open]>summary,details.menu>summary.active{color:var(--cp-aqua-light);border-color:var(--cp-aqua-light)}
.menu-dot{position:absolute;top:-4px;right:-4px;width:10px;height:10px;border-radius:50%;background:#f4c06a;box-shadow:0 0 0 2px var(--chrome)}
.menu-dot.bad{background:#ff8a7a}
/* Tooltips (the look of Bootstrap's): any element with data-tip. The first line is the
   heading; with data-tip-list="1" the other lines are a bulleted list. */
.nav-tip{position:fixed;z-index:60;max-width:300px;padding:6px 10px;background:#000;color:#fff;font-size:12.5px;font-weight:400;line-height:1.45;text-align:left;border-radius:6px;opacity:0;transition:opacity .15s linear;pointer-events:none;white-space:normal}
.nav-tip.show{opacity:.92}
.nav-tip::before{content:"";position:absolute;top:var(--ay,50%);width:0;height:0;margin-top:-6px;border:6px solid transparent}
.nav-tip.right::before{left:-12px;border-right-color:#000}
.nav-tip.left::before{right:-12px;border-left-color:#000}
.nav-tip b{display:block;font-weight:600}
.nav-tip ul{margin:2px 0 0;padding-left:16px}
.nav-tip li{margin:1px 0}
.menu-panel{position:absolute;right:0;top:calc(100% + 10px);z-index:40;width:280px;max-height:calc(100vh - var(--top) - 20px);overflow-y:auto;padding:8px;background:var(--chrome);border:1px solid rgba(255,255,255,.16);border-radius:10px;box-shadow:0 14px 40px rgba(0,0,0,.45)}
.menu .section{font-size:11px;font-weight:500;letter-spacing:.09em;text-transform:uppercase;color:rgba(255,255,255,.42);margin:8px 10px 6px;white-space:nowrap}
.menu .section:first-child{margin-top:4px}
.menu .item{display:flex;align-items:center;gap:13px;padding:7px 10px;margin-bottom:2px;border-radius:8px;color:var(--chrome-ink);font-size:14px;font-weight:600;text-decoration:none;white-space:nowrap}
.menu .item svg{width:18px;height:18px;flex:none;color:rgba(255,255,255,.5)}
.menu .item:hover{background:rgba(255,255,255,.06);color:#fff}
.menu .item:hover svg{color:#fff}
.menu .item.active{background:rgba(5,127,153,.24);color:#fff;box-shadow:inset 3px 0 0 var(--cp-aqua-light)}
.menu .item.active svg{color:var(--cp-aqua-light)}
.menu .count{margin-left:auto;background:var(--bad);color:#fff;border-radius:99px;font-size:11px;font-weight:600;padding:0 7px;line-height:18px}
.menu-sep{height:1px;margin:6px 4px;background:var(--chrome-line)}
.menu .ver{position:relative;display:flex;align-items:flex-start;gap:13px;padding:6px 10px;color:var(--chrome-ink);font-size:13px}
.menu .ver svg{width:18px;height:18px;flex:none;margin-top:2px;color:rgba(255,255,255,.5)}
.menu .ver .label{display:flex;flex-direction:column;min-width:0;line-height:1.35}
.menu .ver b{color:#fff;font-weight:600;white-space:nowrap}
.menu .ver small{font-size:11.5px;color:rgba(255,255,255,.55)}
.menu .ver small.warn{color:#f4c06a}
.menu .ver small.bad{color:#ff9a8c}
.menu .ver a,.menu .ver-note a{color:var(--cp-aqua-light)}
.menu .ver .dot{position:absolute;left:24px;top:4px;width:9px;height:9px;border-radius:50%;background:#f4c06a;box-shadow:0 0 0 2px var(--chrome)}
.menu .ver-note{margin:2px 10px 6px 41px;font-size:11.5px;line-height:1.4;color:rgba(255,255,255,.6)}
.menu .ver-form{margin:6px 10px 4px 41px}
.menu .ver-form .btn{width:100%;justify-content:center}
.menu .btn.menu-ghost{background:transparent;color:var(--chrome-ink);border-color:rgba(255,255,255,.2)}
.menu .btn.menu-ghost:hover{color:#fff;border-color:var(--cp-aqua-light)}
@media (max-width:600px){
	.topbar .btn-text{display:none}
	.menu-panel{position:fixed;right:10px;left:10px;width:auto;top:calc(var(--top) + 6px)}
}

/* Sites in the menu */
/* The site list scrolls by itself, with a thin scrollbar in the menu's colors: faint until
   the pointer is over the list. (Firefox and current Chrome/Edge use scrollbar-color;
   the ::-webkit-scrollbar rules are for older Chrome, Edge and Safari.) */
.side .site-nav{flex:1 1 auto;min-height:112px;overflow-y:auto;overscroll-behavior:contain;margin:2px -8px 0 0;padding-right:2px;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.14) transparent}
.side .site-nav:hover{scrollbar-color:rgba(111,211,232,.55) transparent}
.side .site-nav::-webkit-scrollbar{width:8px}
.side .site-nav::-webkit-scrollbar-track{background:transparent}
.side .site-nav::-webkit-scrollbar-thumb{background:rgba(255,255,255,.14);border-radius:8px}
.side .site-nav:hover::-webkit-scrollbar-thumb{background:rgba(111,211,232,.55)}
/* Short windows: tighter spacing, so the site list keeps room for at least three sites
   before the whole menu has to scroll. */
@media (max-height:860px){
	.side .item{padding:5px 10px}
	.side .section{margin:4px 10px 4px}
	.side .side-sites{padding-top:10px}
	.side .side-foot{padding-top:6px;padding-bottom:8px}
	.side .site-nav{min-height:96px}
}
.side .site-link{font-weight:500;font-size:13.5px}
.side .site-link .nav-ico{position:relative;flex:none;width:18px;height:18px}
.side .site-link img,.side .site-link .ltr{display:block;width:18px;height:18px;border-radius:4px;object-fit:contain}
.side .site-link .ltr{display:grid;place-items:center;background:rgba(255,255,255,.14);color:#fff;font-size:11px;font-weight:600;line-height:1}
.side .site-link .label{overflow:hidden;text-overflow:ellipsis;min-width:0}
.side .site-link .sdot{position:absolute;right:-3px;bottom:-3px;width:9px;height:9px;border-radius:50%;box-shadow:0 0 0 2px var(--chrome)}
.side .sdot.a0{background:#ff8a7a}.side .sdot.a1{background:#f4c06a}.side .sdot.a2{background:var(--cp-aqua-light)}.side .sdot.a3{background:#5fcf8c}
.side .site-link.hide{display:none}
.side .nav-none{margin:2px 10px 8px;font-size:12px;color:rgba(255,255,255,.5)}
/* One site, or the list of all sites */
#sites.one-site .all-only,#sites:not(.one-site) .one-only{display:none}
#sites:not(.one-site) .details-row{display:none}
#sites.one-site .site-group:not(.sel){display:none}
#sites.one-site .mover{display:none}
.back-all{font-size:14px;font-weight:600;color:var(--cp-violet);text-decoration:none}
.back-all:hover{color:var(--cp-aqua)}
a.site-open{color:inherit;text-decoration:none}
a.site-open:hover b{color:var(--cp-aqua);text-decoration:underline}
#sites.one-site a.site-open{pointer-events:none}

/* Sites table */
.table-card{padding:0}
.table-card .panel-hdr{margin:0}
/* The sites list: one row per site, built from divs that collapse in a fixed order as the
   card gets narrower (by the card's width, not the window's, so a wide menu and a phone both
   get a layout that fits). The header and every row share one grid (subgrid), so each column
   is as wide as its widest entry, like a table: a long version or lock note widens its column
   for every row instead of running into the next one, and the site column takes what is left.
   1. Full width: site | Software | Database | Lock | buttons, all on one line.
   2. Under 1030px: the buttons stack (Check on top, the unlock time and Unlock under it).
   3. Under 945px: the Software, Database and Lock badges stack too, under one Status heading.
   4. Under 640px: the badges move under the site name, side by side; the buttons stay right.
   Each step comes when the site's name, address and check line would otherwise start to wrap. */
.table-wrap{container-type:inline-size}
.sites-grid{display:grid;grid-template-columns:minmax(260px,1fr) fit-content(220px) fit-content(150px) fit-content(170px) fit-content(206px);column-gap:16px}
.sites-list,.site-group,.sites-head,.site-row{grid-column:1/-1;display:grid;grid-template-columns:subgrid}
.sites-head,.site-row{align-items:start;padding:0 16px}
.sites-head{padding-top:10px;padding-bottom:10px;border-bottom:1px solid var(--line);font-size:12.5px;font-weight:600;color:rgba(4,4,2,.62);white-space:nowrap}
.site-row{padding-top:14px;padding-bottom:14px}
.c-status{grid-column:span 3;display:grid;grid-template-columns:subgrid;align-items:start}
.c-site{min-width:0}
.sites-head .h-st{display:none}
.site-row .db{padding-top:2px}
.site-row .lk .small{margin-top:4px}
.sites-head .c-act{text-align:right}
.site-row .actions{display:flex;flex-wrap:wrap;justify-content:flex-end;align-content:flex-start;gap:6px}
.site-row .actions>form{display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;gap:6px;margin:0}
/* The unlock time and the Unlock button are one control: joined, with no gap between them. */
.site-row .actions>form.unlock-group{flex-wrap:nowrap;gap:0}
.unlock-group select{height:27px;box-sizing:border-box;padding:0 4px 0 8px;border-radius:7px 0 0 7px;border-right:0;background:#f6f4f8}
.unlock-group .btn{height:27px;box-sizing:border-box;border-radius:0 7px 7px 0}
.unlock-group .tip{display:flex}
.site-row.row-wp{box-shadow:inset 4px 0 0 var(--bad)}
#sites:not(.one-site) .site-group{border-bottom:1px solid var(--line)}
#sites:not(.one-site) .site-group:last-child{border-bottom:0}
#sites.one-site .site-row{border-bottom:1px solid var(--line)}
.details-row{grid-column:1/-1;min-width:0;padding:0 16px 14px}
@container (max-width:1029px){
	.sites-grid{grid-template-columns:minmax(260px,1fr) fit-content(220px) fit-content(150px) fit-content(170px) fit-content(118px)}
}
@container (max-width:944px){
	.sites-grid{grid-template-columns:minmax(220px,1fr) fit-content(220px) fit-content(118px)}
	.c-status{grid-column:auto;display:flex;flex-direction:column;align-items:flex-start;gap:6px}
	.sites-head .c-status>span{display:none}
	.sites-head .c-status>.h-st{display:inline}
	.site-row .db{padding-top:0}
	.site-row .db::before{content:"Database ";font-weight:600;color:rgba(4,4,2,.55)}
}
@container (max-width:639px){
	.sites-grid,.sites-list,.site-group{display:block}
	.sites-head{display:none}
	.site-row{grid-template-columns:minmax(0,1fr) fit-content(140px);column-gap:16px;row-gap:8px;padding:14px}
	.site-row>.c-site{grid-row:1;grid-column:1}
	.site-row>.c-status{grid-row:2;grid-column:1;flex-direction:row;flex-wrap:wrap;align-items:center;gap:6px 12px;width:auto}
	.site-row>.actions{grid-row:1/3;grid-column:2}
}
.site-cell{display:flex;align-items:flex-start;gap:10px}
.site-text{min-width:0}
.site-text a{overflow-wrap:anywhere}
/* Moving sites: up / grip / down beside each site's name */
.mover{flex:none;display:flex;flex-direction:column;align-items:center;margin:-5px 0 0 -8px}
.mover form{display:block;margin:0}
.mover button{display:grid;place-items:center;width:22px;height:16px;padding:0;border:0;border-radius:5px;background:transparent;color:#b3aabd;cursor:pointer}
.mover button svg{width:14px;height:14px}
.mover .grip{height:22px;cursor:grab;touch-action:none}
.mover button:hover,.mover button:focus-visible{color:var(--cp-aqua);background:#e8f4f7;outline:none}
.mover button:focus-visible{box-shadow:0 0 0 2px rgba(5,127,153,.45)}
.site-group:first-child .mv-up,.site-group:last-child .mv-down{visibility:hidden}
.site-group:only-child .mover,.sites-list.sorted .mover{display:none}
.site-group.dragging{background:#eef7f9}
.site-group.dragging .grip{color:var(--cp-aqua);cursor:grabbing}
body.row-drag,body.row-drag *{cursor:grabbing!important;user-select:none}
label.sort-by{display:flex;flex:none;align-items:center;gap:6px;margin:0 0 0 auto;font-size:12.5px;color:var(--muted)}
.table-card .panel-hdr>span.muted{flex:1 1 260px;min-width:0}
label.sort-by select{font-size:12.5px;padding:3px 6px}
#order-state{color:var(--good)}
#order-state.bad{color:var(--bad)}
.agent-up,form.inline.agent-up{display:block;margin-top:6px}
.warn{color:var(--warn)}
.site-ico{flex:none;width:24px;height:24px;margin-top:1px;border-radius:5px;object-fit:contain}
.site-ico.letter{display:inline-flex;align-items:center;justify-content:center;background:var(--cp-violet);color:#fff;font-size:13px;font-weight:600;line-height:1}
.badge{display:inline-block;padding:2px 11px;border-radius:99px;font-size:12px;font-weight:600;line-height:20px;color:#fff;background:var(--muted)}
.badge.cp{background:var(--cp-aqua)}
.badge.lock-locked{background:var(--good)}
.badge.wp,.badge.lock-none{background:var(--bad)}
.badge.wp-kept{background:var(--muted)}
.keep-wp{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:6px}
.badge.lock-partial,.badge.lock-unlocked{background:var(--warn)}
.actions form{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:6px}
.actions select{font-size:12px;padding:3px 6px}
.badge{white-space:nowrap}
.details-row details>summary{cursor:pointer;color:var(--cp-aqua);font-size:12.5px;font-weight:500;width:max-content}
.alerts{border-left:4px solid var(--bad);padding:4px 10px;margin-bottom:6px;font-size:13px}

/* Plugins box in a site's row */
.plugbox{border:1px solid var(--line);border-radius:10px;padding:8px 12px;margin:0 0 10px;background:#faf9fb;font-size:13px}
.plughead{display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;min-height:28px}
.plughead b{color:var(--cp-violet)}
.plughead .plugcheck{margin-left:auto}
summary.plughead,.details-row details>summary.plughead{cursor:pointer;list-style:none;width:auto;color:inherit;font-size:13px;font-weight:400}
summary.plughead::-webkit-details-marker{display:none}
summary.plughead::before{content:"";flex:none;width:16px;height:16px;margin-right:-4px;background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M6 4l4 4-4 4' fill='none' stroke='%23057f99' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/14px no-repeat;transition:transform .15s}
details.plugbox[open]>summary.plughead::before{transform:rotate(90deg)}
summary.plughead:hover b{color:var(--cp-aqua)}
summary.plughead:focus-visible{outline:2px solid var(--cp-aqua);outline-offset:2px;border-radius:6px}
.sites .details-row .plugtable{width:100%;border-collapse:collapse;margin-top:6px}
.sites .details-row .plugtable td{padding:6px 8px;border-top:1px solid var(--line);border-bottom:0;vertical-align:middle}
.plugtable td.right{text-align:right}
.tag{display:inline-block;margin-left:6px;padding:0 8px;border-radius:99px;font-size:11px;font-weight:500;line-height:18px;color:var(--cp-violet-2);background:#efe9f4;border:1px solid #ddd2e6;white-space:nowrap}
.tag.good{color:#fff;background:var(--good);border-color:var(--good)}
.tag.bad{color:#fff;background:var(--bad);border-color:var(--bad)}
.tag.warn{color:#fff;background:var(--warn);border-color:var(--warn)}
.plugtable tr.theme-idle td{opacity:.8}
.plugtable form{margin:0}
.nowrap{white-space:nowrap}

/* Tooltip (Lock badge) */
.tip{position:relative;display:inline-block;outline:none;cursor:help}
.tip:focus-visible .badge{box-shadow:0 0 0 3px rgba(5,127,153,.35)}
.tip-box{display:none;position:absolute;z-index:25;top:calc(100% + 9px);left:50%;transform:translateX(-50%);width:340px;padding:11px 13px;background:var(--chrome);color:#f1ecf4;border-radius:10px;box-shadow:0 12px 32px rgba(0,0,0,.35);font-size:12.5px;font-weight:400;line-height:1.45;text-align:left;white-space:normal}
.tip-box::before{content:"";position:absolute;top:-6px;left:50%;margin-left:-6px;border:6px solid transparent;border-top:0;border-bottom-color:var(--chrome)}
.tip:hover .tip-box,.tip:focus .tip-box,.tip:focus-within .tip-box{display:block}
.tip.tip-end .tip-box{left:auto;right:-10px;transform:none}
.tip.tip-end .tip-box::before{left:auto;right:22px;margin-left:0}
.tip-note{display:block;margin-top:6px;color:rgba(241,236,244,.65)}
.tip-box b{display:block;margin-bottom:6px;color:#fff;font-weight:600}
.tip-box ul{margin:0;padding:0;list-style:none}
.tip-box li{position:relative;padding-left:22px;margin:5px 0}
.tip-box li::before{content:"\2713";position:absolute;left:2px;top:0;font-weight:700;color:#5fd39a}
.tip-box li.no::before{content:"\2717";color:#ff8a7a}

/* Update window */
dialog.job{width:min(660px,94vw);padding:0;border:1px solid var(--line-strong);border-radius:var(--radius);box-shadow:0 24px 70px rgba(0,0,0,.5);color:var(--ink);background:var(--card);font-size:14px}
dialog.job::backdrop{background:rgba(20,8,28,.62)}
dialog.job .panel-hdr{margin:0}
dialog.ask{width:min(520px,94vw)}
dialog.ask form{margin:0}
dialog.ask h2{font-size:16px;line-height:1.35}
.ask-body{padding:14px 18px 4px;max-height:52vh;overflow:auto;white-space:pre-line;line-height:1.5;color:#3d3647}
.ask-body:empty{display:none}
dialog.ask .job-foot{gap:8px;justify-content:flex-end}
.job-body{padding:14px 18px 6px;height:min(420px,62vh);overflow:auto}
.job-steps,.job-steps .sub{list-style:none;margin:0;padding:0}
.job-steps li{position:relative;padding:4px 0 4px 26px}
.job-steps .sub{margin:4px 0 4px 2px;padding-left:6px;border-left:2px solid var(--line)}
.job-steps .sub li{font-size:13px;color:#3d3647}
.job-steps li::before{content:"";position:absolute;left:3px;top:8px;width:14px;height:14px;border-radius:50%;box-sizing:border-box}
.job-steps li.done::before,.job-steps li.ok::before{background:var(--good) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 14'%3E%3Cpath d='M3.5 7.2 6 9.6l4.6-5' stroke='%23fff' stroke-width='1.8' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/14px no-repeat}
.job-steps li.fail::before{background:var(--bad) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 14'%3E%3Cpath d='M4.5 4.5l5 5M9.5 4.5l-5 5' stroke='%23fff' stroke-width='1.8' stroke-linecap='round'/%3E%3C/svg%3E") center/14px no-repeat}
.job-steps li.now::before{border:2px solid var(--cp-aqua);border-right-color:transparent;animation:cpm-spin .8s linear infinite}
.job-steps li.info::before{background:var(--warn)}
.job-steps li.now{font-weight:600}
.job-steps .detail{font-weight:400;color:var(--muted);font-size:12.5px}
#job-log pre.log{margin-top:6px}
#job-log summary{cursor:pointer;color:var(--cp-aqua);font-size:12.5px;margin:8px 0}
.job-foot{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:12px 18px;border-top:1px solid var(--line);background:var(--card-hdr);border-radius:0 0 var(--radius) var(--radius)}
@keyframes cpm-spin{to{transform:rotate(360deg)}}

.downbox{border-left:4px solid var(--bad);background:#fcecea;border-radius:0 8px 8px 0;padding:8px 12px;margin-bottom:8px;font-size:13px}
.downbox .small{margin-top:4px}
.pk-table{width:100%;border-collapse:collapse;margin:8px 0 14px}
.pk-table th{text-align:left;font-size:12px;font-weight:500;color:var(--muted);padding:4px 8px}
.pk-table td{padding:8px;border-top:1px solid var(--line);vertical-align:middle}
.pk-table td.right{text-align:right}
.pk-table form{margin:0}
.pk-add{display:flex;flex-wrap:wrap;align-items:flex-end;gap:8px 10px;margin:6px 0}
.pk-add label{flex:1 1 260px;margin:0}
#login h3{margin:18px 0 6px}
#login h3:first-child{margin-top:0}
.pk-lost{margin-top:16px}
.pk-lost p{margin:4px 0 0}
.certbox{border-left:4px solid var(--warn);background:#fdf8ef;border-radius:0 8px 8px 0;padding:8px 12px;margin-bottom:8px;font-size:13px}
.certbox p{margin:4px 0}
.certbox dl{display:grid;grid-template-columns:max-content 1fr;gap:2px 12px;margin:6px 0}
.certbox dt{color:var(--muted)}
.certbox dd{margin:0}
.certbox .mono,.pin .mono{word-break:break-all}

/* Controls */
label{display:block;margin:10px 0}
input,select,textarea{font:inherit;color:var(--ink);background:#fff;border:1px solid #cfc8d7;border-radius:7px;padding:7px 10px}
input:focus,select:focus,textarea:focus{outline:2px solid rgba(5,127,153,.3);border-color:var(--cp-aqua)}
label input{display:block;width:100%;margin-top:4px}
textarea{width:100%}
.mono{font-family:Consolas,Menlo,monospace;font-size:12.5px}
.btn{display:inline-flex;align-items:center;gap:6px;font:inherit;font-size:13px;font-weight:500;line-height:1.35;padding:6px 12px;border-radius:7px;border:1px solid var(--line-strong);background:#fff;color:var(--ink);cursor:pointer;text-decoration:none;white-space:nowrap}
.btn svg{width:15px;height:15px}
.btn:hover{border-color:var(--cp-aqua);color:var(--cp-aqua)}
.btn.primary{background:var(--cp-aqua);border-color:var(--cp-aqua);color:#fff}
.btn.primary:hover{background:var(--cp-aqua-dark);color:#fff}
.btn.danger{background:var(--bad);border-color:var(--bad);color:#fff}
.btn.danger:hover{filter:brightness(.92);color:#fff}
.btn.ghost{background:transparent}
.btn.small{font-size:12px;padding:4px 9px}
.btn:disabled,.btn:disabled:hover{opacity:.45;cursor:not-allowed;filter:none}
form.inline{display:inline}
.muted{color:var(--muted)}
.small{font-size:12.5px}
.good{color:var(--good)}
.bad{color:var(--bad)}
/* Notices: tinted, with an icon and a dismiss button, so they don't look like the page's own panels */
.flash{background:#e8f4f7;color:var(--ink);border:1px solid #b5dbe4;border-radius:10px;padding:11px 16px;margin-bottom:14px}
.flash.good{background:#e9f6ee;border-color:#b6dfc5}
.flash.bad{background:#fcecea;border-color:#efbdb6}
.flash.notice{display:flex;align-items:flex-start;gap:12px;padding:12px 10px 12px 14px;animation:flash-in .25s ease-out;transition:opacity .2s,transform .2s}
.flash.notice.gone{opacity:0;transform:translateY(-6px)}
@keyframes flash-in{from{opacity:0;transform:translateY(-6px)}to{opacity:1;transform:none}}
.flash-ico{flex:none;display:inline-flex;width:22px;height:22px;border-radius:50%;background:var(--cp-aqua)}
.flash.good .flash-ico{background:var(--good)}
.flash.bad .flash-ico{background:var(--bad)}
.flash-ico svg{width:22px;height:22px}
.flash-body{flex:1;min-width:0;padding-top:1px}
.flash-x{flex:none;display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;margin:-3px 0 -3px 4px;padding:0;border:0;border-radius:7px;background:transparent;color:rgba(4,4,2,.55);cursor:pointer}
.flash-x svg{width:16px;height:16px}
.flash-x:hover{background:rgba(0,0,0,.07);color:var(--ink)}
.flash-x:focus-visible{outline:2px solid var(--cp-aqua);outline-offset:1px}
@media (prefers-reduced-motion:reduce){.flash.notice{animation:none;transition:none}}
.flash p{margin:0}
.flash ul{margin:6px 0 0;padding-left:20px;font-size:13px}
p.flash{margin:0 0 12px}
[hidden]{display:none !important}
#log pre.log{max-height:calc(100vh - 280px);margin:0}
pre.log{max-height:300px;overflow:auto;background:#f7f5f9;border:1px solid var(--line);border-radius:8px;padding:8px 10px;font-size:12px;white-space:pre-wrap}
.where-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:0 18px}
.where-grid ul{padding-left:18px;margin:4px 0}
.where-grid li{margin-bottom:4px}
.foot{text-align:center;margin-top:24px;color:var(--canvas-muted)}
.foot a{color:var(--cp-aqua-light)}

/* Setup and log-in pages */
body.plain{min-height:100vh;padding:36px 16px;background:linear-gradient(140deg,var(--cp-aqua) 0%,var(--cp-violet) 55%,var(--chrome) 100%) fixed}
.plain-brand{display:flex;justify-content:center;align-items:center;gap:10px;margin:8px 0 22px;color:#fff;font-size:21px;font-weight:600}
.plain-brand svg{width:44px;height:44px}
.card.narrow{max-width:420px;margin:0 auto}
.card.setup{max-width:660px;margin:0 auto}
fieldset{border:1px solid var(--line);border-radius:10px;padding:10px 14px;margin:0 0 14px}
legend{font-weight:600;color:var(--cp-violet);padding:0 6px}
label.choice{display:block;margin:8px 0}
label.choice input{display:inline;width:auto;margin:0 8px 0 0;vertical-align:-2px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
.grid label input,fieldset label > input.mono,fieldset select{display:block;width:100%;margin-top:4px}
</style>
</head>
<?php if ( $GLOBALS['cpm_shell'] ) : ?>
<body class="shell">
<script>try{if(localStorage.getItem('cpm-side-mini')==='1'){document.body.classList.add('side-mini');}var cpmW=+localStorage.getItem('cpm-side-w');if(cpmW>=180&&cpmW<=2000){document.documentElement.style.setProperty('--side',cpmW+'px');}}catch(e){}</script>
<aside class="side" aria-label="Menu">
	<a class="brand" href="./"><span class="mark"><?php echo cpm_logo(); ?></span><span class="name">Classic Command</span></a>
	<button type="button" class="icon-btn side-close" id="side-close" aria-label="Close the menu" title="Close the menu"><?php echo cpm_icon( 'close' ); ?></button>
	<?php // Only the list of sites scrolls; the rest of the menu stays put. ?>
	<nav class="side-sites" aria-label="Sites">
		<?php
		$nav_sel = isset( $opts['selected'] ) ? (string) $opts['selected'] : '';
		$nav_url = isset( $opts['page_url'] ) ? (string) $opts['page_url'] : './';
		?>
		<div class="section">Sites</div>
		<?php $nav_view = isset( $opts['view'] ) ? (string) $opts['view'] : 'sites'; ?>
		<a class="item site-all<?php echo ( '' === $nav_sel && 'sites' === $nav_view ) ? ' active' : ''; ?>" href="<?php echo h( $nav_url ); ?>" data-site="" title="All sites"><?php echo cpm_icon( 'sites' ); ?><span class="label">All sites</span><?php if ( ! empty( $opts['alerts'] ) ) : ?><span class="count" title="Alerts"><?php echo (int) $opts['alerts']; ?></span><?php endif; ?></a>
		<?php if ( isset( $opts['site_nav'] ) ) : ?>
			<div class="site-nav" id="site-nav">
			<?php foreach ( $opts['site_nav'] as $n ) :
				$ltr = function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $n['label'], 0, 1, 'UTF-8' ), 'UTF-8' ) : strtoupper( substr( $n['label'], 0, 1 ) );
				?>
				<a class="item site-link<?php echo $n['id'] === $nav_sel ? ' active' : ''; ?>" href="?site=<?php echo h( rawurlencode( $n['id'] ) ); ?>" data-site="<?php echo h( $n['id'] ); ?>" data-tip="<?php echo h( $n['label'] . "\n" . ( $n['tip'] ? implode( "\n", $n['tip'] ) : 'Everything fine' ) ); ?>" data-tip-list="<?php echo $n['tip'] ? '1' : '0'; ?>"<?php echo $n['id'] === $nav_sel ? ' aria-current="page"' : ''; ?>>
					<span class="nav-ico"><?php if ( 0 === strpos( $n['icon'], 'data:image/' ) ) : ?><img src="<?php echo h( $n['icon'] ); ?>" alt="" width="18" height="18"><?php else : ?><span class="ltr" aria-hidden="true"><?php echo h( $ltr ); ?></span><?php endif; ?><span class="sdot a<?php echo (int) $n['attn']; ?>" aria-hidden="true"></span></span>
					<span class="label"><?php echo h( $n['label'] ); ?></span>
					<?php if ( $n['alerts'] ) : ?><span class="count" title="Alerts"><?php echo (int) $n['alerts']; ?></span><?php endif; ?>
				</a>
			<?php endforeach; ?>
			<div class="nav-none label" id="site-nav-none" hidden>No site matches the search.</div>
			</div>
		<?php endif; ?>
	</nav>
	<?php // Adding a site belongs with the sites; everything else about the manager is in the top bar. ?>
	<div class="side-foot">
		<a class="item<?php echo 'add' === $nav_view ? ' active' : ''; ?>" href="?view=add" data-view-link="add" title="Add a site"<?php echo 'add' === $nav_view ? ' aria-current="page"' : ''; ?>><?php echo cpm_icon( 'add' ); ?><span class="label">Add a site</span></a>
		<div class="side-ver label">Classic Command Manager v<?php echo h( CPM_VERSION ); ?></div>
	</div>
</aside>
<div class="side-backdrop" id="side-backdrop" aria-hidden="true"></div>
<div class="side-resize" id="side-resize" role="separator" aria-orientation="vertical" aria-label="Menu width" aria-valuemin="180" tabindex="0" title="Drag to change the menu width (or use the left and right arrow keys). Double-click for the standard width."></div>
<div class="wrap">
	<header class="topbar">
		<button type="button" class="icon-btn" id="side-toggle" aria-label="Show or hide the menu" title="Show or hide the menu"><?php echo cpm_icon( 'toggle' ); ?></button>
		<label class="search"><?php echo cpm_icon( 'search' ); ?><input id="site-search" type="search" placeholder="Search sites" autocomplete="off" aria-label="Search sites"><kbd>/</kbd></label>
		<div class="right">
			<form method="post" class="inline js-each-site" data-title="Checking all sites" data-sites="<?php echo h( cpm_site_labels_json() ); ?>"><input type="hidden" name="csrf" value="<?php echo h( cpm_csrf() ); ?>"><button class="btn on-dark" name="action" value="refresh_all"><?php echo cpm_icon( 'refresh' ); ?><span class="btn-text">Check all sites</span></button></form>
			<?php if ( ! empty( $opts['versions'] ) ) :
				$v     = $opts['versions'];
				$rel   = $v['release'];
				$mr    = $v['mrel'];
				$tst   = $mr && ! empty( $mr['local'] );
				$v_new = ! empty( $v['m_avail'] );
				?>
			<details class="menu" id="menu-updates">
				<summary class="btn on-dark" title="<?php echo $v_new ? 'A manager update is available' : 'ClassicPress and manager versions'; ?>"><?php echo cpm_icon( 'tag' ); ?><span class="btn-text">Versions</span><?php if ( $v_new ) : ?><span class="menu-dot" aria-hidden="true"></span><?php endif; ?></summary>
				<div class="menu-panel">
					<div class="vers">
						<div class="section">Versions</div>
						<div class="ver" title="<?php echo h( $rel ? 'Newest ClassicPress release on GitHub' . ( $rel['wp'] ? '; it reports WordPress ' . $rel['wp'] : '' ) . '. Checked ' . cpm_when( $rel['checked'] ) . '.' : (string) $v['rel_err'] ); ?>">
							<?php echo cpm_icon( 'tag' ); ?>
							<span class="label">
								<?php if ( $rel ) : ?>
									<b>ClassicPress <?php echo h( $rel['version'] ); ?></b>
									<small>latest release<?php if ( $rel['notes_url'] ) : ?> &middot; <a href="<?php echo h( $rel['notes_url'] ); ?>" target="_blank" rel="noopener">notes</a><?php endif; ?></small>
								<?php else : ?>
									<b>ClassicPress</b><small class="bad">release check failed</small>
								<?php endif; ?>
							</span>
						</div>
						<div class="ver" title="<?php echo h( ( $mr ? 'This manager, and the newest release in ' . cpm_update_source_label() . ( ! empty( $mr['checked'] ) ? '. Checked ' . cpm_when( $mr['checked'] ) : '' ) . '.' : (string) $v['mrel_err'] ) . ( $v['git'] ? ' This is a git checkout, so it updates with git pull.' : '' ) ); ?>">
							<?php echo cpm_icon( 'server' ); ?>
							<?php if ( $v['m_avail'] ) : ?><span class="dot" aria-hidden="true"></span><?php endif; ?>
							<span class="label">
								<b>Classic Command Manager <?php echo h( CPM_VERSION ); ?></b>
								<?php if ( $v['m_avail'] ) : ?>
									<small class="warn"><?php echo h( $mr['version'] . ' available' . ( $tst ? ' (test folder)' : '' ) ); ?></small>
								<?php elseif ( $mr && $mr['version'] ) : ?>
									<small><?php echo $tst ? 'up to date (test folder)' : 'up to date'; ?></small>
								<?php elseif ( $mr ) : ?>
									<small><?php echo $tst ? 'no test release in the folder yet' : 'no release published yet'; ?></small>
								<?php else : ?>
									<small class="bad">update check failed</small>
								<?php endif; ?>
								<?php // Only worth saying when there's something to update to (it's why there's no Update button). ?>
								<?php if ( $v['git'] && $v['m_avail'] ) : ?><small>git checkout: update with git pull</small><?php endif; ?>
							</span>
						</div>
						<?php if ( $v['m_avail'] ) : ?>
							<?php if ( $v['m_block'] && ! $v['git'] ) : ?>
								<div class="ver-note label"><?php echo h( $v['m_block'] ); ?></div>
							<?php elseif ( ! $v['m_block'] && ( '' === $mr['zip'] || '' === $mr['sig'] ) ) : ?>
								<div class="ver-note label">That release has no signed package attached, so it can&rsquo;t be installed from here.</div>
							<?php elseif ( ! $v['m_block'] ) : ?>
								<form method="post" class="js-job ver-form" data-action="manager_update" data-title="<?php echo h( 'Updating Classic Command to ' . $mr['version'] ); ?>" data-confirm="<?php echo h( json_encode( 'Update Classic Command from ' . CPM_VERSION . ' to ' . $mr['version'] . ( $tst ? ' (test release from ' . cpm_update_folder() . ')' : '' ) . "?\n\nThe download is checked against the release key this manager trusts and every PHP file is checked for errors before anything changes. The current files are backed up; config.php and the data folder aren't touched. If the new version doesn't load, the old one goes back. Afterwards, sites offer Update agent if the agent changed." ) ); ?>">
									<input type="hidden" name="csrf" value="<?php echo h( $v['csrf'] ); ?>">
									<input type="hidden" name="site" value="manager">
									<button class="btn small primary" name="action" value="manager_update">Update to <?php echo h( $mr['version'] ); ?></button>
								</form>
							<?php endif; ?>
							<?php if ( ! empty( $mr['url'] ) ) : ?><div class="ver-note label"><a href="<?php echo h( $mr['url'] ); ?>" target="_blank" rel="noopener">What&rsquo;s new in <?php echo h( $mr['version'] ); ?></a></div><?php endif; ?>
						<?php endif; ?>
						<form method="post" class="ver-form">
							<input type="hidden" name="csrf" value="<?php echo h( $v['csrf'] ); ?>">
							<button class="btn small menu-ghost" name="action" value="release" title="Check GitHub for new ClassicPress and manager releases"><?php echo cpm_icon( 'refresh' ); ?><span class="label">Check for updates</span></button>
						</form>
					</div>
				</div>
			</details>
			<?php endif; ?>
			<?php
			// Manager pages and tools, behind the gear. "Add a site" stays in the sidebar with the sites.
			$set_items = array(
				'where'      => array( 'server', 'Where this runs', 'Where this manager runs' ),
				'protection' => array( 'shield', 'Protection settings', 'Protection settings' ),
				'login'      => array( 'key', 'Login and passkeys', 'Login and passkeys' ),
				'log'        => array( 'log', 'Manager log', 'Manager log' ),
			);
			$set_on   = isset( $set_items[ $nav_view ] );
			$set_warn = ! empty( $opts['where_warn'] );
			?>
			<details class="menu" id="menu-settings">
				<summary class="btn on-dark<?php echo $set_on ? ' active' : ''; ?>" data-views="<?php echo h( implode( ' ', array_keys( $set_items ) ) ); ?>" title="<?php echo $set_warn ? 'Where this runs needs attention' : 'Manager settings and tools'; ?>"><?php echo cpm_icon( 'gear' ); ?><span class="btn-text">Settings</span><?php if ( $set_warn ) : ?><span class="menu-dot bad" aria-hidden="true"></span><?php endif; ?></summary>
				<div class="menu-panel">
					<div class="section">Manager</div>
					<?php foreach ( $set_items as $nv => $ni ) : ?>
						<a class="item<?php echo $nv === $nav_view ? ' active' : ''; ?>" href="?view=<?php echo h( $nv ); ?>" data-view-link="<?php echo h( $nv ); ?>" title="<?php echo h( $ni[2] ); ?>"<?php echo $nv === $nav_view ? ' aria-current="page"' : ''; ?>><?php echo cpm_icon( $ni[0] ); ?><span class="label"><?php echo h( $ni[1] ); ?></span><?php if ( 'where' === $nv && $set_warn ) : ?><span class="count" title="Needs attention">!</span><?php endif; ?></a>
					<?php endforeach; ?>
					<div class="section">Tools</div>
					<a class="item" href="?download=agent" title="Download agent plugin"><?php echo cpm_icon( 'download' ); ?><span class="label">Agent plugin</span></a>
					<a class="item" href="https://github.com/DannyCarlton/ClassicCommand#readme" target="_blank" rel="noopener" title="README on GitHub"><?php echo cpm_icon( 'help' ); ?><span class="label">Help (README)</span></a>
					<div class="menu-sep"></div>
					<a class="item" href="?logout=1" title="Log out"><?php echo cpm_icon( 'logout' ); ?><span class="label">Log out</span></a>
				</div>
			</details>
		</div>
	</header>
	<main>
<?php else : ?>
<body class="plain">
<div class="plain-brand"><?php echo cpm_logo(); ?>Classic Command</div>
<?php endif; ?>
<?php
}

function cpm_page_end() {
	if ( empty( $GLOBALS['cpm_shell'] ) ) {
		echo "\n</body>\n</html>\n";
		return;
	}
	?>
	</main>
</div>
<dialog id="ask-dialog" class="job ask" aria-labelledby="ask-title">
	<form method="dialog">
		<div class="panel-hdr"><h2 id="ask-title">Are you sure?</h2></div>
		<div class="ask-body" id="ask-text"></div>
		<div class="job-foot"><button class="btn" value="no" id="ask-no">Cancel</button><button class="btn primary" value="yes" id="ask-yes">OK</button></div>
	</form>
</dialog>
<dialog id="job-dialog" class="job" aria-labelledby="job-title">
	<div class="panel-hdr"><h2 id="job-title">Working</h2></div>
	<div class="job-body">
		<ol id="job-steps" class="job-steps"></ol>
		<div id="job-log"></div>
	</div>
	<div class="job-foot"><span id="job-state" class="small muted"></span><button type="button" class="btn primary" id="job-close" disabled>Close</button></div>
</dialog>
<script>
(function () {
	var body = document.body;
	// Confirmations. A form with data-confirm asks in a popup (not the browser's alert box)
	// before it is sent. The question is the text up to the first blank line (or the first
	// "? "); the rest is the explanation. On Yes the form is sent again, through the same
	// button, so the progress window and the button's name and value still work.
	var ask = document.getElementById('ask-dialog');
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form.hasAttribute || !form.hasAttribute('data-confirm')) { return; }
		if (form.cpmConfirmed) { form.cpmConfirmed = false; return; }
		if (!ask || !ask.showModal) {
			if (!window.confirm(JSON.parse(form.getAttribute('data-confirm')))) { e.preventDefault(); e.stopImmediatePropagation(); }
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		var text = String(JSON.parse(form.getAttribute('data-confirm')));
		var blank = String.fromCharCode(10, 10), cut = text.indexOf(blank), head = text, rest = '';
		if (cut > 0) { head = text.slice(0, cut); rest = text.slice(cut + 2); } else {
			cut = text.indexOf('? ');
			if (cut > 0) { head = text.slice(0, cut + 1); rest = text.slice(cut + 2); }
		}
		var by = e.submitter || form.querySelector('button:not([type=button]),input[type=submit]');
		var yes = document.getElementById('ask-yes');
		var label = by ? String(by.innerText || by.value || '').trim() : '';
		if (label.slice(-11) === ' (optional)') { label = label.slice(0, -11); }
		document.getElementById('ask-title').textContent = head;
		document.getElementById('ask-text').textContent = rest.trim();
		yes.textContent = label && label.length <= 40 ? label : 'OK';
		yes.className = 'btn ' + ((by && by.classList.contains('danger')) || /^(Remove|Stop trusting|Convert) /.test(text) ? 'danger' : 'primary');
		ask.returnValue = '';
		ask.onclose = function () {
			if (ask.returnValue !== 'yes') { return; }
			form.cpmConfirmed = true;
			if (form.requestSubmit) { form.requestSubmit(by && by.form === form ? by : undefined); return; }
			if (by && by.name) {
				var keep = document.createElement('input');
				keep.type = 'hidden'; keep.name = by.name; keep.value = by.value;
				form.appendChild(keep);
			}
			form.submit();
		};
		ask.showModal();
		document.getElementById('ask-no').focus();
	}, true);
	var toggle = document.getElementById('side-toggle');
	var small = function () { return window.matchMedia('(max-width: 900px)').matches; };
	var closeSide = function () { body.classList.remove('side-open'); };
	document.getElementById('side-close').addEventListener('click', function () { closeSide(); toggle.focus(); });
	document.getElementById('side-backdrop').addEventListener('click', closeSide);
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && body.classList.contains('side-open')) { closeSide(); toggle.focus(); }
	});
	toggle.addEventListener('click', function () {
		if (small()) { body.classList.toggle('side-open'); return; }
		var mini = body.classList.toggle('side-mini');
		try { localStorage.setItem('cpm-side-mini', mini ? '1' : '0'); } catch (e) {}
	});
	// Panels and plugin lists remember being opened or closed. Until you choose,
	// the page decides (a panel with a warning starts open; plugin lists start closed).
	document.querySelectorAll('details[data-fold]').forEach(function (d) {
		var key = 'cpm-fold-' + d.getAttribute('data-fold');
		try {
			var v = localStorage.getItem(key);
			if (v === 'open' || v === 'closed') { d.open = v === 'open'; }
		} catch (e) {}
		d.addEventListener('toggle', function () {
			try { localStorage.setItem(key, d.open ? 'open' : 'closed'); } catch (e) {}
		});
	});
	// One page at a time in the main column: the sites (all of them, or one), or a manager
	// page (?view=where, add, protection or log). The menu switches pages without reloading;
	// the address keeps the page, so reloads, forms and Back stay on it.
	var shown = document.querySelector('main .view:not([hidden])');
	var current = shown ? shown.getAttribute('data-view') : 'sites';
	var setView = function (v) {
		var title = '';
		document.querySelectorAll('main .view').forEach(function (el) {
			var on = el.getAttribute('data-view') === v;
			el.hidden = !on;
			if (on && el.getAttribute('data-title')) { title = el.getAttribute('data-title'); }
		});
		document.querySelectorAll('.menu summary[data-views]').forEach(function (sm) {
			sm.classList.toggle('active', (' ' + sm.getAttribute('data-views') + ' ').indexOf(' ' + v + ' ') > -1);
		});
		document.querySelectorAll('.side a[data-view-link], .menu a[data-view-link]').forEach(function (a) {
			var on = a.getAttribute('data-view-link') === v;
			a.classList.toggle('active', on);
			if (on) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
		});
		if (title) { document.title = title + ' · Classic Command'; }
		current = v;
	};
	var showView = function (v, push) {
		setView(v);
		document.querySelectorAll('.side [data-site]').forEach(function (a) {
			a.classList.remove('active');
			a.removeAttribute('aria-current');
		});
		if (push) { history.pushState({ view: v }, '', location.pathname + '?view=' + encodeURIComponent(v)); }
		window.scrollTo(0, 0);
	};
	document.addEventListener('click', function (e) {
		var a = e.target.closest ? e.target.closest('a[data-view-link]') : null;
		if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) { return; }
		e.preventDefault();
		body.classList.remove('side-open');
		closeMenus();
		showView(a.getAttribute('data-view-link'), true);
	});
	// Tooltips for elements with data-tip (the sites in the menu): shown beside the element,
	// on the right if there's room, kept inside the window, with the arrow on the element.
	var tip = document.createElement('div');
	tip.className = 'nav-tip';
	tip.id = 'cpm-tip';
	tip.setAttribute('role', 'tooltip');
	body.appendChild(tip);
	var tipFor = null;
	var tipShow = function (el) {
		var lines = (el.getAttribute('data-tip') || '').split('\n');
		tip.textContent = '';
		var head = document.createElement('b');
		head.textContent = lines.shift();
		tip.appendChild(head);
		if (el.getAttribute('data-tip-list') === '1') {
			var ul = document.createElement('ul');
			lines.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
			tip.appendChild(ul);
		} else if (lines.length) {
			tip.appendChild(document.createTextNode(lines.join(' ')));
		}
		tip.classList.remove('show', 'left', 'right');
		tip.style.left = '0px'; tip.style.top = '0px';
		var r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight, gap = 10;
		var right = r.right + gap + w <= window.innerWidth - 8;
		var x = right ? r.right + gap : Math.max(8, r.left - gap - w);
		var mid = r.top + r.height / 2;
		var y = Math.min(Math.max(8, mid - h / 2), window.innerHeight - h - 8);
		tip.style.left = x + 'px';
		tip.style.top = y + 'px';
		tip.style.setProperty('--ay', Math.min(Math.max(10, mid - y), h - 10) + 'px');
		tip.classList.add(right ? 'right' : 'left', 'show');
		el.setAttribute('aria-describedby', 'cpm-tip');
		tipFor = el;
	};
	var tipHide = function () {
		tip.classList.remove('show');
		if (tipFor) { tipFor.removeAttribute('aria-describedby'); tipFor = null; }
	};
	document.addEventListener('mouseover', function (e) {
		if (body.classList.contains('side-resizing')) { return; }
		var el = e.target.closest ? e.target.closest('[data-tip]') : null;
		if (el && el !== tipFor) { tipShow(el); } else if (!el && tipFor) { tipHide(); }
	});
	document.addEventListener('focusin', function (e) {
		var el = e.target.closest ? e.target.closest('[data-tip]') : null;
		if (el) { tipShow(el); } else { tipHide(); }
	});
	document.addEventListener('mouseout', function (e) { if (!e.relatedTarget) { tipHide(); } });
	document.addEventListener('focusout', tipHide);
	document.addEventListener('scroll', tipHide, true);
	window.addEventListener('blur', tipHide);
	// Menu width: drag the handle on the menu's right edge (or focus it and use the arrow
	// keys); double-click for the standard width. Each browser remembers its own width.
	var grip = document.getElementById('side-resize');
	if (grip) {
		var root = document.documentElement;
		var sideW = function () { return document.querySelector('.side').getBoundingClientRect().width; };
		// Up to half the window, always leaving at least 480px for the main column (the sites
		// table stacks its columns when it gets narrow), and never less than the standard 250px.
		var maxW = function () { return Math.max(250, Math.min(Math.round(window.innerWidth / 2), window.innerWidth - 480)); };
		var setW = function (w, save) {
			w = Math.round(Math.min(maxW(), Math.max(180, w)));
			grip.setAttribute('aria-valuemax', maxW());
			root.style.setProperty('--side', w + 'px');
			grip.setAttribute('aria-valuenow', w);
			if (save) { try { localStorage.setItem('cpm-side-w', String(w)); } catch (e) {} }
		};
		// A width saved on a bigger window is narrowed to fit this one (without changing what's saved).
		var fitW = function () {
			var saved = 0;
			try { saved = +localStorage.getItem('cpm-side-w'); } catch (e) {}
			if (saved) { setW(saved, false); } else { grip.setAttribute('aria-valuenow', Math.round(sideW())); }
		};
		fitW();
		window.addEventListener('resize', fitW);
		grip.addEventListener('pointerdown', function (e) {
			if (e.button !== 0) { return; }
			e.preventDefault();
			tipHide();
			grip.setPointerCapture(e.pointerId);
			body.classList.add('side-resizing');
		});
		grip.addEventListener('pointermove', function (e) {
			if (body.classList.contains('side-resizing')) { setW(e.clientX, false); }
		});
		var endDrag = function () {
			if (!body.classList.contains('side-resizing')) { return; }
			body.classList.remove('side-resizing');
			setW(sideW(), true);
		};
		grip.addEventListener('pointerup', endDrag);
		grip.addEventListener('pointercancel', endDrag);
		grip.addEventListener('dblclick', function () {
			root.style.removeProperty('--side');
			try { localStorage.removeItem('cpm-side-w'); } catch (e) {}
			grip.setAttribute('aria-valuenow', Math.round(sideW()));
		});
		grip.addEventListener('keydown', function (e) {
			var step = e.shiftKey ? 40 : 10;
			if (e.key === 'ArrowLeft') { setW(sideW() - step, true); e.preventDefault(); }
			if (e.key === 'ArrowRight') { setW(sideW() + step, true); e.preventDefault(); }
		});
	}
	// Top bar menus: one open at a time; a click outside or Esc closes them.
	var closeMenus = function (keep) {
		document.querySelectorAll('details.menu[open]').forEach(function (d) {
			if (d !== keep) { d.open = false; }
		});
	};
	document.querySelectorAll('details.menu').forEach(function (d) {
		d.addEventListener('toggle', function () { if (d.open) { closeMenus(d); } });
	});
	document.addEventListener('click', function (e) {
		if (!e.target.closest || !e.target.closest('details.menu')) { closeMenus(); }
	});
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape') { return; }
		var open = document.querySelector('details.menu[open]');
		if (open) { open.open = false; open.querySelector('summary').focus(); }
	});
	// Bookmarks from before 1.3.3 end in #where, #add, #protection or #log: open that page.
	if (/^#(where|add|protection|log)$/.test(location.hash)) {
		var hv = location.hash.slice(1);
		history.replaceState(null, '', location.pathname + '?view=' + hv);
		showView(hv, false);
	} else if (location.hash) {
		history.replaceState(null, '', location.pathname + location.search);
	}
	// Dismiss a notice.
	document.addEventListener('click', function (e) {
		var x = e.target.closest ? e.target.closest('.flash-x') : null;
		if (!x) { return; }
		var n = x.closest('.flash');
		n.classList.add('gone');
		setTimeout(function () { n.remove(); }, 200);
	});
	// Search filters the sites table; "/" jumps to it, Esc clears it.
	var q = document.getElementById('site-search');
	q.addEventListener('input', function () {
		var v = q.value.toLowerCase().trim();
		document.querySelectorAll('.sites-list .site-group').forEach(function (g) {
			var row = g.querySelector('.site-row');
			g.style.display = !v || row.textContent.toLowerCase().indexOf(v) > -1 ? '' : 'none';
		});
	});
	// One site at a time. The menu lists every site; clicking one (or a site's name in the
	// list) shows only that site with its details, and "All sites" goes back to the list.
	// The address carries ?site=ID, so reloads, forms and Back keep the same view.
	var sitesCard = document.getElementById('sites');
	var siteNav = document.getElementById('site-nav');
	var showSite = function (id, push) {
		setView('sites');
		if (!sitesCard) { return; }
		var found = false;
		sitesCard.querySelectorAll('.site-group').forEach(function (g) {
			var on = !!id && g.getAttribute('data-id') === id;
			g.classList.toggle('sel', on);
			if (on) { found = true; }
		});
		if (!found) { id = ''; }
		sitesCard.classList.toggle('one-site', !!id);
		document.querySelectorAll('.side [data-site]').forEach(function (a) {
			var on = a.getAttribute('data-site') === id;
			a.classList.toggle('active', on);
			if (on && id) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); }
		});
		if (push) {
			history.pushState({ site: id }, '', location.pathname + (id ? '?site=' + encodeURIComponent(id) : ''));
		}
		window.scrollTo(0, 0);
		navShow(true);
	};
	// Keep the selected site in view in the sidebar's scrolling list.
	var navShow = function (smooth) {
		if (!siteNav) { return; }
		var a = siteNav.querySelector('a.active[data-site]');
		if (!a) { return; }
		var r = a.getBoundingClientRect(), n = siteNav.getBoundingClientRect(), by = 0;
		if (r.top < n.top) { by = r.top - n.top - 6; } else if (r.bottom > n.bottom) { by = r.bottom - n.bottom + 6; }
		if (by) { siteNav.scrollBy({ top: by, behavior: smooth ? 'smooth' : 'auto' }); }
	};
	navShow(false);
	document.addEventListener('click', function (e) {
		var a = e.target.closest ? e.target.closest('a[data-site]') : null;
		if (!a || !sitesCard || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) { return; }
		e.preventDefault();
		body.classList.remove('side-open');
		if (q.value) { q.value = ''; q.dispatchEvent(new Event('input')); }
		showSite(a.getAttribute('data-site'), true);
	});
	window.addEventListener('popstate', function () {
		var m = /[?&]site=([^&]*)/.exec(location.search);
		var w = /[?&]view=([a-z]+)/.exec(location.search);
		if (w && !m) { showView(w[1], false); } else { showSite(m ? decodeURIComponent(m[1]) : '', false); }
	});
	// Searching goes back to the list and filters the menu's sites too.
	q.addEventListener('input', function () {
		var v = q.value.toLowerCase().trim();
		if (v && (current !== 'sites' || (sitesCard && sitesCard.classList.contains('one-site')))) { showSite('', true); }
		if (!siteNav) { return; }
		var any = false;
		siteNav.querySelectorAll('.site-link').forEach(function (a) {
			var hit = !v || a.textContent.toLowerCase().indexOf(v) > -1;
			a.classList.toggle('hide', !hit);
			if (hit) { any = true; }
		});
		document.getElementById('site-nav-none').hidden = any;
	});
	// The menu's list follows the list's order: after a drag, an arrow move, or a "Show" change.
	if (sitesCard && siteNav) {
		var tbl = sitesCard.querySelector('.sites-list');
		var none = document.getElementById('site-nav-none');
		var syncNav = function () {
			tbl.querySelectorAll('.site-group').forEach(function (g) {
				var a = siteNav.querySelector('.site-link[data-site="' + (window.CSS && CSS.escape ? CSS.escape(g.getAttribute('data-id')) : g.getAttribute('data-id')) + '"]');
				if (a) { siteNav.insertBefore(a, none); }
			});
		};
		new MutationObserver(syncNav).observe(tbl, { childList: true });
		syncNav();
	}
	document.addEventListener('keydown', function (e) {
		var tag = document.activeElement ? document.activeElement.tagName : '';
		if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(tag)) { e.preventDefault(); q.focus(); }
		if (e.key === 'Escape' && document.activeElement === q) { q.value = ''; q.dispatchEvent(new Event('input')); q.blur(); }
	});

	// Site order. Each site is its own .site-group (its row plus its details). Drag the grip,
	// or focus it and use the arrow keys, or click the small up/down arrows; the order is
	// saved in the manager's storage. "Show" only changes the view, and is remembered here.
	var table = document.querySelector('.sites-list');
	if (table) {
		var groups = function () { return Array.prototype.slice.call(table.querySelectorAll('.site-group')); };
		var idsNow = function () { return groups().map(function (g) { return g.getAttribute('data-id'); }); };
		var saved = idsNow();
		var sortSel = document.getElementById('site-sort');
		var orderState = document.getElementById('order-state');
		var csrfIn = document.querySelector('input[name=csrf]');
		var custom = function () { return !sortSel || sortSel.value === 'custom'; };
		var say = function (text, bad) {
			if (!orderState) { return; }
			orderState.textContent = text;
			orderState.className = 'small' + (bad ? ' bad' : '');
			clearTimeout(say.t);
			if (!bad) { say.t = setTimeout(function () { orderState.textContent = ''; }, 2500); }
		};
		var saveTimer = null;
		var saveOrder = function () {
			var ids = idsNow();
			if (ids.join(',') === saved.join(',')) { return; }
			var before = saved;
			saved = ids;
			var data = new FormData();
			data.append('csrf', csrfIn ? csrfIn.value : '');
			data.append('action', 'reorder');
			data.append('order', ids.join(','));
			fetch(location.pathname, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-CPM-Ajax': '1' } })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					if (!res || !res.done) { throw new Error('no answer from the manager'); }
					if (res.error) { throw new Error(res.error); }
					say('Order saved.');
				})
				.catch(function (err) {
					saved = before;
					say('The new order wasn’t saved (' + err.message + '). Reload the page to see the saved order.', true);
				});
		};
		var queueSave = function () { clearTimeout(saveTimer); saveTimer = setTimeout(saveOrder, 400); };
		// Move a site one place; false at the top or bottom.
		var step = function (g, dir) {
			var other = dir < 0 ? g.previousElementSibling : g.nextElementSibling;
			if (!other || !other.classList.contains('site-group')) { return false; }
			table.insertBefore(dir < 0 ? g : other, dir < 0 ? other : g);
			return true;
		};

		table.querySelectorAll('form.move-form').forEach(function (f) {
			f.addEventListener('submit', function (e) {
				e.preventDefault();
				if (!custom()) { return; }
				var g = f.closest('.site-group');
				if (step(g, f.querySelector('[name=dir]').value === 'up' ? -1 : 1)) {
					// At the top or bottom this arrow hides; keep the keyboard on the grip.
					var b = f.querySelector('button');
					if (getComputedStyle(b).visibility === 'hidden') { g.querySelector('.grip').focus(); }
					g.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
					queueSave();
				}
			});
		});

		table.addEventListener('keydown', function (e) {
			var grip = e.target.closest ? e.target.closest('.grip') : null;
			if (!grip || !custom() || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) { return; }
			e.preventDefault();
			var g = grip.closest('.site-group');
			if (step(g, e.key === 'ArrowUp' ? -1 : 1)) {
				grip.focus();
				g.scrollIntoView({ block: 'nearest' });
				queueSave();
			}
		});

		// Dragging with a mouse, pen or finger. A site takes another's place once the pointer
		// passes the middle of that site's main row.
		var drag = null;
		table.addEventListener('pointerdown', function (e) {
			var grip = e.target.closest ? e.target.closest('.grip') : null;
			if (!grip || !custom() || (e.pointerType === 'mouse' && e.button !== 0)) { return; }
			e.preventDefault();
			drag = { g: grip.closest('.site-group'), id: e.pointerId };
			try { grip.setPointerCapture(e.pointerId); } catch (err) {}
			drag.g.classList.add('dragging');
			body.classList.add('row-drag');
			grip.focus();
		});
		table.addEventListener('pointermove', function (e) {
			if (!drag || e.pointerId !== drag.id) { return; }
			var y = e.clientY;
			var list = groups();
			var at = list.indexOf(drag.g);
			for (var i = 0; i < list.length; i++) {
				if (i === at) { continue; }
				var row = list[i].querySelector('.site-row').getBoundingClientRect();
				var mid = row.top + row.height / 2;
				if (i < at && y < mid) { table.insertBefore(drag.g, list[i]); break; }
				if (i > at && y > mid) {
					// Moving down: pass every site whose main row's middle is above the pointer.
					var last = i;
					while (last + 1 < list.length) {
						var r2 = list[last + 1].querySelector('.site-row').getBoundingClientRect();
						if (y > r2.top + r2.height / 2) { last++; } else { break; }
					}
					table.insertBefore(drag.g, list[last].nextElementSibling);
					break;
				}
			}
			// Scroll when the pointer nears the top (under the sticky bar) or bottom of the window.
			if (y < 110) { window.scrollBy(0, -14); } else if (y > window.innerHeight - 50) { window.scrollBy(0, 14); }
		});
		var endDrag = function (e) {
			if (!drag || e.pointerId !== drag.id) { return; }
			drag.g.classList.remove('dragging');
			body.classList.remove('row-drag');
			drag = null;
			queueSave();
		};
		table.addEventListener('pointerup', endDrag);
		table.addEventListener('pointercancel', endDrag);

		// Show: your order, by name, or needs attention first (then your order).
		var show = function (mode) {
			var byId = {};
			groups().forEach(function (g) { byId[g.getAttribute('data-id')] = g; });
			var list = saved.map(function (id) { return byId[id]; }).filter(Boolean);
			groups().forEach(function (g) { if (list.indexOf(g) < 0) { list.push(g); } });
			var pos = list.slice();
			if (mode === 'name') {
				list.sort(function (a, b) { return a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'), undefined, { numeric: true, sensitivity: 'base' }); });
			} else if (mode === 'attention') {
				list.sort(function (a, b) { return (+a.getAttribute('data-attn') - +b.getAttribute('data-attn')) || (pos.indexOf(a) - pos.indexOf(b)); });
			}
			list.forEach(function (g) { table.appendChild(g); });
			table.classList.toggle('sorted', mode !== 'custom');
		};
		if (sortSel) {
			var mode = 'custom';
			try { mode = localStorage.getItem('cpm-site-sort') || 'custom'; } catch (e) {}
			if (['custom', 'name', 'attention'].indexOf(mode) < 0) { mode = 'custom'; }
			sortSel.value = mode;
			if (mode !== 'custom') { show(mode); }
			sortSel.addEventListener('change', function () {
				show(sortSel.value);
				try { localStorage.setItem('cpm-site-sort', sortSel.value); } catch (e) {}
			});
		}
	}

	// Convert / Update: run without leaving the page and show each step as it happens,
	// both the manager's and (agent 1.2.0+) the site's own.
	var dlg = document.getElementById('job-dialog');
	var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
	var fmt = function (sec) { var m = Math.floor(sec / 60), s = sec % 60; return m + ':' + (s < 10 ? '0' : '') + s; };
	var renderJob = function (j) {
		var html = '', lastSite = -1;
		(j.lines || []).forEach(function (l, i) { if (l.site) { lastSite = i; } });
		(j.lines || []).forEach(function (l, i) {
			var last = i === j.lines.length - 1;
			var cls = last ? (j.done ? (j.ok ? 'ok' : 'fail') : 'now') : 'done';
			html += '<li class="' + cls + '">' + esc(l.text);
			// The site's own steps go under the latest "Asking the site" line (in Update all,
			// the plugin being updated now).
			if (l.site && i === lastSite) {
				var sp = j.site_progress, sub = '';
				if (sp && sp.lines) {
					sp.lines.forEach(function (s, k) {
						var sl = k === sp.lines.length - 1;
						var c = sl ? (sp.done ? (sp.ok ? 'done' : 'fail') : 'now') : 'done';
						sub += '<li class="' + c + '">' + esc(s.text) + (sl && !sp.done && sp.detail ? '<div class="detail">' + esc(sp.detail) + '</div>' : '') + '</li>';
					});
				} else if (j.site_note) {
					sub = '<li class="info">' + esc(j.site_note) + '</li>';
				}
				if (sub) { html += '<ol class="sub">' + sub + '</ol>'; }
			}
			html += '</li>';
		});
		document.getElementById('job-steps').innerHTML = html;
		if (j.done && j.log && j.log.length) {
			document.getElementById('job-log').innerHTML = '<details><summary>Full log</summary><pre class="log">' + esc(j.log.join('\n')) + '</pre></details>';
		}
		// Keep the newest step in view.
		var box = document.querySelector('#job-dialog .job-body');
		box.scrollTop = box.scrollHeight;
	};
	// Check all sites, and Save and send to all sites: one request per site, with the result of
	// each. One request for all of them can outlast the web server's time limit (504). Without
	// JavaScript the form is sent the normal way and does them all at once.
	document.querySelectorAll('form.js-each-site').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			var siteList = JSON.parse(form.getAttribute('data-sites') || '[]');
			if (e.defaultPrevented || !window.fetch || !dlg || !dlg.showModal || !siteList.length) { return; }
			e.preventDefault();
			var state = document.getElementById('job-state');
			var close = document.getElementById('job-close');
			var list = document.getElementById('job-steps');
			var box = document.querySelector('#job-dialog .job-body');
			var started = Date.now(), at = 0, trouble = 0;
			var elapsed = function () { return fmt(Math.round((Date.now() - started) / 1000)); };
			document.getElementById('job-title').textContent = form.getAttribute('data-title');
			document.getElementById('job-log').innerHTML = '';
			list.innerHTML = '';
			state.className = 'small muted';
			close.disabled = true;
			dlg.showModal();
			var show = function () { state.textContent = 'Site ' + Math.min(at + 1, siteList.length) + ' of ' + siteList.length + ': ' + elapsed() + '. Keep this page open until it finishes.'; };
			show();
			var tick = setInterval(show, 1000);
			var row = function (text) {
				var li = document.createElement('li');
				li.className = 'now';
				li.textContent = text;
				list.appendChild(li);
				box.scrollTop = box.scrollHeight;
				return li;
			};
			var mark = function (li, cls, notes) {
				li.className = cls;
				(notes || []).forEach(function (n) {
					var d = document.createElement('div');
					d.className = 'detail';
					d.textContent = n;
					li.appendChild(d);
				});
				box.scrollTop = box.scrollHeight;
			};
			var post = function (data) {
				return fetch(location.pathname, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-CPM-Ajax': '1' } })
					.then(function (r) {
						if (!r.ok) { throw new Error(r.status === 504 ? 'No answer within the web server’s time limit. The check may still finish; its result shows after you close this window.' : 'The web server answered with error ' + r.status + '.'); }
						return r.json().catch(function () {
							var err = new Error('The manager didn’t send a result. You may have been logged out; close this window to find out.');
							err.stop = true;
							throw err;
						});
					});
			};
			var end = function (text, good) {
				clearInterval(tick);
				state.textContent = text;
				state.className = 'small ' + (good ? 'good' : 'bad');
				close.disabled = false;
				close.focus();
			};
			var next = function () {
				if (at >= siteList.length) {
					end('Finished after ' + elapsed() + '. ' + (trouble ? trouble + (trouble === 1 ? ' site needs' : ' sites need') + ' a look.' : 'No new alerts.'), !trouble);
					return;
				}
				var li = row(siteList[at].label);
				var data = new FormData();
				data.append('csrf', form.querySelector('[name=csrf]').value);
				data.append('action', 'refresh');
				data.append('site', siteList[at].id);
				post(data).then(function (res) {
					if (res.error) { trouble++; mark(li, 'fail', [res.error]); }
					else if (res.alerts && res.alerts.length) { trouble++; mark(li, 'info', res.alerts); }
					else { mark(li, 'ok'); }
				}).catch(function (err) {
					trouble++;
					mark(li, 'fail', [err.message]);
					return err.stop;
				}).then(function (stop) {
					if (stop) { end('Stopped after ' + elapsed() + '.', false); return; }
					at++;
					next();
				});
			};
			var first = form.getAttribute('data-first');
			if (!first) { next(); return; }
			// Save the form itself, then send the result to every site.
			var li = row('Saving the settings');
			var data = new FormData(form);
			data.append('action', first);
			post(data).then(function (res) {
				if (res.error) { throw new Error(res.error); }
				mark(li, 'ok');
				next();
			}).catch(function (err) {
				mark(li, 'fail', [err.message]);
				end('Stopped after ' + elapsed() + '.', false);
			});
		});
	});
	document.querySelectorAll('form.js-install, form.js-job').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			if (e.defaultPrevented || !window.fetch || !dlg || !dlg.showModal) { return; }
			e.preventDefault();
			var site = form.querySelector('[name=site]').value;
			var state = document.getElementById('job-state');
			var close = document.getElementById('job-close');
			var started = Date.now(), finished = false, timer = null;
			var lost = null, seen = '', seenAt = 0; // the request was cut off, but the job may still be running
			var elapsed = function () { return fmt(Math.round((Date.now() - started) / 1000)); };
			document.getElementById('job-title').textContent = form.getAttribute('data-title');
			document.getElementById('job-steps').innerHTML = '<li class="now">Starting.</li>';
			document.getElementById('job-log').innerHTML = '';
			state.className = 'small muted';
			close.disabled = true;
			dlg.showModal();
			var tick = setInterval(function () { state.textContent = 'Working: ' + elapsed() + '. Keep this page open until it finishes.'; }, 1000);
			var poll = function () {
				fetch('?progress=' + encodeURIComponent(site), { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (j) {
						if (finished || !j || j.none) { return; }
						if (!j.done) { renderJob(j); }
						if (!lost) { return; }
						var ours = j.now - j.started <= (Date.now() - started) / 1000 + 5; // not an older job's record
						if (j.done && ours) { end(j, (j.ok ? 'Finished' : 'Stopped') + ' after ' + elapsed() + '.'); return; }
						var sig = JSON.stringify([j.lines, j.site_progress]);
						if (sig !== seen) { seen = sig; seenAt = Date.now(); }
					})
					.catch(function () {})
					.then(function () {
						if (finished) { return; }
						if (lost && Date.now() - seenAt > 300000) { end(null, lost); return; }
						timer = setTimeout(poll, 1500);
					});
			};
			timer = setTimeout(poll, 700);
			var end = function (j, text) {
				finished = true;
				clearTimeout(timer);
				clearInterval(tick);
				if (j) { renderJob(j); }
				state.textContent = text;
				state.className = 'small ' + (j && j.ok ? 'good' : 'bad');
				close.disabled = false;
				close.focus();
			};
			var data = new FormData(form);
			data.append('action', form.getAttribute('data-action') || 'install');
			fetch(location.pathname, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-CPM-Ajax': '1' } })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					var j = res && res.job;
					if (j && j.done) { end(j, (j.ok ? 'Finished' : 'Stopped') + ' after ' + elapsed() + '.'); }
					else { end(null, 'The manager finished but kept no record of the steps. Close this window to see the result.'); }
				})
				.catch(function (err) {
					// A web server's time limit (504) cuts off the request, not the job. Keep reading its
					// progress until it ends, and give up only after 5 minutes without a new step.
					lost = 'Lost contact with the manager (' + err.message + '). The site may still be working; close this window and click Check in a minute.';
					seenAt = Date.now();
				});
		});
	});
	if (dlg) {
		dlg.addEventListener('cancel', function (e) { if (document.getElementById('job-close').disabled) { e.preventDefault(); } });
		document.getElementById('job-close').addEventListener('click', function () { location.reload(); });
	}
})();
</script>
</body>
</html>
<?php
}

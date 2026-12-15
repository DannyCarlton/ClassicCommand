<?php
/**
 * Builds Script Packages for ClassicPress (addons/cp-script-packages) from a WordPress install.
 *
 * Usage: php tools/build-script-packages.php <WordPress dir> [<output dir>]
 *
 * <WordPress dir> is a built WordPress (the release zip unpacked, or the WordPress/WordPress
 * repository at a tag), not wordpress-develop. <output dir> defaults to
 * addons/cp-script-packages next to this tools folder.
 *
 * It copies the minified scripts and styles each group needs from wp-includes/js/dist and
 * wp-includes/css/dist into the plugin's js/ and css/ folders and writes includes/packages.php
 * (groups, handles, dependencies, versions, files). Dependencies are WordPress's own, from
 * wp-includes/assets/script-loader-packages.php plus the vendor list in script-loader.php, so a
 * group holds everything its seed scripts need. Scripts ClassicPress already registers itself
 * (CP_HAS below) are left out; the plugin also skips, at run time, any handle already registered.
 *
 * Run it again for each WordPress release, then raise the plugin's Version.
 */

// Command line only (a one-off runner may define CPSP_BUILD_RUN and set $argv to call it).
if ( PHP_SAPI !== 'cli' && ! defined( 'CPSP_BUILD_RUN' ) ) {
	exit( 1 );
}

if ( ! defined( 'NL' ) ) {
	define( 'NL', chr( 10 ) );
}

/** Reports an error and stops. */
function sp_fail( $msg ) {
	if ( defined( 'STDERR' ) ) {
		fwrite( STDERR, $msg );
	} else {
		echo 'ERROR: ' . $msg;
	}
	exit( 1 );
}

// Scripts ClassicPress 2.8.0 registers itself (wp_default_packages_scripts in its script-loader.php).
const CP_HAS = array( 'wp-hooks', 'wp-i18n', 'wp-a11y', 'wp-dom-ready', 'wp-url' );

// Groups the plugin can switch on and off, in load order. Each lists the scripts asked for by
// name ("seeds"); their dependencies are added. A later group leaves out what an earlier one has.
const GROUPS = array(
	'react'      => array(
		'label'       => 'React base',
		'description' => 'React, ReactDOM and the JSX runtime, wp-element (the WordPress layer over React), wp-api-fetch (REST requests signed for the logged-in user), and the older helpers many plugin builds still list: lodash, regenerator-runtime and wp-polyfill. Enough for plugin settings pages built with React that draw their own controls.',
		'requires'    => array(),
		'scripts'     => array( 'react', 'react-dom', 'react-jsx-runtime', 'regenerator-runtime', 'lodash', 'wp-polyfill', 'wp-element', 'wp-api-fetch' ),
		'styles'      => array(),
	),
	'components' => array(
		'label'       => 'Components',
		'description' => 'wp-components (the WordPress buttons, panels, toggles, modals and other controls) with its stylesheet, and what it needs: wp-data, wp-compose, wp-date with moment, wp-rich-text, wp-keycodes and others. For plugin pages built from the WordPress controls.',
		'requires'    => array( 'react' ),
		'scripts'     => array( 'wp-components', 'wp-data', 'wp-compose', 'wp-notices', 'wp-data-controls' ),
		'styles'      => array( 'wp-components' ),
	),
);

$wp  = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '';
$out = isset( $argv[2] ) ? rtrim( $argv[2], '/' ) : dirname( __DIR__ ) . '/addons/cp-script-packages';
$inc = $wp . '/wp-includes';
if ( '' === $wp || ! is_file( $inc . '/assets/script-loader-packages.php' ) || ! is_file( $inc . '/version.php' ) ) {
	sp_fail( 'Usage: php tools/build-script-packages.php <WordPress dir> [<output dir>]' . NL );
}
$wp_version = '';
include $inc . '/version.php';
$packages = include $inc . '/assets/script-loader-packages.php';

// Vendor scripts and their versions, read from wp_default_packages_vendor() in script-loader.php.
$loader = (string) file_get_contents( $inc . '/script-loader.php' );
$vendor = array();
if ( preg_match( '~vendor_scripts[[:space:]]*=[[:space:]]*array[(](.*?)[)];~s', $loader, $m ) ) {
	preg_match_all( "~'([a-z0-9-]+)'[[:space:]]*=>[[:space:]]*array[(]([^)]*)[)]~", $m[1], $all, PREG_SET_ORDER );
	foreach ( $all as $one ) {
		preg_match_all( "~'([a-z0-9-]+)'~", $one[2], $deps );
		$vendor[ $one[1] ] = array( 'deps' => $deps[1], 'ver' => '' );
	}
}
if ( preg_match( '~vendor_scripts_versions[[:space:]]*=[[:space:]]*array[(](.*?)[)];~s', $loader, $m ) ) {
	preg_match_all( "~'([a-z0-9-]+)'[[:space:]]*=>[[:space:]]*'([^']*)'~", $m[1], $all, PREG_SET_ORDER );
	foreach ( $all as $one ) {
		if ( isset( $vendor[ $one[1] ] ) ) {
			$vendor[ $one[1] ]['ver'] = $one[2];
		}
	}
}
if ( ! isset( $vendor['react'] ) ) {
	sp_fail( 'Could not read the vendor scripts from script-loader.php.' . NL );
}

/** Script entry for a handle: file under wp-includes, dependencies, version. */
function sp_script( $handle, array $packages, array $vendor ) {
	if ( isset( $vendor[ $handle ] ) ) {
		return array(
			'file' => 'js/dist/vendor/' . $handle . '.min.js',
			'deps' => $vendor[ $handle ]['deps'],
			'ver'  => $vendor[ $handle ]['ver'],
		);
	}
	if ( 0 === strpos( $handle, 'wp-' ) ) {
		$name = substr( $handle, 3 );
		if ( isset( $packages[ $name . '.js' ] ) ) {
			$p    = $packages[ $name . '.js' ];
			$deps = isset( $p['dependencies'] ) ? $p['dependencies'] : array();
			// Added by WordPress outside the build data (wp_default_packages_scripts / _inline_scripts).
			if ( 'wp-preferences' === $handle ) {
				$deps[] = 'wp-preferences-persistence';
			}
			if ( 'wp-api-fetch' === $handle && ! in_array( 'wp-hooks', $deps, true ) ) {
				$deps[] = 'wp-hooks';
			}
			return array(
				'file' => 'js/dist/' . $name . '.min.js',
				'deps' => $deps,
				'ver'  => $p['version'],
			);
		}
	}
	return null;
}

$taken  = array();
$groups = array();
$copy   = array();
foreach ( GROUPS as $key => $g ) {
	$scripts = array();
	$todo    = $g['scripts'];
	while ( $todo ) {
		$h = array_shift( $todo );
		if ( isset( $scripts[ $h ] ) || isset( $taken[ $h ] ) || in_array( $h, CP_HAS, true ) ) {
			continue;
		}
		$s = sp_script( $h, $packages, $vendor );
		if ( ! $s ) {
			sp_fail( 'No script for ' . $h . ' in this WordPress.' . NL );
		}
		if ( ! is_file( $inc . '/' . $s['file'] ) ) {
			sp_fail( 'Missing file wp-includes/' . $s['file'] . NL );
		}
		$s['bytes']    = filesize( $inc . '/' . $s['file'] );
		$scripts[ $h ] = $s;
		$copy[]        = $s['file'];
		foreach ( $s['deps'] as $d ) {
			$todo[] = $d;
		}
	}
	// Dependency order, so the list reads in the order scripts load.
	$order = array();
	$seen  = array();
	$visit = function ( $h ) use ( &$visit, &$order, &$seen, $scripts ) {
		if ( isset( $seen[ $h ] ) || ! isset( $scripts[ $h ] ) ) {
			return;
		}
		$seen[ $h ] = true;
		foreach ( $scripts[ $h ]['deps'] as $d ) {
			$visit( $d );
		}
		$order[ $h ] = $scripts[ $h ];
	};
	foreach ( array_keys( $scripts ) as $h ) {
		$visit( $h );
	}
	$scripts = $order;
	$taken  += $scripts;

	$styles = array();
	foreach ( $g['styles'] as $h ) {
		$name = substr( $h, 3 );
		$deps = 'wp-components' === $h ? array( 'wp-theme' ) : array();
		foreach ( $deps as $d ) {
			$dn           = substr( $d, 3 );
			$styles[ $d ] = array(
				'file' => 'css/dist/' . $dn . '/design-tokens.min.css',
				'rtl'  => 'css/dist/' . $dn . '/design-tokens-rtl.min.css',
				'deps' => array(),
			);
		}
		$styles[ $h ] = array(
			'file' => 'css/dist/' . $name . '/style.min.css',
			'rtl'  => 'css/dist/' . $name . '/style-rtl.min.css',
			'deps' => $deps,
		);
	}
	foreach ( $styles as $h => $s ) {
		foreach ( array( 'file', 'rtl' ) as $k ) {
			if ( ! is_file( $inc . '/' . $s[ $k ] ) ) {
				sp_fail( 'Missing file wp-includes/' . $s[ $k ] . NL );
			}
			$copy[] = $s[ $k ];
		}
		$styles[ $h ]['bytes'] = filesize( $inc . '/' . $s['file'] );
	}

	$groups[ $key ] = array(
		'label'       => $g['label'],
		'description' => $g['description'],
		'requires'    => $g['requires'],
		'scripts'     => $scripts,
		'styles'      => $styles,
	);
}

// Copy the files (and clear out ones a previous build left that aren't used now).
foreach ( array( 'js', 'css' ) as $top ) {
	if ( is_dir( $out . '/' . $top ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $out . '/' . $top, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $out . '/' . $top );
	}
}
$total = 0;
foreach ( array_unique( $copy ) as $rel ) {
	$dest = $out . '/' . $rel;
	if ( ! is_dir( dirname( $dest ) ) ) {
		mkdir( dirname( $dest ), 0755, true );
	}
	copy( $inc . '/' . $rel, $dest );
	$total += filesize( $dest );
}

$data = array(
	'wordpress' => $wp_version,
	'built'     => gmdate( 'Y-m-d' ),
	'groups'    => $groups,
);
$php = implode(
	NL,
	array(
		'<?php',
		'/**',
		' * Generated by tools/build-script-packages.php from WordPress ' . $wp_version . ' on ' . $data['built'] . '.',
		' * Do not edit by hand: run the tool again.',
		' *',
		' * @package CP_Script_Packages',
		' */',
		'',
		"if ( ! defined( 'ABSPATH' ) ) {",
		chr( 9 ) . 'exit;',
		'}',
		'',
		'return ' . var_export( $data, true ) . ';',
		'',
	)
);
if ( ! is_dir( $out . '/includes' ) ) {
	mkdir( $out . '/includes', 0755, true );
}
file_put_contents( $out . '/includes/packages.php', $php );

foreach ( $groups as $key => $g ) {
	$b = 0;
	foreach ( $g['scripts'] as $s ) {
		$b += $s['bytes'];
	}
	printf( '%-11s %2d scripts, %2d styles, %5d KB: %s' . NL, $key, count( $g['scripts'] ), count( $g['styles'] ), round( $b / 1024 ), implode( ' ', array_keys( $g['scripts'] ) ) );
}
printf( 'WordPress %s, %d files, %d KB copied to %s' . NL, $wp_version, count( array_unique( $copy ) ), round( $total / 1024 ), $out );

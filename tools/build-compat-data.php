<?php
/**
 * Builds agent/cp-guard-agent/data/cp-missing.json: what WordPress has and ClassicPress
 * doesn't, for the agent's plugin compatibility scan. Run it at release time, after a new
 * ClassicPress or WordPress release:
 *
 *     php tools/build-compat-data.php <WordPress folder> <ClassicPress folder>
 *
 * Both folders are built installs (the WordPress/WordPress mirror at a release tag, and a
 * ClassicPress release zip or the ClassicPress/ClassicPress-release mirror at a tag).
 * Only names are compared, never "@since" versions: wp_enqueue_block_style() is @since 5.9
 * yet ClassicPress 2.x doesn't have it.
 *
 * Output: functions, classes (lowercase) and script handles that WordPress defines and
 * ClassicPress doesn't, plus, per remedy plugin in addons/, which of those names it supplies.
 *
 * Approach for finding definitions and calls follows WP_Functions_Compatibility_Check and
 * tools/generate-wp-function-since-data.php from WordPress/plugin-check (GPL-2.0-or-later).
 *
 * @package ClassicCommand
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 'Run from the command line.' );
}
if ( $argc < 3 ) {
	fwrite( STDERR, 'Usage: php tools/build-compat-data.php <WordPress folder> <ClassicPress folder>' . PHP_EOL );
	exit( 1 );
}
if ( ! function_exists( 'token_get_all' ) ) {
	fwrite( STDERR, 'PHP tokenizer extension is needed.' . PHP_EOL );
	exit( 1 );
}

$root = dirname( __DIR__ );
$wp   = rtrim( str_replace( chr( 92 ), '/', $argv[1] ), '/' );
$cp   = rtrim( str_replace( chr( 92 ), '/', $argv[2] ), '/' );
foreach ( array( $wp, $cp ) as $dir ) {
	if ( ! is_file( $dir . '/wp-includes/version.php' ) ) {
		fwrite( STDERR, 'Not a WordPress or ClassicPress install: ' . $dir . PHP_EOL );
		exit( 1 );
	}
}

/** PHP files of an install, without wp-content. */
function cc_core_files( $dir ) {
	$out = array();
	foreach ( glob( $dir . '/*.php' ) as $f ) {
		$out[] = $f;
	}
	foreach ( array( 'wp-includes', 'wp-admin' ) as $sub ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir . '/' . $sub, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) ) {
				$out[] = str_replace( chr( 92 ), '/', $f->getPathname() );
			}
		}
	}
	sort( $out );
	return $out;
}

/** Name made of the tokens from $i on (T_STRING, T_NS_SEPARATOR or PHP 8 name tokens). */
function cc_read_name( array $t, &$i ) {
	$name = '';
	$n    = count( $t );
	$kinds = array( T_STRING, T_NS_SEPARATOR );
	foreach ( array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE' ) as $k ) {
		if ( defined( $k ) ) {
			$kinds[] = constant( $k );
		}
	}
	while ( $i < $n && is_array( $t[ $i ] ) && in_array( $t[ $i ][0], $kinds, true ) ) {
		$name .= $t[ $i ][1];
		$i++;
	}
	return $name;
}

/** Next index that isn't whitespace or a comment. */
function cc_next( array $t, $i ) {
	$n = count( $t );
	for ( $i++; $i < $n; $i++ ) {
		if ( is_array( $t[ $i ] ) && in_array( $t[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		return $i;
	}
	return $n;
}

/**
 * Global functions and classes (class, interface, trait, enum) defined in a list of files.
 * Namespaced names are kept with their namespace. Methods and closures are skipped.
 * Functions declared inside a method body (ClassicPress's WP_Compat stubs) go in 'nested'.
 * Returns array( functions, classes, nested ), each name => true, names lowercase.
 */
function cc_definitions( array $files ) {
	$funcs   = array();
	$classes = array();
	$nested  = array();
	$kinds   = array( T_CLASS, T_INTERFACE, T_TRAIT );
	if ( defined( 'T_ENUM' ) ) {
		$kinds[] = T_ENUM;
	}
	foreach ( $files as $file ) {
		$t     = @token_get_all( (string) file_get_contents( $file ) );
		$n     = count( $t );
		$ns    = '';
		$depth = 0;
		$class_depths = array(); // brace depths at which class bodies start
		$pending_class = false;
		for ( $i = 0; $i < $n; $i++ ) {
			$tok = $t[ $i ];
			if ( '{' === $tok || ( is_array( $tok ) && in_array( $tok[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				$depth++;
				if ( $pending_class ) {
					$class_depths[] = $depth;
					$pending_class  = false;
				}
				continue;
			}
			if ( '}' === $tok ) {
				if ( $class_depths && end( $class_depths ) === $depth ) {
					array_pop( $class_depths );
				}
				$depth--;
				continue;
			}
			if ( ! is_array( $tok ) ) {
				continue;
			}
			if ( T_NAMESPACE === $tok[0] ) {
				$j  = cc_next( $t, $i );
				$ns = ( $j < $n && is_array( $t[ $j ] ) ) ? strtolower( cc_read_name( $t, $j ) ) : '';
				continue;
			}
			if ( in_array( $tok[0], $kinds, true ) ) {
				// Skip Foo::class and anonymous "new class".
				$p = $i - 1;
				while ( $p >= 0 && is_array( $t[ $p ] ) && in_array( $t[ $p ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$p--;
				}
				if ( $p >= 0 && is_array( $t[ $p ] ) && T_DOUBLE_COLON === $t[ $p ][0] ) {
					continue;
				}
				if ( $p >= 0 && is_array( $t[ $p ] ) && T_NEW === $t[ $p ][0] ) {
					$pending_class = true; // anonymous class: no name, but its body holds methods
					continue;
				}
				$j = cc_next( $t, $i );
				if ( $j < $n && is_array( $t[ $j ] ) && T_STRING === $t[ $j ][0] ) {
					$name = strtolower( $t[ $j ][1] );
					$classes[ '' !== $ns ? $ns . chr( 92 ) . $name : $name ] = true;
					$pending_class = true;
				}
				continue;
			}
			if ( T_FUNCTION === $tok[0] && ( ! $class_depths || $depth > end( $class_depths ) ) ) {
				$j = cc_next( $t, $i );
				if ( $j < $n && '&' === $t[ $j ] ) {
					$j = cc_next( $t, $j );
				}
				if ( $j < $n && is_array( $t[ $j ] ) && T_STRING === $t[ $j ][0] ) {
					$name = strtolower( $t[ $j ][1] );
					$name = '' !== $ns ? $ns . chr( 92 ) . $name : $name;
					if ( $class_depths ) {
						$nested[ $name ] = true;
					} else {
						$funcs[ $name ] = true;
					}
				}
			}
		}
	}
	return array( 'functions' => $funcs, 'classes' => $classes, 'nested' => $nested );
}

/** Script handles registered by an install's script-loader.php. */
function cc_script_handles( $dir ) {
	$file    = $dir . '/wp-includes/script-loader.php';
	$src     = (string) file_get_contents( $file );
	$handles = array();
	// $scripts->add( 'handle', ... )
	$t = token_get_all( $src );
	$n = count( $t );
	for ( $i = 0; $i < $n; $i++ ) {
		if ( is_array( $t[ $i ] ) && T_OBJECT_OPERATOR === $t[ $i ][0] ) {
			$j = cc_next( $t, $i );
			if ( $j < $n && is_array( $t[ $j ] ) && T_STRING === $t[ $j ][0] && 'add' === $t[ $j ][1] ) {
				$k = cc_next( $t, $j );
				if ( $k < $n && '(' === $t[ $k ] ) {
					$k = cc_next( $t, $k );
					if ( $k < $n && is_array( $t[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $t[ $k ][0] ) {
						$handles[ trim( $t[ $k ][1], '"' . "'" ) ] = true;
					}
				}
			}
		}
	}
	// Vendor scripts: every string in the $vendor_scripts array.
	if ( preg_match( '~[$]vendor_scripts[[:space:]]*=[[:space:]]*array[(](.*?)[)];~s', $src, $m ) && preg_match_all( "/'([a-z0-9._-]+)'/", $m[1], $mm ) ) {
		foreach ( $mm[1] as $h ) {
			$handles[ $h ] = true;
		}
	}
	// Package scripts listed inline (ClassicPress): 'name' => array( 'dependencies' | 'version' ...
	if ( preg_match( '~function wp_default_packages_scripts[(](.*?)' . chr( 10 ) . '}~s', $src, $m ) && preg_match_all( "~'([a-z0-9-]+)'[[:space:]]*=>[[:space:]]*array[(][[:space:]]*'(?:dependencies|version)'~", $m[1], $mm ) ) {
		foreach ( $mm[1] as $h ) {
			$handles[ 'wp-' . $h ] = true;
		}
	}
	// Package scripts from the assets file (WordPress).
	$assets = $dir . '/wp-includes/assets/script-loader-packages.php';
	if ( is_file( $assets ) ) {
		$list = include $assets;
		foreach ( (array) $list as $file_name => $data ) {
			$handles[ 'wp-' . str_replace( '.js', '', basename( (string) $file_name ) ) ] = true;
		}
	}
	ksort( $handles );
	return $handles;
}

function cc_version( $dir, $var ) {
	$src = (string) file_get_contents( $dir . '/wp-includes/version.php' );
	return preg_match( '~[$]' . $var . "[[:space:]]*=[[:space:]]*'([^']+)'~", $src, $m ) ? $m[1] : '';
}

$wp_defs = cc_definitions( cc_core_files( $wp ) );
$cp_defs = cc_definitions( cc_core_files( $cp ) );
// ClassicPress declares some block functions inside WP_Compat methods: they always exist,
// do nothing and return false. A plugin calling them won't crash, but the call has no effect.
$stubs   = array_keys( array_intersect_key( $cp_defs['nested'], array_diff_key( $wp_defs['functions'], $cp_defs['functions'] ) ) );
sort( $stubs );
$missing = array(
	'functions' => array_keys( array_diff_key( $wp_defs['functions'], $cp_defs['functions'], $cp_defs['nested'] ) ),
	'classes'   => array_keys( array_diff_key( $wp_defs['classes'], $cp_defs['classes'] ) ),
	'scripts'   => array_keys( array_diff_key( cc_script_handles( $wp ), cc_script_handles( $cp ) ) ),
);
// Namespaced names (bundled libraries such as sodium_compat) are left out: plugins don't
// call WordPress's copies of them directly.
$plain = function ( $name ) {
	return false === strpos( $name, chr( 92 ) );
};
$missing['functions'] = array_values( array_filter( $missing['functions'], $plain ) );
$missing['classes']   = array_values( array_filter( $missing['classes'], $plain ) );
sort( $missing['functions'] );
sort( $missing['classes'] );
sort( $missing['scripts'] );

// What each remedy plugin in addons/ supplies of the missing names.
$remedies = array();
$names    = array( 'cp-block-content' => 'Block Content for ClassicPress' );
foreach ( $names as $slug => $label ) {
	$dir = $root . '/addons/' . $slug;
	if ( ! is_dir( $dir ) ) {
		continue;
	}
	$files = array();
	$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) ) {
			$files[] = $f->getPathname();
		}
	}
	$defs = cc_definitions( $files );
	$remedies[ $slug ] = array(
		'name'      => $label,
		'functions' => array_values( array_intersect( $missing['functions'], array_keys( $defs['functions'] ) ) ),
		'classes'   => array_values( array_intersect( $missing['classes'], array_keys( $defs['classes'] ) ) ),
		'scripts'   => array(),
	);
}

$data = array(
	'built'        => gmdate( 'Y-m-d' ),
	'wordpress'    => cc_version( $wp, 'wp_version' ),
	'classicpress' => cc_version( $cp, 'cp_version' ),
	'reports_wp'   => cc_version( $cp, 'wp_version' ),
	'functions'    => $missing['functions'],
	'stubs'        => $stubs,
	'classes'      => $missing['classes'],
	'scripts'      => $missing['scripts'],
	'remedies'     => $remedies,
);
$out = $root . '/agent/cp-guard-agent/data/cp-missing.json';
if ( ! is_dir( dirname( $out ) ) ) {
	mkdir( dirname( $out ), 0755, true );
}
// One name per line, so the file diffs well in git.
file_put_contents( $out, str_replace( '","', '",' . chr( 10 ) . '"', json_encode( $data, JSON_UNESCAPED_SLASHES ) ) . chr( 10 ) );
printf(
	'WordPress %s vs ClassicPress %s: %d functions (plus %d stubs), %d classes, %d scripts missing. Written to %s' . PHP_EOL,
	$data['wordpress'],
	$data['classicpress'],
	count( $data['functions'] ),
	count( $data['stubs'] ),
	count( $data['classes'] ),
	count( $data['scripts'] ),
	$out
);

<?php
/**
 * Plugin compatibility scan: reads each plugin's files (without running them) and lists
 * what it uses that ClassicPress doesn't have.
 *
 * - Functions and classes WordPress defines and ClassicPress doesn't (data/cp-missing.json,
 *   built by tools/build-compat-data.php). A call to one of these is a fatal error on
 *   ClassicPress when it runs. Names the plugin checks with function_exists() or
 *   class_exists() anywhere in its files, and names it defines itself, don't count.
 * - Block functions ClassicPress only stubs (they exist, do nothing and return false).
 * - Script handles WordPress registers and ClassicPress doesn't, from *.asset.php files,
 *   handle names in PHP, and wp.* / window.React use in JavaScript. WordPress skips a script
 *   whose dependency is missing, so that screen or feature comes up blank.
 * - block.json files (blocks ClassicPress can't show) and the "Requires at least" header.
 *
 * Runs without loading WordPress. Results are cached per plugin and version in
 * wp-content/cpga-data/compat; a plugin too large for one request is scanned across several
 * (each call stops after its time budget and keeps its place).
 *
 * The way calls and guards are found follows WP_Functions_Compatibility_Check, and the
 * window.React test follows React_Usage_Check, both in WordPress/plugin-check
 * (GPL-2.0-or-later).
 *
 * @package ClassicCommand
 */

if ( ! class_exists( 'CPGA_Compat' ) ) :

class CPGA_Compat {

	const SKIP_DIRS   = array( 'node_modules', '.git', '.svn', 'bower_components', 'tests', 'test', '.github' );
	const MAX_PHP     = 2097152; // bytes; larger PHP files are generated data, skipped
	const MAX_JS      = 3145728;
	const LIST_LIMIT  = 40;      // names kept per finding
	const SCRIPT_WORD = array( 'react', 'react-dom', 'react-jsx-runtime', 'regenerator-runtime' );

	private $plugins_dir;
	private $cache_dir;
	private $data_file;
	private $data;
	private $look;

	public function __construct( $plugins_dir, $cache_dir, $data_file ) {
		$this->plugins_dir = rtrim( str_replace( chr( 92 ), '/', $plugins_dir ), '/' );
		$this->cache_dir   = rtrim( str_replace( chr( 92 ), '/', $cache_dir ), '/' );
		$this->data_file   = $data_file;
	}

	/** The missing-names data, with lookup tables. */
	private function data() {
		if ( null === $this->data ) {
			$d = json_decode( (string) @file_get_contents( $this->data_file ), true );
			if ( ! is_array( $d ) || empty( $d['functions'] ) ) {
				throw new RuntimeException( 'The agent has no compatibility data (data/cp-missing.json). Update the agent.' );
			}
			$this->data = $d;
			$wp_names   = array();
			foreach ( (array) $d['scripts'] as $h ) {
				// wp-block-editor is window.wp.blockEditor in JavaScript.
				if ( 0 === strpos( $h, 'wp-' ) ) {
					$wp_names[ lcfirst( str_replace( ' ', '', ucwords( str_replace( '-', ' ', substr( $h, 3 ) ) ) ) ) ] = $h;
				}
			}
			$this->look = array(
				'functions' => array_flip( (array) $d['functions'] ),
				'stubs'     => array_flip( (array) $d['stubs'] ),
				'classes'   => array_flip( (array) $d['classes'] ),
				'scripts'   => array_flip( (array) $d['scripts'] ),
				'wp_js'     => $wp_names,
			);
		}
		return $this->data;
	}

	/** Stamp that changes when the data or this scanner changes, so old results are redone. */
	private function stamp() {
		$d = $this->data();
		return 'v4|' . $d['built'] . '|' . $d['wordpress'] . '|' . $d['classicpress'];
	}

	/**
	 * Installed plugins from their headers: file (as WordPress names it) => name, version,
	 * requires, requires_php, dir (absolute folder, or null for a single-file plugin).
	 */
	public function plugins() {
		$out = array();
		foreach ( (array) glob( $this->plugins_dir . '/*' ) as $path ) {
			$path = str_replace( chr( 92 ), '/', $path );
			$base = basename( $path );
			if ( '' === $base || '.' === $base[0] ) {
				continue;
			}
			if ( is_dir( $path ) ) {
				foreach ( (array) glob( $path . '/*.php' ) as $f ) {
					$h = self::headers( $f );
					if ( '' !== $h['name'] ) {
						$out[ $base . '/' . basename( $f ) ] = $h + array( 'dir' => $path );
						break;
					}
				}
			} elseif ( '.php' === substr( $base, -4 ) ) {
				$h = self::headers( $path );
				if ( '' !== $h['name'] ) {
					$out[ $base ] = $h + array( 'dir' => null );
				}
			}
		}
		ksort( $out );
		return $out;
	}

	private static function headers( $file ) {
		$head = (string) @file_get_contents( $file, false, null, 0, 8192 );
		$get  = function ( $key ) use ( $head ) {
			return preg_match( '~^[ ' . chr( 9 ) . '/*#@]*' . preg_quote( $key, '~' ) . ':(.*)$~mi', $head, $m ) ? trim( preg_replace( '~[[:space:]]*(?:[*]/|[?]>).*~', '', $m[1] ) ) : '';
		};
		return array(
			'name'         => $get( 'Plugin Name' ),
			'version'      => $get( 'Version' ),
			'requires'     => $get( 'Requires at least' ),
			'requires_php' => $get( 'Requires PHP' ),
		);
	}

	/**
	 * Scan plugins until done or until $budget seconds have passed. $refresh forgets saved
	 * results first; $only limits the scan to those plugin files.
	 */
	public function run( $budget, $refresh = false, array $only = array() ) {
		if ( ! function_exists( 'token_get_all' ) ) {
			throw new RuntimeException( "PHP's tokenizer extension is off on this server, so plugins can't be scanned." );
		}
		$data     = $this->data();
		$deadline = microtime( true ) + max( 3, (float) $budget );
		if ( ! is_dir( $this->cache_dir ) && ! @mkdir( $this->cache_dir, 0750, true ) ) {
			throw new RuntimeException( 'Could not create ' . $this->cache_dir );
		}
		if ( ! is_file( $this->cache_dir . '/index.php' ) ) {
			@file_put_contents( $this->cache_dir . '/index.php', '<?php // Silence.' );
		}
		$plugins = $this->plugins();
		if ( $only ) {
			$plugins = array_intersect_key( $plugins, array_flip( $only ) );
		}
		if ( $refresh ) {
			foreach ( $plugins as $file => $p ) {
				@unlink( $this->cache_path( $file ) );
				@unlink( $this->cache_path( $file, true ) );
			}
		}
		$results = array();
		$pending = array();
		$now     = null;
		foreach ( $plugins as $file => $p ) {
			$cached = $this->cache_read( $file );
			if ( $cached && $cached['version'] === $p['version'] && $cached['stamp'] === $this->stamp() ) {
				$results[ $file ] = $cached['result'];
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				$pending[] = $file;
				continue;
			}
			$r = $this->scan_plugin( $file, $p, $deadline );
			if ( null === $r ) {
				$pending[] = $file;
				$now       = $this->progress_of( $file, $p );
				continue;
			}
			$results[ $file ] = $r;
		}
		return array(
			'done'     => ! $pending,
			'plugins'  => $results,
			'pending'  => $pending,
			'current'  => $now,
			'total'    => count( $plugins ),
			'data'     => array(
				'wordpress'    => $data['wordpress'],
				'classicpress' => $data['classicpress'],
				'reports_wp'   => $data['reports_wp'],
				'built'        => $data['built'],
			),
			'remedies' => $data['remedies'],
		);
	}

	private function cache_path( $file, $partial = false ) {
		return $this->cache_dir . '/' . preg_replace( '/[^A-Za-z0-9._-]/', '_', $file ) . ( $partial ? '.partial' : '' ) . '.json';
	}

	private function cache_read( $file, $partial = false ) {
		$c = json_decode( (string) @file_get_contents( $this->cache_path( $file, $partial ) ), true );
		return is_array( $c ) ? $c : null;
	}

	private function cache_write( $file, array $c, $partial = false ) {
		@file_put_contents( $this->cache_path( $file, $partial ), json_encode( $c, JSON_UNESCAPED_SLASHES ), LOCK_EX );
	}

	/** Where an unfinished scan of a large plugin stands. */
	private function progress_of( $file, array $p ) {
		$c = $this->cache_read( $file, true );
		return array(
			'file'  => $file,
			'name'  => $p['name'],
			'done'  => $c ? (int) $c['i'] : 0,
			'files' => $c ? count( $c['files'] ) : 0,
		);
	}

	/** Files to read in a plugin, sorted, relative to the plugin folder. */
	private function file_list( $dir ) {
		$out = array();
		$it  = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				function ( $f ) {
					return ! ( $f->isDir() && in_array( strtolower( $f->getFilename() ), self::SKIP_DIRS, true ) );
				}
			)
		);
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$name = strtolower( $f->getFilename() );
			$ext  = strtolower( $f->getExtension() );
			if ( 'php' === $ext || 'js' === $ext || 'block.json' === $name ) {
				$out[] = str_replace( chr( 92 ), '/', substr( $f->getPathname(), strlen( $dir ) + 1 ) );
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/** Scan one plugin. Returns its result, or null when the time ran out (the place is kept). */
	private function scan_plugin( $file, array $p, $deadline ) {
		$part = $this->cache_read( $file, true );
		if ( ! $part || $part['version'] !== $p['version'] || $part['stamp'] !== $this->stamp() ) {
			$part = array(
				'version' => $p['version'],
				'stamp'   => $this->stamp(),
				'files'   => $p['dir'] ? $this->file_list( $p['dir'] ) : array( $file ),
				'i'       => 0,
				'acc'     => array(
					'def_f'   => array(),
					'def_c'   => array(),
					'calls_f' => array(),
					'calls_c' => array(),
					'scripts' => array(),
					'guard_f' => array(),
					'guard_c' => array(),
					'blocks'  => 0,
					'skipped' => 0,
				),
			);
		}
		$base = $p['dir'] ? $p['dir'] : $this->plugins_dir;
		$n    = count( $part['files'] );
		while ( $part['i'] < $n ) {
			if ( microtime( true ) >= $deadline && $part['i'] > 0 ) {
				$this->cache_write( $file, $part, true );
				return null;
			}
			$rel = $part['files'][ $part['i'] ];
			$this->scan_file( $base . '/' . $rel, $rel, $part['acc'] );
			$part['i']++;
			if ( microtime( true ) >= $deadline && $part['i'] < $n ) {
				$this->cache_write( $file, $part, true );
				return null;
			}
		}
		$result = $this->finish( $file, $p, $part['acc'], $n );
		$this->cache_write( $file, array(
			'version' => $p['version'],
			'stamp'   => $this->stamp(),
			'result'  => $result,
		) );
		@unlink( $this->cache_path( $file, true ) );
		return $result;
	}

	private function scan_file( $path, $rel, array &$acc ) {
		$name = strtolower( basename( $rel ) );
		if ( 'block.json' === $name ) {
			$acc['blocks']++;
			return;
		}
		$size = (int) @filesize( $path );
		$ext  = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
		if ( 'js' === $ext ) {
			if ( $size > self::MAX_JS || '.min.js' === substr( $name, -7 ) && $size > self::MAX_JS / 2 ) {
				$acc['skipped']++;
				return;
			}
			$this->scan_js( (string) @file_get_contents( $path ), $rel, $acc );
			return;
		}
		if ( $size > self::MAX_PHP ) {
			$acc['skipped']++;
			return;
		}
		$this->scan_php( (string) @file_get_contents( $path ), $rel, $acc, '.asset.php' === substr( $name, -10 ) );
	}

	/** Note one use of a name: count, the first place it was seen, and the name as written. */
	private static function note( array &$list, $name, $where, $shown = null ) {
		if ( isset( $list[ $name ] ) ) {
			$list[ $name ][0]++;
		} else {
			$list[ $name ] = array( 1, $where, null === $shown ? $name : $shown );
		}
	}

	private function scan_js( $src, $rel, array &$acc ) {
		$this->data();
		if ( preg_match_all( '~(?<![A-Za-z0-9_$])wp[.]([A-Za-z]+)(?![A-Za-z0-9_$])(?![[:space:]]*=[^=])~', $src, $m ) ) {
			foreach ( array_unique( $m[1] ) as $w ) {
				if ( isset( $this->look['wp_js'][ $w ] ) ) {
					self::note( $acc['scripts'], $this->look['wp_js'][ $w ], $rel );
				}
			}
		}
		// A script that reads window.React without setting it expects WordPress's copy.
		foreach ( array( 'React' => 'react', 'ReactDOM' => 'react-dom', 'ReactJSXRuntime' => 'react-jsx-runtime' ) as $g => $h ) {
			$w = '(?<![A-Za-z0-9_$])window[.]' . $g . '(?![A-Za-z0-9_$])';
			if ( isset( $this->look['scripts'][ $h ] ) && preg_match( '~' . $w . '~', $src )
				&& ! preg_match( '~' . $w . '[[:space:]]*(?:[|][|]|&&|[?][?])?=[^=]~', $src ) ) {
				self::note( $acc['scripts'], $h, $rel );
			}
		}
	}

	private static function sig( array $t, $i, $dir ) {
		$n = count( $t );
		for ( $i += $dir; $i >= 0 && $i < $n; $i += $dir ) {
			if ( is_array( $t[ $i ] ) && in_array( $t[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $i;
		}
		return -1;
	}

	/** Token kinds that make up a name, on PHP 7 and 8. */
	private static function name_kinds() {
		static $k = null;
		if ( null === $k ) {
			$k = array( T_STRING, T_NS_SEPARATOR );
			foreach ( array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE' ) as $c ) {
				if ( defined( $c ) ) {
					$k[] = constant( $c );
				}
			}
		}
		return $k;
	}

	/** Read a name starting at $i; $i ends on the last token of it. */
	private static function read_name( array $t, &$i ) {
		$kinds = self::name_kinds();
		$name  = '';
		$n     = count( $t );
		while ( $i < $n && is_array( $t[ $i ] ) && in_array( $t[ $i ][0], $kinds, true ) ) {
			$name .= $t[ $i ][1];
			$i++;
		}
		$i--;
		return $name;
	}

	private static function str( $tok ) {
		return is_array( $tok ) && T_CONSTANT_ENCAPSED_STRING === $tok[0] ? substr( $tok[1], 1, -1 ) : null;
	}

	/**
	 * Resolve a class name as PHP would: fully qualified, through a use import, or relative
	 * to the current namespace. Lowercase, without a leading backslash.
	 */
	private static function resolve_class( $name, $ns, array $uses ) {
		$bs = chr( 92 );
		if ( $bs === $name[0] ) {
			return strtolower( substr( $name, 1 ) );
		}
		$parts = explode( $bs, $name, 2 );
		$first = strtolower( $parts[0] );
		if ( isset( $uses[ $first ] ) ) {
			return $uses[ $first ] . ( isset( $parts[1] ) ? $bs . strtolower( $parts[1] ) : '' );
		}
		return strtolower( '' !== $ns ? $ns . $bs . $name : $name );
	}

	private function scan_php( $src, $rel, array &$acc, $is_asset ) {
		$this->data();
		$t = @token_get_all( $src );
		$n = count( $t );
		$bs = chr( 92 );

		// Names this file guards with function_exists() / class_exists() and friends.
		$guard_f = array();
		$guard_c = array();
		for ( $i = 0; $i < $n; $i++ ) {
			if ( is_array( $t[ $i ] ) && T_STRING === $t[ $i ][0] ) {
				$fn = strtolower( $t[ $i ][1] );
				if ( in_array( $fn, array( 'function_exists', 'is_callable', 'class_exists', 'interface_exists', 'trait_exists', 'enum_exists' ), true ) ) {
					$o = self::sig( $t, $i, 1 );
					$a = $o >= 0 && '(' === $t[ $o ] ? self::sig( $t, $o, 1 ) : -1;
					$s = $a >= 0 ? self::str( $t[ $a ] ) : null;
					if ( null !== $s && '' !== $s ) {
						$s = strtolower( ltrim( str_replace( $bs . $bs, $bs, $s ), $bs ) );
						if ( 'function_exists' === $fn || 'is_callable' === $fn ) {
							$guard_f[ $s ] = true;
						} else {
							$guard_c[ $s ] = true;
						}
					}
				}
			}
		}

		// A plugin often checks in one file and calls in another (Akismet checks
		// function_exists( 'wp_register_ability' ) before creating the class that calls it),
		// so names checked anywhere in the plugin don't count either (see finish()).
		$acc['guard_f'] += $guard_f;
		$acc['guard_c'] += $guard_c;

		$ns           = '';
		$uses         = array();
		$depth        = 0;
		$class_depths = array();
		$pending      = false;
		$class_kinds  = array( T_CLASS, T_INTERFACE, T_TRAIT );
		if ( defined( 'T_ENUM' ) ) {
			$class_kinds[] = T_ENUM;
		}
		$no = defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ? T_NULLSAFE_OBJECT_OPERATOR : -102;

		for ( $i = 0; $i < $n; $i++ ) {
			$tok = $t[ $i ];
			if ( '{' === $tok || ( is_array( $tok ) && in_array( $tok[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				$depth++;
				if ( $pending ) {
					$class_depths[] = $depth;
					$pending        = false;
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
			$id = $tok[0];

			// Script handle names in PHP (dependency arrays, wp_enqueue_script calls, *.asset.php).
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$s = substr( $tok[1], 1, -1 );
				if ( isset( $this->look['scripts'][ $s ] ) && ( $is_asset || 0 === strpos( $s, 'wp-' ) || in_array( $s, self::SCRIPT_WORD, true ) ) ) {
					self::note( $acc['scripts'], $s, $rel . ':' . $tok[2] );
				}
				continue;
			}

			if ( T_NAMESPACE === $id ) {
				$j = self::sig( $t, $i, 1 );
				if ( $j >= 0 && is_array( $t[ $j ] ) && in_array( $t[ $j ][0], self::name_kinds(), true ) ) {
					$ns   = self::read_name( $t, $j );
					$uses = array();
				} elseif ( $j >= 0 && '{' === $t[ $j ] ) {
					$ns   = '';
					$uses = array();
				}
				continue;
			}

			// use imports (not trait use inside a class, not closure use).
			if ( T_USE === $id && ! $class_depths ) {
				$p = self::sig( $t, $i, -1 );
				if ( $p >= 0 && ')' === $t[ $p ] ) {
					continue;
				}
				$j    = self::sig( $t, $i, 1 );
				$kind = $j >= 0 && is_array( $t[ $j ] ) && in_array( strtolower( $t[ $j ][1] ), array( 'function', 'const' ), true ) ? 'skip' : 'class';
				$prefix = '';
				$last   = '';
				for ( ; $j >= 0 && $j < $n && ';' !== $t[ $j ]; $j++ ) {
					if ( is_array( $t[ $j ] ) && in_array( $t[ $j ][0], self::name_kinds(), true ) ) {
						$last = strtolower( ltrim( self::read_name( $t, $j ), $bs ) );
						if ( 'class' === $kind && '' !== $last && $bs !== substr( $last, -1 ) ) {
							$full = ltrim( $prefix . $last, $bs );
							$seg  = explode( $bs, $full );
							$uses[ end( $seg ) ] = $full;
						}
					} elseif ( '{' === $t[ $j ] ) {
						$prefix = $last; // group use: prefix ends with a backslash
					} elseif ( is_array( $t[ $j ] ) && T_AS === $t[ $j ][0] ) {
						$a = self::sig( $t, $j, 1 );
						if ( 'class' === $kind && $a >= 0 && is_array( $t[ $a ] ) && T_STRING === $t[ $a ][0] ) {
							$full = ltrim( $prefix . $last, $bs );
							$seg  = explode( $bs, $full );
							unset( $uses[ end( $seg ) ] );
							$uses[ strtolower( $t[ $a ][1] ) ] = $full;
							$j = $a;
						}
					}
				}
				$i = $j;
				continue;
			}

			// Definitions.
			if ( in_array( $id, $class_kinds, true ) ) {
				$p = self::sig( $t, $i, -1 );
				if ( $p >= 0 && is_array( $t[ $p ] ) && T_DOUBLE_COLON === $t[ $p ][0] ) {
					continue;
				}
				if ( $p >= 0 && is_array( $t[ $p ] ) && T_NEW === $t[ $p ][0] ) {
					$pending = true; // anonymous class: no name, but its body holds methods
					continue;
				}
				$j = self::sig( $t, $i, 1 );
				if ( $j >= 0 && is_array( $t[ $j ] ) && T_STRING === $t[ $j ][0] ) {
					$acc['def_c'][ strtolower( '' !== $ns ? $ns . $bs . $t[ $j ][1] : $t[ $j ][1] ) ] = 1;
					$pending = true;
				}
				continue;
			}
			if ( T_FUNCTION === $id ) {
				$j = self::sig( $t, $i, 1 );
				if ( $j >= 0 && '&' === $t[ $j ] ) {
					$j = self::sig( $t, $j, 1 );
				}
				if ( $j >= 0 && is_array( $t[ $j ] ) && T_STRING === $t[ $j ][0] ) {
					if ( ( ! $class_depths || $depth > end( $class_depths ) ) && '' === $ns ) {
						$acc['def_f'][ strtolower( $t[ $j ][1] ) ] = 1;
					}
					$i = $j;
				}
				continue;
			}

			// Class references that fail when the class is missing: new X, extends X,
			// implements X, Y, X::something.
			if ( in_array( $id, array( T_NEW, T_EXTENDS, T_IMPLEMENTS ), true ) ) {
				$j = $i;
				do {
					$j = self::sig( $t, $j, 1 );
					if ( $j < 0 || ! is_array( $t[ $j ] ) || ! in_array( $t[ $j ][0], self::name_kinds(), true ) ) {
						break;
					}
					$line = $t[ $j ][2];
					$name = self::read_name( $t, $j );
					$this->class_use( $name, $ns, $uses, $guard_c, $rel . ':' . $line, $acc );
					$j = self::sig( $t, $j, 1 );
				} while ( T_IMPLEMENTS === $id && $j >= 0 && ',' === $t[ $j ] );
				continue;
			}

			if ( in_array( $id, self::name_kinds(), true ) ) {
				$start = $i;
				$line  = $tok[2];
				$name  = self::read_name( $t, $i );
				$next  = self::sig( $t, $i, 1 );
				if ( $next < 0 ) {
					continue;
				}
				if ( is_array( $t[ $next ] ) && T_DOUBLE_COLON === $t[ $next ][0] ) {
					// X::class only names the class; it doesn't need it to exist.
					$after = self::sig( $t, $next, 1 );
					if ( ! ( $after >= 0 && is_array( $t[ $after ] ) && T_CLASS === $t[ $after ][0] ) ) {
						$this->class_use( $name, $ns, $uses, $guard_c, $rel . ':' . $line, $acc );
					}
					continue;
				}
				if ( '(' !== $t[ $next ] ) {
					continue;
				}
				// A call. Global only: a plain or fully qualified name, not a namespaced one, a method or a declaration.
				$prev = self::sig( $t, $start, -1 );
				if ( $prev >= 0 && is_array( $t[ $prev ] ) && in_array( $t[ $prev ][0], array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_DOUBLE_COLON, $no, T_CONST ), true ) ) {
					continue;
				}
				if ( $prev >= 0 && '&' === $t[ $prev ] ) {
					$pp = self::sig( $t, $prev, -1 );
					if ( $pp >= 0 && is_array( $t[ $pp ] ) && T_FUNCTION === $t[ $pp ][0] ) {
						continue;
					}
				}
				$shown = ltrim( $name, $bs );
				if ( false !== strpos( $shown, $bs ) ) {
					continue;
				}
				$fname = strtolower( $shown );
				if ( isset( $guard_f[ $fname ] ) ) {
					continue;
				}
				if ( isset( $this->look['functions'][ $fname ] ) || isset( $this->look['stubs'][ $fname ] ) ) {
					self::note( $acc['calls_f'], $fname, $rel . ':' . $line, $shown );
				}
			}
		}
	}

	private function class_use( $name, $ns, array $uses, array $guard_c, $where, array &$acc ) {
		$l = strtolower( $name );
		if ( in_array( $l, array( 'self', 'static', 'parent' ), true ) ) {
			return;
		}
		$full = self::resolve_class( $name, $ns, $uses );
		if ( isset( $this->look['classes'][ $full ] ) && ! isset( $guard_c[ $full ] ) ) {
			// Show the class as written where it's a plain global name (WP_Block_Type_Registry).
			$parts = explode( chr( 92 ), ltrim( $name, chr( 92 ) ) );
			self::note( $acc['calls_c'], $full, $where, strtolower( end( $parts ) ) === $full ? end( $parts ) : $full );
		}
	}

	/** Turn what was collected into the plugin's result. */
	private function finish( $file, array $p, array $acc, $nfiles ) {
		$pick = function ( array $list, $skip ) {
			$out = array();
			foreach ( $list as $name => $info ) {
				if ( ! $skip( $name ) ) {
					$out[ $name ] = array(
						'name'  => isset( $info[2] ) ? (string) $info[2] : (string) $name,
						'count' => (int) $info[0],
						'at'    => (string) $info[1],
					);
				}
			}
			uasort( $out, function ( $a, $b ) {
				return $b['count'] - $a['count'];
			} );
			return array_slice( $out, 0, self::LIST_LIMIT, true );
		};
		$def_f = $acc['def_f'] + $acc['guard_f'];
		$def_c = $acc['def_c'] + $acc['guard_c'];
		$own_f = $acc['def_f'];
		$look  = $this->look;
		// Functions PHP itself has (WordPress ships polyfills for some newer PHP functions;
		// WordPress isn't loaded here, so function_exists() sees only PHP's own).
		$functions = $pick( $acc['calls_f'], function ( $f ) use ( $def_f, $look ) {
			return isset( $def_f[ $f ] ) || isset( $look['stubs'][ $f ] ) || function_exists( $f );
		} );
		$stubs = $pick( $acc['calls_f'], function ( $f ) use ( $own_f, $look ) {
			return isset( $own_f[ $f ] ) || ! isset( $look['stubs'][ $f ] );
		} );
		$classes = $pick( $acc['calls_c'], function ( $c ) use ( $def_c ) {
			return isset( $def_c[ $c ] ) || class_exists( $c, false ) || interface_exists( $c, false );
		} );
		$scripts = $pick( $acc['scripts'], function ( $h ) {
			return false;
		} );
		return array(
			'name'         => $p['name'],
			'version'      => $p['version'],
			'requires'     => $p['requires'],
			'requires_php' => $p['requires_php'],
			'functions'    => $functions,
			'classes'      => $classes,
			'stubs'        => $stubs,
			'scripts'      => $scripts,
			'blocks'       => (int) $acc['blocks'],
			'files'        => (int) $nfiles,
			'skipped'      => (int) $acc['skipped'],
			'scanned'      => time(),
		);
	}
}

endif;

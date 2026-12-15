<?php
/**
 * Registers the WordPress script packages ClassicPress leaves out.
 *
 * WordPress skips a script whose dependency isn't registered, and prints nothing in its place:
 * a plugin settings page built with React (Font Awesome's, for one) comes up as an empty box on
 * ClassicPress, with no error. This registers WordPress's own built files for those handles,
 * with WordPress's dependencies and versions (includes/packages.php, made by
 * tools/build-script-packages.php), plus the inline setup WordPress adds to some of them
 * (the REST address and nonce for wp-api-fetch, date settings, and so on).
 *
 * Registering loads nothing: a script is only sent to a browser on a page that asks for it.
 * A handle that is already registered (by ClassicPress, WordPress or another plugin) is left
 * alone, so this does nothing on WordPress and never replaces ClassicPress's wp-hooks or wp-i18n.
 *
 * @package CP_Script_Packages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPSP_Loader {

	/** Option holding group => true/false. A group not in it is on. */
	const OPTION = 'cpsp_groups';

	/** @var CPSP_Loader|null */
	private static $instance = null;

	/** @var array|null Contents of includes/packages.php. */
	private $data = null;

	/** @var array Handles this plugin registered, handle => group. */
	public $added = array();

	/** @var array Handles left alone because something else registered them first, handle => group. */
	public $skipped = array();

	/** @var array WP_Scripts / WP_Styles objects already handled, by object hash. */
	private $done = array();

	/** @return CPSP_Loader */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hook() {
		add_action( 'wp_default_scripts', array( $this, 'scripts' ), 20 );
		add_action( 'wp_default_styles', array( $this, 'styles' ), 20 );

		// Something may have set up the script registry before this plugin loaded.
		if ( isset( $GLOBALS['wp_scripts'] ) && $GLOBALS['wp_scripts'] instanceof WP_Scripts ) {
			$this->scripts( $GLOBALS['wp_scripts'] );
		}
		if ( isset( $GLOBALS['wp_styles'] ) && $GLOBALS['wp_styles'] instanceof WP_Styles ) {
			$this->styles( $GLOBALS['wp_styles'] );
		}
	}

	/** @return array WordPress version, build date and groups, from includes/packages.php. */
	public function data() {
		if ( null === $this->data ) {
			$file       = CPSP_DIR . 'includes/packages.php';
			$data       = is_file( $file ) ? include $file : array();
			$this->data = is_array( $data ) && isset( $data['groups'] ) ? $data : array(
				'wordpress' => '',
				'built'     => '',
				'groups'    => array(),
			);
		}
		return $this->data;
	}

	/**
	 * Groups that are on, group => true. A group another one needs is on whenever that one is.
	 *
	 * @return array
	 */
	public function enabled() {
		$data  = $this->data();
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$on    = array();
		foreach ( $data['groups'] as $key => $g ) {
			if ( ! isset( $saved[ $key ] ) || $saved[ $key ] ) {
				$on[ $key ] = true;
			}
		}
		/**
		 * Filters which groups are registered.
		 *
		 * @param array $on Group key => true.
		 */
		$on = (array) apply_filters( 'cpsp_groups', $on );
		foreach ( array_keys( $on ) as $key ) {
			if ( isset( $data['groups'][ $key ] ) ) {
				foreach ( $data['groups'][ $key ]['requires'] as $need ) {
					$on[ $need ] = true;
				}
			}
		}
		return $on;
	}

	/**
	 * Registers the scripts of every group that's on.
	 *
	 * @param WP_Scripts $scripts Script registry.
	 */
	public function scripts( $scripts ) {
		$id = 's' . spl_object_hash( $scripts );
		if ( isset( $this->done[ $id ] ) ) {
			return;
		}
		$this->done[ $id ] = true;

		$data = $this->data();
		$on   = $this->enabled();
		foreach ( $data['groups'] as $key => $g ) {
			if ( empty( $on[ $key ] ) ) {
				continue;
			}
			foreach ( $g['scripts'] as $handle => $s ) {
				if ( isset( $scripts->registered[ $handle ] ) ) {
					if ( ! isset( $this->added[ $handle ] ) ) {
						$this->skipped[ $handle ] = $key;
					}
					continue;
				}
				$scripts->add( $handle, CPSP_URL . $s['file'], $s['deps'], $s['ver'], 1 );
				if ( in_array( 'wp-i18n', $s['deps'], true ) ) {
					$scripts->set_translations( $handle );
				}
				$this->added[ $handle ] = $key;
			}
		}

		// The inline setup needs the locale and the logged-in user, which exist from init on.
		if ( did_action( 'init' ) ) {
			$this->inline( $scripts );
		} else {
			add_action(
				'init',
				function () use ( $scripts ) {
					$this->inline( $scripts );
				},
				20
			);
		}
	}

	/**
	 * Registers the styles of every group that's on.
	 *
	 * @param WP_Styles $styles Style registry.
	 */
	public function styles( $styles ) {
		$id = 'c' . spl_object_hash( $styles );
		if ( isset( $this->done[ $id ] ) ) {
			return;
		}
		$this->done[ $id ] = true;

		$data = $this->data();
		$on   = $this->enabled();
		foreach ( $data['groups'] as $key => $g ) {
			if ( empty( $on[ $key ] ) ) {
				continue;
			}
			foreach ( $g['styles'] as $handle => $s ) {
				if ( isset( $styles->registered[ $handle ] ) ) {
					continue;
				}
				$styles->add( $handle, CPSP_URL . $s['file'], $s['deps'], $data['wordpress'] );
				// WP_Styles swaps style.min.css for style-rtl.min.css in right-to-left languages.
				$styles->add_data( $handle, 'rtl', 'replace' );
				$styles->add_data( $handle, 'suffix', '.min' );
				$styles->add_data( $handle, 'path', CPSP_DIR . $s['file'] );
			}
		}
	}

	/**
	 * The inline scripts WordPress adds to these packages (wp_default_packages_vendor and
	 * wp_default_packages_inline_scripts in WordPress's script-loader.php), for the ones this
	 * plugin registered.
	 *
	 * @param WP_Scripts $scripts Script registry.
	 */
	public function inline( $scripts ) {
		$id = 'i' . spl_object_hash( $scripts );
		if ( isset( $this->done[ $id ] ) ) {
			return;
		}
		$this->done[ $id ] = true;

		global $wp_locale;
		$nl   = chr( 10 );
		$json = JSON_HEX_TAG | JSON_UNESCAPED_SLASHES;
		$mine = $this->added;

		if ( isset( $mine['lodash'] ) ) {
			$scripts->add_inline_script( 'lodash', 'window.lodash = _.noConflict();' );
		}

		if ( isset( $mine['wp-api-fetch'] ) ) {
			$scripts->add_inline_script(
				'wp-api-fetch',
				sprintf( 'wp.apiFetch.use( wp.apiFetch.createRootURLMiddleware( "%s" ) );', esc_url_raw( get_rest_url() ) ),
				'after'
			);
			$scripts->add_inline_script(
				'wp-api-fetch',
				implode(
					$nl,
					array(
						sprintf( 'wp.apiFetch.nonceMiddleware = wp.apiFetch.createNonceMiddleware( "%s" );', wp_installing() ? '' : wp_create_nonce( 'wp_rest' ) ),
						'wp.apiFetch.use( wp.apiFetch.nonceMiddleware );',
						'wp.apiFetch.use( wp.apiFetch.mediaUploadMiddleware );',
						sprintf( 'wp.apiFetch.nonceEndpoint = "%s";', esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ) ),
					)
				),
				'after'
			);
		}

		if ( isset( $mine['wp-data'] ) ) {
			// WordPress's older wp-data persistence (remembers some interface choices per user).
			$scripts->add_inline_script(
				'wp-data',
				implode(
					$nl,
					array(
						'( function() {',
						'	var userId = ' . get_current_user_id() . ';',
						'	var storageKey = "WP_DATA_USER_" + userId;',
						'	wp.data.use( wp.data.plugins.persistence, { storageKey: storageKey } );',
						'} )();',
					)
				)
			);
		}

		if ( ! $wp_locale ) {
			return;
		}

		if ( isset( $mine['moment'] ) ) {
			$scripts->add_inline_script(
				'moment',
				sprintf(
					"moment.updateLocale( '%s', %s );",
					esc_js( get_user_locale() ),
					wp_json_encode(
						array(
							'months'         => array_values( $wp_locale->month ),
							'monthsShort'    => array_values( $wp_locale->month_abbrev ),
							'weekdays'       => array_values( $wp_locale->weekday ),
							'weekdaysShort'  => array_values( $wp_locale->weekday_abbrev ),
							'week'           => array( 'dow' => (int) get_option( 'start_of_week', 0 ) ),
							'longDateFormat' => array(
								'LT'   => get_option( 'time_format', __( 'g:i a' ) ),
								'LTS'  => null,
								'L'    => null,
								'LL'   => get_option( 'date_format', __( 'F j, Y' ) ),
								'LLL'  => __( 'F j, Y g:i a' ),
								'LLLL' => null,
							),
						),
						$json
					)
				),
				'after'
			);
		}

		if ( isset( $mine['wp-date'] ) ) {
			$tz_string = (string) get_option( 'timezone_string', 'UTC' );
			$tz_abbr   = '';
			if ( '' !== $tz_string ) {
				try {
					$now     = new DateTime( 'now', new DateTimeZone( $tz_string ) );
					$tz_abbr = $now->format( 'T' );
				} catch ( Exception $e ) {
					$tz_abbr = '';
				}
			}
			$offset = get_option( 'gmt_offset', 0 );
			$scripts->add_inline_script(
				'wp-date',
				sprintf(
					'wp.date.setSettings( %s );',
					wp_json_encode(
						array(
							'l10n'     => array(
								'locale'        => get_user_locale(),
								'months'        => array_values( $wp_locale->month ),
								'monthsShort'   => array_values( $wp_locale->month_abbrev ),
								'weekdays'      => array_values( $wp_locale->weekday ),
								'weekdaysShort' => array_values( $wp_locale->weekday_abbrev ),
								'meridiem'      => (object) $wp_locale->meridiem,
								'relative'      => array(
									/* translators: %s: Duration. */
									'future' => __( '%s from now' ),
									/* translators: %s: Duration. */
									'past'   => __( '%s ago' ),
									's'      => __( 'a second' ),
									/* translators: %d: Duration in seconds. */
									'ss'     => __( '%d seconds' ),
									'm'      => __( 'a minute' ),
									/* translators: %d: Duration in minutes. */
									'mm'     => __( '%d minutes' ),
									'h'      => __( 'an hour' ),
									/* translators: %d: Duration in hours. */
									'hh'     => __( '%d hours' ),
									'd'      => __( 'a day' ),
									/* translators: %d: Duration in days. */
									'dd'     => __( '%d days' ),
									'M'      => __( 'a month' ),
									/* translators: %d: Duration in months. */
									'MM'     => __( '%d months' ),
									'y'      => __( 'a year' ),
									/* translators: %d: Duration in years. */
									'yy'     => __( '%d years' ),
								),
								'startOfWeek'   => (int) get_option( 'start_of_week', 0 ),
							),
							'formats'  => array(
								'time'                => get_option( 'time_format', __( 'g:i a' ) ),
								'date'                => get_option( 'date_format', __( 'F j, Y' ) ),
								'datetime'            => __( 'F j, Y g:i a' ),
								'datetimeAbbreviated' => __( 'M j, Y g:i a' ),
							),
							'timezone' => array(
								'offset'          => (float) $offset,
								'offsetFormatted' => str_replace( array( '.25', '.5', '.75' ), array( ':15', ':30', ':45' ), (string) $offset ),
								'string'          => $tz_string,
								'abbr'            => $tz_abbr,
							),
						),
						$json
					)
				),
				'after'
			);
		}
	}
}

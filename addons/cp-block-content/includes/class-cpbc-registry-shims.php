<?php
/**
 * Block registry class shims.
 *
 * ClassicPress polyfills the block *functions* - register_block_pattern(),
 * register_block_pattern_category(), register_block_style() and the rest - in
 * wp-includes/classicpress/class-wp-compat.php, and stubs two classes,
 * WP_Block_Type and WP_Block_Template. It stubs none of the registry classes.
 *
 * Block themes routinely reach past the functions and address the registries
 * directly, the commonest pattern being:
 *
 *     if ( ! WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( $name ) ) {
 *         register_block_pattern_category( $name, $properties );
 *     }
 *
 * On ClassicPress that is an immediate fatal error, thrown on init before the
 * admin can load, which leaves no way in to switch themes.
 *
 * These are working registries rather than no-op stubs: they store what is
 * registered and answer is_registered() truthfully, so guard clauses like the
 * one above behave the way their author intended. Nothing is rendered from
 * them - CPBC_Patterns reads pattern files from disk instead - but the theme
 * loads, and its patterns and templates become reachable.
 *
 * Every class is guarded with class_exists(), so this file is inert on
 * WordPress and on any future ClassicPress that ships its own.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Block_Pattern_Categories_Registry' ) ) {
	/**
	 * Registry of block pattern categories.
	 */
	final class WP_Block_Pattern_Categories_Registry {

		/**
		 * Registered categories, keyed by name.
		 *
		 * @var array
		 */
		private $registered_categories = array();

		/**
		 * Singleton.
		 *
		 * @var WP_Block_Pattern_Categories_Registry|null
		 */
		private static $instance = null;

		/**
		 * Register a pattern category.
		 *
		 * @param string $category_name       Category name.
		 * @param array  $category_properties Category properties, expects 'label'.
		 * @return bool True on success.
		 */
		public function register( $category_name, $category_properties ) {
			if ( ! isset( $category_name ) || ! is_string( $category_name ) ) {
				return false;
			}

			$this->registered_categories[ $category_name ] = array_merge(
				array( 'name' => $category_name ),
				(array) $category_properties
			);

			return true;
		}

		/**
		 * Unregister a pattern category.
		 *
		 * @param string $category_name Category name.
		 * @return bool True on success.
		 */
		public function unregister( $category_name ) {
			if ( ! $this->is_registered( $category_name ) ) {
				return false;
			}

			unset( $this->registered_categories[ $category_name ] );

			return true;
		}

		/**
		 * Retrieve a registered pattern category.
		 *
		 * @param string $category_name Category name.
		 * @return array|null
		 */
		public function get_registered( $category_name ) {
			if ( ! $this->is_registered( $category_name ) ) {
				return null;
			}

			return $this->registered_categories[ $category_name ];
		}

		/**
		 * All registered pattern categories.
		 *
		 * @return array
		 */
		public function get_all_registered() {
			return array_values( $this->registered_categories );
		}

		/**
		 * Whether a pattern category is registered.
		 *
		 * @param string $category_name Category name.
		 * @return bool
		 */
		public function is_registered( $category_name ) {
			return isset( $this->registered_categories[ $category_name ] );
		}

		/**
		 * Singleton accessor.
		 *
		 * @return WP_Block_Pattern_Categories_Registry
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}
	}
}

if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
	/**
	 * Registry of block patterns.
	 */
	final class WP_Block_Patterns_Registry {

		/**
		 * Registered patterns, keyed by name.
		 *
		 * @var array
		 */
		private $registered_patterns = array();

		/**
		 * Singleton.
		 *
		 * @var WP_Block_Patterns_Registry|null
		 */
		private static $instance = null;

		/**
		 * Register a pattern.
		 *
		 * @param string $pattern_name       Pattern name, including namespace.
		 * @param array  $pattern_properties Pattern properties.
		 * @return bool True on success.
		 */
		public function register( $pattern_name, $pattern_properties ) {
			if ( ! isset( $pattern_name ) || ! is_string( $pattern_name ) ) {
				return false;
			}

			$this->registered_patterns[ $pattern_name ] = array_merge(
				array( 'name' => $pattern_name ),
				(array) $pattern_properties
			);

			return true;
		}

		/**
		 * Unregister a pattern.
		 *
		 * @param string $pattern_name Pattern name.
		 * @return bool True on success.
		 */
		public function unregister( $pattern_name ) {
			if ( ! $this->is_registered( $pattern_name ) ) {
				return false;
			}

			unset( $this->registered_patterns[ $pattern_name ] );

			return true;
		}

		/**
		 * Retrieve a registered pattern.
		 *
		 * @param string $pattern_name Pattern name.
		 * @return array|null
		 */
		public function get_registered( $pattern_name ) {
			if ( ! $this->is_registered( $pattern_name ) ) {
				return null;
			}

			return $this->registered_patterns[ $pattern_name ];
		}

		/**
		 * All registered patterns.
		 *
		 * @return array
		 */
		public function get_all_registered() {
			return array_values( $this->registered_patterns );
		}

		/**
		 * Whether a pattern is registered.
		 *
		 * @param string $pattern_name Pattern name.
		 * @return bool
		 */
		public function is_registered( $pattern_name ) {
			return isset( $this->registered_patterns[ $pattern_name ] );
		}

		/**
		 * Singleton accessor.
		 *
		 * @return WP_Block_Patterns_Registry
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}
	}
}

if ( ! class_exists( 'WP_Block_Styles_Registry' ) ) {
	/**
	 * Registry of block styles.
	 */
	final class WP_Block_Styles_Registry {

		/**
		 * Registered styles, keyed by block name then style name.
		 *
		 * @var array
		 */
		private $registered_block_styles = array();

		/**
		 * Singleton.
		 *
		 * @var WP_Block_Styles_Registry|null
		 */
		private static $instance = null;

		/**
		 * Register a block style.
		 *
		 * @param string|array $block_name       Block name, or an array of them.
		 * @param array        $style_properties Style properties, expects 'name'.
		 * @return bool True on success.
		 */
		public function register( $block_name, $style_properties ) {
			if ( is_array( $block_name ) ) {
				$result = true;

				foreach ( $block_name as $name ) {
					if ( ! $this->register( $name, $style_properties ) ) {
						$result = false;
					}
				}

				return $result;
			}

			if ( ! isset( $block_name ) || ! is_string( $block_name ) ) {
				return false;
			}

			if ( empty( $style_properties['name'] ) || ! is_string( $style_properties['name'] ) ) {
				return false;
			}

			$this->registered_block_styles[ $block_name ][ $style_properties['name'] ] = $style_properties;

			return true;
		}

		/**
		 * Unregister a block style.
		 *
		 * @param string $block_name Block name.
		 * @param string $style_name Style name.
		 * @return bool True on success.
		 */
		public function unregister( $block_name, $style_name ) {
			if ( ! $this->is_registered( $block_name, $style_name ) ) {
				return false;
			}

			unset( $this->registered_block_styles[ $block_name ][ $style_name ] );

			return true;
		}

		/**
		 * Retrieve registered styles for a block, or one named style.
		 *
		 * @param string      $block_name Block name.
		 * @param string|null $style_name Optional style name.
		 * @return array|null
		 */
		public function get_registered( $block_name, $style_name = null ) {
			if ( null === $style_name ) {
				if ( ! isset( $this->registered_block_styles[ $block_name ] ) ) {
					return null;
				}

				return $this->registered_block_styles[ $block_name ];
			}

			if ( ! $this->is_registered( $block_name, $style_name ) ) {
				return null;
			}

			return $this->registered_block_styles[ $block_name ][ $style_name ];
		}

		/**
		 * All registered block styles.
		 *
		 * @return array
		 */
		public function get_all_registered() {
			return $this->registered_block_styles;
		}

		/**
		 * Whether a block, or a named style on a block, is registered.
		 *
		 * @param string      $block_name Block name.
		 * @param string|null $style_name Optional style name.
		 * @return bool
		 */
		public function is_registered( $block_name, $style_name = null ) {
			if ( null === $style_name ) {
				return isset( $this->registered_block_styles[ $block_name ] );
			}

			return isset( $this->registered_block_styles[ $block_name ][ $style_name ] );
		}

		/**
		 * Singleton accessor.
		 *
		 * @return WP_Block_Styles_Registry
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}
	}
}

if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
	/**
	 * Registry of block types.
	 *
	 * register() stores the arguments and returns false, matching what
	 * ClassicPress's own register_block_type() polyfill returns. Code that
	 * expects a WP_Block_Type object back is already broken on ClassicPress and
	 * this does not change that - it only stops the lookup methods fataling.
	 */
	final class WP_Block_Type_Registry {

		/**
		 * Registered block types, keyed by name.
		 *
		 * @var array
		 */
		private $registered_block_types = array();

		/**
		 * Singleton.
		 *
		 * @var WP_Block_Type_Registry|null
		 */
		private static $instance = null;

		/**
		 * Register a block type.
		 *
		 * @param string $name Block name, including namespace.
		 * @param array  $args Block type arguments.
		 * @return false
		 */
		public function register( $name, $args = array() ) {
			if ( isset( $name ) && is_string( $name ) ) {
				$this->registered_block_types[ $name ] = (array) $args;
			}

			return false;
		}

		/**
		 * Unregister a block type.
		 *
		 * @param string $name Block name.
		 * @return false
		 */
		public function unregister( $name ) {
			unset( $this->registered_block_types[ $name ] );

			return false;
		}

		/**
		 * Retrieve a registered block type's arguments.
		 *
		 * @param string $name Block name.
		 * @return array|null
		 */
		public function get_registered( $name ) {
			if ( ! $this->is_registered( $name ) ) {
				return null;
			}

			return $this->registered_block_types[ $name ];
		}

		/**
		 * All registered block types.
		 *
		 * @return array
		 */
		public function get_all_registered() {
			return $this->registered_block_types;
		}

		/**
		 * Whether a block type is registered.
		 *
		 * @param string $name Block name.
		 * @return bool
		 */
		public function is_registered( $name ) {
			return isset( $this->registered_block_types[ $name ] );
		}

		/**
		 * Singleton accessor.
		 *
		 * @return WP_Block_Type_Registry
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}
	}
}

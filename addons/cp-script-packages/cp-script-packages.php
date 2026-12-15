<?php
/**
 * Plugin Name:       Script Packages for ClassicPress
 * Plugin URI:        https://github.com/DannyCarlton/ClassicCommand
 * Description:       Registers the WordPress JavaScript packages ClassicPress leaves out (React, wp-element, wp-api-fetch, wp-components, wp-data and what they need), so plugin screens built with them draw instead of coming up blank. Groups can be switched off under Settings, Script Packages. Nothing loads until a page asks for it.
 * Version:           1.0.0
 * Requires PHP:      7.4
 * Author:            Danny Carlton
 * Author URI:        https://dannycarlton.org/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cp-script-packages
 *
 * @package CP_Script_Packages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CPSP_VERSION', '1.0.0' );
define( 'CPSP_FILE', __FILE__ );
define( 'CPSP_DIR', plugin_dir_path( __FILE__ ) );
define( 'CPSP_URL', plugin_dir_url( __FILE__ ) );

require_once CPSP_DIR . 'includes/class-cpsp-loader.php';

CPSP_Loader::instance()->hook();

if ( is_admin() ) {
	require_once CPSP_DIR . 'includes/class-cpsp-admin.php';
	CPSP_Admin::hook();
}

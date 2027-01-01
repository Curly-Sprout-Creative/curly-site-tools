<?php
/**
 * Plugin Name:       Curly Site Tools
 * Plugin URI:        https://github.com/Curly-Sprout-Creative/curly-site-tools
 * Description:       A set of small site-level hardening and behavior toggles for Curly Sprout sites. Admin can enable or disable each change under Tools > Curly Site Tools.
 * Version:           1.5.1
 * Author:            Curly Sprout Creative
 * License:           GPL-2.0-or-later
 * Text Domain:       curly-site-tools
 *
 * @package CurlySiteTools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CURLY_SITE_TOOLS_VERSION', '1.5.1' );
define( 'CURLY_SITE_TOOLS_FILE', __FILE__ );
define( 'CURLY_SITE_TOOLS_DIR', plugin_dir_path( __FILE__ ) );
define( 'CURLY_SITE_TOOLS_URL', plugin_dir_url( __FILE__ ) );

require_once CURLY_SITE_TOOLS_DIR . 'includes/class-curly-site-tools.php';

/**
 * Admin-facing plugin name. Defaults to "Curly Site Tools"; a site can set
 * the `curly_site_tools_brand_name` option (e.g. "Grant's Site Tools" on
 * SDA-managed sites) or use the same-named filter.
 *
 * @return string
 */
function curly_site_tools_brand_name() {
	$name = get_option( 'curly_site_tools_brand_name', '' );
	if ( ! is_string( $name ) || '' === trim( $name ) ) {
		$name = __( 'Curly Site Tools', 'curly-site-tools' );
	}
	return trim( (string) apply_filters( 'curly_site_tools_brand_name', $name ) );
}

/**
 * Bootstrap the plugin.
 */
function curly_site_tools() {
	return Curly_Site_Tools::instance();
}

curly_site_tools();

// Per-site admin display name in the Plugins list (keeps slug/text domain stable).
add_filter(
	'all_plugins',
	function ( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		$key = plugin_basename( CURLY_SITE_TOOLS_FILE );
		if ( isset( $plugins[ $key ]['Name'] ) ) {
			$plugins[ $key ]['Name'] = curly_site_tools_brand_name();
		}
		return $plugins;
	}
);

/**
 * Plugin update checker (GitHub Releases, public repo — no auth needed).
 */
require_once CURLY_SITE_TOOLS_DIR . 'vendor/plugin-update-checker/plugin-update-checker.php';
if ( class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
	$curly_site_tools_updater = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/Curly-Sprout-Creative/curly-site-tools/',
		__FILE__,
		'curly-site-tools'
	);
}

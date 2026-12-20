<?php
/**
 * Plugin Name:       Blotato
 * Description:       Shares your new posts to your social media accounts through Blotato as soon as they're published, and manages your Blotato scheduled posts, posting times, inbox, DM automations, analytics and content.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 11.2
 * WC tested up to:      11.3
 * Author:            Blotato
 * Author URI:        https://www.blotato.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       blotato
 *
 * @package Blotato
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BLOTATO_AS_VERSION', '1.0.0' );
define( 'BLOTATO_AS_FILE', __FILE__ );
define( 'BLOTATO_AS_DIR', plugin_dir_path( __FILE__ ) );
define( 'BLOTATO_AS_URL', plugin_dir_url( __FILE__ ) );

require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-api.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-settings.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-log.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-sharer.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-meta-box.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-admin.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-woo.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-pages.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-posts-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-slots-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-inbox-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-automations-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-analytics-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-create-page.php';
require_once BLOTATO_AS_DIR . 'includes/class-blotato-as-account-page.php';

Blotato_AS_Sharer::init();

if ( is_admin() ) {
	Blotato_AS_Admin::init();
	Blotato_AS_Pages::init();
	Blotato_AS_Meta_Box::init();
}

// The plugin doesn't read or write orders, so it works with High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BLOTATO_AS_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			Blotato_AS_Woo::init();
		}
	}
);

register_deactivation_hook( __FILE__, array( 'Blotato_AS_Sharer', 'unschedule_all' ) );

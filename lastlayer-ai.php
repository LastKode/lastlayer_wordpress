<?php
/**
 * Plugin Name:       LastLayer AI — Live 3D Avatar & Chat for WordPress & WooCommerce
 * Plugin URI:        https://lastlayer.dev
 * Description:       Turn your WordPress pages, posts, and WooCommerce product catalog into an instant RAG Cognitive Layer with an embeddable AI Sales & Customer Support Chat and Live 3D Talking Avatar.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Tested up to:      6.7
 * Requires PHP:      7.4
 * Author:            LastLayer
 * Author URI:        https://lastlayer.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lastlayer-ai
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   9.5
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LASTLAYER_AI_VERSION', '1.0.0' );
define( 'LASTLAYER_AI_PLUGIN_FILE', __FILE__ );
define( 'LASTLAYER_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LASTLAYER_AI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LASTLAYER_AI_OPTION_KEY', 'lastlayer_ai_settings' );
define( 'LASTLAYER_AI_API_BASE', 'https://sys.lastlayer.dev' );

require_once LASTLAYER_AI_PLUGIN_DIR . 'includes/class-lastlayer-api-client.php';
require_once LASTLAYER_AI_PLUGIN_DIR . 'includes/class-lastlayer-content-sync.php';
require_once LASTLAYER_AI_PLUGIN_DIR . 'includes/class-lastlayer-woocommerce-rest.php';
require_once LASTLAYER_AI_PLUGIN_DIR . 'includes/class-lastlayer-frontend.php';
require_once LASTLAYER_AI_PLUGIN_DIR . 'admin/class-lastlayer-admin.php';

/**
 * Retrieve merged plugin settings with safe defaults.
 *
 * @return array<string, mixed>
 */
function lastlayer_ai_get_settings() {
	$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	if ( empty( $site_name ) ) {
		$site_name = 'Our Website';
	}

	$has_wc = class_exists( 'WooCommerce' );

	$defaults = array(
		'api_base'             => LASTLAYER_AI_API_BASE,
		'api_key'              => '',
		'key_prefix'           => '',
		'connected_username'   => '',
		'connected_email'      => '',
		'webhook_secret'       => '',
		'layer_id'             => '',
		'layer_full_name'      => '',
		'app_id'               => '',
		'app_key'              => '',
		'widget_enabled'       => true,
		'widget_visibility'    => 'all', // all | shop_only | exclude_checkout.
		'hide_on_checkout'     => true,
		'role_preset'          => 'sales_and_support', // sales | support | sales_and_support.
		'widget_mode'          => 'both_chat_first', // both_chat_first | both_avatar_first | chat_only | avatar_only.
		'avatar_id'            => 'lam_stock_clara',
		'bot_name'             => $site_name . ' Concierge',
		'subtitle'             => 'Sales & Support · Powered by LastLayer',
		'launcher_label'       => 'Ask Sales & Support',
		'welcome_message'      => $has_wc
			? sprintf( 'Hi! Welcome to %s. Ask me about products, sizing, stock availability, or your order!', $site_name )
			: sprintf( 'Hi! Welcome to %s. How can I help you today?', $site_name ),
		'accent_color'         => '#2563eb',
		'position'             => 'bottom-right',
		'custom_instructions'  => '',
		'frontier_model'       => 'deepseek-v4.1-flash',
		'collect_email'        => true,
		'speak_greeting'       => true,
		'sync_post_types'      => $has_wc ? array( 'page', 'post', 'product' ) : array( 'page', 'post' ),
		'excluded_ids'         => '',
		'auto_sync_on_save'    => true,
		'woocommerce_tools'    => true,
		'pass_logged_in_user'  => false,
		'last_sync_at'         => '',
		'last_sync_files'      => 0,
		'last_sync_chunks'     => 0,
		'last_sync_chars'      => 0,
	);

	$saved = get_option( LASTLAYER_AI_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	$settings = wp_parse_args( $saved, $defaults );

	if ( empty( $settings['webhook_secret'] ) ) {
		$settings['webhook_secret'] = wp_generate_password( 40, false, false );
		update_option( LASTLAYER_AI_OPTION_KEY, $settings, false );
	}

	return $settings;
}

/**
 * Persist updated settings array cleanly.
 *
 * @param array<string, mixed> $updates Partial or full settings map.
 * @return array<string, mixed>
 */
function lastlayer_ai_update_settings( $updates ) {
	$current = lastlayer_ai_get_settings();
	$merged  = array_merge( $current, $updates );
	update_option( LASTLAYER_AI_OPTION_KEY, $merged, false );
	return $merged;
}

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Plugin activation hook: initialize secret & default options.
 */
function lastlayer_ai_activate() {
	lastlayer_ai_get_settings();
}
register_activation_hook( __FILE__, 'lastlayer_ai_activate' );

/**
 * Bootstrap plugin components on plugins_loaded.
 */
function lastlayer_ai_bootstrap() {
	LastLayer_AI_Content_Sync::init();
	LastLayer_AI_WooCommerce_REST::init();
	LastLayer_AI_Frontend::init();

	if ( is_admin() ) {
		LastLayer_AI_Admin::init();
	}
}
add_action( 'plugins_loaded', 'lastlayer_ai_bootstrap' );

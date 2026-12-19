<?php
/**
 * WordPress Admin Dashboard, 1-Click Connect Callback & AJAX Provision/Sync Handlers.
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LastLayer_AI_Admin {

	/**
	 * Register admin menu, scripts, OAuth callback handler, and AJAX actions.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_connect_callback' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LASTLAYER_AI_PLUGIN_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );

		add_action( 'wp_ajax_lastlayer_ai_save_api_key', array( __CLASS__, 'ajax_save_api_key' ) );
		add_action( 'wp_ajax_lastlayer_ai_disconnect', array( __CLASS__, 'ajax_disconnect' ) );
		add_action( 'wp_ajax_lastlayer_ai_get_connect_url', array( __CLASS__, 'ajax_get_connect_url' ) );
		add_action( 'wp_ajax_lastlayer_ai_save_and_provision', array( __CLASS__, 'ajax_save_and_provision' ) );
		add_action( 'wp_ajax_lastlayer_ai_prepare_sync', array( __CLASS__, 'ajax_prepare_sync' ) );
		add_action( 'wp_ajax_lastlayer_ai_sync_batch', array( __CLASS__, 'ajax_sync_batch' ) );
	}

	/**
	 * Add "Settings" link on WP Plugins list table.
	 *
	 * @param array<string> $links Existing action links.
	 * @return array<string>
	 */
	public static function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s" style="font-weight:600;color:#2563eb;">%s</a>',
			esc_url( admin_url( 'admin.php?page=lastlayer-ai' ) ),
			esc_html__( 'Configure AI & Live Avatar', 'lastlayer-ai' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Register top-level "LastLayer AI" menu item in WP Admin.
	 */
	public static function register_menu() {
		add_menu_page(
			__( 'LastLayer AI — Chat & Live 3D Avatar', 'lastlayer-ai' ),
			__( 'LastLayer AI', 'lastlayer-ai' ),
			'manage_options',
			'lastlayer-ai',
			array( __CLASS__, 'render_dashboard' ),
			'dashicons-format-chat',
			58
		);
	}

	/**
	 * Handle 1-Click Connect return callback (`?page=lastlayer-ai&ll_connect_code=...&state=...`).
	 */
	public static function handle_connect_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cross-site 1-Click Connect callback verified by one-time state transient below.
		if ( ! isset( $_GET['page'] ) || 'lastlayer-ai' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cross-site 1-Click Connect callback verified by one-time state transient below.
		if ( ! isset( $_GET['ll_connect_code'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cross-site 1-Click Connect callback verified by one-time state transient below.
		$code          = sanitize_text_field( wp_unslash( $_GET['ll_connect_code'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cross-site 1-Click Connect callback verified by one-time state transient below.
		$state         = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$saved_state   = (string) get_transient( 'lastlayer_ai_connect_state' );
		delete_transient( 'lastlayer_ai_connect_state' );

		if ( empty( $saved_state ) || ! hash_equals( $saved_state, $state ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=lastlayer-ai&ll_notice=state_error' ) );
			exit;
		}

		$exchange = LastLayer_AI_API_Client::exchange_connect_code( $code, $state );
		if ( is_wp_error( $exchange ) || empty( $exchange['api_key'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=lastlayer-ai&ll_notice=connect_error' ) );
			exit;
		}

		$user = isset( $exchange['user'] ) && is_array( $exchange['user'] ) ? $exchange['user'] : array();
		lastlayer_ai_update_settings(
			array(
				'api_key'            => sanitize_text_field( $exchange['api_key'] ),
				'key_prefix'         => isset( $exchange['key_prefix'] ) ? sanitize_text_field( $exchange['key_prefix'] ) : '',
				'connected_username' => isset( $user['username'] ) ? sanitize_text_field( $user['username'] ) : '',
				'connected_email'    => isset( $user['email'] ) ? sanitize_email( $user['email'] ) : '',
			)
		);

		wp_safe_redirect( admin_url( 'admin.php?page=lastlayer-ai&ll_notice=connected' ) );
		exit;
	}

	/**
	 * Enqueue admin stylesheet & JS on the LastLayer AI settings page.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_lastlayer-ai' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'lastlayer-ai-admin',
			LASTLAYER_AI_PLUGIN_URL . 'admin/css/admin.css',
			array(),
			LASTLAYER_AI_VERSION
		);

		wp_enqueue_script(
			'lastlayer-ai-admin',
			LASTLAYER_AI_PLUGIN_URL . 'admin/js/admin.js',
			array(),
			LASTLAYER_AI_VERSION,
			true
		);

		$settings       = lastlayer_ai_get_settings();
		$remote_status  = array();
		$status_error   = '';

		if ( ! empty( $settings['api_key'] ) ) {
			$res = LastLayer_AI_API_Client::get_status();
			if ( is_wp_error( $res ) ) {
				$status_error = $res->get_error_message();
			} else {
				$remote_status = $res;
			}
		}

		wp_localize_script(
			'lastlayer-ai-admin',
			'LastLayerAIAdmin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'lastlayer_ai_admin_nonce' ),
				'apiBase'      => LastLayer_AI_API_Client::get_api_base(),
				'hasWoo'       => class_exists( 'WooCommerce' ),
				'settings'     => self::redact_settings_for_js( $settings ),
				'remoteStatus' => $remote_status,
				'statusError'  => $status_error,
			)
		);
	}

	/**
	 * Strip raw secret API key before passing settings to browser JS.
	 *
	 * @param array<string, mixed> $settings Full settings.
	 * @return array<string, mixed>
	 */
	private static function redact_settings_for_js( $settings ) {
		$copy                  = $settings;
		$copy['has_api_key']   = ! empty( $settings['api_key'] );
		$copy['masked_key']    = ! empty( $settings['api_key'] )
			? substr( (string) $settings['api_key'], 0, 14 ) . '••••••••••••'
			: '';
		unset( $copy['api_key'], $copy['webhook_secret'] );
		return $copy;
	}

	/**
	 * AJAX: Generate signed 1-Click Connect URL on LastLayer.
	 */
	public static function ajax_get_connect_url() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		$state = wp_generate_password( 32, false, false );
		set_transient( 'lastlayer_ai_connect_state', $state, 15 * MINUTE_IN_SECONDS );

		$connect_url = add_query_arg(
			array(
				'site_url'   => home_url(),
				'site_name'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'return_url' => admin_url( 'admin.php?page=lastlayer-ai' ),
				'state'      => $state,
			),
			LastLayer_AI_API_Client::get_api_base() . '/connect/wordpress'
		);

		wp_send_json_success( array( 'connect_url' => $connect_url ) );
	}

	/**
	 * AJAX: Verify and save a pasted LastLayer API Key (`lls-live_...`).
	 */
	public static function ajax_save_api_key() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		$raw_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( empty( $raw_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Please paste a valid LastLayer API key.', 'lastlayer-ai' ) ), 400 );
		}

		$status = LastLayer_AI_API_Client::get_status( $raw_key );
		if ( is_wp_error( $status ) ) {
			wp_send_json_error( array( 'message' => $status->get_error_message() ), 400 );
		}

		$user = isset( $status['user'] ) && is_array( $status['user'] ) ? $status['user'] : array();
		lastlayer_ai_update_settings(
			array(
				'api_key'            => $raw_key,
				'key_prefix'         => substr( $raw_key, 0, 14 ),
				'connected_username' => isset( $user['username'] ) ? sanitize_text_field( $user['username'] ) : '',
				'connected_email'    => isset( $user['email'] ) ? sanitize_email( $user['email'] ) : '',
			)
		);

		wp_send_json_success(
			array(
				'message' => __( 'Connected to LastLayer successfully!', 'lastlayer-ai' ),
				'status'  => $status,
			)
		);
	}

	/**
	 * AJAX: Disconnect API key from this WordPress site.
	 */
	public static function ajax_disconnect() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		lastlayer_ai_update_settings(
			array(
				'api_key'            => '',
				'key_prefix'         => '',
				'connected_username' => '',
				'connected_email'    => '',
			)
		);

		wp_send_json_success( array( 'message' => __( 'Disconnected from LastLayer.', 'lastlayer-ai' ) ) );
	}

	/**
	 * AJAX: Save plugin configuration and provision/update the Cognitive Layer, WooCommerce Tools & App on LastLayer.
	 */
	public static function ajax_save_and_provision() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		$current = lastlayer_ai_get_settings();
		if ( empty( $current['api_key'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Connect your LastLayer account first.', 'lastlayer-ai' ) ), 400 );
		}

		$raw_types = isset( $_POST['sync_post_types'] ) && is_array( $_POST['sync_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['sync_post_types'] ) )
			: array();

		$allowed_roles = array( 'sales', 'support', 'sales_and_support' );
		$role_preset   = isset( $_POST['role_preset'] ) ? sanitize_key( wp_unslash( $_POST['role_preset'] ) ) : 'sales_and_support';
		if ( ! in_array( $role_preset, $allowed_roles, true ) ) {
			$role_preset = 'sales_and_support';
		}

		$allowed_modes = array( 'both_chat_first', 'both_avatar_first', 'chat_only', 'avatar_only' );
		$widget_mode   = isset( $_POST['widget_mode'] ) ? sanitize_key( wp_unslash( $_POST['widget_mode'] ) ) : 'both_chat_first';
		if ( ! in_array( $widget_mode, $allowed_modes, true ) ) {
			$widget_mode = 'both_chat_first';
		}

		$allowed_vis = array( 'all', 'shop_only' );
		$visibility  = isset( $_POST['widget_visibility'] ) ? sanitize_key( wp_unslash( $_POST['widget_visibility'] ) ) : 'all';
		if ( ! in_array( $visibility, $allowed_vis, true ) ) {
			$visibility = 'all';
		}

		$accent = isset( $_POST['accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) ) : '#2563eb';
		if ( empty( $accent ) ) {
			$accent = '#2563eb';
		}

		$updates = array(
			'widget_enabled'      => ! empty( $_POST['widget_enabled'] ),
			'widget_visibility'   => $visibility,
			'hide_on_checkout'    => ! empty( $_POST['hide_on_checkout'] ),
			'role_preset'         => $role_preset,
			'widget_mode'         => $widget_mode,
			'avatar_id'           => isset( $_POST['avatar_id'] ) ? sanitize_text_field( wp_unslash( $_POST['avatar_id'] ) ) : 'lam_stock_clara',
			'bot_name'            => isset( $_POST['bot_name'] ) ? sanitize_text_field( wp_unslash( $_POST['bot_name'] ) ) : '',
			'subtitle'            => isset( $_POST['subtitle'] ) ? sanitize_text_field( wp_unslash( $_POST['subtitle'] ) ) : '',
			'launcher_label'      => isset( $_POST['launcher_label'] ) ? sanitize_text_field( wp_unslash( $_POST['launcher_label'] ) ) : '',
			'welcome_message'     => isset( $_POST['welcome_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['welcome_message'] ) ) : '',
			'accent_color'        => $accent,
			'position'            => ( isset( $_POST['position'] ) && 'bottom-left' === $_POST['position'] ) ? 'bottom-left' : 'bottom-right',
			'custom_instructions' => isset( $_POST['custom_instructions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['custom_instructions'] ) ) : '',
			'frontier_model'      => isset( $_POST['frontier_model'] ) ? sanitize_text_field( wp_unslash( $_POST['frontier_model'] ) ) : 'deepseek-v4.1-flash',
			'collect_email'       => ! empty( $_POST['collect_email'] ),
			'speak_greeting'      => ! empty( $_POST['speak_greeting'] ),
			'sync_post_types'     => array_values( array_filter( $raw_types ) ),
			'excluded_ids'        => isset( $_POST['excluded_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['excluded_ids'] ) ) : '',
			'auto_sync_on_save'   => ! empty( $_POST['auto_sync_on_save'] ),
			'woocommerce_tools'   => ! empty( $_POST['woocommerce_tools'] ),
			'pass_logged_in_user' => ! empty( $_POST['pass_logged_in_user'] ),
		);

		if ( isset( $_POST['layer_id'] ) ) {
			$updates['layer_id'] = sanitize_text_field( wp_unslash( $_POST['layer_id'] ) );
		}

		$settings = lastlayer_ai_update_settings( $updates );
		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$wc_active = class_exists( 'WooCommerce' ) && ! empty( $settings['woocommerce_tools'] );

		$provision_payload = array(
			'site_name'             => $site_name ? $site_name : 'WordPress Site',
			'site_url'              => home_url(),
			'layer_id'              => $settings['layer_id'],
			'app_id'                => $settings['app_id'],
			'role_preset'           => $settings['role_preset'],
			'widget_mode'           => $settings['widget_mode'],
			'avatar_id'             => $settings['avatar_id'],
			'bot_name'              => $settings['bot_name'],
			'subtitle'              => $settings['subtitle'],
			'launcher_label'        => $settings['launcher_label'],
			'welcome_message'       => $settings['welcome_message'],
			'accent_color'          => $settings['accent_color'],
			'position'              => $settings['position'],
			'custom_instructions'   => $settings['custom_instructions'],
			'frontier_model'        => $settings['frontier_model'],
			'collect_email'         => (bool) $settings['collect_email'],
			'speak_greeting'        => (bool) $settings['speak_greeting'],
			'woocommerce_enabled'   => $wc_active,
			'wp_rest_endpoint_base' => untrailingslashit( rest_url( 'lastlayer/v1' ) ),
			'wp_webhook_secret'     => $settings['webhook_secret'],
		);

		$prov = LastLayer_AI_API_Client::provision( $provision_payload );
		if ( is_wp_error( $prov ) ) {
			wp_send_json_error( array( 'message' => $prov->get_error_message() ), 400 );
		}

		$final_settings = lastlayer_ai_update_settings(
			array(
				'layer_id'        => isset( $prov['layer_id'] ) ? sanitize_text_field( $prov['layer_id'] ) : $settings['layer_id'],
				'layer_full_name' => isset( $prov['layer_full_name'] ) ? sanitize_text_field( $prov['layer_full_name'] ) : '',
				'app_id'          => isset( $prov['app_id'] ) ? sanitize_text_field( $prov['app_id'] ) : $settings['app_id'],
				'app_key'         => isset( $prov['app_key'] ) ? sanitize_text_field( $prov['app_key'] ) : $settings['app_key'],
				'avatar_id'       => isset( $prov['avatar_id'] ) ? sanitize_text_field( $prov['avatar_id'] ) : $settings['avatar_id'],
			)
		);

		wp_send_json_success(
			array(
				'message'   => __( 'Configuration saved & LastLayer App provisioned!', 'lastlayer-ai' ),
				'provision' => $prov,
				'settings'  => self::redact_settings_for_js( $final_settings ),
			)
		);
	}

	/**
	 * AJAX Step 1 of Full Content Sync: return list of all eligible post IDs to sync in chunks.
	 */
	public static function ajax_prepare_sync() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		$settings = lastlayer_ai_get_settings();
		if ( empty( $settings['api_key'] ) || empty( $settings['layer_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Please save & provision your Cognitive Layer first.', 'lastlayer-ai' ) ), 400 );
		}

		$ids = LastLayer_AI_Content_Sync::get_all_syncable_post_ids();
		wp_send_json_success(
			array(
				'total'    => count( $ids ),
				'post_ids' => $ids,
				'layer_id' => $settings['layer_id'],
			)
		);
	}

	/**
	 * AJAX Step 2 of Full Content Sync: build Markdown & upsert a batch of post IDs into ChromaDB RAG.
	 */
	public static function ajax_sync_batch() {
		check_ajax_referer( 'lastlayer_ai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lastlayer-ai' ) ), 403 );
		}

		$settings = lastlayer_ai_get_settings();
		if ( empty( $settings['api_key'] ) || empty( $settings['layer_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Layer is not configured.', 'lastlayer-ai' ) ), 400 );
		}

		$raw_ids        = isset( $_POST['post_ids'] ) && is_array( $_POST['post_ids'] )
			? array_map( 'absint', wp_unslash( $_POST['post_ids'] ) )
			: array();
		$clear_existing = ! empty( $_POST['clear_existing'] );

		$docs = array();
		foreach ( array_slice( array_filter( $raw_ids ), 0, 25 ) as $pid ) {
			$doc = LastLayer_AI_Content_Sync::build_document_for_post( $pid );
			if ( $doc ) {
				$docs[] = $doc;
			}
		}

		$res = LastLayer_AI_API_Client::sync_documents( $settings['layer_id'], $docs, $clear_existing );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}

		$updated = lastlayer_ai_update_settings(
			array(
				'last_sync_at'     => current_time( 'mysql' ),
				'last_sync_files'  => isset( $res['rag_file_count'] ) ? (int) $res['rag_file_count'] : 0,
				'last_sync_chunks' => isset( $res['rag_chunk_count'] ) ? (int) $res['rag_chunk_count'] : 0,
				'last_sync_chars'  => isset( $res['rag_chars'] ) ? (int) $res['rag_chars'] : 0,
			)
		);

		wp_send_json_success(
			array(
				'synced_batch'     => count( $docs ),
				'rag_file_count'   => $updated['last_sync_files'],
				'rag_chunk_count'  => $updated['last_sync_chunks'],
				'rag_chars'        => $updated['last_sync_chars'],
				'last_sync_at'     => $updated['last_sync_at'],
			)
		);
	}

	/**
	 * Render the WordPress Admin Dashboard UI.
	 */
	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = lastlayer_ai_get_settings();
		$post_types = LastLayer_AI_Content_Sync::get_available_post_types();
		$has_wc     = class_exists( 'WooCommerce' );
		$connected  = ! empty( $settings['api_key'] );
		$api_base   = LastLayer_AI_API_Client::get_api_base();
		$notice     = isset( $_GET['ll_notice'] ) ? sanitize_key( wp_unslash( $_GET['ll_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap llai-wrap">
			<div id="llaiToast" class="llai-toast" hidden></div>

			<div class="llai-hero">
				<div>
					<div class="llai-pill">LastLayer Cognitive RAG + Live 3D Avatar</div>
					<h1><?php esc_html_e( 'LastLayer AI for WordPress & WooCommerce', 'lastlayer-ai' ); ?></h1>
					<p><?php esc_html_e( 'Sync your pages, posts, and WooCommerce catalog into an instant RAG Cognitive Layer, and launch an AI Sales & Customer Support Chat + Live 3D Talking Avatar.', 'lastlayer-ai' ); ?></p>
				</div>
				<div class="llai-hero-actions">
					<?php if ( ! empty( $settings['app_key'] ) ) : ?>
						<a class="llai-btn llai-btn-outline" href="<?php echo esc_url( $api_base . '/apps/chat/' . $settings['app_key'] ); ?>" target="_blank" rel="noopener">
							<?php esc_html_e( 'Preview Chat', 'lastlayer-ai' ); ?>
						</a>
						<a class="llai-btn llai-btn-teal" href="<?php echo esc_url( $api_base . '/apps/avatar/' . $settings['app_key'] ); ?>" target="_blank" rel="noopener">
							<?php esc_html_e( 'Preview Live 3D Avatar', 'lastlayer-ai' ); ?>
						</a>
					<?php endif; ?>
					<a class="llai-btn llai-btn-outline" href="<?php echo esc_url( $api_base . '/app?page=apps' ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Open LastLayer Cloud', 'lastlayer-ai' ); ?>
					</a>
				</div>
			</div>

			<?php if ( 'connected' === $notice ) : ?>
				<div class="llai-banner llai-banner-ok"><?php esc_html_e( 'Connected to your LastLayer account! Choose your 3D Avatar, select content below, and click "Save, Provision & Sync Content".', 'lastlayer-ai' ); ?></div>
			<?php elseif ( 'connect_error' === $notice || 'state_error' === $notice ) : ?>
				<div class="llai-banner llai-banner-err"><?php esc_html_e( '1-Click Connect expired or could not be verified. Please try again or paste an API key.', 'lastlayer-ai' ); ?></div>
			<?php endif; ?>

			<!-- STEP 1: ACCOUNT CONNECTION -->
			<div class="llai-card">
				<div class="llai-card-head">
					<div>
						<h2><?php esc_html_e( '1. Connect Your LastLayer Account', 'lastlayer-ai' ); ?></h2>
						<p><?php esc_html_e( 'Connect in 1 click or paste a LastLayer API key (lls-live_...) from your account dashboard.', 'lastlayer-ai' ); ?></p>
					</div>
					<span id="llaiConnBadge" class="llai-status-badge <?php echo $connected ? 'is-ok' : 'is-warn'; ?>">
						<?php echo $connected ? esc_html__( 'Connected', 'lastlayer-ai' ) : esc_html__( 'Not Connected', 'lastlayer-ai' ); ?>
					</span>
				</div>

				<div id="llaiConnectedPanel" <?php echo $connected ? '' : 'hidden'; ?>>
					<div class="llai-connected-box">
						<div>
							<div class="llai-connected-title" id="llaiAccountLabel">
								<?php
								echo esc_html(
									! empty( $settings['connected_username'] )
										? '@' . $settings['connected_username'] . ( ! empty( $settings['connected_email'] ) ? ' (' . $settings['connected_email'] . ')' : '' )
										: __( 'Connected via API Key', 'lastlayer-ai' )
								);
								?>
							</div>
							<div class="llai-connected-meta" id="llaiAccountMeta">
								<?php
								echo esc_html(
									! empty( $settings['key_prefix'] )
										? sprintf( 'API Key: %s••••••••••••', $settings['key_prefix'] )
										: ''
								);
								?>
							</div>
						</div>
						<button type="button" id="llaiDisconnectBtn" class="llai-btn llai-btn-danger-outline">
							<?php esc_html_e( 'Disconnect', 'lastlayer-ai' ); ?>
						</button>
					</div>
				</div>

				<div id="llaiConnectPanel" <?php echo $connected ? 'hidden' : ''; ?>>
					<div class="llai-connect-grid">
						<div class="llai-connect-col">
							<h3><?php esc_html_e( 'Option A — 1-Click Account Connect', 'lastlayer-ai' ); ?></h3>
							<p><?php esc_html_e( 'Sign in or create a LastLayer account in your browser and authorize this WordPress site automatically.', 'lastlayer-ai' ); ?></p>
							<button type="button" id="llaiOneClickBtn" class="llai-btn llai-btn-primary">
								<?php esc_html_e( 'Connect with LastLayer (1-Click)', 'lastlayer-ai' ); ?>
							</button>
						</div>
						<div class="llai-connect-col">
							<h3><?php esc_html_e( 'Option B — Paste API Key', 'lastlayer-ai' ); ?></h3>
							<p><?php esc_html_e( 'Generate an API key under Account -> API Keys on sys.lastlayer.dev and paste it below.', 'lastlayer-ai' ); ?></p>
							<div class="llai-inline-input">
								<input type="password" id="llaiApiKeyInput" placeholder="lls-live_..." autocomplete="off" />
								<button type="button" id="llaiSaveKeyBtn" class="llai-btn llai-btn-outline"><?php esc_html_e( 'Verify & Save Key', 'lastlayer-ai' ); ?></button>
							</div>
						</div>
					</div>
				</div>
			</div>

			<!-- STEP 2: ASSISTANT MODE, ROLE & 8 DEFAULT STOCK 3D AVATARS -->
			<div class="llai-card">
				<div class="llai-card-head">
					<div>
						<h2><?php esc_html_e( '2. Sales & Customer Support Assistant + Live 3D Avatar', 'lastlayer-ai' ); ?></h2>
						<p><?php esc_html_e( 'Choose whether visitors interact via Website Chat, Live 3D Talking Avatar, or switch freely between both.', 'lastlayer-ai' ); ?></p>
					</div>
					<label class="llai-switch-label">
						<input type="checkbox" id="llaiWidgetEnabled" <?php checked( ! empty( $settings['widget_enabled'] ) ); ?> />
						<span><?php esc_html_e( 'Enable Widget on Website', 'lastlayer-ai' ); ?></span>
					</label>
				</div>

				<div class="llai-grid-3">
					<div class="llai-field">
						<label for="llaiWidgetMode"><?php esc_html_e( 'Widget Experience & Cross-Mode Switching', 'lastlayer-ai' ); ?></label>
						<select id="llaiWidgetMode">
							<option value="both_chat_first" <?php selected( $settings['widget_mode'], 'both_chat_first' ); ?>><?php esc_html_e( 'Website Chat + Live 3D Avatar Switcher (Opens in Chat)', 'lastlayer-ai' ); ?></option>
							<option value="both_avatar_first" <?php selected( $settings['widget_mode'], 'both_avatar_first' ); ?>><?php esc_html_e( 'Live 3D Avatar + Website Chat Switcher (Opens in 3D Avatar)', 'lastlayer-ai' ); ?></option>
							<option value="chat_only" <?php selected( $settings['widget_mode'], 'chat_only' ); ?>><?php esc_html_e( 'Website Chat Only', 'lastlayer-ai' ); ?></option>
							<option value="avatar_only" <?php selected( $settings['widget_mode'], 'avatar_only' ); ?>><?php esc_html_e( 'Website Live 3D Avatar Only', 'lastlayer-ai' ); ?></option>
						</select>
					</div>

					<div class="llai-field">
						<label for="llaiRolePreset"><?php esc_html_e( 'AI Role Preset', 'lastlayer-ai' ); ?></label>
						<select id="llaiRolePreset">
							<option value="sales_and_support" <?php selected( $settings['role_preset'], 'sales_and_support' ); ?>><?php esc_html_e( 'Sales Concierge + Customer Support (Recommended)', 'lastlayer-ai' ); ?></option>
							<option value="sales" <?php selected( $settings['role_preset'], 'sales' ); ?>><?php esc_html_e( 'Sales & Product Advisor', 'lastlayer-ai' ); ?></option>
							<option value="support" <?php selected( $settings['role_preset'], 'support' ); ?>><?php esc_html_e( 'Customer Support Specialist', 'lastlayer-ai' ); ?></option>
						</select>
					</div>

					<div class="llai-field">
						<label for="llaiFrontierModel"><?php esc_html_e( 'Answering AI Model', 'lastlayer-ai' ); ?></label>
						<select id="llaiFrontierModel" data-selected="<?php echo esc_attr( $settings['frontier_model'] ); ?>">
							<option value="<?php echo esc_attr( $settings['frontier_model'] ); ?>"><?php echo esc_html( $settings['frontier_model'] ); ?></option>
						</select>
					</div>
				</div>

				<!-- 8 Default Stock Avatars Visual Grid -->
				<div id="llaiAvatarSection" class="llai-avatar-section">
					<div class="llai-section-title-row">
						<div>
							<h3><?php esc_html_e( 'Choose Your 3D Talking Avatar Host (8 Default Stock Avatars + Custom Avatars)', 'lastlayer-ai' ); ?></h3>
							<p><?php esc_html_e( 'Ready out of the box with real-time 52-channel ARKit lip-sync and studio US English voices — or select any custom 3D avatar from your LastLayer account.', 'lastlayer-ai' ); ?></p>
						</div>
						<label class="llai-check-inline">
							<input type="checkbox" id="llaiSpeakGreeting" <?php checked( ! empty( $settings['speak_greeting'] ) ); ?> />
							<span><?php esc_html_e( 'Speak welcome greeting aloud', 'lastlayer-ai' ); ?></span>
						</label>
					</div>
					<input type="hidden" id="llaiAvatarId" value="<?php echo esc_attr( $settings['avatar_id'] ); ?>" />
					<div id="llaiAvatarGrid" class="llai-avatar-grid">
						<div class="llai-muted"><?php esc_html_e( 'Connect your LastLayer account above to load the 8 Default Stock 3D Avatars.', 'lastlayer-ai' ); ?></div>
					</div>
				</div>

				<div class="llai-grid-4">
					<div class="llai-field">
						<label for="llaiBotName"><?php esc_html_e( 'Assistant Display Name', 'lastlayer-ai' ); ?></label>
						<input type="text" id="llaiBotName" value="<?php echo esc_attr( $settings['bot_name'] ); ?>" />
					</div>
					<div class="llai-field">
						<label for="llaiLauncherLabel"><?php esc_html_e( 'Floating Button Label', 'lastlayer-ai' ); ?></label>
						<input type="text" id="llaiLauncherLabel" value="<?php echo esc_attr( $settings['launcher_label'] ); ?>" />
					</div>
					<div class="llai-field">
						<label for="llaiAccentColor"><?php esc_html_e( 'Brand Accent Color', 'lastlayer-ai' ); ?></label>
						<input type="color" id="llaiAccentColor" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" />
					</div>
					<div class="llai-field">
						<label for="llaiPosition"><?php esc_html_e( 'Screen Position', 'lastlayer-ai' ); ?></label>
						<select id="llaiPosition">
							<option value="bottom-right" <?php selected( $settings['position'], 'bottom-right' ); ?>><?php esc_html_e( 'Bottom Right', 'lastlayer-ai' ); ?></option>
							<option value="bottom-left" <?php selected( $settings['position'], 'bottom-left' ); ?>><?php esc_html_e( 'Bottom Left', 'lastlayer-ai' ); ?></option>
						</select>
					</div>
				</div>

				<div class="llai-grid-2">
					<div class="llai-field">
						<label for="llaiWelcomeMessage"><?php esc_html_e( 'Welcome Greeting', 'lastlayer-ai' ); ?></label>
						<textarea id="llaiWelcomeMessage" rows="2"><?php echo esc_textarea( $settings['welcome_message'] ); ?></textarea>
					</div>
					<div class="llai-field">
						<label for="llaiCustomInstructions"><?php esc_html_e( 'Additional Store / Brand Instructions (Optional)', 'lastlayer-ai' ); ?></label>
						<textarea id="llaiCustomInstructions" rows="2" placeholder="<?php esc_attr_e( 'e.g. Free shipping on orders over $75. Always offer our 30-day risk-free trial.', 'lastlayer-ai' ); ?>"><?php echo esc_textarea( $settings['custom_instructions'] ); ?></textarea>
					</div>
				</div>

				<div class="llai-checks-row">
					<label class="llai-check-inline">
						<input type="checkbox" id="llaiCollectEmail" <?php checked( ! empty( $settings['collect_email'] ) ); ?> />
						<span><?php esc_html_e( 'Collect visitor email when logging unanswered questions for follow-up', 'lastlayer-ai' ); ?></span>
					</label>
					<label class="llai-check-inline">
						<input type="checkbox" id="llaiHideCheckout" <?php checked( ! empty( $settings['hide_on_checkout'] ) ); ?> />
						<span><?php esc_html_e( 'Hide floating widget on WooCommerce Checkout page', 'lastlayer-ai' ); ?></span>
					</label>
					<label class="llai-check-inline">
						<input type="checkbox" id="llaiPassUser" <?php checked( ! empty( $settings['pass_logged_in_user'] ) ); ?> />
						<span><?php esc_html_e( 'Identify logged-in WordPress customers in chat sessions', 'lastlayer-ai' ); ?></span>
					</label>
					<?php if ( $has_wc ) : ?>
						<label class="llai-check-inline">
							<span><?php esc_html_e( 'Show on:', 'lastlayer-ai' ); ?></span>
							<select id="llaiWidgetVisibility" style="width:auto;min-width:190px;">
								<option value="all" <?php selected( $settings['widget_visibility'], 'all' ); ?>><?php esc_html_e( 'Entire Website', 'lastlayer-ai' ); ?></option>
								<option value="shop_only" <?php selected( $settings['widget_visibility'], 'shop_only' ); ?>><?php esc_html_e( 'WooCommerce Shop & Products Only', 'lastlayer-ai' ); ?></option>
							</select>
						</label>
					<?php else : ?>
						<input type="hidden" id="llaiWidgetVisibility" value="all" />
					<?php endif; ?>
				</div>
			</div>

			<!-- STEP 3: WORDPRESS & WOOCOMMERCE CONTENT SELECTION -> QUICK RAG LAYER -->
			<div class="llai-card">
				<div class="llai-card-head">
					<div>
						<h2><?php esc_html_e( '3. Content Sync & ChromaDB RAG Cognitive Layer', 'lastlayer-ai' ); ?></h2>
						<p><?php esc_html_e( 'Select which WordPress content types to index into your Quick-Mode RAG Cognitive Layer. You can also exclude individual posts in the WordPress editor.', 'lastlayer-ai' ); ?></p>
					</div>
					<div class="llai-rag-stats" id="llaiRagStatsBadge">
						<?php
						printf(
							/* translators: 1: synced file count, 2: chunk count */
							esc_html__( '%1$d Docs · %2$d RAG Chunks', 'lastlayer-ai' ),
							(int) $settings['last_sync_files'],
							(int) $settings['last_sync_chunks']
						);
						?>
					</div>
				</div>

				<div class="llai-grid-2">
					<div class="llai-field">
						<label><?php esc_html_e( 'Content Types to Sync into Layer', 'lastlayer-ai' ); ?></label>
						<div class="llai-pt-list">
							<?php
							$selected_pts = is_array( $settings['sync_post_types'] ) ? $settings['sync_post_types'] : array();
							foreach ( $post_types as $pt ) :
								?>
								<label class="llai-pt-chip">
									<input
										type="checkbox"
										class="llai-pt-checkbox"
										value="<?php echo esc_attr( $pt['slug'] ); ?>"
										<?php checked( in_array( $pt['slug'], $selected_pts, true ) ); ?>
									/>
									<span>
										<strong><?php echo esc_html( $pt['label'] ); ?></strong>
										<em>(<?php echo (int) $pt['count']; ?>)</em>
									</span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="llai-field">
						<label for="llaiLayerSelect"><?php esc_html_e( 'Target Cognitive Layer', 'lastlayer-ai' ); ?></label>
						<select id="llaiLayerSelect" data-selected="<?php echo esc_attr( $settings['layer_id'] ); ?>">
							<option value=""><?php esc_html_e( '+ Create New Quick-Mode (RAG) Layer Automatically', 'lastlayer-ai' ); ?></option>
							<?php if ( ! empty( $settings['layer_id'] ) ) : ?>
								<option value="<?php echo esc_attr( $settings['layer_id'] ); ?>" selected>
									<?php echo esc_html( ! empty( $settings['layer_full_name'] ) ? $settings['layer_full_name'] : $settings['layer_id'] ); ?>
								</option>
							<?php endif; ?>
						</select>

						<label for="llaiExcludedIds" style="margin-top:12px;"><?php esc_html_e( 'Exclude Specific Post / Page / Product IDs (comma-separated, optional)', 'lastlayer-ai' ); ?></label>
						<input type="text" id="llaiExcludedIds" value="<?php echo esc_attr( $settings['excluded_ids'] ); ?>" placeholder="e.g. 12, 48" />
					</div>
				</div>

				<div class="llai-checks-row">
					<label class="llai-check-inline">
						<input type="checkbox" id="llaiAutoSync" <?php checked( ! empty( $settings['auto_sync_on_save'] ) ); ?> />
						<span><?php esc_html_e( 'Continuous Live Sync — automatically update RAG whenever a post, page, or WooCommerce product is published, edited, or deleted', 'lastlayer-ai' ); ?></span>
					</label>
				</div>

				<?php if ( $has_wc ) : ?>
					<div class="llai-woo-box">
						<div class="llai-woo-head">
							<div>
								<strong><?php esc_html_e( 'WooCommerce Live Store Intelligence Active', 'lastlayer-ai' ); ?></strong>
								<p><?php esc_html_e( 'In addition to full product RAG indexing, LastLayer attaches 3 live signed store tools so your Chat & Live 3D Avatar always quote real-time inventory, variation sizes/colors, sale prices, and verified customer order tracking.', 'lastlayer-ai' ); ?></p>
							</div>
							<label class="llai-switch-label">
								<input type="checkbox" id="llaiWooTools" <?php checked( ! empty( $settings['woocommerce_tools'] ) ); ?> />
								<span><?php esc_html_e( 'Enable Live WooCommerce Tools', 'lastlayer-ai' ); ?></span>
							</label>
						</div>
						<div class="llai-woo-pills">
							<span>wc_search_products (Live Search &amp; Price Filter)</span>
							<span>wc_get_product_details (Live Stock &amp; Size/Color Variations)</span>
							<span>wc_lookup_order_status (Order # + Billing Email Verified)</span>
						</div>
					</div>
				<?php else : ?>
					<input type="hidden" id="llaiWooTools" value="0" />
				<?php endif; ?>

				<div id="llaiProgressWrap" class="llai-progress-wrap" hidden>
					<div class="llai-progress-bar"><div id="llaiProgressFill" class="llai-progress-fill" style="width:0%;"></div></div>
					<div id="llaiProgressText" class="llai-progress-text"></div>
				</div>

				<div class="llai-footer-actions">
					<button type="button" id="llaiSaveAndSyncBtn" class="llai-btn llai-btn-primary llai-btn-lg">
						<?php esc_html_e( 'Save Settings, Provision App & Sync Content to RAG', 'lastlayer-ai' ); ?>
					</button>
					<button type="button" id="llaiSaveOnlyBtn" class="llai-btn llai-btn-outline">
						<?php esc_html_e( 'Save Widget Settings Only', 'lastlayer-ai' ); ?>
					</button>
					<span class="llai-last-sync" id="llaiLastSyncLabel">
						<?php
						if ( ! empty( $settings['last_sync_at'] ) ) {
							printf(
								/* translators: %s: timestamp */
								esc_html__( 'Last synced: %s', 'lastlayer-ai' ),
								esc_html( $settings['last_sync_at'] )
							);
						}
						?>
					</span>
				</div>
			</div>

			<!-- SHORTCODES REFERENCE -->
			<div class="llai-card llai-card-compact">
				<h3><?php esc_html_e( 'Optional Inline Buttons & Shortcodes', 'lastlayer-ai' ); ?></h3>
				<p>
					<?php esc_html_e( 'The floating assistant loads automatically when enabled above. You can also place inline trigger buttons anywhere in pages, Gutenberg blocks, or product templates:', 'lastlayer-ai' ); ?>
					<code>[lastlayer_avatar_button label="Talk to Live 3D Product Advisor"]</code>
					<code>[lastlayer_chat_button label="Ask Customer Support"]</code>
				</p>
			</div>
		</div>
		<?php
	}
}

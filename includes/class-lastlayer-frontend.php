<?php
/**
 * Frontend Widget Enqueue, Page/Product Context & Shortcodes.
 *
 * Uses official `wp_enqueue_script()`, `wp_add_inline_script()`, and `script_loader_tag`
 * in strict compliance with WordPress.org Plugin Directory guidelines.
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LastLayer_AI_Frontend {

	/**
	 * Register frontend hooks & shortcodes.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_widget' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_visitor_context_route' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'decorate_widget_script_tag' ), 10, 2 );
		add_shortcode( 'lastlayer_chat_button', array( __CLASS__, 'render_chat_button_shortcode' ) );
		add_shortcode( 'lastlayer_avatar_button', array( __CLASS__, 'render_avatar_button_shortcode' ) );
	}

	/**
	 * Register visitor-scoped REST endpoint returning live cart & logged-in account summary.
	 * Uses only the caller's own session cookie / WP login — never exposes another customer's data.
	 */
	public static function register_visitor_context_route() {
		register_rest_route(
			'lastlayer-ai/v1',
			'/visitor-context',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'handle_get_visitor_context' ),
			)
		);
	}

	/**
	 * Return live WooCommerce cart + logged-in customer orders for the current browser visitor.
	 *
	 * @return WP_REST_Response
	 */
	public static function handle_get_visitor_context() {
		if ( function_exists( 'WC' ) && WC() && ! WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$data = self::build_live_visitor_context();
		return rest_ensure_response( $data );
	}

	/**
	 * Build lightweight visitor session metadata so LastLayer AI native tools
	 * (`wc_get_cart`, `wc_get_customer_orders`) can query the WooCommerce DB on demand.
	 *
	 * @return array<string, mixed>
	 */
	public static function build_live_visitor_context() {
		$meta = array();
		if ( function_exists( 'WC' ) && WC() && WC()->session ) {
			$cid = (string) WC()->session->get_customer_id();
			if ( '' !== $cid ) {
				$meta['wc_session_key'] = $cid;
			}
		}
		return $meta;
	}

	/**
	 * Check whether the widget should load on the current frontend request.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return bool
	 */
	public static function should_display_widget( $settings ) {
		if ( is_admin() || wp_doing_ajax() || is_feed() ) {
			return false;
		}
		if ( empty( $settings['widget_enabled'] ) || empty( $settings['app_key'] ) ) {
			return false;
		}

		if ( ! empty( $settings['hide_on_checkout'] ) && function_exists( 'is_checkout' ) && is_checkout() ) {
			return false;
		}

		$vis = isset( $settings['widget_visibility'] ) ? (string) $settings['widget_visibility'] : 'all';
		if ( 'shop_only' === $vis && function_exists( 'is_woocommerce' ) ) {
			$is_wc_page = is_woocommerce() || ( function_exists( 'is_cart' ) && is_cart() );
			if ( ! $is_wc_page ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Enqueue LastLayer `widget.js` and attach page / WooCommerce product context.
	 */
	public static function enqueue_widget() {
		$settings = lastlayer_ai_get_settings();
		if ( ! self::should_display_widget( $settings ) ) {
			return;
		}

		$api_base   = LastLayer_AI_API_Client::get_api_base();
		$script_url = $api_base . '/widget.js';

		wp_enqueue_script(
			'lastlayer-ai-widget',
			$script_url,
			array(),
			LASTLAYER_AI_VERSION,
			true
		);

		$page_ctx     = self::build_current_page_context();
		$visitor_meta = self::build_live_visitor_context();
		$ctx_api_url  = esc_url_raw( rest_url( 'lastlayer-ai/v1/visitor-context' ) );
		$wp_nonce     = wp_create_nonce( 'wp_rest' );
		$inline       = 'window.LastLayerPageContext = ' . wp_json_encode( $page_ctx ) . ';';
		$inline      .= 'window.LastLayerVisitorMeta = ' . wp_json_encode( $visitor_meta ) . ';';
		$inline      .= 'window.LastLayerRefreshContext = function(){return fetch(' . wp_json_encode( $ctx_api_url ) . ',{credentials:"same-origin",headers:{"X-WP-Nonce":' . wp_json_encode( $wp_nonce ) . '}}).then(function(r){return r.ok?r.json():null;}).then(function(d){if(d&&typeof d==="object"){window.LastLayerVisitorMeta=Object.assign({},window.LastLayerVisitorMeta||{},d);}return window.LastLayerVisitorMeta;}).catch(function(){return window.LastLayerVisitorMeta;});};';
		$inline      .= 'if(window.jQuery){window.jQuery(document.body).on("added_to_cart removed_from_cart updated_wc_div wc_fragments_refreshed",function(){if(window.LastLayerRefreshContext)window.LastLayerRefreshContext();});}';

		if ( ! empty( $settings['pass_logged_in_user'] ) && is_user_logged_in() ) {
			$wp_user = wp_get_current_user();
			if ( $wp_user && $wp_user->exists() ) {
				$visitor_payload = array(
					'name'     => $wp_user->display_name,
					'email'    => $wp_user->user_email,
					'username' => $wp_user->user_login,
					'user_id'  => (string) $wp_user->ID,
				);
				$inline .= 'window.addEventListener("load",function(){if(window.LastLayerWidget&&window.LastLayerWidget.identify){window.LastLayerWidget.identify(' . wp_json_encode( $visitor_payload ) . ');}});';
			}
		}

		wp_add_inline_script( 'lastlayer-ai-widget', $inline, 'before' );
	}

	/**
	 * Add `data-app-key` and `data-base-url` attributes to the enqueued widget `<script>` tag.
	 *
	 * @param string $tag    Generated `<script>` HTML tag.
	 * @param string $handle Registered script handle.
	 * @return string
	 */
	public static function decorate_widget_script_tag( $tag, $handle ) {
		if ( 'lastlayer-ai-widget' !== $handle ) {
			return $tag;
		}
		$settings = lastlayer_ai_get_settings();
		$app_key  = isset( $settings['app_key'] ) ? trim( (string) $settings['app_key'] ) : '';
		if ( '' === $app_key ) {
			return $tag;
		}
		$api_base = LastLayer_AI_API_Client::get_api_base();
		$attrs    = sprintf(
			' data-app-key="%s" data-base-url="%s" defer',
			esc_attr( $app_key ),
			esc_attr( $api_base )
		);
		return str_replace( ' src=', $attrs . ' src=', $tag );
	}

	/**
	 * Build structured JSON context describing the current page or WooCommerce product being viewed.
	 *
	 * @return array<string, mixed>
	 */
	public static function build_current_page_context() {
		$ctx = array(
			'site_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'page_type' => 'page',
		);

		if ( function_exists( 'is_product' ) && is_product() && function_exists( 'wc_get_product' ) ) {
			$product_id = get_queried_object_id();
			$product    = $product_id ? wc_get_product( $product_id ) : null;
			if ( $product ) {
				$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
				$ctx  = array(
					'site_name'    => $ctx['site_name'],
					'page_type'    => 'woocommerce_product',
					'product_id'   => $product->get_id(),
					'product_name' => html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'sku'          => $product->get_sku(),
					'price'        => $product->get_price(),
					'currency'     => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
					'stock_status' => $product->get_stock_status(),
					'categories'   => is_array( $cats ) ? array_values( $cats ) : array(),
					'url'          => get_permalink( $product->get_id() ),
				);
				return $ctx;
			}
		}

		if ( function_exists( 'is_shop' ) && is_shop() ) {
			$ctx['page_type'] = 'woocommerce_shop';
		} elseif ( is_singular() ) {
			$post_id          = get_queried_object_id();
			$ctx['page_type'] = (string) get_post_type( $post_id );
			$ctx['post_id']   = $post_id;
			$ctx['title']     = html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return $ctx;
	}

	/**
	 * Shortcode `[lastlayer_chat_button label="Ask Sales & Support"]`.
	 *
	 * @param array<string, string> $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_chat_button_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Chat with AI Support', 'lastlayer-ai' ),
				'class' => 'lastlayer-ai-inline-btn',
			),
			$atts,
			'lastlayer_chat_button'
		);

		return sprintf(
			'<button type="button" class="%s" onclick="if(window.LastLayerWidget){window.LastLayerWidget.open(\'chat\');}">%s</button>',
			esc_attr( $atts['class'] ),
			esc_html( $atts['label'] )
		);
	}

	/**
	 * Shortcode `[lastlayer_avatar_button label="Talk to Live 3D Avatar"]`.
	 *
	 * @param array<string, string> $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_avatar_button_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Talk to Live 3D Avatar', 'lastlayer-ai' ),
				'class' => 'lastlayer-ai-inline-btn lastlayer-ai-inline-avatar-btn',
			),
			$atts,
			'lastlayer_avatar_button'
		);

		return sprintf(
			'<button type="button" class="%s" onclick="if(window.LastLayerWidget){window.LastLayerWidget.open(\'avatar\');}">%s</button>',
			esc_attr( $atts['class'] ),
			esc_html( $atts['label'] )
		);
	}
}

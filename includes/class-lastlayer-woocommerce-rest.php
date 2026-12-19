<?php
/**
 * Signed WooCommerce Live REST Callback Endpoints for LastLayer AI Tools.
 *
 * Exposes read-only, secret-authenticated endpoints so the AI Chat & Live 3D Avatar
 * can search real-time store inventory, inspect variation sizes/colors/prices,
 * and verify customer order statuses (requiring both order number + billing email).
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LastLayer_AI_WooCommerce_REST {

	/**
	 * Hook into rest_api_init.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register signed `/wp-json/lastlayer/v1/wc/*` routes.
	 */
	public static function register_routes() {
		register_rest_route(
			'lastlayer/v1',
			'/wc/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_search_products' ),
				'permission_callback' => array( __CLASS__, 'verify_webhook_secret' ),
			)
		);

		register_rest_route(
			'lastlayer/v1',
			'/wc/product',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_get_product_details' ),
				'permission_callback' => array( __CLASS__, 'verify_webhook_secret' ),
			)
		);

		register_rest_route(
			'lastlayer/v1',
			'/wc/order-status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_lookup_order_status' ),
				'permission_callback' => array( __CLASS__, 'verify_webhook_secret' ),
			)
		);

		register_rest_route(
			'lastlayer/v1',
			'/wc/cart',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_get_cart' ),
				'permission_callback' => array( __CLASS__, 'verify_webhook_secret' ),
			)
		);

		register_rest_route(
			'lastlayer/v1',
			'/wc/customer-orders',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_get_customer_orders' ),
				'permission_callback' => array( __CLASS__, 'verify_webhook_secret' ),
			)
		);
	}

	/**
	 * Verify `X-LastLayer-WP-Secret` header in constant time.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool|WP_Error
	 */
	public static function verify_webhook_secret( $request ) {
		$settings = lastlayer_ai_get_settings();
		$expected = isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';
		$provided = (string) $request->get_header( 'X-LastLayer-WP-Secret' );

		if ( empty( $expected ) || empty( $provided ) || ! hash_equals( $expected, $provided ) ) {
			return new WP_Error(
				'lastlayer_forbidden',
				__( 'Invalid or missing X-LastLayer-WP-Secret header.', 'lastlayer-ai' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Live product catalog search (`wc_search_products`).
	 *
	 * @param WP_REST_Request $request Request with optional `search_query`, `category`, `max_price`, `in_stock_only`.
	 * @return WP_REST_Response
	 */
	public static function handle_search_products( $request ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'WooCommerce is not active on this site.',
				),
				200
			);
		}

		$search_query  = sanitize_text_field( (string) $request->get_param( 'search_query' ) );
		$category      = sanitize_text_field( (string) $request->get_param( 'category' ) );
		$max_price_raw = sanitize_text_field( (string) $request->get_param( 'max_price' ) );
		$in_stock_raw  = strtolower( sanitize_text_field( (string) $request->get_param( 'in_stock_only' ) ) );

		// Strip unresolved template tokens if omitted by LLM.
		if ( 0 === strpos( $search_query, '{' ) ) {
			$search_query = '';
		}
		if ( 0 === strpos( $category, '{' ) ) {
			$category = '';
		}
		if ( 0 === strpos( $max_price_raw, '{' ) ) {
			$max_price_raw = '';
		}

		$max_price     = is_numeric( $max_price_raw ) ? (float) $max_price_raw : 0.0;
		$in_stock_only = in_array( $in_stock_raw, array( '1', 'true', 'yes', 'instock' ), true );

		$args = array(
			'status'  => 'publish',
			'limit'   => 24,
			'orderby' => 'date',
			'order'   => 'DESC',
		);

		if ( '' !== $search_query ) {
			$args['s'] = $search_query;
		}
		if ( '' !== $category ) {
			$term = get_term_by( 'slug', sanitize_title( $category ), 'product_cat' );
			if ( ! $term ) {
				$term = get_term_by( 'name', $category, 'product_cat' );
			}
			if ( $term && ! is_wp_error( $term ) ) {
				$args['category'] = array( $term->slug );
			}
		}
		if ( $in_stock_only ) {
			$args['stock_status'] = 'instock';
		}

		$products = wc_get_products( $args );

		// Fallback broad match across product titles/descriptions/categories if strict `s` matched 0 items.
		if ( empty( $products ) && '' !== $search_query ) {
			unset( $args['s'] );
			$args['limit'] = 40;
			$all_candidates = wc_get_products( $args );
			$keywords       = array_filter( preg_split( '/\s+/', strtolower( $search_query ) ) );
			foreach ( $all_candidates as $cand ) {
				$haystack = strtolower(
					$cand->get_name() . ' ' .
					wp_strip_all_tags( $cand->get_short_description() ) . ' ' .
					wp_strip_all_tags( $cand->get_description() ) . ' ' .
					implode( ' ', wp_get_post_terms( $cand->get_id(), 'product_cat', array( 'fields' => 'names' ) ) )
				);
				foreach ( $keywords as $kw ) {
					if ( strlen( $kw ) >= 2 && false !== strpos( $haystack, $kw ) ) {
						$products[] = $cand;
						break;
					}
				}
			}
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		$items    = array();

		foreach ( $products as $product ) {
			$p_val = (float) $product->get_price();
			if ( $max_price > 0 && $p_val > $max_price ) {
				continue;
			}
			$items[] = self::serialize_product_summary( $product, $currency );
			if ( count( $items ) >= 12 ) {
				break;
			}
		}

		return new WP_REST_Response(
			array(
				'ok'       => true,
				'currency' => $currency,
				'count'    => count( $items ),
				'products' => $items,
			),
			200
		);
	}

	/**
	 * Live single product details & variations (`wc_get_product_details`).
	 *
	 * @param WP_REST_Request $request Request with `product_id` or `sku`.
	 * @return WP_REST_Response
	 */
	public static function handle_get_product_details( $request ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'WooCommerce is not active.' ), 200 );
		}

		$pid_raw = sanitize_text_field( (string) $request->get_param( 'product_id' ) );
		$sku_raw = sanitize_text_field( (string) $request->get_param( 'sku' ) );
		if ( 0 === strpos( $pid_raw, '{' ) ) {
			$pid_raw = '';
		}
		if ( 0 === strpos( $sku_raw, '{' ) ) {
			$sku_raw = '';
		}

		$product = null;
		if ( is_numeric( $pid_raw ) && (int) $pid_raw > 0 ) {
			$product = wc_get_product( (int) $pid_raw );
		}
		if ( ! $product && '' !== $sku_raw && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$found_id = wc_get_product_id_by_sku( $sku_raw );
			if ( $found_id ) {
				$product = wc_get_product( $found_id );
			}
		}

		if ( ! $product || 'publish' !== get_post_status( $product->get_id() ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'Product not found.',
				),
				200
			);
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		$detail   = self::serialize_product_summary( $product, $currency );
		$detail['description'] = LastLayer_AI_Content_Sync::clean_html_to_markdown_text( $product->get_description() );

		$attrs_out = array();
		foreach ( $product->get_attributes() as $attr ) {
			if ( is_object( $attr ) && method_exists( $attr, 'get_name' ) ) {
				$attrs_out[ wc_attribute_label( $attr->get_name() ) ] = $product->get_attribute( $attr->get_name() );
			}
		}
		$detail['attributes'] = $attrs_out;

		$variations_out = array();
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
			foreach ( array_slice( (array) $product->get_children(), 0, 30 ) as $vid ) {
				$v_obj = wc_get_product( $vid );
				if ( ! $v_obj ) {
					continue;
				}
				$variations_out[] = array(
					'variation_id'   => $v_obj->get_id(),
					'sku'            => $v_obj->get_sku(),
					'price'          => $v_obj->get_price(),
					'regular_price'  => $v_obj->get_regular_price(),
					'sale_price'     => $v_obj->get_sale_price(),
					'stock_status'   => $v_obj->get_stock_status(),
					'stock_quantity' => $v_obj->get_stock_quantity(),
					'attributes'     => $v_obj->get_variation_attributes(),
				);
			}
		}
		$detail['variations'] = $variations_out;

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'product' => $detail,
			),
			200
		);
	}

	/**
	 * Verified customer order status lookup (`wc_lookup_order_status`).
	 * Requires BOTH `order_number` AND matching `billing_email`.
	 *
	 * @param WP_REST_Request $request POST request with `order_number` and `billing_email`.
	 * @return WP_REST_Response
	 */
	public static function handle_lookup_order_status( $request ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'WooCommerce is not active.' ), 200 );
		}

		$params        = $request->get_json_params();
		$order_raw     = isset( $params['order_number'] ) ? (string) $params['order_number'] : (string) $request->get_param( 'order_number' );
		$email_raw     = isset( $params['billing_email'] ) ? (string) $params['billing_email'] : (string) $request->get_param( 'billing_email' );
		$clean_num     = preg_replace( '/[^0-9]/', '', sanitize_text_field( $order_raw ) );
		$billing_email = strtolower( trim( sanitize_email( $email_raw ) ) );

		if ( empty( $clean_num ) || empty( $billing_email ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'Both order_number and billing_email are required to verify order ownership.',
				),
				200
			);
		}

		$order = wc_get_order( (int) $clean_num );
		if ( ! $order ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'No matching order was found for that order number and billing email.',
				),
				200
			);
		}

		$order_email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( empty( $order_email ) || ! hash_equals( $order_email, $billing_email ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'No matching order was found for that order number and billing email.',
				),
				200
			);
		}

		$line_items = array();
		foreach ( $order->get_items() as $item ) {
			$line_items[] = array(
				'name'     => $item->get_name(),
				'quantity' => $item->get_quantity(),
				'total'    => $order->get_formatted_line_subtotal( $item ),
			);
		}

		$date_created = $order->get_date_created();
		return new WP_REST_Response(
			array(
				'ok'    => true,
				'order' => array(
					'order_number'    => $order->get_order_number(),
					'status'          => wc_get_order_status_name( $order->get_status() ),
					'status_slug'     => $order->get_status(),
					'date_created'    => $date_created ? $date_created->date( 'Y-m-d H:i' ) : '',
					'total'           => wp_strip_all_tags( $order->get_formatted_order_total() ),
					'currency'        => $order->get_currency(),
					'shipping_method' => $order->get_shipping_method(),
					'shipping_city'   => $order->get_shipping_city(),
					'shipping_country'=> $order->get_shipping_country(),
					'items'           => $line_items,
					'customer_note'   => $order->get_customer_note(),
				),
			),
			200
		);
	}

	/**
	 * Live shopping cart lookup directly from WooCommerce DB sessions (`wc_get_cart`).
	 * Reads `wp_woocommerce_sessions` by `wc_session_key` (or signed-in `user_id`).
	 *
	 * @param WP_REST_Request $request POST request with `wc_session_key` and/or `user_id`.
	 * @return WP_REST_Response
	 */
	public static function handle_get_cart( $request ) {
		if ( ! function_exists( 'WC' ) || ! class_exists( 'WC_Session_Handler' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'WooCommerce session handler is not active.' ), 200 );
		}

		$params      = $request->get_json_params();
		$session_key = isset( $params['wc_session_key'] ) ? sanitize_text_field( (string) $params['wc_session_key'] ) : sanitize_text_field( (string) $request->get_param( 'wc_session_key' ) );
		$user_id_raw = isset( $params['user_id'] ) ? sanitize_text_field( (string) $params['user_id'] ) : sanitize_text_field( (string) $request->get_param( 'user_id' ) );

		$lookup_key = '';
		if ( '' !== $session_key ) {
			$lookup_key = $session_key;
		} elseif ( '' !== $user_id_raw && ctype_digit( $user_id_raw ) && (int) $user_id_raw > 0 ) {
			$lookup_key = $user_id_raw;
		}

		$currency     = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		$cart_url     = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '';
		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '';

		if ( '' === $lookup_key ) {
			return new WP_REST_Response(
				array(
					'ok'           => true,
					'item_count'   => 0,
					'subtotal'     => '$0.00',
					'total'        => '$0.00',
					'currency'     => $currency,
					'cart_url'     => $cart_url,
					'checkout_url' => $checkout_url,
					'items'        => array(),
					'note'         => 'Cart is currently empty (no active WooCommerce session yet).',
				),
				200
			);
		}

		$handler = new WC_Session_Handler();
		$session = $handler->get_session( $lookup_key, array() );
		if ( ! is_array( $session ) || empty( $session['cart'] ) ) {
			return new WP_REST_Response(
				array(
					'ok'           => true,
					'item_count'   => 0,
					'subtotal'     => '$0.00',
					'total'        => '$0.00',
					'currency'     => $currency,
					'cart_url'     => $cart_url,
					'checkout_url' => $checkout_url,
					'items'        => array(),
				),
				200
			);
		}

		$raw_cart = is_string( $session['cart'] ) ? maybe_unserialize( $session['cart'] ) : $session['cart'];
		if ( ! is_array( $raw_cart ) ) {
			$raw_cart = array();
		}

		$items_out  = array();
		$item_count = 0;
		$subtotal   = 0.0;

		foreach ( $raw_cart as $ci ) {
			if ( ! is_array( $ci ) ) {
				continue;
			}
			$pid = ! empty( $ci['variation_id'] ) ? (int) $ci['variation_id'] : (int) ( isset( $ci['product_id'] ) ? $ci['product_id'] : 0 );
			$qty = isset( $ci['quantity'] ) ? (int) $ci['quantity'] : 1;
			if ( $pid <= 0 || $qty <= 0 ) {
				continue;
			}
			$prod = wc_get_product( $pid );
			if ( ! $prod ) {
				continue;
			}
			$unit_price  = (float) $prod->get_price();
			$line_total  = isset( $ci['line_total'] ) ? (float) $ci['line_total'] : ( $unit_price * $qty );
			$item_count += $qty;
			$subtotal   += $line_total;
			$items_out[] = array(
				'product_id' => $pid,
				'name'       => html_entity_decode( $prod->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'sku'        => $prod->get_sku(),
				'quantity'   => $qty,
				'unit_price' => html_entity_decode( wp_strip_all_tags( wc_price( $unit_price ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'line_total' => html_entity_decode( wp_strip_all_tags( wc_price( $line_total ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'        => get_permalink( $prod->get_id() ),
			);
		}

		$totals  = isset( $session['cart_totals'] ) ? ( is_string( $session['cart_totals'] ) ? maybe_unserialize( $session['cart_totals'] ) : $session['cart_totals'] ) : array();
		$tot_num = ( is_array( $totals ) && isset( $totals['total'] ) ) ? (float) $totals['total'] : $subtotal;
		$sub_num = ( is_array( $totals ) && isset( $totals['subtotal'] ) ) ? (float) $totals['subtotal'] : $subtotal;

		return new WP_REST_Response(
			array(
				'ok'           => true,
				'item_count'   => $item_count,
				'subtotal'     => html_entity_decode( wp_strip_all_tags( wc_price( $sub_num ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'total'        => html_entity_decode( wp_strip_all_tags( wc_price( $tot_num ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'currency'     => $currency,
				'cart_url'     => $cart_url,
				'checkout_url' => $checkout_url,
				'items'        => $items_out,
			),
			200
		);
	}

	/**
	 * Signed-in customer recent orders lookup directly from WooCommerce DB (`wc_get_customer_orders`).
	 *
	 * @param WP_REST_Request $request POST request with `email` and/or `user_id`.
	 * @return WP_REST_Response
	 */
	public static function handle_get_customer_orders( $request ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'WooCommerce is not active.' ), 200 );
		}

		$params  = $request->get_json_params();
		$user_id = isset( $params['user_id'] ) ? (int) $params['user_id'] : (int) $request->get_param( 'user_id' );
		$email   = isset( $params['email'] ) ? strtolower( trim( sanitize_email( (string) $params['email'] ) ) ) : strtolower( trim( sanitize_email( (string) $request->get_param( 'email' ) ) ) );

		if ( $user_id <= 0 && '' === $email ) {
			return new WP_REST_Response(
				array(
					'ok'            => false,
					'authenticated' => false,
					'error'         => 'Customer is not signed in. Ask for their order number and billing email to use wc_lookup_order_status instead.',
				),
				200
			);
		}

		$args = array(
			'limit'   => 10,
			'orderby' => 'date',
			'order'   => 'DESC',
		);
		if ( $user_id > 0 ) {
			$args['customer_id'] = $user_id;
		} else {
			$args['billing_email'] = $email;
		}

		$orders     = wc_get_orders( $args );
		$orders_out = array();
		foreach ( $orders as $order ) {
			$items_out = array();
			foreach ( $order->get_items() as $item ) {
				$items_out[] = array(
					'name'     => html_entity_decode( $item->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'quantity' => (int) $item->get_quantity(),
					'total'    => html_entity_decode( wp_strip_all_tags( $order->get_formatted_line_subtotal( $item ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				);
			}
			$dc           = $order->get_date_created();
			$orders_out[] = array(
				'order_number' => $order->get_order_number(),
				'status'       => wc_get_order_status_name( $order->get_status() ),
				'date_created' => $dc ? $dc->date( 'Y-m-d' ) : '',
				'total'        => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'currency'     => $order->get_currency(),
				'items'        => $items_out,
			);
		}

		return new WP_REST_Response(
			array(
				'ok'          => true,
				'order_count' => count( $orders_out ),
				'orders'      => $orders_out,
			),
			200
		);
	}

	/**
	 * Serialize a WooCommerce product into a compact JSON card structure.
	 *
	 * @param WC_Product $product  Product instance.
	 * @param string     $currency Store currency code.
	 * @return array<string, mixed>
	 */
	private static function serialize_product_summary( $product, $currency ) {
		$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		return array(
			'product_id'        => $product->get_id(),
			'name'              => html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'sku'               => $product->get_sku(),
			'type'              => $product->get_type(),
			'price'             => $product->get_price(),
			'regular_price'     => $product->get_regular_price(),
			'sale_price'        => $product->get_sale_price(),
			'on_sale'           => $product->is_on_sale(),
			'currency'          => $currency,
			'stock_status'      => $product->get_stock_status(),
			'stock_quantity'    => $product->get_stock_quantity(),
			'in_stock'          => $product->is_in_stock(),
			'categories'        => is_array( $cats ) ? array_values( $cats ) : array(),
			'short_description' => LastLayer_AI_Content_Sync::clean_html_to_markdown_text( $product->get_short_description() ),
			'url'               => get_permalink( $product->get_id() ),
			'add_to_cart_url'   => home_url( '/?add-to-cart=' . $product->get_id() ),
			'image_url'         => (string) wp_get_attachment_image_url( $product->get_image_id(), 'medium' ),
		);
	}
}

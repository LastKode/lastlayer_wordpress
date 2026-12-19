<?php
/**
 * WordPress Posts, Pages, Custom Post Types & WooCommerce Catalog RAG Content Sync.
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LastLayer_AI_Content_Sync {

	const META_EXCLUDE = '_lastlayer_ai_exclude';

	/**
	 * Register editor metabox and automatic live RAG sync hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_exclusion_metabox' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save_post_meta_and_autosync' ), 20, 2 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_woocommerce_product_updated' ), 20, 1 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_woocommerce_product_updated' ), 20, 1 );
	}

	/**
	 * Return all public WordPress post types eligible for knowledge sync (excluding attachments).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_available_post_types() {
		$objects = get_post_types( array( 'public' => true ), 'objects' );
		$out     = array();

		foreach ( $objects as $slug => $obj ) {
			if ( in_array( $slug, array( 'attachment', 'revision', 'nav_menu_item' ), true ) ) {
				continue;
			}
			$counts      = wp_count_posts( $slug );
			$pub_count   = isset( $counts->publish ) ? (int) $counts->publish : 0;
			$out[ $slug ] = array(
				'slug'  => $slug,
				'label' => isset( $obj->labels->name ) ? $obj->labels->name : ucfirst( $slug ),
				'count' => $pub_count,
			);
		}
		return $out;
	}

	/**
	 * Parse comma-separated excluded post IDs from settings.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array<int>
	 */
	public static function get_excluded_ids( $settings ) {
		$raw = isset( $settings['excluded_ids'] ) ? (string) $settings['excluded_ids'] : '';
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$parts = preg_split( '/[\s,]+/', $raw );
		$ids   = array();
		if ( is_array( $parts ) ) {
			foreach ( $parts as $p ) {
				$id = absint( $p );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Build deterministic RAG filename for a WordPress post/page/product.
	 *
	 * @param WP_Post|int $post Post object or ID.
	 * @return string
	 */
	public static function get_rag_filename_for_post( $post ) {
		$post_obj = is_numeric( $post ) ? get_post( (int) $post ) : $post;
		$ptype    = ( $post_obj instanceof WP_Post ) ? sanitize_key( $post_obj->post_type ) : 'item';
		$pid      = ( $post_obj instanceof WP_Post ) ? (int) $post_obj->ID : absint( $post );
		return sprintf( 'wp_%s_%d.md', $ptype, $pid );
	}

	/**
	 * Determine whether a post is currently eligible to be included in the RAG knowledge base.
	 *
	 * @param WP_Post              $post     WordPress post object.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return bool
	 */
	public static function is_post_syncable( $post, $settings ) {
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		if ( 'publish' !== $post->post_status ) {
			return false;
		}
		if ( ! empty( $post->post_password ) ) {
			return false;
		}
		$enabled_types = isset( $settings['sync_post_types'] ) && is_array( $settings['sync_post_types'] )
			? $settings['sync_post_types']
			: array();
		if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
			return false;
		}
		if ( in_array( (int) $post->ID, self::get_excluded_ids( $settings ), true ) ) {
			return false;
		}
		$excluded_meta = get_post_meta( $post->ID, self::META_EXCLUDE, true );
		if ( '1' === (string) $excluded_meta ) {
			return false;
		}

		// Automatically skip WooCommerce utility endpoints (Cart / Checkout / My Account) when blank or shortcode-only.
		if ( function_exists( 'wc_get_page_id' ) && 'page' === $post->post_type ) {
			$wc_system_pages = array(
				(int) wc_get_page_id( 'cart' ),
				(int) wc_get_page_id( 'checkout' ),
				(int) wc_get_page_id( 'myaccount' ),
			);
			if ( in_array( (int) $post->ID, $wc_system_pages, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Query all eligible published post IDs for full or batched sync.
	 *
	 * @return array<int>
	 */
	public static function get_all_syncable_post_ids() {
		$settings      = lastlayer_ai_get_settings();
		$enabled_types = isset( $settings['sync_post_types'] ) && is_array( $settings['sync_post_types'] )
			? array_filter( array_map( 'sanitize_key', $settings['sync_post_types'] ) )
			: array();

		if ( empty( $enabled_types ) ) {
			return array();
		}

		$query_args = array(
			'post_type'      => array_values( $enabled_types ),
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'has_password'   => false,
			'no_found_rows'  => true,
		);

		$excluded     = self::get_excluded_ids( $settings );
		$excluded_map = array_flip( array_map( 'intval', $excluded ) );

		$raw_ids = get_posts( $query_args );
		$out     = array();
		foreach ( $raw_ids as $pid ) {
			$pid_int = (int) $pid;
			if ( isset( $excluded_map[ $pid_int ] ) ) {
				continue;
			}
			$post = get_post( $pid_int );
			if ( $post && self::is_post_syncable( $post, $settings ) ) {
				$out[] = $pid_int;
			}
		}
		return $out;
	}

	/**
	 * Convert HTML content into clean, readable Markdown-style plain text.
	 *
	 * @param string $html Raw post HTML/blocks/shortcodes.
	 * @return string
	 */
	public static function clean_html_to_markdown_text( $html ) {
		if ( '' === trim( (string) $html ) ) {
			return '';
		}
		$text = strip_shortcodes( (string) $html );
		// Convert headings and block breaks into structured newlines before stripping tags.
		$text = preg_replace( '/<h1[^>]*>(.*?)<\/h1>/is', "\n## $1\n", $text );
		$text = preg_replace( '/<h2[^>]*>(.*?)<\/h2>/is', "\n## $1\n", $text );
		$text = preg_replace( '/<h3[^>]*>(.*?)<\/h3>/is', "\n### $1\n", $text );
		$text = preg_replace( '/<h4[^>]*>(.*?)<\/h4>/is', "\n#### $1\n", $text );
		$text = preg_replace( '/<li[^>]*>(.*?)<\/li>/is', "\n- $1", $text );
		$text = preg_replace( '/<(br|p|div|section|article|tr)[^>]*>/i', "\n", $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * Build a structured Markdown document for a single WordPress post, page, CPT, or WooCommerce product.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string>|null
	 */
	public static function build_document_for_post( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! ( $post instanceof WP_Post ) ) {
			return null;
		}

		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			return self::build_woocommerce_product_document( $post );
		}

		$title     = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$permalink = get_permalink( $post );
		$excerpt   = self::clean_html_to_markdown_text( $post->post_excerpt );
		$body      = self::clean_html_to_markdown_text( $post->post_content );

		$tax_lines = array();
		$tax_names = get_object_taxonomies( $post->post_type, 'objects' );
		foreach ( $tax_names as $tax_slug => $tax_obj ) {
			if ( empty( $tax_obj->public ) ) {
				continue;
			}
			$terms = get_the_terms( $post->ID, $tax_slug );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$names       = wp_list_pluck( $terms, 'name' );
				$label       = isset( $tax_obj->labels->name ) ? $tax_obj->labels->name : ucfirst( $tax_slug );
				$tax_lines[] = sprintf( '- %s: %s', $label, implode( ', ', $names ) );
			}
		}

		$lines   = array();
		$lines[] = '# ' . ( $title ? $title : 'Untitled' );
		$lines[] = '';
		$lines[] = '- Content Type: ' . ucfirst( $post->post_type );
		$lines[] = '- URL: ' . $permalink;
		$lines[] = '- Last Updated: ' . get_the_modified_date( 'Y-m-d', $post );
		foreach ( $tax_lines as $tl ) {
			$lines[] = $tl;
		}

		if ( '' !== $excerpt ) {
			$lines[] = '';
			$lines[] = '## Summary';
			$lines[] = $excerpt;
		}

		if ( '' !== $body ) {
			$lines[] = '';
			$lines[] = '## Content';
			$lines[] = $body;
		}

		$markdown = trim( implode( "\n", $lines ) );
		if ( '' === $markdown ) {
			return null;
		}

		return array(
			'filename'  => self::get_rag_filename_for_post( $post ),
			'title'     => $title,
			'url'       => (string) $permalink,
			'post_type' => $post->post_type,
			'text'      => $markdown,
		);
	}

	/**
	 * Build a rich WooCommerce Product Markdown document including pricing, stock, attributes, and variations.
	 *
	 * @param WP_Post $post Product post object.
	 * @return array<string, string>|null
	 */
	private static function build_woocommerce_product_document( $post ) {
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return null;
		}

		$title         = html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$permalink     = get_permalink( $post->ID );
		$currency      = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		$price         = $product->get_price();
		$regular_price = $product->get_regular_price();
		$sale_price    = $product->get_sale_price();
		$sku           = $product->get_sku();
		$stock_status  = $product->get_stock_status();
		$stock_qty     = $product->get_stock_quantity();
		$image_url     = wp_get_attachment_image_url( $product->get_image_id(), 'large' );

		$cats      = wp_get_post_terms( $post->ID, 'product_cat', array( 'fields' => 'names' ) );
		$tags      = wp_get_post_terms( $post->ID, 'product_tag', array( 'fields' => 'names' ) );
		$short_txt = self::clean_html_to_markdown_text( $product->get_short_description() );
		$full_txt  = self::clean_html_to_markdown_text( $product->get_description() );

		$lines   = array();
		$lines[] = '# Product: ' . $title;
		$lines[] = '';
		$lines[] = '- Product ID: ' . $product->get_id();
		$lines[] = '- Product URL: ' . $permalink;
		if ( ! empty( $sku ) ) {
			$lines[] = '- SKU: ' . $sku;
		}
		if ( '' !== (string) $price ) {
			$price_line = sprintf( '%s %s', $price, $currency );
			if ( $product->is_on_sale() && '' !== (string) $regular_price && '' !== (string) $sale_price ) {
				$price_line = sprintf( '%s %s (On Sale — Regular Price: %s %s)', $sale_price, $currency, $regular_price, $currency );
			}
			$lines[] = '- Price: ' . $price_line;
		}
		$stock_label = ( 'instock' === $stock_status ) ? 'In Stock' : ( ( 'onbackorder' === $stock_status ) ? 'Available on Backorder' : 'Out of Stock' );
		if ( null !== $stock_qty ) {
			$stock_label .= sprintf( ' (%d available)', (int) $stock_qty );
		}
		$lines[] = '- Availability: ' . $stock_label;

		if ( is_array( $cats ) && ! empty( $cats ) ) {
			$lines[] = '- Categories: ' . implode( ', ', $cats );
		}
		if ( is_array( $tags ) && ! empty( $tags ) ) {
			$lines[] = '- Tags: ' . implode( ', ', $tags );
		}
		if ( ! empty( $image_url ) ) {
			$lines[] = '- Product Image: ' . $image_url;
		}

		// Attributes (Size, Color, Material, Specs).
		$attributes = $product->get_attributes();
		if ( ! empty( $attributes ) ) {
			$attr_lines = array();
			foreach ( $attributes as $attr ) {
				if ( is_object( $attr ) && method_exists( $attr, 'get_name' ) ) {
					$a_label = wc_attribute_label( $attr->get_name() );
					$a_val   = $product->get_attribute( $attr->get_name() );
					if ( '' !== trim( (string) $a_val ) ) {
						$attr_lines[] = sprintf( '- %s: %s', $a_label, $a_val );
					}
				}
			}
			if ( ! empty( $attr_lines ) ) {
				$lines[] = '';
				$lines[] = '## Specifications & Attributes';
				foreach ( $attr_lines as $al ) {
					$lines[] = $al;
				}
			}
		}

		// Variable Product Variations.
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
			$children  = array_slice( (array) $product->get_children(), 0, 40 );
			$var_lines = array();
			foreach ( $children as $vid ) {
				$var_obj = wc_get_product( $vid );
				if ( ! $var_obj ) {
					continue;
				}
				$v_attrs = $var_obj->get_variation_attributes();
				$parts   = array();
				foreach ( $v_attrs as $vk => $vv ) {
					$clean_k = wc_attribute_label( str_replace( 'attribute_', '', $vk ) );
					if ( '' !== (string) $vv ) {
						$parts[] = $clean_k . ': ' . $vv;
					}
				}
				$v_stock   = 'instock' === $var_obj->get_stock_status() ? 'In Stock' : 'Out of Stock';
				$var_lines[] = sprintf(
					'- %s — %s %s (%s)%s',
					! empty( $parts ) ? implode( ', ', $parts ) : 'Variation #' . $vid,
					$var_obj->get_price(),
					$currency,
					$v_stock,
					$var_obj->get_sku() ? ' [SKU: ' . $var_obj->get_sku() . ']' : ''
				);
			}
			if ( ! empty( $var_lines ) ) {
				$lines[] = '';
				$lines[] = '## Available Variations';
				foreach ( $var_lines as $vl ) {
					$lines[] = $vl;
				}
			}
		}

		if ( '' !== $short_txt ) {
			$lines[] = '';
			$lines[] = '## Product Highlights';
			$lines[] = $short_txt;
		}
		if ( '' !== $full_txt ) {
			$lines[] = '';
			$lines[] = '## Full Product Description';
			$lines[] = $full_txt;
		}

		return array(
			'filename'  => self::get_rag_filename_for_post( $post ),
			'title'     => $title,
			'url'       => (string) $permalink,
			'post_type' => 'product',
			'text'      => trim( implode( "\n", $lines ) ),
		);
	}

	/**
	 * Register per-post "LastLayer AI Knowledge Sync" sidebar metabox.
	 */
	public static function register_exclusion_metabox() {
		$settings = lastlayer_ai_get_settings();
		$types    = isset( $settings['sync_post_types'] ) && is_array( $settings['sync_post_types'] )
			? $settings['sync_post_types']
			: array( 'page', 'post' );

		foreach ( $types as $pt ) {
			add_meta_box(
				'lastlayer_ai_sync_box',
				__( 'LastLayer AI Knowledge Base', 'lastlayer-ai' ),
				array( __CLASS__, 'render_exclusion_metabox' ),
				$pt,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render per-post inclusion checkbox.
	 *
	 * @param WP_Post $post Current post.
	 */
	public static function render_exclusion_metabox( $post ) {
		wp_nonce_field( 'lastlayer_ai_post_meta', 'lastlayer_ai_post_meta_nonce' );
		$excluded = '1' === (string) get_post_meta( $post->ID, self::META_EXCLUDE, true );
		?>
		<p style="margin:6px 0;">
			<label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;">
				<input type="checkbox" name="lastlayer_ai_include_post" value="1" <?php checked( ! $excluded ); ?> style="margin-top:2px;" />
				<span><?php esc_html_e( 'Include this item in LastLayer AI Chat & Live Avatar knowledge base', 'lastlayer-ai' ); ?></span>
			</label>
		</p>
		<?php
	}

	/**
	 * Save metabox toggle and trigger live single-item RAG upsert/delete when auto-sync is enabled.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function on_save_post_meta_and_autosync( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if (
			isset( $_POST['lastlayer_ai_post_meta_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lastlayer_ai_post_meta_nonce'] ) ), 'lastlayer_ai_post_meta' )
			&& current_user_can( 'edit_post', $post_id )
		) {
			$include = isset( $_POST['lastlayer_ai_include_post'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['lastlayer_ai_include_post'] ) );
			if ( $include ) {
				delete_post_meta( $post_id, self::META_EXCLUDE );
			} else {
				update_post_meta( $post_id, self::META_EXCLUDE, '1' );
			}
		}

		self::maybe_autosync_single_post( $post_id );
	}

	/**
	 * Trigger single-product RAG update when WooCommerce updates price/stock programmatically.
	 *
	 * @param int $product_id WooCommerce Product ID.
	 */
	public static function on_woocommerce_product_updated( $product_id ) {
		self::maybe_autosync_single_post( (int) $product_id );
	}

	/**
	 * Sync or remove a single post/page/product in LastLayer RAG when auto-sync is active.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function maybe_autosync_single_post( $post_id ) {
		$settings = lastlayer_ai_get_settings();
		if ( empty( $settings['auto_sync_on_save'] ) || empty( $settings['api_key'] ) || empty( $settings['layer_id'] ) ) {
			return;
		}

		$post = get_post( (int) $post_id );
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}

		if ( self::is_post_syncable( $post, $settings ) ) {
			$doc = self::build_document_for_post( $post->ID );
			if ( $doc ) {
				$res = LastLayer_AI_API_Client::sync_documents( $settings['layer_id'], array( $doc ), false );
				if ( ! is_wp_error( $res ) && ! empty( $res['ok'] ) ) {
					lastlayer_ai_update_settings(
						array(
							'last_sync_at'     => current_time( 'mysql' ),
							'last_sync_files'  => isset( $res['rag_file_count'] ) ? (int) $res['rag_file_count'] : (int) $settings['last_sync_files'],
							'last_sync_chunks' => isset( $res['rag_chunk_count'] ) ? (int) $res['rag_chunk_count'] : (int) $settings['last_sync_chunks'],
							'last_sync_chars'  => isset( $res['rag_chars'] ) ? (int) $res['rag_chars'] : (int) $settings['last_sync_chars'],
						)
					);
				}
			}
		} else {
			$fname = self::get_rag_filename_for_post( $post );
			LastLayer_AI_API_Client::delete_documents( $settings['layer_id'], array( $fname ) );
		}
	}

	/**
	 * Delete RAG file when a post/page/product is trashed or permanently deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_post_removed( $post_id ) {
		$settings = lastlayer_ai_get_settings();
		if ( empty( $settings['auto_sync_on_save'] ) || empty( $settings['api_key'] ) || empty( $settings['layer_id'] ) ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( $post instanceof WP_Post ) {
			$fname = self::get_rag_filename_for_post( $post );
			LastLayer_AI_API_Client::delete_documents( $settings['layer_id'], array( $fname ) );
		}
	}
}

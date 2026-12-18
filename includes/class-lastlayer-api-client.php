<?php
/**
 * LastLayer HTTPS API Client for WordPress.
 *
 * @package LastLayer_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LastLayer_AI_API_Client {

	/**
	 * Resolve sanitized API base URL.
	 *
	 * @return string
	 */
	public static function get_api_base() {
		$settings = lastlayer_ai_get_settings();
		$base     = ! empty( $settings['api_base'] ) ? trim( (string) $settings['api_base'] ) : LASTLAYER_AI_API_BASE;
		return untrailingslashit( esc_url_raw( $base ) );
	}

	/**
	 * Perform an authenticated or public HTTP request to the LastLayer API.
	 *
	 * @param string               $method   HTTP method (GET, POST, DELETE).
	 * @param string               $endpoint Endpoint path starting with /.
	 * @param array<string, mixed> $body     JSON request body for POST/PUT/DELETE.
	 * @param string               $api_key  Optional explicit API key override.
	 * @param int                  $timeout  Timeout in seconds.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function request( $method, $endpoint, $body = array(), $api_key = '', $timeout = 45 ) {
		$settings = lastlayer_ai_get_settings();
		$key      = ! empty( $api_key ) ? trim( (string) $api_key ) : trim( (string) $settings['api_key'] );
		$url      = self::get_api_base() . $endpoint;

		$headers = array(
			'Accept'       => 'application/json',
			'Content-Type' => 'application/json',
			'User-Agent'   => 'LastLayer-WordPress/' . LASTLAYER_AI_VERSION . '; ' . home_url(),
		);

		if ( ! empty( $key ) ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}

		$args = array(
			'method'  => strtoupper( $method ),
			'headers' => $headers,
			'timeout' => max( 10, (int) $timeout ),
		);

		if ( 'GET' !== $args['method'] && ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $data ) && ! empty( $data['detail'] )
				? ( is_string( $data['detail'] ) ? $data['detail'] : wp_json_encode( $data['detail'] ) )
				: sprintf(
					/* translators: %d: HTTP status code */
					__( 'LastLayer API returned HTTP %d.', 'lastlayer-ai' ),
					$code
				);
			return new WP_Error( 'lastlayer_api_error', $msg, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Exchange a 1-Click Connect code for an API key.
	 *
	 * @param string $code  Single-use connect code.
	 * @param string $state Nonce/state token.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function exchange_connect_code( $code, $state ) {
		return self::request(
			'POST',
			'/api/v1/integrations/wordpress/exchange-code',
			array(
				'code'     => sanitize_text_field( $code ),
				'site_url' => home_url(),
				'state'    => sanitize_text_field( $state ),
			),
			'',
			25
		);
	}

	/**
	 * Fetch account connection status, 8 Default Stock 3D Avatars, layers, apps, and frontier models.
	 *
	 * @param string $api_key Optional explicit API key to verify before saving.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_status( $api_key = '' ) {
		return self::request( 'GET', '/api/v1/integrations/wordpress/status', array(), $api_key, 25 );
	}

	/**
	 * Provision or update the site's RAG Cognitive Layer, WooCommerce Live Tools, and Widget App.
	 *
	 * @param array<string, mixed> $payload Provisioning options.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function provision( $payload ) {
		return self::request( 'POST', '/api/v1/integrations/wordpress/provision', $payload, '', 45 );
	}

	/**
	 * Batch upsert WordPress posts/pages/products into ChromaDB RAG.
	 *
	 * @param string                            $layer_id       Target Cognitive Layer ID.
	 * @param array<int, array<string, string>> $documents      Batch of {filename, text, title, url, post_type}.
	 * @param bool                              $clear_existing Whether to clear previous RAG documents on first batch.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function sync_documents( $layer_id, $documents, $clear_existing = false ) {
		return self::request(
			'POST',
			'/api/v1/integrations/wordpress/sync-documents',
			array(
				'layer_id'       => sanitize_text_field( $layer_id ),
				'documents'      => array_values( $documents ),
				'clear_existing' => (bool) $clear_existing,
			),
			'',
			90
		);
	}

	/**
	 * Delete specific documents by filename from the Cognitive Layer's ChromaDB RAG store.
	 *
	 * @param string        $layer_id  Target Cognitive Layer ID.
	 * @param array<string> $filenames Filenames to delete (e.g. wp_post_42.md).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_documents( $layer_id, $filenames ) {
		return self::request(
			'POST',
			'/api/v1/integrations/wordpress/delete-documents',
			array(
				'layer_id'  => sanitize_text_field( $layer_id ),
				'filenames' => array_values( array_map( 'sanitize_file_name', $filenames ) ),
			),
			'',
			30
		);
	}
}

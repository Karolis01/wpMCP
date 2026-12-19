<?php
/**
 * Minimal MCP server (Streamable HTTP transport, JSON responses) on a WP REST route.
 * Auth is plain WordPress: Application Passwords over HTTP Basic auth, or a
 * nonce-verified cookie. HTTPS is required except an explicit
 * development-only loopback mode; see Kapp_MCP_Auth::transport().
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

class Kapp_MCP_Server {

	const NS = 'kapp-mcp/v1';

	const PROTOCOL_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );

	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => array( __CLASS__, 'can_access' ),
				),
				array(
					// No server-to-client stream: the spec allows 405 here.
					'methods'             => 'GET, DELETE',
					'callback'            => function () {
						return new WP_REST_Response( array( 'message' => 'Use POST.' ), 405 );
					},
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	public static function endpoint_url() {
		return rest_url( self::NS . '/mcp' );
	}

	/**
	 * Insecure transport gets 403 insecure_transport first. Then
	 * only the designated agent user (v0.2 C-1) reaches the endpoint: anonymous
	 * requests get 401; other authenticated users, administrators included, get
	 * 403; with no agent user designated, everyone gets 403.
	 *
	 * @param WP_REST_Request|null $request Evaluated request.
	 */
	public static function can_access( $request = null ) {
		return Kapp_MCP_Auth::can_access( $request );
	}

	/** Protocol versions that allow JSON-RPC batches (only 2025-03-26 defined them). */
	const BATCH_VERSIONS = array( '2025-03-26' );

	/** Maximum messages in one allowed batch. */
	const MAX_BATCH = 20;

	public static function handle( WP_REST_Request $request ) {
		// Handler entry repeats the shared transport+identity check before any body access.
		$allowed = Kapp_MCP_Auth::can_access( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		// v0.2 S2: no unfiltered_html/unfiltered_upload for the rest of this request.
		Kapp_MCP_Guard::enter_request();

		$raw  = (string) $request->get_body();
		$body = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return self::respond( self::error( null, -32700, 'Parse error' ) );
		}

		if ( ! is_object( $body ) && ! is_array( $body ) ) {
			return self::respond( self::error( null, -32600, 'Invalid Request' ) );
		}

		// Inspect envelope types before preserving the legacy nested representation.
		$legacy   = json_decode( $raw, true );
		$is_batch = is_array( $body );
		if ( $is_batch ) {
			$version = method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'mcp-protocol-version' ) : '';
			if ( ! $body || ! in_array( $version, self::BATCH_VERSIONS, true ) || count( $body ) > self::MAX_BATCH ) {
				return self::respond( self::error( null, -32600, 'Invalid Request: batches are not supported for this protocol version or exceed the size limit.' ) );
			}
		}
		$messages = $is_batch ? $body : array( $body );
		$mapped   = $is_batch ? $legacy : array( $legacy );

		$out = array();
		foreach ( $messages as $index => $message ) {
			$response = self::inspect_envelope( $message, $mapped[ $index ] );
			if ( null !== $response ) {
				$out[] = $response;
			}
		}

		if ( ! $out ) {
			return new WP_REST_Response( null, 202 ); // Only notifications/responses were sent.
		}
		return self::respond( $is_batch ? $out : $out[0] );
	}

	/**
	 * Validate typed request fields while retaining legacy response suppression.
	 * Nested values are deliberately still mapped by associative json_decode.
	 *
	 * @param mixed $message Typed JSON message.
	 * @param mixed $mapped  Legacy associative message.
	 * @return array|null Response, or null for no response.
	 */
	private static function inspect_envelope( $message, $mapped ) {
		if ( ! is_object( $message ) || ( array() !== $mapped && Kapp_MCP_Schema::is_list( $mapped ) ) ) {
			return self::error( null, -32600, 'Invalid Request' );
		}
		if ( ! property_exists( $message, 'id' ) ) {
			return null;
		}
		$id = $message->id;
		if ( ! is_string( $id ) && ! is_int( $id ) ) {
			return self::error( null, -32600, 'Invalid Request' );
		}
		$method = isset( $message->method ) && is_string( $message->method ) ? $message->method : '';
		if ( '' !== $method ) {
			if ( ! isset( $message->jsonrpc ) || '2.0' !== $message->jsonrpc || property_exists( $message, 'result' ) || property_exists( $message, 'error' ) ) {
				return self::error( $id, -32600, 'Invalid Request' );
			}
			if ( property_exists( $message, 'params' ) && ! is_object( $message->params ) ) {
				return self::error( $id, -32602, 'Invalid params' );
			}
		}
		return self::dispatch( $mapped );
	}

	/**
	 * A message without "id" is a notification: it is never dispatched, so it can
	 * never run a tool or write, known method or not. Requests need
	 * a string or integer id.
	 *
	 * @param array $msg Decoded message.
	 * @return array|null Response, or null for no response.
	 */
	private static function dispatch( array $msg ) {
		if ( ! array_key_exists( 'id', $msg ) ) {
			return null;
		}
		$id = $msg['id'];
		if ( ! is_string( $id ) && ! is_int( $id ) ) {
			return self::error( null, -32600, 'Invalid Request' );
		}
		$method = isset( $msg['method'] ) && is_string( $msg['method'] ) ? $msg['method'] : '';
		if ( isset( $msg['params'] ) && ! is_array( $msg['params'] ) ) {
			return self::error( $id, -32602, 'Invalid params' );
		}
		$params = isset( $msg['params'] ) ? $msg['params'] : array();

		if ( '' === $method ) {
			// A JSON-RPC response from the client (we never send requests), or junk.
			return ! isset( $msg['result'] ) && ! isset( $msg['error'] ) ? self::error( $id, -32600, 'Invalid Request' ) : null;
		}

		switch ( $method ) {
			case 'initialize':
				$requested = isset( $params['protocolVersion'] ) ? $params['protocolVersion'] : '';
				$result    = array(
					'protocolVersion' => in_array( $requested, self::PROTOCOL_VERSIONS, true ) ? $requested : self::PROTOCOL_VERSIONS[0],
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array(
						'name'    => 'kapp-mcp',
						'title'   => 'Guarded MCP (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
						'version' => KAPP_MCP_VERSION,
					),
					'instructions'    => Kapp_MCP_Tools::instructions(),
				);
				break;

			case 'ping':
				$result = new stdClass();
				break;

			case 'tools/list':
				$result = array( 'tools' => Kapp_MCP_Tools::list_for_mcp() );
				break;

			case 'tools/call':
				if ( ! isset( $params['name'] ) || ! is_string( $params['name'] ) ) {
					return self::error( $id, -32602, 'Invalid params: name' );
				}
				$args = array_key_exists( 'arguments', $params ) ? $params['arguments'] : array();
				if ( null === $args ) {
					$args = array();
				}
				if ( ! is_array( $args ) || ( array() !== $args && Kapp_MCP_Schema::is_list( $args ) ) ) {
					return self::error( $id, -32602, 'Invalid params: arguments must be an object' );
				}
				$result = Kapp_MCP_Tools::call( $params['name'], $args );
				if ( null === $result ) {
					return self::error( $id, -32602, 'Unknown tool' );
				}
				break;

			default:
				return self::error( $id, -32601, 'Method not found' );
		}

		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	private static function error( $id, $code, $message ) {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array( 'code' => $code, 'message' => $message ),
		);
	}

	private static function respond( $data ) {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Content-Type', 'application/json; charset=utf-8' );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}

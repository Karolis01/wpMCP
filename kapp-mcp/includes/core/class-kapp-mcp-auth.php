<?php
/**
 * Request-local core authentication evidence plus the server-derived
 * transport decision. No grant authority.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * @package Kapp_MCP
 */

defined( 'ABSPATH' ) || exit;

/** Observes trusted core hooks without credential retention. */
class Kapp_MCP_Auth {
	/**
	 * Request-local instance state.
	 *
	 * @var mixed
	 */
	private static $instance;
	/**
	 * Request-local application state.
	 *
	 * @var mixed
	 */
	private $application;
	/**
	 * Request-local cookie state.
	 *
	 * @var mixed
	 */
	private $cookie;
	/**
	 * Request-local invalid state.
	 *
	 * @var mixed
	 */
	private $invalid = false;
	/**
	 * Request-local cookie pending state.
	 *
	 * @var mixed
	 */
	private $cookie_pending = false;
	/**
	 * Request-local cookie success state.
	 *
	 * @var mixed
	 */
	private $cookie_success = false;
	/**
	 * Request-local outcome state.
	 *
	 * @var mixed
	 */
	private $outcome;
	/**
	 * Request-local error state.
	 *
	 * @var mixed
	 */
	private $error;
	/**
	 * Request-local principal state.
	 *
	 * @var mixed
	 */
	private $principal;

	/** Register only; never resolve the current user while loading plugins. */
	public static function register() {
		if ( self::$instance ) {
			return;
		}
		self::$instance = new self();
		add_action( 'application_password_did_authenticate', array( self::$instance, 'application_success' ), 10, 2 );
		add_action( 'auth_cookie_valid', array( self::$instance, 'cookie_success' ), 10, 2 );
		add_action( 'wp_authenticate_application_password_errors', array( self::$instance, 'confine_agent_password' ), 10, 2 );
		add_filter( 'rest_authentication_errors', array( self::$instance, 'resolve_rest_principal' ), 89 );
		add_filter( 'rest_authentication_errors', array( self::$instance, 'before_cookie' ), 99 );
		add_filter( 'rest_authentication_errors', array( self::$instance, 'after_cookie' ), 101 );
		add_filter( 'rest_authentication_errors', array( self::$instance, 'completed' ), PHP_INT_MAX );
		add_filter( 'rest_dispatch_request', array( self::$instance, 'before_callback' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Complete core's lazy lookup before its priority-90 authentication check.
	 *
	 * Scope hints control timing only; core evidence and all boundary checks
	 * remain required. Never resolve while plugins load or on unrelated routes.
	 *
	 * @param mixed $result Existing authentication result.
	 * @return mixed Original result, unchanged for core and other authenticators.
	 */
	public function resolve_rest_principal( $result ) {
		if ( null !== $result || ! defined( 'REST_REQUEST' ) || true !== REST_REQUEST || ! did_action( 'wp_loaded' ) || doing_action( 'wp_loaded' ) ) {
			return $result;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || ! is_string( $_SERVER['REQUEST_METHOD'] ) ) {
			return $result;
		}
		$method = filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\APOST\z/i' ) ) );
		if ( false === $method ) {
			return $result;
		}
		global $wp;
		if ( ! $wp instanceof WP || ! is_array( $wp->query_vars ) || ! isset( $wp->query_vars['rest_route'] ) || ! is_string( $wp->query_vars['rest_route'] ) || ! class_exists( 'Kapp_MCP_Server', false ) ) {
			return $result;
		}
		$route = strtolower( untrailingslashit( $wp->query_vars['rest_route'] ) );
		if ( '/' . Kapp_MCP_Server::NS . '/mcp' !== $route || is_wp_error( self::transport() ) ) {
			return $result;
		}
		wp_get_current_user();
		return $result;
	}

	/**
	 * Confinement (v0.2 C-1): an Application Password of the designated agent user
	 * authenticates ONLY on POST /kapp-mcp/v1/mcp. On every other REST route and
	 * on XML-RPC core refuses it at authentication time (REST: 401). Cookie
	 * sessions of that user and other users' Application Passwords are untouched.
	 *
	 * @param mixed $error Core's collector for this authentication attempt.
	 * @param mixed $user  The user whose Application Password matched.
	 */
	public function confine_agent_password( $error, $user ) {
		if ( ! $error instanceof WP_Error || ! $user instanceof WP_User ) {
			return;
		}
		$agent = self::agent_user_id();
		if ( $agent < 1 || (int) $user->ID !== $agent || self::is_mcp_route_request() ) {
			return;
		}
		$error->add(
			'kapp_mcp_agent_password_confined',
			'This Application Password belongs to the Guarded MCP agent user and works only on the Guarded MCP endpoint.',
			array( 'status' => 401 )
		);
	}

	/**
	 * Whether this request is exactly POST to the Guarded MCP REST route (pretty
	 * /wp-json/ or ?rest_route= form; core resolves both into the rest_route query
	 * var). Not REST, XML-RPC, another route, another HTTP method or an
	 * unparsed request: false. A method override (?_method=) cannot leave the
	 * route: it only selects KAPP's own GET/DELETE handler, which answers 405.
	 *
	 * @return bool
	 */
	public static function is_mcp_route_request() {
		if ( ! defined( 'REST_REQUEST' ) || true !== REST_REQUEST || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || ! is_string( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return false;
		}
		global $wp;
		if ( ! $wp instanceof WP || ! is_array( $wp->query_vars ) || ! isset( $wp->query_vars['rest_route'] ) || ! is_string( $wp->query_vars['rest_route'] ) || ! class_exists( 'Kapp_MCP_Server', false ) ) {
			return false;
		}
		// Core matches REST routes case-insensitively after untrailingslashit().
		return '/' . Kapp_MCP_Server::NS . '/mcp' === strtolower( untrailingslashit( $wp->query_vars['rest_route'] ) );
	}

	/**
	 * Keep only actor, blog and UUID, never the credential item.
	 *
	 * @param mixed $user Core user.
	 * @param mixed $item Core credential item; discarded.
	 */
	public function application_success( $user, $item ) {
		if ( ! $user instanceof WP_User || ! is_int( $user->ID ) || $user->ID < 1 || ! is_array( $item ) || ! isset( $item['uuid'] ) || ! is_string( $item['uuid'] ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $item['uuid'] ) ) {
			$this->invalid = true;
			return;
		}
		$this->capture(
			'application',
			array(
				'actor' => $user->ID,
				'blog'  => get_current_blog_id(),
				'uuid'  => strtolower( $item['uuid'] ),
			)
		);
	}

	/**
	 * Core validated the cookie; discard all cookie elements immediately.
	 *
	 * @param mixed $elements Core cookie fields; discarded.
	 * @param mixed $user Core user.
	 */
	public function cookie_success( $elements, $user ) {
		if ( ! $user instanceof WP_User || ! is_int( $user->ID ) || $user->ID < 1 || ! is_array( $elements ) || ! isset( $elements['scheme'] ) || ! in_array( $elements['scheme'], array( 'auth', 'secure_auth', 'logged_in' ), true ) ) {
			$this->invalid = true;
			return;
		}
		$this->capture(
			'cookie',
			array(
				'actor' => $user->ID,
				'blog'  => get_current_blog_id(),
			)
		);
	}

	/**
	 * Capture.
	 *
	 * @param string $kind Evidence kind.
	 * @param array  $value Bounded identity.
	 */
	private function capture( $kind, $value ) {
		if ( null !== $this->$kind && $value !== $this->$kind ) {
			$this->invalid = true;
		}
		$this->$kind = $value;
	}

	/**
	 * Sandwich core's priority-100 nonce check without changing its result.
	 *
	 * @param mixed $result REST outcome.
	 */
	public function before_cookie( $result ) {
		if ( is_wp_error( $result ) ) {
			$this->error = $result;
		}
		global $wp_rest_auth_cookie;
		$this->cookie_pending = empty( $result ) && true === $wp_rest_auth_cookie && null !== $this->cookie;
		$this->cookie_success = false;
		return $result;
	}

	/**
	 * After cookie.
	 *
	 * @param mixed $result REST outcome.
	 */
	public function after_cookie( $result ) {
		if ( is_wp_error( $result ) ) {
			$this->error = $result;
		}
		$this->cookie_success = $this->cookie_pending && true === $result && get_current_user_id() > 0;
		return $result;
	}

	/**
	 * Observe, never suppress errors from core or other authenticators.
	 *
	 * @param mixed $result REST outcome.
	 */
	public function completed( $result ) {
		if ( is_wp_error( $result ) ) {
			$this->error = $result;
		}
		$this->outcome   = $result;
		$this->principal = array(
			'actor' => get_current_user_id(),
			'blog'  => get_current_blog_id(),
		);
		return $result;
	}

	/**
	 * Rebuild identity on every use. Callers must not cache returned contexts.
	 *
	 * @param WP_REST_Request|null $request Evaluated request.
	 */
	public function identity( $request = null ) {
		if ( is_wp_error( $this->error ) ) {
			return $this->error;
		}
		$now = array(
			'actor' => get_current_user_id(),
			'blog'  => get_current_blog_id(),
		);
		if ( $this->invalid || true !== $this->outcome || $now !== $this->principal || $now['actor'] < 1 ) {
			return $this->denied();
		}
		if ( null !== $this->application ) {
			if ( null !== $this->cookie || $now['actor'] !== $this->application['actor'] || $now['blog'] !== $this->application['blog'] ) {
				return $this->denied();
			}
			return array_merge( array( 'kind' => 'application_password' ), $this->application );
		}
		if ( $this->cookie_success && $now === $this->cookie && $request instanceof WP_REST_Request ) {
			// Revalidate this request, including internal REST dispatch; no nonce retention.
			$nonce = $request->get_param( '_wpnonce' );
			if ( null === $nonce ) {
				$nonce = $request->get_header( 'X-WP-Nonce' );
			}
			if ( is_string( $nonce ) && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return array_merge( array( 'kind' => 'cookie' ), $now );
			}
		}
		return $this->denied();
	}

	/**
	 * Denied.
	 */
	private function denied() {
		return new WP_Error( 'kapp_mcp_unauthenticated', 'Verified authentication required.', array( 'status' => get_current_user_id() > 0 ? 403 : 401 ) );
	}

	/**
	 * Recheck immediately at KAPP callback dispatch, including principal drift.
	 *
	 * @param mixed           $result Existing dispatch result.
	 * @param WP_REST_Request $request Evaluated request.
	 * @param string          $route Matched route.
	 * @param array           $handler Registered handler.
	 */
	public function before_callback( $result, $request, $route, $handler ) {
		if ( ! isset( $handler['callback'] ) || array( 'Kapp_MCP_Server', 'handle' ) !== $handler['callback'] || is_wp_error( $result ) ) {
			return $result;
		}
		$allowed = self::can_access( $request );
		return is_wp_error( $allowed ) ? $allowed : $result;
	}

	/**
	 * Shared permission boundary; UUIDs and contexts never enter REST output.
	 *
	 * @param WP_REST_Request|null $request Evaluated request.
	 */
	public static function can_access( $request = null ) {
		// A2 ordering: transport first, before any identity, capability or body use.
		$transport = self::transport();
		if ( is_wp_error( $transport ) ) {
			return $transport;
		}
		if ( ! self::$instance ) {
			return new WP_Error( 'kapp_mcp_unauthenticated', 'Verified authentication required.', array( 'status' => 401 ) );
		}
		$identity = self::$instance->identity( $request );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		// v0.2 C-1: ONLY the agent user chosen on Settings → Guarded MCP; administrators
		// have no implicit access. No agent user designated: every request is refused.
		$agent = self::agent_user_id();
		if ( $agent < 1 ) {
			return new WP_Error( 'kapp_mcp_no_agent_user', 'Guarded MCP has no agent user. A site administrator must designate one under Settings → Guarded MCP before any client can connect.', array( 'status' => 403 ) );
		}
		if ( get_current_user_id() !== $agent || ! current_user_can( 'read' ) ) {
			return new WP_Error( 'kapp_mcp_forbidden', 'This user is not allowed to use Guarded MCP. Only the agent user designated under Settings → Guarded MCP can connect.', array( 'status' => 403 ) );
		}
		// Capability filters may themselves change the actor or blog.
		return is_wp_error( self::$instance->identity( $request ) ) ? self::$instance->denied() : true;
	}

	/**
	 * The designated agent user ID (option kapp_mcp_agent_user), 0 when none.
	 *
	 * @return int
	 */
	public static function agent_user_id() {
		$agent = get_option( 'kapp_mcp_agent_user', 0 );
		return is_numeric( $agent ) && (int) $agent > 0 ? (int) $agent : 0;
	}

	/**
	 * Request identity for the audit log only: kind, and for Application
	 * Passwords the UUID and display name. Never the secret; never REST output.
	 *
	 * @return array
	 */
	public static function audit_identity() {
		if ( ! self::$instance ) {
			return array();
		}
		$app = self::$instance->application;
		if ( is_array( $app ) && isset( $app['uuid'], $app['actor'] ) && get_current_user_id() === $app['actor'] ) {
			$name = '';
			if ( class_exists( 'WP_Application_Passwords' ) && method_exists( 'WP_Application_Passwords', 'get_user_application_password' ) ) {
				$item = WP_Application_Passwords::get_user_application_password( $app['actor'], $app['uuid'] );
				$name = is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) ? substr( $item['name'], 0, 100 ) : '';
			}
			return array(
				'kind' => 'application_password',
				'uuid' => $app['uuid'],
				'name' => $name,
			);
		}
		return array( 'kind' => null !== self::$instance->cookie ? 'cookie' : '' );
	}

	/**
	 * The single KAPP transport decision, re-derived from server state at every
	 * enforcement point and never cached. Forwarding headers, Host and private
	 * address ranges are never consulted.
	 *
	 * @return array|WP_Error Transport mode, or the stable insecure_transport refusal.
	 */
	public static function transport() {
		if ( true === is_ssl() ) {
			return array( 'mode' => 'https' );
		}
		if ( self::explicit_local() ) {
			return array( 'mode' => 'local' );
		}
		return new WP_Error(
			'forbidden',
			'HTTPS required.',
			array(
				'status' => 403,
				'reason' => 'insecure_transport',
			)
		);
	}

	/**
	 * Development-only plain HTTP: wp-config opt-in AND local/development
	 * environment AND a loopback socket peer. All three are required.
	 */
	private static function explicit_local() {
		if ( ! defined( 'KAPP_MCP_ALLOW_INSECURE_LOCAL' ) || true !== constant( 'KAPP_MCP_ALLOW_INSECURE_LOCAL' ) ) {
			return false;
		}
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return false;
		}
		// The web server's connection peer; never a client-supplied header.
		$peer = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) : false;
		return self::is_loopback( $peer );
	}

	/**
	 * Exactly 127.0.0.0/8 or ::1. Mapped, zoned or malformed forms are not loopback.
	 *
	 * @param mixed $peer Connection peer address.
	 */
	public static function is_loopback( $peer ) {
		if ( ! is_string( $peer ) ) {
			return false;
		}
		if ( false !== filter_var( $peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return 0 === strpos( $peer, '127.' );
		}
		return false !== filter_var( $peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) && inet_pton( '::1' ) === inet_pton( $peer );
	}
}

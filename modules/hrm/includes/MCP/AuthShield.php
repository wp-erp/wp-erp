<?php
/**
 * WP-ERP HR — keeps other plugins' bearer-token checks off the MCP endpoint.
 */

namespace WeDevs\ERP\HRM\MCP;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps other plugins' bearer-token checks away from the MCP endpoint.
 *
 * A bearer token says nothing about who issued it, so every plugin that
 * accepts one tends to claim all of them. JWT authentication plugins are the
 * common case: they read the Authorization header on every REST request,
 * fail to parse our token as a JWT, and answer 403 before the route is ever
 * dispatched.
 *
 * The transport authenticates every call itself, so nothing is lost by
 * setting such a verdict aside. It is only done for a token carrying our own
 * prefix, on our own route — an error raised for any other reason is left
 * exactly as it was.
 */
class AuthShield {

	/**
	 * Late enough to run after the plugins whose verdict is being set aside.
	 */
	const PRIORITY = 999;

	/**
	 * Errors already set aside for the MCP request being served.
	 *
	 * @var WP_Error[]
	 */
	private $set_aside = [];

	/**
	 * Whether the token on this request verified, keyed by the token.
	 *
	 * @var array<string, bool>
	 */
	private $verified = [];

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_authentication_errors', [ $this, 'authentication_errors' ], self::PRIORITY );
		add_filter( 'rest_pre_dispatch', [ $this, 'pre_dispatch' ], self::PRIORITY, 3 );
	}

	/**
	 * Set aside an authentication failure raised against one of our tokens.
	 *
	 * @param mixed $result Null, true, or the error another plugin raised.
	 *
	 * @return mixed
	 */
	public function authentication_errors( $result ) {
		if ( ! $result instanceof WP_Error ) {
			return $result;
		}

		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

		if ( ! $this->is_ours( $route, $this->header_from_server() ) ) {
			return $result;
		}

		$this->set_aside[] = $result;

		return null;
	}

	/**
	 * Set aside a short-circuit raised against one of our tokens.
	 *
	 * @param mixed           $result  Null, or whatever an earlier filter answered with.
	 * @param mixed           $server  The REST server, unused.
	 * @param WP_REST_Request $request The request.
	 *
	 * @return mixed
	 */
	public function pre_dispatch( $result, $server, $request ) {
		if ( ! $result instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		if ( $this->is_ours( (string) $request->get_route(), (string) $request->get_header( 'authorization' ) ) ) {
			$this->set_aside[] = $result;

			return null;
		}

		/*
		 * A tool call is answered by dispatching the REST route behind it, and
		 * the plugin that rejected our token answers that inner request with
		 * the very same verdict, because it reached it from the Authorization
		 * header of the outer one. It is the same error, so it is set aside
		 * again. Anything the inner route raises on its own account differs
		 * from what was recorded and is left alone.
		 */
		return $this->was_set_aside( $result ) ? null : $result;
	}

	/**
	 * Whether an error repeats one already set aside for this MCP request.
	 *
	 * @param WP_Error $error The error raised against an inner request.
	 *
	 * @return bool
	 */
	private function was_set_aside( WP_Error $error ): bool {
		foreach ( $this->set_aside as $known ) {
			if ( $known === $error ) {
				return true;
			}

			if ( $known->get_error_code() === $error->get_error_code() && $known->get_error_message() === $error->get_error_message() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a request is for our endpoint and carries one of our tokens.
	 *
	 * @param string $route  The REST route requested.
	 * @param string $header The Authorization header.
	 *
	 * @return bool
	 */
	private function is_ours( string $route, string $header ): bool {
		if ( '/' . Settings::REST_NAMESPACE . Settings::REST_ROUTE !== untrailingslashit( $route ) ) {
			return false;
		}

		if ( ! preg_match( '/^Bearer\s+(' . preg_quote( TokenManager::PREFIX, '/' ) . '\S+)$/i', trim( $header ), $matches ) ) {
			return false;
		}

		// Looking like one of our tokens is not enough. Another plugin's
		// refusal is only set aside for a token that really is ours and still
		// works; a made-up string with the right prefix gets no such favour.
		if ( ! array_key_exists( $matches[1], $this->verified ) ) {
			$this->verified = [ $matches[1] => null !== ( new TokenManager() )->verify( $matches[1] ) ];
		}

		return $this->verified[ $matches[1] ];
	}

	/**
	 * Read the Authorization header before a request object exists.
	 *
	 * @return string
	 */
	private function header_from_server(): string {
		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		return '';
	}
}

<?php
use WeDevs\ERP\HRM\MCP\Access;
use WeDevs\ERP\HRM\MCP\AuthShield;
use WeDevs\ERP\HRM\MCP\OAuth;
use WeDevs\ERP\HRM\MCP\Settings;
use WeDevs\ERP\HRM\MCP\TokenManager;

/**
 * An AI app connecting to the HR data: registering, signing in, keeping
 * its token alive, and losing it when it should.
 */
class McpOAuthTest extends ErpTestCase {

	const ROUTE = '/erp/v2/hrm/mcp';

	/**
	 * @var TokenManager
	 */
	private $tokens;

	/**
	 * @var string[]
	 */
	private $redirects = [];

	public function set_up() {
		parent::set_up();

		Settings::update( [ 'enabled' => true ] );

		$this->tokens    = new TokenManager();
		$this->redirects = [];

		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirects[] = $location;

				return false;
			}
		);
	}

	public function tear_down() {
		$_REQUEST = [];
		$_POST    = [];
		unset( $_SERVER['HTTP_AUTHORIZATION'] );

		parent::tear_down();
	}

	/**
	 * Send a raw JSON body, as an app would.
	 */
	private function post_json( $route, $body, array $headers = [] ) {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'content-type', 'application/json' );

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		$request->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	private function register_app( array $uris = [ 'https://app.example.org/callback' ], $name = 'Desk assistant' ) {
		return $this->post_json(
			self::ROUTE . '/oauth/register',
			[
				'client_name'   => $name,
				'redirect_uris' => $uris,
			]
		);
	}

	private function client_id() {
		$reply = $this->register_app();

		$this->assertSame( 201, $reply->get_status(), wp_json_encode( $reply->get_data() ) );

		return $reply->get_data()['client_id'];
	}

	/**
	 * Park an approved sign-in the way the consent screen does.
	 */
	private function approved_code( $client_id, $user_id, $verifier, $scope = 'full' ) {
		$code = bin2hex( random_bytes( 32 ) );
		$key  = new ReflectionMethod( OAuth::class, 'code_key' );
		$key->setAccessible( true );

		set_transient(
			$key->invoke( null, $code ),
			[
				'client_id'      => $client_id,
				'client_name'    => 'Desk assistant',
				'user_id'        => $user_id,
				'redirect_uri'   => 'https://app.example.org/callback',
				'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'scope'          => $scope,
			],
			OAuth::CODE_TTL
		);

		return $code;
	}

	private function exchange( $client_id, $code, $verifier, $redirect = 'https://app.example.org/callback' ) {
		return $this->rest(
			'POST',
			self::ROUTE . '/oauth/token',
			[
				'grant_type'    => 'authorization_code',
				'client_id'     => $client_id,
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => $redirect,
			]
		);
	}

	private function authorize( array $query ) {
		$_REQUEST = $query;
		$message  = null;

		try {
			( new OAuth( $this->tokens ) )->handle_authorize();
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		}

		return $message;
	}

	private function call( $token, $message ) {
		return $this->post_json( self::ROUTE, $message, $token ? [ 'authorization' => 'Bearer ' . $token ] : [] );
	}

	private function grant_row( $id ) {
		global $wpdb;

		$table = TokenManager::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
	}

	public function test_app_registers_with_an_https_return_address() {
		$reply = $this->register_app( [ 'https://app.example.org/callback', 'http://127.0.0.1:7777/cb', 'cursor://auth/done' ] );
		$data  = $reply->get_data();

		$this->assertSame( 201, $reply->get_status() );
		$this->assertStringStartsWith( OAuth::CLIENT_PREFIX, $data['client_id'] );
		$this->assertSame( 'none', $data['token_endpoint_auth_method'] );
		$this->assertCount( 3, $data['redirect_uris'] );
	}

	public function test_app_cannot_register_a_return_address_that_runs_or_dials_something() {
		$refused = [
			'javascript:alert(document.domain)',
			'data:text/html,<script>1</script>',
			'file:///etc/passwd',
			'mailto:someone@example.org',
			'tel:+15550100',
			'ms-settings:privacy',
			'intent://scan/#Intent;end',
			'ftp://files.example.org/x',
			'http://evil.example.org/callback',
			'https://app.example.org/callback#fragment',
			'https:///no-host',
			'https://app.example.org/' . str_repeat( 'a', 1100 ),
		];

		foreach ( $refused as $uri ) {
			$reply = $this->register_app( [ $uri ] );

			$this->assertSame( 400, $reply->get_status(), $uri );
			$this->assertSame( 'invalid_redirect_uri', $reply->get_data()['error'], $uri );
		}

		$mixed = $this->register_app( [ 'https://app.example.org/callback', 'javascript:alert(1)' ] );

		$this->assertSame( 400, $mixed->get_status() );
	}

	public function test_oversized_registration_is_refused() {
		$reply = $this->post_json(
			self::ROUTE . '/oauth/register',
			[
				'client_name'   => str_repeat( 'x', OAuth::MAX_REGISTRATION_BYTES ),
				'redirect_uris' => [ 'https://app.example.org/callback' ],
			]
		);

		$this->assertSame( 400, $reply->get_status() );
		$this->assertSame( 'invalid_client_metadata', $reply->get_data()['error'] );
	}

	public function test_one_address_cannot_register_apps_without_end() {
		for ( $i = 0; $i < OAuth::REGISTRATIONS_PER_HOUR; $i++ ) {
			$this->assertSame( 201, $this->register_app()->get_status(), 'registration ' . $i );
		}

		$reply = $this->register_app();

		$this->assertSame( 429, $reply->get_status() );
		$this->assertSame( 'too_many_requests', $reply->get_data()['error'] );
	}

	public function test_never_used_registrations_are_capped() {
		global $wpdb;

		$table = OAuth::table();
		$rows  = [];

		for ( $i = 0; $i < OAuth::MAX_UNUSED_CLIENTS; $i++ ) {
			$rows[] = $wpdb->prepare(
				'(%s, %s, %s, %s)',
				OAuth::CLIENT_PREFIX . sprintf( 'old%05d', $i ),
				'Stale app',
				'["https://stale.example.org/cb"]',
				gmdate( 'Y-m-d H:i:s', time() - 3600 + $i )
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$table} (client_id, name, redirect_uris, created_at) VALUES " . implode( ',', $rows ) );

		$new = $this->client_id();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( OAuth::MAX_UNUSED_CLIENTS, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE client_id = %s", OAuth::CLIENT_PREFIX . 'old00000' ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE client_id = %s", $new ) ) );
		// phpcs:enable
	}

	public function test_sign_in_for_an_unknown_app_stops_on_this_site() {
		$message = $this->authorize(
			[
				'response_type'         => 'code',
				'client_id'             => OAuth::CLIENT_PREFIX . 'neverregistered',
				'redirect_uri'          => 'https://evil.example.org/collect',
				'code_challenge'        => 'abc',
				'code_challenge_method' => 'S256',
				'state'                 => 'xyz',
			]
		);

		$this->assertNotNull( $message, 'the request was not stopped' );
		$this->assertStringContainsString( 'not registered', $message );
		$this->assertSame( [], $this->redirects );
	}

	public function test_sign_in_with_a_return_address_the_app_never_registered_stops_on_this_site() {
		$message = $this->authorize(
			[
				'response_type'         => 'code',
				'client_id'             => $this->client_id(),
				'redirect_uri'          => 'https://evil.example.org/collect',
				'code_challenge'        => 'abc',
				'code_challenge_method' => 'S256',
			]
		);

		$this->assertNotNull( $message );
		$this->assertSame( [], $this->redirects );
	}

	public function test_malformed_sign_in_is_not_bounced_to_the_app() {
		wp_set_current_user( 0 );

		$base = [
			'client_id'    => $this->client_id(),
			'redirect_uri' => 'https://app.example.org/callback',
			'state'        => 'xyz',
		];

		$wrong_type = $this->authorize(
			array_merge(
				$base,
				[
					'response_type'         => 'token',
					'code_challenge'        => 'abc',
					'code_challenge_method' => 'S256',
				]
			)
		);
		$no_pkce    = $this->authorize( array_merge( $base, [ 'response_type' => 'code' ] ) );
		$plain_pkce = $this->authorize(
			array_merge(
				$base,
				[
					'response_type'         => 'code',
					'code_challenge'        => 'abc',
					'code_challenge_method' => 'plain',
				]
			)
		);

		$this->assertStringContainsString( 'response type', (string) $wrong_type );
		$this->assertStringContainsString( 'PKCE', (string) $no_pkce );
		$this->assertStringContainsString( 'PKCE', (string) $plain_pkce );
		$this->assertSame( [], $this->redirects );
	}

	public function test_approved_code_buys_a_token_exactly_once() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$code   = $this->approved_code( $client, $user, 'the-verifier' );

		$first = $this->exchange( $client, $code, 'the-verifier' );
		$data  = $first->get_data();

		$this->assertSame( 200, $first->get_status(), wp_json_encode( $data ) );
		$this->assertStringStartsWith( TokenManager::PREFIX, $data['access_token'] );
		$this->assertStringStartsWith( TokenManager::REFRESH_PREFIX, $data['refresh_token'] );
		$this->assertSame( $user, (int) $this->tokens->verify( $data['access_token'] )->user_id );

		$second = $this->exchange( $client, $code, 'the-verifier' );

		$this->assertSame( 400, $second->get_status() );
		$this->assertSame( 'invalid_grant', $second->get_data()['error'] );
	}

	public function test_a_wrong_proof_key_burns_the_code() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$code   = $this->approved_code( $client, $user, 'the-verifier' );

		$guess = $this->exchange( $client, $code, 'a-guess' );
		$retry = $this->exchange( $client, $code, 'the-verifier' );

		$this->assertSame( 400, $guess->get_status() );
		$this->assertSame( 400, $retry->get_status() );
		$this->assertSame( [], $this->tokens->all( $user ) );
	}

	public function test_code_is_tied_to_the_app_and_return_address_it_was_issued_for() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$other  = $this->client_id();

		$stolen  = $this->exchange( $other, $this->approved_code( $client, $user, 'v' ), 'v' );
		$moved   = $this->exchange( $client, $this->approved_code( $client, $user, 'v' ), 'v', 'https://evil.example.org/collect' );
		$unknown = $this->exchange( OAuth::CLIENT_PREFIX . 'nobody', $this->approved_code( $client, $user, 'v' ), 'v' );

		$this->assertSame( 400, $stolen->get_status() );
		$this->assertSame( 400, $moved->get_status() );
		$this->assertSame( 401, $unknown->get_status() );
		$this->assertSame( [], $this->tokens->all( $user ) );
	}

	public function test_someone_without_mcp_access_gets_no_token_even_with_a_code() {
		$employee = $this->make_user( [ 'employee' ] );
		$client   = $this->client_id();

		$reply = $this->exchange( $client, $this->approved_code( $client, $employee, 'v' ), 'v' );

		$this->assertSame( 400, $reply->get_status() );
		$this->assertSame( 'access_denied', $reply->get_data()['error'] );
	}

	public function test_refresh_token_rotates_and_the_old_access_token_stops_working() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$grant  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );

		$reply = $this->rest(
			'POST',
			self::ROUTE . '/oauth/token',
			[
				'grant_type'    => 'refresh_token',
				'client_id'     => $client,
				'refresh_token' => $grant['refresh_token'],
			]
		);
		$data  = $reply->get_data();

		$this->assertSame( 200, $reply->get_status(), wp_json_encode( $data ) );
		$this->assertNotSame( $grant['token'], $data['access_token'] );
		$this->assertNotSame( $grant['refresh_token'], $data['refresh_token'] );
		$this->assertNull( $this->tokens->verify( $grant['token'] ) );
		$this->assertNotNull( $this->tokens->verify( $data['access_token'] ) );
	}

	public function test_replaying_a_spent_refresh_token_kills_the_whole_grant() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$grant  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );
		$fresh  = $this->tokens->refresh( $grant['refresh_token'], $client );

		$this->assertNotNull( $this->tokens->verify( $fresh['token'] ) );

		// A thief, or the app, presents the token that was already used.
		$this->assertNull( $this->tokens->refresh( $grant['refresh_token'], $client ) );

		$this->assertNull( $this->tokens->verify( $fresh['token'] ) );
		$this->assertNull( $this->tokens->refresh( $fresh['refresh_token'], $client ) );
		$this->assertNotEmpty( $this->grant_row( $grant['id'] )->revoked_at );
	}

	public function test_refresh_token_belongs_to_the_app_it_was_issued_to() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$other  = $this->client_id();
		$grant  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );

		$this->assertNull( $this->tokens->refresh( $grant['refresh_token'], $other ) );
		$this->assertNotNull( $this->tokens->verify( $grant['token'] ) );
	}

	public function test_refresh_token_expires_after_sixty_days() {
		global $wpdb;

		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$grant  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );

		$expires = strtotime( $this->grant_row( $grant['id'] )->refresh_expires_at . ' UTC' );

		$this->assertEqualsWithDelta( time() + 60 * DAY_IN_SECONDS, $expires, 120 );

		$wpdb->update( TokenManager::table(), [ 'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ], [ 'id' => $grant['id'] ] );

		$this->assertNull( $this->tokens->refresh( $grant['refresh_token'], $client ) );
	}

	public function test_changing_the_password_signs_every_app_out() {
		$user  = $this->make_user( [ 'erp_hr_manager' ] );
		$grant = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $this->client_id() );

		wp_update_user(
			[
				'ID'          => $user,
				'description' => 'Moved to the Leeds office',
			]
		);

		$this->assertNotNull( $this->tokens->verify( $grant['token'] ), 'an ordinary profile edit signed the app out' );

		wp_update_user(
			[
				'ID'        => $user,
				'user_pass' => 'a-brand-new-passphrase-91',
			]
		);

		$this->assertNull( $this->tokens->verify( $grant['token'] ) );
		$this->assertNotEmpty( $this->grant_row( $grant['id'] )->revoked_at );
	}

	public function test_resetting_a_forgotten_password_signs_every_app_out() {
		$user  = $this->make_user( [ 'erp_hr_manager' ] );
		$other = $this->make_user( [ 'erp_hr_manager' ] );
		$mine  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $this->client_id() );
		$theirs = $this->tokens->create_grant( $other, 'Desk assistant', 'full', $this->client_id() );

		reset_password( get_userdata( $user ), 'another-new-passphrase-17' );

		$this->assertNull( $this->tokens->verify( $mine['token'] ) );
		$this->assertNotNull( $this->tokens->verify( $theirs['token'] ) );
	}

	public function test_personal_rule_stops_counting_once_the_person_loses_their_erp_role() {
		$user = $this->make_user( [ 'employee' ] );

		$this->assertFalse( Access::can_connect( $user ) );

		Settings::update(
			[
				'access' => [
					'users' => [
						$user => [
							'mode'   => 'custom',
							'groups' => array_fill_keys( array_keys( Access::groups() ), Access::LEVEL_READ ),
						],
					],
				],
			]
		);

		$this->assertTrue( Access::can_connect( $user ) );

		$grant = $this->tokens->create_grant( $user, 'Desk assistant', 'read', $this->client_id() );
		$this->assertNotNull( $this->tokens->verify( $grant['token'] ) );

		get_userdata( $user )->set_role( 'subscriber' );

		$this->assertFalse( Access::can_connect( $user ) );
		$this->assertNull( $this->tokens->verify( $grant['token'] ) );
	}

	public function test_endpoint_wants_a_valid_token() {
		$list = [
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'tools/list',
		];

		$this->assertSame( 401, $this->call( null, $list )->get_status() );
		$this->assertSame( 401, $this->call( TokenManager::PREFIX . str_repeat( 'a', 64 ), $list )->get_status() );

		$user  = $this->make_user( [ 'erp_hr_manager' ] );
		$grant = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $this->client_id() );
		$reply = $this->call( $grant['token'], $list );

		$this->assertSame( 200, $reply->get_status() );
		$this->assertNotEmpty( $reply->get_data()['result']['tools'] );

		$this->tokens->revoke( $grant['id'] );

		$this->assertSame( 401, $this->call( $grant['token'], $list )->get_status() );
	}

	public function test_read_only_token_is_offered_and_allowed_nothing_that_writes() {
		$user   = $this->make_user( [ 'administrator' ] );
		$client = $this->client_id();
		$full   = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );
		$read   = $this->tokens->create_grant( $user, 'Desk assistant', 'read', $client );

		$list = [
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'tools/list',
		];

		$full_tools = wp_list_pluck( $this->call( $full['token'], $list )->get_data()['result']['tools'], 'name' );
		$read_tools = wp_list_pluck( $this->call( $read['token'], $list )->get_data()['result']['tools'], 'name' );

		$this->assertContains( 'erp_hr_create_department', $full_tools );
		$this->assertContains( 'erp_hr_list_departments', $read_tools );
		$this->assertNotContains( 'erp_hr_create_department', $read_tools );
		$this->assertNotContains( 'erp_hr_delete_employee', $read_tools );

		$before = count( erp_hr_get_departments( [ 'number' => -1 ] ) );
		$reply  = $this->call(
			$read['token'],
			[
				'jsonrpc' => '2.0',
				'id'      => 2,
				'method'  => 'tools/call',
				'params'  => [
					'name'      => 'erp_hr_create_department',
					'arguments' => [ 'title' => 'Shadow department' ],
				],
			]
		);
		$data   = $reply->get_data();

		$this->assertTrue( isset( $data['error'] ) || ! empty( $data['result']['isError'] ), wp_json_encode( $data ) );
		$this->assertCount( $before, erp_hr_get_departments( [ 'number' => -1 ] ) );
	}

	public function test_batch_is_capped_at_twenty_five_messages() {
		$user  = $this->make_user( [ 'erp_hr_manager' ] );
		$grant = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $this->client_id() );

		$ping = function ( $count ) {
			$batch = [];

			for ( $i = 1; $i <= $count; $i++ ) {
				$batch[] = [
					'jsonrpc' => '2.0',
					'id'      => $i,
					'method'  => 'ping',
				];
			}

			return $batch;
		};

		$too_many = $this->call( $grant['token'], $ping( 26 ) );
		$allowed  = $this->call( $grant['token'], $ping( 25 ) );

		$this->assertSame( 400, $too_many->get_status() );
		$this->assertSame( -32600, $too_many->get_data()['error']['code'] );
		$this->assertSame( 200, $allowed->get_status() );
		$this->assertCount( 25, $allowed->get_data() );
	}

	public function test_plain_http_site_neither_issues_nor_accepts_tokens() {
		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$grant  = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $client );
		$code   = $this->approved_code( $client, $user, 'v' );

		add_filter( 'erp_hr_mcp_is_secure_enough', '__return_false' );

		$issue = $this->exchange( $client, $code, 'v' );
		$use   = $this->call(
			$grant['token'],
			[
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/list',
			]
		);

		remove_filter( 'erp_hr_mcp_is_secure_enough', '__return_false' );

		$this->assertSame( 400, $issue->get_status() );
		$this->assertSame( 'invalid_request', $issue->get_data()['error'] );
		$this->assertSame( 401, $use->get_status() );

		// The refused attempt must not have used the code up for nothing else to see.
		$this->assertSame( 200, $this->exchange( $client, $code, 'v' )->get_status() );
	}

	public function test_https_check_knows_a_local_site_from_a_public_one() {
		$home = function ( $url ) {
			return function () use ( $url ) {
				return $url;
			};
		};

		foreach (
			[
				'https://hr.example.com' => true,
				'http://localhost:8888'  => true,
				'http://acme.local'      => true,
				'http://hr.example.com'  => false,
				'http://203.0.113.9'     => false,
			] as $url => $expected
		) {
			$filter = $home( $url );

			add_filter( 'home_url', $filter );
			$this->assertSame( $expected, OAuth::is_secure_enough(), $url );
			remove_filter( 'home_url', $filter );
		}
	}

	public function test_another_plugins_auth_error_is_only_set_aside_for_a_token_that_checks_out() {
		$user  = $this->make_user( [ 'erp_hr_manager' ] );
		$grant = $this->tokens->create_grant( $user, 'Desk assistant', 'full', $this->client_id() );
		$error = new WP_Error( 'jwt_auth_bad_token', 'Not one of mine.' );

		$GLOBALS['wp']->query_vars['rest_route'] = self::ROUTE;

		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . TokenManager::PREFIX . str_repeat( 'f', 64 );
		$forged                        = ( new AuthShield() )->authentication_errors( $error );

		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $grant['token'];
		$genuine                       = ( new AuthShield() )->authentication_errors( $error );

		unset( $GLOBALS['wp']->query_vars['rest_route'] );

		$this->assertSame( $error, $forged );
		$this->assertNull( $genuine );
	}

	public function test_audit_log_does_not_keep_pay_or_secrets() {
		$log    = ( new ReflectionClass( \WeDevs\ERP\HRM\MCP\AuditLog::class ) )->newInstanceWithoutConstructor();
		$redact = new ReflectionMethod( $log, 'redact' );
		$redact->setAccessible( true );

		$kept = $redact->invoke(
			$log,
			[
				'user_id'  => 14,
				'pay_rate' => '5200',
				'work'     => [
					'department' => 3,
					'salary'     => '64000',
					'bank'       => [ 'account_number' => '12345678' ],
				],
				'password' => 'hunter2',
			]
		);

		$stored = wp_json_encode( $kept );

		$this->assertSame( 14, $kept['user_id'] );
		$this->assertSame( 3, $kept['work']['department'] );
		$this->assertStringNotContainsString( '5200', $stored );
		$this->assertStringNotContainsString( '64000', $stored );
		$this->assertStringNotContainsString( '12345678', $stored );
		$this->assertStringNotContainsString( 'hunter2', $stored );
	}

	public function test_old_revoked_and_expired_grants_are_pruned() {
		global $wpdb;

		$user   = $this->make_user( [ 'erp_hr_manager' ] );
		$client = $this->client_id();
		$old    = $this->tokens->create_grant( $user, 'Old revoked', 'full', $client );
		$stale  = $this->tokens->create_grant( $user, 'Long expired', 'full', $client );
		$recent = $this->tokens->create_grant( $user, 'Just revoked', 'full', $client );
		$live   = $this->tokens->create_grant( $user, 'In use', 'full', $client );
		$past   = gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS );

		$wpdb->update( TokenManager::table(), [ 'revoked_at' => $past ], [ 'id' => $old['id'] ] );
		$wpdb->update( TokenManager::table(), [ 'refresh_expires_at' => $past ], [ 'id' => $stale['id'] ] );
		$this->tokens->revoke( $recent['id'] );

		$this->tokens->prune();

		$this->assertNull( $this->grant_row( $old['id'] ) );
		$this->assertNull( $this->grant_row( $stale['id'] ) );
		$this->assertNotNull( $this->grant_row( $recent['id'] ) );
		$this->assertNotNull( $this->tokens->verify( $live['token'] ) );
	}
}

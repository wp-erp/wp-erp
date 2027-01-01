<?php
/**
 * Base class for the WP ERP integration tests.
 */
abstract class ErpTestCase extends WP_UnitTestCase {

	/**
	 * Mails WordPress was asked to send during the test.
	 *
	 * @var array[]
	 */
	protected $mails = [];

	public function set_up() {
		parent::set_up();

		$this->mails = [];

		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = $atts;

				return true;
			},
			10,
			2
		);
	}

	/**
	 * Create a WordPress user holding the given roles and return its id.
	 *
	 * @param string[] $roles First role is the primary one.
	 */
	protected function make_user( array $roles ) {
		$user_id = self::factory()->user->create( [ 'role' => array_shift( $roles ) ] );

		foreach ( $roles as $role ) {
			get_userdata( $user_id )->add_role( $role );
		}

		return $user_id;
	}

	/**
	 * Create an employee and return its user id.
	 *
	 * @param array $work Work fields to override.
	 */
	protected function make_employee( array $work = [] ) {
		$tag = strtolower( wp_generate_password( 8, false ) );

		$user_id = erp_hr_employee_create(
			[
				'user_email' => "emp_{$tag}@example.com",
				'personal'   => [
					'first_name' => 'Emp',
					'last_name'  => ucfirst( preg_replace( '/[^a-z]/', 'x', $tag ) ),
				],
				'work'       => array_merge(
					[
						'hiring_date' => '2024-01-01',
						'status'      => 'active',
						'type'        => 'permanent',
					],
					$work
				),
			]
		);

		$this->assertIsNumeric( $user_id, 'employee was created' );

		return (int) $user_id;
	}

	/**
	 * Create a CRM contact (or other people record) and return its id.
	 *
	 * @param array $args Fields to override; `contact_owner` sets the owner.
	 */
	protected function make_contact( array $args = [] ) {
		$tag = strtolower( preg_replace( '/[^a-z]/i', 'x', wp_generate_password( 8, false ) ) );

		$id = erp_insert_people(
			array_merge(
				[
					'type'       => 'contact',
					'first_name' => 'Contact',
					'last_name'  => ucfirst( $tag ),
					'email'      => "contact_{$tag}@example.com",
				],
				$args
			)
		);

		$this->assertIsNumeric( $id, 'people record was created' );

		return (int) $id;
	}

	/**
	 * Create a user with the given roles and make it the current user.
	 *
	 * @param string[] $roles First role is the primary one.
	 */
	protected function act_as_role( array $roles ) {
		$user_id = $this->make_user( $roles );

		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Whether an admin-ajax reply is a refusal.
	 *
	 * @param array|null $reply Decoded reply of ajax().
	 */
	protected function assertAjaxRefused( $reply, $message = '' ) {
		$this->assertIsArray( $reply, $message );
		$this->assertFalse( $reply['success'], $message );
	}

	protected function assertAjaxSucceeded( $reply, $message = '' ) {
		$this->assertIsArray( $reply, $message . ' ' . wp_json_encode( $reply ) );
		$this->assertTrue( $reply['success'], $message . ' ' . wp_json_encode( $reply ) );
	}

	/**
	 * Dispatch a REST request as the current user.
	 *
	 * @param string $method HTTP verb.
	 * @param string $route  Route, starting with a slash.
	 * @param array  $params Body or query parameters.
	 *
	 * @return WP_REST_Response
	 */
	protected function rest( $method, $route, array $params = [] ) {
		$request = new WP_REST_Request( $method, $route );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Call an admin-ajax action as the current user and return the decoded reply.
	 *
	 * @param string $action       AJAX action.
	 * @param array  $post         Posted fields.
	 * @param string $nonce_action Nonce action the handler verifies.
	 *
	 * @return array|null
	 */
	protected function ajax( $action, array $post = [], $nonce_action = 'wp-erp-hr-nonce' ) {
		$post['_wpnonce'] = wp_create_nonce( $nonce_action );
		$post['action']   = $action;

		$_POST    = $post;
		$_REQUEST = $post;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'ajax_die_handler' ] );

		ob_start();

		try {
			// A visitor's request arrives on the nopriv hook.
			do_action( ( is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . $action );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		} catch ( WPAjaxDieStopException $e ) {
			echo $e->getMessage(); // phpcs:ignore WordPress.Security.EscapeOutput
		}

		$output = ob_get_clean();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'ajax_die_handler' ] );

		$_POST    = [];
		$_REQUEST = [];

		return json_decode( $output, true );
	}

	public function ajax_die_handler() {
		return function ( $message ) {
			if ( is_scalar( $message ) && '' !== (string) $message ) {
				throw new WPAjaxDieStopException( (string) $message );
			}

			throw new WPAjaxDieContinueException( '' );
		};
	}
}

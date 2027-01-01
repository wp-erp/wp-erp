<?php
/**
 * HR: what an employee, a department lead and an HR manager can each do.
 */
class HrAccessTest extends ErpTestCase {

	private function hr_manager() {
		return $this->make_user( [ 'erp_hr_manager' ] );
	}

	private function add_review( $employee_id ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'erp_hr_employee_performance',
			[
				'employee_id'      => $employee_id,
				'type'             => 'comments',
				'performance_date' => '2026-06-01',
				'comments'         => 'Yearly review',
			]
		);

		return (int) $wpdb->insert_id;
	}

	private function review_exists( $id ) {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_hr_employee_performance WHERE id = %d", $id ) );
	}

	// ---- Live employee search ---------------------------------------------

	public function test_employee_live_search_returns_only_dropdown_fields() {
		$designation = erp_hr_create_designation( [ 'title' => 'Payroll Officer' ] );
		$colleague   = $this->make_employee(
			[
				'designation' => $designation,
				'pay_rate'    => '98765',
			]
		);
		update_user_meta( $colleague, 'mobile', '01700000000' );

		wp_set_current_user( $this->make_employee() );

		$reply = $this->ajax( 'search_live_employee', [ 'employee_name' => 'Emp' ] );

		$this->assertAjaxSucceeded( $reply );

		$rows = wp_list_filter( $reply['data'], [ 'user_id' => $colleague ] );
		$row  = reset( $rows );

		$this->assertNotEmpty( $row, 'the colleague is found' );

		$keys = array_keys( $row );
		sort( $keys );

		$this->assertSame( [ 'avatar', 'id', 'name', 'user_id', 'work' ], $keys );
		$this->assertSame( [ 'full_name' ], array_keys( $row['name'] ) );
		$this->assertSame( [ 'designation' ], array_keys( $row['work'] ) );
		$this->assertSame( 'Payroll Officer', $row['work']['designation']['title'] );

		$raw = wp_json_encode( $reply );

		$this->assertStringNotContainsString( get_userdata( $colleague )->user_email, $raw );
		$this->assertStringNotContainsString( '98765', $raw );
		$this->assertStringNotContainsString( '01700000000', $raw );
	}

	public function test_employee_live_search_escapes_names_for_the_dropdown() {
		$colleague = $this->make_employee();

		// Written straight to the database, as an import or another plugin could.
		global $wpdb;

		update_user_meta( $colleague, 'first_name', 'Mallory' );
		update_user_meta( $colleague, 'last_name', '<img src=x onerror=alert(1)>' );
		$wpdb->update( $wpdb->users, [ 'display_name' => 'Mallory <img src=x onerror=alert(1)>' ], [ 'ID' => $colleague ] );
		clean_user_cache( $colleague );

		wp_set_current_user( $this->make_employee() );

		$reply = $this->ajax( 'search_live_employee', [ 'employee_name' => 'Mallory' ] );

		$this->assertAjaxSucceeded( $reply );

		$name = $reply['data'][0]['name']['full_name'];

		$this->assertStringNotContainsString( '<', $name );
		$this->assertStringContainsString( '&lt;img', $name );
	}

	public function test_user_without_hr_access_cannot_use_live_search() {
		$this->make_employee();
		$this->act_as_role( [ 'subscriber' ] );

		$reply = $this->ajax( 'search_live_employee', [ 'employee_name' => 'Emp' ] );

		$this->assertAjaxRefused( $reply );
		$this->assertStringNotContainsString( 'full_name', wp_json_encode( $reply ) );
	}

	public function test_user_without_hr_access_cannot_read_departments_or_holidays() {
		$department = erp_hr_create_department( [ 'title' => 'Finance' ] );

		$this->act_as_role( [ 'subscriber' ] );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-get-dept', [ 'id' => $department ] ) );
		$this->assertAjaxRefused( $this->ajax( 'erp-hr-get-holiday', [ 'id' => 1 ] ) );

		wp_set_current_user( $this->make_employee() );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-get-dept', [ 'id' => $department ] ) );
	}

	// ---- Departments and designations --------------------------------------

	public function test_only_hr_can_create_departments_and_designations() {
		global $wpdb;

		wp_set_current_user( $this->make_employee() );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-new-dept', [ 'title' => 'Shadow IT' ], 'erp-new-dept' ) );
		$this->assertAjaxRefused( $this->ajax( 'erp-hr-new-desig', [ 'title' => 'Shadow CTO' ], 'erp-new-desig' ) );

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_hr_depts WHERE title = 'Shadow IT'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_hr_designations WHERE title = 'Shadow CTO'" ) );

		wp_set_current_user( $this->hr_manager() );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-new-dept', [ 'title' => 'Research' ], 'erp-new-dept' ) );
		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-new-desig', [ 'title' => 'Researcher' ], 'erp-new-desig' ) );

		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_hr_depts WHERE title = 'Research'" ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_hr_designations WHERE title = 'Researcher'" ) );
	}

	public function test_employee_cannot_reload_the_hr_form_templates() {
		wp_set_current_user( $this->make_employee() );

		$this->assertAjaxRefused( $this->ajax( 'erp_hr_script_reload' ) );
		$this->assertAjaxRefused( $this->ajax( 'erp_hr_new_dept_tmp_reload' ) );
	}

	// ---- Removing and offboarding people -----------------------------------

	public function test_employee_cannot_delete_a_colleague_or_themselves() {
		$colleague = $this->make_employee();
		$me        = $this->make_employee();

		wp_set_current_user( $me );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-delete', [ 'id' => $colleague ] ) );
		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-delete', [ 'id' => $me ] ) );

		foreach ( [ $colleague, $me ] as $user_id ) {
			$this->assertNull( \WeDevs\ERP\HRM\Models\Employee::where( 'user_id', $user_id )->first()->deleted_at );
		}
	}

	public function test_hr_manager_can_delete_an_employee() {
		$employee = $this->make_employee();

		wp_set_current_user( $this->hr_manager() );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-emp-delete', [ 'id' => $employee ] ) );
		$this->assertNull( \WeDevs\ERP\HRM\Models\Employee::where( 'user_id', $employee )->first(), 'the record is trashed' );
	}

	public function test_employee_cannot_terminate_a_colleague_or_cancel_their_own_termination() {
		$colleague = $this->make_employee();
		$me        = $this->make_employee();

		wp_set_current_user( $me );

		$reply = $this->ajax(
			'erp-hr-emp-update-terminate-reason',
			[
				'user_id'             => $colleague,
				'terminate_date'      => '2026-12-31',
				'termination_type'    => 'voluntary',
				'termination_reason'  => 'dismissed',
				'eligible_for_rehire' => 'yes',
			],
			'employee_update_terminate'
		);

		$this->assertAjaxRefused( $reply );
		$this->assertSame( 'active', ( new \WeDevs\ERP\HRM\Employee( $colleague ) )->get_status() );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-activate', [ 'id' => $me ] ) );
	}

	public function test_hr_manager_can_terminate_an_employee_but_not_an_administrator() {
		$employee = $this->make_employee();
		$boss     = $this->make_employee();

		get_userdata( $boss )->add_role( 'administrator' );

		wp_set_current_user( $this->hr_manager() );

		$fields = [
			'terminate_date'      => gmdate( 'Y-m-d', strtotime( '-1 day' ) ),
			'termination_type'    => 'voluntary',
			'termination_reason'  => 'dismissed',
			'eligible_for_rehire' => 'yes',
		];

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-update-terminate-reason', $fields + [ 'user_id' => $boss ], 'employee_update_terminate' ) );
		$this->assertSame( 'active', ( new \WeDevs\ERP\HRM\Employee( $boss ) )->get_status() );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-emp-update-terminate-reason', $fields + [ 'user_id' => $employee ], 'employee_update_terminate' ) );
		$this->assertSame( 'terminated', ( new \WeDevs\ERP\HRM\Employee( $employee ) )->get_status() );
	}

	public function test_hr_manager_cannot_offboard_an_administrator_through_the_api() {
		$boss = $this->make_employee();

		get_userdata( $boss )->add_role( 'administrator' );

		wp_set_current_user( $this->hr_manager() );

		$terminate = $this->rest(
			'POST',
			"/erp/v2/employees/{$boss}/terminate",
			[
				'terminate_date'      => '2026-12-31',
				'termination_type'    => 'voluntary',
				'termination_reason'  => 'dismissed',
				'eligible_for_rehire' => 'yes',
			]
		);
		$delete    = $this->rest( 'DELETE', "/erp/v2/employees/{$boss}" );
		$update    = $this->rest( 'PUT', "/erp/v2/employees/{$boss}", [ 'status' => 'terminated' ] );

		$this->assertSame( 403, $terminate->get_status() );
		$this->assertSame( 403, $delete->get_status() );
		$this->assertSame( 403, $update->get_status() );
		$this->assertSame( 'active', ( new \WeDevs\ERP\HRM\Employee( $boss ) )->get_status() );
		$this->assertNotFalse( get_userdata( $boss ) );
	}

	public function test_only_hr_can_turn_a_wordpress_user_into_an_employee() {
		$visitor = $this->make_user( [ 'subscriber' ] );

		wp_set_current_user( $this->make_employee() );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-convert-wp-to-employee', [ 'user_id' => $visitor ] ) );
		$this->assertNotContains( 'employee', get_userdata( $visitor )->roles );
	}

	// ---- Export ------------------------------------------------------------

	public function test_employee_cannot_export_the_staff_list() {
		$this->make_employee();
		wp_set_current_user( $this->make_employee() );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'erp-import-export-nonce' );
		$_POST                = [
			'erp_export_csv' => 1,
			'type'           => 'employee',
			'fields'         => [ 'user_email', 'pay_rate' ],
		];

		$result = @erp_process_csv_export(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertWPError( $result );
		$this->assertSame( 'no-permission', $result->get_error_code() );
	}

	public function test_export_refuses_columns_the_form_does_not_offer() {
		$this->make_employee();
		wp_set_current_user( $this->hr_manager() );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'erp-import-export-nonce' );
		$_POST                = [
			'erp_export_csv' => 1,
			'type'           => 'employee',
			'fields'         => [ 'user_pass', 'user_activation_key' ],
		];

		$result = @erp_process_csv_export(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertWPError( $result );
		$this->assertSame( 'no-fields', $result->get_error_code() );
	}

	public function test_employee_object_never_hands_out_login_secrets() {
		$employee = new \WeDevs\ERP\HRM\Employee( $this->make_employee() );

		$this->assertNull( $employee->user_pass );
		$this->assertNull( $employee->user_activation_key );
		$this->assertNotEmpty( $employee->user_email );
	}

	// ---- Roles from the profile screen -------------------------------------

	public function test_profile_screen_grants_only_the_hr_manager_role() {
		$target  = $this->make_user( [ 'subscriber' ] );
		$profile = new \WeDevs\ERP\HRM\Admin\UserProfile();

		wp_set_current_user( $this->make_user( [ 'administrator' ] ) );

		$_REQUEST['_erp_nonce'] = wp_create_nonce( 'user_profile_update_role' );

		$_POST['hr_manager'] = 'administrator';
		$profile->update_user( $target );

		$this->assertNotContains( 'administrator', get_userdata( $target )->roles );

		$_POST['hr_manager'] = erp_hr_get_manager_role();
		$profile->update_user( $target );

		$this->assertContains( erp_hr_get_manager_role(), get_userdata( $target )->roles );

		unset( $_POST['hr_manager'] );
		$profile->update_user( $target );

		$this->assertNotContains( erp_hr_get_manager_role(), get_userdata( $target )->roles, 'unticking removes the role' );
	}

	public function test_hr_manager_cannot_hand_out_roles_from_the_profile_screen() {
		$target  = $this->make_user( [ 'subscriber' ] );
		$profile = new \WeDevs\ERP\HRM\Admin\UserProfile();

		wp_set_current_user( $this->hr_manager() );

		$_REQUEST['_erp_nonce'] = wp_create_nonce( 'user_profile_update_role' );
		$_POST['hr_manager']    = erp_hr_get_manager_role();

		$profile->update_user( $target );

		$this->assertNotContains( erp_hr_get_manager_role(), get_userdata( $target )->roles );
	}

	// ---- Performance reviews -----------------------------------------------

	public function test_department_lead_can_delete_a_team_review_but_not_their_own() {
		$lead       = $this->make_employee();
		$department = erp_hr_create_department(
			[
				'title' => 'Support',
				'lead'  => $lead,
			]
		);
		$member     = $this->make_employee( [ 'department' => $department ] );

		\WeDevs\ERP\HRM\Models\Employee::where( 'user_id', $lead )->update( [ 'department' => $department ] );

		$own_review  = $this->add_review( $lead );
		$team_review = $this->add_review( $member );

		wp_set_current_user( $lead );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-delete-performance', [ 'id' => $own_review ] ) );
		$this->assertTrue( $this->review_exists( $own_review ) );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-emp-delete-performance', [ 'id' => $team_review ] ) );
		$this->assertFalse( $this->review_exists( $team_review ) );
	}

	public function test_employee_cannot_delete_or_write_their_own_review() {
		$me     = $this->make_employee();
		$review = $this->add_review( $me );

		wp_set_current_user( $me );

		$this->assertAjaxRefused( $this->ajax( 'erp-hr-emp-delete-performance', [ 'id' => $review ] ) );
		$this->assertTrue( $this->review_exists( $review ) );

		$reply = $this->ajax(
			'erp-hr-emp-update-performance-comments',
			[
				'employee_id'      => $me,
				'type'             => 'comments',
				'performance_date' => '2026-06-01',
				'reviewer'         => 1,
				'comments'         => 'I am excellent',
			],
			'employee_update_performance'
		);

		$this->assertAjaxRefused( $reply );
	}

	public function test_hr_manager_can_delete_any_review() {
		$review = $this->add_review( $this->make_employee() );

		wp_set_current_user( $this->hr_manager() );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-hr-emp-delete-performance', [ 'id' => $review ] ) );
		$this->assertFalse( $this->review_exists( $review ) );
	}

	// ---- Colleague directory (REST v2) -------------------------------------

	private function terminate( $user_id ) {
		$acting = get_current_user_id();

		wp_set_current_user( $this->hr_manager() );

		$result = erp_hr_employee_terminate(
			[
				'user_id'             => $user_id,
				'terminate_date'      => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
				'termination_type'    => 'voluntary',
				'termination_reason'  => 'dismissed',
				'eligible_for_rehire' => 'yes',
			]
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'terminated', ( new \WeDevs\ERP\HRM\Employee( $user_id ) )->get_status() );

		wp_set_current_user( $acting );
	}

	public function test_colleague_directory_lists_only_current_staff() {
		$active = $this->make_employee();
		$former = $this->make_employee();

		$this->terminate( $former );

		wp_set_current_user( $this->make_employee() );

		$list = $this->rest( 'GET', '/erp/v2/employees', [ 'status' => 'all', 'per_page' => 100 ] );
		$ids  = wp_list_pluck( $list->get_data(), 'user_id' );

		$this->assertSame( 200, $list->get_status() );
		$this->assertContains( $active, $ids );
		$this->assertNotContains( $former, $ids );

		$asked = $this->rest( 'GET', '/erp/v2/employees', [ 'status' => 'terminated', 'per_page' => 100 ] );

		$this->assertNotContains( $former, wp_list_pluck( $asked->get_data(), 'user_id' ), 'asking for the terminated tab falls back to active staff' );
		$this->assertSame( 404, $this->rest( 'GET', "/erp/v2/employees/{$former}" )->get_status() );

		$counts = $this->rest( 'GET', '/erp/v2/employees/counts' )->get_data();

		$this->assertSame( 0, (int) $counts['by_status']['terminated'] );
		$this->assertGreaterThan( 0, (int) $counts['by_status']['active'] );
	}

	public function test_hr_manager_still_sees_former_staff() {
		$former = $this->make_employee();

		$this->terminate( $former );

		wp_set_current_user( $this->hr_manager() );

		$list = $this->rest( 'GET', '/erp/v2/employees', [ 'status' => 'terminated', 'per_page' => 100 ] );
		$rows = wp_list_filter( $list->get_data(), [ 'user_id' => $former ] );
		$row  = reset( $rows );

		$this->assertNotEmpty( $row );
		$this->assertNotEmpty( $row['termination_date'] );
		$this->assertSame( 200, $this->rest( 'GET', "/erp/v2/employees/{$former}" )->get_status() );
	}

	public function test_site_can_reopen_former_staff_tabs_but_dates_stay_private() {
		$former = $this->make_employee();

		$this->terminate( $former );

		add_filter(
			'erp_hr_v2_peer_statuses',
			function () {
				return [ 'active', 'terminated', 'inactive' ];
			}
		);

		wp_set_current_user( $this->make_employee() );

		$list = $this->rest( 'GET', '/erp/v2/employees', [ 'status' => 'terminated', 'per_page' => 100 ] );
		$rows = wp_list_filter( $list->get_data(), [ 'user_id' => $former ] );
		$row  = reset( $rows );

		$this->assertNotEmpty( $row, 'the filter brings the terminated tab back' );
		$this->assertNull( $row['termination_date'] );
		$this->assertNull( $row['status_date'] );
		$this->assertNull( $row['pay_type'] );
	}

	public function test_inactive_staff_can_never_be_opened_to_colleagues() {
		$inactive = $this->make_employee();

		\WeDevs\ERP\HRM\Models\Employee::where( 'user_id', $inactive )->update( [ 'status' => 'inactive' ] );
		wp_cache_flush();

		add_filter(
			'erp_hr_v2_peer_statuses',
			function () {
				return [ 'inactive', 'trash' ];
			}
		);

		wp_set_current_user( $this->make_employee() );

		$this->assertSame( 404, $this->rest( 'GET', "/erp/v2/employees/{$inactive}" )->get_status() );
	}

	// ---- Self-service profile edits ----------------------------------------

	public function test_job_fields_are_stripped_from_every_group_of_a_self_edit() {
		$data = erp_hr_strip_restricted_employee_fields(
			[
				'work'     => [
					'pay_rate'      => '999999',
					'date_of_birth' => '1990-01-01',
				],
				'personal' => [
					'first_name' => 'Sam',
					'pay_rate'   => '999999',
					'Status'     => 'active',
					' type '     => 'permanent',
				],
			]
		);

		$this->assertSame( [ 'date_of_birth' => '1990-01-01' ], $data['work'] );
		$this->assertSame( [ 'first_name' => 'Sam' ], $data['personal'] );
	}
}

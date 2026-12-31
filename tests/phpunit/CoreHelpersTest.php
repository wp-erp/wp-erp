<?php
/**
 * Core helpers every module leans on: query fragments, people records and
 * the escaping used inside JavaScript template blocks.
 */
class CoreHelpersTest extends ErpTestCase {

	public function test_sort_column_from_a_request_must_be_a_plain_identifier() {
		$this->assertSame( 'hiring_date', erp_sanitize_sql_column( 'hiring_date' ) );
		$this->assertSame( 'people.first_name', erp_sanitize_sql_column( 'people.first_name' ) );

		$hostile = [
			'id` DESC, (SELECT user_pass FROM wp_users LIMIT 1)-- ',
			'id; DROP TABLE wp_users',
			'id, user_pass',
			'1id',
			'a.b.c',
			'',
			[ 'id' ],
			null,
		];

		foreach ( $hostile as $column ) {
			$this->assertSame( 'created_at', erp_sanitize_sql_column( $column, 'created_at' ) );
		}
	}

	public function test_sort_direction_is_only_ever_asc_or_desc() {
		$this->assertSame( 'ASC', erp_sanitize_sql_order( 'asc' ) );
		$this->assertSame( 'DESC', erp_sanitize_sql_order( ' desc ' ) );
		$this->assertSame( 'DESC', erp_sanitize_sql_order( 'DESC, (SELECT 1)', 'DESC' ) );
		$this->assertSame( 'ASC', erp_sanitize_sql_order( [ 'DESC' ] ) );
	}

	public function test_employee_list_survives_a_hostile_sort_column() {
		$employee = $this->make_employee();

		$employees = erp_hr_get_employees(
			[
				'orderby' => 'hiring_date` DESC, (SELECT SLEEP(5))-- ',
				'order'   => 'DESC; DROP TABLE wp_users',
				'number'  => -1,
			]
		);

		$ids = array_map(
			function ( $item ) {
				return (int) $item->get_user_id();
			},
			$employees
		);

		$this->assertContains( $employee, $ids );
	}

	public function test_people_lookup_accepts_only_known_columns() {
		$contact = erp_insert_people(
			[
				'type'       => 'contact',
				'first_name' => 'Rina',
				'last_name'  => 'Akter',
				'email'      => 'rina.akter@example.com',
			]
		);

		$this->assertIsNumeric( $contact );

		$found = erp_get_people_by( 'email', 'rina.akter@example.com' );

		$this->assertSame( (int) $contact, (int) $found->id );

		foreach ( [ 'first_name', "email = 'x' OR 1=1 -- ", 'id` OR `1', 'contact_owner' ] as $field ) {
			$result = erp_get_people_by( $field, 'rina.akter@example.com' );

			$this->assertWPError( $result );
			$this->assertSame( 'invalid-field', $result->get_error_code() );
		}
	}

	public function test_people_lookups_by_different_columns_do_not_share_a_cache_entry() {
		$contact = erp_insert_people(
			[
				'type'       => 'contact',
				'first_name' => 'Cache',
				'last_name'  => 'Probe',
				'email'      => 'cache.probe@example.com',
				'phone'      => '5550100',
			]
		);

		$by_id = erp_get_people_by( 'id', $contact );

		$this->assertSame( 'cache.probe@example.com', $by_id->email );

		// Same value, other column: must not return the row cached for `id`.
		$by_user = erp_get_people_by( 'user_id', $contact );

		$this->assertEmpty( $by_user );
	}

	public function test_people_text_fields_are_stored_without_markup() {
		$contact = erp_insert_people(
			[
				'type'       => 'contact',
				'first_name' => 'Karim<script>alert(1)</script>',
				'last_name'  => '<b>Uddin</b>',
				'email'      => 'karim.uddin@example.com',
				'company'    => '<img src=x onerror=alert(1)>Acme',
				'city'       => 'Dhaka<svg onload=alert(1)>',
				'notes'      => "Line one\n<script>alert(1)</script>Line two",
			]
		);

		$this->assertIsNumeric( $contact );

		$row = \WeDevs\ERP\Framework\Models\People::find( $contact );

		$this->assertSame( 'Karim', $row->first_name );
		$this->assertSame( 'Uddin', $row->last_name );
		$this->assertSame( 'Acme', $row->company );
		$this->assertSame( 'Dhaka', $row->city );
		$this->assertStringNotContainsString( '<', (string) $row->notes );
		$this->assertStringContainsString( "\n", (string) $row->notes, 'line breaks in notes are kept' );
	}

	public function test_new_people_get_an_unguessable_hash() {
		$first  = erp_insert_people( [ 'type' => 'contact', 'first_name' => 'A', 'email' => 'hash.one@example.com' ] );
		$second = erp_insert_people( [ 'type' => 'contact', 'first_name' => 'B', 'email' => 'hash.two@example.com' ] );

		$hash_one = \WeDevs\ERP\Framework\Models\People::find( $first )->hash;
		$hash_two = \WeDevs\ERP\Framework\Models\People::find( $second )->hash;

		$this->assertRegExp( '/^[a-f0-9]{40}$/', $hash_one );
		$this->assertNotSame( $hash_one, $hash_two );
	}

	public function test_people_data_cannot_reach_protected_user_meta() {
		global $wpdb;

		foreach ( [ $wpdb->prefix . 'capabilities', $wpdb->prefix . 'user_level', 'session_tokens', 'Session_Tokens', '' ] as $key ) {
			$this->assertTrue( erp_is_protected_user_meta_key( $key ), "{$key} is protected" );
		}

		$this->assertFalse( erp_is_protected_user_meta_key( 'mobile' ) );
	}

	public function test_text_printed_inside_script_templates_cannot_run_as_template_code() {
		$name = '{{ alert(document.cookie) }}<script>x</script>';

		$escaped = erp_esc_template_html( $name );

		$this->assertStringNotContainsString( '{', $escaped );
		$this->assertStringNotContainsString( '}', $escaped );
		$this->assertStringNotContainsString( '<script', $escaped );
		$this->assertStringContainsString( '&#123;&#123;', $escaped );

		$this->assertSame( '<b>&#123;&#123;x&#125;&#125;</b>', erp_neutralize_template_tags( '<b>{{x}}</b>' ) );
	}

	public function test_dropdowns_escape_labels_and_values() {
		$html = erp_html_generate_dropdown(
			[
				"1' onfocus='alert(1)" => '</option><script>alert(1)</script>{{ evil }}',
			]
		);

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '{{', $html );
		$this->assertStringNotContainsString( "onfocus='alert", $html );
	}

	public function test_employee_dropdown_escapes_names() {
		global $wpdb;

		$employee = $this->make_employee();

		$wpdb->update( $wpdb->users, [ 'display_name' => 'Eve </option><script>alert(1)</script> {{ x }}' ], [ 'ID' => $employee ] );
		clean_user_cache( $employee );
		wp_cache_flush();

		$html = erp_hr_get_employees_dropdown();

		$this->assertStringContainsString( 'Eve', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '{{', $html );
	}

	public function test_clickable_contact_details_are_escaped() {
		$email = erp_get_clickable( 'email', 'a@example.com"><script>alert(1)</script>' );
		$url   = erp_get_clickable( 'url', 'javascript:alert(1)' );
		$phone = erp_get_clickable( 'phone', '123" onmouseover="alert(1)' );

		$this->assertStringNotContainsString( '<script', $email );
		$this->assertStringContainsString( 'href=""', $url, 'a script URL is dropped from the link' );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $url );
		$this->assertStringNotContainsString( '" onmouseover="', $phone );

		$this->assertSame( '<a href="mailto:jo@example.com">jo@example.com</a>', erp_get_clickable( 'email', 'jo@example.com' ) );
	}

	public function test_employee_profile_link_is_escaped() {
		global $wpdb;

		$employee = $this->make_employee();

		update_user_meta( $employee, 'first_name', '<img src=x onerror=alert(1)>' );
		$wpdb->update( $wpdb->users, [ 'display_name' => '<img src=x onerror=alert(1)>' ], [ 'ID' => $employee ] );
		clean_user_cache( $employee );

		$link = ( new \WeDevs\ERP\HRM\Employee( $employee ) )->get_link();

		$this->assertStringNotContainsString( '<img', $link );
	}
}

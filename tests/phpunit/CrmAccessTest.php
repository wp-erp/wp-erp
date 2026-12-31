<?php
/**
 * CRM: an agent works on their own contacts, a manager on everyone's.
 */
class CrmAccessTest extends ErpTestCase {

	private function agent() {
		return $this->make_user( [ 'subscriber', 'erp_crm_agent' ] );
	}

	private function manager() {
		return $this->make_user( [ 'erp_crm_manager' ] );
	}

	/**
	 * Body of a create request: the route requires a name, email, life stage and owner.
	 */
	private function new_contact( array $fields ) {
		return array_merge(
			[
				'last_name'  => 'Tester',
				'type'       => 'contact',
				'life_stage' => 'lead',
				'owner'      => get_current_user_id(),
			],
			$fields
		);
	}

	private function people( $id ) {
		return \WeDevs\ERP\Framework\Models\People::find( $id );
	}

	// ---- REST: reading and editing -----------------------------------------

	public function test_agent_reads_own_contact_but_not_a_colleagues() {
		$me        = $this->agent();
		$colleague = $this->agent();
		$mine      = $this->make_contact( [ 'contact_owner' => $me ] );
		$theirs    = $this->make_contact( [ 'contact_owner' => $colleague ] );

		wp_set_current_user( $me );

		$own   = $this->rest( 'GET', "/erp/v1/crm/contacts/{$mine}" );
		$other = $this->rest( 'GET', "/erp/v1/crm/contacts/{$theirs}" );

		$this->assertSame( 200, $own->get_status() );
		$this->assertSame( 403, $other->get_status() );
		$this->assertStringNotContainsString( $this->people( $theirs )->email, wp_json_encode( $other->get_data() ) );
	}

	public function test_agent_cannot_edit_or_delete_a_colleagues_contact() {
		$me     = $this->agent();
		$theirs = $this->make_contact( [ 'contact_owner' => $this->agent(), 'first_name' => 'Original' ] );

		wp_set_current_user( $me );

		$update = $this->rest( 'PUT', "/erp/v1/crm/contacts/{$theirs}", [ 'first_name' => 'Hijacked' ] );
		$delete = $this->rest( 'DELETE', "/erp/v1/crm/contacts/{$theirs}" );

		$this->assertSame( 403, $update->get_status() );
		$this->assertSame( 403, $delete->get_status() );
		$this->assertSame( 'Original', $this->people( $theirs )->first_name );
	}

	public function test_agent_can_edit_own_contact_but_not_hand_it_to_someone_else() {
		$me        = $this->agent();
		$colleague = $this->agent();
		$mine      = $this->make_contact( [ 'contact_owner' => $me ] );

		wp_set_current_user( $me );

		$update = $this->rest(
			'PUT',
			"/erp/v1/crm/contacts/{$mine}",
			[
				'first_name' => 'Renamed',
				'owner'      => $colleague,
			]
		);

		$this->assertContains( $update->get_status(), [ 200, 201 ] );
		$this->assertSame( 'Renamed', $this->people( $mine )->first_name );
		$this->assertSame( $me, (int) $this->people( $mine )->contact_owner );
	}

	public function test_manager_can_reassign_a_contact() {
		$agent   = $this->agent();
		$contact = $this->make_contact( [ 'contact_owner' => $this->agent() ] );

		wp_set_current_user( $this->manager() );

		$update = $this->rest( 'PUT', "/erp/v1/crm/contacts/{$contact}", [ 'owner' => $agent ] );

		$this->assertContains( $update->get_status(), [ 200, 201 ] );
		$this->assertSame( $agent, (int) $this->people( $contact )->contact_owner );
	}

	public function test_crm_route_does_not_edit_accounting_or_hr_records() {
		$vendor = $this->make_contact( [ 'type' => 'vendor', 'first_name' => 'Supplier' ] );

		wp_set_current_user( $this->manager() );

		$update = $this->rest( 'PUT', "/erp/v1/crm/contacts/{$vendor}", [ 'first_name' => 'Rewritten' ] );

		$this->assertSame( 404, $update->get_status() );
		$this->assertSame( 'Supplier', $this->people( $vendor )->first_name );
	}

	public function test_deleting_an_unknown_contact_answers_not_found() {
		wp_set_current_user( $this->manager() );

		$this->assertSame( 404, $this->rest( 'DELETE', '/erp/v1/crm/contacts/99999999' )->get_status() );
	}

	// ---- REST: creating ----------------------------------------------------

	public function test_agent_always_owns_the_contact_they_create() {
		$me        = $this->agent();
		$colleague = $this->agent();

		wp_set_current_user( $me );

		$create = $this->rest(
			'POST',
			'/erp/v1/crm/contacts',
			$this->new_contact( [
				'first_name' => 'Fresh',
				'last_name'  => 'Lead',
				'email'      => 'fresh.lead@example.com',
				'owner'      => $colleague,
			] )
		);

		$this->assertSame( 201, $create->get_status() );

		$row = \WeDevs\ERP\Framework\Models\People::where( 'email', 'fresh.lead@example.com' )->first();

		$this->assertSame( $me, (int) $row->contact_owner );
	}

	public function test_contact_route_only_creates_contacts_and_companies() {
		wp_set_current_user( $this->agent() );

		$create = $this->rest(
			'POST',
			'/erp/v1/crm/contacts',
			$this->new_contact( [
				'first_name' => 'Not',
				'last_name'  => 'Staff',
				'email'      => 'not.staff@example.com',
				'type'       => 'employee',
			] )
		);

		$this->assertSame( 201, $create->get_status() );

		$row = \WeDevs\ERP\Framework\Models\People::where( 'email', 'not.staff@example.com' )->first();

		$this->assertTrue( $row->hasType( 'contact' ) );
		$this->assertFalse( $row->hasType( 'employee' ) );
	}

	public function test_create_cannot_overwrite_an_existing_record_by_id_or_email() {
		$theirs = $this->make_contact(
			[
				'contact_owner' => $this->agent(),
				'first_name'    => 'Original',
				'email'         => 'taken@example.com',
			]
		);

		wp_set_current_user( $this->agent() );

		$by_id    = $this->rest(
			'POST',
			'/erp/v1/crm/contacts',
			$this->new_contact( [
				'id'         => $theirs,
				'first_name' => 'Hijacked',
				'last_name'  => 'Byid',
				'email'      => 'another.address@example.com',
			] )
		);
		$by_email = $this->rest(
			'POST',
			'/erp/v1/crm/contacts',
			$this->new_contact( [
				'first_name' => 'Hijacked',
				'last_name'  => 'Byemail',
				'email'      => 'taken@example.com',
			] )
		);

		$this->assertSame( 201, $by_id->get_status(), 'a new record is made, the id is ignored' );
		$this->assertGreaterThanOrEqual( 400, $by_email->get_status() );

		$row = $this->people( $theirs );

		$this->assertSame( 'Original', $row->first_name );
		$this->assertSame( 'taken@example.com', $row->email );
	}

	public function test_bulk_create_gives_an_agent_only_their_own_contacts() {
		$me        = $this->agent();
		$colleague = $this->agent();

		wp_set_current_user( $me );

		$bulk = $this->rest(
			'POST',
			'/erp/v1/crm/contacts/bulk',
			[
				[
					'first_name' => 'Bulk',
					'last_name'  => 'One',
					'email'      => 'bulk.one@example.com',
					'owner'      => $colleague,
					'type'       => 'customer',
				],
				'not-a-contact',
			]
		);

		$this->assertSame( 201, $bulk->get_status() );

		$row = \WeDevs\ERP\Framework\Models\People::where( 'email', 'bulk.one@example.com' )->first();

		$this->assertSame( $me, (int) $row->contact_owner );
		$this->assertTrue( $row->hasType( 'contact' ) );
		$this->assertFalse( $row->hasType( 'customer' ) );
	}

	public function test_bulk_create_needs_a_list() {
		wp_set_current_user( $this->manager() );

		$request = new WP_REST_Request( 'POST', '/erp/v1/crm/contacts/bulk' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( '"just a string"' );

		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_contact_text_arrives_as_plain_text() {
		wp_set_current_user( $this->manager() );

		$create = $this->rest(
			'POST',
			'/erp/v1/crm/contacts',
			$this->new_contact( [
				'first_name' => 'Nadia<img src=x onerror=alert(1)>',
				'last_name'  => 'Rahman',
				'email'      => 'nadia.rahman@example.com',
				'city'       => '<b>Sylhet</b>',
			] )
		);

		$this->assertSame( 201, $create->get_status() );

		$row = \WeDevs\ERP\Framework\Models\People::where( 'email', 'nadia.rahman@example.com' )->first();

		$this->assertSame( 'Nadia', $row->first_name );
		$this->assertSame( 'Sylhet', $row->city );
	}

	public function test_employee_and_visitor_cannot_use_the_contact_routes() {
		$contact = $this->make_contact();

		wp_set_current_user( $this->make_employee() );

		$this->assertSame( 403, $this->rest( 'GET', '/erp/v1/crm/contacts' )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', "/erp/v1/crm/contacts/{$contact}" )->get_status() );

		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->rest( 'GET', '/erp/v1/crm/contacts' )->get_status() );
		$this->assertSame( 401, $this->rest( 'POST', '/erp/v1/crm/contacts', $this->new_contact( [ 'first_name' => 'X', 'email' => 'x@example.com' ] ) )->get_status() );
	}

	// ---- Legacy admin-ajax -------------------------------------------------

	public function test_agent_cannot_load_a_colleagues_contact_over_ajax() {
		$me     = $this->agent();
		$mine   = $this->make_contact( [ 'contact_owner' => $me ] );
		$theirs = $this->make_contact( [ 'contact_owner' => $this->agent() ] );

		wp_set_current_user( $me );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-crm-customer-get', [ 'id' => $mine ], 'wp-erp-crm-nonce' ) );
		$this->assertAjaxRefused( $this->ajax( 'erp-crm-customer-get', [ 'id' => $theirs ], 'wp-erp-crm-nonce' ) );
	}

	public function test_agent_cannot_take_over_a_record_by_converting_it() {
		$me     = $this->agent();
		$theirs = $this->make_contact( [ 'contact_owner' => $this->agent(), 'type' => 'contact' ] );
		$user   = $this->make_user( [ 'editor' ] );

		wp_set_current_user( $me );

		$record = $this->ajax(
			'erp-crm-convert-user-to-contact',
			[
				'user_id' => $theirs,
				'type'    => 'contact',
				'is_wp'   => 'no',
			],
			'wp-erp-crm-nonce'
		);
		$wp     = $this->ajax(
			'erp-crm-convert-user-to-contact',
			[
				'user_id' => $user,
				'type'    => 'contact',
				'is_wp'   => 'yes',
			],
			'wp-erp-crm-nonce'
		);

		$this->assertAjaxRefused( $record );
		$this->assertAjaxRefused( $wp );
		$this->assertNotSame( $me, (int) $this->people( $theirs )->contact_owner );
		$this->assertEmpty( \WeDevs\ERP\Framework\Models\People::where( 'user_id', $user )->first() );
	}

	public function test_conversion_only_makes_contacts_or_companies() {
		$user = $this->make_user( [ 'subscriber' ] );

		wp_set_current_user( $this->manager() );

		$reply = $this->ajax(
			'erp-crm-convert-user-to-contact',
			[
				'user_id' => $user,
				'type'    => 'vendor',
				'is_wp'   => 'yes',
			],
			'wp-erp-crm-nonce'
		);

		$this->assertAjaxRefused( $reply );
		$this->assertEmpty( \WeDevs\ERP\Framework\Models\People::where( 'user_id', $user )->first() );
	}

	public function test_agent_cannot_restore_a_contact_they_could_not_delete() {
		$theirs = $this->make_contact( [ 'contact_owner' => $this->agent() ] );

		wp_set_current_user( $this->agent() );

		$reply = $this->ajax(
			'erp-crm-customer-restore',
			[
				'id'   => $theirs,
				'type' => 'contact',
			],
			'wp-erp-crm-nonce'
		);

		$this->assertAjaxRefused( $reply );
	}

	public function test_agent_cannot_delete_another_agents_saved_segment() {
		global $wpdb;

		$owner = $this->agent();

		$wpdb->insert(
			$wpdb->prefix . 'erp_crm_save_search',
			[
				'user_id'      => $owner,
				'type'         => 'contact',
				'global'       => 0,
				'search_name'  => 'Hot leads',
				'search_val'   => 'first_name[]=~a',
			]
		);

		$segment = (int) $wpdb->insert_id;

		wp_set_current_user( $this->agent() );

		$this->assertAjaxRefused( $this->ajax( 'erp-crm-delete-search-segment', [ 'filterId' => $segment ], 'wp-erp-crm-nonce' ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_crm_save_search WHERE id = {$segment}" ) );

		wp_set_current_user( $owner );

		$this->assertAjaxSucceeded( $this->ajax( 'erp-crm-delete-search-segment', [ 'filterId' => $segment ], 'wp-erp-crm-nonce' ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_crm_save_search WHERE id = {$segment}" ) );
	}

	// ---- Email attachments -------------------------------------------------

	public function test_email_attachments_must_be_files_in_the_crm_folder() {
		$dir  = trailingslashit( erp_crm_get_attachment_dir() );
		$real = $dir . 'quote-' . wp_generate_password( 6, false ) . '.pdf';

		file_put_contents( $real, '%PDF-1.4' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$valid = erp_crm_validate_attachments(
			[
				[ 'name' => 'quote.pdf', 'path' => $real ],
				[ 'name' => 'config', 'path' => ABSPATH . 'wp-config.php' ],
				[ 'name' => 'passwd', 'path' => '/etc/passwd' ],
				[ 'name' => 'climb', 'path' => $dir . '../../../wp-config.php' ],
				[ 'name' => 'missing', 'path' => $dir . 'no-such-file.pdf' ],
				[ 'name' => 'no-path' ],
				'a string',
			]
		);

		unlink( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->assertCount( 1, $valid );
		$this->assertSame( 'quote.pdf', $valid[0]['name'] );
		$this->assertSame( wp_normalize_path( realpath( dirname( $real ) ) ), dirname( $valid[0]['path'] ) );

		$this->assertSame( [], erp_crm_validate_attachments( 'not-an-array' ) );
		$this->assertSame( [], erp_crm_validate_attachments( null ) );
	}

	public function test_crm_attachment_folder_cannot_be_listed() {
		$this->assertFileExists( trailingslashit( erp_crm_get_attachment_dir() ) . 'index.php' );
	}
}

<?php
/**
 * CRM forms a visitor can reach without logging in: the newsletter sign-up
 * form and third-party contact forms mapped to CRM contacts.
 */
class CrmPublicFormsTest extends ErpTestCase {

	public function set_up() {
		parent::set_up();

		wp_set_current_user( 0 );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
	}

	private function group( $name = 'Newsletter', $private = 0 ) {
		$group = \WeDevs\ERP\CRM\Models\ContactGroup::create(
			[
				'name'        => $name . ' ' . wp_generate_password( 4, false ),
				'description' => '',
				'private'     => $private,
			]
		);

		return (int) $group->id;
	}

	private function subscriber_row( $people_id, $group_id ) {
		return \WeDevs\ERP\CRM\Models\ContactSubscriber::where( 'user_id', $people_id )->where( 'group_id', $group_id )->first();
	}

	/**
	 * Submit the sign-up form the way the page script does.
	 *
	 * @param array $form Form fields; `sig` defaults to a valid signature.
	 */
	private function sign_up( array $form ) {
		if ( ! array_key_exists( 'sig', $form ) ) {
			$form['sig'] = \WeDevs\ERP\CRM\Subscription::sign_form( $form['groups'], isset( $form['life_stage'] ) ? $form['life_stage'] : '' );
		}

		return $this->ajax( 'erp_subscript_form_save_data', [ 'form_data' => http_build_query( $form ) ], 'erp-subscription-form' );
	}

	private function people_by_email( $email ) {
		return \WeDevs\ERP\Framework\Models\People::where( 'email', $email )->first();
	}

	// ---- Newsletter sign-up form -------------------------------------------

	public function test_visitor_can_sign_up_and_must_confirm_by_email() {
		$group = $this->group();

		$reply = $this->sign_up(
			[
				'contact' => [
					'email'     => 'visitor@example.org',
					'full_name' => 'Vera Visitor',
				],
				'groups'  => [ $group ],
			]
		);

		$this->assertAjaxSucceeded( $reply );

		$person = $this->people_by_email( 'visitor@example.org' );

		$this->assertNotEmpty( $person );
		$this->assertTrue( $person->hasType( 'contact' ) );
		$this->assertSame( 'unconfirmed', $this->subscriber_row( $person->id, $group )->status );
	}

	public function test_sign_up_without_the_forms_signature_is_refused() {
		$group = $this->group();

		$reply = $this->sign_up(
			[
				'contact' => [ 'email' => 'nosig@example.org' ],
				'groups'  => [ $group ],
				'sig'     => '',
			]
		);

		$this->assertAjaxRefused( $reply );
		$this->assertEmpty( $this->people_by_email( 'nosig@example.org' ) );
	}

	public function test_visitor_cannot_swap_in_another_group_or_life_stage() {
		$public  = $this->group( 'Newsletter' );
		$private = $this->group( 'Staff only', 1 );

		$signature = \WeDevs\ERP\CRM\Subscription::sign_form( [ $public ], '' );

		$other_group = $this->sign_up(
			[
				'contact' => [ 'email' => 'swap.group@example.org' ],
				'groups'  => [ $private ],
				'sig'     => $signature,
			]
		);
		$extra_group = $this->sign_up(
			[
				'contact' => [ 'email' => 'swap.group@example.org' ],
				'groups'  => [ $public, $private ],
				'sig'     => $signature,
			]
		);
		$life_stage  = $this->sign_up(
			[
				'contact'    => [ 'email' => 'swap.group@example.org' ],
				'groups'     => [ $public ],
				'life_stage' => 'customer',
				'sig'        => $signature,
			]
		);

		$this->assertAjaxRefused( $other_group );
		$this->assertAjaxRefused( $extra_group );
		$this->assertAjaxRefused( $life_stage );
		$this->assertEmpty( $this->people_by_email( 'swap.group@example.org' ) );
	}

	public function test_visitor_cannot_skip_the_confirmation_email() {
		$group = $this->group();

		$reply = $this->sign_up(
			[
				'contact'            => [ 'email' => 'skip.confirm@example.org' ],
				'groups'             => [ $group ],
				'force_subscribe_to' => [ $group ],
			]
		);

		$this->assertAjaxSucceeded( $reply );

		$person = $this->people_by_email( 'skip.confirm@example.org' );

		$this->assertSame( 'unconfirmed', $this->subscriber_row( $person->id, $group )->status );
	}

	public function test_sign_up_with_a_vendors_address_changes_nothing_and_says_nothing() {
		$group  = $this->group();
		$vendor = $this->make_contact(
			[
				'type'       => 'vendor',
				'first_name' => 'Paper',
				'last_name'  => 'Supplier',
				'email'      => 'orders@supplier.example',
			]
		);

		$known   = $this->sign_up(
			[
				'contact' => [
					'email'     => 'orders@supplier.example',
					'full_name' => 'Changed Name',
				],
				'groups'  => [ $group ],
			]
		);
		$unknown = $this->sign_up(
			[
				'contact' => [ 'email' => 'brand.new@example.org' ],
				'groups'  => [ $group ],
			]
		);

		$this->assertAjaxSucceeded( $known );
		$this->assertSame( $unknown['data']['msg'], $known['data']['msg'], 'the form does not reveal which addresses are on file' );

		$row = \WeDevs\ERP\Framework\Models\People::find( $vendor );

		$this->assertSame( 'Paper', $row->first_name );
		$this->assertFalse( $row->hasType( 'contact' ) );
		$this->assertEmpty( $this->subscriber_row( $vendor, $group ) );
	}

	public function test_sign_up_does_not_rewrite_an_existing_contact() {
		$group   = $this->group();
		$contact = $this->make_contact(
			[
				'first_name' => 'Real',
				'last_name'  => 'Customer',
				'email'      => 'real.customer@example.org',
				'life_stage' => 'customer',
			]
		);

		$reply = $this->sign_up(
			[
				'contact' => [
					'email'     => 'real.customer@example.org',
					'full_name' => 'Defaced Name',
				],
				'groups'  => [ $group ],
			]
		);

		$this->assertAjaxSucceeded( $reply );

		$row = \WeDevs\ERP\Framework\Models\People::find( $contact );

		$this->assertSame( 'Real', $row->first_name );
		$this->assertSame( 'Customer', $row->last_name );
		$this->assertSame( 'customer', $row->life_stage );
	}

	public function test_sign_up_form_stops_answering_after_ten_tries_from_one_address() {
		$group = $this->group();

		for ( $i = 1; $i <= 10; $i++ ) {
			$reply = $this->sign_up(
				[
					'contact' => [ 'email' => "burst{$i}@example.org" ],
					'groups'  => [ $group ],
				]
			);

			$this->assertAjaxSucceeded( $reply, "attempt {$i}" );
		}

		$blocked = $this->sign_up(
			[
				'contact' => [ 'email' => 'burst11@example.org' ],
				'groups'  => [ $group ],
			]
		);

		$this->assertAjaxRefused( $blocked );
		$this->assertEmpty( $this->people_by_email( 'burst11@example.org' ) );

		// Another visitor is not affected.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';

		$other = $this->sign_up(
			[
				'contact' => [ 'email' => 'someone.else@example.org' ],
				'groups'  => [ $group ],
			]
		);

		$this->assertAjaxSucceeded( $other );
	}

	public function test_form_signature_ignores_order_and_duplicates_but_not_content() {
		$sign = [ '\WeDevs\ERP\CRM\Subscription', 'sign_form' ];

		$this->assertSame( call_user_func( $sign, [ 3, 1, 2 ], 'lead' ), call_user_func( $sign, [ '1', '2', '3', '3' ], 'lead' ) );
		$this->assertNotSame( call_user_func( $sign, [ 1, 2 ], 'lead' ), call_user_func( $sign, [ 1, 2, 3 ], 'lead' ) );
		$this->assertNotSame( call_user_func( $sign, [ 1, 2 ], 'lead' ), call_user_func( $sign, [ 1, 2 ], 'customer' ) );
	}

	public function test_sign_up_widget_settings_are_cleaned_on_save() {
		$widget = new \WeDevs\ERP\CRM\SubscriptionWidget();

		$saved = $widget->update(
			[
				'title'            => 'Join us<script>alert(1)</script>',
				'description'      => '<b>Monthly</b> news',
				'contact_groups'   => [ '4', 'x"><img src=x>', '0', '7' ],
				'life_stage'       => 'lead"><script>',
				'show_name_fields' => 'yes',
				'button_label'     => 'Go',
				'unknown_setting'  => '<script>alert(1)</script>',
			],
			[]
		);

		$this->assertSame( [ 4, 7 ], $saved['contact_groups'] );
		$this->assertArrayNotHasKey( 'unknown_setting', $saved );
		$this->assertStringNotContainsString( '<', wp_json_encode( $saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . implode( '', array_filter( $saved, 'is_string' ) ) );
	}

	// ---- Contact Form 7 / Ninja Forms mapping ------------------------------

	private function map_form( $group = 0, $owner = 0 ) {
		update_option(
			'wperp_crm_contact_forms',
			[
				'contact_form_7' => [
					'55' => [
						'map'           => [
							'your-name'    => 'full_name',
							'your-email'   => 'email',
							'your-company' => 'company',
							'your-phone'   => 'phone',
						],
						'contact_owner' => $owner,
						'contact_group' => $group,
					],
				],
			]
		);

		return new \WeDevs\ERP\CRM\ContactForms\ContactFormsIntegration();
	}

	public function test_contact_form_submission_becomes_a_lead_with_plain_text_fields() {
		$owner = $this->make_user( [ 'erp_crm_agent' ] );
		$forms = $this->map_form( 0, $owner );

		$forms->save_submitted_form_data(
			[
				'your-name'    => 'Tania <script>alert(1)</script>Islam',
				'your-email'   => 'tania.islam@example.org',
				'your-company' => '<img src=x onerror=alert(1)>Bright Ltd',
			],
			'contact_form_7',
			'55'
		);

		$person = $this->people_by_email( 'tania.islam@example.org' );

		$this->assertNotEmpty( $person );
		$this->assertSame( 'Tania', $person->first_name );
		$this->assertSame( 'Islam', $person->last_name );
		$this->assertSame( 'Bright Ltd', $person->company );
		$this->assertSame( 'lead', $person->life_stage );
		$this->assertSame( $owner, (int) $person->contact_owner );
	}

	public function test_contact_form_cannot_rewrite_someone_already_on_file() {
		$owner   = $this->make_user( [ 'erp_crm_agent' ] );
		$contact = $this->make_contact(
			[
				'first_name'    => 'Existing',
				'last_name'     => 'Client',
				'email'         => 'existing.client@example.org',
				'company'       => 'Old Company',
				'life_stage'    => 'customer',
				'contact_owner' => $owner,
			]
		);
		$forms   = $this->map_form( 0, $this->make_user( [ 'erp_crm_agent' ] ) );

		$forms->save_submitted_form_data(
			[
				'your-name'    => 'Somebody Else',
				'your-email'   => 'existing.client@example.org',
				'your-company' => 'New Company',
			],
			'contact_form_7',
			'55'
		);

		$row = \WeDevs\ERP\Framework\Models\People::find( $contact );

		$this->assertSame( 'Existing', $row->first_name );
		$this->assertSame( 'Old Company', $row->company );
		$this->assertSame( 'customer', $row->life_stage );
		$this->assertSame( $owner, (int) $row->contact_owner );
	}

	public function test_contact_form_adds_a_known_contact_to_its_group_without_touching_other_groups() {
		$form_group  = $this->group( 'Form leads' );
		$other_group = $this->group( 'Customers' );
		$contact     = $this->make_contact( [ 'email' => 'grouped@example.org' ] );

		erp_crm_create_new_contact_subscriber(
			[
				'group_id' => $other_group,
				'user_id'  => $contact,
				'status'   => 'subscribe',
			]
		);

		$forms = $this->map_form( $form_group );
		$data  = [
			'your-name'  => 'Grouped Person',
			'your-email' => 'grouped@example.org',
		];

		$forms->save_submitted_form_data( $data, 'contact_form_7', '55' );

		$this->assertNotEmpty( $this->subscriber_row( $contact, $form_group ) );
		$this->assertSame( 'subscribe', $this->subscriber_row( $contact, $other_group )->status );

		// They unsubscribe from the form's group, then the form is sent again.
		\WeDevs\ERP\CRM\Models\ContactSubscriber::where( 'user_id', $contact )->where( 'group_id', $form_group )->update( [ 'status' => 'unsubscribe' ] );

		$forms->save_submitted_form_data( $data, 'contact_form_7', '55' );

		$this->assertSame( 'unsubscribe', $this->subscriber_row( $contact, $form_group )->status );
	}

	public function test_contact_form_ignores_mapped_fields_the_visitor_did_not_send() {
		$forms = $this->map_form();

		$forms->save_submitted_form_data(
			[
				'your-name'  => 'Partial Form',
				'your-email' => 'partial.form@example.org',
				'your-phone' => [ 'not', 'a', 'string' ],
			],
			'contact_form_7',
			'55'
		);

		$person = $this->people_by_email( 'partial.form@example.org' );

		$this->assertNotEmpty( $person, 'the lead is saved without the missing fields' );
		$this->assertEmpty( $person->company );
		$this->assertEmpty( $person->phone );
	}

	public function test_submission_to_an_unmapped_form_creates_nothing() {
		$forms = $this->map_form();

		$forms->save_submitted_form_data(
			[
				'your-name'  => 'Wrong Form',
				'your-email' => 'wrong.form@example.org',
			],
			'contact_form_7',
			'999'
		);

		$this->assertEmpty( $this->people_by_email( 'wrong.form@example.org' ) );
	}
}

<?php
/**
 * CRM inbound email: a reply is filed under a contact only when its thread id
 * is one the site issued.
 */
class CrmEmailThreadTest extends ErpTestCase {

	private function email_from( $address ) {
		return [
			'headers' => [
				'From' => "Somebody <{$address}>",
			],
		];
	}

	public function test_reply_to_an_email_the_site_sent_is_accepted() {
		$owner   = $this->make_user( [ 'erp_crm_agent' ] );
		$contact = $this->make_contact( [ 'contact_owner' => $owner ] );

		$thread = erp_crm_generate_email_thread_id( $contact, $owner, 'r2' );
		$parts  = explode( '.', $thread );

		$this->assertCount( 4, $parts );
		$this->assertSame( 48, strlen( $parts[0] ) );
		$this->assertSame( [ (string) $contact, (string) $owner, 'r2' ], array_slice( $parts, 1 ) );

		// The signature, not the sender, is what earns trust.
		$this->assertTrue( erp_crm_is_trusted_inbound_email( $this->email_from( 'anyone@example.net' ), $parts ) );
	}

	public function test_thread_ids_are_different_every_time() {
		$this->assertNotSame(
			erp_crm_generate_email_thread_id( 5, 7, 'r1' ),
			erp_crm_generate_email_thread_id( 5, 7, 'r1' )
		);
	}

	public function test_thread_id_pointed_at_another_contact_is_refused() {
		$owner   = $this->make_user( [ 'erp_crm_agent' ] );
		$contact = $this->make_contact( [ 'contact_owner' => $owner ] );
		$victim  = $this->make_contact();

		$parts = explode( '.', erp_crm_generate_email_thread_id( $contact, $owner, 'r2' ) );

		$retargeted    = $parts;
		$retargeted[1] = (string) $victim;

		$other_user    = $parts;
		$other_user[2] = '1';

		$other_type    = $parts;
		$other_type[3] = 'r1';

		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), $retargeted ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), $other_user ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), $other_type ) );
	}

	public function test_made_up_thread_ids_are_refused() {
		$contact = $this->make_contact();

		// Old format from a stranger, a 48-character token that was never
		// signed, and a header that is too short to be a thread id at all.
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), [ md5( 'guess' ), (string) $contact, '1', 'r2' ] ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), [ str_repeat( 'a', 48 ), (string) $contact, '1', 'r2' ] ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'attacker@example.net' ), [ md5( 'guess' ), (string) $contact ] ) );
	}

	public function test_reply_to_a_pre_upgrade_email_is_accepted_only_from_the_people_in_the_thread() {
		$owner   = $this->make_user( [ 'erp_crm_agent' ] );
		$contact = $this->make_contact(
			[
				'contact_owner' => $owner,
				'email'         => 'customer@example.org',
			]
		);
		$parts   = [ md5( 'sent-before-upgrade' ), (string) $contact, (string) $owner, 'r2' ];

		delete_option( 'erp_crm_signed_thread_ids_since' );

		$this->assertTrue( erp_crm_is_trusted_inbound_email( $this->email_from( 'Customer@Example.org' ), $parts ) );
		$this->assertTrue( erp_crm_is_trusted_inbound_email( $this->email_from( get_userdata( $owner )->user_email ), $parts ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'stranger@example.net' ), $parts ) );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( [ 'headers' => [] ], $parts ) );

		$this->assertNotEmpty( get_option( 'erp_crm_signed_thread_ids_since' ), 'the grace period starts at the first check' );
	}

	public function test_pre_upgrade_replies_stop_being_accepted_after_ninety_days() {
		$owner   = $this->make_user( [ 'erp_crm_agent' ] );
		$contact = $this->make_contact(
			[
				'contact_owner' => $owner,
				'email'         => 'customer@example.org',
			]
		);
		$parts   = [ md5( 'sent-before-upgrade' ), (string) $contact, (string) $owner, 'r2' ];

		update_option( 'erp_crm_signed_thread_ids_since', time() - 89 * DAY_IN_SECONDS );

		$this->assertTrue( erp_crm_accepts_unsigned_email_threads() );
		$this->assertTrue( erp_crm_is_trusted_inbound_email( $this->email_from( 'customer@example.org' ), $parts ) );

		update_option( 'erp_crm_signed_thread_ids_since', time() - 91 * DAY_IN_SECONDS );

		$this->assertFalse( erp_crm_accepts_unsigned_email_threads() );
		$this->assertFalse( erp_crm_is_trusted_inbound_email( $this->email_from( 'customer@example.org' ), $parts ) );

		// Signed threads are unaffected by the grace period ending.
		$signed = explode( '.', erp_crm_generate_email_thread_id( $contact, $owner, 'r2' ) );

		$this->assertTrue( erp_crm_is_trusted_inbound_email( $this->email_from( 'customer@example.org' ), $signed ) );
	}
}

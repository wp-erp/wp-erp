<?php
/**
 * The books: who may read which people, which route may touch which
 * voucher, and what happens to accounts that hold entries.
 */
class AccountingAccessTest extends ErpTestCase {

	const BASE = '/erp/v1/accounting/v1';

	public function set_up() {
		parent::set_up();

		$this->act_as_role( [ 'erp_ac_manager' ] );
	}

	/**
	 * Entries posted for a voucher.
	 */
	private function ledger_rows( $voucher_no ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ledger_id, debit, credit FROM {$wpdb->prefix}erp_acct_ledger_details WHERE trn_no = %d ORDER BY id",
				$voucher_no
			),
			ARRAY_A
		);
	}

	private function ledger_of_chart( $chart_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}erp_acct_ledgers WHERE chart_id = %d ORDER BY id LIMIT 1", $chart_id )
		);
	}

	private function new_ledger( $chart_id = 5 ) {
		$reply = $this->rest(
			'POST',
			self::BASE . '/ledgers',
			[
				'chart_id' => $chart_id,
				'name'     => 'Test account ' . wp_generate_password( 6, false ),
				'code'     => (string) wp_rand( 70000, 99999 ),
			]
		);

		$data = $reply->get_data();

		$this->assertNotEmpty( $data['id'], 'ledger was not created' );

		return (int) $data['id'];
	}

	private function last_voucher() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}erp_acct_voucher_no" );
	}

	/**
	 * Raise an invoice of 100 for a customer and return its voucher number.
	 */
	private function raise_invoice( $customer_id, array $extra = [] ) {
		$before = $this->last_voucher();

		$reply = $this->rest(
			'POST',
			self::BASE . '/invoices',
			array_merge(
				[
					'customer_id'     => $customer_id,
					'date'            => gmdate( 'Y-m-d' ),
					'due_date'        => gmdate( 'Y-m-d', strtotime( '+15 days' ) ),
					'billing_address' => '12 Mill Road',
					'discount_type'   => 'discount-value',
					'tax_rate_id'     => 0,
					'status'          => 2,
					'type'            => 'invoice',
					'estimate'        => 0,
					'particulars'     => 'Consulting, March',
					'attachments'     => [],
					'line_items'      => [
						[
							'product_id'        => 1,
							'name'              => 'Consulting',
							'qty'               => 2,
							'unit_price'        => 50,
							'discount'          => 0,
							'tax'               => 0,
							'tax_cat_id'        => null,
							'tax_rate'          => 0,
							'tax_amount'        => 0,
							'item_total'        => 100,
							'line_total'        => 100,
							'product_type_name' => 'service',
						],
					],
					'amount'          => 100,
					'discount'        => 0,
					'tax'             => 0,
				],
				$extra
			)
		);

		$this->assertContains( $reply->get_status(), [ 200, 201 ], wp_json_encode( $reply->get_data() ) );

		$voucher = $this->last_voucher();

		$this->assertGreaterThan( $before, $voucher, 'invoice got no voucher number' );
		$this->assertSame( 'invoice', erp_acct_get_transaction_type( $voucher ) );

		return $voucher;
	}

	private function raise_bill( $vendor_id ) {
		$before = $this->last_voucher();

		$reply = $this->rest(
			'POST',
			self::BASE . '/bills',
			[
				'vendor_id'       => $vendor_id,
				'trn_date'        => gmdate( 'Y-m-d' ),
				'due_date'        => gmdate( 'Y-m-d', strtotime( '+15 days' ) ),
				'ref'             => 'PO-77',
				'particulars'     => 'Office rent',
				'billing_address' => '4 Dock Street',
				'status'          => 2,
				'type'            => 'bill',
				'amount'          => 75,
				'attachments'     => [],
				'bill_details'    => [
					[
						'ledger_id'   => $this->ledger_of_chart( 5 ),
						'description' => 'Rent',
						'amount'      => 75,
					],
				],
			]
		);

		$this->assertContains( $reply->get_status(), [ 200, 201 ], wp_json_encode( $reply->get_data() ) );

		$voucher = $this->last_voucher();

		$this->assertGreaterThan( $before, $voucher );
		$this->assertSame( 'bill', erp_acct_get_transaction_type( $voucher ) );

		return $voucher;
	}

	private function status_of( $table, $voucher_no ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}{$table} WHERE voucher_no = %d", $voucher_no ) );
	}

	public function test_customer_route_serves_a_customer() {
		$customer = $this->make_contact( [ 'type' => 'customer', 'first_name' => 'Asha' ] );

		$reply = $this->rest( 'GET', self::BASE . '/customers/' . $customer );

		$this->assertSame( 200, $reply->get_status() );
		$this->assertSame( 'Asha', $reply->get_data()['first_name'] );
	}

	public function test_customer_route_does_not_serve_a_crm_contact_or_a_vendor() {
		$contact = $this->make_contact( [ 'type' => 'contact' ] );
		$vendor  = $this->make_contact( [ 'type' => 'vendor' ] );

		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/customers/' . $contact )->get_status() );
		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/customers/' . $vendor )->get_status() );
	}

	public function test_customer_route_cannot_rewrite_or_delete_a_crm_contact() {
		$contact = $this->make_contact( [ 'type' => 'contact', 'first_name' => 'Imran' ] );

		$update = $this->rest(
			'PUT',
			self::BASE . '/customers/' . $contact,
			[
				'first_name' => 'Renamed',
				'last_name'  => 'Person',
				'email'      => 'renamed@example.org',
			]
		);
		$delete = $this->rest( 'DELETE', self::BASE . '/customers/' . $contact );

		$this->assertSame( 400, $update->get_status() );
		$this->assertSame( 'rest_customer_invalid_id', $update->get_data()['code'] );
		$this->assertSame( 404, $delete->get_status() );

		$person = erp_get_people( $contact );

		$this->assertSame( 'Imran', $person->first_name );
		$this->assertContains( 'contact', $person->types );
	}

	public function test_vendor_route_only_serves_vendors() {
		$vendor   = $this->make_contact( [ 'type' => 'vendor' ] );
		$customer = $this->make_contact( [ 'type' => 'customer' ] );
		$contact  = $this->make_contact( [ 'type' => 'contact' ] );

		$this->assertSame( 200, $this->rest( 'GET', self::BASE . '/vendors/' . $vendor )->get_status() );
		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/vendors/' . $customer )->get_status() );
		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/vendors/' . $contact )->get_status() );
		$this->assertSame( 404, $this->rest( 'DELETE', self::BASE . '/vendors/' . $contact )->get_status() );
		$this->assertNotEmpty( erp_get_people( $contact )->id );
	}

	public function test_people_route_never_lists_crm_contacts() {
		$contact  = $this->make_contact( [ 'type' => 'contact' ] );
		$customer = $this->make_contact( [ 'type' => 'customer' ] );

		$asked = $this->rest( 'GET', self::BASE . '/people', [ 'type' => 'contact', 'per_page' => 100 ] );
		$this->assertSame( 200, $asked->get_status() );

		$ids = array_map( 'intval', wp_list_pluck( $asked->get_data(), 'id' ) );

		$this->assertNotContains( $contact, $ids );
		$this->assertContains( $customer, $ids );

		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/people/' . $contact )->get_status() );
		$this->assertSame( 200, $this->rest( 'GET', self::BASE . '/people/' . $customer )->get_status() );
	}

	public function test_people_lookup_helper_checks_the_type() {
		$contact  = $this->make_contact( [ 'type' => 'contact' ] );
		$customer = $this->make_contact( [ 'type' => 'customer' ] );

		$this->assertEmpty( erp_acct_get_people_of_type( $contact, 'customer' ) );
		$this->assertEmpty( erp_acct_get_people_of_type( $customer, 'vendor' ) );
		$this->assertEmpty( erp_acct_get_people_of_type( 0, 'customer' ) );
		$this->assertSame( $customer, (int) erp_acct_get_people_of_type( $customer, [ 'vendor', 'customer' ] )->id );
	}

	public function test_invoice_is_raised_paid_and_the_payment_voided() {
		$customer = $this->make_contact( [ 'type' => 'customer' ] );
		$invoice  = $this->raise_invoice( $customer );
		$bank     = $this->ledger_of_chart( 7 );

		$this->assertNotEmpty( $this->ledger_rows( $invoice ), 'invoice posted nothing to the ledger' );

		$paid = $this->rest(
			'POST',
			self::BASE . '/payments',
			[
				'customer_id' => $customer,
				'trn_date'    => gmdate( 'Y-m-d' ),
				'date'        => gmdate( 'Y-m-d' ),
				'particulars' => 'Bank transfer',
				'amount'      => 100,
				'trn_by'      => 1,
				'deposit_to'  => $bank,
				'status'      => 4,
				'type'        => 'payment',
				'attachments' => [],
				'line_items'  => [
					[
						'invoice_no' => $invoice,
						'voucher_no' => $invoice,
						'amount'     => 100,
						'due'        => 100,
						'line_total' => 100,
					],
				],
			]
		);

		$this->assertContains( $paid->get_status(), [ 200, 201 ], wp_json_encode( $paid->get_data() ) );

		$payment = $this->last_voucher();
		$this->assertSame( 'payment', erp_acct_get_transaction_type( $payment ) );

		// The invoice route must not be able to void a payment.
		$rows  = $this->ledger_rows( $payment );
		$wrong = $this->rest( 'POST', self::BASE . '/invoices/' . $payment . '/void' );

		$this->assertSame( 404, $wrong->get_status() );
		$this->assertSame( $rows, $this->ledger_rows( $payment ) );
		$this->assertNotSame( 8, $this->status_of( 'erp_acct_invoice_receipts', $payment ) );

		$void = $this->rest( 'POST', self::BASE . '/payments/' . $payment . '/void' );

		$this->assertSame( 204, $void->get_status() );
		$this->assertSame( 8, $this->status_of( 'erp_acct_invoice_receipts', $payment ) );

		$again = $this->rest( 'POST', self::BASE . '/payments/' . $payment . '/void' );

		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 'rest_trn_void', $again->get_data()['code'] );
	}

	public function test_invoice_cannot_be_voided_twice_or_edited_once_void() {
		$customer = $this->make_contact( [ 'type' => 'customer' ] );
		$invoice  = $this->raise_invoice( $customer );

		$this->assertSame( 204, $this->rest( 'POST', self::BASE . '/invoices/' . $invoice . '/void' )->get_status() );
		$this->assertSame( 8, $this->status_of( 'erp_acct_invoices', $invoice ) );

		$rows  = $this->ledger_rows( $invoice );
		$again = $this->rest( 'POST', self::BASE . '/invoices/' . $invoice . '/void' );
		$edit  = $this->rest(
			'PUT',
			self::BASE . '/invoices/' . $invoice,
			[
				'customer_id' => $customer,
				'date'        => gmdate( 'Y-m-d' ),
				'due_date'    => gmdate( 'Y-m-d' ),
				'status'      => 2,
				'amount'      => 100,
				'line_items'  => [],
			]
		);

		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 400, $edit->get_status() );
		$this->assertSame( 'rest_trn_void', $edit->get_data()['code'] );
		$this->assertSame( 8, $this->status_of( 'erp_acct_invoices', $invoice ) );
		$this->assertSame( $rows, $this->ledger_rows( $invoice ) );
	}

	public function test_each_void_route_only_accepts_its_own_document() {
		$invoice = $this->raise_invoice( $this->make_contact( [ 'type' => 'customer' ] ) );
		$bill    = $this->raise_bill( $this->make_contact( [ 'type' => 'vendor' ] ) );

		$invoice_rows = $this->ledger_rows( $invoice );
		$bill_rows    = $this->ledger_rows( $bill );

		$attempts = [
			'/expenses/' . $invoice . '/void',
			'/bills/' . $invoice . '/void',
			'/payments/' . $invoice . '/void',
			'/invoices/' . $bill . '/void',
			'/expenses/' . $bill . '/void',
		];

		foreach ( $attempts as $route ) {
			$reply = $this->rest( 'POST', self::BASE . $route );

			$this->assertSame( 404, $reply->get_status(), $route );
			$this->assertSame( 'rest_trn_invalid_id', $reply->get_data()['code'], $route );
		}

		$this->assertNotSame( 8, $this->status_of( 'erp_acct_invoices', $invoice ) );
		$this->assertNotSame( 8, $this->status_of( 'erp_acct_bills', $bill ) );
		$this->assertSame( $invoice_rows, $this->ledger_rows( $invoice ) );
		$this->assertSame( $bill_rows, $this->ledger_rows( $bill ) );

		$this->assertSame( 204, $this->rest( 'POST', self::BASE . '/bills/' . $bill . '/void' )->get_status() );
		$this->assertSame( 8, $this->status_of( 'erp_acct_bills', $bill ) );
	}

	public function test_invoice_route_cannot_rewrite_a_bill() {
		$bill = $this->raise_bill( $this->make_contact( [ 'type' => 'vendor' ] ) );
		$rows = $this->ledger_rows( $bill );

		$reply = $this->rest(
			'PUT',
			self::BASE . '/invoices/' . $bill,
			[
				'customer_id' => $this->make_contact( [ 'type' => 'customer' ] ),
				'date'        => gmdate( 'Y-m-d' ),
				'due_date'    => gmdate( 'Y-m-d' ),
				'status'      => 2,
				'amount'      => 1,
				'line_items'  => [],
			]
		);

		$this->assertSame( 404, $reply->get_status() );
		$this->assertSame( $rows, $this->ledger_rows( $bill ) );
		$this->assertSame( 'bill', erp_acct_get_transaction_type( $bill ) );
	}

	public function test_voucher_guard_refuses_unknown_and_mismatched_vouchers() {
		$invoice = $this->raise_invoice( $this->make_contact( [ 'type' => 'customer' ] ) );

		$this->assertTrue( erp_acct_guard_voucher( $invoice, [ 'invoice' ], 'void' ) );

		$unknown = erp_acct_guard_voucher( 99999999, [ 'invoice' ], 'void' );
		$wrong   = erp_acct_guard_voucher( $invoice, [ 'bill', 'expense' ], 'edit' );

		$this->assertWPError( $unknown );
		$this->assertSame( 404, $unknown->get_error_data()['status'] );
		$this->assertWPError( $wrong );
		$this->assertSame( 'rest_trn_invalid_id', $wrong->get_error_code() );
	}

	public function test_invoice_keeps_only_real_attachment_links() {
		$customer = $this->make_contact( [ 'type' => 'customer' ] );
		$invoice  = $this->raise_invoice(
			$customer,
			[
				'attachments' => [
					'https://example.org/uploads/contract.pdf',
					'javascript:alert(1)',
					'data:text/html,<script>alert(1)</script>',
					[ 'nested' => 'value' ],
				],
			]
		);

		global $wpdb;

		$stored = maybe_unserialize(
			$wpdb->get_var( $wpdb->prepare( "SELECT attachments FROM {$wpdb->prefix}erp_acct_invoices WHERE voucher_no = %d", $invoice ) )
		);

		$this->assertSame( [ 'https://example.org/uploads/contract.pdf' ], array_values( (array) $stored ) );
	}

	public function test_attachment_list_helper_drops_anything_that_is_not_a_web_link() {
		$this->assertSame(
			[ 'https://example.org/a.pdf', 'http://example.org/b.png' ],
			array_values(
				erp_acct_sanitize_attachments(
					[
						'https://example.org/a.pdf',
						'http://example.org/b.png',
						'javascript:alert(1)',
						'data:text/html;base64,PHNjcmlwdD4=',
						'file:///etc/passwd',
						'ftp://example.org/c.zip',
						'/etc/passwd',
						'../../wp-config.php',
						'//example.org/protocol-relative.pdf',
						new stdClass(),
						[ 'x' ],
						'',
					]
				)
			)
		);
		$this->assertSame( [], erp_acct_sanitize_attachments( 'not-a-list' ) );
		$this->assertSame( [], erp_acct_sanitize_attachments( null ) );
	}

	public function test_built_in_account_cannot_be_deleted() {
		global $wpdb;

		$system = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}erp_acct_ledgers WHERE `system` = 1 ORDER BY id LIMIT 1" );
		$this->assertNotEmpty( $system, 'no built-in ledger seeded' );

		$reply = $this->rest( 'DELETE', self::BASE . '/ledgers/' . $system );

		$this->assertSame( 400, $reply->get_status() );
		$this->assertSame( 'rest_ledger_in_use', $reply->get_data()['code'] );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_ledgers WHERE id = %d", $system ) ) );
	}

	public function test_account_with_entries_cannot_be_deleted_but_an_unused_one_can() {
		global $wpdb;

		$used   = $this->new_ledger();
		$unused = $this->new_ledger();
		$other  = $this->new_ledger();

		$journal = $this->rest(
			'POST',
			self::BASE . '/journals',
			[
				'trn_date'    => gmdate( 'Y-m-d' ),
				'date'        => gmdate( 'Y-m-d' ),
				'ref'         => 'ADJ-1',
				'particulars' => 'Year end adjustment',
				'type'        => 'journal',
				'attachments' => [],
				'line_items'  => [
					[
						'ledger_id'   => $used,
						'particulars' => 'dr',
						'debit'       => 10,
						'credit'      => 0,
					],
					[
						'ledger_id'   => $other,
						'particulars' => 'cr',
						'debit'       => 0,
						'credit'      => 10,
					],
				],
			]
		);

		$this->assertContains( $journal->get_status(), [ 200, 201 ], wp_json_encode( $journal->get_data() ) );

		$refused = $this->rest( 'DELETE', self::BASE . '/ledgers/' . $used );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'rest_ledger_in_use', $refused->get_data()['code'] );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_ledgers WHERE id = %d", $used ) ) );

		$this->assertSame( 204, $this->rest( 'DELETE', self::BASE . '/ledgers/' . $unused )->get_status() );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_ledgers WHERE id = %d", $unused ) ) );
	}

	/**
	 * A journal line as the journal screen sends it.
	 */
	private function journal_with( array $lines ) {
		return $this->rest(
			'POST',
			self::BASE . '/journals',
			[
				'trn_date'    => gmdate( 'Y-m-d' ),
				'date'        => gmdate( 'Y-m-d' ),
				'ref'         => 'ADJ-2',
				'particulars' => 'Month end adjustment',
				'type'        => 'journal',
				'attachments' => [],
				'line_items'  => $lines,
			]
		);
	}

	public function test_journal_with_a_line_that_names_no_real_account_is_refused() {
		global $wpdb;

		$cash   = $this->new_ledger();
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_ledger_details" );

		$cases = [
			'account sent as an object' => [ 'id' => $cash ],
			'account that does not exist' => 99999999,
			'no account at all'         => null,
		];

		foreach ( $cases as $label => $ledger ) {
			$reply = $this->journal_with(
				[
					[
						'ledger_id'   => $ledger,
						'particulars' => 'dr',
						'debit'       => 10,
						'credit'      => 0,
					],
					[
						'ledger_id'   => $cash,
						'particulars' => 'cr',
						'debit'       => 0,
						'credit'      => 10,
					],
				]
			);

			$this->assertSame( 400, $reply->get_status(), $label );
			$this->assertSame( 'rest_journal_invalid_ledger', $reply->get_data()['code'], $label );
		}

		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_ledger_details" ), 'nothing was posted' );
	}

	public function test_journal_that_does_not_balance_or_has_negative_amounts_is_refused() {
		global $wpdb;

		$a      = $this->new_ledger();
		$b      = $this->new_ledger();
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_journals" );

		$line = function ( $ledger, $debit, $credit ) {
			return [
				'ledger_id'   => $ledger,
				'particulars' => 'line',
				'debit'       => $debit,
				'credit'      => $credit,
			];
		};

		$unbalanced = $this->journal_with( [ $line( $a, 100, 0 ), $line( $b, 0, 40 ) ] );
		$this->assertSame( 400, $unbalanced->get_status() );
		$this->assertSame( 'rest_journal_unbalanced', $unbalanced->get_data()['code'] );

		$negative = $this->journal_with( [ $line( $a, -50, 0 ), $line( $b, 0, -50 ) ] );
		$this->assertSame( 400, $negative->get_status() );
		$this->assertSame( 'rest_journal_invalid_amount', $negative->get_data()['code'] );

		$empty = $this->journal_with( [] );
		$this->assertSame( 400, $empty->get_status() );

		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}erp_acct_journals" ), 'no journal was filed' );

		$balanced = $this->journal_with( [ $line( $a, 75.5, 0 ), $line( $b, 0, 75.5 ) ] );
		$this->assertContains( $balanced->get_status(), [ 200, 201 ], wp_json_encode( $balanced->get_data() ) );
	}

	public function test_deleting_an_unknown_account_is_not_found() {
		$this->assertSame( 404, $this->rest( 'DELETE', self::BASE . '/ledgers/99999999' )->get_status() );
	}

	public function test_account_name_is_stored_as_plain_text() {
		global $wpdb;

		$reply = $this->rest(
			'POST',
			self::BASE . '/ledgers',
			[
				'chart_id' => 5,
				'name'     => 'Travel <script>alert(1)</script><b>costs</b>',
				'code'     => '88123',
			]
		);

		$name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_ledgers WHERE id = %d", $reply->get_data()['id'] ) );

		$this->assertStringNotContainsString( '<', $name );
		$this->assertStringContainsString( 'Travel', $name );
	}

	public function test_transfer_needs_two_different_accounts_and_a_positive_amount() {
		$from = $this->new_ledger( 7 );
		$to   = $this->new_ledger( 7 );

		$base = [
			'from_account_id' => $from,
			'to_account_id'   => $to,
			'amount'          => 25,
			'date'            => gmdate( 'Y-m-d' ),
			'particulars'     => 'Petty cash top-up',
		];

		$before = $this->last_voucher();

		$same     = $this->rest( 'POST', self::BASE . '/accounts/transfer', array_merge( $base, [ 'to_account_id' => $from ] ) );
		$zero     = $this->rest( 'POST', self::BASE . '/accounts/transfer', array_merge( $base, [ 'amount' => 0 ] ) );
		$negative = $this->rest( 'POST', self::BASE . '/accounts/transfer', array_merge( $base, [ 'amount' => -500 ] ) );

		$this->assertSame( 400, $same->get_status() );
		$this->assertSame( 400, $zero->get_status() );
		$this->assertSame( 400, $negative->get_status() );
		$this->assertSame( $before, $this->last_voucher(), 'a refused transfer still took a voucher number' );
	}

	public function test_non_accounting_staff_are_kept_out_of_the_books() {
		$customer = $this->make_contact( [ 'type' => 'customer' ] );
		$invoice  = $this->raise_invoice( $customer );
		$ledger   = $this->new_ledger();

		foreach ( [ [ 'employee' ], [ 'erp_crm_agent' ], [ 'erp_hr_manager' ] ] as $roles ) {
			$this->act_as_role( $roles );

			$label = implode( ',', $roles );

			$this->assertSame( 403, $this->rest( 'GET', self::BASE . '/customers/' . $customer )->get_status(), $label );
			$this->assertSame( 403, $this->rest( 'GET', self::BASE . '/invoices' )->get_status(), $label );
			$this->assertSame( 403, $this->rest( 'POST', self::BASE . '/invoices/' . $invoice . '/void' )->get_status(), $label );
			$this->assertSame( 403, $this->rest( 'DELETE', self::BASE . '/ledgers/' . $ledger )->get_status(), $label );
			$this->assertSame(
				403,
				$this->rest(
					'POST',
					self::BASE . '/accounts/transfer',
					[
						'from_account_id' => 1,
						'to_account_id'   => 2,
						'amount'          => 5,
						'date'            => gmdate( 'Y-m-d' ),
					]
				)->get_status(),
				$label
			);
		}

		$this->assertNotSame( 8, $this->status_of( 'erp_acct_invoices', $invoice ) );

		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->rest( 'GET', self::BASE . '/invoices' )->get_status() );
	}
}

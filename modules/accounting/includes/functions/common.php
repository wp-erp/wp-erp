<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

/**
 * Store one uploaded accounting attachment
 *
 * The file lands in the public uploads directory, so it gets a name that
 * cannot be guessed, and the server path is kept out of what is returned.
 *
 * @param array $file One entry in the shape of $_FILES
 *
 * @return array `url` and `type`, or `error`
 */
function erp_acct_store_attachment( $file ) {
    if ( ! function_exists( 'wp_handle_upload' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }

    $moved = wp_handle_upload(
        $file,
        [
            'test_form'                => false,
            'unique_filename_callback' => function ( $dir, $name, $ext ) {
                $base = sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) );

                return strtolower( wp_generate_password( 20, false ) ) . '-' . $base . $ext;
            },
        ]
    );

    unset( $moved['file'] );

    return $moved;
}

/**
 * Check that a voucher is of the kind a route works on, and may still be changed
 *
 * The edit and void routes take a voucher number. Without this, the void
 * route of one document type removed the ledger entries of any other type,
 * and a voided document could be edited back into the books.
 *
 * @param int      $voucher_no
 * @param string[] $types  Voucher types the route is for
 * @param string   $action 'edit' or 'void'
 *
 * @return true|WP_Error
 */
function erp_acct_guard_voucher( $voucher_no, $types, $action = 'edit' ) {
    global $wpdb;

    $voucher_no = absint( $voucher_no );
    $type       = erp_acct_get_transaction_type( $voucher_no );

    if ( empty( $type ) || ! in_array( $type, (array) $types, true ) ) {
        return new WP_Error( 'rest_trn_invalid_id', __( 'Invalid resource id.', 'erp' ), [ 'status' => 404 ] );
    }

    $tables = [
        'invoice'              => 'erp_acct_invoices',
        'payment'              => 'erp_acct_invoice_receipts',
        'return_payment'       => 'erp_acct_invoice_receipts',
        'bill'                 => 'erp_acct_bills',
        'pay_bill'             => 'erp_acct_pay_bill',
        'expense'              => 'erp_acct_expenses',
        'check'                => 'erp_acct_expenses',
        'purchase'             => 'erp_acct_purchase',
        'pay_purchase'         => 'erp_acct_pay_purchase',
        'receive_pay_purchase' => 'erp_acct_pay_purchase',
    ];

    if ( isset( $tables[ $type ] ) ) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name comes from the fixed list above.
        $status = (int) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}{$tables[ $type ]} WHERE voucher_no = %d", $voucher_no ) );

        // 8 is "void"
        if ( 8 === $status ) {
            return new WP_Error(
                'rest_trn_void',
                'void' === $action ? __( 'This transaction is already void.', 'erp' ) : __( 'A void transaction cannot be edited.', 'erp' ),
                [ 'status' => 400 ]
            );
        }
    }

    return true;
}

/**
 * Keep only attachment links that are plain http(s) URLs
 *
 * The list comes back from the browser and each entry is later printed as a
 * link, so anything else (a javascript: URL, for one) is dropped.
 *
 * @param mixed $attachments
 *
 * @return array
 */
function erp_acct_sanitize_attachments( $attachments ) {
    // Already serialised by an earlier step. Never revive objects from it.
    if ( is_string( $attachments ) && is_serialized( $attachments ) ) {
        $attachments = @unserialize( trim( $attachments ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
    }

    if ( empty( $attachments ) || ! is_array( $attachments ) ) {
        return [];
    }

    $clean = [];

    foreach ( $attachments as $attachment ) {
        // esc_url_raw() lets relative paths through, so ask for the scheme first.
        $url = is_string( $attachment ) && preg_match( '#^https?://#i', trim( $attachment ) )
            ? esc_url_raw( trim( $attachment ), [ 'http', 'https' ] )
            : '';

        if ( '' !== $url ) {
            $clean[] = $url;
        }
    }

    return $clean;
}

/**
 * Upload attachments
 *
 * @return array
 */
function erp_acct_upload_attachments( $files ) {
    $movefiles = [];

    if ( empty( $files['name'] ) || ! is_array( $files['name'] ) ) {
        return $movefiles;
    }

    for ( $i = 0; $i < count( $files['name'] ); $i++ ) {
        $movefiles[] = erp_acct_store_attachment(
            [
                'name'     => sanitize_file_name( wp_unslash( $files['name'][ $i ] ) ),
                'type'     => $files['type'][ $i ],
                'tmp_name' => $files['tmp_name'][ $i ],
                'error'    => $files['error'][ $i ],
                'size'     => $files['size'][ $i ],
            ]
        );
    }

    return $movefiles;
}

/**
 * Get payable data for given month
 *
 * @param $from
 * @param $to
 *
 * @return array|object|null
 */
function erp_acct_get_payables( $from, $to ) {
    global $wpdb;

    $from_date = gmdate( 'Y-m-d', strtotime( $from ) );
    $to_date   = gmdate( 'Y-m-d', strtotime( $to ) );
    
    $purchase_results = $wpdb->get_results( $wpdb->prepare(
        "Select voucher_no, SUM(ad.debit - ad.credit) as due, due_date
        FROM {$wpdb->prefix}erp_acct_purchase LEFT JOIN {$wpdb->prefix}erp_acct_purchase_account_details as ad
        ON ad.purchase_no = voucher_no  where due_date
        BETWEEN %s and %s Group BY voucher_no Having due < 0 ",
        $from_date,
        $to_date
    ), ARRAY_A );

    $bill_results = $wpdb->get_results( $wpdb->prepare(
        "Select voucher_no, SUM(ad.debit - ad.credit) as due, due_date
        FROM {$wpdb->prefix}erp_acct_bills LEFT JOIN {$wpdb->prefix}erp_acct_bill_account_details as ad
        ON ad.bill_no = voucher_no  where due_date
        BETWEEN %s and %s Group BY voucher_no Having due < 0",
        $from_date,
        $to_date
    ), ARRAY_A );

    if ( ! empty( $purchase_results ) && ! empty( $bill_results ) ) {
        return array_merge( $bill_results, $purchase_results );
    }

    if ( empty( $bill_results ) ) {
        return $purchase_results;
    }

    if ( empty( $purchase_results ) ) {
        return $bill_results;
    }
}

/**
 * Get Payable overview data
 *
 * @return array
 */
function erp_acct_get_payables_overview() {
    // get dates till coming 90 days
    $from_date = gmdate( 'Y-m-d' );
    $to_date   = gmdate( 'Y-m-d', strtotime( '+90 day', strtotime( $from_date ) ) );

    $data   = [];
    $amount = [
        'first'  => 0,
        'second' => 0,
        'third'  => 0,
    ];

    $result = erp_acct_get_payables( $from_date, $to_date );

    if ( ! empty( $result ) ) {
        $from_date = new DateTime( $from_date );

        foreach ( $result as $item_data ) {
            $item  = (object) $item_data;
            $later = new DateTime( $item->due_date );
            $diff  = $later->diff( $from_date )->format( '%a' );

            //segment by date difference
            switch ( $diff ) {
                case 0 === $diff:
                    $data['first'][] = $item_data;
                    $amount['first'] = $amount['first'] + abs( $item->due );
                    break;

                case $diff <= 30:
                    $data['first'][] = $item_data;
                    $amount['first'] = $amount['first'] + abs( $item->due );
                    break;

                case $diff <= 60:
                    $data['second'][] = $item_data;
                    $amount['second'] = $amount['second'] + abs( $item->due );
                    break;

                case $diff <= 90:
                    $data['third'][] = $item_data;
                    $amount['third'] = $amount['third'] + abs( $item->due );
                    break;

                default:
            }
        }
    }

    return [
        'data'   => $data,
        'amount' => $amount,
    ];
}

/**
 * Insert check data
 *
 * @param array $check_data
 *
 * @return void
 */
function erp_acct_insert_check_data( $check_data ) {
    global $wpdb;

    $wpdb->insert(
        $wpdb->prefix . 'erp_acct_expense_checks',
        [
            'trn_no'       => $check_data['voucher_no'],
            'check_no'     => $check_data['check_no'],
            'voucher_type' => $check_data['voucher_type'],
            'amount'       => $check_data['amount'],
            'bank'         => $check_data['bank'],
            'name'         => $check_data['name'],
            'pay_to'       => $check_data['pay_to'],
            'created_at'   => $check_data['created_at'],
            'created_by'   => $check_data['created_by'],
            'updated_at'   => $check_data['updated_at'],
            'updated_by'   => $check_data['updated_by'],
        ]
    );
}

/**
 * Update check data
 *
 * @param array $check_data
 * @param $check_no
 *
 * @return void
 */
function erp_acct_update_check_data( $check_data, $check_no ) {
    global $wpdb;

    $wpdb->insert(
        $wpdb->prefix . 'erp_acct_expense_checks',
        [
            'trn_no'       => $check_data['voucher_no'],
            'voucher_type' => $check_data['voucher_type'],
            'amount'       => $check_data['amount'],
            'bank'         => $check_data['bank'],
            'name'         => $check_data['name'],
            'pay_to'       => $check_data['pay_to'],
            'created_at'   => $check_data['created_at'],
            'created_by'   => $check_data['created_by'],
            'updated_at'   => $check_data['updated_at'],
            'updated_by'   => $check_data['updated_by'],
        ],
        [
            'check_no' => $check_no,
        ]
    );
}

/**
 * Get people name, email by id
 *
 * @param $people_id
 *
 * @return array
 */
function erp_acct_get_people_info_by_id( $people_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT first_name, last_name, email FROM {$wpdb->prefix}erp_peoples WHERE id = %d LIMIT 1", $people_id ) );

    return $row;
}

/**
 * Get ledger name, slug by id
 *
 * @param $ledger_id
 *
 * @return array
 */
function erp_acct_get_ledger_by_id( $ledger_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name, slug, code FROM {$wpdb->prefix}erp_acct_ledgers WHERE id = %d LIMIT 1", $ledger_id ) );

    return $row;
}

/**
 * Get sing ledger row data by id, slug or code
 *
 * @since 1.6.3
 *
 * @param $field string id, code or slug field name to search by
 * @param $value string $field value to search
 *
 * @return array
 */
function erp_acct_get_ledger_by( $field = 'id', $value = '' ) {
    global $wpdb;

    $field = sanitize_text_field( $field );
    // validate fields
    if ( ! in_array( $field, [ 'id', 'code', 'slug' ] ) ) {
        return null;
    }

    if ( empty( $value ) ) {
        return null;
    }

    return $wpdb->get_row(
        $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}erp_acct_ledgers WHERE $field = %s LIMIT 1", $value ),
        ARRAY_A
    );
}

/**
 * Get product type by id
 *
 * @param $product_type_id
 *
 * @return array
 */
function erp_acct_get_product_type_by_id( $product_type_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_product_types WHERE id = %d LIMIT 1", $product_type_id ) );

    return $row;
}

/**
 * Get product category by id
 *
 * @param $cat_id
 *
 * @return array
 */
function erp_acct_get_product_category_by_id( $cat_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_product_categories WHERE id = %d LIMIT 1", $cat_id ) );

    return $row;
}

/**
 * Get tax agency name by id
 *
 * @param $agency_id
 *
 * @return array
 */
function erp_acct_get_tax_agency_by_id( $agency_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_tax_agencies WHERE id = %d LIMIT 1", $agency_id ) );

    return $row->name;
}

/**
 * Get tax category by id
 *
 * @param $cat_id
 *
 * @return array
 */
function erp_acct_get_tax_category_by_id( $cat_id ) {
    global $wpdb;

    if ( null !== $cat_id ) {
        return $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_tax_categories WHERE id = %d", $cat_id ) );
    }

    return '';
}

/**
 * Get transaction status by id
 *
 * @param $trn_id
 *
 * @return string
 */
function erp_acct_get_trn_status_by_id( $trn_id ) {
    global $wpdb;

    if ( ! $trn_id ) {
        return 'pending';
    }

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT type_name FROM {$wpdb->prefix}erp_acct_trn_status_types WHERE id = %d", $trn_id ) );

    return ucfirst( str_replace( '_', ' ', $row->type_name ) );
}

/**
 * Get payment method by id
 *
 * @param $trn_id
 *
 * @return array
 */
function erp_acct_get_payment_method_by_id( $method_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_payment_methods WHERE id = %d LIMIT 1", $method_id ) );

    return $row;
}

/**
 * Get payment method by id
 *
 * @param $trn_id
 *
 * @return string
 */
function erp_acct_get_payment_method_name_by_id( $method_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_payment_methods WHERE id = %d LIMIT 1", $method_id ) );

    return $row->name;
}

/**
 * Get check transaction type by id
 *
 * @param $trn_id
 *
 * @return array
 */
function erp_acct_get_check_trn_type_by_id( $trn_type_id ) {
    global $wpdb;

    $row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}erp_acct_check_trn_tables WHERE id = %d LIMIT 1", $trn_type_id ) );

    return $row;
}

/**
 * Retrieves tax category with agency
 *
 * @since 1.10.0
 *
 * @param int $tax_id
 * @param int $tax_cat_id
 *
 * @return array
 */
function erp_acct_get_tax_rate_with_agency( $tax_id, $tax_cat_id ) {
    global $wpdb;

    return $wpdb->get_results(
        $wpdb->prepare(
            "SELECT agency_id, tax_rate
            FROM {$wpdb->prefix}erp_acct_tax_cat_agency
            where tax_id = %d and tax_cat_id = %d",
            [ $tax_id, $tax_cat_id ]
        ),
        ARRAY_A
    );
}

/**
 * Retrieves agency wise tax rate for invoice items
 *
 * @since 1.10.0
 *
 * @param int|string $invoice_details_id
 *
 * @return array
 */
function erp_acct_get_invoice_items_agency_wise_tax_rate( $invoice_details_id ) {
    global $wpdb;

    $result = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT agency_id, tax_rate
            FROM {$wpdb->prefix}erp_acct_invoice_details_tax
            WHERE invoice_details_id = %d",
            $invoice_details_id
        ),
        ARRAY_A
    );

    return ! empty( $result ) && ! is_wp_error( $result ) ? $result : [];
}

/**
 * Get Accounting Quick Access Menus
 *
 * @return array
 */
function erp_acct_quick_access_menu() {
    $menus = [
        'invoice'         => [
            'title' => __( 'Invoice', 'erp' ),
            'slug'  => 'invoice',
            'url'   => 'invoices/new',
        ],
        'estimate'        => [
            'title' => __( 'Estimate', 'erp' ),
            'slug'  => 'estimate',
            'url'   => 'estimates/new',
        ],
        'rec_payment'     => [
            'title' => __( 'Receive Payment', 'erp' ),
            'slug'  => 'payment',
            'url'   => 'payments/new',
        ],
        'bill'            => [
            'title' => __( 'Bill', 'erp' ),
            'slug'  => 'bill',
            'url'   => 'bills/new',
        ],
        'pay_bill'        => [
            'title' => __( 'Pay Bill', 'erp' ),
            'slug'  => 'pay_bill',
            'url'   => 'pay-bills/new',
        ],
        'purchase-order'  => [
            'title' => __( 'Purchase Order', 'erp' ),
            'slug'  => 'purchase-orders',
            'url'   => 'purchase-orders/new',
        ],
        'purchase'        => [
            'title' => __( 'Purchase', 'erp' ),
            'slug'  => 'purchase',
            'url'   => 'purchases/new',
        ],
        'pay_purchase'    => [
            'title' => __( 'Pay Purchase', 'erp' ),
            'slug'  => 'pay_purchase',
            'url'   => 'pay-purchases/new',
        ],
        'expense'         => [
            'title' => __( 'Expense', 'erp' ),
            'slug'  => 'expense',
            'url'   => 'expenses/new',
        ],
        'check'           => [
            'title' => __( 'Check', 'erp' ),
            'slug'  => 'check',
            'url'   => 'checks/new',
        ],
        'journal'         => [
            'title' => __( 'Journal', 'erp' ),
            'slug'  => 'journal',
            'url'   => 'transactions/journals/new',
        ],
        'tax_rate'        => [
            'title' => __( 'Tax Payment', 'erp' ),
            'slug'  => 'pay_tax',
            'url'   => 'settings/pay-tax',
        ],
        'opening_balance' => [
            'title' => __( 'Opening Balance', 'erp' ),
            'slug'  => 'opening_balance',
            'url'   => 'opening-balance',
        ],
    ];

    return apply_filters( 'erp_acct_quick_menu', $menus );
}

/**
 * Change a string to slug
 */
function slugify( $str ) {
    // replace non letter or digits by _
    $str = preg_replace( '~[^\pL\d]+~u', '_', $str );

    return strtolower( $str );
}

/**
 * Check voucher edit state
 *
 * @param int $id
 *
 * @return bool
 */
function erp_acct_check_voucher_edit_state( $id ) {
    global $wpdb;

    $res = $wpdb->get_var( $wpdb->prepare( "SELECT editable FROM {$wpdb->prefix}erp_acct_voucher_no WHERE id = %d", $id ) );

    return ! empty( $res ) ? true : false;
}

/**
 * Check if people exists in given types
 *
 * @since 1.8.4
 *
 * @param string $email
 * @param array $types
 *
 * @return bool
 */
function erp_acct_exist_people( $email, $types = [] ) {
    $people = erp_get_people_by( 'email', $email );

    // this $email belongs to nobody
    if ( ! $people || is_wp_error( $people ) || empty( $people->types ) ) {
        return false;
    }

    if ( empty( $types ) ) {
        $types = [ 'customer', 'vendor' ];
    }

    foreach ( $types as $type ) {
        if ( in_array( $type, (array) $people->types, true ) ) {
            return $type;
        }
    }

    return false;
}

/**
 * Get transaction id by status slug
 *
 * @param string $slug
 *
 * @return int
 */
function erp_acct_trn_status_by_id( $slug ) {
    global $wpdb;

    return $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}erp_acct_trn_status_types WHERE slug = %s", $slug ) );
}

/**
 * Get all transaction statuses
 *
 * @return array
 */
function erp_acct_get_all_trn_statuses() {
    global $wpdb;

    return $wpdb->get_results( "SELECT id,type_name as name, slug FROM {$wpdb->prefix}erp_acct_trn_status_types", ARRAY_A );
}

add_action( 'erp_people_created', 'erp_acct_customer_create_from_crm', 10, 3 );

/**
 * Auto create customer when creating CRM contact/company
 *
 * @since 1.2.7
 * @since 1.10.3 Removed an unused parameter $customer
 *
 * @param int|string $customer_id ID of the people that has been created
 * @param array      $data        Data of the newly created people
 * @param string     $people_type Type of the newly created people
 *
 * @return void
 */
function erp_acct_customer_create_from_crm( $customer_id, $data, $people_type ) {
    if ( 'contact' === $people_type || 'company' === $people_type ) {
        $customer_auto_import = (int) erp_get_option( 'customer_auto_import', false, 0 );
        $crm_user_type        = erp_get_option( 'crm_user_type', false, [] ); // Contact or Company
        // Check whether the email already exists in Accounting
        $exists_people = erp_acct_exist_people( $data['email'], [ 'customer', 'vendor' ] );

        if ( ! $exists_people && $customer_auto_import && count( $crm_user_type ) ) {
            // No need to add WordPress `user id` again
            // `user id` already added when contact is created
            $data['is_wp_user'] = false;
            $data['wp_user_id'] = '';
            $data['people_id']  = $customer_id;
            $data['type']       = 'customer';

            erp_convert_to_people( $data );
        }
    }
}

/**
 * Insert Payment/s data into "Bank Transaction Charge"
 *
 * @param array $payment_data
 *
 * @return mixed
 */
function erp_acct_insert_bank_transaction_charge_into_ledger( $payment_data ) {
    global $wpdb;

    if ( 1 === $payment_data['status'] || (isset( $payment_data['trn_by'] ) && 4 === $payment_data['trn_by']) ) {
        return;
    }

    // Insert amount in ledger_details
    // get ledger id of "Bank Transaction Charge"
    $ledger_data = erp_acct_get_ledger_by( 'slug', 'bank_transaction_charge' );

    if ( empty( $ledger_data ) ) {
        return;
    }

    $wpdb->insert(
        $wpdb->prefix . 'erp_acct_ledger_details',
        array(
            'ledger_id'   => $ledger_data['id'],
            'trn_no'      => $payment_data['voucher_no'],
            'particulars' => $payment_data['particulars'],
            'debit'       => $payment_data['bank_trn_charge'],
            'credit'      => 0,
            'trn_date'    => $payment_data['trn_date'],
            'created_at'  => $payment_data['created_at'],
            'created_by'  => $payment_data['created_by'],
            'updated_at'  => $payment_data['updated_at'],
            'updated_by'  => $payment_data['updated_by'],
        )
    );

    $wpdb->insert(
        $wpdb->prefix . 'erp_acct_ledger_details',
        array(
            'ledger_id'   => $payment_data['trn_by_ledger_id'],
            'trn_no'      => $payment_data['voucher_no'],
            'particulars' => $payment_data['particulars'],
            'debit'       => 0,
            'credit'      => $payment_data['bank_trn_charge'],
            'trn_date'    => $payment_data['trn_date'],
            'created_at'  => $payment_data['created_at'],
            'created_by'  => $payment_data['created_by'],
            'updated_at'  => $payment_data['updated_at'],
            'updated_by'  => $payment_data['updated_by'],
        )
    );
}

/**
 * Sanitize the free-text particulars of transaction line items
 *
 * Bill lines send their particulars as `description`, the others as `particulars`.
 *
 * @since 1.17.12
 *
 * @param array $items
 *
 * @return array
 */
function erp_acct_sanitize_line_items_particulars( $items ) {
    if ( ! is_array( $items ) ) {
        return $items;
    }

    foreach ( $items as $key => $item ) {
        if ( ! is_array( $item ) ) {
            continue;
        }

        foreach ( [ 'particulars', 'description' ] as $field ) {
            if ( isset( $item[ $field ] ) ) {
                $items[ $key ][ $field ] = sanitize_textarea_field( $item[ $field ] );
            }
        }
    }

    return $items;
}

/**
 * Build the body of an ORDER BY clause for an accounting list query.
 *
 * Column names and directions cannot be bound with `$wpdb->prepare()`: a
 * `%s` placeholder turns them into string literals, which sort nothing (and
 * a LIMIT bound the same way is silently dropped). Only a real column of
 * `$table` is accepted, falling back to `$default`, and only ASC or DESC.
 *
 * @since 1.18.0
 *
 * @param string $orderby Requested column, optionally prefixed with `$alias.`.
 * @param string $order   ASC or DESC (anything else is DESC).
 * @param string $table   Full table name.
 * @param string $default Column used when `$orderby` is not a column of `$table`.
 * @param string $alias   Table alias used in the query, if any.
 *
 * @return string
 */
function erp_acct_sql_order_by( $orderby, $order, $table, $default = 'id', $alias = '' ) {
    global $wpdb;

    static $columns = [];

    if ( ! isset( $columns[ $table ] ) ) {
        $columns[ $table ] = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    $orderby = (string) $orderby;

    if ( $alias && 0 === strpos( $orderby, $alias . '.' ) ) {
        $orderby = substr( $orderby, strlen( $alias ) + 1 );
    }

    if ( ! in_array( $orderby, $columns[ $table ], true ) ) {
        $orderby = $default;
    }

    $order = 'ASC' === strtoupper( (string) $order ) ? 'ASC' : 'DESC';

    return ( $alias ? $alias . '.' : '' ) . "`{$orderby}` {$order}";
}

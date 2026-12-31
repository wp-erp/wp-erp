<?php
/**
 * This is a file for peoples API
 *
 * Across the WP-ERP ecosystem, we will need various type of users who are not
 * actually WordPress users. In CRM, Accounting and many other parts, we will
 * need customers, clients, companies, vendors and many such type of users. This
 * is basically a unified way of letting every other components to use the same
 * functionality.
 *
 * Also we are taking advantange of WordPress metadata API to handle various
 * unknown types of data using the meta_key/meta_value system.
 */

/**
 * Get all peoples
 *
 * @since 1.0
 * @since 1.1.14 Add `post_where_queries`
 * @since 1.2.2  Use `erpadvancefilter` filter for $arg['s'] filter
 *
 * @param $args array
 *
 * @return array
 */
function erp_get_peoples( $args = [] ) {
    global $wpdb;

    $defaults = [
        'type'       => 'all',
        'number'     => 20,
        'offset'     => 0,
        'orderby'    => 'id',
        'order'      => 'DESC',
        'trashed'    => false,
        'meta_query' => [],
        'count'      => false,
        'life_stage' => '',
        'include'    => [],
        'exclude'    => [],
        's'          => '',
        'no_object'  => false,
    ];

    $args                 = wp_parse_args( $args, $defaults );
    $args['crm_agent_id'] = false;

    if ( erp_is_module_active( 'crm' ) ) {
        $args['crm_agent_id'] = ( ! erp_crm_is_current_user_manager() && erp_crm_is_current_user_crm_agent() ) ? get_current_user_id() : false;
    }

    $people_type  = is_array( $args['type'] ) ? implode( '-', $args['type'] )       : $args['type'];
    $last_changed = erp_cache_get_last_changed( 'crm', 'people' );
    $cache_key    = 'erp-people-' . $people_type . '-' . md5( serialize( $args ) ).": $last_changed";
    $items        = wp_cache_get( $cache_key, 'erp' );
    $pep_tb       = $wpdb->prefix . 'erp_peoples';
    $pepmeta_tb   = $wpdb->prefix . 'erp_peoplemeta';
    $types_tb     = $wpdb->prefix . 'erp_people_types';
    $type_rel_tb  = $wpdb->prefix . 'erp_people_type_relations';

    if ( false === $items ) {
        extract( $args );

        // Whitelist allowed orderby columns to prevent SQL injection
        $allowed_orderby = [
            'id',
            'user_id',
            'first_name',
            'last_name',
            'company',
            'email',
            'phone',
            'mobile',
            'other',
            'website',
            'fax',
            'notes',
            'street_1',
            'street_2',
            'city',
            'state',
            'postal_code',
            'country',
            'currency',
            'life_stage',
            'contact_owner',
            'hash',
            'created_by',
            'created',
        ];

        if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
            $orderby = 'id';
        }

        // Whitelist allowed order directions to prevent SQL injection
        $order = strtoupper( $order );
        if ( ! in_array( $order, [ 'ASC', 'DESC' ], true ) ) {
            $order = 'DESC';
        }

        $sql         = [];
        $trashed_sql = $trashed ? '`deleted_at` is not null' : '`deleted_at` is null';

        if ( is_array( $type ) ) {
            $type_sql = "and `name` IN ( '" . implode( "','", esc_sql( $type ) ) . "' )";
        } else {
            $type_sql = ( $type !== 'all' ) ? "and `name` = '" . esc_sql( $type ) . "'" : '';
        }

        $wrapper_select = 'SELECT people.*, ';

        $sql['select'][] = "GROUP_CONCAT( DISTINCT t.name SEPARATOR ',') AS types";
        $sql['join'][]   = "LEFT JOIN $type_rel_tb AS r ON people.id = r.people_id LEFT JOIN $types_tb AS t ON r.people_types_id = t.id";
        $sql_from_tb     = "FROM $pep_tb AS people";
        $sql_people_type = "where ( select count(*) from $types_tb
            inner join  $type_rel_tb
                on $types_tb.`id` = $type_rel_tb.`people_types_id`
                where $type_rel_tb.`people_id` = people.`id` $type_sql and $trashed_sql
          ) >= 1";
        $sql['where']    = [ '' ];

        $sql_group_by = 'GROUP BY `people`.`id`';
        $sql_order_by = "ORDER BY $orderby $order";

        // Check if want all data without any pagination
        $sql_limit = ( $number != '-1' && ! $count ) ? $wpdb->prepare( "LIMIT %d OFFSET %d", $number, $offset ) : '';

        if ( $meta_query ) {
            $sql['join'][] = "LEFT JOIN $pepmeta_tb as people_meta on people.id = people_meta.`erp_people_id`";

            $meta_key   = isset( $meta_query['meta_key'] ) ? $meta_query['meta_key'] : '';
            $meta_value = isset( $meta_query['meta_value'] ) ? $meta_query['meta_value'] : '';
            $compare    = isset( $meta_query['compare'] ) ? $meta_query['compare'] : '=';

            $sql['where'][] = $wpdb->prepare( 'AND people_meta.meta_key = %s and people_meta.meta_value = %s', $meta_key, $meta_value );
        }

        if ( ! empty( $life_stage ) ) {
            $sql['where'][] = $wpdb->prepare( "AND people.life_stage = %s", $life_stage );
        }

        if ( ! empty( $contact_owner ) ) {
            $sql['where'][] = $wpdb->prepare( "AND people.contact_owner = %d", $contact_owner );
        }

        if ( erp_is_module_active( 'crm' ) ) {
            if ( ! erp_crm_is_current_user_manager() && erp_crm_is_current_user_crm_agent() && apply_filters( 'erp_crm_limit_contacts_to_owner', true ) ) {
                $current_user_id = get_current_user_id();
                $sql['where'][]  = $wpdb->prepare( "AND people.contact_owner = %d", $current_user_id );
            }
        }

        // Check if the row want to search
        if ( ! empty( $s ) ) {
            $search_like = '%' . $wpdb->esc_like( $s ) . '%';
            $words       = explode( ' ', $s );

            if ( $type === 'contact' ) {
                $args['erpadvancefilter'] = 'first_name[]=~' . implode( '&or&first_name[]=~', $words )
                                            . '&or&last_name[]=~' . implode( '&or&last_name[]=~', $words )
                                            . '&or&email[]=~' . implode( '&or&email[]=~', $words );
            } elseif ( $type === 'company' ) {
                $args['erpadvancefilter'] = 'company[]=~' . implode( '&or&company[]=~', $words )
                                            . '&or&email[]=~' . implode( '&or&email[]=~', $words );
            } elseif ( is_array( $type ) ) {
                $sql['where'][] = $wpdb->prepare(
                    'AND ( people.first_name LIKE %s OR people.last_name LIKE %s )',
                    [ $search_like, $search_like ]
                );
            } elseif ( $type === 'customer' || $type === 'vendor' ) {
                if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
                    if ( $type === 'customer' ) {
                        $sql['where'][] = $wpdb->prepare(
                            'AND ( people.first_name LIKE %s OR people.last_name LIKE %s )',
                            [ $search_like, $search_like ]
                        );
                    } else {
                        $sql['where'][] = $wpdb->prepare( 'AND ( people.company ) LIKE %s', [ $search_like ] );
                    }
                } else {
                    $sql['where'][] = $wpdb->prepare(
                        'AND ( people.first_name LIKE %s OR people.last_name LIKE %s OR people.email LIKE %s OR people.company LIKE %s )',
                        [ $search_like, $search_like, $search_like, $search_like ]
                    );
                }
            }
        }

        // Check if args count true, then return total count customer according to above filter
        if ( $count ) {
            $sql_order_by   = '';
            $sql_group_by   = '';
            $wrapper_select = 'SELECT COUNT( DISTINCT people.id ) as total_number';
            unset( $sql['select'][0] );
        }

        $sql = apply_filters( 'erp_get_people_pre_query', $sql, $args );

        $post_where_queries = '';

        if ( ! empty( $sql['post_where_queries'] ) ) {
            $post_where_queries = 'AND ( 1 = 1 ' . implode( ' ', $sql['post_where_queries'] ) . ' )';
        }

        $final_query = $wrapper_select . ' '
            . implode( ' ', $sql['select'] ) . ' '
            . $sql_from_tb . ' '
            . implode( ' ', $sql['join'] ) . ' '
            . $sql_people_type . ' '
            . 'AND ( 1=1 '
            . implode( ' ', $sql['where'] ) . ' '
            . ' )'
            . $post_where_queries
            . $sql_group_by . ' '
            . $sql_order_by . ' '
            . $sql_limit;
        if ( $count ) {
            // Only filtered total count of people
            $items = $wpdb->get_var( apply_filters( 'erp_get_people_total_count_query', $final_query, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        } else {
            // Fetch results from people table
            $results = $wpdb->get_results( apply_filters( 'erp_get_people_total_query', $final_query, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            array_walk( $results, function ( &$results ) {
                $results['types'] = explode( ',', $results['types'] );
            } );

            $items = ( $no_object ) ? $results : erp_array_to_object( $results );
        }
        wp_cache_set( $cache_key, $items, 'erp' );
    }

    return $items;
}

/**
 * People data delete
 *
 * @since 1.0
 *
 * @param array $data
 *
 * @return void
 */
function erp_delete_people( $data = [] ) {
    if ( empty( $data['id'] ) ) {
        return new WP_Error( 'not-ids', __( 'No data found', 'erp' ) );
    }

    if ( empty( $data['type'] ) ) {
        return new WP_Error( 'not-types', __( 'No type found', 'erp' ) );
    }

    $people_ids = [];

    if ( is_array( $data['id'] ) ) {
        foreach ( $data['id'] as $key => $id ) {
            $people_ids[] = $id;
        }
    } elseif ( is_int( $data['id'] ) ) {
        $people_ids[] = $data['id'];
    }

    // still do we have any ids to delete?
    if ( ! $people_ids ) {
        return;
    }

    // seems like we got some
    foreach ( $people_ids as $people_id ) {
        do_action( 'erp_before_delete_people', $people_id, $data );

        if ( $data['hard'] ) {
            $people   = \WeDevs\ERP\Framework\Models\People::find( $people_id );
            $type_obj = \WeDevs\ERP\Framework\Models\PeopleTypes::name( $data['type'] )->first();
            $people->removeType( $type_obj );

            $types = wp_list_pluck( $people->types->toArray(), 'name' );

            if ( empty( $types ) ) {
                $people->delete();
                \WeDevs\ERP\Framework\Models\Peoplemeta::where( 'erp_people_id', $people_id )->delete();
                \WeDevs\ERP\CRM\Models\ContactSubscriber::where( 'user_id', $people_id )->delete();
            }
        } else {
            $people   = \WeDevs\ERP\Framework\Models\People::with( 'types' )->find( $people_id );
            $type_obj = \WeDevs\ERP\Framework\Models\PeopleTypes::name( $data['type'] )->first();

            if ( ! $people || ! $type_obj ) {
                continue;
            }

            $people->softDeleteType( $type_obj );
        }

        do_action( 'erp_after_delete_people', $people_id, $data );
        // e.g.: erp_acct_delete_customer, erp_acct_delete_vendor
        do_action( "erp_acct_delete_{$data['type']}", $data );
    }

    erp_crm_purge_cache( [ 'list' => 'people', 'type' => $data['type'] ] );
}

/**
 * People Restore
 *
 * @since 1.0
 *
 * @param array $data
 *
 * @return void
 */
function erp_restore_people( $data ) {
    if ( empty( $data['id'] ) ) {
        return new WP_Error( 'not-ids', __( 'No data found', 'erp' ) );
    }

    if ( empty( $data['type'] ) ) {
        return new WP_Error( 'not-types', __( 'No type found', 'erp' ) );
    }

    $people_ids = [];

    if ( is_array( $data['id'] ) ) {
        foreach ( $data['id'] as $key => $id ) {
            $people_ids[] = $id;
        }
    } elseif ( is_int( $data['id'] ) ) {
        $people_ids[] = $data['id'];
    }

    // still do we have any ids to delete?
    if ( ! $people_ids ) {
        return;
    }

    // seems like we got some
    foreach ( $people_ids as $people_id ) {
        do_action( 'erp_before_restoring_people', $people_id, $data );

        $people   = \WeDevs\ERP\Framework\Models\People::with( 'types' )->find( $people_id );
        $type_obj = \WeDevs\ERP\Framework\Models\PeopleTypes::name( $data['type'] )->first();
        $people->restore( $type_obj );

        do_action( 'erp_after_restoring_people', $people_id, $data );
    }

    erp_crm_purge_cache( [ 'list' => 'people', 'type' => $data['type'] ] );
}

/**
 * Get users as array
 *
 * @since 1.0
 *
 * @param array $args
 *
 * @return array
 */
function erp_get_peoples_array( $args = [] ) {
    $users   = [];
    $peoples = erp_get_peoples( $args );

    foreach ( $peoples as $user ) {
        $users[ $user->id ] = ( in_array( 'company', $user->types, true ) ) ? $user->company : $user->first_name . ' ' . $user->last_name;
    }

    return $users;
}

/**
 * Fetch people count from database
 *
 * @since 1.0
 *
 * @param string $type
 *
 * @return int
 */
function erp_get_peoples_count( $type = 'contact' ) {
    $cache_key = 'erp-people-count-' . $type;
    $count     = wp_cache_get( $cache_key, 'erp' );

    if ( false === $count ) {
        $count = WeDevs\ERP\Framework\Models\People::type( $type )->count();

        wp_cache_set( $cache_key, $count, 'erp' );
    }

    return intval( $count );
}

/**
 * Fetch a single people from database
 *
 * @since 1.0
 *
 * @param int $id
 *
 * @return object
 */
function erp_get_people( $id = 0 ) {
    return erp_get_people_by( 'id', $id );
}

/**
 * Retrieve people info by a given field
 *
 * @param string $field
 * @param mixed  $value
 *
 * @return object
 */
function erp_get_people_by( $field, $value ) {
    global $wpdb;

    if ( empty( $field ) ) {
        return new WP_Error( 'no-field', __( 'No field provided', 'erp' ) );
    }

    if ( empty( $value ) ) {
        return new WP_Error( 'no-value', __( 'No value provided', 'erp' ) );
    }

    // The field becomes a column name in the query
    if ( ! in_array( $field, [ 'id', 'user_id', 'email', 'phone', 'mobile', 'hash', 'company' ], true ) ) {
        return new WP_Error( 'invalid-field', __( 'Invalid field provided', 'erp' ) );
    }

    $cache_key = 'erp-people-by-' . $field . '-' . md5( serialize( $value ) );
    $people    = wp_cache_get( $cache_key, 'erp' );

    if ( false === $people ) {
        $sql = 'SELECT people.*, ';
        $sql .= "GROUP_CONCAT(DISTINCT p_types.name) as types
        FROM {$wpdb->prefix}erp_peoples as people
        LEFT JOIN {$wpdb->prefix}erp_people_type_relations as p_types_rel on p_types_rel.people_id = people.id
        LEFT JOIN {$wpdb->prefix}erp_people_types as p_types on p_types.id = p_types_rel.people_types_id
        ";

        $placeholders = array();
        $where_clause = '';

        if ( is_array( $value ) ) {
            $placeholders = array_fill( 0, count( $value ), '%s' );
            $where_clause = " WHERE `people`.$field IN (" . implode( ', ', $placeholders ) . ")";
        } else {
            $placeholders[] = '%s';
            $where_clause = " WHERE `people`.$field = %s";
        }

        $sql .= $where_clause;
        $sql .= ' GROUP BY people.id ';

        $results = $wpdb->get_results( $wpdb->prepare( $sql, $value ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $results = array_map( function ( $item ) {
            $item->types = ! empty( $item->types ) ? explode( ',', $item->types ) : [];
            return $item;
        }, $results );

        if ( is_array( $value ) ) {
            $people = erp_array_to_object( $results );
        } else {
            $people = ( ! empty( $results ) ) ? $results[0] : false;
        }

        wp_cache_set( $cache_key, $people, 'erp' );
    }

    return $people;
}

/**
 * Check whether a meta key must never be written to a WP user from people data
 *
 * @since 1.17.11
 *
 * @param string $key Meta key
 *
 * @return bool
 */
function erp_is_protected_user_meta_key( $key ) {
    global $wpdb;

    if ( ! is_string( $key ) || '' === $key ) {
        return true;
    }

    // MySQL compares meta_key ignoring case, accents and zero-width characters,
    // so a key that only looks different would still overwrite the real row.
    if ( sanitize_key( $key ) !== strtolower( $key ) ) {
        return true;
    }

    if ( is_protected_meta( $key, 'user' ) ) {
        return true;
    }

    // Covers {prefix}capabilities, {prefix}user_level and their per-site multisite variants.
    if ( preg_match( '/(capabilities|user_level)$/i', $key ) ) {
        return true;
    }

    // Site-scoped core user meta (e.g. wp_user-settings, wp_2_capabilities).
    if ( 0 === stripos( $key, $wpdb->base_prefix ) || 0 === stripos( $key, 'wp_' ) ) {
        return true;
    }

    $protected = [ 'session_tokens', 'primary_blog', 'source_domain', 'use_ssl', 'show_admin_bar_front', 'locale' ];

    return in_array( strtolower( $key ), $protected, true );
}

/**
 * Whether the current user may write people data onto a WordPress account.
 *
 * Linking a contact, customer, vendor or employee to a WordPress user makes
 * erp_insert_people() copy the email, URL and profile fields onto that account.
 * Only the account owner, or someone who may manage the account, can do that.
 *
 * @since 2.1.1
 *
 * @param int $user_id WordPress user ID.
 *
 * @return bool
 */
function erp_people_can_write_wp_user( $user_id ) {
    $user_id = (int) $user_id;

    if ( ! $user_id ) {
        return false;
    }

    if ( get_current_user_id() === $user_id ) {
        $can = true;
    } elseif ( function_exists( 'erp_hr_can_manage_wp_account' ) ) {
        $can = erp_hr_can_manage_wp_account( $user_id );
    } else {
        $can = current_user_can( 'edit_user', $user_id );
    }

    /**
     * Filters whether the current user may write people data onto a WordPress account.
     *
     * @since 2.1.1
     *
     * @param bool $can     Whether the write is allowed.
     * @param int  $user_id WordPress user ID.
     */
    return (bool) apply_filters( 'erp_people_can_write_wp_user', $can, $user_id );
}

/**
 * Insert a new people
 *
 * @since 1.0.0
 * @since 1.2.2  Insert people hash key if not exists one
 * @since 1.2.7  contact_owner, life_stage, hash brought to main table
 * @since 1.2.7  Assign first name as company name for accounting customer search
 * @since 1.3.13 Pass $people_type in create and update people hooks
 * @since 1.6.7 Added validation for almost all input fields
 *
 * @param array $args erp_insert_people
 *
 * @return mixed integer on success, false otherwise
 */
function erp_insert_people( $args = [], $return_object = false ) {
    if ( empty( $args['id'] ) ) {
        $args['id'] = 0;
    }

    $existing_people = \WeDevs\ERP\Framework\Models\People::firstOrNew( [ 'id' => $args['id'] ] );

    $old_email = $existing_people->email;

    $defaults = [
        'id'            => $existing_people->id,
        'first_name'    => $existing_people->first_name,
        'last_name'     => $existing_people->last_name,
        'email'         => $existing_people->email,
        'company'       => $existing_people->company,
        'phone'         => $existing_people->phone,
        'mobile'        => $existing_people->mobile,
        'other'         => $existing_people->other,
        'website'       => $existing_people->website,
        'fax'           => $existing_people->fax,
        'notes'         => $existing_people->notes,
        'street_1'      => $existing_people->street_1,
        'street_2'      => $existing_people->street_2,
        'city'          => $existing_people->city,
        'state'         => $existing_people->state,
        'postal_code'   => $existing_people->postal_code,
        'country'       => $existing_people->country,
        'currency'      => $existing_people->currency,
        'user_id'       => $existing_people->user_id,
        'contact_owner' => $existing_people->contact_owner,
        'life_stage'    => $existing_people->life_stage,
        'hash'          => $existing_people->hash,
        'type'          => '',
    ];

    $args           = wp_parse_args( $args, $defaults );
    $errors         = [];
    $unchanged_data = [];
    $people_type    = $args['type'];

    unset( $args['type'], $args['created'] );

    // Extra args end up in user meta, so drop anything that could alter privileges or sessions.
    foreach ( array_keys( $args ) as $key ) {
        if ( erp_is_protected_user_meta_key( $key ) ) {
            unset( $args[ $key ] );
        }
    }

    // Every writer ends up here (REST, AJAX, imports, contact forms), and these
    // fields are shown in lists and timelines, so no markup is kept in them.
    foreach ( [ 'first_name', 'last_name', 'company', 'other', 'fax', 'street_1', 'street_2', 'city', 'state', 'postal_code', 'country', 'currency', 'life_stage' ] as $text_field ) {
        if ( isset( $args[ $text_field ] ) && is_scalar( $args[ $text_field ] ) ) {
            $args[ $text_field ] = sanitize_text_field( (string) $args[ $text_field ] );
        }
    }

    if ( isset( $args['notes'] ) && is_scalar( $args['notes'] ) ) {
        $args['notes'] = sanitize_textarea_field( (string) $args['notes'] );
    }

    //sensitization
    $args['email'] = strtolower( trim( sanitize_text_field( (string) $args['email'] ) ) );

    if ( ! empty( $args['phone'] ) ) {
        $args['phone'] = erp_sanitize_phone_number( $args['phone'], true );
    }

    if ( ! empty( $args['mobile'] ) ) {
        $args['mobile'] = erp_sanitize_phone_number( $args['mobile'], true );
    }

    // Assign first name as company name for accounting customer search
    if ( $people_type === 'company' ) {
        $args['first_name'] = $args['company'];
        $args['last_name']  = '(company)';
    }

    $type_obj = \WeDevs\ERP\Framework\Models\PeopleTypes::name( $people_type )->first();
    if ( ! $existing_people->id ) {
        // if an empty type provided
        if ( '' === $people_type ) {
            return new WP_Error( 'no-type', __( 'No user type provided.', 'erp' ) );
        }

        // check if a valid people type exists in the database
        if ( null === $type_obj ) {
            return new WP_Error( 'no-type_found', __( 'The people type is invalid.', 'erp' ) );
        }
    }

    if ( 'contact' === $people_type ) {
        if ( empty( $args['user_id'] ) ) {
            // Check if contact first name or email or phone provided or not or provided name is valid
            if ( empty( $args['first_name'] ) || empty( $args['email'] ) ) {
                return new WP_Error( 'no-basic-data', esc_attr__( 'You must need to fill up both first name and email fields', 'erp' ) );
            } else {
                if ( ! erp_is_valid_name( $args['first_name'] ) ) {
                    return new WP_Error( 'invalid-first-name', esc_attr__( 'Please provide a valid first name', 'erp' ) );
                }

                if ( ! empty( $args['last_name'] ) && ! erp_is_valid_name( $args['last_name'] ) ) {
                    return new WP_Error( 'invalid-last-name', esc_attr__( 'Please provide a valid last name', 'erp' ) );
                }
            }
        }
    }

    // Check if company name provide or not or provided name is valid
    if ( 'company' === $people_type ) {
        if ( empty( $args['company'] ) || empty( $args['email'] ) ) {
            return new WP_Error( 'no-company', esc_attr__( 'You must need to fill up both Company name and email fields', 'erp' ) );
        } else {
            if ( erp_contains_disallowed_chars( $args['company'] ) ) {
                return new WP_Error( 'invalid-company', esc_attr__( 'Please provide a valid company name', 'erp' ) );
            }
        }
    }

    // Check if not empty and valid email
    if ( ! empty( $args['email'] ) && ! is_email( $args['email'] ) ) {
        return new WP_Error( 'invalid-email', esc_attr__( 'Please provide a valid email address', 'erp' ) );
    }

    if ( ! empty( $args['life_stage'] ) && ! array_key_exists( $args['life_stage'], erp_crm_get_life_stages_dropdown_raw() ) ) {
        return new WP_Error( 'invalid-life-stage', esc_attr__( 'Please select a valid life stage', 'erp' ) );
    }

    if ( ! empty( $args['phone'] ) && ! erp_is_valid_contact_no( $args['phone'] ) ) {
        return new WP_Error( 'invalid-phone', esc_attr__( 'Please provide a valid phone number', 'erp' ) );
    }

    if ( ! empty( $args['date_of_birth'] ) && ! erp_is_valid_date( $args['date_of_birth'] ) ) {
        return new WP_Error( 'invalid-date-of-birth', esc_attr__( 'Please provide a valid date of birth', 'erp' ) );
    }

    if ( ! empty( $args['contact_age'] ) && ! erp_is_valid_age( $args['contact_age'] ) ) {
        return new WP_Error( 'invalid-age', esc_attr__( 'Please provide a valid age', 'erp' ) );
    }

    if ( ! empty( $args['mobile'] ) && ! erp_is_valid_contact_no( $args['mobile'] ) ) {
        return new WP_Error( 'invalid-mobile', esc_attr__( 'Please provide a valid mobile number', 'erp' ) );
    }

    if ( ! empty( $args['website'] ) && ! erp_is_valid_url( $args['website'] ) ) {
        return new WP_Error( 'invalid-website', esc_attr__( 'Please provide a valid website', 'erp' ) );
    }

    if ( ! empty( $args['fax'] ) && ! erp_is_valid_contact_no( $args['fax'] ) ) {
        return new WP_Error( 'invalid-fax', esc_attr__( 'Please provide a valid fax number', 'erp' ) );
    }

    if ( ! empty( $args['city'] ) && erp_contains_disallowed_chars( $args['city'] ) ) {
        return new WP_Error( 'invalid-city', esc_attr__( 'Please provide a valid city name', 'erp' ) );
    }

    if ( ! empty( $args['postal_code'] ) && ! erp_is_valid_zip_code( $args['postal_code'] ) ) {
        return new WP_Error( 'invalid-postal-code', esc_attr__( 'Please provide a valid postal code', 'erp' ) );
    }

    if ( ! empty( $args['source'] ) && ! array_key_exists( $args['source'], erp_crm_contact_sources() ) ) {
        return new WP_Error( 'invalid-contact-source', esc_attr__( 'Please select a valid contact source', 'erp' ) );
    }

    $errors = apply_filters( 'erp_people_validation_error', [], $args );

    if ( ! empty( $errors ) ) {
        return $errors;
    }

    $user = false;

    // A caller-chosen user_id only counts when it is the record's own link or
    // an account the caller may manage; otherwise any account could be targeted.
    if ( $args['user_id'] ) {
        $requested_user = \get_user_by( 'id', $args['user_id'] );

        if ( $requested_user && ( (int) $requested_user->ID === (int) $existing_people->user_id || erp_people_can_write_wp_user( $requested_user->ID ) ) ) {
            $user = $requested_user;
        }
    }

    if ( ! $user && ! empty( $args['email'] ) ) {
        $user = \get_user_by( 'email', $args['email'] );
    }

    $args['user_id'] = $user ? (int) $user->ID : $existing_people->user_id;

    if ( ! $existing_people->id ) {
        if ( ! $user ) {
            $user             = new stdClass();
            $user->ID         = 0;
            $user->user_url   = '';
            $user->user_email = '';
        }

        $args['created_by'] = get_current_user_id() ? get_current_user_id() : 1;
        $args['hash']       = bin2hex( random_bytes( 20 ) );

        $existing_people_by_email = \WeDevs\ERP\Framework\Models\People::where( 'email', $args['email'] )->first();

        // No id was given, yet a record with this email exists and is about to
        // be updated in place. A CRM agent may only do that to a contact they
        // are allowed to edit; otherwise knowing an email would be enough to
        // overwrite, and take ownership of, someone else's contact.
        if (
            ! empty( $existing_people_by_email->email )
            && function_exists( 'erp_crm_is_current_user_crm_agent' )
            && erp_crm_is_current_user_crm_agent()
            && ! erp_crm_is_current_user_manager()
            && ! current_user_can( 'erp_crm_edit_contact', $existing_people_by_email->id )
        ) {
            return new WP_Error( 'people-exists', __( 'A record with this email address already exists.', 'erp' ) );
        }

        if ( ! empty( $existing_people_by_email->email ) && $existing_people_by_email->hasType( $people_type ) ) {
            $is_existing_people = true;
            $people             = $existing_people_by_email;
        } elseif ( ! empty( $existing_people_by_email->email ) && ! $existing_people_by_email->hasType( $people_type ) ) {
            $is_existing_people = true;
            $people             = $existing_people_by_email;
            $people->first_name = $args['first_name'];
            $people->last_name  = $args['last_name'];
        } else {
            $people = \WeDevs\ERP\Framework\Models\People::create( [
                'user_id'       => $user->ID,
                'first_name'    => $args['first_name'],
                'last_name'     => $args['last_name'],
                'email'         => ! empty( $args['email'] ) ? $args['email'] : $user->user_email,
                'website'       => ! empty( $args['website'] ) ? $args['website'] : $user->user_url,
                'hash'          => $args['hash'],
                'contact_owner' => $args['contact_owner'],
                'created_by'    => $args['created_by'],
                'created'       => current_time( 'mysql' ),
            ] );
        }

        if ( ! $people->id ) {
            return new WP_Error( 'people-not-created', __( 'Something went wrong, please try again', 'erp' ) );
        }
    } else {
        $existing_people_by_email = \WeDevs\ERP\Framework\Models\People::type( $people_type )->where( 'email', $args['email'] )->first();

        if ( ! empty( $existing_people_by_email->email ) && intval( $existing_people_by_email->id ) !== intval( $existing_people->id ) ) {
            $is_existing_people = true;
        }

        $people = $existing_people;
    }

    // Write to the linked WordPress account only when the caller may manage it,
    // so people data can never change another user's email or profile.
    if ( isset( $user->ID ) && $user->ID && erp_people_can_write_wp_user( $user->ID ) ) {
        // Set data for updating record
        $user_id = wp_update_user( [
            'ID'         => $user->ID,
            'user_url'   => ! empty( $args['website'] ) ? $args['website'] : $user->user_url,
            'user_email' => ! empty( $args['email'] ) ? $args['email'] : $user->user_email,
        ] );

        if ( is_wp_error( $user_id ) ) {
            return new WP_Error( 'update-user', $user_id->get_error_message() );
        } else {
            $people->update( [ 'user_id' => $user_id, 'email' => $args['email'], 'website' => $args['website'], 'contact_owner' => $args['contact_owner'] ] );

            unset( $args['id'], $args['user_id'], $args['email'], $args['website'], $args['contact_owner'], $args['created_by'], $args['hash'] );

            wp_cache_delete( 'erp_people_id_user_' . $user->ID, 'erp' );

            if ( 'employee' !== $people_type ) {
                foreach ( $args as $key => $value ) {
                    if ( ! update_user_meta( $user_id, $key, $value ) ) {
                        $unchanged_data[ $key ] = $value;
                    }
                }
            }
        }
    } else {
        $unchanged_data = $args;
    }

    $main_fields = [];
    $meta_fields = [];

    if ( $unchanged_data ) {
        foreach ( $unchanged_data as $key => $value ) {
            if ( array_key_exists( $key, $defaults ) ) {
                $main_fields[ $key ] = $value;
            } else {
                $meta_fields[ $key ] = $value;
            }
        }
    }

    if ( ! empty( $main_fields ) ) {
        $people->update( $main_fields );
    }

    if ( ! empty( $people_type ) && ! $people->hasType( $people_type ) ) {
        if ( empty( $is_existing_people ) || ( $people->hasType( 'employee' ) && 'contact' === $people_type ) || ! $people->types()->count() ) {
            $people->assignType( $type_obj );
        }
    }

    //unset created_by from meta
    unset( $meta_fields['created_by'] );

    if ( ! empty( $meta_fields ) ) {
        $people_metada = array_keys( erp_people_get_meta( $people->id ) );

        foreach ( $people_metada as $single_data ) {
            if ( ! array_key_exists( $single_data, $meta_fields ) ) {
                erp_people_delete_meta( $people->id, $single_data );
            }
        }

        foreach ( $meta_fields as $key => $value ) {
            if ( 'raw_data' !== $key ) {
                erp_people_update_meta( $people->id, $key, $value );
            }
        }
    }

    if ( ! $existing_people->id ) {
        do_action( 'erp_create_new_people', $people->id, $args, $people_type );
        // e.g.: erp_acct_after_new_customer, erp_acct_after_new_vendor
        do_action( "erp_acct_after_new_{$people_type}", $people->id, $args );
    } else {
        do_action( 'erp_update_people', $people->id, $args, $people_type );
    }

    if ( ! empty( $is_existing_people ) ) {
        $people->exists = true;
    }

    $hash = $people->hash;

    if ( empty( $hash ) ) {
        $hash_id = bin2hex( random_bytes( 20 ) );
        $people->update( [ 'hash' => $hash_id ] );
    }

    erp_crm_purge_cache( [
        'list'          => 'people',
        'type'          => $people_type,
        'erp-people-by' => [ (int) $people->id, $people->email, (int) $people->user_id ]
    ] );

    erp_acct_purge_cache( [
        'group'         => 'erp',
        'list'          => 'people',
        'type'          => $people_type,
        'erp-people-by' => [ (int) $people->id, $people->email, (int) $people->user_id ]
    ] );

    if ( ! empty( $old_email ) && $old_email !== $people->email ) {
        /**
         * To update email in Mailchimp we need to provide the previous email too
         *
         * @since 1.11.0
         */
        do_action( 'erp_people_email_updated', $people->id, $people, $people_type, $old_email );
    }

    /*
     * Action hook to trigger any event when a people is created.
     *
     * @since 1.10.3
     */
    do_action( 'erp_people_created', $people->id, $people, $people_type );

    return $return_object ? $people : $people->id;
}

/**
 * Add meta data field to a people.
 *
 * @since 1.0
 *
 * @param int    $people_id  people id
 * @param string $meta_key   metadata name
 * @param mixed  $meta_value Metadata value. Must be serializable if non-scalar.
 * @param bool   $unique     Optional. Whether the same key should not be added.
 *                           Default false.
 *
 * @return int|false meta id on success, false on failure
 */
function erp_people_add_meta( $people_id, $meta_key, $meta_value, $unique = false ) {
    return add_metadata( 'erp_people', $people_id, $meta_key, $meta_value, $unique );
}

/**
 * Retrieve people meta field for a people.
 *
 * @since 1.0
 *
 * @param int    $people_id people id
 * @param string $key       Optional. The meta key to retrieve. By default, returns
 *                          data for all keys. Default empty.
 * @param bool   $single    Optional. Whether to return a single value. Default false.
 *
 * @return mixed Will be an array if $single is false. Will be value of meta data
 *               field if $single is true.
 */
function erp_people_get_meta( $people_id, $key = '', $single = false ) {
    return get_metadata( 'erp_people', $people_id, $key, $single );
}

/**
 * Update people meta field based on people id.
 *
 * Use the $prev_value parameter to differentiate between meta fields with the
 * same key and people id.
 *
 * If the meta field for the people does not exist, it will be added.
 *
 * @since 1.0
 *
 * @param int    $people_id  people id
 * @param string $meta_key   metadata key
 * @param mixed  $meta_value Metadata value. Must be serializable if non-scalar.
 * @param mixed  $prev_value Optional. Previous value to check before removing.
 *                           Default empty.
 *
 * @return int|bool meta id if the key didn't exist, true on successful update,
 *                  false on failure
 */
function erp_people_update_meta( $people_id, $meta_key, $meta_value, $prev_value = '' ) {
    return update_metadata( 'erp_people', $people_id, $meta_key, $meta_value, $prev_value );
}

/**
 * Remove metadata matching criteria from a people.
 *
 * You can match based on the key, or key and value. Removing based on key and
 * value, will keep from removing duplicate metadata with the same key. It also
 * allows removing all metadata matching key, if needed.
 *
 * @since 1.0
 *
 * @param int    $people_id  people id
 * @param string $meta_key   metadata name
 * @param mixed  $meta_value Optional. Metadata value. Must be serializable if
 *                           non-scalar. Default empty.
 *
 * @return bool true on success, false on failure
 */
function erp_people_delete_meta( $people_id, $meta_key, $meta_value = '' ) {
    return delete_metadata( 'erp_people', $people_id, $meta_key, $meta_value );
}

/**
 * Get people all main db fields
 *
 * @since 1.1.7
 *
 * @return array
 */
function erp_get_people_main_field() {
    return apply_filters( 'erp_get_people_main_field', [
        'user_id',
        'first_name',
        'last_name',
        'company',
        'email',
        'phone',
        'mobile',
        'other',
        'website',
        'fax',
        'notes',
        'street_1',
        'street_2',
        'city',
        'state',
        'postal_code',
        'country',
        'currency',
        'created_by',
        'life_stage',
        'created',
    ] );
}

/**
 * Convert to ERP People
 *
 * Convert one people type to another or convert wp user to erp people
 *
 * @since 1.1.12
 *
 * @param array $args
 *
 * @return int|object people_id on success and WP_Error object on fail
 */
function erp_convert_to_people( $args = [] ) {
    $type = ! empty( $args['type'] ) ? $args['type'] : 'contact';

    if ( $args['is_wp_user'] && $args['wp_user_id'] ) {
        $wp_user = \get_user_by( 'id', $args['wp_user_id'] );

        // A WP account with no name meta produced a people row carrying only an
        // e-mail, which renders as a blank payee everywhere the people list is
        // shown. Fall back the same way the HR employee record does.
        $first_name = (string) $wp_user->first_name;
        $last_name  = (string) $wp_user->last_name;

        if ( '' === $first_name && '' === $last_name ) {
            $first_name = (string) ( $wp_user->display_name ? $wp_user->display_name : $wp_user->user_login );
        }

        $params = [
            'first_name'  => $first_name,
            'last_name'   => $last_name,
            'email'       => $wp_user->user_email,
            'company'     => 'contact' === $type ? get_user_meta( $wp_user->ID, 'company', true ) : $wp_user->first_name,
            'phone'       => get_user_meta( $wp_user->ID, 'phone', true ),
            'mobile'      => get_user_meta( $wp_user->ID, 'mobile', true ),
            'other'       => get_user_meta( $wp_user->ID, 'other', true ),
            'website'     => $wp_user->user_url,
            'fax'         => get_user_meta( $wp_user->ID, 'fax', true ),
            'notes'       => get_user_meta( $wp_user->ID, 'notes', true ),
            'street_1'    => get_user_meta( $wp_user->ID, 'street_1', true ),
            'street_2'    => get_user_meta( $wp_user->ID, 'street_2', true ),
            'city'        => get_user_meta( $wp_user->ID, 'city', true ),
            'state'       => get_user_meta( $wp_user->ID, 'state', true ),
            'postal_code' => get_user_meta( $wp_user->ID, 'postal_code', true ),
            'country'     => get_user_meta( $wp_user->ID, 'country', true ),
            'currency'    => get_user_meta( $wp_user->ID, 'currency', true ),
            'user_id'     => $wp_user->ID,
            'type'        => $type,
            'photo_id'    => get_user_meta( $wp_user->ID, 'photo_id', true ),
        ];

        // Optional profile extras the people checks would refuse (a localhost or
        // intranet profile URL, a free-form phone) must not block the conversion.
        foreach ( [ 'phone' => 'erp_is_valid_contact_no', 'mobile' => 'erp_is_valid_contact_no', 'fax' => 'erp_is_valid_contact_no', 'website' => 'erp_is_valid_url' ] as $key => $is_valid ) {
            if ( ! empty( $params[ $key ] ) && ! $is_valid( $params[ $key ] ) ) {
                $params[ $key ] = '';
            }
        }

        $people_id = erp_insert_people( $params );

        if ( is_wp_error( $people_id ) ) {
            return $people_id;
        }
    } else {
        $people_obj = \WeDevs\ERP\Framework\Models\People::find( $args['people_id'] );

        if ( empty( $people_obj ) ) {
            return new \WP_Error( 'no-erp-people', __( 'People not exists', 'erp' ) );
        }

        $type_obj = \WeDevs\ERP\Framework\Models\PeopleTypes::name( $type )->first();
        $people_obj->assignType( $type_obj );
        $people_id = $people_obj->id;
    }

    erp_crm_purge_cache( [ 'list' => 'people', 'type' => $type ] );

    return $people_id;
}

/**
 * Get people email
 *
 * Get people email by id
 *
 * @since 1.4.7
 *
 * @param array $id
 *
 * @return string
 */
function erp_get_people_email( $id ) {
    global $wpdb;
    return $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$wpdb->prefix}erp_peoples WHERE id = %d", absint( $id ) ) );
}

/**
 * Checks a people is trashed or not
 *
 * @since 1.7.1
 *
 * @param int $id
 *
 * @return bool
 */
function erp_is_people_trashed( $id ) {
    global $wpdb;

    $trashed = $wpdb->get_var(
        $wpdb->prepare( "SELECT deleted_at FROM {$wpdb->prefix}erp_people_type_relations WHERE people_id = %d", absint( $id ) )
    );

    if ( $trashed ) {
        return true;
    }

    return false;
}

/**
 * Use an ERP person's stored profile photo (the `photo_id` attachment) as their
 * avatar everywhere `get_avatar()` / `get_avatar_url()` is called — so the React
 * admin lists (employees, shift assign, etc.) show the real photo instead of the
 * Gravatar fallback. No-op when the avatar is already resolved or no photo is set.
 *
 * @param array $args        get_avatar_data() arguments.
 * @param mixed $id_or_email User id, email, WP_User or WP_Comment.
 *
 * @return array
 */
function erp_people_photo_avatar_data( $args, $id_or_email ) {
    if ( ! empty( $args['url'] ) ) {
        return $args;
    }

    $user_id = 0;
    if ( is_numeric( $id_or_email ) ) {
        $user_id = (int) $id_or_email;
    } elseif ( $id_or_email instanceof WP_User ) {
        $user_id = (int) $id_or_email->ID;
    } elseif ( $id_or_email instanceof WP_Comment ) {
        $user_id = (int) $id_or_email->user_id;
    } elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
        $user = get_user_by( 'email', $id_or_email );
        $user_id = $user ? (int) $user->ID : 0;
    }

    if ( ! $user_id ) {
        return $args;
    }

    $photo_id = (int) get_user_meta( $user_id, 'photo_id', true );
    if ( ! $photo_id ) {
        return $args;
    }

    $url = wp_get_attachment_image_url( $photo_id, 'thumbnail' );
    if ( $url ) {
        $args['url']          = $url;
        $args['found_avatar'] = true;
    }

    return $args;
}
add_filter( 'pre_get_avatar_data', 'erp_people_photo_avatar_data', 10, 2 );

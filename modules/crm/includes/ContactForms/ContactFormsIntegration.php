<?php

namespace WeDevs\ERP\CRM\ContactForms;

use WeDevs\ERP\CRM\ContactForms\ERPSettingsContactForms;

/**
 * CRM Contact Forms class
 */
class ContactFormsIntegration {
    use ContactForms;

    /**
     * The class constructor
     */
    public function __construct() {
        // ajax hooks
        $this->action( 'wp_ajax_erp_settings_save_contact_form', 'save_erp_settings' );
        $this->action( 'wp_ajax_erp_settings_reset_contact_form', 'reset_erp_settings' );

        // Hook save_submitted_form_data function to
        // the respective plugin functions
        $this->add_form_submission_actions();
    }

    /**
     * Initializes the class
     *
     * Checks for an existing instance
     * and if it doesn't find one, creates it.
     */
    public static function init() {
        static $instance = false;

        if ( ! $instance ) {
            $instance = new self();
        }

        return $instance;
    }

    /**
     * Save admin settings via ajax
     *
     * @return void
     */
    public function save_erp_settings() {
        ERPSettingsContactForms::init()->save_erp_settings();
    }

    /**
     * Reset admin settings via ajax
     *
     * @return void
     */
    public function reset_erp_settings() {
        ERPSettingsContactForms::init()->reset_erp_settings();
    }

    /**
     * Hook save_submitted_form_data function
     *
     * For a particular plugin, we'll need a function that provide submitted
     * data to the save_submitted_form_data function. In order to do this,
     * we'll need to supply the data in a do_action call like
     * do_action( "wperp_integration_{$slug}_form_submit", $submitted_data, $plugin_slug, $form_id )
     *
     * @return void
     */
    protected function add_form_submission_actions() {
        foreach ( $this->get_active_plugin_list() as $slug => $plugin ) {
            $this->action( "wperp_integration_{$slug}_form_submit", 'save_submitted_form_data', 10, 3 );
        }
    }

    /**
     * Save form sumitted data as new CRM Contact
     *
     * @since 1.6.5 added filter hook 'erp_pre_contact_form_people_data'
     * @since 1.6.8 added existing contact checking to prevent reseting contact owner
     *
     * @param array  $data    submitted form data
     * @param string $plugin  plugin slug defined in get_plugin_list function
     * @param string $form_id submitted form id
     *
     * @return void
     */
    public function save_submitted_form_data( $data, $plugin, $form_id ) {
        // Typed by a visitor into a public form.
        $data = is_array( $data ) ? map_deep( $data, 'sanitize_textarea_field' ) : [];

        $cfi_settings = get_option( 'wperp_crm_contact_forms', '' );

        if ( ! empty( $cfi_settings[ $plugin ][ $form_id ] ) ) {
            $settings       =  $cfi_settings[ $plugin ][ $form_id ]['map'];
            $contact_owner  =  $cfi_settings[ $plugin ][ $form_id ]['contact_owner'];
            $contact_group  =  $cfi_settings[ $plugin ][ $form_id ]['contact_group'];

            $contact = [
                'type' => 'contact',
            ];

            foreach ( $settings as $field => $option ) {
                // A mapped field the visitor did not send (an unticked box, a
                // field removed from the form) has nothing to copy.
                if ( ! empty( $option ) && isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ) {
                    if ( 'full_name' === $option ) {
                        $name_arr = explode( ' ', $data[ $field ] );

                        if ( count( $name_arr ) > 1 ) {
                            $contact[ 'last_name' ]  = array_pop( $name_arr );
                            $contact[ 'first_name' ] = implode( ' ', $name_arr );
                        }
                    } else {
                        // check for nested options like social.facebook
                        $is_nested = preg_match_all( '/(.*)\.(.*)/', $option, $match );

                        if ( $is_nested ) {
                            if ( empty( $contact[ $match[1][0] ] ) || empty( $contact[ $match[1][0] ][ $match[2][0] ] ) ) {
                                $contact[ $match[1][0] ][ $match[2][0] ] = $data[ $field ];
                            }
                        } elseif ( empty( $contact[ $option ] ) ) {
                            $contact[ $option ] = $data[ $field ];
                        }
                    }
                }
            }

            if ( ! empty( $contact_group ) ) {
                $contact['contact_group'] = $contact_group;
            }

            if ( ! empty( $contact_owner ) ) {
                $contact['contact_owner'] = $contact_owner;
            }

            $existing_people_by_email = \WeDevs\ERP\Framework\Models\People::type( $contact['type'] )->where( 'email', $contact['email'] )->first();

            if ( ! empty( $existing_people_by_email->email ) ) {
                $contact['contact_owner'] = $existing_people_by_email->contact_owner;
            }

            $contact = apply_filters( 'erp_pre_contact_form_people_data', $contact, $data, $plugin, $form_id );

            // The form is public. Anyone can type someone else's email, so a
            // submission must never rewrite a record that already exists: it
            // may only add that person to the form's contact group.
            $existing_people = ! empty( $contact['email'] )
                ? \WeDevs\ERP\Framework\Models\People::where( 'email', $contact['email'] )->first()
                : null;

            if ( $existing_people && $existing_people->id ) {
                // Add to the form's group only when the contact has no row for
                // it at all. Their other groups are left alone, and a group
                // they unsubscribed from stays unsubscribed.
                if ( ! empty( $contact_group ) && $existing_people->hasType( 'contact' ) ) {
                    $has_row = \WeDevs\ERP\CRM\Models\ContactSubscriber::where( 'user_id', $existing_people->id )
                        ->where( 'group_id', absint( $contact_group ) )
                        ->exists();

                    if ( ! $has_row ) {
                        erp_crm_create_new_contact_subscriber(
                            [
                                'group_id' => absint( $contact_group ),
                                'user_id'  => $existing_people->id,
                            ]
                        );
                    }
                }

                return;
            }

            $people_id = erp_insert_people( $contact );

            if ( ! is_wp_error( $people_id ) ) {
                $customer = new \WeDevs\ERP\CRM\Contact( absint( $people_id ), 'contact' );

                $customer->update_life_stage( 'lead' );
                $customer->update_meta( 'source', 'contact_form' );

                if ( ! empty( $cfi_settings[ $plugin ][ $form_id ]['contact_owner'] ) ) {
                    $customer->update_meta( 'contact_owner', $cfi_settings[ $plugin ][ $form_id ]['contact_owner'] );
                }

                if ( ! empty( $cfi_settings[ $plugin ][ $form_id ]['contact_group'] ) ) {
                    $groups = [ $cfi_settings[ $plugin ][ $form_id ]['contact_group'] ];
                    erp_crm_edit_contact_subscriber( $groups, $people_id );
                }

                // update meta data
                $people         = new \WeDevs\ERP\Framework\Models\People();
                $people_columns = $people->getFillable();
                $people_columns = array_merge( $people_columns, [ 'type', 'id' ] );

                foreach ( $contact as $option => $value ) {
                    if ( ! in_array( $option, $people_columns ) ) {
                        if ( is_array( $value ) ) {
                            foreach ( $value as $child_option => $child_value ) {
                                $customer->update_meta( $child_option, $child_value );
                            }
                        } else {
                            $customer->update_meta( $option, $value );
                        }
                    }
                }

                do_action( 'erp_save_contact_form_data', $customer, $data, $plugin, $form_id );
            }
        }
    }
}

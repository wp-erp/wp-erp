<?php

namespace WeDevs\ERP\CRM;

use Exception;
use Google_Service_Exception;
use Google_Service_Gmail;
use Google_Service_Gmail_Message;

class GmailSync {

    /**
     * @var Google_Service_Gmail
     */
    private $gmail;

    /**
     * @var GoogleAuth
     */
    private $client;

    private $userid = 'me';

    public function __construct() {
        $this->client = wperp()->google_auth;

        if ( ! $this->client->get_client() ) {
            return;
        }
        $this->gmail = new Google_Service_Gmail( $this->client->get_client() );
    }

    /**
     * Initializes the WeDevs_ERP() class
     *
     * Checks for an existing WeDevs_ERP() instance
     * and if it doesn't find one, creates it.
     */
    public static function init() {
        static $instance = false;

        if ( ! $instance ) {
            $instance = new self();
        }

        return $instance;
    }

    public function get_historyid() {
        $history = get_option( 'erp_gsync_historyid' );

        return $history;
    }

    private function update_historyid( $id ) {
        if ( $id < $this->get_historyid() ) {
            return false;
        }

        return update_option( 'erp_gsync_historyid', $id );
    }

    private function set_inbound_email( $email ) {
        return update_option( 'erp_gmail_authenticated_email', $email );
    }

    private function get_inbound_email() {
        $email = get_option( 'erp_gmail_authenticated_email', '' );

        if ( ! empty( $email ) ) {
            return $email;
        }

        $profile = $this->update_profile();

        return $profile->getEmailAddress();
    }

    public function update_profile() {
        $profile = $this->gmail->users->getProfile( $this->userid );
        $this->update_historyid( $profile->getHistoryId() );
        $this->set_inbound_email( $profile->getEmailAddress() );

        return $profile;
    }

    public function sync() {
        //get history id
        $history_id = $this->get_historyid();

        if ( empty( $history_id ) ) {
            //get full sync
            $this->full_sync();
        } else {
            //do partial sync
            $this->partial_sync( $history_id );
        }
    }

    public function full_sync() {
        $this->update_profile();
        $this->sync();
    }

    public function partial_sync( $historyid ) {
        //get all messages after history id
        try {
            $data = $this->gmail->users_history->listUsersHistory( $this->userid, [ 'startHistoryId' => $historyid ] );
        } catch ( Google_Service_Exception $e ) {
            $this->full_sync();

            return;
        }

        $histories = $data->getHistory();

        if ( empty( $histories ) ) {
            //update historyid as no new history is found
            $this->update_historyid( $data->getHistoryId() );

            return;
        }

        $added_messages = [];

        foreach ( $histories as $history ) {
            $item = $history->getMessagesAdded();

            if ( !isset( $item[0] ) ) {
                continue;
            }
            /**
             * @var Google_Service_Gmail_Message
             */
            $message = $item[0]->getMessage();
            $labels  = $message->getLabelIds();

            //skip DRAFT and SENT messages
            if ( in_array( 'DRAFT', $labels ) || in_array( 'SENT', $labels ) ) {
                continue;
            }
            $added_messages[] = $message->getId();
        }

        $emails = [];

        if ( empty( $added_messages ) ) {
            $this->update_historyid( $data->getHistoryId() );

            return true;
        }
        $emails = $this->get_messages( $added_messages );
        $this->process_emails( $emails );

        return true;
    }

    public function format_email( $message ) {
        if ( !$message instanceof Google_Service_Gmail_Message ) {
            return false;
        }

        $headers     = $message->getPayload()->getHeaders();
        $parts       = $message->getPayload()->getParts();
        $attachments = [];

        $headers = array_reduce( $headers, [ $this, 'format_header' ] );
        $body    = $this->get_message_body( $message );

        foreach ( $parts as $key => $value ) {
            if ( !isset( $value['body']['attachmentId'] ) ) {
                continue;
            }

            try {
                $att  = $this->gmail->users_messages_attachments->get( $this->userid, $message->getId(), $value['body']['attachmentId'] );
                $data = $att->getData();
            } catch ( Exception $e ) {
                continue;
            }
            $data = [ 'id'   => $value['body']['attachmentId'],
                      'type' => $value->getMimeType(),
                      'name' => $value->getfilename(),
                      'data' => $this->base64url_decode( $data ),
            ];

            array_push( $attachments, $data );
        }

        return [
            'id'          => $message->getId(),
            'history_id'  => $message->getHistoryId(),
            'headers'     => $headers,
            'body'        => $this->base64url_decode( $body ),
            'subject'     => $headers['Subject'],
            'attachments' => $attachments,
        ];
    }

    public function save_attachments( $attachments, $deal_id = 0 ) {
        global $wp_filesystem;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();

        if ( empty( $attachments ) ) {
            return $attachments;
        }

        $subdir      = apply_filters( 'crm_attachmet_directory', 'crm-attachments' );
        $upload_dir  = wp_upload_dir();
        $dir         = $upload_dir['basedir'] . '/' . $subdir . '/';

        //Create CRM attachments directory
        if ( !file_exists( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        do_action( 'erp_crm_after_create_save_attachment_directory', $deal_id );

        $real_dir = realpath( $dir );

        if ( false === $real_dir ) {
            return [];
        }

        $real_dir = trailingslashit( wp_normalize_path( $real_dir ) );

        foreach ( $attachments as $key => $item ) {
            $name = $this->sanitize_attachment_filename( isset( $item['name'] ) ? $item['name'] : '' );

            if ( empty( $name ) ) {
                unset( $attachments[$key] );
                continue;
            }

            $file = wp_check_filetype( $name );

            // Unguessable name, as for uploads made from the CRM screens
            $name = strtolower( wp_generate_password( 20, false ) ) . ( ! empty( $file['ext'] ) ? '.' . $file['ext'] : '' );

            // Make sure the resolved destination stays inside the CRM attachment directory.
            $destination = wp_normalize_path( $dir . $name );

            if ( 0 !== strpos( $destination, $real_dir ) ) {
                unset( $attachments[$key] );
                continue;
            }

            $saved = $wp_filesystem->put_contents( $destination, $item['data'] );

            if ( $saved ) {
                $attachments[$key]['name'] = $name;
                $attachments[$key]['slug'] = $name;
                $attachments[$key]['path'] = $dir . $name;
                //remove image data
                unset( $attachments[$key]['data'] );
                unset( $attachments[$key]['id'] );
                do_action( 'erp_crm_after_save_attachment', $dir, $name, $file, $deal_id,  $subdir  );
            } else {
                unset( $attachments[$key] );
            }
        }

        return $attachments;
    }

    /**
     * Sanitize an inbound email attachment file name.
     *
     * Strips any directory component, rejects control characters and encoded
     * separators, and only allows extensions that WordPress considers safe.
     * Server executable extensions are always rejected.
     *
     * @since 1.17.8
     *
     * @param string $filename
     *
     * @return string Empty string when the file name is not safe to store.
     */
    protected function sanitize_attachment_filename( $filename ) {
        if ( ! is_string( $filename ) || '' === $filename ) {
            return '';
        }

        // Decode so that encoded separators (%2f, %5c, ..) cannot slip through.
        $filename = rawurldecode( $filename );

        // Reject control characters and null bytes.
        if ( preg_match( '/[\x00-\x1F\x7F]/', $filename ) ) {
            return '';
        }

        // Drop any directory component from both separator styles.
        $filename = str_replace( '\\', '/', $filename );
        $filename = basename( $filename );
        $filename = sanitize_file_name( $filename );

        if ( '' === $filename || '.' === $filename || '..' === $filename ) {
            return '';
        }

        if ( false !== strpos( $filename, '/' ) || false !== strpos( $filename, '\\' ) ) {
            return '';
        }

        $file = wp_check_filetype( $filename, get_allowed_mime_types() );

        if ( empty( $file['ext'] ) || empty( $file['type'] ) ) {
            return '';
        }

        $blocked = apply_filters( 'erp_crm_blocked_attachment_extensions', [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phtml', 'phar',
            'shtml', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'com', 'bat', 'cmd',
            'jsp', 'asp', 'aspx', 'htaccess', 'htpasswd',
        ] );

        if ( in_array( strtolower( $file['ext'] ), $blocked, true ) ) {
            return '';
        }

        return $filename;
    }

    public function format_header( $headers, $item ) {
        $headers[$item->name] = $item->value;

        return $headers;
    }

    public function get_messages( $ids ) {
        $batch = $this->gmail->createBatch();
        $this->gmail->getClient()->setUseBatch( true );

        foreach ( $ids as $id ) {
            $batch->add( $this->gmail->users_messages->get( 'me', $id ), $id );
        }

        //fetch messages
        $messages = $batch->execute();
        $this->gmail->getClient()->setUseBatch( false );
        $emails = [];

        if ( !empty( $messages ) ) {
            foreach ( $messages as $message ) {
                $emails[] = $this->format_email( $message );
            }
        }

        return $emails;
    }

    public function process_emails( $emails ) {
        do_action( 'erp_crm_new_inbound_emails', $emails );

        $http_host    = apply_filters( 'erp_crm_activity_server_host', \erp_crm_get_server_host() );
        $email_regexp = '([a-z0-9]+[.][0-9]+[.][0-9]+[.][r][1|2])@' . preg_quote( $http_host, '/' );

        foreach ( $emails as $email ) {
            if ( !isset( $email['headers']['References'] ) ) {
                $this->update_historyid( $email['history_id'] );
                continue;
            }

            if ( isset( $email['headers']['References'] ) && preg_match( '/<' . $email_regexp . '>/', $email['headers']['References'], $matches ) ) {
                $filtered_emails[] = $email;

                $message_id       = $matches[1];
                $message_id_parts = explode( '.', $message_id );

                // Anyone can send an email to the inbox and write any ids into
                // its References header
                if ( ! erp_crm_is_trusted_inbound_email( $email, $message_id_parts ) ) {
                    continue;
                }

                $email['hash'] = $message_id_parts[0];
                $email['cid']  = $message_id_parts[1];
                $email['sid']  = $message_id_parts[2];

                $email['attachments'] = $this->save_attachments( $email['attachments'] );
                // Save & sent the email
                switch ( $message_id_parts[3] ) {
                    case 'r1':
                        $customer_feed_data = erp_crm_save_email_activity( $email, $this->get_inbound_email() );
                        do_action( 'erp_crm_r1_email_activity', $email );
                        break;

                    case 'r2':
                        $customer_feed_data = erp_crm_save_contact_owner_email_activity( $email, $this->get_inbound_email() );
                        break;
                }

                $type          = ( $message_id_parts[3] == 'r2' ) ? 'owner_to_contact' : 'contact_to_owner';
                $email['type'] = $type;
                //update history id
                $this->update_historyid( $email['history_id'] );
                do_action( 'erp_crm_contact_inbound_email', $email, $customer_feed_data );
            }
        }
    }

    private function base64url_decode( $data ) {
        return base64_decode( str_replace( [ '-', '_' ], [ '+', '/' ], $data ) );
    }

    private function base64url_encode( $data ) {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    /**
     * @return string body
     */
    private function get_message_body( Google_Service_Gmail_Message $message ) {
        if ( $message->getPayload()->getBody()->getData() ) {
            return $message->getPayload()->getBody()->getData();
        }

        $parts = $message->getPayload()->getParts();

        if ( !empty( $parts ) ) {
            foreach ( $parts as $part ) {
                if ( !empty( $part['parts'] ) ) {
                    return array_last( $part['parts'] )->getBody()->getData();
                }

                if ( $part['mimeType'] != 'text/html' ) {
                    continue;
                }

                return $part->getBody()->getData();
            }
        }
    }
}

<?php
/**
 * Plugin Name: GPX Form Data Handler
 * Description: Captures form submissions, handles GPX text uploads, stores them in the database, and provides an admin review panel.
 * Version: 1.0
 * Author: Your Name
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

// 1. Create Database Table on Activation
register_activation_hook( __FILE__, 'gpx_form_create_table' );
function gpx_form_create_table() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        time datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
        name varchar(100) NOT NULL,
        track_name varchar(100) NOT NULL,
        email varchar(100) NOT NULL,
        gpx_data longtext NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
}

// 2. Create the Shortcode for the Front-End Form [gpx_submission_form]
add_shortcode( 'gpx_submission_form', 'gpx_form_render_shortcode' );
function gpx_form_render_shortcode() {
    ob_start();
    
    // Handle Form Processing
    if ( isset( $_POST['gpx_form_submit'] ) && wp_verify_nonce( $_POST['gpx_nonce'], 'gpx_form_action' ) ) {
        gpx_form_process_submission();
    }
    ?>
    <form action="" method="POST" enctype="multipart/form-data" style="max-width: 500px; margin: 20px 0;">
        <?php wp_nonce_field( 'gpx_form_action', 'gpx_nonce' ); ?>
        
        <p>
            <label for="gpx_name">Submitter's Name:</label><br>
            <input type="text" id="gpx_name" name="gpx_name" required style="width:100%;">
        </p>
        <p>
            <label for="gpx_track_name">GPX Track Name:</label><br>
            <input type="text" id="gpx_track_name" name="gpx_track_name" required style="width:100%;">
        </p>
        <p>
            <label for="gpx_email">Email:</label><br>
            <input type="email" id="gpx_email" name="gpx_email" required style="width:100%;">
        </p>
        <p>
            <label for="gpx_file">GPX File:</label><br>
            <input type="file" id="gpx_file" name="gpx_file" accept=".gpx" required>
        </p>
        <p>
            <input type="submit" name="gpx_form_submit" value="Submit Data" class="button button-primary">
        </p>
    </form>
    <?php
    return ob_get_clean();
}

// 3. Process Form and Save GPX Content to DB
function gpx_form_process_submission() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    $name        = sanitize_text_field( $_POST['gpx_name'] );
    $track_name  = sanitize_text_field( $_POST['gpx_track_name'] );
    $email       = sanitize_email( $_POST['gpx_email'] );

    if ( ! empty( $_FILES['gpx_file']['name'] ) ) {
        $file = $_FILES['gpx_file'];

        // Validate extension
        $ext = pathinfo( $file['name'], PATHINFO_EXTENSION );
        if ( strtolower( $ext ) !== 'gpx' ) {
            echo '<div style="color:red;">Error: Only .gpx files are allowed.</div>';
            return;
        }

        // Read file contents safely as text
        $gpx_content = file_get_contents( $file['tmp_name'] );
        
        if ( $gpx_content === false ) {
            echo '<div style="color:red;">Error reading file.</div>';
            return;
        }

        // Store into database
        $inserted = $wpdb->insert(
            $table_name,
            array(
                'name' => $name,
                'track_name' => $track_name,
                'email' => $email,
                'gpx_data' => $gpx_content // Saves full XML text structure
            ),
            array( '%s', '%s', '%s', '%s' )
        );

        if ( $inserted ) {
            echo '<div style="color:green;">Form submitted and GPX data stored successfully!</div>';
        } else {
            echo '<div style="color:red;">Database insertion failed.</div>';
        }
    }
}

// 4. Create the Admin Menu Link
add_action( 'admin_menu', 'gpx_form_add_admin_menu' );
function gpx_form_add_admin_menu() {
    add_menu_page(
        'GPX Submissions',
        'GPX Submissions',
        'manage_options',
        'gpx-submissions',
        'gpx_form_admin_page',
        'dashicons-location-alt',
        6
    );
}

// 5. Handle GPX File Download
add_action( 'admin_init', 'gpx_form_handle_download' );
function gpx_form_handle_download() {
    if ( isset( $_GET['page'] ) && $_GET['page'] === 'gpx-submissions' && isset( $_GET['action'] ) && $_GET['action'] === 'download' && isset( $_GET['id'] ) ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized user' );
        }

        check_admin_referer( 'download_gpx_' . $_GET['id'] );

        global $wpdb;
        $table_name = $wpdb->prefix . 'gpx_form_submissions';
        $id = absint( $_GET['id'] );

        $submission = $wpdb->get_row( $wpdb->prepare( "SELECT track_name, gpx_data FROM $table_name WHERE id = %d", $id ) );

        if ( $submission ) {
            $filename = sanitize_file_name( $submission->track_name );
            if ( empty( $filename ) ) {
                $filename = 'track-' . $id;
            }
            if ( ! preg_match( '/\.gpx$/i', $filename ) ) {
                $filename .= '.gpx';
            }

            if ( ob_get_level() ) {
                ob_end_clean();
            }

            header( 'Content-Description: File Transfer' );
            header( 'Content-Type: application/gpx+xml; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( 'Expires: 0' );
            header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
            header( 'Pragma: public' );
            header( 'Content-Length: ' . strlen( $submission->gpx_data ) );

            echo $submission->gpx_data;
            exit;
        } else {
            wp_die( 'GPX submission not found.' );
        }
    }
}

// 6. Render Admin Table Panel with Delete Capability
function gpx_form_admin_page() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    // Handle Delete Action
    if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete' && isset( $_GET['id'] ) ) {
        check_admin_referer( 'delete_gpx_' . $_GET['id'] );
        $id_to_delete = absint( $_GET['id'] );
        $wpdb->delete( $table_name, array( 'id' => $id_to_delete ), array( '%d' ) );
        echo '<div class="updated"><p>Submission deleted successfully.</p></div>';
    }

    // Fetch records
    $results = $wpdb->get_results( "SELECT * FROM $table_name ORDER BY time DESC" );
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">GPX Form Submissions</h1>
        <hr class="wp-header-end">

        <table class="wp-list-table widefat fixed striped table-view-list" style="margin-top: 20px;">
            <thead>
                <tr>
                    <th style="width: 50px;">ID</th>
                    <th>Date & Time</th>
                    <th>Submitter's Name</th>
                    <th>Track Name</th>
                    <th>Email</th>
                    <th>GPX File</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ( ! empty( $results ) ) : ?>
                    <?php foreach ( $results as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( $row->id ); ?></td>
                            <td><?php echo esc_html( $row->time ); ?></td>
                            <td><?php echo esc_html( $row->name ); ?></td>
                            <td><?php echo esc_html( $row->track_name ); ?></td>
                            <td><?php echo esc_html( $row->email ); ?></td>
                            <td>
                                <?php 
                                $download_url = wp_nonce_url( 
                                    admin_url( 'admin.php?page=gpx-submissions&action=download&id=' . $row->id ), 
                                    'download_gpx_' . $row->id 
                                ); 
                                ?>
                                <a href="<?php echo esc_url( $download_url ); ?>" class="button button-secondary">Download GPX</a>
                            </td>
                            <td>
                                <?php 
                                $delete_url = wp_nonce_url( 
                                    admin_url( 'admin.php?page=gpx-submissions&action=delete&id=' . $row->id ), 
                                    'delete_gpx_' . $row->id 
                                ); 
                                ?>
                                <a href="<?php echo esc_url( $delete_url ); ?>" class="button button-link-delete" onclick="return confirm('Are you sure you want to delete this item?');" style="color: #b32d2e;">Remove</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else : ?>
                    <tr>
                        <td colspan="7">No submissions found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}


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
function gpx_form_save_submission( $name, $track_name, $email, $file ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    if ( empty( $file ) || empty( $file['name'] ) || empty( $file['tmp_name'] ) ) {
        return array(
            'success' => false,
            'message' => 'Error: Please select a .gpx file to upload.',
        );
    }

    if ( isset( $file['error'] ) && (int) $file['error'] !== UPLOAD_ERR_OK ) {
        return array(
            'success' => false,
            'message' => 'Error uploading file (code ' . (int) $file['error'] . ').',
        );
    }

    // Validate extension
    $ext = pathinfo( $file['name'], PATHINFO_EXTENSION );
    if ( strtolower( $ext ) !== 'gpx' ) {
        return array(
            'success' => false,
            'message' => 'Error: Only .gpx files are allowed.',
        );
    }

    // Read file contents safely as text
    $gpx_content = file_get_contents( $file['tmp_name'] );
    if ( $gpx_content === false ) {
        return array(
            'success' => false,
            'message' => 'Error reading file.',
        );
    }

    // Store into database
    $inserted = $wpdb->insert(
        $table_name,
        array(
            'name'       => $name,
            'track_name' => $track_name,
            'email'      => $email,
            'gpx_data'   => $gpx_content, // Saves full XML text structure
        ),
        array( '%s', '%s', '%s', '%s' )
    );

    if ( $inserted ) {
        return array(
            'success' => true,
            'message' => 'GPX data uploaded and stored successfully!',
        );
    }

    return array(
        'success' => false,
        'message' => 'Database insertion failed.',
    );
}

function gpx_form_process_submission() {
    $name       = isset( $_POST['gpx_name'] ) ? sanitize_text_field( wp_unslash( $_POST['gpx_name'] ) ) : '';
    $track_name = isset( $_POST['gpx_track_name'] ) ? sanitize_text_field( wp_unslash( $_POST['gpx_track_name'] ) ) : '';
    $email      = isset( $_POST['gpx_email'] ) ? sanitize_email( wp_unslash( $_POST['gpx_email'] ) ) : '';
    $file       = isset( $_FILES['gpx_file'] ) ? $_FILES['gpx_file'] : array();

    if ( empty( $file['name'] ) ) {
        return;
    }

    $result = gpx_form_save_submission( $name, $track_name, $email, $file );
    $color  = $result['success'] ? 'green' : 'red';
    echo '<div style="color:' . esc_attr( $color ) . ';">' . esc_html( $result['message'] ) . '</div>';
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

// Shared helper to stream a GPX submission as a file download
function gpx_form_stream_download( $submission, $id ) {
    if ( ! $submission ) {
        wp_die( 'GPX submission not found.' );
    }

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
}

// 5. Handle GPX File Download (Admin)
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

        gpx_form_stream_download( $submission, $id );
    }
}

// Handle Public Front-End GPX File Download
add_action( 'init', 'gpx_form_handle_public_download' );
function gpx_form_handle_public_download() {
    if ( ! isset( $_GET['gpx_download'] ) ) {
        return;
    }

    $id = absint( $_GET['gpx_download'] );
    if ( ! $id ) {
        wp_die( 'Invalid GPX submission ID.' );
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';
    $submission = $wpdb->get_row( $wpdb->prepare( "SELECT track_name, gpx_data FROM $table_name WHERE id = %d", $id ) );

    gpx_form_stream_download( $submission, $id );
}

/**
 * Resolve and validate orderby/order parameters against an allowlist.
 */
function gpx_form_resolve_sort_params( $source, $orderby_param, $order_param, $allowed_orderby, $default_orderby = 'time', $default_order = 'desc' ) {
    $orderby = isset( $source[ $orderby_param ] ) && in_array( $source[ $orderby_param ], $allowed_orderby, true )
        ? $source[ $orderby_param ]
        : $default_orderby;

    $raw_order = isset( $source[ $order_param ] )
        ? strtolower( (string) $source[ $order_param ] )
        : strtolower( (string) $default_order );
    $order     = ( $raw_order === 'asc' ) ? 'asc' : 'desc';

    return array(
        'orderby' => $orderby,
        'order'   => $order,
    );
}

/**
 * Attach parsed GPX distance (in km) to each row and sort by distance if requested.
 */
function gpx_form_prepare_rows( $results, $orderby, $order ) {
    if ( empty( $results ) ) {
        return array();
    }

    foreach ( $results as $row ) {
        $row->distance_km = gpx_form_calculate_distance_km( $row->gpx_data );
    }

    if ( $orderby === 'distance' ) {
        usort(
            $results,
            function ( $a, $b ) use ( $order ) {
                if ( $a->distance_km === null && $b->distance_km === null ) {
                    return 0;
                }
                if ( $a->distance_km === null ) {
                    return 1;
                }
                if ( $b->distance_km === null ) {
                    return -1;
                }
                if ( $a->distance_km == $b->distance_km ) {
                    return 0;
                }

                $cmp = ( $a->distance_km < $b->distance_km ) ? -1 : 1;
                return ( $order === 'asc' ) ? $cmp : -$cmp;
            }
        );
    }

    return $results;
}

/**
 * Render a sortable table header cell for the admin submissions table.
 */
function gpx_form_render_sortable_header( $column_key, $label, $current_orderby, $current_order ) {
    $is_current = ( $current_orderby === $column_key );
    $next_order = $is_current
        ? ( $current_order === 'asc' ? 'desc' : 'asc' )
        : ( $column_key === 'time' ? 'desc' : 'asc' );
    $th_class   = $is_current
        ? 'manage-column sorted ' . $current_order
        : 'manage-column sortable ' . ( $column_key === 'time' ? 'asc' : 'desc' );
    $sort_url   = add_query_arg(
        array(
            'page'    => 'gpx-submissions',
            'orderby' => $column_key,
            'order'   => $next_order,
        ),
        admin_url( 'admin.php' )
    );
    ?>
    <th scope="col" class="<?php echo esc_attr( $th_class ); ?>">
        <a href="<?php echo esc_url( $sort_url ); ?>">
            <span><?php echo esc_html( $label ); ?></span>
            <span class="sorting-indicators">
                <span class="sorting-indicator asc" aria-hidden="true"></span>
                <span class="sorting-indicator desc" aria-hidden="true"></span>
            </span>
        </a>
    </th>
    <?php
}

// 6. Render Admin Table Panel with Upload & Delete Capability
function gpx_form_admin_page() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    // Handle Admin Upload Action
    if ( isset( $_POST['gpx_admin_upload'] ) ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorized user' );
        }
        check_admin_referer( 'gpx_admin_upload_action', 'gpx_admin_nonce' );

        $current_user = wp_get_current_user();
        $name         = ! empty( $_POST['gpx_name'] )
            ? sanitize_text_field( wp_unslash( $_POST['gpx_name'] ) )
            : ( ! empty( $current_user->display_name ) ? $current_user->display_name : 'Admin' );
        $email        = ! empty( $_POST['gpx_email'] )
            ? sanitize_email( wp_unslash( $_POST['gpx_email'] ) )
            : ( ! empty( $current_user->user_email ) ? $current_user->user_email : '' );
        $track_name   = isset( $_POST['gpx_track_name'] )
            ? sanitize_text_field( wp_unslash( $_POST['gpx_track_name'] ) )
            : '';

        $file = isset( $_FILES['gpx_file'] ) ? $_FILES['gpx_file'] : array();
        if ( empty( $track_name ) && ! empty( $file['name'] ) ) {
            $track_name = sanitize_text_field( pathinfo( $file['name'], PATHINFO_FILENAME ) );
        }

        $upload_result = gpx_form_save_submission( $name, $track_name, $email, $file );
        $notice_class  = $upload_result['success'] ? 'notice notice-success is-dismissible' : 'notice notice-error';
        echo '<div class="' . esc_attr( $notice_class ) . '"><p>' . esc_html( $upload_result['message'] ) . '</p></div>';
    }

    // Handle Delete Action
    if ( isset( $_GET['action'] ) && $_GET['action'] === 'delete' && isset( $_GET['id'] ) ) {
        check_admin_referer( 'delete_gpx_' . $_GET['id'] );
        $id_to_delete = absint( $_GET['id'] );
        $wpdb->delete( $table_name, array( 'id' => $id_to_delete ), array( '%d' ) );
        echo '<div class="updated"><p>Submission deleted successfully.</p></div>';
    }

    $current_user  = wp_get_current_user();
    $default_name  = ! empty( $current_user->display_name ) ? $current_user->display_name : '';
    $default_email = ! empty( $current_user->user_email ) ? $current_user->user_email : '';

    $sort    = gpx_form_resolve_sort_params(
        $_GET,
        'orderby',
        'order',
        array( 'time', 'name', 'track_name', 'distance' ),
        'time',
        'desc'
    );
    $orderby = $sort['orderby'];
    $order   = $sort['order'];

    $sql_columns = array(
        'time'       => 'time',
        'name'       => 'name',
        'track_name' => 'track_name',
    );
    $orderby_sql = isset( $sql_columns[ $orderby ] ) ? $sql_columns[ $orderby ] : 'time';
    $order_sql   = isset( $sql_columns[ $orderby ] ) ? strtoupper( $order ) : 'DESC';

    // Fetch records and attach distances (also sorting by distance if requested)
    $results = $wpdb->get_results( "SELECT * FROM $table_name ORDER BY $orderby_sql $order_sql" );
    $results = gpx_form_prepare_rows( $results, $orderby, $order );
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">GPX Form Submissions</h1>
        <hr class="wp-header-end">

        <div class="card" style="max-width: 600px; margin: 15px 0 20px; padding: 15px 20px;">
            <h2 style="margin-top: 0;">Upload GPX File</h2>
            <form action="" method="POST" enctype="multipart/form-data">
                <?php wp_nonce_field( 'gpx_admin_upload_action', 'gpx_admin_nonce' ); ?>
                <table class="form-table" role="presentation" style="margin-top: 0;">
                    <tr>
                        <th scope="row"><label for="gpx_admin_track_name">Track Name</label></th>
                        <td><input type="text" id="gpx_admin_track_name" name="gpx_track_name" class="regular-text" placeholder="Optional (defaults to filename)"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gpx_admin_name">Submitter's Name</label></th>
                        <td><input type="text" id="gpx_admin_name" name="gpx_name" class="regular-text" value="<?php echo esc_attr( $default_name ); ?>" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gpx_admin_email">Email</label></th>
                        <td><input type="email" id="gpx_admin_email" name="gpx_email" class="regular-text" value="<?php echo esc_attr( $default_email ); ?>" required></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gpx_admin_file">GPX File</label></th>
                        <td><input type="file" id="gpx_admin_file" name="gpx_file" accept=".gpx" required></td>
                    </tr>
                </table>
                <p class="submit" style="margin-bottom: 0; padding-bottom: 0;">
                    <input type="submit" name="gpx_admin_upload" value="Upload GPX" class="button button-primary">
                </p>
            </form>
        </div>

        <table class="wp-list-table widefat fixed striped table-view-list" style="margin-top: 20px;">
            <thead>
                <tr>
                    <th scope="col" style="width: 50px;">ID</th>
                    <?php gpx_form_render_sortable_header( 'time', 'Date & Time', $orderby, $order ); ?>
                    <?php gpx_form_render_sortable_header( 'name', "Submitter's Name", $orderby, $order ); ?>
                    <?php gpx_form_render_sortable_header( 'track_name', 'Track Name', $orderby, $order ); ?>
                    <th scope="col">Email</th>
                    <?php gpx_form_render_sortable_header( 'distance', 'Distance', $orderby, $order ); ?>
                    <th scope="col">GPX File</th>
                    <th scope="col">Actions</th>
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
                            <td><?php echo esc_html( gpx_form_format_distance_value( $row->distance_km, 'mi' ) ); ?></td>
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
                        <td colspan="8">No submissions found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * Calculate great-circle distance in kilometers between two coordinates.
 */
function gpx_form_haversine_km( $lat1, $lon1, $lat2, $lon2 ) {
    $earth_radius_km = 6371.0;
    $d_lat           = deg2rad( $lat2 - $lat1 );
    $d_lon           = deg2rad( $lon2 - $lon1 );

    $a = sin( $d_lat / 2 ) * sin( $d_lat / 2 )
       + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) )
       * sin( $d_lon / 2 ) * sin( $d_lon / 2 );

    $c = 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
    return $earth_radius_km * $c;
}

/**
 * Parse a DOMNodeList of GPX point elements into coordinate/elevation/distance points.
 */
function gpx_form_extract_segment_points( $point_nodes, &$running_km ) {
    $segment  = array();
    $prev_lat = null;
    $prev_lon = null;

    foreach ( $point_nodes as $pt ) {
        if ( ! $pt->hasAttribute( 'lat' ) || ! $pt->hasAttribute( 'lon' ) ) {
            continue;
        }

        $lat_raw = $pt->getAttribute( 'lat' );
        $lon_raw = $pt->getAttribute( 'lon' );
        if ( ! is_numeric( $lat_raw ) || ! is_numeric( $lon_raw ) ) {
            continue;
        }

        $lat = (float) $lat_raw;
        $lon = (float) $lon_raw;

        if ( $prev_lat !== null && $prev_lon !== null ) {
            $running_km += gpx_form_haversine_km( $prev_lat, $prev_lon, $lat, $lon );
        }

        $ele       = null;
        $ele_nodes = $pt->getElementsByTagNameNS( '*', 'ele' );
        if ( $ele_nodes->length > 0 ) {
            $ele_raw = trim( $ele_nodes->item( 0 )->nodeValue );
            if ( is_numeric( $ele_raw ) ) {
                $ele = (float) $ele_raw;
            }
        }

        $segment[] = array(
            'lat'     => $lat,
            'lon'     => $lon,
            'ele'     => $ele,
            'dist_km' => $running_km,
        );

        $prev_lat = $lat;
        $prev_lon = $lon;
    }

    return $segment;
}

/**
 * Parse GPX XML content into segments of points (lat, lon, ele, dist_km) and total_km.
 * Returns null if XML cannot be parsed.
 */
function gpx_form_parse_gpx_points( $gpx_data ) {
    if ( empty( $gpx_data ) || ! is_string( $gpx_data ) ) {
        return null;
    }

    $prev_errors = libxml_use_internal_errors( true );
    $dom         = new DOMDocument();
    $loaded      = $dom->loadXML( $gpx_data, LIBXML_NONET );
    libxml_clear_errors();
    libxml_use_internal_errors( $prev_errors );

    if ( ! $loaded ) {
        return null;
    }

    $total_km      = 0.0;
    $segments_data = array();
    $segments      = $dom->getElementsByTagNameNS( '*', 'trkseg' );

    if ( $segments->length > 0 ) {
        foreach ( $segments as $seg ) {
            $pts = gpx_form_extract_segment_points( $seg->getElementsByTagNameNS( '*', 'trkpt' ), $total_km );
            if ( ! empty( $pts ) ) {
                $segments_data[] = $pts;
            }
        }
    } else {
        // Fallback to routes (<rte>/<rtept>) if no track segments exist.
        $routes = $dom->getElementsByTagNameNS( '*', 'rte' );
        foreach ( $routes as $rte ) {
            $pts = gpx_form_extract_segment_points( $rte->getElementsByTagNameNS( '*', 'rtept' ), $total_km );
            if ( ! empty( $pts ) ) {
                $segments_data[] = $pts;
            }
        }
    }

    return array(
        'segments' => $segments_data,
        'total_km' => $total_km,
    );
}

/**
 * Parse GPX XML content and calculate total track (or route) distance in km.
 * Returns null if XML cannot be parsed.
 */
function gpx_form_calculate_distance_km( $gpx_data ) {
    $parsed = gpx_form_parse_gpx_points( $gpx_data );
    return $parsed === null ? null : $parsed['total_km'];
}

/**
 * Format a precomputed distance (in km) as 'km' or 'mi'. Returns 'N/A' if null.
 */
function gpx_form_format_distance_value( $distance_km, $unit = 'km' ) {
    if ( $distance_km === null ) {
        return 'N/A';
    }

    if ( strtolower( trim( $unit ) ) === 'mi' ) {
        return number_format_i18n( $distance_km * 0.621371, 2 ) . ' mi';
    }

    return number_format_i18n( $distance_km, 2 ) . ' km';
}

/**
 * Format GPX distance in 'km' or 'mi'. Returns 'N/A' if GPX data cannot be parsed.
 */
function gpx_form_format_distance( $gpx_data, $unit = 'km' ) {
    return gpx_form_format_distance_value( gpx_form_calculate_distance_km( $gpx_data ), $unit );
}

/**
 * Render a sortable table header cell for the front-end [gpx_tracks_list] shortcode.
 */
function gpx_form_render_public_sortable_header( $column_key, $label, $current_orderby, $current_order ) {
    $is_current = ( $current_orderby === $column_key );
    $next_order = $is_current ? ( $current_order === 'asc' ? 'desc' : 'asc' ) : 'asc';
    $aria_sort  = $is_current ? ( $current_order === 'asc' ? 'ascending' : 'descending' ) : 'none';
    $indicator  = $is_current ? ( $current_order === 'asc' ? '▲' : '▼' ) : '⇅';
    $sort_url   = add_query_arg(
        array(
            'gpx_orderby' => $column_key,
            'gpx_order'   => $next_order,
        )
    );
    ?>
    <th scope="col" aria-sort="<?php echo esc_attr( $aria_sort ); ?>" style="text-align: left; padding: 10px; border-bottom: 2px solid #ddd;">
        <a href="<?php echo esc_url( $sort_url ); ?>" style="text-decoration: none; color: inherit; display: inline-flex; align-items: center; gap: 4px;">
            <span><?php echo esc_html( $label ); ?></span>
            <span aria-hidden="true" style="font-size: 0.85em; opacity: <?php echo $is_current ? '1' : '0.45'; ?>;"><?php echo esc_html( $indicator ); ?></span>
        </a>
    </th>
    <?php
}

// 7. Create the Shortcode for the Front-End GPX List [gpx_tracks_list]
add_shortcode( 'gpx_tracks_list', 'gpx_form_list_shortcode' );
function gpx_form_list_shortcode( $atts ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    $atts = shortcode_atts(
        array(
            'unit'    => 'km',
            'orderby' => 'time',
            'order'   => 'desc',
        ),
        $atts,
        'gpx_tracks_list'
    );

    $allowed_columns = array( 'track_name', 'distance', 'time' );
    $defaults        = gpx_form_resolve_sort_params( $atts, 'orderby', 'order', $allowed_columns, 'time', 'desc' );
    $sort            = gpx_form_resolve_sort_params( $_GET, 'gpx_orderby', 'gpx_order', $allowed_columns, $defaults['orderby'], $defaults['order'] );
    $orderby         = $sort['orderby'];
    $order           = $sort['order'];

    $sql_columns = array(
        'time'       => 'time',
        'track_name' => 'track_name',
    );
    $orderby_sql = isset( $sql_columns[ $orderby ] ) ? $sql_columns[ $orderby ] : 'time';
    $order_sql   = isset( $sql_columns[ $orderby ] ) ? strtoupper( $order ) : 'DESC';

    $results = $wpdb->get_results( "SELECT id, track_name, gpx_data FROM $table_name ORDER BY $orderby_sql $order_sql" );
    $results = gpx_form_prepare_rows( $results, $orderby, $order );

    ob_start();
    if ( empty( $results ) ) {
        echo '<p>No GPX files found.</p>';
        return ob_get_clean();
    }
    ?>
    <table class="gpx-tracks-list" style="width: 100%; border-collapse: collapse; margin: 20px 0;">
        <thead>
            <tr>
                <?php gpx_form_render_public_sortable_header( 'track_name', 'Track Name', $orderby, $order ); ?>
                <?php gpx_form_render_public_sortable_header( 'distance', 'Distance', $orderby, $order ); ?>
                <th scope="col" style="text-align: left; padding: 10px; border-bottom: 2px solid #ddd;">Download</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ( $results as $row ) : ?>
                <?php
                $distance_display = gpx_form_format_distance_value( $row->distance_km, $atts['unit'] );
                $track_title      = ! empty( $row->track_name ) ? $row->track_name : 'Track #' . $row->id;
                $download_url     = add_query_arg( 'gpx_download', $row->id, home_url( '/' ) );
                ?>
                <tr>
                    <td style="padding: 10px; border-bottom: 1px solid #eee;"><?php echo esc_html( $track_title ); ?></td>
                    <td style="padding: 10px; border-bottom: 1px solid #eee;"><?php echo esc_html( $distance_display ); ?></td>
                    <td style="padding: 10px; border-bottom: 1px solid #eee;">
                        <a href="<?php echo esc_url( $download_url ); ?>" class="button gpx-download-link">Download GPX</a>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    if ( current_user_can( 'manage_options' ) ) {
        $admin_url = admin_url( 'admin.php?page=gpx-submissions' );
        echo '<div style="position: fixed; bottom: 20px; right: 20px;"><a href="' . esc_url( $admin_url ) . '" class="button button-primary">Go to Admin Panel</a></div>';
    }
    return ob_get_clean();
}

/**
 * Downsample a sequential array of points to at most $max_points, preserving endpoints.
 */
function gpx_form_downsample_points( $points, $max_points = 300 ) {
    $count = count( $points );
    if ( $count <= $max_points || $max_points < 2 ) {
        return $points;
    }

    $sampled = array();
    $step    = ( $count - 1 ) / ( $max_points - 1 );
    for ( $i = 0; $i < $max_points; $i++ ) {
        $index     = (int) round( $i * $step );
        $sampled[] = $points[ $index ];
    }

    return $sampled;
}

/**
 * Extract elevation profile data (in feet vs distance in miles) from parsed GPX segments.
 */
function gpx_form_extract_elevation_profile( $parsed ) {
    if ( empty( $parsed['segments'] ) ) {
        return null;
    }

    $points  = array();
    $min_ft  = null;
    $max_ft  = null;
    $gain_ft = 0.0;

    foreach ( $parsed['segments'] as $segment ) {
        $prev_ft = null;
        foreach ( $segment as $pt ) {
            if ( $pt['ele'] === null ) {
                continue;
            }

            $ele_ft  = $pt['ele'] * 3.28084;
            $dist_mi = $pt['dist_km'] * 0.621371;

            if ( $min_ft === null || $ele_ft < $min_ft ) {
                $min_ft = $ele_ft;
            }
            if ( $max_ft === null || $ele_ft > $max_ft ) {
                $max_ft = $ele_ft;
            }
            if ( $prev_ft !== null && $ele_ft > $prev_ft ) {
                $gain_ft += ( $ele_ft - $prev_ft );
            }

            $points[] = array(
                'dist_mi' => $dist_mi,
                'ele_ft'  => $ele_ft,
            );
            $prev_ft  = $ele_ft;
        }
    }

    if ( count( $points ) < 2 ) {
        return null;
    }

    return array(
        'points'  => gpx_form_downsample_points( $points, 300 ),
        'min_ft'  => $min_ft,
        'max_ft'  => $max_ft,
        'gain_ft' => $gain_ft,
    );
}

/**
 * Render an inline SVG map of the GPX route path.
 */
function gpx_form_render_route_svg( $parsed ) {
    if ( empty( $parsed['segments'] ) ) {
        return '<p>No route coordinates found in this GPX file.</p>';
    }

    $min_lat = null;
    $max_lat = null;
    $min_lon = null;
    $max_lon = null;

    foreach ( $parsed['segments'] as $segment ) {
        foreach ( $segment as $pt ) {
            $min_lat = ( $min_lat === null || $pt['lat'] < $min_lat ) ? $pt['lat'] : $min_lat;
            $max_lat = ( $max_lat === null || $pt['lat'] > $max_lat ) ? $pt['lat'] : $max_lat;
            $min_lon = ( $min_lon === null || $pt['lon'] < $min_lon ) ? $pt['lon'] : $min_lon;
            $max_lon = ( $max_lon === null || $pt['lon'] > $max_lon ) ? $pt['lon'] : $max_lon;
        }
    }

    $width     = 600;
    $height    = 300;
    $pad       = 24;
    $mid_lat   = ( $min_lat + $max_lat ) / 2.0;
    $lon_scale = max( 0.01, cos( deg2rad( $mid_lat ) ) );

    $span_x = ( $max_lon - $min_lon ) * $lon_scale;
    $span_y = $max_lat - $min_lat;
    $draw_w = $width - ( 2 * $pad );
    $draw_h = $height - ( 2 * $pad );

    if ( $span_x <= 0 && $span_y <= 0 ) {
        $scale    = 1.0;
        $offset_x = $width / 2.0;
        $offset_y = $height / 2.0;
    } else {
        $scale_x  = ( $span_x > 0 ) ? ( $draw_w / $span_x ) : PHP_FLOAT_MAX;
        $scale_y  = ( $span_y > 0 ) ? ( $draw_h / $span_y ) : PHP_FLOAT_MAX;
        $scale    = min( $scale_x, $scale_y );
        $offset_x = ( $width - ( $span_x * $scale ) ) / 2.0;
        $offset_y = ( $height - ( $span_y * $scale ) ) / 2.0;
    }

    $polylines   = '';
    $start_point = null;
    $end_point   = null;

    foreach ( $parsed['segments'] as $segment ) {
        $sampled = gpx_form_downsample_points( $segment, 300 );
        $coords  = array();
        foreach ( $sampled as $pt ) {
            $sx       = round( $offset_x + ( ( $pt['lon'] - $min_lon ) * $lon_scale * $scale ), 2 );
            $sy       = round( $offset_y + ( ( $max_lat - $pt['lat'] ) * $scale ), 2 );
            $coords[] = $sx . ',' . $sy;
            if ( $start_point === null ) {
                $start_point = array( $sx, $sy );
            }
            $end_point = array( $sx, $sy );
        }
        $polylines .= '<polyline fill="none" stroke="#2271b1" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="' . esc_attr( implode( ' ', $coords ) ) . '" />';
    }

    $markers = '';
    if ( $start_point !== null ) {
        $markers .= '<circle cx="' . esc_attr( $start_point[0] ) . '" cy="' . esc_attr( $start_point[1] ) . '" r="5" fill="#1e8e3e" stroke="#ffffff" stroke-width="2" />';
    }
    if ( $end_point !== null ) {
        $markers .= '<circle cx="' . esc_attr( $end_point[0] ) . '" cy="' . esc_attr( $end_point[1] ) . '" r="5" fill="#d93025" stroke="#ffffff" stroke-width="2" />';
    }

    $svg  = '<svg class="gpx-route-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="GPX route map" style="width: 100%; height: auto; display: block; background: #f8f9fa; border: 1px solid #e2e4e7; border-radius: 4px;">';
    $svg .= $polylines . $markers;
    $svg .= '</svg>';
    $svg .= '<div style="font-size: 12px; color: #555; margin-top: 6px; display: flex; gap: 16px;">';
    $svg .= '<span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#1e8e3e;margin-right:4px;"></span>Start</span>';
    $svg .= '<span><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#d93025;margin-right:4px;"></span>Finish</span>';
    $svg .= '</div>';

    return $svg;
}

/**
 * Render an inline SVG elevation profile chart (elevation in ft vs distance in mi).
 */
function gpx_form_render_elevation_svg( $profile ) {
    if ( $profile === null || empty( $profile['points'] ) ) {
        return '<p>Elevation data is not available for this GPX file.</p>';
    }

    $width  = 600;
    $height = 220;
    $left   = 58;
    $right  = 20;
    $top    = 18;
    $bottom = 34;
    $plot_w = $width - $left - $right;
    $plot_h = $height - $top - $bottom;

    $min_ft = $profile['min_ft'];
    $max_ft = $profile['max_ft'];
    $range  = $max_ft - $min_ft;
    if ( $range <= 0.0 ) {
        $y_min = $min_ft - 10.0;
        $y_max = $max_ft + 10.0;
    } else {
        $pad   = $range * 0.08;
        $y_min = $min_ft - $pad;
        $y_max = $max_ft + $pad;
    }

    $last_pt  = end( $profile['points'] );
    $max_dist = max( 0.01, (float) $last_pt['dist_mi'] );

    $line_coords = array();
    foreach ( $profile['points'] as $pt ) {
        $px            = round( $left + ( ( $pt['dist_mi'] / $max_dist ) * $plot_w ), 2 );
        $py            = round( $top + $plot_h - ( ( ( $pt['ele_ft'] - $y_min ) / ( $y_max - $y_min ) ) * $plot_h ), 2 );
        $line_coords[] = $px . ',' . $py;
    }

    $baseline_y  = round( $top + $plot_h, 2 );
    $first_x     = round( $left, 2 );
    $last_x      = round( $left + $plot_w, 2 );
    $area_coords = array_merge(
        array( $first_x . ',' . $baseline_y ),
        $line_coords,
        array( $last_x . ',' . $baseline_y )
    );

    $grid = '';
    for ( $i = 0; $i <= 4; $i++ ) {
        $ratio = $i / 4.0;
        $gy    = round( $top + $plot_h - ( $ratio * $plot_h ), 2 );
        $val   = number_format_i18n( $y_min + ( $ratio * ( $y_max - $y_min ) ), 0 ) . ' ft';
        $grid .= '<line x1="' . $left . '" y1="' . $gy . '" x2="' . ( $width - $right ) . '" y2="' . $gy . '" stroke="#e5e7eb" stroke-width="1" />';
        $grid .= '<text x="' . ( $left - 6 ) . '" y="' . ( $gy + 4 ) . '" text-anchor="end" font-size="11" fill="#555">' . esc_html( $val ) . '</text>';
    }

    $x_labels = '';
    foreach ( array( 0.0, 0.5, 1.0 ) as $ratio ) {
        $lx        = round( $left + ( $ratio * $plot_w ), 2 );
        $anchor    = $ratio === 0.0 ? 'start' : ( $ratio === 1.0 ? 'end' : 'middle' );
        $dist_lbl  = number_format_i18n( $ratio * $max_dist, 2 ) . ' mi';
        $x_labels .= '<text x="' . $lx . '" y="' . ( $height - 10 ) . '" text-anchor="' . $anchor . '" font-size="11" fill="#555">' . esc_html( $dist_lbl ) . '</text>';
    }

    $svg  = '<svg class="gpx-elevation-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="GPX elevation profile" style="width: 100%; height: auto; display: block; background: #ffffff; border: 1px solid #e2e4e7; border-radius: 4px;">';
    $svg .= $grid . $x_labels;
    $svg .= '<polygon fill="rgba(34, 113, 177, 0.18)" points="' . esc_attr( implode( ' ', $area_coords ) ) . '" />';
    $svg .= '<polyline fill="none" stroke="#2271b1" stroke-width="2" stroke-linejoin="round" points="' . esc_attr( implode( ' ', $line_coords ) ) . '" />';
    $svg .= '</svg>';

    return $svg;
}

// 8. Create the Shortcode for Displaying GPX Route, Distance (mi), and Elevation Profile [gpx_route]
add_shortcode( 'gpx_route', 'gpx_form_route_shortcode' );
function gpx_form_route_shortcode( $atts ) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'gpx_form_submissions';

    $atts = shortcode_atts(
        array(
            'id'    => '',
            'track' => '',
        ),
        $atts,
        'gpx_route'
    );

    $requested_id = ! empty( $atts['id'] )
        ? absint( $atts['id'] )
        : ( isset( $_GET['gpx_route_id'] ) ? absint( $_GET['gpx_route_id'] ) : 0 );

    if ( $requested_id > 0 ) {
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, track_name, gpx_data FROM $table_name WHERE id = %d", $requested_id ) );
    } elseif ( ! empty( $atts['track'] ) ) {
        $track_query = sanitize_text_field( $atts['track'] );
        $row         = $wpdb->get_row( $wpdb->prepare( "SELECT id, track_name, gpx_data FROM $table_name WHERE track_name = %s ORDER BY time DESC LIMIT 1", $track_query ) );
    } else {
        $row = $wpdb->get_row( "SELECT id, track_name, gpx_data FROM $table_name ORDER BY time DESC LIMIT 1" );
    }

    if ( ! $row ) {
        return '<p>GPX route not found.</p>';
    }

    $parsed = gpx_form_parse_gpx_points( $row->gpx_data );
    if ( $parsed === null ) {
        return '<p>Unable to parse GPX route data.</p>';
    }

    $track_title      = ! empty( $row->track_name ) ? $row->track_name : 'Track #' . $row->id;
    $distance_display = gpx_form_format_distance_value( $parsed['total_km'], 'mi' );
    $profile          = gpx_form_extract_elevation_profile( $parsed );

    ob_start();
    ?>
    <div class="gpx-route-card" style="border: 1px solid #ddd; border-radius: 6px; padding: 16px; margin: 20px 0; background: #fff;">
        <div class="gpx-route-header" style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 12px; margin-bottom: 14px; border-bottom: 1px solid #eee; padding-bottom: 10px;">
            <h3 class="gpx-route-title" style="margin: 0;"><?php echo esc_html( $track_title ); ?></h3>
            <div class="gpx-route-stats" style="font-size: 0.95em; color: #444;">
                <strong>Distance:</strong> <?php echo esc_html( $distance_display ); ?>
                <?php if ( $profile !== null ) : ?>
                    &nbsp;|&nbsp; <strong>Elev. Gain:</strong> <?php echo esc_html( number_format_i18n( $profile['gain_ft'], 0 ) . ' ft' ); ?>
                    &nbsp;|&nbsp; <strong>Min / Max:</strong> <?php echo esc_html( number_format_i18n( $profile['min_ft'], 0 ) . ' ft / ' . number_format_i18n( $profile['max_ft'], 0 ) . ' ft' ); ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="gpx-route-map" style="margin-bottom: 16px;">
            <div style="font-weight: 600; margin-bottom: 6px;">Route</div>
            <?php echo gpx_form_render_route_svg( $parsed ); ?>
        </div>
        <div class="gpx-route-elevation">
            <div style="font-weight: 600; margin-bottom: 6px;">Elevation Profile</div>
            <?php echo gpx_form_render_elevation_svg( $profile ); ?>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

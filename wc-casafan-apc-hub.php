<?php
/**
 * Plugin Name: WooCommerce Casafan & APC Hypaship Fulfillment Hub
 * Description: One-click Casafan PO email sender (auto-incrementing from 2952), APC Hypaship v3 API shipping label generator, single & batch Zebra PDF label printing, live search/filtering, status syncing, and consignment cancellation.
 * Version: 2.47.54
 * Author: Henley Fan
 * Requires Plugins: woocommerce
 * GitHub Plugin URI: Xeroom/Henley-Fan-Fulfillment-Hub
 * Primary Branch: main
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/includes/dhl-tracker.php';

// 1. Register Admin Menu & Settings Submenu
add_action( 'admin_menu', 'wcfh_register_admin_menus' );
function wcfh_register_admin_menus() {
    add_submenu_page(
        'woocommerce',
        'Henley Fan Fulfillment Hub',
        'HFC FF Hub',
        'manage_woocommerce',
        'wc-casafan-apc-hub',
        'wcfh_render_dashboard_page'
    );

    add_submenu_page(
        'woocommerce',
        'Fulfillment Settings',
        'Fulfillment Settings',
        'manage_woocommerce',
        'wc-casafan-apc-settings',
        'wcfh_render_settings_page'
    );

    add_submenu_page(
        'woocommerce',
        'Hub Diagnostics',
        'Hub Diagnostics',
        'manage_woocommerce',
        'wc-casafan-apc-diagnostics',
        'wcfh_render_diagnostics_page'
    );
}

function wcfh_fast_order_entry_url() {
    global $menu, $submenu;

    $items = array_values( (array) $menu );
    foreach ( (array) $submenu as $group ) {
        $items = array_merge( $items, array_values( (array) $group ) );
    }
    foreach ( $items as $item ) {
        if ( ! is_array( $item ) || empty( $item[0] ) || empty( $item[2] ) ) {
            continue;
        }
        $label = strtolower( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $item[0] ) ) ) );
        $label = trim( preg_replace( '/[\s\x{00a0}]*\d+\s*$/u', '', $label ) );
        $is_fast_order_entry = in_array(
            $label,
            array( 'fast order entry', 'fast orders', 'phone orders', 'phone order', 'quick order entry', 'quick orders', 'add order' ),
            true
        ) || (
            false !== strpos( $label, 'order' )
            && ( false !== strpos( $label, 'entry' ) || false !== strpos( $label, 'phone' ) || false !== strpos( $label, 'fast' ) || false !== strpos( $label, 'quick' ) )
        );
        if ( ! $is_fast_order_entry ) {
            continue;
        }

        $slug = (string) $item[2];
        if ( 0 === strpos( $slug, 'http://' ) || 0 === strpos( $slug, 'https://' ) ) {
            return $slug;
        }
        if ( false !== strpos( $slug, '.php' ) ) {
            return admin_url( $slug );
        }
        return admin_url( 'admin.php?page=' . rawurlencode( $slug ) );
    }

    if (
        class_exists( 'WC_Phone_Orders_Loader' )
        || (
            function_exists( 'is_plugin_active' )
            && is_plugin_active( 'phone-orders-for-woocommerce/phone-orders-for-woocommerce.php' )
        )
    ) {
        return admin_url( 'admin.php?page=phone-orders-for-woocommerce' );
    }

    return add_query_arg( 'post_type', 'shop_order', admin_url( 'post-new.php' ) );
}

// ---- Hub index table: one row per order so search and the dashboard use indexed lookups instead of scanning order meta. ----
function wcfh_index_table() {
    global $wpdb;
    return $wpdb->prefix . 'wcfh_orders';
}

function wcfh_index_months() {
    return max( 0, (int) get_option( 'wcfh_index_months', 12 ) );
}

// Months of orders held in the index; 0 means every order.
function wcfh_index_cutoff_ts() {
    if ( wcfh_index_months() === 0 ) {
        return 0;
    }
    return strtotime( '-' . wcfh_index_months() . ' months', current_time( 'timestamp' ) );
}

add_action( 'admin_init', 'wcfh_index_install' );
function wcfh_index_install() {
    global $wpdb;
    if ( get_option( 'wcfh_index_db_version' ) === '2' ) {
        return;
    }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = wcfh_index_table();
    dbDelta( "CREATE TABLE {$table} (
  order_id BIGINT UNSIGNED NOT NULL,
  order_number VARCHAR(40) NOT NULL DEFAULT '',
  wc_status VARCHAR(20) NOT NULL DEFAULT '',
  fulfillment_status VARCHAR(20) NOT NULL DEFAULT '',
  date_created DATETIME NULL,
  date_modified DATETIME NULL,
  customer_name VARCHAR(190) NOT NULL DEFAULT '',
  postcode VARCHAR(12) NOT NULL DEFAULT '',
  po_number VARCHAR(60) NOT NULL DEFAULT '',
  xero_invoice VARCHAR(60) NOT NULL DEFAULT '',
  apc_consignment VARCHAR(40) NOT NULL DEFAULT '',
  apc_order_id VARCHAR(40) NOT NULL DEFAULT '',
  apc_location VARCHAR(10) NOT NULL DEFAULT '',
  parcel_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  booked_at DATETIME NULL,
  search_text TEXT NOT NULL,
  PRIMARY KEY  (order_id),
  KEY wc_status_date (wc_status,date_created),
  KEY date_created (date_created),
  KEY fulfillment (fulfillment_status),
  KEY booked_at (booked_at),
  KEY po_number (po_number),
  KEY xero_invoice (xero_invoice),
  KEY apc_consignment (apc_consignment)
) " . $wpdb->get_charset_collate() . ';' );
    update_option( 'wcfh_index_db_version', '2', false );
    wcfh_index_start_backfill();
}

function wcfh_index_row( $order ) {
    $parts = array(
        $order->get_order_number(),
        $order->get_formatted_billing_full_name(),
        $order->get_formatted_shipping_full_name(),
        $order->get_billing_company(),
        $order->get_shipping_company(),
        $order->get_billing_email(),
        $order->get_billing_phone(),
        $order->get_billing_postcode(),
        $order->get_shipping_postcode(),
        $order->get_shipping_address_1(),
        $order->get_billing_address_1(),
        $order->get_meta( '_apc_consignment_number' ),
        $order->get_meta( '_apc_order_id' ),
        $order->get_meta( '_casafan_po_number' ),
        wcfh_get_order_invoice_number( $order ),
        $order->get_meta( '_order_number' ),
        $order->get_meta( '_wcfh_dhl_tracking' ),
        $order->get_meta( '_wcfh_dhl_waybill' ),
    );
    foreach ( $order->get_items() as $item ) {
        $parts[] = $item->get_name();
        $product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
        if ( $product ) {
            $parts[] = $product->get_sku();
        }
    }
    $created  = $order->get_date_created();
    $modified = $order->get_date_modified();
    $booked   = (string) $order->get_meta( '_apc_booked_at' );

    return array(
        'order_id'           => $order->get_id(),
        'order_number'       => mb_substr( (string) $order->get_order_number(), 0, 40 ),
        'wc_status'          => mb_substr( (string) $order->get_status(), 0, 20 ),
        'fulfillment_status' => mb_substr( (string) wcfh_get_order_fulfillment_status( $order ), 0, 20 ),
        'date_created'       => $created ? $created->date( 'Y-m-d H:i:s' ) : null,
        'date_modified'      => $modified ? $modified->date( 'Y-m-d H:i:s' ) : null,
        'customer_name'      => mb_substr( (string) ( $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name() ), 0, 190 ),
        'postcode'           => mb_substr( (string) ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ), 0, 12 ),
        'po_number'          => mb_substr( (string) $order->get_meta( '_casafan_po_number' ), 0, 60 ),
        'xero_invoice'       => mb_substr( (string) wcfh_get_order_invoice_number( $order ), 0, 60 ),
        'apc_consignment'    => mb_substr( (string) $order->get_meta( '_apc_consignment_number' ), 0, 40 ),
        'apc_order_id'       => mb_substr( (string) $order->get_meta( '_apc_order_id' ), 0, 40 ),
        'apc_location'       => mb_substr( (string) $order->get_meta( '_apc_location' ), 0, 10 ),
        'parcel_count'       => min( 65535, absint( $order->get_meta( '_apc_parcel_count' ) ) ),
        'booked_at'          => ( $booked !== '' && strtotime( $booked ) ) ? gmdate( 'Y-m-d H:i:s', strtotime( $booked ) ) : null,
        'search_text'        => strtolower( implode( ' ', array_filter( array_map( 'strval', $parts ) ) ) ),
    );
}

function wcfh_index_save_order( $order_id, $order = null ) {
    global $wpdb;
    if ( get_option( 'wcfh_index_db_version' ) !== '2' ) {
        return;
    }
    if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_items' ) ) ) {
        $order = wc_get_order( $order_id );
    }
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) || $order->get_type() !== 'shop_order' ) {
        return;
    }
    $wpdb->replace( wcfh_index_table(), wcfh_index_row( $order ) );
}
add_action( 'woocommerce_new_order', 'wcfh_index_save_order', 20, 2 );
add_action( 'woocommerce_update_order', 'wcfh_index_save_order', 20, 2 );

add_action( 'woocommerce_delete_order', 'wcfh_index_delete_order' );
add_action( 'woocommerce_trash_order', 'wcfh_index_delete_order' );
function wcfh_index_delete_order( $order_id ) {
    global $wpdb;
    $wpdb->delete( wcfh_index_table(), array( 'order_id' => absint( $order_id ) ), array( '%d' ) );
}

function wcfh_index_start_backfill() {
    update_option( 'wcfh_index_state', array( 'done' => false, 'offset' => 0, 'indexed' => 0 ), false );
    if ( ! wp_next_scheduled( 'wcfh_index_backfill_batch' ) ) {
        wp_schedule_single_event( time() + 5, 'wcfh_index_backfill_batch' );
    }
}

add_action( 'wcfh_index_backfill_batch', 'wcfh_index_backfill_batch' );
// Indexes one batch of orders from the last N months; returns true when the backfill is complete.
function wcfh_index_backfill_batch() {
    global $wpdb;
    $state = get_option( 'wcfh_index_state' );
    if ( ! is_array( $state ) || ! empty( $state['done'] ) ) {
        return true;
    }
    $batch  = 50;
    $orders = wc_get_orders( array(
        'type'         => 'shop_order',
        'status'       => array_keys( wc_get_order_statuses() ),
        'limit'        => $batch,
        'offset'       => (int) $state['offset'],
        'orderby'      => 'date',
        'order'        => 'DESC',
        'date_created' => '>' . wcfh_index_cutoff_ts(),
    ) );
    foreach ( $orders as $order ) {
        if ( is_object( $order ) && ! is_a( $order, 'WC_Order_Refund' ) ) {
            $wpdb->replace( wcfh_index_table(), wcfh_index_row( $order ) );
            $state['indexed']++;
        }
    }
    $state['offset'] += $batch;
    $state['done']    = count( $orders ) < $batch;
    update_option( 'wcfh_index_state', $state, false );
    if ( ! $state['done'] && ! wp_next_scheduled( 'wcfh_index_backfill_batch' ) ) {
        wp_schedule_single_event( time() + 10, 'wcfh_index_backfill_batch' );
    }
    return $state['done'];
}

function wcfh_index_ready() {
    $state = get_option( 'wcfh_index_state' );
    return get_option( 'wcfh_index_db_version' ) === '2' && is_array( $state ) && ! empty( $state['done'] );
}

// Orders from the last N months matching every search word, newest first.
function wcfh_index_search_orders( $search, $limit = 100 ) {
    global $wpdb;
    $terms = preg_split( '/\s+/', strtolower( ltrim( trim( $search ), '#' ) ), -1, PREG_SPLIT_NO_EMPTY );
    if ( empty( $terms ) ) {
        return array();
    }
    $table = wcfh_index_table();
    $where = array( '1=1' );
    if ( wcfh_index_cutoff_ts() > 0 ) {
        $where[] = $wpdb->prepare( 'date_created >= %s', gmdate( 'Y-m-d H:i:s', wcfh_index_cutoff_ts() ) );
    }
    foreach ( $terms as $term ) {
        $like    = '%' . $wpdb->esc_like( $term ) . '%';
        $where[] = $wpdb->prepare( "(search_text LIKE %s OR REPLACE(search_text,' ','') LIKE %s)", $like, $like );
    }
    $ids    = $wpdb->get_col( 'SELECT order_id FROM ' . $table . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY date_created DESC LIMIT ' . (int) $limit );
    $orders = array();
    foreach ( $ids as $id ) {
        $order = wc_get_order( (int) $id );
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && $order->get_status() !== 'trash' ) {
            $orders[] = $order;
        }
    }
    return $orders;
}

// Newest orders in the given statuses, straight from the index table.
function wcfh_index_recent_orders( $statuses, $limit = 25 ) {
    global $wpdb;
    $statuses = array_map( function( $s ) { return preg_replace( '/^wc-/', '', $s ); }, $statuses );
    $in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
    $ids      = $wpdb->get_col( $wpdb->prepare( 'SELECT order_id FROM ' . wcfh_index_table() . ' WHERE wc_status IN (' . $in . ') ORDER BY date_created DESC LIMIT %d', array_merge( $statuses, array( (int) $limit ) ) ) );
    return array_values( array_filter( array_map( 'wc_get_order', array_map( 'intval', $ids ) ) ) );
}

// Candidate orders labelled today (booked today, or no booking time and a waybill dated today), from the index table.
function wcfh_index_todays_labeled_candidates() {
    global $wpdb;
    $day = current_time( 'Y-m-d' );
    $ids = $wpdb->get_col( $wpdb->prepare(
        'SELECT order_id FROM ' . wcfh_index_table() . " WHERE (booked_at >= %s AND booked_at < %s) OR (booked_at IS NULL AND apc_consignment LIKE %s) ORDER BY date_modified DESC LIMIT 100",
        $day . ' 00:00:00',
        gmdate( 'Y-m-d', strtotime( $day . ' +1 day' ) ) . ' 00:00:00',
        $wpdb->esc_like( current_time( 'Ymd' ) ) . '%'
    ) );
    return array_values( array_filter( array_map( 'wc_get_order', array_map( 'intval', $ids ) ) ) );
}

add_action( 'admin_post_wcfh_index_set_months', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }
    check_admin_referer( 'wcfh_index_set_months' );
    update_option( 'wcfh_index_months', max( 0, min( 240, absint( $_POST['wcfh_index_months'] ?? 12 ) ) ) );
    wcfh_index_start_backfill();
    wp_safe_redirect( admin_url( 'admin.php?page=wc-casafan-apc-diagnostics' ) );
    exit;
} );

add_action( 'admin_post_wcfh_index_rebuild', 'wcfh_handle_index_rebuild' );
function wcfh_handle_index_rebuild() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }
    check_admin_referer( 'wcfh_index_rebuild' );
    @set_time_limit( 120 );
    if ( ! isset( $_POST['wcfh_index_continue'] ) ) {
        wcfh_index_start_backfill();
    }
    $deadline = microtime( true ) + 25;
    while ( microtime( true ) < $deadline && ! wcfh_index_backfill_batch() ) {
    }
    wp_safe_redirect( admin_url( 'admin.php?page=wc-casafan-apc-diagnostics' ) );
    exit;
}

function wcfh_index_render_status() {
    global $wpdb;
    $state = get_option( 'wcfh_index_state' );
    $count = get_option( 'wcfh_index_db_version' ) === '2' ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wcfh_index_table() ) : 0;
    $ready = wcfh_index_ready();
    echo '<h2>Hub index table</h2>';
    echo '<p>Search and the dashboard use this table (' . ( wcfh_index_months() ? 'orders from the last ' . esc_html( wcfh_index_months() ) . ' months' : 'all orders' ) . ') instead of scanning order meta. Status: <strong>' . ( $ready ? 'ready' : 'building (search uses the slower lookups until it finishes)' ) . '</strong>. Orders indexed: ' . esc_html( $count ) . '.</p>';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wcfh_index_rebuild">';
    wp_nonce_field( 'wcfh_index_rebuild' );
    if ( ! $ready && is_array( $state ) ) {
        echo '<button type="submit" name="wcfh_index_continue" value="1" class="button button-primary">Continue building now</button> ';
    }
    echo '<button type="submit" class="button">Rebuild from scratch</button></form>';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px;"><input type="hidden" name="action" value="wcfh_index_set_months">';
    wp_nonce_field( 'wcfh_index_set_months' );
    echo '<label>Months of orders to keep in the index (0 = all orders): <input type="number" name="wcfh_index_months" min="0" max="240" value="' . esc_attr( wcfh_index_months() ) . '" class="small-text"></label> <button type="submit" class="button">Save and rebuild</button></form>';
}

// ---- Selective plugin loading: a must-use loader skips unrelated plugins on Hub admin pages and Hub AJAX/post requests. ----
define( 'WCFH_MU_LOADER_VERSION', '1' );

function wcfh_default_skip_plugins() {
    return "woocommerce-custom-tabs\nyith-woocommerce-advanced-reviews-premium\nphoto-gallery\n404-to-301\nwoocommerce-products-filter";
}

function wcfh_mu_loader_path() {
    return trailingslashit( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . 'wcfh-selective-loader.php';
}

function wcfh_mu_loader_source() {
    return <<<'PHPCODE'
<?php
/**
 * Plugin Name: Henley Hub selective loader (auto-generated by Henley Fan Fulfillment Hub)
 * Version: 1
 */
add_filter( 'option_active_plugins', function ( $plugins ) {
    static $busy = false;
    if ( $busy || ! is_array( $plugins ) || ! is_admin() ) {
        return $plugins;
    }
    $page   = isset( $_GET['page'] ) ? (string) $_GET['page'] : '';
    $action = isset( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : '';
    $is_hub = strpos( $page, 'wc-casafan-apc' ) === 0
        || ( strpos( $action, 'wcfh_' ) === 0 && ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || strpos( $_SERVER['SCRIPT_NAME'] ?? '', 'admin-post.php' ) !== false ) );
    if ( ! $is_hub ) {
        return $plugins;
    }
    $busy = true;
    $on   = get_option( 'wcfh_skip_enabled', '1' );
    $skip = get_option( 'wcfh_skip_plugins', '' );
    $busy = false;
    if ( $on !== '1' || ! is_string( $skip ) ) {
        return $plugins;
    }
    $skip = array_filter( array_map( 'trim', preg_split( '/\R/', $skip ) ) );
    if ( ! $skip ) {
        return $plugins;
    }
    return array_values( array_filter( $plugins, function ( $file ) use ( $skip ) {
        foreach ( $skip as $slug ) {
            if ( $file === $slug || strpos( $file, $slug . '/' ) === 0 ) {
                return false;
            }
        }
        return true;
    } ) );
}, 1 );
PHPCODE;
}

// Writes the loader into mu-plugins when it is missing or outdated.
function wcfh_install_mu_loader() {
    if ( get_option( 'wcfh_mu_loader_version' ) === WCFH_MU_LOADER_VERSION && file_exists( wcfh_mu_loader_path() ) ) {
        return;
    }
    if ( get_option( 'wcfh_skip_plugins', null ) === null ) {
        update_option( 'wcfh_skip_plugins', wcfh_default_skip_plugins() );
    }
    $dir = dirname( wcfh_mu_loader_path() );
    if ( ! is_dir( $dir ) ) {
        wp_mkdir_p( $dir );
    }
    if ( is_dir( $dir ) && is_writable( $dir ) && false !== file_put_contents( wcfh_mu_loader_path(), wcfh_mu_loader_source() ) ) {
        update_option( 'wcfh_mu_loader_version', WCFH_MU_LOADER_VERSION );
    }
}
add_action( 'admin_init', 'wcfh_install_mu_loader' );

add_action( 'admin_post_wcfh_save_skip_plugins', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }
    check_admin_referer( 'wcfh_save_skip_plugins' );
    update_option( 'wcfh_skip_enabled', isset( $_POST['wcfh_skip_enabled'] ) ? '1' : '0' );
    $lines = preg_split( '/\R/', sanitize_textarea_field( wp_unslash( $_POST['wcfh_skip_plugins'] ?? '' ) ) );
    update_option( 'wcfh_skip_plugins', implode( "\n", array_filter( array_map( 'trim', $lines ) ) ) );
    wcfh_install_mu_loader();
    wp_safe_redirect( admin_url( 'admin.php?page=wc-casafan-apc-diagnostics' ) );
    exit;
} );

function wcfh_render_skip_plugins_settings() {
    $installed = file_exists( wcfh_mu_loader_path() );
    echo '<h2>Selective plugin loading</h2>';
    echo '<p>On Hub pages, the plugins listed below (folder names, one per line) are not loaded, which cuts page load time. Loader status: <strong>' . ( $installed ? 'installed' : 'not installed (mu-plugins folder not writable)' ) . '</strong>. Other admin pages are unaffected. If something stops working on a Hub page, remove its plugin from the list.</p>';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wcfh_save_skip_plugins">';
    wp_nonce_field( 'wcfh_save_skip_plugins' );
    echo '<p><label><input type="checkbox" name="wcfh_skip_enabled" value="1"' . checked( get_option( 'wcfh_skip_enabled', '1' ), '1', false ) . '> Enable</label></p>';
    echo '<p><textarea name="wcfh_skip_plugins" rows="6" class="large-text code">' . esc_textarea( (string) get_option( 'wcfh_skip_plugins', wcfh_default_skip_plugins() ) ) . '</textarea></p>';
    echo '<button type="submit" class="button button-primary">Save</button></form>';
}

// Times one diagnostic step: seconds, DB queries, rows returned and memory used.
function wcfh_diag_step( $label, $fn ) {
    global $wpdb;
    $q0 = $wpdb->num_queries;
    $m0 = memory_get_usage();
    $t0 = microtime( true );
    $rows = null;
    $note = '';
    try {
        $res = $fn();
        if ( is_array( $res ) ) {
            $rows = count( $res );
        } elseif ( is_int( $res ) ) {
            $rows = $res;
        }
    } catch ( Throwable $e ) {
        $note = $e->getMessage();
    }
    return array(
        'label'   => $label,
        'secs'    => microtime( true ) - $t0,
        'queries' => $wpdb->num_queries - $q0,
        'rows'    => $rows,
        'mem'     => memory_get_usage() - $m0,
        'note'    => $note,
    );
}

function wcfh_diag_table_rows( $table ) {
    global $wpdb;
    $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
    if ( $exists !== $table ) {
        return null;
    }
    $est = $wpdb->get_var( $wpdb->prepare( 'SELECT table_rows FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) );
    return $est === null ? null : (int) $est;
}

// Gathers environment facts that commonly explain a slow WooCommerce admin.
function wcfh_diag_environment() {
    global $wpdb;
    $hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    $t0 = microtime( true );
    for ( $i = 0; $i < 20; $i++ ) {
        $wpdb->get_var( 'SELECT 1' );
    }
    $latency_ms = ( microtime( true ) - $t0 ) / 20 * 1000;

    $autoload = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')" );

    $meta_value_indexed = false;
    foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$wpdb->postmeta}" ) as $idx ) {
        if ( isset( $idx->Column_name ) && $idx->Column_name === 'meta_value' ) {
            $meta_value_indexed = true;
        }
    }

    return array(
        'PHP / WordPress / WooCommerce' => PHP_VERSION . ' / ' . get_bloginfo( 'version' ) . ' / ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ),
        'PHP memory limit'              => ini_get( 'memory_limit' ),
        'Active plugins'                => count( (array) get_option( 'active_plugins', array() ) ),
        'WooCommerce HPOS (custom order tables)' => $hpos ? 'Enabled' : 'Disabled (orders stored in wp_posts / wp_postmeta)',
        'Persistent object cache'       => wp_using_ext_object_cache() ? 'Yes' : 'No (every request re-reads the DB)',
        'Database round trip (avg of 20 x SELECT 1)' => round( $latency_ms, 2 ) . ' ms' . ( $latency_ms > 5 ? ' - HIGH: database looks remote or overloaded' : '' ),
        'Autoloaded options size'       => round( $autoload / 1024 ) . ' KB' . ( $autoload > 1000000 ? ' - HIGH (over 1 MB is loaded on every page)' : '' ),
        'Orders in wp_posts (shop_order)' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order'" ),
        'wp_postmeta rows (estimate)'   => wcfh_diag_table_rows( $wpdb->postmeta ),
        'wc_orders rows (estimate)'     => wcfh_diag_table_rows( $wpdb->prefix . 'wc_orders' ),
        'wc_orders_meta rows (estimate)' => wcfh_diag_table_rows( $wpdb->prefix . 'wc_orders_meta' ),
        'Index on postmeta.meta_value'  => $meta_value_indexed ? 'Yes' : 'No (meta value searches scan the whole table)',
    );
}

// Runs the same lookups the Hub dashboard and its search perform, each timed separately.
function wcfh_diag_run( $term ) {
    global $wpdb;
    if ( ! defined( 'SAVEQUERIES' ) ) {
        define( 'SAVEQUERIES', true );
    }
    $wpdb->queries = array();
    $statuses      = array_keys( wc_get_order_statuses() );
    $steps         = array();
    $sample        = array();
    $steps['boot'] = array(
        'label'   => 'Time this admin page took to load before the diagnostics started (WordPress core + all plugins)',
        'secs'    => microtime( true ) - (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ),
        'queries' => $wpdb->num_queries,
        'rows'    => null,
        'mem'     => memory_get_usage(),
        'note'    => '',
    );

    $steps['list'] = wcfh_diag_step( 'Dashboard list (25 newest processing/completed/on-hold orders)', function() use ( &$sample ) {
        $sample = wc_get_orders( array( 'type' => 'shop_order', 'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ), 'limit' => 25, 'orderby' => 'date', 'order' => 'DESC' ) );
        return $sample;
    } );

    $steps['render'] = wcfh_diag_step( 'Reading the data shown in each of those 25 rows (items, products, meta, invoice)', function() use ( &$sample ) {
        foreach ( $sample as $order ) {
            $order->get_formatted_shipping_full_name();
            $order->get_shipping_postcode();
            foreach ( array( '_apc_consignment_number', '_apc_order_id', '_apc_location', '_apc_label_base64', '_wcfh_dn_sent_to', '_casafan_po_number', '_wcfh_ship_draft' ) as $key ) {
                $order->get_meta( $key );
            }
            wcfh_get_order_invoice_number( $order );
            foreach ( $order->get_items() as $item ) {
                $product = $item->get_product();
                if ( $product ) {
                    $product->get_sku();
                    $product->get_weight();
                }
            }
        }
        return count( $sample );
    } );

    $steps['today'] = wcfh_diag_step( "Today's labelled orders (pinned list, uncached)", function() {
        return wcfh_query_todays_labeled_orders();
    } );

    if ( $term === '' && ! empty( $sample ) ) {
        $term = (string) $sample[0]->get_order_number();
    }
    $found = array();
    $steps['search_core'] = wcfh_diag_step( 'Search "' . $term . '": WooCommerce built-in search (all statuses, 100)', function() use ( $term, $statuses, &$found ) {
        $found = wc_get_orders( array( 'type' => 'shop_order', 'status' => $statuses, 'limit' => 100, 'orderby' => 'date', 'order' => 'DESC', 's' => $term ) );
        return $found;
    } );
    $meta_found = array();
    $steps['search_meta'] = wcfh_diag_step( 'Search: reference lookups (consignment, PO, Xero, order no., post_content)', function() use ( $term, &$meta_found ) {
        $meta_found = wcfh_find_orders_by_reference_meta( $term );
        return $meta_found;
    } );
    $steps['search_filter'] = wcfh_diag_step( 'Search: filtering results by loading every item/product', function() use ( $term, &$found, &$meta_found ) {
        return wcfh_filter_orders_by_search( array_merge( $found, $meta_found ), $term );
    } );
    $steps['dashboard_search'] = wcfh_diag_step( 'Search: whole dashboard search path incl. pinned list', function() use ( $term, $statuses ) {
        $recent = wc_get_orders( array( 'type' => 'shop_order', 'status' => $statuses, 'limit' => 100, 'orderby' => 'date', 'order' => 'DESC', 's' => $term ) );
        $recent = array_merge( $recent, wcfh_find_orders_by_reference_meta( $term ) );
        $today  = wcfh_get_todays_labeled_orders( $term );
        return array_merge( wcfh_filter_orders_by_search( $recent, $term ), wcfh_filter_orders_by_search( $today, $term ) );
    } );

    $render_page = function( $search ) {
        $key  = 'wcfh_just_booked_ids_' . get_current_user_id();
        $keep = get_transient( $key );
        $old  = $_GET;
        $_GET['s_order'] = $search;
        $_GET['view']    = 'processing';
        ob_start();
        try {
            wcfh_render_dashboard_page();
        } finally {
            $html = ob_get_clean();
            $_GET = $old;
            if ( $keep !== false ) {
                set_transient( $key, $keep, HOUR_IN_SECONDS );
            }
        }
        return strlen( (string) $html );
    };
    $steps['page_default'] = wcfh_diag_step( 'Rendering the real Hub page, no search (rows column = HTML bytes)', function() use ( $render_page ) {
        return $render_page( '' );
    } );
    $steps['page_search'] = wcfh_diag_step( 'Rendering the real Hub page for this search (rows column = HTML bytes)', function() use ( $render_page, $term ) {
        return $render_page( $term );
    } );

    $slow = array();
    foreach ( (array) $wpdb->queries as $q ) {
        $slow[] = array( 'secs' => (float) $q[1], 'sql' => (string) $q[0], 'caller' => (string) $q[2] );
    }
    usort( $slow, function( $a, $b ) {
        return $b['secs'] <=> $a['secs'];
    } );

    return array( 'term' => $term, 'steps' => $steps, 'slow' => array_slice( $slow, 0, 10 ) );
}

function wcfh_diag_recommendations( $env, $run ) {
    $recs  = array();
    $steps = $run['steps'];
    $total = 0;
    foreach ( $steps as $s ) {
        $total += $s['secs'];
    }
    if ( $steps['search_meta']['secs'] > 1 ) {
        $recs[] = 'The reference search (consignment / PO / Xero / order number) is a main cause: it runs ' . $steps['search_meta']['queries'] . ' separate queries, many using LIKE on the unindexed meta_value column and on post_content, so each one scans the whole table. Fix: a dedicated Hub index table (below) with proper indexes, or at minimum drop the LIKE variants and search exact values only.';
    }
    if ( $steps['search_filter']['secs'] > 1 || $steps['render']['secs'] > 1 ) {
        $recs[] = 'Loading each order\'s items, products and meta in PHP is slow (' . round( $steps['search_filter']['secs'], 2 ) . 's to filter search results, ' . round( $steps['render']['secs'], 2 ) . 's to read 25 rows). Fix: store the searchable text (name, postcode, SKUs, PO, invoice, consignment) once per order in the index table and filter in SQL instead of in PHP.';
    }
    if ( $steps['boot']['secs'] > 1.5 ) {
        $recs[] = 'WordPress core and the other plugins take ' . round( $steps['boot']['secs'], 2 ) . 's to load before the Hub even starts, so most of the wait is not Hub code. Try disabling plugins one at a time (or use Query Monitor) to find the heaviest.';
    }
    if ( $steps['page_default']['secs'] > 1 || $steps['page_search']['secs'] > 1 ) {
        $recs[] = 'Rendering the Hub page itself takes ' . round( $steps['page_default']['secs'], 2 ) . 's (no search) / ' . round( $steps['page_search']['secs'], 2 ) . 's (search). This is Hub code and can be optimised.';
    }
    if ( $steps['today']['secs'] > 1 ) {
        $recs[] = 'The "labelled today" pinned list takes ' . round( $steps['today']['secs'], 2 ) . 's per uncached load and also runs on every search. Fix: read it from the index table by booked_at.';
    }
    if ( strpos( (string) $env['Database round trip (avg of 20 x SELECT 1)'], 'HIGH' ) !== false ) {
        $recs[] = 'Each database query is slow even when trivial, so the database is remote or overloaded. Because the Hub makes many queries per page, reducing the query count matters most; ask the host about database latency.';
    }
    if ( strpos( (string) $env['Persistent object cache'], 'No' ) === 0 ) {
        $recs[] = 'There is no persistent object cache. Ask the host to enable Redis or Memcached (or install an object cache plugin): WooCommerce re-reads every order and meta row from the database on every request without it.';
    }
    if ( strpos( (string) $env['WooCommerce HPOS (custom order tables)'], 'Disabled' ) === 0 ) {
        $recs[] = 'WooCommerce is storing orders in wp_posts/wp_postmeta. Enabling High-Performance Order Storage (WooCommerce > Settings > Advanced > Features) gives indexed order tables and is the biggest single WooCommerce-level speed-up. Test on staging first, as other plugins must be HPOS compatible.';
    }
    if ( strpos( (string) $env['Autoloaded options size'], 'HIGH' ) !== false ) {
        $recs[] = 'The autoloaded options are over 1 MB, which slows every admin page. Review large autoloaded options (often from old plugins or cached data).';
    }
    if ( empty( $recs ) ) {
        $recs[] = 'No single step stands out (total ' . round( $total, 2 ) . 's). Check the slowest queries below and the host\'s PHP/DB resources.';
    }
    return $recs;
}

function wcfh_render_diagnostics_page() {
    global $wpdb;
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }
    $ran = isset( $_POST['wcfh_diag_run'] ) && check_admin_referer( 'wcfh_diag_run' );
    $term = isset( $_POST['wcfh_diag_term'] ) ? sanitize_text_field( wp_unslash( $_POST['wcfh_diag_term'] ) ) : '';
    echo '<div class="wrap"><h1>Hub Diagnostics</h1>';
    echo '<p>Times the lookups the Hub dashboard and its search perform, checks the server set-up, and recommends fixes. Nothing is changed. It reads about 100 orders, so allow up to a minute on a slow site.</p>';
    wcfh_index_render_status();
    wcfh_render_skip_plugins_settings();
    echo '<hr><form method="post">';
    wp_nonce_field( 'wcfh_diag_run' );
    echo '<p><label>Search term to test (an order number, name, PO or consignment; blank uses your newest order): <input type="text" name="wcfh_diag_term" value="' . esc_attr( $term ) . '" class="regular-text"></label> ';
    echo '<button type="submit" name="wcfh_diag_run" value="1" class="button button-primary">Run diagnostics</button></p></form>';

    if ( $ran ) {
        @set_time_limit( 300 );
        $env = wcfh_diag_environment();
        $run = wcfh_diag_run( $term );

        echo '<h2>Server and database</h2><table class="widefat striped" style="max-width:900px"><tbody>';
        foreach ( $env as $k => $v ) {
            echo '<tr><th style="width:42%">' . esc_html( $k ) . '</th><td>' . esc_html( $v === null ? 'n/a' : (string) $v ) . '</td></tr>';
        }
        echo '</tbody></table>';

        $big = $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on') ORDER BY size DESC LIMIT 10" );
        echo '<h3>Largest autoloaded options</h3><table class="widefat striped" style="max-width:700px"><tbody>';
        foreach ( (array) $big as $opt ) {
            echo '<tr><td>' . esc_html( $opt->option_name ) . '</td><td>' . esc_html( round( $opt->size / 1024 ) ) . ' KB</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>Timed steps (search term: "' . esc_html( $run['term'] ) . '")</h2>';
        echo '<p>Later steps can be faster because WordPress caches orders already loaded in this run, so slow early steps are the true cost.</p>';
        echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Step</th><th>Seconds</th><th>DB queries</th><th>Rows</th><th>Memory</th></tr></thead><tbody>';
        foreach ( $run['steps'] as $s ) {
            $colour = $s['secs'] > 2 ? '#b32d2e' : ( $s['secs'] > 0.5 ? '#b26200' : '#1e7e34' );
            echo '<tr><td>' . esc_html( $s['label'] ) . ( $s['note'] !== '' ? ' <em>(error: ' . esc_html( $s['note'] ) . ')</em>' : '' ) . '</td>';
            echo '<td style="color:' . esc_attr( $colour ) . ';font-weight:600">' . esc_html( number_format( $s['secs'], 3 ) ) . '</td>';
            echo '<td>' . esc_html( $s['queries'] ) . '</td><td>' . esc_html( $s['rows'] === null ? '' : $s['rows'] ) . '</td><td>' . esc_html( size_format( max( 0, $s['mem'] ) ) ) . '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>Slowest database queries</h2><table class="widefat striped"><thead><tr><th style="width:80px">Seconds</th><th>Query</th><th>Called from</th></tr></thead><tbody>';
        foreach ( $run['slow'] as $q ) {
            echo '<tr><td>' . esc_html( number_format( $q['secs'], 3 ) ) . '</td><td><code style="word-break:break-all">' . esc_html( mb_substr( $q['sql'], 0, 400 ) ) . '</code></td><td style="font-size:11px">' . esc_html( mb_substr( $q['caller'], -200 ) ) . '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<h2>Recommendations</h2><ol>';
        foreach ( wcfh_diag_recommendations( $env, $run ) as $rec ) {
            echo '<li style="max-width:900px;margin-bottom:8px">' . esc_html( $rec ) . '</li>';
        }
        echo '</ol>';

    }
    echo '</div>';
}

add_action( 'admin_post_wcfh_check_install_hub_update', 'wcfh_handle_force_hub_update' );
add_action( 'admin_post_wcfh_force_hub_update', 'wcfh_handle_force_hub_update' );
function wcfh_get_installed_plugin_version() {
    $plugin_data = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
    return ! empty( $plugin_data['Version'] ) ? $plugin_data['Version'] : '2.46.59';
}

function wcfh_get_saved_github_token() {
    $options = array(
        get_option( 'git_updater_github_token', '' ),
        get_option( 'git_updater_github_access_token', '' ),
        get_option( 'github_access_token', '' ),
        get_option( 'git_updater', array() ),
    );
    foreach ( $options as $option ) {
        if ( is_string( $option ) && trim( $option ) !== '' ) {
            return trim( $option );
        }
        if ( is_array( $option ) ) {
            $iterator = new RecursiveIteratorIterator( new RecursiveArrayIterator( $option ) );
            foreach ( $iterator as $key => $value ) {
                if ( preg_match( '/github.*token|token.*github/i', (string) $key ) && is_string( $value ) && trim( $value ) !== '' ) {
                    return trim( $value );
                }
            }
        }
    }

    return '';
}

function wcfh_remove_temporary_path( $path ) {
    if ( is_file( $path ) || is_link( $path ) ) {
        return unlink( $path );
    }
    if ( ! is_dir( $path ) ) {
        return true;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $iterator as $entry ) {
        $removed = ! $entry->isLink() && $entry->isDir()
            ? rmdir( $entry->getPathname() )
            : unlink( $entry->getPathname() );
        if ( ! $removed ) {
            return false;
        }
    }

    return rmdir( $path );
}

function wcfh_handle_force_hub_update() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_check_install_hub_update' );

    // Buffer any stray output so a notice or warning cannot blank the page or block the redirect.
    ob_start();
    $notice_type    = 'error';
    $notice_message = 'The Hub update stopped unexpectedly.';
    try {
        $current_ver = wcfh_get_installed_plugin_version();
        $raw_url     = 'https://raw.githubusercontent.com/Xeroom/Henley-Fan-Fulfillment-Hub/main/wc-casafan-apc-hub.php?t=' . time();
        $version_res = wp_remote_get( $raw_url, array( 'timeout' => 30, 'headers' => array( 'Cache-Control' => 'no-cache' ) ) );
        $notice_type = 'error';
        if ( is_wp_error( $version_res ) ) {
            $notice_message = 'Could not check the latest Hub version: ' . $version_res->get_error_message();
        } elseif ( wp_remote_retrieve_response_code( $version_res ) < 200 || wp_remote_retrieve_response_code( $version_res ) >= 300 ) {
            $notice_message = 'Could not check the latest Hub version (HTTP ' . wp_remote_retrieve_response_code( $version_res ) . ').';
        } else {
            $body = wp_remote_retrieve_body( $version_res );
            if ( ! preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)/m', $body, $m ) ) {
                $notice_message = 'The latest Hub version could not be read from GitHub.';
            } else {
                $remote_ver = trim( $m[1] );
                // raw.githubusercontent.com is CDN-cached for a few minutes; cross-check the uncached API.
                $api_headers = array( 'User-Agent' => 'WordPress', 'Accept' => 'application/vnd.github.raw+json' );
                $api_token   = wcfh_get_saved_github_token();
                if ( $api_token !== '' ) {
                    $api_headers['Authorization'] = 'Bearer ' . $api_token;
                }
                $api_res = wp_remote_get( 'https://api.github.com/repos/Xeroom/Henley-Fan-Fulfillment-Hub/contents/wc-casafan-apc-hub.php?ref=main&t=' . time(), array( 'timeout' => 30, 'headers' => $api_headers ) );
                if ( ! is_wp_error( $api_res ) && wp_remote_retrieve_response_code( $api_res ) === 200
                    && preg_match( '/^\s*\*\s*Version:\s*([^\r\n]+)/m', wp_remote_retrieve_body( $api_res ), $api_m )
                    && version_compare( trim( $api_m[1] ), $remote_ver, '>' ) ) {
                    $remote_ver = trim( $api_m[1] );
                }
                if ( ! version_compare( $remote_ver, $current_ver, '>' ) ) {
                    $notice_type    = 'success';
                    $notice_message = 'Already running the latest version (v' . $current_ver . ').';
                } else {
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                    $temp_file = wp_tempnam( 'wcfh-hub-update' );
                    $temp_zip  = $temp_file ? $temp_file . '.zip' : '';
                    $temp_dir = trailingslashit( get_temp_dir() ) . 'wcfh-hub-update-' . wp_generate_uuid4();
                    if ( ! $temp_file || ! rename( $temp_file, $temp_zip ) || ! wp_mkdir_p( $temp_dir ) ) {
                        $notice_message = 'Could not prepare temporary storage for the Hub update.';
                        if ( ! wcfh_remove_temporary_path( $temp_file ) || ! wcfh_remove_temporary_path( $temp_zip ) || ! wcfh_remove_temporary_path( $temp_dir ) ) {
                            $notice_message .= ' Temporary file cleanup was incomplete.';
                        }
                    } else {
                        $headers = array( 'User-Agent' => 'WordPress', 'Accept' => 'application/vnd.github+json' );
                        $token   = wcfh_get_saved_github_token();
                        if ( $token !== '' ) {
                            $headers['Authorization'] = 'Bearer ' . $token;
                        }
                        $download = wp_remote_get( 'https://api.github.com/repos/Xeroom/Henley-Fan-Fulfillment-Hub/zipball/main', array(
                            'timeout'  => 120,
                            'stream'   => true,
                            'filename' => $temp_zip,
                            'headers'  => $headers,
                        ) );
                        $download_code = is_wp_error( $download ) ? 0 : wp_remote_retrieve_response_code( $download );
                        $install_error = '';
                        if ( is_wp_error( $download ) ) {
                            $install_error = $download->get_error_message();
                        } elseif ( $download_code < 200 || $download_code >= 300 ) {
                            $install_error = 'GitHub returned HTTP ' . $download_code . ' while downloading the update.';
                        } else {
                            global $wp_filesystem;
                            if ( ! WP_Filesystem() ) {
                                $install_error = 'Could not initialize the WordPress filesystem.';
                            } else {
                                $unzip_result = unzip_file( $temp_zip, $temp_dir );
                                if ( is_wp_error( $unzip_result ) ) {
                                    $install_error = implode( ' ', $unzip_result->get_error_messages() );
                                } else {
                                    $plugin_source = '';
                                    $iterator = new RecursiveIteratorIterator(
                                        new RecursiveDirectoryIterator( $temp_dir, FilesystemIterator::SKIP_DOTS ),
                                        RecursiveIteratorIterator::SELF_FIRST
                                    );
                                    foreach ( $iterator as $path => $file ) {
                                        if ( $file->isDir() && ! $file->isLink() && $wp_filesystem->exists( trailingslashit( $path ) . basename( __FILE__ ) ) ) {
                                            $plugin_source = trailingslashit( $path );
                                            break;
                                        }
                                    }
                                    if ( $plugin_source === '' ) {
                                        $install_error = 'The downloaded archive did not contain the Hub plugin file.';
                                    } else {
                                        $archive_data = get_file_data( $plugin_source . basename( __FILE__ ), array( 'Version' => 'Version' ) );
                                        if ( empty( $archive_data['Version'] ) || version_compare( $archive_data['Version'], $remote_ver, '!=' ) ) {
                                            $install_error = 'The downloaded Hub archive does not match the version reported by GitHub.';
                                        } else {
                                            $copy_result = copy_dir( $plugin_source, plugin_dir_path( __FILE__ ) );
                                            if ( is_wp_error( $copy_result ) ) {
                                                $install_error = implode( ' ', $copy_result->get_error_messages() );
                                            } elseif ( ! $copy_result ) {
                                                $install_error = 'WordPress could not copy the updated Hub files into the existing plugin folder.';
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        $dir_cleanup_ok = wcfh_remove_temporary_path( $temp_dir );
                        $zip_cleanup_ok = wcfh_remove_temporary_path( $temp_zip );
                        if ( $install_error === '' ) {
                            wp_clean_plugins_cache( true );
                            delete_site_transient( 'update_plugins' );
                            $notice_type    = 'success';
                            $notice_message = 'Updated Henley Fan Fulfillment Hub from v' . $current_ver . ' to v' . $remote_ver . '!';
                            if ( ! $dir_cleanup_ok || ! $zip_cleanup_ok ) {
                                $notice_message .= ' Warning: temporary update files could not all be removed.';
                            }
                        } else {
                            $notice_message = 'The Hub update could not be installed: ' . $install_error;
                            if ( ! $dir_cleanup_ok || ! $zip_cleanup_ok ) {
                                $notice_message .= ' Temporary file cleanup was incomplete.';
                            }
                        }
                    }
                }
            }
        }
    } catch ( Throwable $e ) {
        $notice_type    = 'error';
        $notice_message = 'The Hub update failed: ' . $e->getMessage();
    }
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    set_transient(
        'wcfh_update_notice_' . get_current_user_id(),
        array(
            'type'    => $notice_type,
            'message' => $notice_message,
        ),
        MINUTE_IN_SECONDS
    );

    $hub_url = admin_url( 'admin.php?page=wc-casafan-apc-hub' );
    if ( headers_sent() ) {
        printf( '<meta http-equiv="refresh" content="0;url=%1$s"><p><a href="%1$s">Continue to the Fulfillment Hub</a></p>', esc_url( $hub_url ) );
        exit;
    }
    wp_safe_redirect( $hub_url );
    exit;
}

// 2. Register Plugin Options
add_action( 'admin_init', 'wcfh_register_settings' );
function wcfh_register_settings() {
    register_setting( 'wcfh_settings_group', 'wcfh_casafan_email', array( 'sanitize_callback' => function( $value ) {
        $valid = wcfh_sanitize_casafan_email_setting( $value, 'Casafan supplier email', true );
        return $valid !== '' ? $valid : 'casa@henleyfan.com';
    }, 'default' => 'casa@henleyfan.com' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_casafan_standard_message', array( 'sanitize_callback' => 'sanitize_textarea_field', 'default' => "Hello Casafan Team,\n\nPlease process the following purchase order." ) );
    register_setting( 'wcfh_settings_group', 'wcfh_casafan_email_footer', array( 'sanitize_callback' => 'sanitize_textarea_field', 'default' => 'This e-mail including any attachments is confidential and may be legally privileged. It is intended solely for the use of the individual to whom it is addressed. If you are not the intended recipient, be advised that you have received this e-mail in error and that any use, dissemination, forwarding, printing or copying of this e-mail is strictly prohibited. All our quotes/proformas are valid for 30 days only and subject to our standard terms and conditions which are available on request.' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_casafan_delivery_address', array( 'sanitize_callback' => 'sanitize_textarea_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_casafan_cc_emails', array( 'sanitize_callback' => function( $value ) {
        return wcfh_sanitize_casafan_email_setting( $value, 'Casafan PO Cc email(s)', false );
    }, 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_next_po_number', array( 'sanitize_callback' => 'absint', 'default' => 2952 ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_endpoint', array( 'sanitize_callback' => 'esc_url_raw', 'default' => 'https://hypaship.com/api/3.0' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_username', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'peter@henleyfan.com' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_password', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc1_name', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'APC - Office' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc1_despatch_email', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_name', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'APC - Warehouse' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_despatch_email', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_username', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_password', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_collection_company', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_collection_address1', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_collection_city', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_collection_phone', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_loc2_collection_postcode', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_service_code', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'ND16' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_product_description', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Ceiling fans' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_default_item_weight', array( 'sanitize_callback' => 'floatval', 'default' => 8.0 ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_default_length', array( 'sanitize_callback' => 'absint', 'default' => 40 ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_default_width', array( 'sanitize_callback' => 'absint', 'default' => 40 ) );
    register_setting( 'wcfh_settings_group', 'wcfh_apc_default_height', array( 'sanitize_callback' => 'absint', 'default' => 30 ) );
    register_setting( 'wcfh_settings_group', 'wcfh_dn_logo_url', array( 'sanitize_callback' => 'esc_url_raw', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_dn_company_name', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'The Henley Fan Company Ltd' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_dn_company_address', array( 'sanitize_callback' => 'sanitize_textarea_field', 'default' => "Unit 1, 22 Harrison Close\nTwyford, Berkshire, RG10 0LL" ) );
    register_setting( 'wcfh_settings_group', 'wcfh_dn_company_phone', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '01256 636 509' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_despatch_cc_emails', array( 'sanitize_callback' => 'wcfh_sanitize_email_list', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_fulfillment_admin_name', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
    register_setting( 'wcfh_settings_group', 'wcfh_dn_company_web', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => 'www.henleyfan.com' ) );
}

function wcfh_sanitize_casafan_email_setting( $value, $label, $required ) {
    $invalid = array();
    $valid   = array();
    foreach ( preg_split( '/[,;\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $candidate ) {
        $email = sanitize_email( $candidate );
        if ( $email !== '' && is_email( $email ) ) {
            $valid[] = $email;
        } else {
            $invalid[] = $candidate;
        }
    }
    if ( $required && empty( $valid ) ) {
        add_settings_error( 'wcfh_settings_group', 'missing_' . sanitize_key( $label ), $label . ' must contain at least one valid email address.', 'error' );
    }
    if ( ! empty( $invalid ) ) {
        add_settings_error( 'wcfh_settings_group', 'invalid_' . sanitize_key( $label ), $label . ' ignored invalid address(es): ' . implode( ', ', $invalid ) . '.', 'error' );
    }
    return implode( ', ', array_values( array_unique( $valid ) ) );
}

function wcfh_get_apc_location_config( $location_key = 'loc1' ) {
    $location_key  = sanitize_key( (string) $location_key ) === 'loc2' ? 'loc2' : 'loc1';
    $username      = get_option( 'wcfh_apc_username', 'peter@henleyfan.com' );
    $password      = get_option( 'wcfh_apc_password', '' );
    $loc2_username = trim( (string) get_option( 'wcfh_apc_loc2_username', '' ) );
    $loc2_password = (string) get_option( 'wcfh_apc_loc2_password', '' );
    $config        = array(
        'key'            => $location_key,
        'name'           => get_option( 'wcfh_apc_' . $location_key . '_name', $location_key === 'loc1' ? 'APC - Office' : 'APC - Warehouse' ),
        'despatch_email' => get_option( 'wcfh_apc_' . $location_key . '_despatch_email', '' ),
        'endpoint'       => rtrim( trim( (string) get_option( 'wcfh_apc_endpoint', 'https://hypaship.com/api/3.0' ) ), '/' ),
        'username'       => $location_key === 'loc2' && $loc2_username !== '' ? $loc2_username : $username,
        'password'       => $location_key === 'loc2' && $loc2_password !== '' ? $loc2_password : $password,
        'collection'     => array(
            'company'  => '',
            'address1' => '',
            'city'     => '',
            'postcode' => '',
        ),
    );

    if ( $location_key === 'loc2' ) {
        $config['collection'] = array(
            'company'  => trim( (string) get_option( 'wcfh_apc_loc2_collection_company', '' ) ),
            'address1' => trim( (string) get_option( 'wcfh_apc_loc2_collection_address1', '' ) ),
            'city'     => trim( (string) get_option( 'wcfh_apc_loc2_collection_city', '' ) ),
            'postcode' => trim( (string) get_option( 'wcfh_apc_loc2_collection_postcode', '' ) ),
            'phone'    => trim( (string) get_option( 'wcfh_apc_loc2_collection_phone', '' ) ) ?: trim( (string) get_option( 'wcfh_dn_company_phone', '01256 636 509' ) ),
        );
    }

    return $config;
}

// WooCommerce's search matches ANY word ("Peter Lloyd" also finds every other Peter); keep only orders matching ALL words.
function wcfh_filter_orders_by_search( $orders, $search ) {
    $terms = preg_split( '/\s+/', strtolower( ltrim( trim( $search ), '#' ) ), -1, PREG_SPLIT_NO_EMPTY );
    if ( empty( $terms ) ) {
        return $orders;
    }

    return array_values( array_filter( $orders, function( $order ) use ( $terms ) {
        $parts = array(
            $order->get_order_number(),
            $order->get_formatted_billing_full_name(),
            $order->get_formatted_shipping_full_name(),
            $order->get_billing_company(),
            $order->get_shipping_company(),
            $order->get_billing_email(),
            $order->get_billing_phone(),
            $order->get_billing_postcode(),
            $order->get_shipping_postcode(),
            $order->get_shipping_address_1(),
            $order->get_billing_address_1(),
            $order->get_meta( '_apc_consignment_number' ),
            $order->get_meta( '_apc_order_id' ),
            $order->get_meta( '_casafan_po_number' ),
            wcfh_get_order_invoice_number( $order ),
            $order->get_meta( '_order_number' ),
            $order->get_meta( '_wcfh_dhl_tracking' ),
            $order->get_meta( '_wcfh_dhl_waybill' ),
        );
        foreach ( $order->get_items() as $item ) {
            $parts[] = $item->get_name();
            $product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
            if ( $product ) {
                $parts[] = $product->get_sku();
            }
        }
        $haystack = strtolower( implode( ' ', $parts ) );
        foreach ( $terms as $term ) {
            if ( strpos( $haystack, $term ) === false && strpos( str_replace( ' ', '', $haystack ), $term ) === false ) {
                return false;
            }
        }
        return true;
    } ) );
}

// APC only allows a-z, 0-9, spaces and "-" in text fields, so strip accents and replace anything else with a space.
function wcfh_apc_clean_text( $value, $max = 0 ) {
    $value = remove_accents( (string) $value );
    $value = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^A-Za-z0-9 \-]+/', ' ', $value ) ) );

    return $max > 0 ? trim( substr( $value, 0, $max ) ) : $value;
}

// APC rejects a blank phone: try the shipping phone, then billing, then the office number.
function wcfh_get_apc_contact_phone( $order, $office_fallback = true ) {
    $candidates = array(
        method_exists( $order, 'get_shipping_phone' ) ? $order->get_shipping_phone() : '',
        $order->get_meta( '_shipping_phone' ),
        $order->get_billing_phone(),
        $office_fallback ? get_option( 'wcfh_dn_company_phone', '01256 636 509' ) : '',
    );
    foreach ( $candidates as $phone ) {
        $phone = trim( (string) $phone );
        if ( preg_match( '/\d{6,}/', preg_replace( '/\D+/', '', $phone ) ) ) {
            return $phone;
        }
    }

    return '';
}

// Invoice number: the Xero meta fields first, then the order's post_content field (where the invoice number is stored on these orders).
function wcfh_get_order_invoice_number( $order ) {
    foreach ( array( '_xero_invoice_number', '_wc_xero_invoice_id', 'post_content', '_post_content' ) as $key ) {
        $value = trim( wp_strip_all_tags( (string) $order->get_meta( $key ) ) );
        if ( $value !== '' ) {
            return $value;
        }
    }
    $content = trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $order->get_id() ) ) );

    return ( $content !== '' && strlen( $content ) <= 40 && ! preg_match( '/\s{2,}|\n/', $content ) ) ? $content : '';
}

function wcfh_format_casafan_po( $value ) {
    $value = trim( sanitize_text_field( (string) $value ) );
    if ( '' === $value ) {
        return '';
    }
    do {
        $before = $value;
        $value = trim( preg_replace( '/^\s*Casafan\s*/i', '', $value ) );
        $value = trim( preg_replace( '/^\s*PO\s*[:\-#]*\s*/i', '', $value ) );
    } while ( $value !== $before );
    return '' !== $value ? 'PO ' . $value : '';
}

function wcfh_format_casafan_po_references( $value ) {
    return preg_replace_callback(
        '/^(?:(?:Casafan|PO)[\s:#-]*)+(\d+)/i',
        function ( $matches ) {
            return 'PO ' . $matches[1];
        },
        (string) $value
    );
}

function wcfh_format_hub_note( $value ) {
    $note = trim( preg_replace( '/\s+/u', ' ', sanitize_textarea_field( (string) $value ) ) );
    return trim( preg_replace( '/\s*\/\s*Status Error:.*?(?=\s+—|\s+\|\s+|$)/iu', '', $note ) );
}

add_action( 'woocommerce_before_order_object_save', function ( $order ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return;
    }
    $stored = (string) $order->get_meta( '_casafan_po_number' );
    if ( '' === trim( $stored ) ) {
        return;
    }
    $formatted = wcfh_format_casafan_po( $stored );
    if ( $formatted !== $stored ) {
        $order->update_meta_data( '_casafan_po_number', $formatted );
    }
} );

// WooCommerce's built-in search ignores consignment, PO, Xero and custom order-number meta, so look those up directly.
function wcfh_find_orders_by_reference_meta( $search ) {
    $search = trim( ltrim( trim( $search ), '#' ) );
    if ( $search === '' ) {
        return array();
    }
    // APC shows consignment numbers with spaces/dashes, and the plugin stores an 00-padded form for short numbers.
    $compact  = preg_replace( '/[\s\-]+/', '', $search );
    $variants = array_unique( array_filter( array( $search, $compact, wcfh_normalize_waybill( $compact ) ) ) );
    $statuses = array_keys( wc_get_order_statuses() );
    $keys     = array( '_apc_consignment_number', '_apc_order_id', '_casafan_po_number', '_xero_invoice_number', '_order_number', '_wcfh_dhl_tracking', '_wcfh_dhl_waybill', 'post_content' );
    $found    = array();

    $add = function( $order ) use ( &$found ) {
        if ( is_object( $order ) && ! is_a( $order, 'WC_Order_Refund' ) ) {
            $found[ $order->get_id() ] = $order;
        }
    };
    if ( ctype_digit( $compact ) && strlen( $compact ) < 10 ) {
        $add( wc_get_order( absint( $compact ) ) );
    }
    global $wpdb;
    foreach ( $variants as $value ) {
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_content LIKE %s LIMIT 50", '%' . $wpdb->esc_like( $value ) . '%' ) );
        foreach ( (array) $ids as $post_id ) {
            $add( wc_get_order( absint( $post_id ) ) );
        }
    }
    foreach ( $keys as $key ) {
        foreach ( $variants as $value ) {
            foreach ( array( '=', 'LIKE' ) as $compare ) {
                try {
                    $rows = wc_get_orders( array(
                        'type'       => 'shop_order',
                        'status'     => $statuses,
                        'limit'      => 50,
                        'orderby'    => 'date',
                        'order'      => 'DESC',
                        'meta_query' => array( array( 'key' => $key, 'value' => $value, 'compare' => $compare ) ),
                    ) );
                } catch ( Throwable $e ) {
                    $rows = array();
                }
                foreach ( (array) $rows as $row ) {
                    $add( $row );
                }
            }
        }
    }

    return array_values( $found );
}

// Cache today's labelled order IDs briefly: the meta queries are slow on large stores and run on every page load.
add_action( 'woocommerce_after_order_object_save', function() {
    delete_transient( 'wcfh_today_labeled_ids' );
} );

function wcfh_get_todays_labeled_orders( $server_search = '' ) {
    // Searches filter this list in PHP afterwards, so they can use the cached list too.
    $cached = get_transient( 'wcfh_today_labeled_ids' );
    if ( is_array( $cached ) && $cached['day'] === current_time( 'Y-m-d' ) ) {
        return array_values( array_filter( array_map( 'wc_get_order', $cached['ids'] ) ) );
    }
    $labeled = wcfh_query_todays_labeled_orders();
    set_transient( 'wcfh_today_labeled_ids', array( 'day' => current_time( 'Y-m-d' ), 'ids' => array_map( function( $o ) { return $o->get_id(); }, $labeled ) ), 5 * MINUTE_IN_SECONDS );
    return $labeled;
}

function wcfh_query_todays_labeled_orders() {
    $today         = current_time( 'Y-m-d' );
    $today_compact = current_time( 'Ymd' );
    if ( wcfh_index_ready() ) {
        $orders = wcfh_index_todays_labeled_candidates();
    } else {
        $base_query       = array(
            'type'     => 'shop_order',
            'status'   => array_keys( wc_get_order_statuses() ),
            'limit'    => 100,
            'orderby'  => 'modified',
            'order'    => 'DESC',
        );
        // Two simple single-condition queries: combining them in one OR/AND meta_query joined the meta table several times (~3s).
        $orders_booked_today = wc_get_orders( array_merge( $base_query, array(
            'meta_key'     => '_apc_booked_at',
            'meta_value'   => $today,
            'meta_compare' => 'LIKE',
        ) ) );
        $orders_waybill_today = wc_get_orders( array_merge( $base_query, array(
            'meta_key'     => '_apc_consignment_number',
            'meta_value'   => $today_compact,
            'meta_compare' => 'LIKE',
        ) ) );
        $orders = array_merge( $orders_booked_today, $orders_waybill_today );
    }

    $labeled_orders = array();
    $seen_order_ids = array();
    foreach ( $orders as $order ) {
        if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }

        $order_id     = (int) $order->get_id();
        $consignment  = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
        $apc_order_id = trim( (string) $order->get_meta( '_apc_order_id' ) );
        if ( isset( $seen_order_ids[ $order_id ] ) || ( $consignment === '' && $apc_order_id === '' ) ) {
            continue;
        }

        $booked_at         = (string) $order->get_meta( '_apc_booked_at' );
        $booked_today      = strpos( $booked_at, $today ) === 0;
        // The waybill date is only a fallback for orders with no booking time; a booking made on an earlier day is never "today".
        $consignment_today = $booked_at === '' && strpos( $consignment, $today_compact ) === 0;

        // Merely editing an already-labelled order today (PO, invoice, notes) must not pin it.
        if ( $booked_today || $consignment_today ) {
            $labeled_orders[] = $order;
            $seen_order_ids[ $order_id ] = true;
        }
    }

    usort( $labeled_orders, function( $order_a, $order_b ) {
        $modified_a = $order_a->get_date_modified();
        $modified_b = $order_b->get_date_modified();
        return strcmp(
            $modified_b ? $modified_b->date( 'Y-m-d H:i:s' ) : '',
            $modified_a ? $modified_a->date( 'Y-m-d H:i:s' ) : ''
        );
    } );

    return $labeled_orders;
}

function wcfh_processed_label_timestamp( $order ) {
    $booked_at = trim( (string) $order->get_meta( '_apc_booked_at' ) );
    if ( $booked_at !== '' ) {
        try {
            $booked = new DateTime( $booked_at, wp_timezone() );
            return $booked->getTimestamp();
        } catch ( Exception $e ) {
            // Fall back to the date embedded in the consignment for legacy records.
        }
    }

    $consignment = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
    if ( preg_match( '/^(\d{8})/', $consignment, $match ) ) {
        $timestamp = DateTime::createFromFormat( '!Ymd', $match[1], wp_timezone() );
        return $timestamp ? $timestamp->getTimestamp() : 0;
    }

    return 0;
}

// Label transactions from the requested date onward, newest first. Search is limited to this label history.
function wcfh_get_processed_label_orders( $from_date, $search = '' ) {
    global $wpdb;
    $from_date = (string) $from_date;
    $cutoff    = ( new DateTime( $from_date . ' 00:00:00', wp_timezone() ) )->getTimestamp();
    $orders    = array();

    if ( wcfh_index_ready() && ( wcfh_index_months() === 0 || wcfh_index_months() >= 12 ) ) {
        $where         = array();
        $terms         = preg_split( '/\s+/', strtolower( ltrim( trim( $search ), '#' ) ), -1, PREG_SPLIT_NO_EMPTY );
        $cutoff_local  = $from_date . ' 00:00:00';
        $cutoff_compact = str_replace( '-', '', $from_date );
        $where[]       = $wpdb->prepare(
            "((booked_at >= %s) OR (booked_at IS NULL AND apc_consignment >= %s))",
            $cutoff_local,
            $cutoff_compact
        );
        $where[] = "(apc_consignment <> '' OR apc_order_id <> '')";
        foreach ( $terms as $term ) {
            $like    = '%' . $wpdb->esc_like( $term ) . '%';
            $where[] = $wpdb->prepare( "(search_text LIKE %s OR REPLACE(search_text,' ','') LIKE %s)", $like, $like );
        }
        $ids = $wpdb->get_col(
            'SELECT order_id FROM ' . wcfh_index_table()
            . ' WHERE ' . implode( ' AND ', $where )
            . ' ORDER BY booked_at DESC, apc_consignment DESC'
        );
        $orders = array_values( array_filter( array_map( 'wc_get_order', array_map( 'intval', $ids ) ) ) );
    }

    $base_query = array(
        'type'    => 'shop_order',
        'status'  => array_keys( wc_get_order_statuses() ),
        'limit'   => -1,
        'orderby' => 'modified',
        'order'   => 'DESC',
    );
    $orders = array_merge( $orders, wc_get_orders( array_merge( $base_query, array(
        'meta_key'     => '_apc_booked_at',
        'meta_value'   => $from_date . ' 00:00:00',
        'meta_compare' => '>=',
    ) ) ) );
    foreach ( wc_get_orders( array_merge( $base_query, array(
        'meta_key'     => '_apc_consignment_number',
        'meta_value'   => str_replace( '-', '', $from_date ),
        'meta_compare' => '>=',
    ) ) ) as $legacy_order ) {
        $orders[] = $legacy_order;
    }

    $seen   = array();
    $orders = array_values( array_filter( $orders, function( $order ) use ( $cutoff, &$seen ) {
        if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) || isset( $seen[ $order->get_id() ] ) ) {
            return false;
        }
        $seen[ $order->get_id() ] = true;
        return wcfh_processed_label_timestamp( $order ) >= $cutoff
            && ( trim( (string) $order->get_meta( '_apc_consignment_number' ) ) !== '' || trim( (string) $order->get_meta( '_apc_order_id' ) ) !== '' );
    } ) );

    if ( $search !== '' ) {
        $orders = wcfh_filter_orders_by_search( $orders, $search );
    }
    usort( $orders, function( $a, $b ) {
        return wcfh_processed_label_timestamp( $b ) <=> wcfh_processed_label_timestamp( $a );
    } );
    return $orders;
}

// 3. Render Settings Page
function wcfh_render_settings_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    wp_enqueue_media();
    ?>
    <div class="wrap">
        <h1>Casafan &amp; APC Hypaship Fulfillment Settings</h1>
        <form method="post" action="options.php">
            <?php settings_fields( 'wcfh_settings_group' ); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Casafan Supplier Email</th>
                    <td>
                        <input type="text" name="wcfh_casafan_email" value="<?php echo esc_attr( get_option( 'wcfh_casafan_email', 'casa@henleyfan.com' ) ); ?>" class="regular-text" />
                        <p class="description">The primary Casafan address. Separate multiple To addresses with commas.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Casafan PO Cc Email(s)</th>
                    <td>
                        <input type="text" name="wcfh_casafan_cc_emails" value="<?php echo esc_attr( get_option( 'wcfh_casafan_cc_emails', '' ) ); ?>" class="regular-text" placeholder="name@example.com, other@example.com" />
                        <p class="description">Optional. Separate additional copy recipients with commas.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Casafan Standard Message</th>
                    <td>
                        <textarea name="wcfh_casafan_standard_message" rows="5" class="large-text"><?php echo esc_textarea( get_option( 'wcfh_casafan_standard_message', "Hello Casafan Team,\n\nPlease process the following purchase order." ) ); ?></textarea>
                        <p class="description">This message appears above the PO details in every Casafan purchase order email.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Casafan Email Footer</th>
                    <td>
                        <textarea name="wcfh_casafan_email_footer" rows="5" class="large-text"><?php echo esc_textarea( get_option( 'wcfh_casafan_email_footer', 'This e-mail including any attachments is confidential and may be legally privileged. It is intended solely for the use of the individual to whom it is addressed. If you are not the intended recipient, be advised that you have received this e-mail in error and that any use, dissemination, forwarding, printing or copying of this e-mail is strictly prohibited. All our quotes/proformas are valid for 30 days only and subject to our standard terms and conditions which are available on request.' ) ); ?></textarea>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Default Casafan Delivery Address</th>
                    <td>
                        <textarea name="wcfh_casafan_delivery_address" rows="5" class="large-text"><?php echo esc_textarea( get_option( 'wcfh_casafan_delivery_address', '' ) ); ?></textarea>
                        <p class="description">Used unless a custom delivery address is entered in the Casafan Purchase Orders panel.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Next Sequential PO Number</th>
                    <td>
                        <input type="number" name="wcfh_next_po_number" value="<?php echo esc_attr( get_option( 'wcfh_next_po_number', 2952 ) ); ?>" class="small-text" />
                        <p class="description">Formats email subject &amp; APC reference using <code>PO XXXX</code> (auto-increments after each email).</p>
                    </td>
                </tr>
                <tr>
                    <th colspan="2"><h2>Location 1: APC - Office (Default)</h2></th>
                </tr>
                <tr>
                    <th scope="row">Location Name</th>
                    <td><input type="text" name="wcfh_apc_loc1_name" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc1_name', 'APC - Office' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row">Office Despatcher Email(s)</th>
                    <td>
                        <input type="text" name="wcfh_apc_loc1_despatch_email" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc1_despatch_email', '' ) ); ?>" class="regular-text" />
                        <p class="description">Comma-separated email addresses for merged APC labels.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">APC Endpoint</th>
                    <td>
                        <input type="url" name="wcfh_apc_endpoint" value="<?php echo esc_attr( get_option( 'wcfh_apc_endpoint', 'https://hypaship.com/api/3.0' ) ); ?>" class="regular-text" />
                        <p class="description">Live API v3 base URL: <code>https://hypaship.com/api/3.0</code></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Username</th>
                    <td><input type="text" name="wcfh_apc_username" value="<?php echo esc_attr( get_option( 'wcfh_apc_username', 'peter@henleyfan.com' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row">Password</th>
                    <td><input type="password" name="wcfh_apc_password" value="<?php echo esc_attr( get_option( 'wcfh_apc_password', '' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th colspan="2"><h2>Location 2: APC - Warehouse</h2></th>
                </tr>
                <tr>
                    <th scope="row">Location Name</th>
                    <td><input type="text" name="wcfh_apc_loc2_name" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_name', 'APC - Warehouse' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row">Warehouse Despatcher Email(s)</th>
                    <td>
                        <input type="text" name="wcfh_apc_loc2_despatch_email" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_despatch_email', '' ) ); ?>" class="regular-text" />
                        <p class="description">Comma-separated email addresses for merged APC labels.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Warehouse APC Username</th>
                    <td>
                        <input type="text" name="wcfh_apc_loc2_username" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_username', '' ) ); ?>" class="regular-text" />
                        <p class="description">Leave blank to use the Location 1 APC username.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Warehouse APC Password</th>
                    <td>
                        <input type="password" name="wcfh_apc_loc2_password" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_password', '' ) ); ?>" class="regular-text" />
                        <p class="description">Leave blank to use the Location 1 APC password.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Warehouse Collection Address</th>
                    <td>
                        <input type="text" name="wcfh_apc_loc2_collection_company" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_collection_company', '' ) ); ?>" class="regular-text" placeholder="Company Name" /><br>
                        <input type="text" name="wcfh_apc_loc2_collection_address1" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_collection_address1', '' ) ); ?>" class="regular-text" placeholder="Address Line 1" /><br>
                        <input type="text" name="wcfh_apc_loc2_collection_city" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_collection_city', '' ) ); ?>" class="regular-text" placeholder="City" /><br>
                        <input type="text" name="wcfh_apc_loc2_collection_postcode" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_collection_postcode', '' ) ); ?>" class="regular-text" placeholder="Postcode" /><br>
                        <input type="text" name="wcfh_apc_loc2_collection_phone" value="<?php echo esc_attr( get_option( 'wcfh_apc_loc2_collection_phone', '' ) ); ?>" class="regular-text" placeholder="Collection phone (blank = Delivery Note Phone)" />
                        <p class="description">Optional. Set Address Line 1 and Postcode to send this collection address with warehouse bookings. If omitted, Hypaship uses the account default collection address.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Default APC Service Code</th>
                    <td>
                        <input type="text" name="wcfh_apc_service_code" value="<?php echo esc_attr( get_option( 'wcfh_apc_service_code', 'ND16' ) ); ?>" class="small-text" />
                        <p class="description">Common APC codes: <code>ND16</code> (Next Day by 16:00), <code>ND12</code> (Next Day by 12:00), <code>ND10</code> (Next Day by 10:00).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Default Product Description</th>
                    <td>
                        <input type="text" name="wcfh_apc_product_description" value="<?php echo esc_attr( get_option( 'wcfh_apc_product_description', 'Ceiling fans' ) ); ?>" class="regular-text" />
                        <p class="description">Sent in APC <code>ProductDescription</code> (defaults to <code>Ceiling fans</code>).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Default Weight per Item (kg)</th>
                    <td>
                        <input type="number" step="0.5" min="0.5" name="wcfh_apc_default_item_weight" value="<?php echo esc_attr( get_option( 'wcfh_apc_default_item_weight', 8.0 ) ); ?>" class="small-text" /> kg
                        <p class="description">Used automatically when a product has no weight set in WooCommerce (default: <code>8 kg</code> per item).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Default Box Dimensions (cm)</th>
                    <td>
                        L: <input type="number" min="1" name="wcfh_apc_default_length" value="<?php echo esc_attr( get_option( 'wcfh_apc_default_length', 40 ) ); ?>" class="small-text" /> &times;
                        W: <input type="number" min="1" name="wcfh_apc_default_width" value="<?php echo esc_attr( get_option( 'wcfh_apc_default_width', 40 ) ); ?>" class="small-text" /> &times;
                        H: <input type="number" min="1" name="wcfh_apc_default_height" value="<?php echo esc_attr( get_option( 'wcfh_apc_default_height', 30 ) ); ?>" class="small-text" /> cm
                    </td>
                </tr>
                <tr>
                    <th scope="row">Copy Despatch Emails To</th>
                    <td>
                        <input type="text" name="wcfh_despatch_cc_emails" value="<?php echo esc_attr( get_option( 'wcfh_despatch_cc_emails', '' ) ); ?>" class="regular-text" placeholder="name@example.com, other@example.com" />
                        <p class="description">Comma-separated. These addresses are copied (Cc) on every APC label and delivery note email sent to despatch. Invalid addresses are dropped when you save.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Fulfillment Admin Name</th>
                    <td>
                        <input type="text" name="wcfh_fulfillment_admin_name" value="<?php echo esc_attr( get_option( 'wcfh_fulfillment_admin_name', '' ) ); ?>" class="regular-text" />
                        <p class="description">Signs off the covering email sent to despatchers ("Best regards, ...").</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Delivery Note Logo</th>
                    <td>
                        <input type="url" id="wcfh_dn_logo_url" name="wcfh_dn_logo_url" value="<?php echo esc_attr( get_option( 'wcfh_dn_logo_url', '' ) ); ?>" class="regular-text" placeholder="https://" />
                        <button type="button" class="button" id="wcfh-dn-logo-select">Select/Upload Logo</button>
                        <p class="description">PNG or JPG. Leave blank to print the built-in green and gold Henley Fan emblem.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Delivery Note Company Name</th>
                    <td><input type="text" name="wcfh_dn_company_name" value="<?php echo esc_attr( get_option( 'wcfh_dn_company_name', 'The Henley Fan Company Ltd' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row">Delivery Note Company Address</th>
                    <td><textarea name="wcfh_dn_company_address" rows="2" class="large-text"><?php echo esc_textarea( get_option( 'wcfh_dn_company_address', "Unit 1, 22 Harrison Close\nTwyford, Berkshire, RG10 0LL" ) ); ?></textarea></td>
                </tr>
                <tr>
                    <th scope="row">Delivery Note Phone</th>
                    <td><input type="text" name="wcfh_dn_company_phone" value="<?php echo esc_attr( get_option( 'wcfh_dn_company_phone', '01256 636 509' ) ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row">Delivery Note Website</th>
                    <td><input type="text" name="wcfh_dn_company_web" value="<?php echo esc_attr( get_option( 'wcfh_dn_company_web', 'www.henleyfan.com' ) ); ?>" class="regular-text" /></td>
                </tr>
            </table>
            <?php submit_button(); ?>
            <script>
            jQuery(function($){
                $('#wcfh-dn-logo-select').on('click', function(e){
                    e.preventDefault();
                    var frame = wp.media({ title: 'Select Delivery Note Logo', library: { type: 'image' }, multiple: false });
                    frame.on('select', function(){ $('#wcfh_dn_logo_url').val(frame.state().get('selection').first().toJSON().url); });
                    frame.open();
                });
            });
            </script>
        </form>

        <hr>
        <h2>Import PO Numbers from CSV</h2>
        <?php
        $import_result = get_transient( 'wcfh_po_import_' . get_current_user_id() );
        if ( is_array( $import_result ) ) {
            delete_transient( 'wcfh_po_import_' . get_current_user_id() );
            printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $import_result['type'] ), wp_kses( $import_result['message'], array( 'br' => array() ) ) );
        }
        ?>
        <p>Save your spreadsheet as <strong>CSV</strong> (File &rarr; Save As / Download &rarr; CSV) with a header row. Needed columns: <code>Order #</code> and <code>PO</code>. An optional <code>Xero Inv</code> column also fills the Xero invoice number. Existing PO numbers are overwritten.</p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
            <input type="hidden" name="action" value="wcfh_import_po_csv">
            <?php wp_nonce_field( 'wcfh_import_po_csv' ); ?>
            <input type="file" name="po_csv" accept=".csv,text/csv" required>
            <?php submit_button( 'Import PO Numbers', 'secondary', 'submit', false ); ?>
        </form>

        <h2 style="margin-top:24px;">Import PO Numbers by Xero Invoice</h2>
        <p>Use this when you have no WooCommerce order numbers. Save the spreadsheet as <strong>CSV</strong> with a header row containing a <code>Casa PO</code> column and a <code>Xero Invoice</code> column. Each Xero invoice number is matched to the order holding that invoice number (e.g. <code>6489</code> matches <code>INV-6489</code>). Invoices matching no order or several orders, and invoice numbers repeated in the file, are skipped and listed. Existing PO numbers are overwritten.</p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcfh-xero-po-form">
            <input type="hidden" name="action" value="wcfh_import_po_by_xero_csv">
            <?php wp_nonce_field( 'wcfh_import_po_by_xero_csv' ); ?>
            <p><input type="file" id="wcfh-xero-po-file" accept=".csv,.txt,text/csv"> <em>(the file is read in your browser and sent as text, so no file upload is needed)</em></p>
            <p>Or paste the rows here (include the header row):</p>
            <textarea name="po_csv_text" id="wcfh-xero-po-text" rows="6" style="width:100%;max-width:600px;font-family:monospace;" required></textarea>
            <?php submit_button( 'Import PO Numbers by Xero Invoice', 'secondary', 'submit', false ); ?>
        </form>
        <div id="wcfh-xero-po-result" style="margin-top:10px;max-width:800px;"></div>
        <script>
        (function(){
            var form = document.getElementById('wcfh-xero-po-form');
            var text = document.getElementById('wcfh-xero-po-text');
            var out  = document.getElementById('wcfh-xero-po-result');
            document.getElementById('wcfh-xero-po-file').addEventListener('change', function(e){
                var f = e.target.files[0];
                if (!f) { return; }
                var r = new FileReader();
                r.onload = function(){ text.value = r.result; };
                r.readAsText(f);
            });
            function show(type, html){ out.innerHTML = '<div class="notice notice-' + type + ' inline"><p>' + html + '</p></div>'; }
            form.addEventListener('submit', function(e){
                e.preventDefault();
                show('info', 'Importing... this can take a minute on a large order list.');
                var data = new FormData(form);
                data.set('action', 'wcfh_import_po_by_xero_csv');
                fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', body: data, credentials: 'same-origin' })
                    .then(function(r){ return r.text().then(function(t){ return { status: r.status, body: t }; }); })
                    .then(function(res){
                        try {
                            var j = JSON.parse(res.body);
                            show(j.type || 'info', j.message);
                        } catch (err) {
                            var snippet = res.body.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
                            show('error', 'Unexpected server response (HTTP ' + res.status + '): ' + (snippet || 'empty response') + '. A response of 0 or -1 usually means your WordPress login expired; reload the page and try again.');
                        }
                    })
                    .catch(function(err){ show('error', 'Request failed: ' + err.message); });
            });
        })();
        </script>
    </div>
    <?php
}

add_action( 'admin_post_wcfh_import_po_csv', 'wcfh_handle_import_po_csv' );
function wcfh_handle_import_po_csv() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_import_po_csv' );

    $finish = function( $type, $message ) {
        set_transient( 'wcfh_po_import_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 300 );
        wp_safe_redirect( admin_url( 'admin.php?page=wc-casafan-apc-settings' ) );
        exit;
    };

    $tmp = isset( $_FILES['po_csv']['tmp_name'] ) ? $_FILES['po_csv']['tmp_name'] : '';
    if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) {
        $finish( 'error', 'No CSV file was uploaded.' );
    }
    $handle = fopen( $tmp, 'r' );
    $header = $handle ? fgetcsv( $handle ) : false;
    if ( ! $header ) {
        $finish( 'error', 'The file is empty or not a valid CSV. Save the spreadsheet as CSV and try again.' );
    }
    $header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
    $order_col = $po_col = $xero_col = null;
    foreach ( $header as $index => $name ) {
        $name = strtolower( trim( (string) $name ) );
        if ( $order_col === null && preg_match( '/order/', $name ) ) {
            $order_col = $index;
        } elseif ( $xero_col === null && preg_match( '/xero|inv/', $name ) ) {
            $xero_col = $index;
        } elseif ( $po_col === null && preg_match( '/\bpo\b|purchase/', $name ) ) {
            $po_col = $index;
        }
    }
    if ( $order_col === null || $po_col === null ) {
        $finish( 'error', 'Could not find the columns. The header row needs an "Order #" column and a "PO" column.' );
    }

    $updated  = 0;
    $missing  = array();
    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        $order_ref = trim( ltrim( trim( (string) ( $row[ $order_col ] ?? '' ) ), '#' ) );
        $po        = sanitize_text_field( trim( (string) ( $row[ $po_col ] ?? '' ) ) );
        if ( $order_ref === '' || $po === '' ) {
            continue;
        }
        $order = ctype_digit( $order_ref ) ? wc_get_order( absint( $order_ref ) ) : null;
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            $matches = wc_get_orders( array( 'limit' => 1, 'meta_key' => '_order_number', 'meta_value' => $order_ref ) );
            $order   = ! empty( $matches ) ? $matches[0] : null;
        }
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            $missing[] = $order_ref;
            continue;
        }
        $po = wcfh_format_casafan_po( $po );
        $order->update_meta_data( '_casafan_po_number', wcfh_format_casafan_po( $po ) );
        if ( $xero_col !== null && trim( (string) ( $row[ $xero_col ] ?? '' ) ) !== '' ) {
            $order->update_meta_data( '_xero_invoice_number', sanitize_text_field( trim( $row[ $xero_col ] ) ) );
        }
        $order->add_order_note( sprintf( 'PO number %s imported from CSV.', $po ) );
        $order->save();
        $updated++;
    }
    fclose( $handle );
    if ( $updated > 0 ) {
        delete_option( 'wcfh_casafan_po_history_backfilled' );
    }

    $message = sprintf( 'Imported PO numbers for %d order(s).', $updated );
    if ( ! empty( $missing ) ) {
        $message .= '<br>Orders not found: ' . esc_html( implode( ', ', array_slice( $missing, 0, 30 ) ) ) . ( count( $missing ) > 30 ? ' ...' : '' );
    }
    $finish( ! empty( $missing ) || $updated === 0 ? 'warning' : 'success', $message );
}

// Normalises "INV-6489", "inv 06489" and "6489" to the same key.
function wcfh_normalize_invoice_key( $invoice ) {
    return ltrim( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', preg_replace( '/^\s*INV[-\s]*/i', '', (string) $invoice ) ) ), '0' );
}

// Maps normalised invoice key => orders, reading the invoice number exactly as the orders table shows it.
function wcfh_build_xero_invoice_map() {
    $map = array();
    if ( function_exists( 'wp_raise_memory_limit' ) ) {
        wp_raise_memory_limit( 'admin' );
    }
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 300 );
    }
    $statuses = array_keys( wc_get_order_statuses() );
    $page     = 1;
    do {
        $ids = (array) wc_get_orders( array(
            'type'    => 'shop_order',
            'status'  => $statuses,
            'limit'   => 200,
            'paged'   => $page,
            'orderby' => 'ID',
            'order'   => 'DESC',
            'return'  => 'ids',
        ) );
        foreach ( $ids as $id ) {
            $order = wc_get_order( $id );
            if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
                continue;
            }
            $key = wcfh_normalize_invoice_key( wcfh_get_order_invoice_number( $order ) );
            if ( $key !== '' ) {
                $map[ $key ][] = $order;
            }
        }
        $page++;
    } while ( count( $ids ) === 200 && $page <= 100 );
    return $map;
}

// Logged-out requests (expired session) otherwise get a blank page from admin-post.php.
add_action( 'admin_post_nopriv_wcfh_import_po_by_xero_csv', 'wcfh_admin_post_session_expired' );
add_action( 'admin_post_nopriv_wcfh_import_po_csv', 'wcfh_admin_post_session_expired' );
add_action( 'admin_post_nopriv_wcfh_force_hub_update', 'wcfh_admin_post_session_expired' );
function wcfh_admin_post_session_expired() {
    wp_die(
        'Your WordPress login session was not recognised for this request, so nothing was changed. Please <a href="' . esc_url( wp_login_url( admin_url( 'admin.php?page=wc-casafan-apc-settings' ) ) ) . '">log in again</a> and retry.',
        'Session expired',
        array( 'response' => 401 )
    );
}

add_action( 'admin_post_wcfh_import_po_by_xero_csv', 'wcfh_handle_import_po_by_xero_csv' );
add_action( 'wp_ajax_wcfh_import_po_by_xero_csv', 'wcfh_handle_import_po_by_xero_csv' );
function wcfh_handle_import_po_by_xero_csv() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_import_po_by_xero_csv' );

    $finish = function( $type, $message ) {
        if ( wp_doing_ajax() ) {
            wp_send_json( array( 'type' => $type, 'message' => $message ) );
        }
        set_transient( 'wcfh_po_import_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 300 );
        // Also show the result at the top of the Hub, where the PO column is visible.
        set_transient(
            'wcfh_update_notice_' . get_current_user_id(),
            array( 'type' => $type, 'message' => wp_strip_all_tags( str_replace( '<br>', ' • ', $message ) ) ),
            300
        );
        wp_safe_redirect( admin_url( 'admin.php?page=wc-casafan-apc-hub' ) );
        exit;
    };

    $raw = isset( $_POST['po_csv_text'] ) ? (string) wp_unslash( $_POST['po_csv_text'] ) : '';
    if ( trim( $raw ) === '' ) {
        $finish( 'error', 'No CSV data was received. Choose the CSV file or paste its rows, then press Import.' );
    }
    if ( strncmp( $raw, "\xFF\xFE", 2 ) === 0 || strncmp( $raw, "\xFE\xFF", 2 ) === 0 ) {
        $raw = mb_convert_encoding( $raw, 'UTF-8', 'UTF-16' );
    }
    $raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
    if ( trim( $raw ) === '' || strncmp( $raw, 'PK', 2 ) === 0 ) {
        $finish( 'error', 'The file is empty or not a CSV (Excel .xlsx files are not supported). In Excel use File > Save As > CSV, then upload that.' );
    }
    $first_line = strtok( $raw, "\r\n" );
    $delimiter  = ',';
    foreach ( array( ';', "\t" ) as $candidate ) {
        if ( substr_count( $first_line, $candidate ) > substr_count( $first_line, $delimiter ) ) {
            $delimiter = $candidate;
        }
    }
    $handle = fopen( 'php://temp', 'r+' );
    fwrite( $handle, $raw );
    rewind( $handle );
    $header = fgetcsv( $handle, 0, $delimiter );
    if ( ! $header ) {
        $finish( 'error', 'The file is empty or not a valid CSV. Save the spreadsheet as CSV and try again.' );
    }
    $po_col = $xero_col = null;
    foreach ( $header as $index => $name ) {
        $name = strtolower( trim( (string) $name ) );
        if ( $xero_col === null && preg_match( '/xero|inv/', $name ) ) {
            $xero_col = $index;
        } elseif ( $po_col === null && preg_match( '/po\b|purchase/', $name ) ) {
            $po_col = $index;
        }
    }
    if ( $xero_col === null || $po_col === null ) {
        $finish( 'error', 'Could not find the columns. Headers seen: ' . esc_html( implode( ' | ', array_map( 'trim', $header ) ) ) . '. The header row needs a "Casa PO" column and a "Xero Invoice" column.' );
    }

    $pairs     = array();
    $rows_read = 0;
    while ( ( $row = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
        $invoice = sanitize_text_field( trim( (string) ( $row[ $xero_col ] ?? '' ) ) );
        $po      = sanitize_text_field( trim( (string) ( $row[ $po_col ] ?? '' ) ) );
        if ( $invoice === '' || $po === '' ) {
            continue;
        }
        $rows_read++;
        $pairs[ wcfh_normalize_invoice_key( $invoice ) ][] = array( $invoice, $po );
    }
    fclose( $handle );
    $invoice_map = wcfh_build_xero_invoice_map();

    $updated   = 0;
    $missing   = array();
    $ambiguous = array();
    $repeated  = array();
    foreach ( $pairs as $key => $entries ) {
        $invoice = $entries[0][0];
        if ( count( $entries ) > 1 ) {
            $repeated[] = $invoice . ' (' . implode( ' / ', array_column( $entries, 1 ) ) . ')';
            continue;
        }
        $po      = wcfh_format_casafan_po( $entries[0][1] );
        $matches = $invoice_map[ $key ] ?? array();
        if ( empty( $matches ) ) {
            $missing[] = $invoice;
            continue;
        }
        if ( count( $matches ) > 1 ) {
            $ambiguous[] = $invoice;
            continue;
        }
        $order = $matches[0];
        $order->update_meta_data( '_casafan_po_number', $po );
        $order->add_order_note( sprintf( 'PO number %s imported from CSV (matched on Xero invoice %s).', $po, $invoice ) );
        $order->save();
        $updated++;
    }
    if ( $updated > 0 ) {
        delete_option( 'wcfh_casafan_po_history_backfilled' );
    }

    $limit   = function( $list ) {
        return esc_html( implode( ', ', array_slice( $list, 0, 30 ) ) ) . ( count( $list ) > 30 ? ' ...' : '' );
    };
    $message = sprintf( '✅ Import complete: PO numbers saved for %d order(s) by Xero invoice (%d row(s) read from the file).', $updated, $rows_read );
    if ( ! empty( $missing ) ) {
        $message .= '<br>No order found for Xero invoice: ' . $limit( $missing );
    }
    if ( ! empty( $ambiguous ) ) {
        $message .= '<br>Several orders share Xero invoice (skipped): ' . $limit( $ambiguous );
    }
    if ( ! empty( $repeated ) ) {
        $message .= '<br>Invoice repeated in the file with different rows (skipped): ' . $limit( $repeated );
    }
    $finish( $updated > 0 ? 'success' : 'warning', $message );
}

// Helper: Normalize APC Waybill / Consignment Number
function wcfh_normalize_waybill( $raw_waybill ) {
    $clean = trim( (string) $raw_waybill );
    if ( $clean === '' ) {
        return '';
    }
    if ( preg_match( '/^\d{11}$/', $clean ) ) {
        return '00' . $clean;
    }
    return $clean;
}

// Collection contact email: the first despatcher email for the location, else the Casafan email.
function wcfh_get_collection_email( $location ) {
    foreach ( preg_split( '/[\s,;]+/', (string) ( $location['despatch_email'] ?? '' ) ) as $candidate ) {
        $email = sanitize_email( $candidate );
        if ( $email !== '' && is_email( $email ) ) {
            return substr( $email, 0, 60 );
        }
    }
    foreach ( explode( ',', wcfh_sanitize_email_list( get_option( 'wcfh_casafan_email', 'casa@henleyfan.com' ) ) ) as $candidate ) {
        $candidate = sanitize_email( trim( $candidate ) );
        if ( $candidate !== '' ) {
            return $candidate;
        }
    }
    return '';
}

// Helper: Build Default Delivery Instructions
function wcfh_build_delivery_instructions( $order, $override = null ) {
    if ( $override !== null ) {
        return mb_substr( trim( (string) $override ), 0, 100 );
    }

    $required_text = 'DO NOT LEAVE WITH NEIGHBOUR';
    $note = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $order->get_customer_note() ) ) );
    $note = preg_replace( '/(?:\s*[-–—]\s*)?' . preg_quote( $required_text, '/' ) . '(?:\s*[-–—]\s*)?/i', ' ', $note );
    $note = trim( preg_replace( '/\s+/', ' ', $note ), " \t\n\r\0\x0B-–—" );

    if ( $note === '' ) {
        return $required_text;
    }

    $suffix = ' - ' . $required_text;
    $note   = rtrim( mb_substr( $note, 0, 100 - mb_strlen( $suffix ) ) );

    return $note . $suffix;
}

// Collects every base64 PDF label in an APC response (one per parcel), de-duplicated, in order.
function wcfh_extract_all_labels_from_response( $data, $raw_body ) {
    $found = array();
    $add   = function( $value ) use ( &$found ) {
        $clean = preg_replace( '/^data:application\/pdf;base64,/i', '', trim( (string) $value ) );
        $clean = preg_replace( '/\s+/', '', $clean );
        if ( strlen( $clean ) > 200 && ! in_array( $clean, $found, true ) ) {
            $decoded = base64_decode( $clean, true );
            if ( $decoded !== false && strpos( $decoded, '%PDF' ) === 0 ) {
                $found[] = $clean;
            }
        }
    };
    if ( is_array( $data ) ) {
        $keys_to_check = array( 'label', 'labels', 'base64label', 'labeldata', 'pdf', 'content', 'image', 'data', 'document', 'file' );
        $iterator      = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
        foreach ( $iterator as $key => $value ) {
            if ( is_string( $value ) ) {
                $trimmed = trim( $value );
                if ( strpos( $trimmed, 'JVBERi0' ) === 0 || in_array( strtolower( (string) $key ), $keys_to_check, true ) ) {
                    $add( $trimmed );
                }
            }
        }
    }
    if ( empty( $found ) && preg_match_all( '/(JVBERi0[A-Za-z0-9+\/=\r\n]+)/', (string) $raw_body, $m ) ) {
        foreach ( $m[1] as $candidate ) {
            $add( $candidate );
        }
    }
    return $found;
}

// Describes a JSON response's structure (keys and value types/lengths, no label data) for diagnostics.
function wcfh_label_response_shape( $data, $depth = 0 ) {
    if ( ! is_array( $data ) ) {
        return is_string( $data ) ? 'str' . strlen( $data ) : gettype( $data );
    }
    if ( $depth > 4 ) {
        return '...';
    }
    $out = array();
    foreach ( array_slice( $data, 0, 8, true ) as $k => $v ) {
        $out[ $k ] = wcfh_label_response_shape( $v, $depth + 1 );
    }
    return $out;
}

// Counts the pages in a base64 PDF.
function wcfh_label_pdf_page_count( $b64 ) {
    $pdf = base64_decode( (string) $b64, true );
    return $pdf === false ? 0 : (int) preg_match_all( '/\/Type\s*\/Page[^s]/', $pdf );
}

// APC returns each parcel's label plus one combined PDF of all of them: keep only the combined PDF when present.
function wcfh_collapse_label_set( $labels, $parcels = 0 ) {
    if ( count( $labels ) < 2 ) {
        return $labels;
    }
    $parcels = absint( $parcels );
    $best = null;
    $best_pages = 1;
    foreach ( $labels as $lbl ) {
        $pages = wcfh_label_pdf_page_count( $lbl );
        if ( $pages > $best_pages ) {
            $best = $lbl;
            $best_pages = $pages;
        }
    }
    if ( $best !== null ) {
        return array( $best );
    }
    // Page counts can't be read from every PDF, so fall back to the box count and PDF sizes.
    if ( $parcels > 0 && count( $labels ) > $parcels ) {
        $sizes = array_map( 'strlen', $labels );
        arsort( $sizes );
        $keys = array_keys( $sizes );
        if ( $parcels > 1 && $sizes[ $keys[0] ] >= 1.5 * $sizes[ $keys[1] ] ) {
            return array( $labels[ $keys[0] ] );
        }
        return array_slice( $labels, 0, $parcels );
    }
    return $labels;
}

// Saves the first label as the main PDF and any further parcel labels as extras.
function wcfh_store_label_set( $order, $labels ) {
    if ( empty( $labels ) ) {
        return;
    }
    $labels = wcfh_collapse_label_set( $labels, $order->get_meta( '_apc_parcel_count' ) );
    // Never replace a stored multi-label set with a smaller one (APC endpoints can return just one label).
    $existing = json_decode( (string) $order->get_meta( '_apc_label_extra' ), true );
    if ( is_array( $existing ) && count( $existing ) + 1 > count( $labels ) ) {
        return;
    }
    $order->update_meta_data( '_apc_label_base64', $labels[0] );
    if ( count( $labels ) > 1 ) {
        $order->update_meta_data( '_apc_label_extra', wp_json_encode( array_slice( $labels, 1 ) ) );
    } else {
        $order->delete_meta_data( '_apc_label_extra' );
    }
}

// Returns every parcel label PDF (base64) for an order: the main label plus any extras.
function wcfh_get_order_pdf_base64_list( $order, &$debug_log = array() ) {
    $first = wcfh_get_order_pdf_base64( $order, $debug_log );
    if ( $first === '' ) {
        return array();
    }
    $list   = array( $first );
    $extras = json_decode( (string) $order->get_meta( '_apc_label_extra' ), true );
    if ( is_array( $extras ) ) {
        foreach ( $extras as $extra ) {
            if ( is_string( $extra ) && $extra !== '' ) {
                $list[] = $extra;
            }
        }
    }
    // Trim label sets stored before duplicate handling existed (e.g. 1 box with 2 PDFs).
    $trimmed = wcfh_collapse_label_set( $list, $order->get_meta( '_apc_parcel_count' ) );
    if ( count( $trimmed ) < count( $list ) ) {
        $order->delete_meta_data( '_apc_label_extra' );
        wcfh_store_label_set( $order, $trimmed );
        $order->save();
        $list = $trimmed;
    }
    return $list;
}

// Helper: Fetch & Cache Single Order Zebra PDF Base64 from APC Hypaship
function wcfh_get_order_pdf_base64( $order, &$debug_log = array() ) {
    // A multi-box order cached with a single label may hold stale or partial labels: refetch once from APC.
    if ( absint( $order->get_meta( '_apc_parcel_count' ) ) > 1 && (string) $order->get_meta( '_apc_label_refetched3' ) === '' ) {
        $order->delete_meta_data( '_apc_label_base64' );
        $order->delete_meta_data( '_apc_label_extra' );
        $order->update_meta_data( '_apc_label_refetched3', '1' );
        $order->save();
    }
    $cached = (string) $order->get_meta( '_apc_label_base64' );
    if ( strlen( $cached ) > 200 ) {
        $clean_cached = preg_replace( '/^data:application\/pdf;base64,/i', '', trim( $cached ) );
        $decoded      = base64_decode( $clean_cached, true );
        if ( $decoded !== false && strpos( $decoded, '%PDF' ) === 0 ) {
            return $clean_cached;
        }
    }

    $location = wcfh_get_apc_location_config( $order->get_meta( '_apc_location' ) ?: 'loc1' );
    $endpoint = $location['endpoint'];
    $username = $location['username'];
    $password = $location['password'];
    if ( $endpoint === '' || $password === '' ) {
        $debug_log[] = 'Missing APC endpoint or password for ' . $location['name'] . '.';
        return '';
    }

    $apc_order_id = trim( (string) $order->get_meta( '_apc_order_id' ) );
    $waybill_raw  = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
    $waybill_full = wcfh_normalize_waybill( $waybill_raw );

    $auth_hdr = 'Basic ' . base64_encode( $username . ':' . $password );
    $candidates = array();

    if ( ! empty( $apc_order_id ) ) {
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $apc_order_id ) . '/Labels.json';
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $apc_order_id ) . '/Labels.pdf';
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $apc_order_id ) . '.json';
    }
    if ( ! empty( $waybill_full ) ) {
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $waybill_full ) . '/Labels.json?searchtype=CarrierWaybill';
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $waybill_full ) . '/Labels.pdf?searchtype=CarrierWaybill';
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $waybill_full ) . '.json?searchtype=CarrierWaybill';
    }
    if ( ! empty( $waybill_raw ) && $waybill_raw !== $waybill_full ) {
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $waybill_raw ) . '/Labels.json?searchtype=CarrierWaybill';
        $candidates[] = $endpoint . '/Orders/' . rawurlencode( $waybill_raw ) . '/Labels.pdf?searchtype=CarrierWaybill';
    }

    foreach ( $candidates as $url ) {
        $is_pdf_endpoint = ( stripos( $url, '.pdf' ) !== false );
        $res = wp_remote_get( $url, array(
            'headers' => array(
                'remote-user' => $auth_hdr,
                'Accept'      => $is_pdf_endpoint ? 'application/pdf' : 'application/json',
            ),
            'timeout' => 30,
        ) );

        if ( is_wp_error( $res ) ) {
            $debug_log[] = $url . ' => WP_Error: ' . $res->get_error_message();
            continue;
        }

        $code = wp_remote_retrieve_response_code( $res );
        $body = wp_remote_retrieve_body( $res );

        if ( $code >= 200 && $code < 300 && ! empty( $body ) ) {
            if ( strpos( $body, '%PDF' ) === 0 ) {
                $b64 = base64_encode( $body );
                if ( (string) $order->get_meta( '_apc_label_extra' ) === '' ) {
                    $order->update_meta_data( '_apc_label_base64', $b64 );
                    $order->save();
                }
                return $b64;
            }
            $json       = json_decode( $body, true );
            $all_labels = wcfh_extract_all_labels_from_response( $json, $body );
            if ( ! empty( $all_labels ) ) {
                $diag = array();
                foreach ( $all_labels as $lbl ) {
                    $pdf    = base64_decode( $lbl, true );
                    $diag[] = round( strlen( (string) $pdf ) / 1024 ) . 'KB/' . preg_match_all( '/\/Type\s*\/Page[^s]/', (string) $pdf ) . 'pg';
                }
                $shape = is_array( $json ) ? wp_json_encode( wcfh_label_response_shape( $json ) ) : 'non-JSON';
                $order->add_order_note( 'APC label fetch (' . preg_replace( '/^https?:\/\/[^\/]+/', '', $url ) . '): ' . count( $all_labels ) . ' PDF(s) [' . implode( ', ', $diag ) . '] boxes booked: ' . absint( $order->get_meta( '_apc_parcel_count' ) ) . '. Response shape: ' . substr( $shape, 0, 600 ) );
                $all_labels = wcfh_collapse_label_set( $all_labels, $order->get_meta( '_apc_parcel_count' ) );
                wcfh_store_label_set( $order, $all_labels );
                $order->save();
                return $all_labels[0];
            }
            $debug_log[] = $url . ' => HTTP ' . $code . ' (no PDF inside: ' . substr( wp_strip_all_tags( $body ), 0, 140 ) . ')';
        } else {
            $debug_log[] = $url . ' => HTTP ' . $code;
        }
    }

    return '';
}

// 4A. Single Label PDF Download Endpoint
add_action( 'admin_post_wcfh_download_apc_label', 'wcfh_handle_download_apc_label' );
function wcfh_handle_download_apc_label() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }

    $order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
    check_admin_referer( 'wcfh_download_label_' . $order_id );

    $order = wc_get_order( $order_id );
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_die( 'Order not found.' );
    }

    $debug_log    = array();
    $base64_label = wcfh_get_order_pdf_base64( $order, $debug_log );

    if ( empty( $base64_label ) ) {
        $waybill = $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' );
        wp_die(
            '<h3>APC Label PDF Not Ready Yet</h3>' .
            '<p>APC Hypaship created consignment <strong>' . esc_html( $waybill ) . '</strong> for Order #' . esc_html( $order->get_order_number() ) . ', but did not return the PDF yet.</p>' .
            '<p><a href="javascript:location.reload();" class="button button-primary">↻ Refresh &amp; Retry Label Download</a></p>' .
            '<hr><p style="font-size:11px; color:#666;"><strong>Debug trace:</strong><br>' . esc_html( implode( ' | ', $debug_log ) ) . '</p>'
        );
    }

    if ( ! empty( $order->get_meta( '_apc_label_extra' ) ) ) {
        wp_safe_redirect( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_print_batch_labels&order_ids=' . $order_id ), 'wcfh_print_batch_nonce' ) );
        exit;
    }

    $pdf_binary = base64_decode( $base64_label );
    if ( $pdf_binary === false || strpos( $pdf_binary, '%PDF' ) !== 0 ) {
        wp_die( 'Invalid PDF label data returned from APC.' );
    }

    $filename = 'APC-Label-Order-' . sanitize_file_name( $order->get_order_number() ) . '.pdf';
    header( 'Content-Type: application/pdf' );
    header( 'Content-Disposition: inline; filename="' . $filename . '"' );
    header( 'Content-Length: ' . strlen( $pdf_binary ) );
    echo $pdf_binary;
    exit;
}

// 4B. Batch Zebra PDF Print View (All Selected Orders in One Printable Document)
add_action( 'admin_post_wcfh_print_batch_labels', 'wcfh_handle_print_batch_labels' );
function wcfh_handle_print_batch_labels() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Unauthorized.' );
    }

    check_admin_referer( 'wcfh_print_batch_nonce' );

    $raw_ids   = isset( $_GET['order_ids'] ) ? sanitize_text_field( wp_unslash( $_GET['order_ids'] ) ) : '';
    $order_ids = array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) );

    if ( empty( $order_ids ) ) {
        wp_die( 'No orders selected for batch printing.' );
    }

    $labels_data = array();
    $missing     = array();

    foreach ( $order_ids as $oid ) {
        $order = wc_get_order( $oid );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }
        $log = array();
        $b64_list = wcfh_get_order_pdf_base64_list( $order, $log );
        if ( ! empty( $b64_list ) ) {
            foreach ( $b64_list as $b64 ) {
                $labels_data[] = array(
                    'order_id'     => $oid,
                    'order_number' => $order->get_order_number(),
                    'waybill'      => $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' ),
                    'b64'          => $b64,
                );
            }
        } else {
            $missing[] = '#' . $order->get_order_number();
        }
    }

    if ( empty( $labels_data ) ) {
        wp_die( '<h3>No APC Label PDFs Available</h3><p>Could not retrieve label PDFs from APC for the selected orders. Please try clicking Print on an individual order first.</p>' );
    }

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>APC Zebra Batch Labels (<?php echo count( $labels_data ); ?> Orders)</title>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
        <style>
            @page {
                size: 4in 6in;
                margin: 0;
            }
            html, body {
                margin: 0;
                padding: 0;
                background: #2c3338;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            }
            #toolbar {
                background: #1d2327;
                color: #fff;
                padding: 12px 20px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                position: sticky;
                top: 0;
                z-index: 100;
                box-shadow: 0 2px 6px rgba(0,0,0,0.3);
            }
            #toolbar button {
                background: #2271b1;
                color: #fff;
                border: none;
                padding: 8px 16px;
                font-size: 14px;
                font-weight: 600;
                border-radius: 4px;
                cursor: pointer;
            }
            #toolbar button:disabled {
                background: #646970;
                cursor: wait;
            }
            #pages-container {
                display: flex;
                flex-direction: column;
                align-items: center;
                padding: 20px 0;
                gap: 16px;
            }
            .label-sheet {
                background: #fff;
                width: 4in;
                height: 6in;
                box-shadow: 0 4px 12px rgba(0,0,0,0.4);
                overflow: hidden;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            .label-sheet canvas {
                width: 100% !important;
                height: 100% !important;
                display: block;
            }
            @media print {
                html, body {
                    background: #fff !important;
                }
                #toolbar {
                    display: none !important;
                }
                #pages-container {
                    padding: 0 !important;
                    gap: 0 !important;
                    display: block !important;
                }
                .label-sheet {
                    box-shadow: none !important;
                    margin: 0 !important;
                    page-break-after: always;
                    break-after: page;
                }
                .label-sheet:last-child {
                    page-break-after: auto;
                    break-after: auto;
                }
            }
        </style>
    </head>
    <body>
        <div id="toolbar">
            <div>
                <strong>APC Zebra Batch Print</strong> —
                <span id="status-text">Rendering labels...</span>
                <?php if ( ! empty( $missing ) ) : ?>
                    <span style="color:#ffb900; margin-left:10px;">(Skipped unready: <?php echo esc_html( implode( ', ', $missing ) ); ?>)</span>
                <?php endif; ?>
            </div>
            <button id="print-btn" disabled onclick="window.print()">🖨️ Print All Labels to Zebra</button>
        </div>
        <div id="pages-container"></div>

        <script>
            pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

            const labelDocs = <?php echo wp_json_encode( $labels_data ); ?>;
            const container = document.getElementById('pages-container');
            const statusEl  = document.getElementById('status-text');
            const printBtn  = document.getElementById('print-btn');
            const renderedOrderIds = new Set();
            const expectedDocuments = new Map();
            const completedDocuments = new Map();
            labelDocs.forEach(function(item) {
                expectedDocuments.set(item.order_id, (expectedDocuments.get(item.order_id) || 0) + 1);
            });
            window.addEventListener('afterprint', function() {
                const printedBody = new URLSearchParams();
                printedBody.append('action', 'wcfh_mark_apc_labels_printed');
                printedBody.append('nonce', <?php echo wp_json_encode( wp_create_nonce( 'wcfh_email_apc_labels' ) ); ?>);
                printedBody.append('order_ids', Array.from(renderedOrderIds).join(','));
                fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: printedBody.toString()
                });
            }, { once: true });

            function base64ToUint8Array(base64) {
                const raw = atob(base64);
                const arr = new Uint8Array(raw.length);
                for (let i = 0; i < raw.length; i++) {
                    arr[i] = raw.charCodeAt(i);
                }
                return arr;
            }

            async function renderAllLabels() {
                let totalPages = 0;
                for (const item of labelDocs) {
                    try {
                        const pdfData = base64ToUint8Array(item.b64);
                        const pdf = await pdfjsLib.getDocument({ data: pdfData }).promise;
                        if (pdf.numPages < 1) {
                            throw new Error('The label PDF has no pages.');
                        }
                        for (let pageNum = 1; pageNum <= pdf.numPages; pageNum++) {
                            const page = await pdf.getPage(pageNum);
                            const viewport = page.getViewport({ scale: 3.0 });
                            const sheet = document.createElement('div');
                            sheet.className = 'label-sheet';
                            const canvas = document.createElement('canvas');
                            canvas.width = viewport.width;
                            canvas.height = viewport.height;
                            const ctx = canvas.getContext('2d');
                            await page.render({ canvasContext: ctx, viewport: viewport }).promise;
                            sheet.appendChild(canvas);
                            container.appendChild(sheet);
                            totalPages++;
                        }
                        completedDocuments.set(item.order_id, (completedDocuments.get(item.order_id) || 0) + 1);
                    } catch (err) {
                        console.error('Error rendering order ' + item.order_number, err);
                    }
                }
                expectedDocuments.forEach(function(expected, orderId) {
                    if ((completedDocuments.get(orderId) || 0) === expected) {
                        renderedOrderIds.add(orderId);
                    }
                });
                statusEl.textContent = totalPages + ' Zebra label(s) across ' + labelDocs.length + ' order(s) ready.';
                if (totalPages > 0) {
                    printBtn.disabled = false;
                    setTimeout(() => window.print(), 400);
                }
            }

            renderAllLabels();
        </script>
    </body>
    </html>
    <?php
    exit;
}

function wcfh_get_apc_label_email_data( $order_ids ) {
    $clean_ids = array();
    foreach ( (array) $order_ids as $order_id ) {
        if ( ! preg_match( '/^[0-9]+$/D', (string) $order_id ) || absint( $order_id ) < 1 ) {
            return new WP_Error( 'wcfh_invalid_order_id', 'The selected order list contains an invalid order ID.' );
        }
        $clean_ids[] = absint( $order_id );
    }
    $order_ids = array_values( array_unique( $clean_ids ) );
    if ( empty( $order_ids ) ) {
        return new WP_Error( 'wcfh_no_orders', 'Select at least one order with an active APC consignment.' );
    }

    $labels = array();
    $rows   = array();
    $orders = array();

    foreach ( $order_ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            return new WP_Error( 'wcfh_invalid_order', sprintf( 'Order ID %d could not be loaded.', $order_id ) );
        }

        $waybill = $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' );
        if ( trim( (string) $waybill ) === '' ) {
            return new WP_Error( 'wcfh_missing_consignment', sprintf( 'Order #%s has no active APC consignment.', $order->get_order_number() ) );
        }

        $debug_log   = array();
        $base64_list = wcfh_get_order_pdf_base64_list( $order, $debug_log );
        $base64      = $base64_list ? $base64_list[0] : '';
        $pdf         = $base64 !== '' ? base64_decode( $base64, true ) : false;
        if ( $pdf === false || strpos( $pdf, '%PDF' ) !== 0 ) {
            return new WP_Error( 'wcfh_missing_label', sprintf( 'A valid APC label PDF is not available for order #%s.', $order->get_order_number() ) );
        }

        $box_count = absint( $order->get_meta( '_apc_parcel_count' ) );
        if ( $box_count < 1 ) {
            $box_count = 0;
            foreach ( $order->get_items() as $item ) {
                $box_count += max( 1, (int) $item->get_quantity() );
            }
            $box_count = max( 1, $box_count );
        }

        $customer_name = $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name();
        $postcode      = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
        foreach ( $base64_list as $label_b64 ) {
            $labels[] = array(
                'order_number' => (string) $order->get_order_number(),
                'b64'          => $label_b64,
            );
        }
        $rows[] = array(
            'order_number'  => (string) $order->get_order_number(),
            'customer_name' => (string) $customer_name,
            'postcode'      => (string) $postcode,
            'box_count'     => $box_count,
            'waybill'       => (string) $waybill,
        );
        $orders[] = $order;
    }

    return array(
        'order_ids' => $order_ids,
        'labels'    => $labels,
        'rows'      => $rows,
        'orders'    => $orders,
    );
}

function wcfh_sanitize_email_list( $value ) {
    $emails = array();
    foreach ( preg_split( '/[,;\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
        $email = sanitize_email( $email );
        if ( $email !== '' && is_email( $email ) ) {
            $emails[] = $email;
        }
    }

    return implode( ', ', array_values( array_unique( $emails ) ) );
}

// Cc addresses for despatch emails, excluding anyone already a primary recipient.
function wcfh_get_despatch_cc_emails( $recipients = array() ) {
    $cc     = array_filter( array_map( 'trim', explode( ',', wcfh_sanitize_email_list( get_option( 'wcfh_despatch_cc_emails', '' ) ) ) ), 'strlen' );
    $lower  = array_map( 'strtolower', (array) $recipients );

    return array_values( array_filter( $cc, function( $email ) use ( $lower ) {
        return ! in_array( strtolower( $email ), $lower, true );
    } ) );
}

function wcfh_get_apc_despatch_recipients( $location ) {
    $addresses = array_filter( array_map( 'trim', explode( ',', (string) $location['despatch_email'] ) ), 'strlen' );
    if ( empty( $addresses ) ) {
        return new WP_Error( 'wcfh_missing_despatch_email', sprintf( 'No despatcher email is configured for %s.', $location['name'] ) );
    }

    foreach ( $addresses as $address ) {
        if ( ! is_email( $address ) ) {
            return new WP_Error( 'wcfh_invalid_despatch_email', sprintf( 'Invalid despatcher email address configured for %s: %s.', $location['name'], $address ) );
        }
    }

    return array_values( array_unique( $addresses ) );
}

add_action( 'wp_ajax_wcfh_prepare_apc_label_email', 'wcfh_ajax_prepare_apc_label_email' );
function wcfh_ajax_prepare_apc_label_email() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
    }
    if ( ! check_ajax_referer( 'wcfh_email_apc_labels', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security check failed. Reload the page and try again.' ), 403 );
    }

    $target = isset( $_POST['target_location'] ) ? sanitize_key( wp_unslash( $_POST['target_location'] ) ) : '';
    if ( ! in_array( $target, array( 'loc1', 'loc2' ), true ) ) {
        wp_send_json_error( array( 'message' => 'Select a valid APC despatch destination.' ), 400 );
    }
    $location   = wcfh_get_apc_location_config( $target );
    $is_preview = ! empty( $_POST['preview'] );
    if ( ! $is_preview ) {
        $recipients = wcfh_get_apc_despatch_recipients( $location );
        if ( is_wp_error( $recipients ) ) {
            wp_send_json_error( array( 'message' => $recipients->get_error_message() ), 400 );
        }
    }

    $raw_ids    = isset( $_POST['order_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ids'] ) ) : '';
    $label_data = wcfh_get_apc_label_email_data( explode( ',', $raw_ids ) );
    if ( is_wp_error( $label_data ) ) {
        wp_send_json_error( array( 'message' => $label_data->get_error_message() ), 400 );
    }
    wp_send_json_success( array(
        'location_name' => $location['name'],
        'order_ids'     => $label_data['order_ids'],
        'labels'        => $label_data['labels'],
        'rows'          => $label_data['rows'],
    ) );
}

add_action( 'wp_ajax_wcfh_mark_apc_labels_printed', 'wcfh_ajax_mark_apc_labels_printed' );
function wcfh_ajax_mark_apc_labels_printed() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
    }
    if ( ! check_ajax_referer( 'wcfh_email_apc_labels', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security check failed. Reload the page and try again.' ), 403 );
    }

    $order_ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['order_ids'] ?? '' ) ) ) ) ) ) );
    foreach ( $order_ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) ) {
            $order->update_meta_data( '_apc_label_printed', current_time( 'mysql' ) );
            $order->save();
        }
    }
    wp_send_json_success( array( 'order_ids' => $order_ids ) );
}

add_action( 'wp_ajax_wcfh_email_merged_apc_labels', 'wcfh_ajax_email_merged_apc_labels' );
function wcfh_ajax_email_merged_apc_labels() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
    }
    if ( ! check_ajax_referer( 'wcfh_email_apc_labels', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security check failed. Reload the page and try again.' ), 403 );
    }

    $target = isset( $_POST['target_location'] ) ? sanitize_key( wp_unslash( $_POST['target_location'] ) ) : '';
    if ( ! in_array( $target, array( 'loc1', 'loc2' ), true ) ) {
        wp_send_json_error( array( 'message' => 'Select a valid APC despatch destination.' ), 400 );
    }
    $raw_ids = isset( $_POST['order_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ids'] ) ) : '';
    $result  = wcfh_email_merged_apc_labels( explode( ',', $raw_ids ), $target );
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
    }

    wp_send_json_success( $result );
}

function wcfh_get_posted_special_comments() {
    return isset( $_POST['wcfh_special_comments'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['wcfh_special_comments'] ) ) ) : '';
}

// Shared HTML covering email for despatchers; $details_html is pre-escaped markup shown after the greeting.
// Summary table for covering emails. Each row: order_number, customer_name, postcode, boxes (optional), waybill (optional), items (optional HTML-safe text).
function wcfh_build_order_summary_html( $rows ) {
    $cell  = 'border:1px solid #ccc;padding:6px;vertical-align:top;';
    $html  = '<p><strong>Summary of orders (' . count( $rows ) . '):</strong></p>';
    $html .= '<table style="border-collapse:collapse;margin:8px 0 14px;font-size:13px"><thead><tr style="background:#e3f4e8">';
    foreach ( array( 'Order No.', 'Customer', 'Postcode', 'Items', 'Boxes', 'APC Waybill' ) as $head ) {
        $html .= '<th style="' . $cell . 'text-align:left">' . esc_html( $head ) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    $total_boxes = 0;
    foreach ( $rows as $i => $row ) {
        $total_boxes += (int) ( $row['boxes'] ?? 0 );
        $html .= '<tr' . ( $i % 2 ? ' style="background:#f3faf5"' : '' ) . '>';
        $html .= '<td style="' . $cell . '">' . esc_html( $row['order_number'] ) . '</td>';
        $html .= '<td style="' . $cell . '">' . esc_html( $row['customer_name'] ) . '</td>';
        $html .= '<td style="' . $cell . '">' . esc_html( $row['postcode'] ) . '</td>';
        $html .= '<td style="' . $cell . '">' . nl2br( esc_html( $row['items'] ?? '' ) ) . '</td>';
        $html .= '<td style="' . $cell . '">' . ( isset( $row['boxes'] ) ? esc_html( $row['boxes'] ) : '' ) . '</td>';
        $html .= '<td style="' . $cell . '">' . esc_html( $row['waybill'] ?? '' ) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</tbody></table>';
    if ( $total_boxes > 0 ) {
        $html .= '<p>Total boxes: <strong>' . $total_boxes . '</strong></p>';
    }

    return $html;
}

function wcfh_order_items_summary( $order ) {
    $lines = array();
    // Partial shipments: use the items that were booked, falling back to the saved tick/qty selection.
    $picked = json_decode( (string) $order->get_meta( '_wcfh_booked_items' ), true );
    if ( ! is_array( $picked ) || empty( $picked ) ) {
        $draft  = json_decode( (string) $order->get_meta( '_wcfh_ship_draft' ), true );
        $picked = is_array( $draft ) && ! empty( $draft['items'] ) ? $draft['items'] : array();
    }
    foreach ( $order->get_items() as $item_id => $item ) {
        $product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
        $sku     = $product && $product->get_sku() ? $product->get_sku() : 'NO-SKU';
        $qty     = (int) $item->get_quantity();
        if ( isset( $picked[ $item_id ] ) && is_array( $picked[ $item_id ] ) ) {
            if ( empty( $picked[ $item_id ]['include'] ) ) {
                continue;
            }
            $qty = min( $qty, max( 1, (int) ( $picked[ $item_id ]['qty'] ?? $qty ) ) );
        }
        $lines[] = sprintf( '%d x %s', $qty, $sku );
    }
    return implode( "\n", $lines );
}

function wcfh_build_despatch_email_html( $what, $details_html = '' ) {
    $admin    = trim( (string) get_option( 'wcfh_fulfillment_admin_name', '' ) );
    $comments = wcfh_get_posted_special_comments();
    $html     = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#222;max-width:640px">';
    $html    .= '<p>Dear Despatch,</p>';
    $html    .= '<p>Please find attached ' . esc_html( $what ) . ' for today\'s orders.</p>';
    if ( $comments !== '' ) {
        $html .= '<div style="background:#fff6d6;border-left:4px solid #e0a800;padding:10px 14px;margin:14px 0"><strong>Special comments:</strong><br>' . nl2br( esc_html( $comments ) ) . '</div>';
    }
    $html .= $details_html;
    $html .= '<p>If you have any queries please contact me.</p>';
    $html .= '<p>Best regards,' . ( $admin !== '' ? '<br><strong>' . esc_html( $admin ) . '</strong>' : '' ) . '<br>Tel: 01256 636 509</p></div>';

    return $html;
}

function wcfh_email_merged_apc_labels( $order_ids, $target_location_key ) {
    if ( ! in_array( $target_location_key, array( 'loc1', 'loc2' ), true ) ) {
        return new WP_Error( 'wcfh_invalid_despatch_target', 'Select a valid APC despatch destination.' );
    }

    $location   = wcfh_get_apc_location_config( $target_location_key );
    $recipients = wcfh_get_apc_despatch_recipients( $location );
    if ( is_wp_error( $recipients ) ) {
        return $recipients;
    }

    $label_data = wcfh_get_apc_label_email_data( $order_ids );
    if ( is_wp_error( $label_data ) ) {
        return $label_data;
    }

    if ( ! isset( $_FILES['merged_pdf'] ) || ! is_array( $_FILES['merged_pdf'] ) || ! isset( $_FILES['merged_pdf']['error'], $_FILES['merged_pdf']['tmp_name'] ) || $_FILES['merged_pdf']['error'] !== UPLOAD_ERR_OK ) {
        return new WP_Error( 'wcfh_missing_merged_pdf', 'The merged APC label PDF could not be uploaded.' );
    }
    $uploaded_file = $_FILES['merged_pdf']['tmp_name'];
    if ( ! is_uploaded_file( $uploaded_file ) ) {
        return new WP_Error( 'wcfh_invalid_merged_pdf_upload', 'The merged APC label PDF upload is invalid.' );
    }
    $pdf_binary = file_get_contents( $uploaded_file );
    if ( $pdf_binary === false || strpos( $pdf_binary, '%PDF' ) !== 0 ) {
        return new WP_Error( 'wcfh_invalid_merged_pdf', 'The merged APC label file is not a valid PDF.' );
    }

    $filename = sprintf(
        'APC-Labels-%s-%s.pdf',
        sanitize_file_name( $location['name'] ),
        current_time( 'Y-m-d-Hi' )
    );
    $temp_dir = trailingslashit( get_temp_dir() ) . 'wcfh-apc-' . wp_generate_uuid4();
    if ( ! mkdir( $temp_dir, 0700 ) ) {
        return new WP_Error( 'wcfh_temp_dir_failed', 'Could not create a temporary directory for the merged APC labels.' );
    }
    $temp_path = trailingslashit( $temp_dir ) . $filename;
    if ( file_put_contents( $temp_path, $pdf_binary, LOCK_EX ) !== strlen( $pdf_binary ) ) {
        $cleanup_ok = true;
        if ( is_file( $temp_path ) && ! unlink( $temp_path ) ) {
            $cleanup_ok = false;
        }
        if ( is_dir( $temp_dir ) && ! rmdir( $temp_dir ) ) {
            $cleanup_ok = false;
        }
        $message = 'Could not prepare the merged APC label PDF for email.';
        if ( ! $cleanup_ok ) {
            $message .= ' Temporary file cleanup was incomplete.';
        }
        return new WP_Error( 'wcfh_temp_pdf_failed', $message );
    }

    $box_total    = 0;
    $summary_rows = array();
    foreach ( $label_data['rows'] as $idx => $row ) {
        $box_total     += $row['box_count'];
        $summary_rows[] = array(
            'order_number'  => $row['order_number'],
            'customer_name' => $row['customer_name'],
            'postcode'      => $row['postcode'],
            'boxes'         => $row['box_count'],
            'waybill'       => $row['waybill'],
            'items'         => isset( $label_data['orders'][ $idx ] ) ? wcfh_order_items_summary( $label_data['orders'][ $idx ] ) : '',
        );
    }
    $body = wcfh_build_despatch_email_html( 'APC labels', wcfh_build_order_summary_html( $summary_rows ) );
    $subject      = sprintf( 'APC labels for %s (%d orders)', $location['name'], count( $label_data['rows'] ) );
    $headers      = array( 'Content-Type: text/html; charset=UTF-8' );
    $cc_emails    = wcfh_get_despatch_cc_emails( $recipients );
    foreach ( $cc_emails as $cc_email ) {
        $headers[] = 'Cc: ' . $cc_email;
    }
    $sent         = wp_mail( $recipients, $subject, $body, $headers, array( $temp_path ) );
    $deleted      = ! file_exists( $temp_path ) || unlink( $temp_path );
    $dir_removed  = ! is_dir( $temp_dir ) || rmdir( $temp_dir );

    if ( ! $sent ) {
        return new WP_Error( 'wcfh_label_email_failed', sprintf( 'WordPress could not email the merged labels to %s. Check the WordPress mail configuration.', implode( ', ', $recipients ) ) );
    }

    $metadata_failures = array();
    foreach ( $label_data['orders'] as $order ) {
        $order->update_meta_data( '_apc_labels_emailed_to', $location['key'] );
        wcfh_advance_fulfillment_status( $order, 'despatch' );
        $order->add_order_note( sprintf( 'Merged APC label PDF emailed to %s (%s)%s.', $location['name'], implode( ', ', $recipients ), ! empty( $cc_emails ) ? ', cc ' . implode( ', ', $cc_emails ) : '' ) );
        if ( ! $order->save() ) {
            $metadata_failures[] = '#' . $order->get_order_number();
        }
    }

    $message = sprintf(
        'Success! APC labels for %d order(s) (%d box(es)) emailed to %s (%s)%s.',
        count( $label_data['rows'] ),
        $box_total,
        $location['name'],
        implode( ', ', $recipients ),
        ! empty( $cc_emails ) ? ', copied to ' . implode( ', ', $cc_emails ) : ''
    );
    if ( ! empty( $metadata_failures ) ) {
        $message .= ' Email was sent, but tracking metadata could not be saved for: ' . implode( ', ', $metadata_failures ) . '.';
    }
    if ( ! $deleted || ! $dir_removed ) {
        $message .= ' Warning: temporary PDF cleanup was incomplete.';
    }

    return array(
        'message'      => $message,
        'order_ids'    => $label_data['order_ids'],
        'target'       => $location['key'],
        'target_name'  => $location['name'],
        'label_count'  => $box_total,
    );
}

function wcfh_get_dn_branding() {
    return array(
        'logo_url' => trim( (string) get_option( 'wcfh_dn_logo_url', '' ) ),
        'name'     => (string) get_option( 'wcfh_dn_company_name', 'The Henley Fan Company Ltd' ),
        'address'  => (string) get_option( 'wcfh_dn_company_address', "Unit 1, 22 Harrison Close\nTwyford, Berkshire, RG10 0LL" ),
        'phone'    => (string) get_option( 'wcfh_dn_company_phone', '01256 636 509' ),
        'web'      => (string) get_option( 'wcfh_dn_company_web', 'www.henleyfan.com' ),
    );
}

// Returns array( jpeg_bytes, width, height ) or null when the logo is unset/unusable.
function wcfh_dn_load_logo_jpeg( $logo_url ) {
    if ( $logo_url === '' ) {
        return null;
    }
    $bytes   = '';
    $uploads = wp_get_upload_dir();
    if ( ! empty( $uploads['baseurl'] ) && strpos( $logo_url, $uploads['baseurl'] ) === 0 ) {
        $file = wp_normalize_path( $uploads['basedir'] . substr( $logo_url, strlen( $uploads['baseurl'] ) ) );
        if ( strpos( $file, '..' ) === false && is_readable( $file ) ) {
            $bytes = (string) file_get_contents( $file );
        }
    }
    if ( $bytes === '' ) {
        $response = wp_remote_get( esc_url_raw( $logo_url ), array( 'timeout' => 15 ) );
        if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
            $bytes = (string) wp_remote_retrieve_body( $response );
        }
    }
    if ( $bytes === '' ) {
        return null;
    }
    $info = @getimagesizefromstring( $bytes );
    if ( ! $info ) {
        return null;
    }
    // Plain RGB/greyscale JPEGs can be embedded as-is.
    if ( $info[2] === IMAGETYPE_JPEG && in_array( isset( $info['channels'] ) ? $info['channels'] : 3, array( 3 ), true ) ) {
        return array( $bytes, (int) $info[0], (int) $info[1] );
    }
    if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
        return null;
    }
    $source = @imagecreatefromstring( $bytes );
    if ( ! $source ) {
        return null;
    }
    $width  = imagesx( $source );
    $height = imagesy( $source );
    $canvas = imagecreatetruecolor( $width, $height );
    imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 255, 255, 255 ) );
    imagecopy( $canvas, $source, 0, 0, 0, 0, $width, $height );
    ob_start();
    imagejpeg( $canvas, null, 90 );
    $jpeg = (string) ob_get_clean();
    imagedestroy( $source );
    imagedestroy( $canvas );

    return $jpeg !== '' ? array( $jpeg, $width, $height ) : null;
}

// Approximate Helvetica text width in points for right/centre alignment.
function wcfh_pdf_text_width( $text, $size, $bold = false ) {
    static $widths = array(
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    );
    $total = 0;
    foreach ( str_split( (string) $text ) as $char ) {
        $code   = ord( $char );
        $total += ( $code >= 32 && $code <= 126 ) ? $widths[ $code - 32 ] : 556;
    }

    return $total * $size / 1000 * ( $bold ? 1.06 : 1 );
}

function wcfh_pdf_ellipse( $cx, $cy, $rx, $ry ) {
    $k = 0.5523;
    return sprintf(
        "%.2f %.2f m %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f %.2f %.2f %.2f %.2f c %.2f %.2f %.2f %.2f %.2f %.2f c h\n",
        $cx + $rx, $cy,
        $cx + $rx, $cy + $k * $ry, $cx + $k * $rx, $cy + $ry, $cx, $cy + $ry,
        $cx - $k * $rx, $cy + $ry, $cx - $rx, $cy + $k * $ry, $cx - $rx, $cy,
        $cx - $rx, $cy - $k * $ry, $cx - $k * $rx, $cy - $ry, $cx, $cy - $ry,
        $cx + $k * $rx, $cy - $ry, $cx + $rx, $cy - $k * $ry, $cx + $rx, $cy
    );
}

function wcfh_build_delivery_notes_pdf( $delivery_notes ) {
    $green   = '0.051 0.290 0.165';
    $mint    = '0.933 0.957 0.941';
    $sage    = '0.690 0.780 0.720';
    $gold    = '0.800 0.620 0.130';
    $brand   = wcfh_get_dn_branding();
    $logo    = wcfh_dn_load_logo_jpeg( $brand['logo_url'] );
    $address_lines = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $brand['address'] ) ), 'strlen' ) );
    $footer_text   = implode( ' • ', array_filter( array( $brand['name'], implode( ', ', $address_lines ), $brand['web'] ) ) );

    $pages   = array();
    $content = '';
    $y       = 0;

    $encode = function( $value ) {
        $value = (string) $value;
        if ( function_exists( 'iconv' ) ) {
            $converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value );
            if ( $converted !== false ) {
                $value = $converted;
            }
        }

        return preg_replace( '/[^\x20-\x7E\x80-\xFF]/', '', $value );
    };
    // $align: 'l' (x is left), 'r' (x is right edge), 'c' (x is centre).
    $text = function( $value, $x, $baseline, $size = 10, $bold = false, $color = '0 0 0', $align = 'l' ) use ( &$content, $encode ) {
        $value = $encode( $value );
        $width = wcfh_pdf_text_width( $value, $size, $bold );
        if ( $align === 'r' ) {
            $x -= $width;
        } elseif ( $align === 'c' ) {
            $x -= $width / 2;
        }
        $escaped = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $value );
        $content .= sprintf( "q %s rg BT /%s %.1f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET Q\n", $color, $bold ? 'F2' : 'F1', $size, $x, $baseline, $escaped );
    };
    $rect = function( $x, $bottom, $w, $h, $fill = null, $stroke = null, $line_width = 0.7 ) use ( &$content ) {
        $ops = '';
        if ( $fill !== null ) {
            $ops .= $fill . ' rg ';
        }
        if ( $stroke !== null ) {
            $ops .= $stroke . ' RG ' . $line_width . ' w ';
        }
        $paint = $fill !== null && $stroke !== null ? 'B' : ( $fill !== null ? 'f' : 'S' );
        $content .= sprintf( "q %s%.2f %.2f %.2f %.2f re %s Q\n", $ops, $x, $bottom, $w, $h, $paint );
    };
    $rule = function( $x1, $y1, $x2, $y2, $stroke, $line_width = 0.7 ) use ( &$content ) {
        $content .= sprintf( "q %s RG %s w %.2f %.2f m %.2f %.2f l S Q\n", $stroke, $line_width, $x1, $y1, $x2, $y2 );
    };
    $wrap = function( $value, $chars ) {
        $value = trim( preg_replace( '/\s+/', ' ', (string) $value ) );

        return $value === '' ? array() : explode( "\n", wordwrap( $value, $chars, "\n", true ) );
    };

    $draw_emblem = function( $cx, $cy ) use ( &$content, $green, $gold ) {
        $content .= "q\n" . $green . " rg " . wcfh_pdf_ellipse( $cx, $cy, 30, 30 ) . "f\n";
        $content .= $gold . ' RG 2 w ' . wcfh_pdf_ellipse( $cx, $cy, 26, 26 ) . "S\n";
        $content .= $gold . " rg\n";
        foreach ( array( 0, 90, 180, 270 ) as $angle ) {
            $rad      = deg2rad( $angle + 20 );
            $content .= sprintf( "q %.4f %.4f %.4f %.4f %.2f %.2f cm\n", cos( $rad ), sin( $rad ), -sin( $rad ), cos( $rad ), $cx, $cy );
            $content .= wcfh_pdf_ellipse( 12, 0, 11, 4.5 ) . "f\nQ\n";
        }
        $content .= '1 1 1 rg ' . wcfh_pdf_ellipse( $cx, $cy, 3.5, 3.5 ) . "f\nQ\n";
    };

    $draw_header = function( $continued, $note ) use ( &$content, &$y, $text, $rule, $draw_emblem, $green, $brand, $address_lines, $logo ) {
        if ( $logo ) {
            $scale = min( 60 / $logo[1], 60 / $logo[2] );
            $w     = $logo[1] * $scale;
            $h     = $logo[2] * $scale;
            $content .= sprintf( "q %.2f 0 0 %.2f %.2f %.2f cm /Im1 Do Q\n", $w, $h, 40 + ( 60 - $w ) / 2, 740 + ( 60 - $h ) / 2 );
        } else {
            $draw_emblem( 70, 770 );
        }
        $text( $brand['name'], 112, 790, 12, true, $green );
        $line_y = 777;
        foreach ( $address_lines as $address_line ) {
            $text( $address_line, 112, $line_y, 9 );
            $line_y -= 11;
        }
        if ( $brand['phone'] !== '' ) {
            $text( 'Office: ' . $brand['phone'], 112, $line_y, 9 );
            $line_y -= 11;
        }
        if ( $brand['web'] !== '' ) {
            $text( 'Web: ' . $brand['web'], 112, $line_y, 9 );
        }
        $text( 'DELIVERY NOTE / PICKING SLIP' . ( $continued ? ' (cont.)' : '' ), 555, 792, 13, true, $green, 'r' );
        $text( 'Order No ' . $note['order_number'], 555, 768, 20, true, $green, 'r' );
        $text( 'Date: ' . $note['date'], 555, 750, 10, false, '0 0 0', 'r' );
        $rule( 40, 730, 555, 730, $green, 1.5 );
        $y = 716;
    };

    $draw_footer = function() use ( $text, $footer_text ) {
        $text( $footer_text, 297.5, 40, 7.5, false, '0.35 0.35 0.35', 'c' );
    };

    $table_header = function() use ( &$y, $rect, $text, $green ) {
        $rect( 40, $y - 20, 515, 20, $green );
        $text( 'Picked [ ]', 70, $y - 14, 9, true, '1 1 1', 'c' );
        $text( 'Qty', 125, $y - 14, 9, true, '1 1 1', 'c' );
        $text( 'SKU', 156, $y - 14, 9, true, '1 1 1' );
        $text( 'Product Description', 286, $y - 14, 9, true, '1 1 1' );
        $y -= 20;
    };

    $new_page = function( $order_number, $order_date ) use ( &$pages, &$content, &$y, $draw_header, $draw_footer, $table_header ) {
        $draw_footer();
        $pages[] = $content;
        $content = '';
        $draw_header( true, array( 'order_number' => $order_number, 'date' => $order_date ) );
        $table_header();
    };

    foreach ( (array) $delivery_notes as $note ) {
        $order_number = (string) $note['order_number'];
        $dash         = function( $value ) {
            return (string) $value !== '' ? (string) $value : '—';
        };
        $draw_header( false, $note );

        // Info cards
        $left_lines = array();
        foreach ( (array) $note['address'] as $address_line ) {
            foreach ( $wrap( $address_line, 46 ) as $wrapped ) {
                $left_lines[] = $wrapped;
            }
        }
        if ( $note['phone'] !== '' ) {
            $left_lines[] = 'Phone: ' . $note['phone'];
        }
        $right_lines = array(
            array( 'Date:', $note['date'] ),
            array( 'Order No:', $order_number ),
            array( 'CFPO:', $dash( $note['po'] ) ),
            array( 'Xero Inv:', $dash( $note['xero'] ) ),
            array( 'APC Cons No:', $dash( $note['consignment'] ) ),
        );
        $card_height = 30 + max( count( $left_lines ), count( $right_lines ) ) * 13;
        $card_top    = $y;
        $rect( 40, $card_top - $card_height, 250, $card_height, $mint, $sage );
        $rect( 305, $card_top - $card_height, 250, $card_height, $mint, $sage );
        $text( 'DELIVER TO', 50, $card_top - 16, 10, true, $green );
        $text( 'ORDER INFORMATION', 315, $card_top - 16, 10, true, $green );
        $line_y = $card_top - 32;
        foreach ( $left_lines as $index => $left_line ) {
            $text( $left_line, 50, $line_y, 9.5, $index === 0 );
            $line_y -= 13;
        }
        $line_y = $card_top - 32;
        foreach ( $right_lines as $pair ) {
            $text( $pair[0], 315, $line_y, 9.5, true );
            $text( $pair[1], 415, $line_y, 9.5 );
            $line_y -= 13;
        }
        $y = $card_top - $card_height - 12;

        // Delivery instructions
        $instruction_lines = $wrap( $note['instructions'], 95 );
        $banner_height     = 24 + max( 1, count( $instruction_lines ) ) * 12;
        $rect( 40, $y - $banner_height, 515, $banner_height, $mint, $sage );
        $text( 'DELIVERY INSTRUCTIONS:', 50, $y - 16, 10, true, $green );
        $line_y = $y - 30;
        foreach ( $instruction_lines as $instruction_line ) {
            $text( $instruction_line, 50, $line_y, 9.5 );
            $line_y -= 12;
        }
        $y -= $banner_height + 14;

        // Picking table
        $table_header();
        foreach ( $note['items'] as $item ) {
            $description_lines = $wrap( $item['description'], 52 );
            $sku_lines         = $wrap( $item['sku'], 20 );
            $item_note_lines   = ! empty( $item['note'] ) ? $wrap( 'NOTE: ' . $item['note'], 52 ) : array();
            $row_lines         = max( 1, count( $description_lines ) + count( $item_note_lines ), count( $sku_lines ) );
            $row_height        = max( 24, $row_lines * 12 + 10 );
            if ( $y - $row_height < 130 ) {
                $new_page( $order_number, $note['date'] );
            }
            $rect( 40, $y - $row_height, 515, $row_height, null, $sage );
            foreach ( array( 100, 150, 280 ) as $divider ) {
                $rule( $divider, $y, $divider, $y - $row_height, $sage );
            }
            $struck = ! empty( $item['struck'] );
            $ink    = $struck ? '0.5 0.5 0.5' : '0 0 0';
            if ( ! $struck ) {
                $rect( 65, $y - $row_height / 2 - 5, 10, 10, null, '0 0 0', 0.8 );
            }
            $text( (string) $item['quantity'], 125, $y - $row_height / 2 - 3, 10, true, $ink, 'c' );
            foreach ( $sku_lines as $index => $sku_line ) {
                $text( $sku_line, 156, $y - 15 - $index * 12, 9, false, $ink );
                if ( $struck ) {
                    $rule( 156, $y - 12 - $index * 12, 156 + wcfh_pdf_text_width( $sku_line, 9, false ), $y - 12 - $index * 12, $ink, 0.8 );
                }
            }
            foreach ( $description_lines as $index => $description_line ) {
                $text( $description_line, 286, $y - 15 - $index * 12, 9, false, $ink );
                if ( $struck ) {
                    $rule( 286, $y - 12 - $index * 12, 286 + wcfh_pdf_text_width( $description_line, 9, false ), $y - 12 - $index * 12, $ink, 0.8 );
                }
            }
            foreach ( $item_note_lines as $index => $item_note_line ) {
                $text( $item_note_line, 286, $y - 15 - ( count( $description_lines ) + $index ) * 12, 9, true, '0.45 0.30 0' );
            }
            if ( $struck ) {
                $text( 'NOT DELIVERED', 100 + 2, $y - $row_height + 4, 5.5, true, $ink );
            }
            $y -= $row_height;
        }

        if ( $note['partial'] ) {
            if ( $y - 40 < 130 ) {
                $new_page( $order_number, $note['date'] );
            }
            $y -= 14;
            $rect( 40, $y - 26, 515, 26, '1 0.965 0.85', $gold, 1.5 );
            $text( 'PARTIAL SHIPMENT ONLY - Other items have already been sent or are on back order', 297.5, $y - 17, 10, true, '0.45 0.30 0', 'c' );
            $y -= 26;
        }

        // Sign-off box
        $rect( 40, 62, 515, 54, $mint, $sage );
        $text( 'Warehouse sign-off: ______________________', 50, 98, 9.5 );
        $text( 'Date: ______________', 390, 98, 9.5 );
        $text( 'Checked by: _____________________________', 50, 76, 9.5 );
        $text( 'Time: ______________', 390, 76, 9.5 );
        $draw_footer();
        $pages[] = $content;
        $content = '';
    }

    if ( empty( $pages ) ) {
        return new WP_Error( 'wcfh_empty_delivery_notes', 'No delivery notes were available to generate.' );
    }

    $objects          = array();
    $page_ids         = array();
    $page_count       = count( $pages );
    $font_regular_id  = 3 + ( 2 * $page_count );
    $font_bold_id     = $font_regular_id + 1;
    $image_id         = $font_bold_id + 1;
    $xobject_resource = $logo ? ' /XObject << /Im1 ' . $image_id . ' 0 R >>' : '';
    foreach ( $pages as $index => $page_content ) {
        $page_id   = 3 + ( 2 * $index );
        $stream_id = $page_id + 1;
        $page_ids[] = $page_id . ' 0 R';
        $objects[ $page_id ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 ' . $font_regular_id . ' 0 R /F2 ' . $font_bold_id . ' 0 R >>' . $xobject_resource . ' >> /Contents ' . $stream_id . ' 0 R >>';
        $objects[ $stream_id ] = '<< /Length ' . strlen( $page_content ) . " >>\nstream\n" . $page_content . "endstream";
    }
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [ ' . implode( ' ', $page_ids ) . ' ] /Count ' . $page_count . ' >>';
    $objects[ $font_regular_id ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[ $font_bold_id ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    if ( $logo ) {
        $objects[ $image_id ] = '<< /Type /XObject /Subtype /Image /Width ' . $logo[1] . ' /Height ' . $logo[2] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $logo[0] ) . " >>\nstream\n" . $logo[0] . "\nendstream";
    }
    ksort( $objects );

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = array( 0 );
    foreach ( $objects as $object_id => $object ) {
        $offsets[ $object_id ] = strlen( $pdf );
        $pdf .= $object_id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xref_offset = strlen( $pdf );
    $object_total = max( array_keys( $objects ) ) + 1;
    $pdf .= "xref\n0 " . $object_total . "\n0000000000 65535 f \n";
    for ( $object_id = 1; $object_id < $object_total; $object_id++ ) {
        $pdf .= sprintf( "%010d 00000 n \n", isset( $offsets[ $object_id ] ) ? $offsets[ $object_id ] : 0 );
    }
    $pdf .= "trailer\n<< /Size " . $object_total . " /Root 1 0 R >>\nstartxref\n" . $xref_offset . "\n%%EOF";

    return $pdf;
}

// Treats a placeholder such as "County (optional)" as a missing county.
function wcfh_clean_county( $value ) {
    $value = trim( (string) $value );
    return preg_match( '/^county(\s*\(optional\))?$/i', $value ) ? '' : $value;
}

function wcfh_prepare_delivery_notes( $order_ids, $posted_items, $posted_instructions, $posted_po, $posted_xero, $target, $send_email, $posted_customer_notes = array(), $auto_complete = false ) {
    if ( ! in_array( $target, array( 'loc1', 'loc2' ), true ) ) {
        return new WP_Error( 'wcfh_invalid_delivery_note_target', 'Select a valid APC despatch destination.' );
    }
    $location = wcfh_get_apc_location_config( $target );
    $recipients = $send_email ? wcfh_get_apc_despatch_recipients( $location ) : array();
    if ( is_wp_error( $recipients ) ) {
        return $recipients;
    }

    $notes = array();
    $orders = array();
    $partial_flags = array();
    foreach ( array_values( array_unique( array_filter( array_map( 'absint', (array) $order_ids ) ) ) ) as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            return new WP_Error( 'wcfh_invalid_delivery_note_order', sprintf( 'Order ID %d could not be loaded.', $order_id ) );
        }

        $item_selection = isset( $posted_items[ $order_id ] ) && is_array( $posted_items[ $order_id ] ) ? $posted_items[ $order_id ] : array();
        $items = array();
        $not_sent = array();
        $partial = false;
        foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
            $ordered_qty = max( 1, (int) $item->get_quantity() );
            $selection = isset( $item_selection[ $item_id ] ) && is_array( $item_selection[ $item_id ] ) ? $item_selection[ $item_id ] : null;
            $include = $selection === null || ! empty( $selection['include'] );
            $quantity = $selection !== null && isset( $selection['qty'] ) ? absint( $selection['qty'] ) : $ordered_qty;
            $quantity = min( $ordered_qty, max( 1, $quantity ) );
            if ( ! $include || $quantity < $ordered_qty ) {
                $partial = true;
            }
            $product = $item->get_product();
            $sku = $product && $product->get_sku() ? (string) $product->get_sku() : 'NO-SKU';
            $item_note = (string) $item->get_meta( '_wcfh_dn_item_note' );
            if ( isset( $_POST['dn_item_note'][ $order_id ][ $item_id ] ) ) {
                $posted_note = trim( sanitize_textarea_field( wp_unslash( $_POST['dn_item_note'][ $order_id ][ $item_id ] ) ) );
                if ( $posted_note !== $item_note ) {
                    $item_note = $posted_note;
                    $item->update_meta_data( '_wcfh_dn_item_note', $item_note );
                    $item->save();
                }
            }
            // Lines (or part-quantities) not going out stay on the note, struck through.
            if ( $include ) {
                $items[] = array(
                    'quantity'    => $quantity,
                    'sku'          => $sku,
                    'description' => (string) $item->get_name(),
                    'note'         => $item_note,
                    'struck'       => false,
                );
            }
            $not_sent_qty = $include ? $ordered_qty - $quantity : $ordered_qty;
            if ( $not_sent_qty > 0 ) {
                $not_sent[] = array(
                    'quantity'    => $not_sent_qty,
                    'sku'          => $sku,
                    'description' => (string) $item->get_name(),
                    'struck'       => true,
                );
            }
        }
        if ( empty( $items ) ) {
            return new WP_Error( 'wcfh_empty_delivery_note_order', sprintf( 'Order #%s has no items selected for despatch. Tick at least one item.', $order->get_order_number() ) );
        }
        $items = array_merge( $items, $not_sent );
        $customer_note = isset( $posted_customer_notes[ $order_id ] )
            ? trim( sanitize_textarea_field( wp_unslash( $posted_customer_notes[ $order_id ] ) ) )
            : (string) $order->get_meta( '_wcfh_dn_customer_note' );
        if ( isset( $posted_customer_notes[ $order_id ] ) && $customer_note !== (string) $order->get_meta( '_wcfh_dn_customer_note' ) ) {
            $order->update_meta_data( '_wcfh_dn_customer_note', $customer_note );
            $order->save();
        }

        $get_address_value = function( $method ) use ( $order ) {
            $shipping = 'get_shipping_' . $method;
            $billing = 'get_billing_' . $method;
            $value = method_exists( $order, $shipping ) ? $order->$shipping() : '';
            return $value !== '' ? (string) $value : ( method_exists( $order, $billing ) ? (string) $order->$billing() : '' );
        };
        $country_code = $get_address_value( 'country' );
        $country = $country_code;
        $is_uk = in_array( strtoupper( $country_code ), array( 'GB', 'UK' ), true );
        if ( $country_code !== '' && function_exists( 'WC' ) && WC()->countries && isset( WC()->countries->countries[ $country_code ] ) ) {
            $country = WC()->countries->countries[ $country_code ];
        }
        $address = array_filter( array(
            $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name(),
            $get_address_value( 'company' ),
            $get_address_value( 'address_1' ),
            $get_address_value( 'address_2' ),
            trim( $get_address_value( 'city' ) . ( wcfh_clean_county( $get_address_value( 'state' ) ) !== '' ? ', ' . wcfh_clean_county( $get_address_value( 'state' ) ) : '' ) ),
            trim( $get_address_value( 'postcode' ) . ( $country !== '' && ! $is_uk ? ', ' . $country : '' ) ),
        ) );
        $phone = method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';
        if ( $phone === '' ) {
            $phone = (string) $order->get_meta( '_shipping_phone' );
        }
        if ( $phone === '' ) {
            $phone = (string) $order->get_billing_phone();
        }
        $date = $order->get_date_created();
        $po = wcfh_format_casafan_po( isset( $posted_po[ $order_id ] ) ? $posted_po[ $order_id ] : $order->get_meta( '_casafan_po_number' ) );
        $xero = isset( $posted_xero[ $order_id ] ) ? sanitize_text_field( wp_unslash( $posted_xero[ $order_id ] ) ) : wcfh_get_order_invoice_number( $order );
        if ( isset( $posted_instructions[ $order_id ] ) ) {
            $instructions = sanitize_textarea_field( wp_unslash( $posted_instructions[ $order_id ] ) );
        } else {
            $instructions = (string) $order->get_meta( '_apc_delivery_instructions' );
            if ( $instructions === '' ) {
                $instructions = wcfh_build_delivery_instructions( $order );
            }
        }
        $notes[] = array(
            'order_number' => (string) $order->get_order_number(),
            'customer_name' => (string) ( $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name() ),
            'postcode'     => $get_address_value( 'postcode' ),
            'date'         => $date ? $date->date( 'd M Y' ) : current_time( 'd M Y' ),
            'po'           => $po,
            'xero'         => $xero,
            'consignment'  => (string) ( $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' ) ),
            'address'      => $address,
            'phone'        => $phone,
            'instructions' => $instructions,
            'customer_note' => $customer_note,
            'items'        => $items,
            'partial'      => $partial,
        );
        $orders[] = $order;
        $partial_flags[ $order_id ] = $partial;
    }
    if ( empty( $notes ) ) {
        return new WP_Error( 'wcfh_no_delivery_note_orders', 'Select at least one order for delivery notes.' );
    }

    $pdf = wcfh_build_delivery_notes_pdf( $notes );
    if ( is_wp_error( $pdf ) ) {
        return $pdf;
    }
    if ( ! $send_email ) {
        return array( 'pdf' => $pdf );
    }

    $temp_dir = trailingslashit( get_temp_dir() ) . 'wcfh-dn-' . wp_generate_uuid4();
    if ( ! wp_mkdir_p( $temp_dir ) ) {
        return new WP_Error( 'wcfh_dn_temp_dir_failed', 'Could not create temporary storage for the delivery note PDF.' );
    }
    $temp_pdf = trailingslashit( $temp_dir ) . 'Henley-Fan-Delivery-Notes.pdf';
    if ( file_put_contents( $temp_pdf, $pdf, LOCK_EX ) !== strlen( $pdf ) ) {
        $cleanup_ok = wcfh_remove_temporary_path( $temp_dir );
        $message = 'Could not prepare the delivery note PDF for email.';
        if ( ! $cleanup_ok ) {
            $message .= ' Temporary file cleanup was incomplete.';
        }
        return new WP_Error( 'wcfh_dn_temp_pdf_failed', $message );
    }
    $dn_headers = array( 'Content-Type: text/html; charset=UTF-8' );
    $cc_emails  = wcfh_get_despatch_cc_emails( $recipients );
    foreach ( $cc_emails as $cc_email ) {
        $dn_headers[] = 'Cc: ' . $cc_email;
    }
    $sent = wp_mail(
        $recipients,
        sprintf( 'Delivery notes / picking slips for %s (%d orders)', $location['name'], count( $notes ) ),
        wcfh_build_despatch_email_html( 'despatch notes', wcfh_build_order_summary_html( array_map( function( $n ) {
            $lines = array();
            foreach ( $n['items'] as $it ) {
                if ( empty( $it['struck'] ) ) {
                    $lines[] = sprintf( '%d x %s', (int) $it['quantity'], $it['sku'] );
                }
            }
            return array(
                'order_number'  => $n['order_number'],
                'customer_name' => $n['customer_name'],
                'postcode'      => $n['postcode'],
                'waybill'       => $n['consignment'],
                'items'         => implode( "\n", $lines ),
            );
        }, $notes ) ) ),
        $dn_headers,
        array( $temp_pdf )
    );
    $deleted = ! file_exists( $temp_pdf ) || unlink( $temp_pdf );
    $dir_removed = ! is_dir( $temp_dir ) || rmdir( $temp_dir );
    if ( ! $sent ) {
        $message = sprintf( 'WordPress could not email the delivery note PDF to %s. Check the WordPress mail configuration.', implode( ', ', $recipients ) );
        if ( ! $deleted || ! $dir_removed ) {
            $message .= ' Temporary file cleanup was incomplete.';
        }
        return new WP_Error( 'wcfh_dn_email_failed', $message );
    }

    $metadata_failures = array();
    $completed_orders  = array();
    $kept_open_orders  = array();
    foreach ( $orders as $order ) {
        $order->update_meta_data( '_wcfh_dn_sent_to', $location['key'] );
        wcfh_advance_fulfillment_status( $order, 'despatch' );
        $saved_note = (string) $order->get_meta( '_wcfh_dn_customer_note' );
        $order->add_order_note( sprintf( 'Delivery note / picking slip PDF emailed to %s (%s)%s.%s', $location['name'], implode( ', ', $recipients ), ! empty( $cc_emails ) ? ', cc ' . implode( ', ', $cc_emails ) : '', $saved_note !== '' ? ' Note to customer on delivery note: ' . $saved_note : '' ) );
        if ( ! $order->save() ) {
            $metadata_failures[] = '#' . $order->get_order_number();
        }

        // Auto-complete only full shipments; partial shipments stay open for the remainder.
        if ( $auto_complete && $order->get_status() !== 'completed' ) {
            if ( ! empty( $partial_flags[ $order->get_id() ] ) ) {
                $kept_open_orders[] = '#' . $order->get_order_number();
                continue;
            }
            $tracking_ref = (string) ( $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' ) );
            if ( $tracking_ref !== '' ) {
                $postcode = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
                $tracking_url = sprintf( 'https://apc-overnight.com/receiving-a-parcel/tracking?track=%s&postcode=%s', rawurlencode( $tracking_ref ), rawurlencode( preg_replace( '/\s+/', '', (string) $postcode ) ) );
                $parcels = max( 1, absint( $order->get_meta( '_apc_parcel_count' ) ) );
                $order->add_order_note( sprintf(
                    'Your order has been dispatched via APC Overnight (%d parcel(s)). Consignment Number: %s — Track your parcel here: %s',
                    $parcels,
                    $tracking_ref,
                    $tracking_url
                ), 1 );
            }
            $order->update_status( 'completed', 'Auto-completed after delivery note was sent.' );
            $completed_orders[] = '#' . $order->get_order_number();
        }
    }
    $message = sprintf(
        'Success! Delivery notes for %d order(s) emailed to %s (%s)%s.',
        count( $orders ),
        $location['name'],
        implode( ', ', $recipients ),
        ! empty( $cc_emails ) ? ', copied to ' . implode( ', ', $cc_emails ) : ''
    );
    if ( ! empty( $completed_orders ) ) {
        $message .= ' Marked completed (tracking sent to customer where an APC consignment exists): ' . implode( ', ', $completed_orders ) . '.';
    }
    if ( ! empty( $kept_open_orders ) ) {
        $message .= ' Partial shipment, left open (not auto-completed): ' . implode( ', ', $kept_open_orders ) . '.';
    }
    if ( ! empty( $metadata_failures ) ) {
        $message .= ' Email was sent, but delivery-note metadata could not be saved for: ' . implode( ', ', $metadata_failures ) . '.';
    }
    if ( ! $deleted || ! $dir_removed ) {
        $message .= ' Warning: temporary PDF cleanup was incomplete.';
    }

    return array( 'message' => $message );
}

// Stream delivery note PDFs before WordPress sends any admin HTML
add_action( 'admin_init', 'wcfh_maybe_download_delivery_notes', 5 );
function wcfh_maybe_download_delivery_notes() {
    $single_order = isset( $_POST['wcfh_dn_single'] ) ? absint( $_POST['wcfh_dn_single'] ) : 0;
    if ( ! $single_order && ( ! isset( $_POST['wcfh_action'] ) || $_POST['wcfh_action'] !== 'download_delivery_notes' ) ) {
        return;
    }
    if ( ! isset( $_GET['page'] ) || sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'wc-casafan-apc-hub' ) {
        return;
    }
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_bulk_action_nonce' );

    $order_ids = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) $_POST['order_ids'] ) : array();
    $target    = isset( $_POST['wcfh_despatch_target'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_despatch_target'] ) ) : '';
    if ( $single_order ) {
        // Per-row button: print just this order, using the location it was booked to.
        $order_ids   = array( $single_order );
        $single      = wc_get_order( $single_order );
        $order_loc   = $single ? (string) $single->get_meta( '_apc_location' ) : '';
        $target      = in_array( $order_loc, array( 'loc1', 'loc2' ), true ) ? $order_loc : ( in_array( $target, array( 'loc1', 'loc2' ), true ) ? $target : 'loc1' );
    }
    if ( empty( $order_ids ) ) {
        wp_die( 'Please select at least one order using the checkboxes on the left.', '', array( 'back_link' => true ) );
    }
    $result = wcfh_prepare_delivery_notes(
        $order_ids,
        isset( $_POST['dn_items'] ) ? wp_unslash( (array) $_POST['dn_items'] ) : array(),
        isset( $_POST['delivery_instructions'] ) ? (array) $_POST['delivery_instructions'] : array(),
        isset( $_POST['po_number'] ) ? (array) $_POST['po_number'] : array(),
        isset( $_POST['xero_invoice'] ) ? (array) $_POST['xero_invoice'] : array(),
        $target,
        false,
        isset( $_POST['dn_customer_note'] ) ? (array) $_POST['dn_customer_note'] : array()
    );
    if ( is_wp_error( $result ) ) {
        wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
    }

    $pdf_binary = $result['pdf'];
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }
    header( 'Content-Type: application/pdf' );
    header( 'Content-Disposition: inline; filename="Delivery-Notes.pdf"' );
    header( 'Content-Length: ' . strlen( $pdf_binary ) );
    echo $pdf_binary;
    exit;
}

// APC collection manifest: a list of the selected orders for one despatch location that have an active APC consignment.
function wcfh_get_manifest_data( $order_ids, $location_key ) {
    $location_key = sanitize_key( (string) $location_key ) === 'loc2' ? 'loc2' : 'loc1';
    $rows   = array();
    $orders = array();
    foreach ( array_unique( array_map( 'absint', (array) $order_ids ) ) as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }
        $order_location = sanitize_key( (string) $order->get_meta( '_apc_location' ) );
        if ( $order_location === '' ) {
            $order_location = 'loc1';
        }
        if ( $order_location !== $location_key ) {
            continue;
        }
        $waybill = trim( (string) ( $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' ) ) );
        if ( $waybill === '' ) {
            continue;
        }
        $boxes = absint( $order->get_meta( '_apc_parcel_count' ) );
        if ( $boxes < 1 ) {
            foreach ( $order->get_items() as $item ) {
                $boxes += max( 1, (int) $item->get_quantity() );
            }
            $boxes = max( 1, $boxes );
        }
        $rows[]   = array(
            'order_number'  => (string) $order->get_order_number(),
            'customer_name' => (string) ( $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name() ),
            'postcode'      => (string) ( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ),
            'boxes'         => $boxes,
            'waybill'       => $waybill,
        );
        $orders[] = $order;
    }
    if ( empty( $rows ) ) {
        $location = wcfh_get_apc_location_config( $location_key );
        return new WP_Error( 'wcfh_manifest_empty', sprintf( 'No orders labelled today are assigned to %s with an active APC consignment. Create APC labels for this location first.', $location['name'] ) );
    }

    return array( 'rows' => $rows, 'orders' => $orders );
}

// A manifest covers every order labelled today for the selected despatch location; ticked boxes are ignored.
function wcfh_manifest_order_ids_or_today( $order_ids = array(), $mode = 'create', $location_key = 'loc1' ) {
    $location_key = sanitize_key( (string) $location_key ) === 'loc2' ? 'loc2' : 'loc1';
    $ids = array();
    foreach ( wcfh_query_todays_labeled_orders() as $o ) {
        if ( is_object( $o ) && ! is_a( $o, 'WC_Order_Refund' ) ) {
            $order_location = sanitize_key( (string) $o->get_meta( '_apc_location' ) );
            if ( $order_location === '' ) {
                $order_location = 'loc1';
            }
            if ( $order_location !== $location_key ) {
                continue;
            }
            $ids[] = $o->get_id();
        }
    }
    return $ids;
}

function wcfh_get_order_manifest_ref( $order ) {
    $ref = (string) $order->get_meta( '_wcfh_manifest_ref' );
    return $ref;
}

function wcfh_build_manifest_pdf( $rows, $location_name, $ref ) {
    $pages   = array();
    $content = '';
    $y       = 0;
    $encode  = function( $value ) {
        $value = (string) $value;
        if ( function_exists( 'iconv' ) ) {
            $converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value );
            if ( $converted !== false ) {
                $value = $converted;
            }
        }
        return preg_replace( '/[^\x20-\x7E\x80-\xFF]/', '', $value );
    };
    $text = function( $value, $x, $baseline, $size = 10, $bold = false, $align = 'l' ) use ( &$content, $encode ) {
        $value = $encode( $value );
        if ( $align === 'r' ) {
            $x -= wcfh_pdf_text_width( $value, $size, $bold );
        }
        $escaped = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $value );
        $content .= sprintf( "BT /%s %.1f Tf 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $baseline, $escaped );
    };
    $line = function( $y_pos ) use ( &$content ) {
        $content .= sprintf( "q 0.7 0.7 0.7 RG 0.6 w 40 %.2f m 555 %.2f l S Q\n", $y_pos, $y_pos );
    };
    $new_page = function() use ( &$content, &$pages, &$y, $text, $line, $location_name, $ref ) {
        if ( $content !== '' ) {
            $pages[] = $content;
        }
        $content = '';
        $text( 'APC COLLECTION MANIFEST', 40, 790, 18, true );
        $text( 'Henley Fan', 555, 790, 12, true, 'r' );
        $text( 'Manifest ref: ' . $ref, 40, 768, 10 );
        $text( 'Date: ' . wp_date( 'd/m/Y H:i' ), 40, 754, 10 );
        $text( 'Collection / despatch location: ' . $location_name, 40, 740, 10 );
        $text( 'NOTE: Based on bookings made in this Hub. Check the APC manifest to be certain.', 40, 722, 9, true );
        $y = 698;
        $text( 'Order No.', 40, $y, 10, true );
        $text( 'Customer', 100, $y, 10, true );
        $text( 'Postcode', 300, $y, 10, true );
        $text( 'Boxes', 410, $y, 10, true );
        $text( 'APC Waybill', 450, $y, 10, true );
        $line( $y - 5 );
        $y -= 22;
    };

    $new_page();
    $total_boxes = 0;
    foreach ( $rows as $row ) {
        if ( $y < 110 ) {
            $new_page();
        }
        $total_boxes += $row['boxes'];
        $text( $row['order_number'], 40, $y );
        $text( mb_substr( $row['customer_name'], 0, 34 ), 100, $y );
        $text( $row['postcode'], 300, $y );
        $text( (string) $row['boxes'], 410, $y );
        $text( $row['waybill'], 450, $y );
        $line( $y - 6 );
        $y -= 20;
    }
    $y -= 8;
    $text( sprintf( 'Total: %d consignment(s), %d box(es)', count( $rows ), $total_boxes ), 40, $y, 11, true );
    $text( 'Collected by: ______________________    Date/Time: ______________', 40, $y - 40, 10 );
    $pages[] = $content;

    $count   = count( $pages );
    $objects = array();
    $kids    = array();
    $f1      = 3 + 2 * $count;
    foreach ( $pages as $i => $page ) {
        $page_id = 3 + 2 * $i;
        $kids[]  = $page_id . ' 0 R';
        $objects[ $page_id ]     = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 ' . $f1 . ' 0 R /F2 ' . ( $f1 + 1 ) . ' 0 R >> >> /Contents ' . ( $page_id + 1 ) . ' 0 R >>';
        $objects[ $page_id + 1 ] = '<< /Length ' . strlen( $page ) . " >>\nstream\n" . $page . 'endstream';
    }
    $objects[1]      = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2]      = '<< /Type /Pages /Kids [ ' . implode( ' ', $kids ) . ' ] /Count ' . $count . ' >>';
    $objects[ $f1 ]     = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[ $f1 + 1 ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    ksort( $objects );

    $pdf     = "%PDF-1.4\n";
    $offsets = array();
    foreach ( $objects as $id => $object ) {
        $offsets[ $id ] = strlen( $pdf );
        $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xref  = strlen( $pdf );
    $total = max( array_keys( $objects ) ) + 1;
    $pdf  .= "xref\n0 " . $total . "\n0000000000 65535 f \n";
    for ( $id = 1; $id < $total; $id++ ) {
        $pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] ?? 0 );
    }
    $pdf .= "trailer\n<< /Size " . $total . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";

    return $pdf;
}

// $mode: 'create' stamps a manifest ref, 'email' also emails the PDF to despatch, 'preview' only returns the PDF.
function wcfh_process_manifest( $order_ids, $location_key, $mode ) {
    $location = wcfh_get_apc_location_config( $location_key );
    $data     = wcfh_get_manifest_data( $order_ids, $location['key'] );
    if ( is_wp_error( $data ) ) {
        return $data;
    }

    $ref = '';
    foreach ( $mode === 'create' ? array() : $data['orders'] as $order ) {
        $order_ref = wcfh_get_order_manifest_ref( $order );
        $suffix    = '-' . strtoupper( $location['key'] );
        if ( $order_ref !== '' && substr( $order_ref, -strlen( $suffix ) ) === $suffix ) {
            $ref = $order_ref;
            break;
        }
    }
    if ( $ref === '' ) {
        $ref = 'M-' . current_time( 'Ymd-Hi' ) . '-' . strtoupper( $location['key'] );
    }
    $pdf = wcfh_build_manifest_pdf( $data['rows'], $location['name'], $ref );
    if ( $mode === 'preview' ) {
        return array( 'pdf' => $pdf, 'ref' => $ref );
    }

    $emailed = '';
    if ( $mode === 'email' ) {
        $recipients = wcfh_get_apc_despatch_recipients( $location );
        if ( is_wp_error( $recipients ) ) {
            return $recipients;
        }
        $temp_dir = trailingslashit( get_temp_dir() ) . 'wcfh-manifest-' . wp_generate_uuid4();
        if ( ! mkdir( $temp_dir, 0700 ) ) {
            return new WP_Error( 'wcfh_temp_dir_failed', 'Could not create a temporary directory for the manifest.' );
        }
        $temp_path = trailingslashit( $temp_dir ) . 'APC-Manifest-' . sanitize_file_name( $ref ) . '.pdf';
        file_put_contents( $temp_path, $pdf, LOCK_EX );
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $cc      = wcfh_get_despatch_cc_emails( $recipients );
        foreach ( $cc as $cc_email ) {
            $headers[] = 'Cc: ' . $cc_email;
        }
        $body = wcfh_build_despatch_email_html( 'the APC collection manifest', sprintf( '<p>Manifest %s: %d consignment(s).</p>', esc_html( $ref ), count( $data['rows'] ) ) . wcfh_build_order_summary_html( array_map( function( $row, $o ) { $row['items'] = wcfh_order_items_summary( $o ); return $row; }, $data['rows'], $data['orders'] ) ) . '<p><em>Note: this manifest is based on bookings made in the Hub. Please check the APC manifest to be certain.</em></p>' );
        $sent = wp_mail( $recipients, sprintf( 'APC manifest %s for %s', $ref, $location['name'] ), $body, $headers, array( $temp_path ) );
        if ( file_exists( $temp_path ) ) {
            unlink( $temp_path );
        }
        rmdir( $temp_dir );
        if ( ! $sent ) {
            return new WP_Error( 'wcfh_manifest_email_failed', sprintf( 'WordPress could not email the manifest to %s. Check the WordPress mail configuration.', implode( ', ', $recipients ) ) );
        }
        $emailed = implode( ', ', $recipients );
    }

    if ( $mode === 'create' ) {
        update_option( 'wcfh_last_manifest', array(
            'ref'  => $ref,
            'date' => current_time( 'Y-m-d' ),
            'ids'  => array_map( function( $o ) { return $o->get_id(); }, $data['orders'] ),
        ), false );
    }

    foreach ( $data['orders'] as $order ) {
        $order->update_meta_data( '_wcfh_manifest_ref', $ref );
        if ( $mode === 'email' ) {
            $order->update_meta_data( '_wcfh_manifest_emailed_to', $location['key'] );
            $order->add_order_note( sprintf( 'APC manifest %s emailed to %s (%s).', $ref, $location['name'], $emailed ) );
        } else {
            $order->add_order_note( sprintf( 'Added to APC manifest %s.', $ref ) );
        }
        $order->save();
    }

    return $mode === 'email'
        ? sprintf( 'Success! APC manifest %s (%d consignment(s)) emailed to %s (%s).', $ref, count( $data['rows'] ), $location['name'], $emailed )
        : sprintf( 'APC manifest %s created for %d consignment(s). Preview Manifest and Email Manifest cover every order labelled today for %s.', $ref, count( $data['rows'] ), $location['name'] );
}

// Emails the manifest PDF downloaded from APC/Hypaship (which includes any manual additions) instead of the Hub-built one.
function wcfh_email_uploaded_apc_manifest( $location_key ) {
    $location = wcfh_get_apc_location_config( $location_key );
    $file     = isset( $_FILES['wcfh_apc_manifest_pdf'] ) ? $_FILES['wcfh_apc_manifest_pdf'] : null;
    if ( ! $file || (int) $file['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file( $file['tmp_name'] ) ) {
        return new WP_Error( 'wcfh_manifest_upload', 'Choose the APC manifest PDF to send first.' );
    }
    if ( (int) $file['size'] > 10 * MB_IN_BYTES || file_get_contents( $file['tmp_name'], false, null, 0, 5 ) !== '%PDF-' ) {
        return new WP_Error( 'wcfh_manifest_upload', 'The file must be a PDF under 10MB.' );
    }
    $recipients = wcfh_get_apc_despatch_recipients( $location );
    if ( is_wp_error( $recipients ) ) {
        return $recipients;
    }
    $temp_dir = trailingslashit( get_temp_dir() ) . 'wcfh-manifest-' . wp_generate_uuid4();
    if ( ! mkdir( $temp_dir, 0700 ) ) {
        return new WP_Error( 'wcfh_temp_dir_failed', 'Could not create a temporary directory for the manifest.' );
    }
    $temp_path = trailingslashit( $temp_dir ) . 'APC-Manifest-' . current_time( 'Ymd-Hi' ) . '.pdf';
    move_uploaded_file( $file['tmp_name'], $temp_path );
    $headers = array( 'Content-Type: text/html; charset=UTF-8' );
    foreach ( wcfh_get_despatch_cc_emails( $recipients ) as $cc_email ) {
        $headers[] = 'Cc: ' . $cc_email;
    }
    $body = wcfh_build_despatch_email_html( 'the APC collection manifest', '<p>The APC collection manifest from Hypaship is attached.</p>' );
    $sent = wp_mail( $recipients, sprintf( 'APC manifest %s for %s', current_time( 'd/m/Y' ), $location['name'] ), $body, $headers, array( $temp_path ) );
    if ( file_exists( $temp_path ) ) {
        unlink( $temp_path );
    }
    rmdir( $temp_dir );
    if ( ! $sent ) {
        return new WP_Error( 'wcfh_manifest_email_failed', sprintf( 'WordPress could not email the manifest to %s. Check the WordPress mail configuration.', implode( ', ', $recipients ) ) );
    }

    return sprintf( 'Success! The APC manifest PDF was emailed to %s (%s).', $location['name'], implode( ', ', $recipients ) );
}

function wcfh_get_manual_pinned_ids() {
    $manual = get_option( 'wcfh_pinned_manual', array() );
    return ( is_array( $manual ) && ( $manual['date'] ?? '' ) === current_time( 'Y-m-d' ) ) ? array_map( 'absint', (array) ( $manual['ids'] ?? array() ) ) : array();
}

// Adds orders (by ID or order number, comma separated) to today's pinned list for all users.
add_action( 'admin_init', 'wcfh_maybe_pin_add' );
function wcfh_maybe_pin_add() {
    if ( ! isset( $_GET['page'], $_GET['wcfh_pin_add'] ) || sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'wc-casafan-apc-hub' ) {
        return;
    }
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_pin_add' );
    $ids = wcfh_get_manual_pinned_ids();
    foreach ( preg_split( '/[\s,]+/', sanitize_text_field( wp_unslash( $_GET['wcfh_pin_add'] ) ), -1, PREG_SPLIT_NO_EMPTY ) as $ref ) {
        $ref   = ltrim( $ref, '#' );
        $order = ctype_digit( $ref ) ? wc_get_order( absint( $ref ) ) : null;
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            $matches = wc_get_orders( array( 'limit' => 1, 'meta_key' => '_order_number', 'meta_value' => $ref ) );
            $order   = ! empty( $matches ) ? $matches[0] : null;
        }
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) ) {
            $ids[] = $order->get_id();
        }
    }
    update_option( 'wcfh_pinned_manual', array( 'date' => current_time( 'Y-m-d' ), 'ids' => array_values( array_unique( $ids ) ) ), false );
    wp_safe_redirect( remove_query_arg( array( 'wcfh_pin_add', '_wpnonce' ) ) );
    exit;
}

// Ticking an order adds it to today's pinned list for all users (so it stays at the top after reloads).
add_action( 'wp_ajax_wcfh_pin_order', 'wcfh_ajax_pin_order' );
function wcfh_ajax_pin_order() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcfh_pin_order', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    $order    = $order_id ? wc_get_order( $order_id ) : null;
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    $ids   = wcfh_get_manual_pinned_ids();
    $ids[] = $order_id;
    update_option( 'wcfh_pinned_manual', array( 'date' => current_time( 'Y-m-d' ), 'ids' => array_values( array_unique( $ids ) ) ), false );
    wcfh_set_pinned_hidden_ids( array_diff( wcfh_get_pinned_hidden_ids(), array( $order_id ) ) );
    wp_send_json_success();
}

function wcfh_get_pinned_hidden_ids() {
    $cleared = get_option( 'wcfh_pinned_cleared', array() );
    return ( is_array( $cleared ) && ( $cleared['date'] ?? '' ) === current_time( 'Y-m-d' ) ) ? array_map( 'absint', (array) ( $cleared['ids'] ?? array() ) ) : array();
}

function wcfh_set_pinned_hidden_ids( $ids ) {
    update_option( 'wcfh_pinned_cleared', array( 'date' => current_time( 'Y-m-d' ), 'ids' => array_values( array_unique( array_map( 'absint', $ids ) ) ) ), false );
}

// Removes the given orders from today's pinned list (manual pins and auto-pinned "labelled today" orders).
add_action( 'wp_ajax_wcfh_unpin_orders', 'wcfh_ajax_unpin_orders' );
function wcfh_ajax_unpin_orders() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcfh_pin_order', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $remove = isset( $_POST['order_ids'] ) ? array_filter( array_map( 'absint', (array) $_POST['order_ids'] ) ) : array();
    if ( empty( $remove ) ) {
        wp_send_json_error( array( 'message' => 'No orders.' ), 400 );
    }
    $manual = array_diff( wcfh_get_manual_pinned_ids(), $remove );
    update_option( 'wcfh_pinned_manual', array( 'date' => current_time( 'Y-m-d' ), 'ids' => array_values( $manual ) ), false );
    wcfh_set_pinned_hidden_ids( array_merge( wcfh_get_pinned_hidden_ids(), $remove ) );
    wp_send_json_success();
}

// Clears the pinned "labelled today" list for all users; orders labelled afterwards pin again.
add_action( 'admin_init', 'wcfh_maybe_clear_pinned' );
function wcfh_maybe_clear_pinned() {
    if ( ! isset( $_GET['page'], $_GET['wcfh_clear_pinned'] ) || sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'wc-casafan-apc-hub' ) {
        return;
    }
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_clear_pinned' );
    $ids = array();
    foreach ( wcfh_get_todays_labeled_orders( '' ) as $o ) {
        if ( is_object( $o ) && ! is_a( $o, 'WC_Order_Refund' ) ) {
            $ids[] = $o->get_id();
        }
    }
    delete_option( 'wcfh_pinned_manual' );
    update_option( 'wcfh_pinned_cleared', array( 'date' => current_time( 'Y-m-d' ), 'ids' => $ids ), false );
    wp_safe_redirect( remove_query_arg( array( 'wcfh_clear_pinned', '_wpnonce' ) ) );
    exit;
}

add_action( 'admin_init', 'wcfh_maybe_preview_manifest', 5 );
function wcfh_maybe_preview_manifest() {
    if ( ! isset( $_POST['wcfh_action'] ) || $_POST['wcfh_action'] !== 'preview_manifest' ) {
        return;
    }
    if ( ! isset( $_GET['page'] ) || sanitize_key( wp_unslash( $_GET['page'] ) ) !== 'wc-casafan-apc-hub' ) {
        return;
    }
    if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) {
        wp_die( 'Unauthorized.', '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'wcfh_bulk_action_nonce' );

    $order_ids    = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) $_POST['order_ids'] ) : array();
    $location_key = isset( $_POST['wcfh_apc_location'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_apc_location'] ) ) : 'loc1';
    $order_ids    = wcfh_manifest_order_ids_or_today( $order_ids, 'preview', $location_key );
    if ( empty( $order_ids ) ) {
        $location = wcfh_get_apc_location_config( $location_key );
        wp_die( esc_html( sprintf( 'No orders have been labelled today for %s, so there is no manifest to preview.', $location['name'] ) ), '', array( 'back_link' => true ) );
    }
    $result = wcfh_process_manifest( $order_ids, $location_key, 'preview' );
    if ( is_wp_error( $result ) ) {
        wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
    }
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }
    header( 'Content-Type: application/pdf' );
    header( 'Content-Disposition: inline; filename="APC-Manifest.pdf"' );
    header( 'Content-Length: ' . strlen( $result['pdf'] ) );
    echo $result['pdf'];
    exit;
}

// 5. Render Main Fulfillment Hub Dashboard
function wcfh_render_dashboard_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }

    if ( ! class_exists( 'WooCommerce' ) ) {
        echo '<div class="notice notice-error"><p>WooCommerce must be active to use the Casafan &amp; APC Fulfillment Hub.</p></div>';
        return;
    }

    wcfh_dhl_reconcile_dashboard_duplicates();

    $notice_message = '';
    $notice_type    = 'success';

    // Handle Form Submissions
    if ( isset( $_POST['wcfh_action'] ) && check_admin_referer( 'wcfh_bulk_action_nonce' ) ) {
        $action         = sanitize_text_field( $_POST['wcfh_action'] );
        $order_ids      = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) $_POST['order_ids'] ) : array();
        $xero_invoices  = isset( $_POST['xero_invoice'] ) ? (array) $_POST['xero_invoice'] : array();
        $po_numbers     = isset( $_POST['po_number'] ) ? (array) $_POST['po_number'] : array();
        $parcel_counts  = isset( $_POST['parcel_count'] ) ? (array) $_POST['parcel_count'] : array();
        $parcel_weights = isset( $_POST['parcel_weight'] ) ? (array) $_POST['parcel_weight'] : array();
        $delivery_notes = isset( $_POST['delivery_instructions'] ) ? (array) $_POST['delivery_instructions'] : array();
        $dn_items       = isset( $_POST['dn_items'] ) ? wp_unslash( (array) $_POST['dn_items'] ) : array();
        if ( in_array( $action, array( 'create_manifest', 'email_manifest' ), true ) ) {
            $location_key = isset( $_POST['wcfh_apc_location'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_apc_location'] ) ) : 'loc1';
            $order_ids    = wcfh_manifest_order_ids_or_today( $order_ids, $action === 'email_manifest' ? 'email' : 'create', $location_key );
        }
        if ( $action === 'email_apc_manifest_pdf' ) {
            $result = wcfh_email_uploaded_apc_manifest( isset( $_POST['wcfh_apc_location'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_apc_location'] ) ) : 'loc1' );
            if ( is_wp_error( $result ) ) {
                $notice_message = $result->get_error_message();
                $notice_type    = 'error';
            } else {
                $notice_message = $result;
            }
        } elseif ( empty( $order_ids ) && ! in_array( $action, array( 'create_manifest', 'email_manifest' ), true ) ) {
            $notice_message = 'Please select at least one order using the checkboxes on the left.';
            $notice_type    = 'error';
        } elseif ( $action === 'preview_casafan_po' ) {
            $preview = wcfh_send_casafan_po_email(
                $order_ids,
                $xero_invoices,
                $dn_items,
                isset( $_POST['dn_item_note'] ) ? (array) wp_unslash( $_POST['dn_item_note'] ) : array(),
                wcfh_get_posted_special_comments(),
                isset( $_POST['wcfh_casafan_custom_address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wcfh_casafan_custom_address'] ) ) : '',
                true
            );
            if ( is_wp_error( $preview ) ) {
                $notice_message = $preview->get_error_message();
                $notice_type    = 'error';
            } else {
                while ( ob_get_level() > 0 ) {
                    ob_end_clean();
                }
                echo '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html( $preview['subject'] ) . '</title>';
                echo '<style>body{font-family:Arial,Helvetica,sans-serif;background:#f0f0f1;margin:0;padding:18px}.toolbar{position:sticky;top:0;z-index:5;text-align:right;background:#f0f0f1;padding:0 0 12px}.toolbar button{background:#2271b1;color:#fff;border:0;border-radius:4px;padding:8px 16px;font-weight:600;cursor:pointer}.email{max-width:720px;margin:0 auto;background:#fff;padding:24px;box-shadow:0 2px 8px rgba(0,0,0,.12)}@media print{body{background:#fff;padding:0}.toolbar{display:none}.email{max-width:none;margin:0;padding:0;box-shadow:none}}</style></head><body>';
                echo '<div class="toolbar"><button type="button" onclick="window.print()">🖨️ Print Casafan PO</button></div>';
                echo '<div class="email">' . $preview['body'] . '</div></body></html>';
                exit;
            }
        } elseif ( $action === 'send_casafan_po' ) {
            global $wpdb;
            $submission_id = sanitize_text_field( wp_unslash( $_POST['wcfh_po_submission_id'] ?? '' ) );
            if ( $submission_id === '' ) {
                $notice_message = new WP_Error( 'wcfh_casafan_missing_submission', 'The Casafan PO submission token is missing. Reload the Hub and try again.' );
            } elseif ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'wcfh_casafan_po_send_' . get_current_blog_id() ) ) ) {
                $notice_message = new WP_Error( 'wcfh_casafan_busy', 'Another Casafan PO is being sent. Please wait a moment and try again.' );
            } else {
                $used_submissions = (array) get_option( 'wcfh_casafan_po_submission_ids', array() );
                if ( in_array( $submission_id, $used_submissions, true ) ) {
                    $notice_message = new WP_Error( 'wcfh_casafan_duplicate_submission', 'This Casafan PO request was already sent. Reload the Hub before sending another PO.' );
                } else {
                    $used_submissions[] = $submission_id;
                    $claimed = update_option( 'wcfh_casafan_po_submission_ids', array_values( array_unique( $used_submissions ) ), false );
                    if ( false === $claimed ) {
                        $notice_message = new WP_Error( 'wcfh_casafan_claim_failed', 'The Casafan PO submission could not be safely recorded, so no email was sent. Please try again.' );
                    } else {
                        $notice_message = wcfh_send_casafan_po_email(
                            $order_ids,
                            $xero_invoices,
                            $dn_items,
                            isset( $_POST['dn_item_note'] ) ? (array) wp_unslash( $_POST['dn_item_note'] ) : array(),
                            wcfh_get_posted_special_comments(),
                            isset( $_POST['wcfh_casafan_custom_address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['wcfh_casafan_custom_address'] ) ) : ''
                        );
                        if ( is_wp_error( $notice_message ) && ! in_array( $notice_message->get_error_code(), array( 'wcfh_casafan_history_failed', 'wcfh_casafan_counter_failed' ), true ) ) {
                            $unclaimed = update_option( 'wcfh_casafan_po_submission_ids', array_values( array_diff( $used_submissions, array( $submission_id ) ) ), false );
                            if ( false === $unclaimed ) {
                                $notice_message = new WP_Error( 'wcfh_casafan_unclaim_failed', $notice_message->get_error_message() . ' The submission could not be safely unlocked; reload the Hub before retrying.' );
                            }
                        }
                    }
                }
                $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'wcfh_casafan_po_send_' . get_current_blog_id() ) );
            }
            if ( is_wp_error( $notice_message ) ) {
                $notice_message = $notice_message->get_error_message();
                $notice_type    = 'error';
            }
        } elseif ( $action === 'create_apc' ) {
            $location_key = isset( $_POST['wcfh_apc_location'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_apc_location'] ) ) : 'loc1';
            $notice_message = wcfh_create_apc_hypaship_labels(
                $order_ids,
                $xero_invoices,
                $po_numbers,
                $parcel_counts,
                $parcel_weights,
                false,
                $delivery_notes,
                $location_key,
                $dn_items
            );
        } elseif ( in_array( $action, array( 'create_manifest', 'email_manifest' ), true ) ) {
            $result = wcfh_process_manifest( $order_ids, isset( $_POST['wcfh_apc_location'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_apc_location'] ) ) : 'loc1', $action === 'email_manifest' ? 'email' : 'create' );
            if ( is_wp_error( $result ) ) {
                $notice_message = $result->get_error_message();
                $notice_type    = 'error';
            } else {
                $notice_message = $result;
            }
        } elseif ( $action === 'complete_selected' ) {
            $result         = wcfh_complete_selected_orders( $order_ids );
            $notice_message = $result['message'];
            $notice_type    = $result['type'];
        } elseif ( $action === 'email_apc_labels' ) {
            $notice_message = 'Please enable JavaScript to merge and email APC labels.';
            $notice_type    = 'error';
        } elseif ( in_array( $action, array( 'email_delivery_notes', 'download_delivery_notes' ), true ) ) {
            $target = isset( $_POST['wcfh_despatch_target'] ) ? sanitize_key( wp_unslash( $_POST['wcfh_despatch_target'] ) ) : '';
            $auto_complete = false;
            $result = $action === 'download_delivery_notes'
                ? new WP_Error( 'wcfh_dn_download_late', 'The delivery note PDF could not be streamed. Please try again.' )
                : wcfh_prepare_delivery_notes( $order_ids, $dn_items, $delivery_notes, $po_numbers, $xero_invoices, $target, true, isset( $_POST['dn_customer_note'] ) ? (array) $_POST['dn_customer_note'] : array(), $auto_complete );
            if ( is_wp_error( $result ) ) {
                $notice_message = $result->get_error_message();
                $notice_type    = 'error';
            } else {
                $notice_message = $result['message'];
            }
        }
    }

    $update_notice_key = 'wcfh_update_notice_' . get_current_user_id();
    $update_notice     = get_transient( $update_notice_key );
    if ( is_array( $update_notice ) && isset( $update_notice['type'], $update_notice['message'] ) ) {
        $notice_type    = in_array( $update_notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $update_notice['type'] : 'error';
        $notice_message = sanitize_text_field( $update_notice['message'] );
        delete_transient( $update_notice_key );
    }

    $current_view = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : 'processing';
    if ( $current_view === 'all_recent' ) {
        $current_view = 'all';
    }
    if ( ! in_array( $current_view, array( 'processing', 'all', 'today_labels', 'po_history' ), true ) ) {
        $current_view = 'processing';
    }

    $server_search = isset( $_GET['s_order'] ) ? sanitize_text_field( wp_unslash( $_GET['s_order'] ) ) : '';
    $order_query = array(
        'type'     => 'shop_order',
        'status'   => $server_search !== '' ? array_keys( wc_get_order_statuses() ) : array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
        'limit'    => $server_search !== '' ? 100 : 25,
        'orderby'  => 'date',
        'order'    => 'DESC',
    );
    if ( $server_search !== '' ) {
        $order_query['s'] = $server_search;
    }

    $today_labeled_orders = wcfh_get_todays_labeled_orders( '' );
    if ( $current_view === 'po_history' ) {
        $orders        = array();
        $use_index     = false;
        $recent_orders = array();
    } elseif ( $current_view === 'today_labels' ) {
        $label_from = $server_search !== ''
            ? current_datetime()->modify( '-12 months' )->format( 'Y-m-d' )
            : current_datetime()->modify( '-2 weeks' )->format( 'Y-m-d' );
        $orders = wcfh_get_processed_label_orders( $label_from, $server_search );
        $use_index    = false;
        $recent_orders = array();
    } else {
        $use_index = $server_search !== '' && wcfh_index_ready();
        if ( $use_index ) {
            $recent_orders = wcfh_index_search_orders( $server_search );
        } elseif ( $server_search === '' && wcfh_index_ready() ) {
            $recent_orders = wcfh_index_recent_orders( $order_query['status'], 25 );
        } else {
            $recent_orders = wc_get_orders( $order_query );
            if ( $server_search !== '' ) {
                $known_ids = array_map( function( $o ) { return $o->get_id(); }, $recent_orders );
                foreach ( wcfh_find_orders_by_reference_meta( $server_search ) as $meta_order ) {
                    if ( ! in_array( $meta_order->get_id(), $known_ids, true ) ) {
                        $recent_orders[] = $meta_order;
                    }
                }
            }
        }
        if ( $server_search !== '' ) {
            if ( ! $use_index ) {
                $recent_orders = wcfh_filter_orders_by_search( $recent_orders, $server_search );
            }
            $today_labeled_orders = wcfh_filter_orders_by_search( $today_labeled_orders, $server_search );
        }
        if ( $server_search !== '' ) {
            // A search looks across every view so matches are never hidden by the Processing / All tabs.
            $orders   = array();
            $seen_ids = array();
            foreach ( array_merge( $recent_orders, $today_labeled_orders ) as $found_order ) {
                if ( is_object( $found_order ) && ! is_a( $found_order, 'WC_Order_Refund' ) && ! isset( $seen_ids[ $found_order->get_id() ] ) ) {
                    $seen_ids[ $found_order->get_id() ] = true;
                    $orders[] = $found_order;
                }
            }
        } elseif ( $current_view === 'all' ) {
            $orders = $recent_orders;
        } else {
            $orders = array_values( array_filter( $recent_orders, function( $order ) {
                return is_object( $order ) && ! is_a( $order, 'WC_Order_Refund' ) && $order->get_status() === 'processing';
            } ) );
        }
    }
    if ( $current_view !== 'today_labels' ) {
        $seen_order_ids = array();
        foreach ( $orders as $order ) {
            if ( is_object( $order ) ) {
                $seen_order_ids[ $order->get_id() ] = true;
            }
        }
        $shipment_orders = wcfh_dhl_recent_shipment_orders();
        if ( $server_search !== '' ) {
            $shipment_orders = wcfh_filter_orders_by_search( $shipment_orders, $server_search );
        }
        foreach ( $shipment_orders as $shipment_order ) {
            if ( ! isset( $seen_order_ids[ $shipment_order->get_id() ] ) ) {
                array_unshift( $orders, $shipment_order );
                $seen_order_ids[ $shipment_order->get_id() ] = true;
            }
        }
    }
    $just_booked_transient = 'wcfh_just_booked_ids_' . get_current_user_id();
    $just_booked_ids = get_transient( $just_booked_transient );
    delete_transient( $just_booked_transient );
    $just_booked_ids = is_array( $just_booked_ids ) ? array_values( array_filter( array_map( 'absint', $just_booked_ids ) ) ) : array();

    if ( ! empty( $just_booked_ids ) ) {
        $missing_booked_orders = array();
        foreach ( $just_booked_ids as $booked_id ) {
            $already_in_view = false;
            foreach ( $orders as $order ) {
                if ( is_object( $order ) && (int) $order->get_id() === $booked_id ) {
                    $already_in_view = true;
                    break;
                }
            }
            if ( ! $already_in_view ) {
                $booked_order = wc_get_order( $booked_id );
                if ( $booked_order && ! is_a( $booked_order, 'WC_Order_Refund' ) ) {
                    $missing_booked_orders[] = $booked_order;
                }
            }
        }
        if ( ! empty( $missing_booked_orders ) ) {
            $orders = array_merge( $missing_booked_orders, $orders );
        }
    }

    $search_match_ids = $server_search !== '' ? array_map( function( $o ) { return $o->get_id(); }, array_filter( $orders, 'is_object' ) ) : array();
    // Orders labelled today are pinned to the top of every view/search and highlighted.
    $pinned_orders = array();
    $cleared       = get_option( 'wcfh_pinned_cleared', array() );
    $cleared_ids   = ( is_array( $cleared ) && ( $cleared['date'] ?? '' ) === current_time( 'Y-m-d' ) ) ? array_map( 'absint', (array) ( $cleared['ids'] ?? array() ) ) : array();
    $loaded_ids    = array_fill_keys( array_map( function( $order ) { return (int) $order->get_id(); }, array_filter( $orders, 'is_object' ) ), true );
    foreach ( wcfh_get_todays_labeled_orders( '' ) as $pin_order ) {
        if (
            is_object( $pin_order )
            && ! is_a( $pin_order, 'WC_Order_Refund' )
            && ( $current_view === 'today_labels' ? isset( $loaded_ids[ $pin_order->get_id() ] ) : ! in_array( $pin_order->get_id(), $cleared_ids, true ) )
        ) {
            $pinned_orders[ $pin_order->get_id() ] = $pin_order;
        }
    }
    // Orders just labelled are always pinned, whatever their WooCommerce status.
    foreach ( $current_view === 'today_labels' ? $just_booked_ids : array_merge( $just_booked_ids, wcfh_get_manual_pinned_ids() ) as $manual_id ) {
        $manual_order = isset( $pinned_orders[ $manual_id ] ) ? null : wc_get_order( $manual_id );
        if ( $manual_order && ! is_a( $manual_order, 'WC_Order_Refund' ) ) {
            $pinned_orders[ $manual_id ] = $manual_order;
        }
    }
    // Keep the ticked selection across every step (labels, manifest, delivery notes, completion).
    $selected_ids = $just_booked_ids;
    if ( isset( $_POST['wcfh_action'], $_POST['order_ids'] ) ) {
        $selected_ids = array_values( array_unique( array_merge( $selected_ids, array_filter( array_map( 'absint', (array) $_POST['order_ids'] ) ) ) ) );
    }
    $others = array();
    foreach ( $orders as $o ) {
        if ( is_object( $o ) && ! isset( $pinned_orders[ $o->get_id() ] ) ) {
            $others[] = $o;
        }
    }
    $orders = array_merge( array_values( $pinned_orders ), $others );
    $pinned_ids = array_keys( $pinned_orders );
    $orders = array_values( array_filter( $orders, function ( $order ) {
        if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) ) {
            return true;
        }
        if ( $order->get_meta( '_wcfh_archived' ) ) {
            return false;
        }
        if ( in_array( strtolower( (string) $order->get_status() ), array( 'checkout-draft', 'wc-checkout-draft' ), true ) ) {
            return false;
        }
        if ( ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            return true;
        }
        return 'processing' === $order->get_status()
            && preg_match( '/^NOORDER\d+$/', trim( (string) wcfh_dhl_display_order_number( $order ) ) );
    } ) );
    if ( $server_search !== '' ) {
        $visible_order_ids = array_fill_keys( array_map( function ( $order ) {
            return is_object( $order ) ? (int) $order->get_id() : 0;
        }, $orders ), true );
        $search_match_ids = array_values( array_filter( $search_match_ids, function ( $order_id ) use ( $visible_order_ids ) {
            return isset( $visible_order_ids[ (int) $order_id ] );
        } ) );
    }
    $pinned_ids = array_values( array_filter( $pinned_ids, function ( $id ) use ( $orders ) {
        foreach ( $orders as $order ) {
            if ( is_object( $order ) && (int) $order->get_id() === (int) $id ) {
                return true;
            }
        }
        return false;
    } ) );

    // Each row is several KB of HTML, so broad searches show the first 30 matches unless the user asks for all.
    $search_total = count( $orders );
    $search_cap   = 30;
    $search_capped = $current_view !== 'today_labels' && $server_search !== '' && empty( $_GET['show_all'] ) && $search_total > $search_cap;
    if ( $search_capped ) {
        $orders = array_slice( $orders, 0, $search_cap );
    }

    $next_po        = (int) get_option( 'wcfh_next_po_number', 2952 );
    $casafan_email  = get_option( 'wcfh_casafan_email', 'casa@henleyfan.com' );
    $default_unit_w = max( 0.1, (float) get_option( 'wcfh_apc_default_item_weight', 8.0 ) );
    $base_page_url  = admin_url( 'admin.php?page=wc-casafan-apc-hub' );
    $view_page_url  = add_query_arg( 'view', $current_view, $base_page_url );
    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline">
            Henley Fan Fulfillment Hub
            <?php $fast_order_entry_url = wcfh_fast_order_entry_url(); ?>
            <a href="<?php echo esc_url( $fast_order_entry_url ); ?>" class="page-title-action" target="wcfh-fast-order-entry" title="Open Fast Order Entry">➕ Add Woo Order</a>
            <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_force_hub_update' ), 'wcfh_check_install_hub_update' ) ); ?>" class="page-title-action">🔄 Check &amp; Install Hub Update (v<?php echo esc_html( wcfh_get_installed_plugin_version() ); ?>)</a>
            <button type="button" id="wcfh-wide-toggle" class="page-title-action" aria-pressed="false">⛶ Hide WP menu (wide view)</button>
            <style>
                body.wcfh-wide #adminmenumain { display:none; }
                body.wcfh-wide #wpcontent, body.wcfh-wide #wpfooter { margin-left:0; }
            </style>
            <script>
            (function() {
                const btn = document.getElementById('wcfh-wide-toggle');
                const apply = function(on) {
                    document.body.classList.toggle('wcfh-wide', on);
                    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
                    btn.textContent = on ? '⛶ Show WP menu' : '⛶ Hide WP menu (wide view)';
                };
                let on = false;
                try { on = localStorage.getItem('wcfhWide') === '1'; } catch (e) {}
                apply(on);
                btn.addEventListener('click', function() {
                    on = !on;
                    try { localStorage.setItem('wcfhWide', on ? '1' : '0'); } catch (e) {}
                    apply(on);
                });
            })();
            </script>
        </h1>
        <p><strong>How to use:</strong> Select orders below, then use the panels to send POs to Casafan, create and email APC labels, or send delivery notes to Despatch locations.</p>

        <?php $dhl_notice = wcfh_dhl_consume_notice(); ?>
        <?php if ( '' !== $dhl_notice ) : ?>
            <div class="notice notice-info is-dismissible"><p><?php echo esc_html( $dhl_notice ); ?></p></div>
        <?php endif; ?>

        <?php if ( ! empty( $notice_message ) ) : ?>
            <div class="notice notice-<?php echo esc_attr( $notice_type ); ?> is-dismissible">
                <p><?php echo wp_kses_post( $notice_message ); ?></p>
            </div>
        <?php endif; ?>

        <div id="wcfh-ajax-notices" aria-live="polite"></div>
        <?php if ( $server_search !== '' ) : ?>
            <div class="notice notice-info inline"><p>Search for <strong><?php echo esc_html( $server_search ); ?></strong> found <strong><?php echo count( $search_match_ids ); ?></strong> matching <?php echo $current_view === 'today_labels' ? 'processed label transaction(s) from the last 12 months' : 'order(s) across all statuses'; ?><?php echo count( $orders ) > count( $search_match_ids ) ? ' (plus ' . ( count( $orders ) - count( $search_match_ids ) ) . ' pinned order(s) shown at the top)' : ''; ?>. <a href="<?php echo esc_url( $view_page_url ); ?>">Clear search</a></p></div>
        <?php endif; ?>

        <!-- View Tabs -->
        <ul class="subsubsub" style="margin-bottom: 10px;">
            <li>
                <a href="<?php echo esc_url( add_query_arg( 'view', 'processing', $base_page_url ) ); ?>"
                   class="<?php echo $current_view === 'processing' ? 'current' : ''; ?>">
                    Processing Orders
                </a> |
            </li>
            <li>
                <a href="<?php echo esc_url( add_query_arg( 'view', 'all', $base_page_url ) ); ?>"
                   class="<?php echo $current_view === 'all' ? 'current' : ''; ?>">
                    All Recent Orders (Processing, Completed &amp; On-Hold)
                </a> |
            </li>
            <li>
                <a href="<?php echo esc_url( add_query_arg( 'view', 'today_labels', $base_page_url ) ); ?>"
                   class="<?php echo $current_view === 'today_labels' ? 'current' : ''; ?>">
                   Recently Processed Labels
                </a> |
            </li>
            <li>
                <a href="<?php echo esc_url( add_query_arg( 'view', 'po_history', $base_page_url ) ); ?>"
                   class="<?php echo $current_view === 'po_history' ? 'current' : ''; ?>">
                   Casafan Purchase Orders
                </a>
            </li>
        </ul>

        <?php if ( $current_view === 'po_history' ) : ?>
            <div style="clear:both;padding-top:4px;">
                <h2 style="margin:8px 0;">Casafan Purchase Orders</h2>
                <?php $po_history = wcfh_get_casafan_po_history(); ?>
                <?php if ( empty( $po_history ) ) : ?>
                    <p>No Casafan purchase orders have been recorded yet.</p>
                <?php else : ?>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th style="width:125px;">Placed</th>
                                <th style="width:95px;">PO</th>
                                <th>Reference(s)</th>
                                <th>Orders / Products</th>
                                <th style="width:180px;">Recipients</th>
                                <th style="width:180px;">Delivery Address</th>
                                <th style="width:120px;">Sent by</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $po_history as $entry ) : ?>
                                <tr>
                                    <td><?php echo esc_html( wp_date( 'jS M Y, H:i', (int) ( $entry['placed_ts'] ?? 0 ) ) ); ?></td>
                                    <td><strong><?php echo esc_html( wcfh_format_casafan_po( $entry['po'] ?? '' ) ); ?></strong></td>
                                    <td><?php echo implode( '<br>', array_map( function ( $reference ) { return esc_html( wcfh_format_casafan_po_references( $reference ) ); }, (array) ( $entry['references'] ?? array() ) ) ); ?></td>
                                    <td>
                                        <?php foreach ( (array) ( $entry['orders'] ?? array() ) as $history_order ) : ?>
                                            <?php if ( ! empty( $history_order['order_url'] ) ) : ?>
                                                <a href="<?php echo esc_url( $history_order['order_url'] ); ?>" target="_blank"><strong>#<?php echo esc_html( $history_order['order_number'] ?? '' ); ?></strong></a>
                                            <?php else : ?>
                                                <strong>#<?php echo esc_html( $history_order['order_number'] ?? '' ); ?></strong>
                                            <?php endif; ?>
                                            <div style="font-size:12px;color:#50575e;">
                                                <?php foreach ( (array) ( $history_order['items'] ?? array() ) as $history_item ) : ?>
                                                    <?php echo esc_html( $history_item['qty'] ?? 0 ); ?> &times; <?php echo esc_html( $history_item['sku'] ?? '' ); ?><br>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </td>
                                    <td><?php echo esc_html( implode( ', ', array_filter( (array) ( $entry['to'] ?? array() ) ) ) ); ?><?php if ( ! empty( $entry['cc'] ) ) : ?><br><span style="font-size:12px;color:#50575e;">Cc: <?php echo esc_html( implode( ', ', (array) $entry['cc'] ) ); ?></span><?php endif; ?></td>
                                    <td><?php echo nl2br( esc_html( $entry['address'] ?? '' ) ); ?></td>
                                    <td><?php echo esc_html( $entry['sender'] ?? '' ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        <?php else : ?>
        <form method="post" action="<?php echo esc_url( add_query_arg( 'view', $current_view, $base_page_url ) ); ?>" id="wcfh-main-form" enctype="multipart/form-data">
            <?php wp_nonce_field( 'wcfh_bulk_action_nonce' ); ?>
            <input type="hidden" name="wcfh_po_submission_id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">

            <!-- Action Panels -->
            <style>
                .wcfh-panels { clear:both; display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:12px; margin:10px 0; }
                .wcfh-panel { background:#fff; border:1px solid #ccd0d4; border-top:4px solid #0d4a2a; border-radius:4px; padding:12px 14px; box-sizing:border-box; }
                .wcfh-panel h2 { margin:0 0 4px; font-size:15px; }
                .wcfh-panel p.wcfh-panel-desc { margin:0 0 10px; color:#50575e; font-size:12px; }
                .wcfh-panel .wcfh-panel-row { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-bottom:8px; }
                .wcfh-dest-group { display:inline-flex; gap:6px; }
                .wcfh-dest input { position:absolute; opacity:0; pointer-events:none; }
                .wcfh-dest span { display:inline-block; padding:3px 10px; font-size:12px; line-height:1.5; border:1px solid #8c8f94; border-radius:4px; background:#fff; cursor:pointer; font-weight:500; }
                .wcfh-btn-row { display:grid; grid-template-columns:repeat(auto-fit,minmax(120px,1fr)); gap:6px; margin-bottom:8px; align-items:stretch; }
                .wcfh-btn-row.wcfh-btn-cols { grid-template-columns:repeat(2,minmax(0,1fr)); grid-template-rows:repeat(3,auto); grid-auto-flow:column; }
                .wcfh-btn-row .button { width:100%; text-align:center; box-sizing:border-box; white-space:normal; overflow-wrap:anywhere; font-size:12px; line-height:1.3; min-height:30px; padding:4px 6px; display:flex; align-items:center; justify-content:center; margin:0; }
                .wcfh-dest input:checked + span { background:#0d4a2a; border-color:#0d4a2a; color:#fff; }
                .wcfh-dest input:focus-visible + span { outline:2px solid #2271b1; outline-offset:2px; }
                .wcfh-note-modal { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:100000; align-items:center; justify-content:center; }
                .wcfh-note-modal.open { display:flex; }
                .wcfh-note-modal .wcfh-note-box { background:#fff; border-radius:6px; padding:16px 18px; width:min(480px,92vw); box-shadow:0 8px 30px rgba(0,0,0,.3); }
                .wcfh-note-modal textarea { width:100%; }
                .wcfh-dhl-linked-numbers { display:flex; flex-wrap:wrap; align-items:center; gap:4px; margin-bottom:4px; }
                .wcfh-dhl-linked-numbers[hidden] { display:none; }
                .wcfh-dhl-number { display:inline-flex; align-items:center; gap:4px; padding:2px 6px; border-radius:3px; font-size:11px; line-height:1.4; }
                .wcfh-dhl-number-tracking { background:#2563eb; color:#fff; }
                .wcfh-dhl-number-waybill { background:#fff; color:#174ea6; border:1px solid #a8c7fa; padding-top:1px; padding-bottom:1px; }
                .wcfh-dhl-number-missing { background:#f6f7f7; color:#646970; border:1px solid #c3c4c7; }
                .wcfh-dhl-number a { color:inherit; text-decoration:underline; }
                .wcfh-dhl-manual-flag { display:inline-block; padding:1px 4px; border-radius:8px; background:#fef3c7; color:#92400e; border:1px solid #f59e0b; font-size:9px; font-weight:600; line-height:1.4; }
                .wcfh-remove-dhl-btn { opacity:.72; transition:opacity .15s ease; }
                .wcfh-dhl-number:hover .wcfh-remove-dhl-btn, .wcfh-remove-dhl-btn:hover, .wcfh-remove-dhl-btn:focus-visible { opacity:1; }
                .wcfh-hub-note { display:block; width:100%; height:26px; min-height:26px; margin:2px 0 4px; box-sizing:border-box; font-size:11px !important; }
                .wcfh-manual-dhl-link { display:grid; grid-template-columns:minmax(110px,1fr) minmax(72px,.62fr) auto; align-items:end; gap:4px; margin:4px 0 6px; }
                .wcfh-manual-dhl-link[hidden] { display:none; }
                .wcfh-manual-dhl-link label { min-width:0; font-size:10px; font-weight:600; color:#3c434a; }
                .wcfh-manual-dhl-link input { display:block; width:100%; min-height:26px !important; margin-top:2px; box-sizing:border-box; font-size:11px !important; }
                .wcfh-manual-dhl-link-actions { display:flex; align-items:flex-end; }
                .wcfh-manual-dhl-link-result { grid-column:1 / -1; min-height:13px; font-size:10px; color:#50575e; }
                .wcfh-today-labelled > th, .wcfh-today-labelled > td { background:#fde4e2 !important; }
                .wcfh-today-labelled.wcfh-today-alt > th, .wcfh-today-labelled.wcfh-today-alt > td { background:#f9cbc8 !important; }
                .wcfh-today-labelled > th.check-column { box-shadow:inset 4px 0 0 #d93025; }
                .wcfh-order-row.wcfh-st-dhl > th, .wcfh-order-row.wcfh-st-dhl > td { background:#dbeafe !important; }
                .wcfh-order-row.wcfh-st-dhl.wcfh-dhl-alt > th, .wcfh-order-row.wcfh-st-dhl.wcfh-dhl-alt > td { background:#bfdbfe !important; }
                .wcfh-order-row.wcfh-st-today > th, .wcfh-order-row.wcfh-st-today > td { background:#e9d5ff !important; }
                .wcfh-order-row.wcfh-st-today.wcfh-delivery-today-alt > th, .wcfh-order-row.wcfh-st-today.wcfh-delivery-today-alt > td { background:#ddc4f5 !important; }
                .wcfh-order-row.wcfh-st-delivered > th, .wcfh-order-row.wcfh-st-delivered > td { background:#c4a3e8 !important; }
                .wcfh-order-row.wcfh-st-delivered.wcfh-delivered-alt > th, .wcfh-order-row.wcfh-st-delivered.wcfh-delivered-alt > td { background:#d3b8ef !important; }
                .wcfh-order-row.wcfh-st-delivered > th.check-column { box-shadow:inset 4px 0 0 #6b21a8; }
                .wcfh-order-row.wcfh-st-today > th.check-column { box-shadow:inset 4px 0 0 #7e22ce; }
                .wcfh-order-row.wcfh-st-dhl > th.check-column { box-shadow:inset 4px 0 0 #2563eb; }
                .wcfh-order-row.wcfh-today-labelled > th, .wcfh-order-row.wcfh-today-labelled > td { background:#fde4e2 !important; }
                .wcfh-order-row.wcfh-today-labelled.wcfh-today-alt > th, .wcfh-order-row.wcfh-today-labelled.wcfh-today-alt > td { background:#f9cbc8 !important; }
                .wcfh-order-row.wcfh-today-labelled > th.check-column { box-shadow:inset 4px 0 0 #d93025; }
                .wcfh-unpin-row { display:none !important; margin-top:4px !important; }
                .wcfh-today-labelled .wcfh-unpin-row { display:inline-block !important; }
                .wcfh-dn-line.wcfh-dn-off { opacity:.5; text-decoration:line-through; }
                .wcfh-despatch-strip { background:#fffbe6; border:1px solid #e0a800; border-radius:4px; padding:10px 14px; margin:0 0 12px; display:flex; flex-wrap:wrap; align-items:center; gap:10px; }
            </style>
            <div class="wcfh-panels">
                <div class="wcfh-panel">
                    <h2>1. Casafan Purchase Orders</h2>
                    <p class="wcfh-panel-desc">Email the selected orders to Casafan (next PO: <code><?php echo esc_html( $next_po ); ?></code>).</p>
                    <div class="wcfh-panel-row" style="align-items:flex-start;">
                        <label style="flex:1 1 100%;font-weight:600;">Custom delivery address
                            <textarea name="wcfh_casafan_custom_address" rows="2" style="display:block;width:100%;margin-top:4px;min-height:52px;resize:vertical;" placeholder="Leave blank to use the default delivery address from Settings"></textarea>
                        </label>
                        <button type="submit" name="wcfh_action" value="send_casafan_po" class="button button-secondary">
                            ✉️ Email Casafan PO (PO <?php echo esc_html( $next_po ); ?>)
                        </button>
                        <button type="submit" name="wcfh_action" value="preview_casafan_po" class="button" formtarget="_blank">
                            🖨️ Preview/Print Casafan PO
                        </button>
                        <?php if ( get_option( 'wcfh_dhl_refresh_token' ) ) : ?>
                            <a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_dhl_run_now&wcfh_return=hub' ), 'wcfh_dhl_run_now' ) ); ?>">📬 Check Casa Emails Now</a>
                            <a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_dhl_notif_now&wcfh_return=hub' ), 'wcfh_dhl_notif_now' ) ); ?>">🚚 Check DHL Tracking Emails Now</a>
                            <a class="button button-secondary" style="color:#b32d2e;border-color:#b32d2e;" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_dhl_reset_unassigned&wcfh_return=hub' ), 'wcfh_dhl_reset_unassigned' ) ); ?>" onclick="return confirm('Reset all unassigned DHL tracking? This permanently deletes every NOORDER row and clears its tracking/waybill data. Matched WooCommerce orders are not changed.');">🧹 Reset Hub Tracking</a>
                            <button type="button" class="button" id="wcfh-history-toggle" aria-expanded="false" aria-controls="wcfh-email-history">History</button>
                            <span class="description" style="margin-left:8px;">ℹ️ Casa emails are checked automatically every hour, Mon–Fri 8am–6pm. DHL notification emails are checked at 7:00am and 9:30am, Mon–Fri.</span>
                            <div id="wcfh-email-history" hidden style="flex:1 1 100%;"><?php echo wcfh_dhl_history_html(); ?></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="wcfh-panel">
                    <h2>2. APC Labels</h2>
                    <p class="wcfh-panel-desc">Book the selected orders with APC, then email the merged labels to despatch.</p>
                    <div class="wcfh-panel-row">
                        <strong>Send to:</strong>
                        <span class="wcfh-dest-group" role="radiogroup" aria-label="APC collection location and despatch destination">
                            <?php foreach ( array( 'loc1', 'loc2' ) as $index => $location_key ) :
                                $location = wcfh_get_apc_location_config( $location_key );
                            ?>
                                <label class="wcfh-dest">
                                    <input type="radio" name="wcfh_apc_location" class="wcfh-dest-radio" value="<?php echo esc_attr( $location['key'] ); ?>" <?php checked( $index, 0 ); ?>>
                                    <span>📍 <?php echo esc_html( trim( preg_replace( '/\s*despatch\s*/i', ' ', $location['name'] ) ) ); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </span>
                    </div>
                    <div class="wcfh-btn-row wcfh-btn-cols">
                        <button type="submit" name="wcfh_action" value="create_apc" class="button button-primary">
                            🚚 Create APC Labels
                        </button>
                        <button type="submit" id="wcfh-preview-apc-labels-btn" name="wcfh_action" value="preview_apc_labels" class="button">
                            🖨️ Preview/Print Labels
                        </button>
                        <button type="submit" id="wcfh-email-apc-labels-btn" name="wcfh_action" value="email_apc_labels" class="button button-secondary">
                            ✉ Email Selected Labels (1 PDF)
                        </button>
                        <button type="submit" name="wcfh_action" value="create_manifest" class="button button-primary">
                            📑 Create Manifest
                        </button>
                        <button type="submit" name="wcfh_action" value="preview_manifest" class="button" formtarget="_blank">
                            🖨️ Preview Manifest
                        </button>
                        <button type="submit" name="wcfh_action" value="email_manifest" class="button">
                            ✉ Email Manifest
                        </button>
                    </div>
                    <div class="wcfh-panel-row">
                        <strong>APC manifest PDF:</strong>
                        <input type="file" name="wcfh_apc_manifest_pdf" accept="application/pdf,.pdf">
                        <button type="submit" name="wcfh_action" value="email_apc_manifest_pdf" class="button button-primary">
                            ✉ Email APC Manifest PDF
                        </button>
                        <span class="description">Download the manifest from Hypaship (includes manual additions) and send that instead.</span>
                    </div>
                </div>

                <div class="wcfh-panel">
                    <h2>3. Delivery Notes</h2>
                    <p class="wcfh-panel-desc">Tick items and quantities in the table for partial shipments, then email or preview the notes.</p>
                    <div class="wcfh-panel-row">
                        <strong>Send to:</strong>
                        <span class="wcfh-dest-group" role="radiogroup" aria-label="Despatch email destination">
                            <?php foreach ( array( 'loc1', 'loc2' ) as $index => $location_key ) :
                                $location = wcfh_get_apc_location_config( $location_key );
                            ?>
                                <label class="wcfh-dest">
                                    <input type="radio" name="wcfh_despatch_target" class="wcfh-dest-radio" value="<?php echo esc_attr( $location['key'] ); ?>" <?php checked( $index, 0 ); ?>>
                                    <span>📍 <?php echo esc_html( trim( preg_replace( '/\s*despatch\s*/i', ' ', $location['name'] ) ) ); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </span>
                    </div>
                    <div class="wcfh-btn-row">
                        <button type="submit" name="wcfh_action" value="email_delivery_notes" class="button">
                            📋 Email Delivery Notes (1 PDF)
                        </button>
                        <button type="submit" name="wcfh_action" value="download_delivery_notes" class="button" formtarget="_blank">
                            🖨️ Preview/Print Delivery Notes
                        </button>
                    </div>
                    <div class="wcfh-btn-row">
                        <button type="submit" name="wcfh_action" value="complete_selected" class="button" onclick="return confirm('Mark the selected orders as Complete and email tracking to customers?');" title="Sets selected orders to Complete, emails tracking to the customer, tags Actions history and adds an order note">
                            ✅ Complete Selected Orders
                        </button>
                    </div>
                </div>
            </div>
            <!-- Shared despatch email options (used by the APC Labels and Delivery Notes emails) -->
            <div class="wcfh-despatch-strip">
                <strong>Covering email note (for PO order or despatch):</strong>
                <textarea name="wcfh_special_comments" rows="2" style="flex:1 1 480px;min-width:300px;max-width:100%;" placeholder="Special comments for the PO order or despatch (added to the covering email)" aria-label="Special comments for PO order or despatch email"></textarea>
                <?php $cc_preview = wcfh_sanitize_email_list( get_option( 'wcfh_despatch_cc_emails', '' ) ); ?>
                <?php $po_cc_preview = wcfh_sanitize_email_list( get_option( 'wcfh_casafan_cc_emails', '' ) ); ?>
                <span style="font-size:12px;color:#50575e;">PO Cc: <?php echo $po_cc_preview !== '' ? esc_html( $po_cc_preview ) : 'none'; ?> | Despatch Cc: <?php echo $cc_preview !== '' ? esc_html( $cc_preview ) : 'none'; ?>.</span>
            </div>

            <!-- Live Search & Filter Toolbar -->
            <div style="width: 100%; box-sizing: border-box; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; background: #fff; border: 1px solid #ccd0d4; padding: 8px 12px; margin: 10px 0 12px; border-radius: 4px;">
                <div style="flex: 1 1 260px;">
                    <label for="wcfh-search-input" class="screen-reader-text">Search orders</label>
                    <input type="search"
                           id="wcfh-search-input"
                           placeholder="<?php echo $current_view === 'today_labels' ? '🔍 Search processed labels from the last 12 months...' : '🔍 Search Order #, Customer Name, Postcode, or SKU...'; ?>"
                           value="<?php echo esc_attr( $server_search ); ?>"
                           style="width: 100%;" />
                </div>
                <button type="button" id="wcfh-search-all-btn" class="button button-primary"><?php echo $current_view === 'today_labels' ? 'Search 12 Months' : 'Search All Orders'; ?></button>

                <div>
                    <label for="wcfh-filter-fulfillment" style="font-weight: 600; margin-right: 4px;">Fulfillment:</label>
                    <select id="wcfh-filter-fulfillment">
                        <option value="all">All Fulfillment States</option>
                        <?php foreach ( wcfh_get_fulfillment_statuses() as $fs_key => $fs_label ) : ?>
                            <option value="<?php echo esc_attr( $fs_key ); ?>"><?php echo esc_html( $fs_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="wcfh-filter-wc-status" style="font-weight: 600; margin-right: 4px;">WC Status:</label>
                    <select id="wcfh-filter-wc-status">
                        <option value="all">All Loaded Statuses</option>
                        <option value="processing">Processing</option>
                        <option value="completed">Completed</option>
                        <option value="on-hold">On-Hold</option>
                    </select>
                </div>

                <div>
                    <label for="wcfh-filter-label-date" style="font-weight: 600; margin-right: 4px;">Label date:</label>
                    <input type="date" id="wcfh-filter-label-date" title="Show only orders whose APC label was created on this date">
                </div>

                <div>
                    <button type="button" id="wcfh-clear-filters" class="button">Clear Filters</button>
                    <button type="button" id="wcfh-sync-apc-btn" class="button" style="margin-left: 4px;">🔄 Sync APC Statuses</button>
                </div>
                <div class="alignright" style="margin-left: auto; line-height: 28px; color: #555;">
                    Showing <strong id="wcfh-visible-count"><?php echo count( $orders ); ?></strong> of <strong id="wcfh-loaded-count"><?php echo count( $orders ); ?></strong> loaded orders
                </div>
            </div>

            <?php $pin_add_url = wp_nonce_url( $view_page_url, 'wcfh_pin_add' ) . '&wcfh_pin_add='; ?>
            <p style="margin:0 0 8px;display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                <span style="display:inline-block;width:12px;height:12px;background:#c8e8d2;border-left:4px solid #1e8e3e;"></span>
                <span><strong id="wcfh-pinned-count"><?php echo esc_html( count( $pinned_ids ) ); ?></strong> pinned order(s) at the top.</span>
                <button type="button" class="button button-small" id="wcfh-pin-select-all">Select all pinned</button>
                <button type="button" class="button button-small" id="wcfh-pin-add-ticked" data-url="<?php echo esc_url( $pin_add_url ); ?>">Add ticked orders to list</button>
                <input type="text" id="wcfh-pin-add-input" placeholder="Order # to add" size="14" style="height:24px;min-height:0;">
                <button type="button" class="button button-small" id="wcfh-pin-add-btn" data-url="<?php echo esc_url( $pin_add_url ); ?>">Add</button>
                <button type="button" class="button button-small" id="wcfh-pin-remove-ticked">Remove from pinned</button>
                <?php if ( ! empty( $pinned_ids ) ) : ?>
                    <a class="button button-small" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'wcfh_clear_pinned', '1', $view_page_url ), 'wcfh_clear_pinned' ) ); ?>">Clear today's list</a>
                <?php endif; ?>
            </p>
            <div id="wcfh-scroll-top" style="overflow-x:auto;overflow-y:hidden;height:16px;"><div style="height:1px;"></div></div>
            <div id="wcfh-scroll-main" style="overflow-x:auto;">
            <style>
                .wcfh-orders-table th, .wcfh-orders-table td { padding:5px 6px; font-size:12px; line-height:1.35; }
                .wcfh-orders-table thead th { font-size:12px; }
                .wcfh-orders-table td input[type="text"], .wcfh-orders-table td input[type="number"], .wcfh-orders-table td textarea { font-size:12px; line-height:1.3; min-height:26px; padding:2px 5px; }
                .wcfh-orders-table td textarea { min-height:44px; }
                .wcfh-orders-table td .button { font-size:11px; min-height:24px; line-height:1.8; padding:0 6px; }
                .wcfh-orders-table td input.wcfh-compact-input { width:100%; min-width:0; box-sizing:border-box; padding:2px 3px; }
                .wcfh-orders-table td input.wcfh-dn-qty { width:32px !important; min-width:32px; padding:2px; }
                .wcfh-orders-table td input.wcfh-box-input { width:34px !important; min-width:34px; padding:2px; box-sizing:border-box; }
                .wcfh-orders-table td input[name^="parcel_weight"] { width:42px !important; min-width:42px; padding:2px; box-sizing:border-box; }
                .wcfh-orders-table .wcfh-label-date-cell,
                .wcfh-orders-table .wcfh-dhl-ship-date-cell { white-space:normal; overflow-wrap:anywhere; text-align:center; }
                .wcfh-sort-header { padding:0 !important; }
                .wcfh-sort-button { position:relative; display:block; width:100%; min-width:0; min-height:28px; padding:0 9px 0 2px; border:0; background:transparent; color:inherit; font:inherit; font-size:11px; font-weight:600; line-height:1.2; text-align:left; white-space:normal; overflow-wrap:anywhere; cursor:pointer; }
                .wcfh-sort-button:focus-visible { outline:2px solid #2271b1; outline-offset:-2px; }
                .wcfh-sort-indicator { position:absolute; top:2px; right:1px; color:#646970; font-size:9px; }
            </style>
            <?php if ( $search_capped ) : ?>
                <p style="margin:8px 0;">Showing the first <?php echo (int) $search_cap; ?> of <?php echo (int) $search_total; ?> matches. <a href="<?php echo esc_url( add_query_arg( array( 's_order' => $server_search, 'show_all' => 1 ), $view_page_url ) ); ?>">Show all <?php echo (int) $search_total; ?></a> or refine your search.</p>
            <?php endif; ?>
            <table class="wp-list-table widefat fixed striped table-view-list wcfh-orders-table" style="min-width:1200px;">
                <thead>
                    <tr>
                        <td id="cb" class="manage-column column-cb check-column">
                            <input id="cb-select-all-1" type="checkbox">
                        </td>
                        <th class="wcfh-sort-header" style="width:45px;" data-sort-key="sortOrder"><button type="button" class="wcfh-sort-button">Order No.<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th class="wcfh-sort-header" style="width:42px;" data-sort-key="sortDate"><button type="button" class="wcfh-sort-button">Date<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th style="width: 115px;">Customer, Postcode &amp; Phone</th>
                        <th style="width: 270px;">Items &amp; SKUs<br><span style="font-weight:normal;font-size:11px;color:#50575e;">Untick an item (back order) to leave it off the delivery note; lower the qty for part shipments.</span></th>
                        <th style="width: 125px;">Label Instructions</th>
                        <th class="wcfh-sort-header" style="width:42px;" data-sort-key="sortPo"><button type="button" class="wcfh-sort-button">Casafan PO<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th class="wcfh-sort-header" style="width:60px;" data-sort-key="sortXero"><button type="button" class="wcfh-sort-button">Xero Inv<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th class="wcfh-sort-header" style="width:32px;" data-sort-key="sortCasa"><button type="button" class="wcfh-sort-button">Casa Inv<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th style="width: 34px;">Boxes</th>
                        <th style="width: 42px;">Total kg</th>
                        <th style="width: 55px;">Label Date</th>
                        <th class="wcfh-sort-header" style="width:35px;" data-sort-key="sortDhlDate"><button type="button" class="wcfh-sort-button">DHL Ship Date<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th class="wcfh-sort-header" style="width:65px;" data-sort-key="sortFulfillment"><button type="button" class="wcfh-sort-button">Fulfillment Status<span class="wcfh-sort-indicator">↕</span></button></th>
                        <th style="width: 230px;">Details/Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty( $orders ) ) : ?>
                        <tr>
                            <td colspan="15"><?php echo $current_view === 'today_labels' ? ( $server_search !== '' ? 'No processed labels matched your search in the last 12 months.' : 'No APC labels have been processed in the last two weeks.' ) : 'No orders found in this view.'; ?></td>
                        </tr>
                    <?php else : ?>
                        <?php $pinned_row_no = 0; $dhl_row_no = 0; $today_row_no = 0; foreach ( $orders as $order ) :
                            ob_start();
                            try {
                                if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) || ! method_exists( $order, 'get_edit_order_url' ) ) {
                                    ob_end_clean();
                                    continue;
                                }
                                $order_id     = $order->get_id();
                                $is_virtual_unassigned = (bool) $order->get_meta( '_wcfh_virtual_noorder' );
                                $display_order_number = wcfh_dhl_display_order_number( $order );
                                $items_html   = array();
                                $skus_list    = array();
                                $total_qty    = 0;
                                $calc_weight  = 0;

                                $date_created = $order->get_date_created();
                                $date_display = $date_created ? $date_created->date( 'd M y' ) : '—';

                                $saved_xero = wcfh_get_order_invoice_number( $order );
                                $sent_po           = wcfh_format_casafan_po( $order->get_meta( '_casafan_po_number' ) );
                                if (
                                    ! $order->get_meta( '_wcfh_virtual_noorder' )
                                    && '' !== $sent_po
                                    && $sent_po !== (string) $order->get_meta( '_casafan_po_number' )
                                ) {
                                    $order->update_meta_data( '_casafan_po_number', $sent_po );
                                    $order->save();
                                }
                                $apc_consignment   = $order->get_meta( '_apc_consignment_number' );
                                $apc_order_id      = $order->get_meta( '_apc_order_id' );
                                $apc_location_key  = $order->get_meta( '_apc_location' ) ?: 'loc1';
                                $apc_location      = wcfh_get_apc_location_config( $apc_location_key );
                                $apc_labels_emailed_to = $order->get_meta( '_apc_labels_emailed_to' );
                                $dn_sent_to        = $order->get_meta( '_wcfh_dn_sent_to' );
                                $apc_cancelled_ref = $order->get_meta( '_apc_last_cancelled_consignment' );

                                $saved_instr     = $order->get_meta( '_apc_delivery_instructions' );
                                $default_instr   = $saved_instr !== '' ? $saved_instr : wcfh_build_delivery_instructions( $order );

                                $ship_draft    = json_decode( (string) $order->get_meta( '_wcfh_ship_draft' ), true );
                                $ship_draft    = is_array( $ship_draft ) ? $ship_draft : array();
                                                                foreach ( $order->get_items() as $item ) {
                                    if ( ! is_object( $item ) || ! method_exists( $item, 'get_product' ) ) {
                                        continue;
                                    }
                                    $product = $item->get_product();
                                    $sku     = ( $product && method_exists( $product, 'get_sku' ) && $product->get_sku() ) ? $product->get_sku() : 'NO-SKU';
                                    $qty     = max( 1, (int) $item->get_quantity() );
                                    $total_qty += $qty;

                                    $unit_w = ( $product && method_exists( $product, 'get_weight' ) && (float) $product->get_weight() > 0 ) ? (float) $product->get_weight() : $default_unit_w;
                                    $calc_weight += ( $unit_w * $qty );

                                    $skus_list[]  = $sku;
                                    $item_id = (int) $item->get_id();
                                    $saved_line = isset( $ship_draft['items'][ $item_id ] ) && is_array( $ship_draft['items'][ $item_id ] ) ? $ship_draft['items'][ $item_id ] : array();
                                    $line_on    = ! isset( $saved_line['include'] ) || ! empty( $saved_line['include'] );
                                    $line_qty   = isset( $saved_line['qty'] ) ? min( $qty, max( 1, (int) $saved_line['qty'] ) ) : $qty;
                                    $line_note     = (string) $item->get_meta( '_wcfh_dn_item_note' );
                                    $note_btn_html = '<button type="button" class="button button-small wcfh-dn-note-btn" data-order="' . esc_attr( $display_order_number ) . '" title="Note against this product (printed under it on the delivery note and saved)">📝 ' . ( $line_note !== '' ? 'Note ✓' : 'Note' ) . '</button>';
                                    $note_field_html = '<textarea name="dn_item_note[' . (int) $order_id . '][' . $item_id . ']" class="wcfh-dn-note-field" style="display:none;">' . esc_textarea( $line_note ) . '</textarea>'
                                        . '<span class="wcfh-dn-note-display" style="' . ( $line_note === '' ? 'display:none;' : '' ) . 'background:#fff6d6;border-left:4px solid #e0a800;padding:4px 8px;margin-top:4px;font-size:12px;white-space:pre-wrap;"><strong>Note:</strong> <span>' . esc_html( $line_note ) . '</span></span>';
                                    $items_html[] = sprintf(
                                        '<label class="wcfh-dn-line%10$s" style="display:flex;align-items:flex-start;gap:6px;margin:2px 0;"><span style="flex:none;display:flex;flex-direction:column;align-items:flex-start;gap:4px;"><span style="display:flex;align-items:center;gap:6px;"><input type="checkbox" class="wcfh-dn-include" style="flex:none;" name="dn_items[%1$d][%2$d][include]" value="1" %8$s> <input type="number" name="dn_items[%1$d][%2$d][qty]" value="%9$d" min="1" max="%3$d" data-unit-weight="%6$s" class="wcfh-dn-qty" style="flex:none;width:32px;min-height:0;height:24px;line-height:1;padding:0 2px;" aria-label="Delivery note quantity"></span>%7$s</span> <span style="min-width:0;overflow-wrap:anywhere;">%4$s <code>[%5$s]</code>%11$s</span></label>',
                                        (int) $order_id,
                                        $item_id,
                                        $qty,
                                        esc_html( $item->get_name() ),
                                        esc_html( $sku ),
                                        esc_attr( $unit_w ),
                                        $note_btn_html,
                                        $line_on ? 'checked' : '',
                                        $line_qty,
                                        $line_on ? '' : ' wcfh-dn-off',
                                        $note_field_html
                                    );
                                }

                                $default_boxes = max( 1, $total_qty );
                                if ( $calc_weight <= 0 ) {
                                    $calc_weight = $default_boxes * $default_unit_w;
                                }
                                if ( ! empty( $ship_draft['boxes'] ) ) {
                                    $default_boxes = min( 50, max( 1, (int) $ship_draft['boxes'] ) );
                                }
                                if ( ! empty( $ship_draft['weight'] ) && (float) $ship_draft['weight'] > 0 ) {
                                    $calc_weight = (float) $ship_draft['weight'];
                                }

                                $customer_name = $order->get_meta( '_wcfh_temporary_casa_shipment' )
                                    ? 'No matching order found'
                                    : ( $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name() );
                                $postcode      = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
                                $wc_status     = strtolower( (string) $order->get_status() );

                                $fulfillment_status = wcfh_get_order_fulfillment_status( $order );
                                $dhl_tracking_display = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
                                $dhl_resolved_display = wcfh_dhl_tracked_row_for_identifier( $dhl_tracking_display );
                                if ( ! empty( $dhl_resolved_display['number'] ) ) {
                                    $dhl_tracking_display = (string) $dhl_resolved_display['number'];
                                }
                                $label_date_ts      = ( $apc_consignment || $apc_order_id ) ? wcfh_processed_label_timestamp( $order ) : 0;
                                $casa_inv           = (string) $order->get_meta( '_wcfh_casa_invoice' );
                                $casa_pi            = (string) $order->get_meta( '_wcfh_casa_proforma' );
                                $casa_bo            = (string) $order->get_meta( '_wcfh_casa_backorder' );
                                $dhl_ship_date      = (string) $order->get_meta( '_wcfh_dhl_ship_date' );
                                if ( '' === $dhl_ship_date && '' !== (string) $order->get_meta( '_wcfh_dhl_tracking' ) ) {
                                    $dhl_ship_date = wcfh_dhl_ship_date_for_number( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
                                }
                                $dhl_delivery_date = (string) $order->get_meta( '_wcfh_dhl_delivery_date' );
                                if ( '' === $dhl_delivery_date && '' !== $dhl_tracking_display ) {
                                    $resolved_delivery = wcfh_dhl_tracked_row_for_identifier( $dhl_tracking_display );
                                    $dhl_delivery_date = (string) ( $resolved_delivery['row']['delivery_date'] ?? '' );
                                }
                        ?>
                            <tr class="wcfh-order-row<?php
                                // Traffic light: red = selected, light amber = APC label, dark amber = + delivery note, green = completed.
                                $delivery_tag = wcfh_dhl_delivery_tag( $order );
                                if ( wcfh_dhl_order_is_delivered( $order ) || ( $delivery_tag && 'unconfirmed' === $delivery_tag[0] ) ) {
                                    echo ' wcfh-st-delivered';
                                } elseif ( $delivery_tag && in_array( $delivery_tag[0], array( 'today', 'later' ), true ) ) {
                                    echo ' wcfh-st-today';
                                    if ( ! in_array( (int) $order_id, $pinned_ids, true ) ) {
                                        echo ( $today_row_no++ % 2 ) ? ' wcfh-delivery-today-alt' : '';
                                    }
                                } elseif ( $wc_status === 'completed' ) {
                                    echo ' wcfh-st-done';
                                } elseif ( 'dhl_shipped' === $fulfillment_status || '' !== (string) $order->get_meta( '_wcfh_dhl_tracking' ) ) {
                                    echo ' wcfh-st-dhl';
                                    if ( ! in_array( (int) $order_id, $pinned_ids, true ) ) {
                                        echo ( $dhl_row_no++ % 2 ) ? ' wcfh-dhl-alt' : '';
                                    }
                                } elseif ( ( $apc_consignment || $apc_order_id ) && $dn_sent_to ) {
                                    echo ' wcfh-st-dn';
                                } elseif ( $apc_consignment || $apc_order_id ) {
                                    echo ' wcfh-st-label';
                                }
                                if ( in_array( (int) $order_id, $pinned_ids, true ) ) {
                                    echo ' wcfh-today-labelled' . ( ( $pinned_row_no++ % 2 ) ? ' wcfh-today-alt' : '' );
                                }
                            ?>"
                                data-refs="<?php echo esc_attr( strtolower( implode( ' ', array_filter( array( $order->get_meta( '_apc_consignment_number' ), $order->get_meta( '_apc_order_id' ), $order->get_meta( '_casafan_po_number' ), wcfh_get_order_invoice_number( $order ), $order->get_meta( '_wcfh_dhl_tracking' ), $order->get_meta( '_wcfh_dhl_waybill' ) ) ) ) ) ); ?>"
                                data-order-number="<?php echo esc_attr( strtolower( (string) $display_order_number ) ); ?>"
                                data-customer="<?php echo esc_attr( strtolower( (string) $customer_name ) ); ?>"
                                data-extra="<?php echo esc_attr( strtolower( implode( ' ', array_filter( array( $order->get_formatted_billing_full_name(), $order->get_billing_company(), $order->get_shipping_company(), $order->get_billing_email(), $order->get_billing_phone(), $order->get_billing_postcode(), $order->get_billing_address_1(), $order->get_shipping_address_1() ) ) ) ) ); ?>"
                                data-postcode="<?php echo esc_attr( strtolower( (string) $postcode ) ); ?>"
                                data-skus="<?php echo esc_attr( strtolower( implode( ' ', $skus_list ) ) ); ?>"
                                data-wc-status="<?php echo esc_attr( $wc_status ); ?>"
                                data-label-date="<?php echo esc_attr( $label_date_ts ? wp_date( 'Y-m-d', $label_date_ts ) : '' ); ?>"
                                data-sort-order="<?php echo esc_attr( (string) $display_order_number ); ?>"
                                data-sort-date="<?php echo esc_attr( $date_created ? $date_created->format( 'Y-m-d' ) : '' ); ?>"
                                data-sort-po="<?php echo esc_attr( (string) $sent_po ); ?>"
                                data-sort-xero="<?php echo esc_attr( (string) $saved_xero ); ?>"
                                data-sort-casa="<?php echo esc_attr( $casa_inv ); ?>"
                                data-sort-dhl-date="<?php echo esc_attr( $dhl_ship_date ); ?>"
                                data-sort-delivery-date="<?php echo esc_attr( $dhl_delivery_date ); ?>"
                                data-sort-fulfillment="<?php echo esc_attr( wcfh_get_fulfillment_statuses()[ $fulfillment_status ] ?? $fulfillment_status ); ?>"
                                data-fulfillment-status="<?php echo esc_attr( $fulfillment_status ); ?>">
                                <th scope="row" class="check-column">
                                    <input type="checkbox" name="order_ids[]" value="<?php echo esc_attr( $order_id ); ?>" <?php checked( in_array( (int) $order_id, $selected_ids, true ) ); ?><?php disabled( $is_virtual_unassigned ); ?>>
                                </th>
                                <td>
                                    <?php if ( $is_virtual_unassigned ) : ?>
                                        <strong><?php echo esc_html( $display_order_number ); ?></strong>
                                    <?php else : ?>
                                        <a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>" target="_blank">
                                            <strong><?php echo esc_html( $display_order_number ); ?></strong>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $order->get_meta( '_wcfh_temporary_casa_shipment' ) && '' !== (string) $order->get_meta( '_wcfh_dhl_tracking' ) ) : ?>
                                        <button type="button"
                                                class="button button-small wcfh-reassign-dhl-btn"
                                                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                data-order-number="<?php echo esc_attr( $display_order_number ); ?>"
                                                data-tracking="<?php echo esc_attr( $order->get_meta( '_wcfh_dhl_tracking' ) ); ?>"
                                                data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_reassign_dhl_' . $order_id ) ); ?>"
                                                style="min-height:22px;line-height:1;padding:2px 6px;margin-left:4px;font-size:10px;"
                                                title="Assign this DHL shipment to a WooCommerce order">
                                            ↪ Assign Order
                                        </button>
                                    <?php endif; ?><br>
                                    <?php if ( $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) : ?>
                                        <button type="button"
                                                class="button button-small wcfh-archive-order-btn"
                                                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                data-order-number="<?php echo esc_attr( $display_order_number ); ?>"
                                                data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_archive_order_' . $order_id ) ); ?>"
                                                style="min-height:22px;line-height:1;padding:2px 6px;margin:3px 0 0 4px;font-size:10px;"
                                                title="Archive this order from the Hub">
                                            📦 Archive
                                        </button>
                                    <?php endif; ?>
                                    <span class="wcfh-wc-status-label" style="font-size:11px; color:#666; text-transform:capitalize;"><?php echo esc_html( $order->get_status() ); ?></span>
                                    <br><button type="button" class="button button-small wcfh-unpin-row">Remove from pinned</button>
                                </td>
                                <td><?php echo esc_html( $date_display ); ?></td>
                                <td>
                                    <strong><?php echo esc_html( $customer_name ); ?></strong><br>
                                    <span style="color: #555;"><?php echo esc_html( $postcode ); ?></span>
                                    <?php $contact_phone = wcfh_get_apc_contact_phone( $order, false ); ?>
                                    <?php if ( $contact_phone !== '' ) : ?><br><span style="color: #555;">📞 <?php echo esc_html( $contact_phone ); ?></span><?php endif; ?>
                                </td>
                                <td>
                                    <?php echo implode( '<br>', $items_html ); ?>
                                </td>
                                <td>
                                    <textarea name="delivery_instructions[<?php echo esc_attr( $order_id ); ?>]"
                                              rows="2"
                                              style="width: 100%; font-size: 12px;"
                                              title="Sent to APC Delivery Instructions box on label"><?php echo esc_textarea( $default_instr ); ?></textarea>
                                </td>
                                <td class="wcfh-po-cell">
                                    <input type="text"
                                           name="po_number[<?php echo esc_attr( $order_id ); ?>]"
                                           class="wcfh-compact-input"
                                           value="<?php echo esc_attr( $sent_po ); ?>"
                                           placeholder="e.g. 2952"
                                           style="width: 100%;" />
                                </td>
                                <td>
                                    <input type="text"
                                           name="xero_invoice[<?php echo esc_attr( $order_id ); ?>]"
                                           class="wcfh-compact-input"
                                           value="<?php echo esc_attr( $saved_xero ); ?>"
                                           placeholder="e.g. 6534"
                                           style="width: 100%;" />
                                </td>
                                <td class="wcfh-casa-invoice-cell">
                                    <span class="wcfh-casa-invoice-value"><?php echo '' !== $casa_inv ? esc_html( $casa_inv ) : '—'; ?></span><?php if ( '' !== $casa_pi ) { echo '<br><span style="font-size:11px;color:#50575e;">PI ' . esc_html( $casa_pi ) . '</span>'; } if ( '' !== $casa_bo ) { echo '<br><span style="font-size:11px;color:#b32d2e;">Back order: ' . esc_html( $casa_bo ) . '</span>'; } ?>
                                </td>
                                <td>
                                    <input type="number"
                                           name="parcel_count[<?php echo esc_attr( $order_id ); ?>]"
                                           value="<?php echo esc_attr( $default_boxes ); ?>"
                                           min="1"
                                           max="50"
                                           class="wcfh-box-input"
                                           data-unit-weight="<?php echo esc_attr( $default_unit_w ); ?>"
                                           data-target-weight="wcfh-weight-<?php echo esc_attr( $order_id ); ?>"
                                           style="width: 100%;"
                                           title="Number of boxes/labels for this shipment" />
                                </td>
                                <td>
                                    <input type="number"
                                           step="0.5"
                                           min="0.5"
                                           id="wcfh-weight-<?php echo esc_attr( $order_id ); ?>"
                                           name="parcel_weight[<?php echo esc_attr( $order_id ); ?>]"
                                           value="<?php echo esc_attr( $calc_weight ); ?>"
                                           style="width: 100%;"
                                           title="Total shipment weight in kg (defaults to 8kg per item)" />
                                </td>
                                <td class="wcfh-label-date-cell"><?php echo $label_date_ts ? esc_html( wp_date( 'd M y', $label_date_ts ) ) : '—'; ?></td>
                                <td class="wcfh-dhl-ship-date-cell"><?php $dhl_ship_dt = DateTime::createFromFormat( '!Y-m-d', $dhl_ship_date, wp_timezone() ); echo $dhl_ship_dt ? esc_html( $dhl_ship_dt->format( 'd M y' ) ) : '—'; ?></td>
                                <td class="wcfh-fulfillment-flag-cell">
                                    <?php if ( $delivery_tag ) : ?>
                                        <span class="wcfh-fulfillment-flag wcfh-delivery-tag" style="display:inline-block;background:<?php echo 'unconfirmed' === $delivery_tag[0] ? '#b45309' : '#7e22ce'; ?>;color:#fff;padding:4px 8px;border-radius:12px;font-size:11px;font-weight:600;line-height:1.3;">🚚 <?php echo esc_html( $delivery_tag[1] ); ?></span>
                                    <?php else : ?>
                                        <?php echo wcfh_get_fulfillment_flag_html( $fulfillment_status ); ?>
                                    <?php endif; ?>
                                </td>
                                <td class="wcfh-status-cell">
                                    <?php
                                        $dhl_tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
                                        $dhl_waybill = trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) );
                                        $dhl_resolved = '' !== $dhl_tracking ? wcfh_dhl_tracked_row_for_identifier( $dhl_tracking ) : array( 'row' => array() );
                                        $dhl_waybill_ambiguous = ! empty( $dhl_resolved['row']['waybill_ambiguous'] ) && '' === $dhl_waybill;
                                        $dhl_number_candidates = array_values( array_unique( array_filter( array_merge(
                                            array( $dhl_tracking_display, $dhl_tracking, $dhl_waybill, (string) ( $dhl_resolved['number'] ?? '' ) ),
                                            (array) ( $dhl_resolved['row']['aliases'] ?? array() ),
                                            array_filter( array( (string) ( $dhl_resolved['row']['waybill'] ?? '' ) ) )
                                        ) ) ) );
                                        $dhl_tracking_candidates = array_values( array_filter( $dhl_number_candidates, function ( $candidate ) {
                                            $candidate = preg_replace( '/[^A-Za-z0-9]/', '', (string) $candidate );
                                            return ctype_digit( $candidate ) && strlen( $candidate ) >= 12;
                                        } ) );
                                        $dhl_waybill_candidates = $dhl_waybill_ambiguous ? array() : array_values( array_filter( $dhl_number_candidates, function ( $candidate ) {
                                            $candidate = preg_replace( '/[^A-Za-z0-9]/', '', (string) $candidate );
                                            return ctype_digit( $candidate ) && strlen( $candidate ) >= 8 && strlen( $candidate ) <= 11;
                                        } ) );
                                        if ( ! empty( $dhl_tracking_candidates ) ) {
                                            usort( $dhl_tracking_candidates, function ( $a, $b ) {
                                                return strlen( (string) $b ) <=> strlen( (string) $a );
                                            } );
                                            $dhl_tracking = preg_replace( '/[^A-Za-z0-9]/', '', (string) $dhl_tracking_candidates[0] );
                                        } else {
                                            $dhl_tracking = '';
                                        }
                                        if ( ! empty( $dhl_waybill_candidates ) ) {
                                            $preferred_waybill = array_values( array_filter( $dhl_waybill_candidates, function ( $candidate ) use ( $dhl_tracking ) {
                                                return strlen( preg_replace( '/[^A-Za-z0-9]/', '', (string) $candidate ) ) >= 9
                                                    && wcfh_dhl_identifier_key( $candidate ) !== wcfh_dhl_identifier_key( $dhl_tracking );
                                            } ) );
                                            $selected_waybills = $preferred_waybill ?: $dhl_waybill_candidates;
                                            $dhl_waybill = preg_replace( '/[^A-Za-z0-9]/', '', (string) reset( $selected_waybills ) );
                                        } else {
                                            $dhl_waybill = '';
                                        }
                                        $stored_dhl_tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
                                        $dhl_is_linked       = '' !== $stored_dhl_tracking
                                            && '' !== $dhl_waybill
                                            && wcfh_dhl_identifier_key( $stored_dhl_tracking ) !== wcfh_dhl_identifier_key( $dhl_waybill );
                                        $has_dhl_reference = '' !== $dhl_tracking || '' !== $dhl_waybill;
                                        $dhl_manually_linked = (bool) $order->get_meta( '_wcfh_dhl_manually_linked' );
                                        $hub_note = wcfh_format_hub_note( $order->get_meta( '_wcfh_hub_internal_note' ) );
                                        $split_deliveries = function_exists( 'wcfh_dhl_split_deliveries_for_order' )
                                            ? wcfh_dhl_split_deliveries_for_order( $order )
                                            : array();
                                    ?>
                                    <label style="display:block;font-size:10px;font-weight:600;color:#3c434a;">Hub note (internal only)
                                        <input type="text"
                                               name="hub_note[<?php echo esc_attr( $order_id ); ?>]"
                                               class="wcfh-hub-note"
                                               value="<?php echo esc_attr( $hub_note ); ?>"
                                               placeholder="Internal Hub note — never sent to customer"
                                               title="Saved to the Hub only; never printed or sent to the customer">
                                    </label>
                                    <span class="wcfh-dhl-linked-numbers"<?php if ( ! $has_dhl_reference ) : ?> hidden<?php endif; ?>>
                                        <span class="wcfh-dhl-number wcfh-dhl-number-tracking<?php echo '' === $dhl_tracking ? ' wcfh-dhl-number-missing' : ''; ?>">
                                            <?php if ( '' !== $dhl_tracking ) : ?>
                                                <a class="wcfh-dhl-tracking-link" href="<?php echo esc_url( wcfh_dhl_track_url( $dhl_tracking ) ); ?>" target="_blank" rel="noopener noreferrer" title="Track this shipment on the DHL website"><?php echo esc_html( $dhl_tracking ); ?></a>
                                                <button type="button"
                                                        class="wcfh-remove-dhl-btn"
                                                        data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                        data-tracking="<?php echo esc_attr( $order->get_meta( '_wcfh_dhl_tracking' ) ); ?>"
                                                        data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_dhl_unlink_' . $order_id ) ); ?>"
                                                        style="border:0;background:transparent;color:#fff;font-size:13px;line-height:1;padding:0;margin:0;cursor:pointer;"
                                                        title="Remove DHL shipping information"
                                                        aria-label="Remove DHL shipping information">×</button>
                                            <?php else : ?>
                                                Tracking: Not found
                                            <?php endif; ?>
                                        </span>
                                        <span class="wcfh-dhl-number wcfh-dhl-number-waybill wcfh-dhl-waybill-badge<?php echo '' === $dhl_waybill || $dhl_waybill === $dhl_tracking ? ' wcfh-dhl-number-missing' : ''; ?>">
                                            <?php if ( '' !== $dhl_waybill && $dhl_waybill !== $dhl_tracking ) : ?>
                                                <a class="wcfh-dhl-waybill-link" href="<?php echo esc_url( wcfh_dhl_track_url( $dhl_waybill ) ); ?>" target="_blank" rel="noopener noreferrer" title="Track this waybill on the DHL website"><?php echo esc_html( $dhl_waybill ); ?></a>
                                                <button type="button"
                                                        class="wcfh-remove-dhl-btn"
                                                        data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                        data-tracking="<?php echo esc_attr( $order->get_meta( '_wcfh_dhl_tracking' ) ?: $dhl_waybill ); ?>"
                                                        data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_dhl_unlink_' . $order_id ) ); ?>"
                                                        style="border:0;background:transparent;color:#174ea6;font-size:13px;line-height:1;padding:0;margin:0;cursor:pointer;"
                                                        title="Remove DHL shipping information"
                                                        aria-label="Remove DHL shipping information">×</button>
                                            <?php else : ?>
                                                Waybill: Not found
                                            <?php endif; ?>
                                        </span>
                                        <?php if ( $dhl_is_linked && $dhl_manually_linked ) : ?>
                                            <span class="wcfh-dhl-manual-flag" title="Tracking and waybill linked manually">Manual</span>
                                        <?php endif; ?>
                                    </span>
                                    <?php foreach ( $split_deliveries as $split_delivery ) :
                                        $split_tracking = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $split_delivery['tracking'] ?? '' ) );
                                        $split_waybill = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $split_delivery['waybill'] ?? '' ) );
                                        $split_date = trim( (string) ( $split_delivery['delivery_date'] ?? '' ) );
                                        $split_label = 'split DHL';
                                        if ( '' !== $split_date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $split_date ) ) {
                                            $split_label .= ' ' . wp_date( 'j M Y', strtotime( $split_date . ' 12:00:00' ) );
                                        }
                                        ?>
                                        <span class="wcfh-dhl-reassignment-note" style="display:block; background:#fff6d6; color:#7a5200; border-left:3px solid #e0a800; padding:3px 6px; font-size:11px; margin:4px 0 0;">
                                            ↪ Merged <?php echo esc_html( $split_label ); ?>:
                                            <?php if ( '' !== $split_tracking ) : ?>
                                                <a href="<?php echo esc_url( wcfh_dhl_track_url( $split_tracking ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $split_tracking ); ?></a>
                                            <?php endif; ?>
                                            <?php if ( '' !== $split_waybill && wcfh_dhl_identifier_key( $split_waybill ) !== wcfh_dhl_identifier_key( $split_tracking ) ) : ?>
                                                / <a href="<?php echo esc_url( wcfh_dhl_track_url( $split_waybill ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $split_waybill ); ?></a>
                                            <?php endif; ?>
                                            <button type="button"
                                                    class="button button-small wcfh-unmerge-dhl-split"
                                                    data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                    data-tracking="<?php echo esc_attr( $split_tracking ); ?>"
                                                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_unmerge_dhl_split_' . $order_id ) ); ?>"
                                                    style="min-height:18px;line-height:1;padding:1px 5px;margin-left:6px;font-size:10px;color:#b32d2e;border-color:#b32d2e;">
                                                Unmerge
                                            </button>
                                        </span><br>
                                    <?php endforeach; ?>
                                    <div class="wcfh-manual-dhl-link"<?php echo $dhl_is_linked ? ' hidden' : ''; ?>>
                                        <label>
                                                    Tracking no.
                                                <input type="text"
                                                       class="wcfh-manual-dhl-tracking"
                                                       value="<?php echo esc_attr( $dhl_tracking ); ?>"
                                                       inputmode="text"
                                                       maxlength="20"
                                                       aria-label="DHL tracking number">
                                        </label>
                                        <label>
                                                    Waybill no.
                                                <input type="text"
                                                       class="wcfh-manual-dhl-waybill"
                                                       value="<?php echo esc_attr( $dhl_waybill ); ?>"
                                                       inputmode="numeric"
                                                       maxlength="12"
                                                       aria-label="DHL waybill number">
                                        </label>
                                        <div class="wcfh-manual-dhl-link-actions">
                                            <button type="button"
                                                    class="button button-primary button-small wcfh-save-manual-dhl-link"
                                                    data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_dhl_manual_link_' . $order_id ) ); ?>">
                                                Link
                                            </button>
                                        </div>
                                        <span class="wcfh-manual-dhl-link-result" role="status"></span>
                                    </div>
                                    <?php $dhl_reassignment_note = (string) $order->get_meta( '_wcfh_dhl_reassignment_note' ); if ( '' !== $dhl_reassignment_note ) : ?>
                                        <span class="wcfh-dhl-reassignment-note" style="display:inline-block; background:#fff6d6; color:#7a5200; border-left:3px solid #e0a800; padding:3px 6px; font-size:11px; margin-bottom:4px;">
                                            ↪ <?php echo esc_html( $dhl_reassignment_note ); ?>
                                        </span><br>
                                    <?php endif; ?>
                                    <?php if ( $sent_po ) : ?>
                                        <span style="display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:11px; margin-bottom:4px;">
                                            ✓ <?php echo esc_html( $sent_po ); ?>
                                        </span><br>
                                    <?php endif; ?>
                                    <?php foreach ( (array) $order->get_meta( '_wcfh_casafan_po_events' ) as $po_event ) : if ( ! empty( $po_event['po'] ) && ! empty( $po_event['placed_ts'] ) ) : ?>
                                        <span style="display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:11px; margin-bottom:4px;">
                                            <?php echo esc_html( wcfh_format_casafan_po( $po_event['po'] ) . ' placed ' . wp_date( 'jS M Y', (int) $po_event['placed_ts'] ) ); ?>
                                        </span><br>
                                    <?php endif; endforeach; ?>
                                    <?php if ( $order->get_meta( '_wcfh_manually_completed' ) ) : ?>
                                        <span style="display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:10px; margin-bottom:3px;">
                                            ✅ Completed
                                        </span><br>
                                    <?php endif; ?>
                                    <?php if ( in_array( $dn_sent_to, array( 'loc1', 'loc2' ), true ) ) :
                                        $dn_location = wcfh_get_apc_location_config( $dn_sent_to );
                                    ?>
                                        <span style="display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:10px; margin-bottom:3px;">
                                            📋 DN Sent (<?php echo esc_html( $dn_location['name'] ); ?>)
                                            <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcfh_dn_unmark&wcfh_return=hub&order_id=' . (int) $order_id ), 'wcfh_dn_unmark' ) ); ?>" onclick="return confirm('Clear the DN Sent marker on this order?');" title="Clear DN Sent" style="color:#1e7e34;text-decoration:none;margin-left:4px;">✕</a>
                                        </span><br>
                                    <?php endif; ?>

                                    <?php if ( $apc_consignment || $apc_order_id ) :
                                        $print_url = wp_nonce_url(
                                            admin_url( 'admin-post.php?action=wcfh_print_batch_labels&order_ids=' . $order_id ),
                                            'wcfh_print_batch_nonce'
                                        );
                                    ?>
                                        <span class="wcfh-apc-location-badge" style="display:inline-block; background:#f0e9ff; color:#5b2c83; padding:2px 6px; border-radius:3px; font-size:10px; margin-bottom:3px;">
                                            <?php echo esc_html( $apc_location['name'] ); ?>
                                        </span><br>
                                        <?php if ( in_array( $apc_labels_emailed_to, array( 'loc1', 'loc2' ), true ) ) :
                                            $emailed_location = wcfh_get_apc_location_config( $apc_labels_emailed_to );
                                        ?>
                                            <span class="wcfh-email-badge" style="display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:10px; margin-bottom:3px;">
                                                <?php echo esc_html( '✉ Sent to ' . $emailed_location['name'] ); ?>
                                            </span><br>
                                        <?php endif; ?>
                                        <?php if ( $order->get_meta( '_apc_label_printed' ) ) : ?>
                                            <a href="<?php echo esc_url( $print_url ); ?>"
                                               target="_blank"
                                               class="wcfh-apc-label-printed"
                                               style="display:inline-block; color:#1e7e34; font-weight:600; margin-bottom:3px;"
                                               title="Reprint APC label">
                                                APC label printed
                                            </a><br>
                                        <?php else : ?>
                                            <a href="<?php echo esc_url( $print_url ); ?>"
                                               target="_blank"
                                               class="button button-small"
                                               style="background:#e6f2ff; color:#005a9c; border-color:#b3d7ff; font-weight:600; margin-bottom:3px;"
                                               title="Download / Print Zebra PDF Label">
                                                APC label: <?php echo esc_html( $apc_consignment ?: $apc_order_id ); ?>
                                            </a><br>
                                        <?php endif; ?>
                                        <button type="submit" name="wcfh_dn_single" value="<?php echo esc_attr( $order_id ); ?>" formtarget="_blank" class="button button-small"
                                                style="background:#fff8e5; color:#7a5200; border-color:#f0d58c; font-weight:600; margin-bottom:3px;"
                                                title="Print the delivery note for this order">
                                            📄 Print Delivery Note
                                        </button><br>
                                        <button type="button"
                                                class="button button-small wcfh-cancel-apc-btn"
                                                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                                data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcfh_cancel_apc_' . $order_id ) ); ?>"
                                                style="background:#fcf0f1; color:#b32d2e; border-color:#f0b8bc; font-size:11px; margin-top:2px;"
                                                title="Cancel this consignment at APC Hypaship">
                                            ✕ Cancel APC
                                        </button>
                                    <?php elseif ( $apc_cancelled_ref ) : ?>
                                        <span style="display:inline-block; background:#fcf0f1; color:#b32d2e; border:1px solid #f0b8bc; padding:2px 6px; border-radius:3px; font-size:11px; margin-bottom:4px;">
                                            ✕ APC Cancelled (<?php echo esc_html( $apc_cancelled_ref ); ?>)
                                        </span>
                                    <?php elseif ( ! $sent_po && ! $has_dhl_reference ) : ?>
                                        <span class="wcfh-order-pending" style="color:#888; font-size:12px;">Pending</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php
                                ob_end_flush();
                            } catch ( Throwable $row_err ) {
                                ob_end_clean();
                                // Show the failed order instead of silently dropping it from the list.
                                echo '<tr class="wcfh-row-error"><td colspan="15" style="background:#fcf0f1;">Order <a href="' . esc_url( is_object( $order ) && method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : '#' ) . '">#' . esc_html( is_object( $order ) && method_exists( $order, 'get_order_number' ) ? wcfh_dhl_display_order_number( $order ) : '?' ) . '</a> could not be displayed: ' . esc_html( $row_err->getMessage() ) . '</td></tr>';
                            }
                        endforeach; ?>
                        <tr id="wcfh-no-matching-rows" style="display: none;">
                            <td colspan="15">No orders match the current search or status filters.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </form>
        <?php endif; ?>
    </div>

    <script>
    (function() {
        const nextMidnight = <?php echo (int) ( ( new DateTime( 'tomorrow 00:00:00', wp_timezone() ) )->getTimestamp() * 1000 ); ?>;
        window.setTimeout(function() {
            window.location.reload();
        }, Math.max(1000, nextMidnight - Date.now()));
        const selectAllCb       = document.getElementById('cb-select-all-1');
        const searchInput       = document.getElementById('wcfh-search-input');
        const fulfillmentSelect = document.getElementById('wcfh-filter-fulfillment');
        const wcStatusSelect    = document.getElementById('wcfh-filter-wc-status');
        const labelDateInput    = document.getElementById('wcfh-filter-label-date');
        const clearBtn          = document.getElementById('wcfh-clear-filters');
        const searchAllBtn      = document.getElementById('wcfh-search-all-btn');
        const visibleCountEl    = document.getElementById('wcfh-visible-count');
        const emptyFilterRow    = document.getElementById('wcfh-no-matching-rows');
        const historyToggle     = document.getElementById('wcfh-history-toggle');
        const historyBox        = document.getElementById('wcfh-email-history');
        if (historyToggle && historyBox) {
            historyToggle.addEventListener('click', function() {
                historyBox.hidden = !historyBox.hidden;
                historyToggle.setAttribute('aria-expanded', historyBox.hidden ? 'false' : 'true');
                historyToggle.textContent = historyBox.hidden ? 'History' : 'Hide History';
            });
        }
        function refreshRowAlternation() {
            const allRows = Array.from(document.querySelectorAll('tr.wcfh-order-row'));
            const pinnedRows = allRows.filter(function(row) { return row.style.display !== 'none' && row.classList.contains('wcfh-today-labelled'); });
            const regularRows = allRows.filter(function(row) { return row.style.display !== 'none' && !row.classList.contains('wcfh-today-labelled'); });
            regularRows.filter(function(row) { return row.classList.contains('wcfh-st-dhl'); }).forEach(function(row, index) {
                row.classList.toggle('wcfh-dhl-alt', index % 2 === 1);
            });
            regularRows.filter(function(row) { return row.classList.contains('wcfh-st-delivered'); }).forEach(function(row, index) {
                row.classList.toggle('wcfh-delivered-alt', index % 2 === 1);
            });
            regularRows.filter(function(row) { return row.classList.contains('wcfh-st-today'); }).forEach(function(row, index) {
                row.classList.toggle('wcfh-delivery-today-alt', index % 2 === 1);
            });
            pinnedRows.forEach(function(row, index) {
                row.classList.remove('wcfh-dhl-alt', 'wcfh-delivery-today-alt', 'wcfh-delivered-alt');
                row.classList.toggle('wcfh-today-alt', index % 2 === 1);
            });
        }
        function restoreDefaultRowOrder() {
            const allRows = Array.from(document.querySelectorAll('tr.wcfh-order-row'));
            const tbody = allRows.length ? allRows[0].parentNode : null;
            if (!tbody) return;
            const emptyRow = tbody.querySelector('#wcfh-no-matching-rows');
            const compare = function(a, b) {
                if (activeSortKey) {
                    const aValue = a.dataset[activeSortKey] || '';
                    const bValue = b.dataset[activeSortKey] || '';
                    if (!aValue && bValue) return 1;
                    if (aValue && !bValue) return -1;
                    return naturalCollator.compare(aValue, bValue) * (activeSortDirection === 'asc' ? 1 : -1);
                }
                const aDelivered = a.classList.contains('wcfh-st-delivered');
                const bDelivered = b.classList.contains('wcfh-st-delivered');
                if (aDelivered !== bDelivered) return aDelivered ? -1 : 1;
                if (aDelivered) {
                    return naturalCollator.compare(b.dataset.sortDeliveryDate || '', a.dataset.sortDeliveryDate || '')
                        || naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
                }
                const aScheduled = a.classList.contains('wcfh-st-today');
                const bScheduled = b.classList.contains('wcfh-st-today');
                if (aScheduled !== bScheduled) return aScheduled ? -1 : 1;
                if (aScheduled) {
                    return naturalCollator.compare(a.dataset.sortDeliveryDate || '', b.dataset.sortDeliveryDate || '')
                        || naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
                }
                const aDhl = a.classList.contains('wcfh-st-dhl');
                const bDhl = b.classList.contains('wcfh-st-dhl');
                if (aDhl !== bDhl) return aDhl ? -1 : 1;
                if (aDhl) {
                    const aDate = a.dataset.sortDhlDate || '';
                    const bDate = b.dataset.sortDhlDate || '';
                    if (aDate !== bDate) {
                        if (!aDate) return 1;
                        if (!bDate) return -1;
                        return naturalCollator.compare(aDate, bDate);
                    }
                }
                return naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
            };
            const pinnedRows = allRows.filter(function(row) { return row.classList.contains('wcfh-today-labelled'); }).sort(compare);
            const regularRows = allRows.filter(function(row) { return !row.classList.contains('wcfh-today-labelled'); }).sort(compare);
            pinnedRows.concat(regularRows).forEach(function(row) { tbody.insertBefore(row, emptyRow); });
            refreshRowAlternation();
        }
        (function() {
            const sel = document.getElementById('wcfh-pin-select-all');
            if (sel) {
                sel.addEventListener('click', function() {
                    const boxes = document.querySelectorAll('tr.wcfh-today-labelled input[name="order_ids[]"]');
                    const allOn = Array.from(boxes).every(function(b) { return b.checked; });
                    boxes.forEach(function(b) { b.checked = !allOn; });
                });
            }
            const go = function(btn, value) {
                if (!value) { return; }
                window.location.href = btn.getAttribute('data-url') + encodeURIComponent(value);
            };
            const pinNonce = <?php echo wp_json_encode( wp_create_nonce( 'wcfh_pin_order' ) ); ?>;
            document.addEventListener('change', function(e) {
                const box = e.target;
                if (!box || !box.matches || !box.matches('input[name="order_ids[]"]') || !box.checked) { return; }
                const row = box.closest('tr.wcfh-order-row');
                const tbody = row ? row.parentNode : null;
                if (row && tbody && !row.classList.contains('wcfh-today-labelled')) {
                    row.classList.add('wcfh-today-labelled');
                    tbody.insertBefore(row, tbody.firstElementChild);
                    refreshRowAlternation();
                    const counter = document.querySelector('#wcfh-pin-select-all');
                    const counterEl = counter && counter.parentNode ? counter.parentNode.querySelector('strong') : null;
                    if (counterEl) { counterEl.textContent = tbody.querySelectorAll('tr.wcfh-today-labelled').length; }
                }
                const body = new URLSearchParams();
                body.append('action', 'wcfh_pin_order');
                body.append('nonce', pinNonce);
                body.append('order_id', box.value);
                fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: body });
            });
            const removeTicked = document.getElementById('wcfh-pin-remove-ticked');
            function unpinRows(rows) {
                const body = new URLSearchParams();
                body.append('action', 'wcfh_unpin_orders');
                body.append('nonce', pinNonce);
                rows.forEach(function(r) { body.append('order_ids[]', r.querySelector('input[name="order_ids[]"]').value); });
                fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function(res) { return res.json(); })
                    .then(function(data) {
                        if (!data || !data.success) { alert('Could not remove the orders from the pinned list.'); return; }
                        rows.forEach(function(r) {
                            r.classList.remove('wcfh-today-labelled', 'wcfh-today-alt');
                            const cb = r.querySelector('input[name="order_ids[]"]');
                            if (cb) { cb.checked = false; }
                        });
                        // Unpinned rows drop out of the pinned block, to just below the last pinned row.
                        const lastPinned = Array.from(document.querySelectorAll('tr.wcfh-today-labelled')).pop();
                        let anchor = lastPinned ? lastPinned.nextElementSibling : rows[0].parentNode.firstElementChild;
                        while (anchor && rows.indexOf(anchor) !== -1) { anchor = anchor.nextElementSibling; }
                        rows.forEach(function(r) { r.parentNode.insertBefore(r, anchor); });
                        const pinned = document.querySelectorAll('tr.wcfh-today-labelled');
                        restoreDefaultRowOrder();
                        const counter = removeTicked ? removeTicked.parentNode.querySelector('strong') : null;
                        if (counter) { counter.textContent = pinned.length; }
                    });
            }
            if (removeTicked) {
                removeTicked.addEventListener('click', function() {
                    const rows = Array.from(document.querySelectorAll('tr.wcfh-today-labelled')).filter(function(r) {
                        const cb = r.querySelector('input[name="order_ids[]"]');
                        return cb && cb.checked;
                    });
                    if (!rows.length) { alert('Tick the pinned orders you want to remove first.'); return; }
                    unpinRows(rows);
                });
            }
            document.addEventListener('click', function(e) {
                const btn = e.target.closest('.wcfh-unpin-row');
                if (btn) { unpinRows([btn.closest('tr')]); }
            });
            const addTicked = document.getElementById('wcfh-pin-add-ticked');
            if (addTicked) {
                addTicked.addEventListener('click', function() {
                    const ids = Array.from(document.querySelectorAll('input[name="order_ids[]"]:checked')).map(function(b) { return b.value; });
                    if (!ids.length) { alert('Tick the orders you want to add first.'); return; }
                    go(addTicked, ids.join(','));
                });
            }
            const addBtn = document.getElementById('wcfh-pin-add-btn');
            const addInput = document.getElementById('wcfh-pin-add-input');
            if (addBtn && addInput) {
                addBtn.addEventListener('click', function() { go(addBtn, addInput.value.trim()); });
                addInput.addEventListener('keydown', function(e) { if (e.key === 'Enter') { e.preventDefault(); go(addBtn, addInput.value.trim()); } });
            }
        })();
        const orderRows         = Array.from(document.querySelectorAll('tr.wcfh-order-row'));
        const sortHeaders       = Array.from(document.querySelectorAll('.wcfh-sort-header'));
        const naturalCollator  = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
        let activeSortKey       = '';
        let activeSortDirection = 'asc';

        if (orderRows.length > 0) {
            const compareDefaultRows = function(a, b) {
                const aDelivered = a.classList.contains('wcfh-st-delivered');
                const bDelivered = b.classList.contains('wcfh-st-delivered');
                if (aDelivered !== bDelivered) return aDelivered ? -1 : 1;
                if (aDelivered) {
                    return naturalCollator.compare(b.dataset.sortDeliveryDate || '', a.dataset.sortDeliveryDate || '')
                        || naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
                }
                const aScheduled = a.classList.contains('wcfh-st-today');
                const bScheduled = b.classList.contains('wcfh-st-today');
                if (aScheduled !== bScheduled) return aScheduled ? -1 : 1;
                if (aScheduled) {
                    return naturalCollator.compare(a.dataset.sortDeliveryDate || '', b.dataset.sortDeliveryDate || '')
                        || naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
                }
                const aDhl = a.classList.contains('wcfh-st-dhl');
                const bDhl = b.classList.contains('wcfh-st-dhl');
                if (aDhl !== bDhl) return aDhl ? -1 : 1;
                if (aDhl) {
                    const aDate = a.dataset.sortDhlDate || '';
                    const bDate = b.dataset.sortDhlDate || '';
                    if (aDate !== bDate) {
                        if (!aDate) return 1;
                        if (!bDate) return -1;
                        return naturalCollator.compare(aDate, bDate);
                    }
                }
                return naturalCollator.compare(b.dataset.sortOrder || '', a.dataset.sortOrder || '');
            };
            const pinnedRows = orderRows.filter(function(row) { return row.classList.contains('wcfh-today-labelled'); }).sort(compareDefaultRows);
            const regularRows = orderRows.filter(function(row) { return !row.classList.contains('wcfh-today-labelled'); }).sort(compareDefaultRows);
            const tbody = orderRows[0].parentNode;
            const emptyRow = tbody.querySelector('#wcfh-no-matching-rows');
            pinnedRows.concat(regularRows).forEach(function(row) {
                tbody.insertBefore(row, emptyRow);
            });
            refreshRowAlternation();
        }

        sortHeaders.forEach(function(header) {
            const button = header.querySelector('.wcfh-sort-button');
            if (!button || !orderRows.length) return;
            button.setAttribute('aria-label', 'Sort ' + button.textContent.replace('↕', '').trim());
            button.addEventListener('click', function() {
                const key = header.getAttribute('data-sort-key');
                activeSortDirection = activeSortKey === key && activeSortDirection === 'asc' ? 'desc' : 'asc';
                activeSortKey = key;
                const direction = activeSortDirection === 'asc' ? 1 : -1;
                const compareRows = function(a, b) {
                    const aValue = a.dataset[key] || '';
                    const bValue = b.dataset[key] || '';
                    if (!aValue && bValue) return 1;
                    if (aValue && !bValue) return -1;
                    return naturalCollator.compare(aValue, bValue) * direction;
                };
                const pinnedRows = orderRows.filter(function(row) { return row.classList.contains('wcfh-today-labelled'); }).sort(compareRows);
                const regularRows = orderRows.filter(function(row) { return !row.classList.contains('wcfh-today-labelled'); }).sort(compareRows);
                const sortedRows = pinnedRows.concat(regularRows);
                const tbody = orderRows[0].parentNode;
                const emptyRow = tbody.querySelector('#wcfh-no-matching-rows');
                sortedRows.forEach(function(row) {
                    tbody.insertBefore(row, emptyRow);
                });
                sortHeaders.forEach(function(other) {
                    const indicator = other.querySelector('.wcfh-sort-indicator');
                    const selected = other === header;
                    other.setAttribute('aria-sort', selected ? (activeSortDirection === 'asc' ? 'ascending' : 'descending') : 'none');
                    if (indicator) indicator.textContent = selected ? (activeSortDirection === 'asc' ? '▲' : '▼') : '↕';
                });
                refreshRowAlternation();
                syncSelectAllCheckbox();
            });
        });

        function syncSelectAllCheckbox() {
            if (!selectAllCb) return;
            const visibleCbs = orderRows
                .filter(row => row.style.display !== 'none')
                .map(row => row.querySelector('input[name="order_ids[]"]'))
                .filter(Boolean);

            if (visibleCbs.length === 0) {
                selectAllCb.checked = false;
                selectAllCb.indeterminate = false;
                return;
            }

            const checkedCount = visibleCbs.filter(cb => cb.checked).length;
            selectAllCb.checked = checkedCount === visibleCbs.length;
            selectAllCb.indeterminate = checkedCount > 0 && checkedCount < visibleCbs.length;
        }

        function applyFilters() {
            const rawQuery         = (searchInput ? searchInput.value : '').trim().toLowerCase();
            const normalizedQuery  = rawQuery.replace(/^#/, '');
            const compactQuery     = normalizedQuery.replace(/\s+/g, '');
            const fulfillmentValue = fulfillmentSelect ? fulfillmentSelect.value : 'all';
            const wcStatusValue    = wcStatusSelect ? wcStatusSelect.value : 'all';
            const labelDateValue   = labelDateInput ? labelDateInput.value : '';

            let visibleCount = 0;

            orderRows.forEach(function(row) {
                const orderNum          = row.getAttribute('data-order-number') || '';
                const customer          = row.getAttribute('data-customer') || '';
                const postcode          = row.getAttribute('data-postcode') || '';
                const compactPostcode   = postcode.replace(/\s+/g, '');
                const skus              = row.getAttribute('data-skus') || '';
                const refs              = row.getAttribute('data-refs') || '';
                const fulfillmentStatus = row.getAttribute('data-fulfillment-status') || '';
                const wcStatus          = row.getAttribute('data-wc-status') || '';
                const extra             = row.getAttribute('data-extra') || '';
                const haystack          = [orderNum, customer, postcode, skus, refs, extra].join(' ');

                // Every typed word must appear somewhere on the row (billing name, email, address... as well as the shown fields), matching the server search.
                const matchesSearch = !normalizedQuery ||
                    (compactQuery && compactPostcode.includes(compactQuery)) ||
                    normalizedQuery.split(/\s+/).every(function(word) { return haystack.includes(word); });

                const matchesFulfillment = (fulfillmentValue === 'all') || (fulfillmentStatus === fulfillmentValue);
                const matchesWcStatus    = (wcStatusValue === 'all') || (wcStatus === wcStatusValue);

                const matchesLabelDate   = !labelDateValue || (row.getAttribute('data-label-date') || '') === labelDateValue;

                const isVisible = matchesSearch && matchesFulfillment && matchesWcStatus && matchesLabelDate;
                row.style.display = isVisible ? '' : 'none';

                if (isVisible) {
                    visibleCount++;
                } else {
                    const cb = row.querySelector('input[name="order_ids[]"]');
                    if (cb && cb.checked) {
                        cb.checked = false;
                    }
                }
            });

            if (visibleCountEl) {
                visibleCountEl.textContent = String(visibleCount);
            }
            const loadedCountEl = document.getElementById('wcfh-loaded-count');
            if (loadedCountEl) {
                loadedCountEl.textContent = String(orderRows.length);
            }
            const pinnedCountEl = document.getElementById('wcfh-pinned-count');
            if (pinnedCountEl) {
                pinnedCountEl.textContent = String(orderRows.filter(function(row) {
                    return row.classList.contains('wcfh-today-labelled');
                }).length);
            }
            if (emptyFilterRow) {
                emptyFilterRow.style.display = (orderRows.length > 0 && visibleCount === 0) ? '' : 'none';
            }
            refreshRowAlternation();
            syncSelectAllCheckbox();
        }

        if (selectAllCb) {
            selectAllCb.addEventListener('change', function(e) {
                const checked = e.target.checked;
                orderRows.forEach(function(row) {
                    if (row.style.display !== 'none') {
                        const cb = row.querySelector('input[name="order_ids[]"]');
                        if (cb) cb.checked = checked;
                    }
                });
            });
        }

        orderRows.forEach(function(row) {
            const cb = row.querySelector('input[name="order_ids[]"]');
            if (cb) {
                cb.addEventListener('change', syncSelectAllCheckbox);
            }
        });
        syncSelectAllCheckbox();

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                // Clearing (e.g. the x button) while a server search is active restores the normal list.
                if (searchInput.value === '' && <?php echo wp_json_encode( $server_search !== '' ); ?>) {
                    navigateToServerSearch();
                    return;
                }
                applyFilters();
            });
            searchInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    navigateToServerSearch();
                }
            });
        }
        function navigateToServerSearch() {
            const searchUrl = new URL(<?php echo wp_json_encode( $view_page_url ); ?>, window.location.href);
            const query = searchInput ? searchInput.value.trim() : '';
            if (query) {
                searchUrl.searchParams.set('s_order', query);
            } else {
                searchUrl.searchParams.delete('s_order');
            }
            window.location.href = searchUrl.toString();
        }
        if (searchAllBtn) {
            searchAllBtn.addEventListener('click', navigateToServerSearch);
        }
        if (fulfillmentSelect) {
            fulfillmentSelect.addEventListener('change', applyFilters);
        }
        if (wcStatusSelect) {
            wcStatusSelect.addEventListener('change', applyFilters);
        }
        if (labelDateInput) {
            labelDateInput.addEventListener('change', applyFilters);
        }
        if (clearBtn) {
            clearBtn.addEventListener('click', function() {
                window.location.href = <?php echo wp_json_encode( $view_page_url ); ?>;
            });
        }

        const ajaxUrl       = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
        const ajaxNoticesEl = document.getElementById('wcfh-ajax-notices');

        document.addEventListener('change', function(e) {
            if (!e.target.classList || !e.target.classList.contains('wcfh-dn-include')) return;
            const line = e.target.closest('.wcfh-dn-line');
            if (line) line.classList.toggle('wcfh-dn-off', !e.target.checked);
        });

        // Boxes and weight follow the ticked items and quantities so partial shipments only book what is going.
        function recalcShipment(row) {
            if (!row) return;
            let boxes = 0, weight = 0;
            row.querySelectorAll('.wcfh-dn-line').forEach(function(line) {
                const cb = line.querySelector('.wcfh-dn-include');
                const qtyEl = line.querySelector('.wcfh-dn-qty');
                if (!cb || !qtyEl || !cb.checked) return;
                const max = parseInt(qtyEl.getAttribute('max'), 10) || 1;
                const qty = Math.min(max, Math.max(1, parseInt(qtyEl.value, 10) || 1));
                boxes += qty;
                weight += qty * (parseFloat(qtyEl.getAttribute('data-unit-weight')) || 8);
            });
            const boxEl = row.querySelector('.wcfh-box-input');
            if (boxEl && boxes > 0) {
                boxEl.value = Math.min(50, boxes);
                const weightEl = document.getElementById(boxEl.getAttribute('data-target-weight'));
                if (weightEl) weightEl.value = weight.toFixed(1).replace(/\.0$/, '');
            }
        }
        document.addEventListener('change', function(e) {
            if (!e.target.classList) return;
            if (e.target.classList.contains('wcfh-dn-include') || e.target.classList.contains('wcfh-dn-qty')) {
                recalcShipment(e.target.closest('tr'));
            }
        });

        // Item ticks, quantities, boxes and weight are saved per order so they persist until changed.
        const shipDraftNonce = <?php echo wp_json_encode( wp_create_nonce( 'wcfh_save_ship_draft' ) ); ?>;
        const shipDraftTimers = {};
        function saveShipDraft(row) {
            if (!row) return;
            const boxEl = row.querySelector('.wcfh-box-input');
            if (!boxEl) return;
            const m = boxEl.name.match(/\[(\d+)\]/);
            if (!m) return;
            const orderId = m[1];
            const items = {};
            row.querySelectorAll('.wcfh-dn-line').forEach(function(line) {
                const cb = line.querySelector('.wcfh-dn-include');
                const q = line.querySelector('.wcfh-dn-qty');
                if (!cb || !q) return;
                const im = cb.name.match(/\[(\d+)\]\[include\]/);
                if (im) items[im[1]] = { include: cb.checked ? 1 : 0, qty: parseInt(q.value, 10) || 1 };
            });
            const weightEl = document.getElementById(boxEl.getAttribute('data-target-weight'));
            clearTimeout(shipDraftTimers[orderId]);
            shipDraftTimers[orderId] = setTimeout(function() {
                const body = new URLSearchParams();
                body.append('action', 'wcfh_save_ship_draft');
                body.append('nonce', shipDraftNonce);
                body.append('order_id', orderId);
                body.append('draft', JSON.stringify({ items: items, boxes: parseInt(boxEl.value, 10) || 1, weight: weightEl ? parseFloat(weightEl.value) || 0 : 0 }));
                fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body });
            }, 400);
        }
        document.addEventListener('change', function(e) {
            const c = e.target.classList;
            if (!c) return;
            const isWeight = e.target.id && e.target.id.indexOf('wcfh-weight-') === 0;
            if (c.contains('wcfh-dn-include') || c.contains('wcfh-dn-qty') || c.contains('wcfh-box-input') || isWeight) {
                saveShipDraft(e.target.closest('tr'));
            }
        });

        const orderRefSaveState = new WeakMap();
        function saveOrderRefField(field, force = false) {
            if (!field || !field.name) return;
            const m = field.name.match(/^(po_number|xero_invoice|hub_note)\[(\d+)\]$/);
            if (!m) return;
            const submittedValue = field.value;
            const state = orderRefSaveState.get(field) || { saved: field.defaultValue, inFlight: null, inFlightValue: null, queued: false };
            if (state.inFlightValue === submittedValue) return state.inFlight;
            if (state.inFlight && !force) {
                state.queued = true;
                return state.inFlight;
            }
            if (state.saved === submittedValue) return Promise.resolve();
            const revision = Date.now() * 1000 + Math.floor(Math.random() * 1000);
            const body = new URLSearchParams();
            body.append('action', 'wcfh_save_order_ref');
            body.append('nonce', shipDraftNonce);
            body.append('order_id', m[2]);
            body.append('field', m[1]);
            body.append('value', submittedValue);
            body.append('revision', revision);
            const row = field.closest('tr');
            if (row) {
                if (m[1] === 'po_number') row.dataset.sortPo = field.value;
                if (m[1] === 'xero_invoice') row.dataset.sortXero = field.value;
            }
            const request = fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, keepalive: true })
                .then(function(response) { return response.json(); })
                .then(function(result) {
                    if (!result || !result.success) {
                        throw new Error(result && result.data && result.data.message ? result.data.message : 'The Hub value could not be saved.');
                    }
                    const canonicalValue = result.data && result.data.value !== undefined ? result.data.value : submittedValue;
                    if (m[1] === 'po_number') {
                        if (field.value === submittedValue) field.value = canonicalValue;
                        if (row && field.value === canonicalValue) row.dataset.sortPo = canonicalValue;
                    }
                    if (m[1] === 'xero_invoice') {
                        if (field.value === submittedValue) field.value = canonicalValue;
                        if (row && field.value === canonicalValue) row.dataset.sortXero = canonicalValue;
                    }
                    if (m[1] === 'hub_note' && field.value === submittedValue) {
                        field.value = canonicalValue;
                    }
                    state.saved = canonicalValue;
                })
                .catch(function(error) {
                    field.setCustomValidity(error.message || 'The Hub value could not be saved.');
                    field.reportValidity();
                    window.setTimeout(function() { field.setCustomValidity(''); }, 3000);
                })
                .finally(function() {
                    if (state.inFlight === request) {
                        state.inFlight = null;
                        state.inFlightValue = null;
                        if (state.queued && field.value !== state.saved) {
                            state.queued = false;
                            saveOrderRefField(field);
                        }
                    }
                });
            state.inFlight = request;
            state.inFlightValue = submittedValue;
            orderRefSaveState.set(field, state);
            return request;
        }

        const hubNoteTimers = new WeakMap();
        document.addEventListener('input', function(e) {
            if (!e.target.classList || !e.target.classList.contains('wcfh-hub-note')) return;
            clearTimeout(hubNoteTimers.get(e.target));
            hubNoteTimers.set(e.target, setTimeout(function() {
                const state = orderRefSaveState.get(e.target);
                if (
                    (!state && e.target.value !== e.target.defaultValue)
                    || (state && (e.target.value !== state.saved || (state.inFlightValue && e.target.value !== state.inFlightValue)))
                ) {
                    saveOrderRefField(e.target);
                }
            }, 300));
        });

        document.addEventListener('blur', function(e) {
            if (!e.target.classList || !e.target.classList.contains('wcfh-hub-note')) return;
            clearTimeout(hubNoteTimers.get(e.target));
            saveOrderRefField(e.target);
        }, true);

        window.addEventListener('pagehide', function() {
            document.querySelectorAll('.wcfh-hub-note').forEach(function(field) {
                const state = orderRefSaveState.get(field);
                if (
                    (!state && field.value !== field.defaultValue)
                    || (state && (field.value !== state.saved || (state.inFlightValue && field.value !== state.inFlightValue)))
                ) {
                    saveOrderRefField(field, true);
                }
            });
        });

        // PO and Xero invoice numbers save on change; Hub notes also save while typing above.
        document.addEventListener('change', function(e) {
            const field = e.target;
            if (!field || !field.name || field.classList.contains('wcfh-hub-note')) return;
            saveOrderRefField(field);
        });

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-reassign-dhl-btn');
            if (!btn) return;
            const newNumber = window.prompt(
                'Reassign DHL shipment ' + btn.getAttribute('data-tracking') + ' from order #' +
                btn.getAttribute('data-order-number') + '. Enter the correct WooCommerce Order No.:',
                ''
            );
            if (newNumber === null || newNumber.trim() === '') return;
            btn.disabled = true;
            const body = new URLSearchParams();
            body.append('action', 'wcfh_reassign_dhl_order');
            body.append('nonce', btn.getAttribute('data-nonce'));
            body.append('order_id', btn.getAttribute('data-order-id'));
            body.append('tracking', btn.getAttribute('data-tracking'));
            body.append('new_order_number', newNumber.trim());
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (!data || !data.success) {
                        throw new Error(data && data.data && data.data.message ? data.data.message : 'The DHL shipment could not be reassigned.');
                    }
                    alert(data.data.message);
                    window.location.reload();
                })
                .catch(function(err) {
                    alert(err.message || 'The DHL shipment could not be reassigned.');
                    btn.disabled = false;
                });
        });

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-unmerge-dhl-split');
            if (!btn) return;
            const tracking = btn.getAttribute('data-tracking') || '';
            if (!window.confirm('Unmerge DHL split delivery ' + tracking + ' from this WooCommerce order and restore it to NOORDER for reassignment?')) return;
            btn.disabled = true;
            const body = new URLSearchParams();
            body.append('action', 'wcfh_unmerge_dhl_split');
            body.append('nonce', btn.getAttribute('data-nonce'));
            body.append('order_id', btn.getAttribute('data-order-id'));
            body.append('tracking', tracking);
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    if (!data || !data.success) {
                        throw new Error(data && data.data && data.data.message ? data.data.message : 'The split delivery could not be unmerged.');
                    }
                    alert(data.data.message);
                    window.location.reload();
                })
                .catch(function(error) {
                    alert(error.message || 'The split delivery could not be unmerged.');
                    btn.disabled = false;
                });
        });

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-archive-order-btn');
            if (!btn) return;
            if (!window.confirm('Archive ' + btn.getAttribute('data-order-number') + ' from the Hub? The WooCommerce order will not be deleted.')) return;
            btn.disabled = true;
            const body = new URLSearchParams();
            body.append('action', 'wcfh_archive_order');
            body.append('nonce', btn.getAttribute('data-nonce'));
            body.append('order_id', btn.getAttribute('data-order-id'));
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function(response) { return response.json(); })
                .then(function(result) {
                    if (!result || !result.success) {
                        throw new Error(result && result.data && result.data.message ? result.data.message : 'The order could not be archived.');
                    }
                    const row = btn.closest('tr.wcfh-order-row');
                    if (row) {
                        const rowIndex = orderRows.indexOf(row);
                        if (rowIndex !== -1) orderRows.splice(rowIndex, 1);
                        row.remove();
                    }
                    showAjaxNotice('success', result.data.message, 'Hub Archive: ');
                    applyFilters();
                })
                .catch(function(error) {
                    alert(error.message || 'The order could not be archived.');
                    btn.disabled = false;
                });
        });

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-save-manual-dhl-link');
            if (!btn) return;
            const box = btn.closest('.wcfh-manual-dhl-link');
            const trackingInput = box ? box.querySelector('.wcfh-manual-dhl-tracking') : null;
            const waybillInput = box ? box.querySelector('.wcfh-manual-dhl-waybill') : null;
            const resultEl = box ? box.querySelector('.wcfh-manual-dhl-link-result') : null;
            const tracking = trackingInput ? trackingInput.value.trim() : '';
            const waybill = waybillInput ? waybillInput.value.trim() : '';
            const saveScrollX = window.scrollX;
            const saveScrollY = window.scrollY;
            if (!/^(?:\d{12,20}|[A-Z]{2}\d{9}[A-Z]{2})$/i.test(tracking) || !/^\d{10}$/.test(waybill)) {
                alert('Enter a 12–20 digit tracking number (or DHL letter-prefixed identifier) and the exact 10-digit DHL Waybill Number.');
                return;
            }
            btn.disabled = true;
            if (resultEl) {
                resultEl.textContent = 'Saving…';
                resultEl.style.color = '#50575e';
            }
            const body = new URLSearchParams();
            body.append('action', 'wcfh_dhl_manual_link');
            body.append('nonce', btn.getAttribute('data-nonce'));
            body.append('order_id', btn.getAttribute('data-order-id'));
            body.append('tracking', tracking);
            body.append('waybill', waybill);
            const reassignFrom = btn.getAttribute('data-reassign-from');
            if (reassignFrom) {
                body.append('reassign_from_order_id', reassignFrom);
                btn.removeAttribute('data-reassign-from');
            }
            const mergeIntoTracking = btn.getAttribute('data-merge-into-tracking');
            if (mergeIntoTracking) {
                body.append('merge_into_tracking', mergeIntoTracking);
                btn.removeAttribute('data-merge-into-tracking');
            }
            const controller = new AbortController();
            const timeoutId = setTimeout(function() { controller.abort(); }, 15000);
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal })
                .then(function(response) {
                    return response.text().then(function(text) {
                        try {
                            const result = JSON.parse(text);
                            if (!response.ok && (!result || !result.data || !result.data.message)) {
                                throw new Error('Save failed (HTTP ' + response.status + '). Reload and try again.');
                            }
                            return result;
                        } catch (error) {
                            if (error.message && error.message.indexOf('Save failed (HTTP') === 0) throw error;
                            throw new Error('The server returned an invalid response. Reload the Hub and try again.');
                        }
                    });
                })
                .then(function(result) {
                    if (!result || !result.success) {
                        const saveError = new Error(result && result.data && result.data.message ? result.data.message : 'The DHL link could not be saved.');
                        saveError.conflictOrder = result && result.data && result.data.conflict_order ? result.data.conflict_order : null;
                        throw saveError;
                    }
                    const reassignedOwnerRow = result.data.reassigned_from_order_id
                        ? orderRows.find(function(candidate) {
                            const checkbox = candidate.querySelector('input[name="order_ids[]"]');
                            return checkbox && parseInt(checkbox.value, 10) === parseInt(result.data.reassigned_from_order_id, 10);
                        })
                        : null;
                    if (reassignedOwnerRow) {
                        if (reassignedOwnerRow.querySelector('.wcfh-archive-order-btn')) {
                            const ownerIndex = orderRows.indexOf(reassignedOwnerRow);
                            if (ownerIndex !== -1) orderRows.splice(ownerIndex, 1);
                            reassignedOwnerRow.remove();
                        } else {
                            const oldNumbers = reassignedOwnerRow.querySelector('.wcfh-dhl-linked-numbers');
                            if (oldNumbers) {
                                oldNumbers.replaceChildren();
                                oldNumbers.hidden = true;
                            }
                            const oldForm = reassignedOwnerRow.querySelector('.wcfh-manual-dhl-link');
                            if (oldForm) {
                                oldForm.hidden = false;
                                oldForm.querySelectorAll('input').forEach(function(input) { input.value = ''; });
                                const oldResult = oldForm.querySelector('.wcfh-manual-dhl-link-result');
                                if (oldResult) oldResult.textContent = '';
                            }
                            const oldPo = reassignedOwnerRow.querySelector('input[name^="po_number["]');
                            if (oldPo) {
                                oldPo.value = '';
                                reassignedOwnerRow.dataset.sortPo = '';
                            }
                            const oldCasaValueEl = reassignedOwnerRow.querySelector('.wcfh-casa-invoice-value');
                            if (oldCasaValueEl) oldCasaValueEl.textContent = '—';
                            reassignedOwnerRow.dataset.sortCasa = '';
                            const oldShipDate = reassignedOwnerRow.querySelector('.wcfh-dhl-ship-date-cell');
                            if (oldShipDate) oldShipDate.textContent = '—';
                            reassignedOwnerRow.dataset.sortDeliveryDate = '';
                            reassignedOwnerRow.dataset.refs = result.data.reassigned_from_refs || '';
                            const oldFlag = reassignedOwnerRow.querySelector('.wcfh-fulfillment-flag-cell');
                            if (oldFlag && result.data.reassigned_from_fulfillment_flag) {
                                oldFlag.innerHTML = result.data.reassigned_from_fulfillment_flag;
                            }
                            reassignedOwnerRow.dataset.fulfillmentStatus = result.data.reassigned_from_fulfillment_status || 'unprocessed';
                            reassignedOwnerRow.dataset.sortFulfillment = result.data.reassigned_from_fulfillment_label || 'Unprocessed';
                            reassignedOwnerRow.dataset.sortDhlDate = '';
                            reassignedOwnerRow.classList.remove('wcfh-st-delivered', 'wcfh-delivered-alt', 'wcfh-st-dhl', 'wcfh-dhl-alt', 'wcfh-st-today', 'wcfh-delivery-today-alt');
                            if (result.data.reassigned_from_row_class) {
                                reassignedOwnerRow.classList.add(result.data.reassigned_from_row_class);
                            }
                        }
                    }
                    const sourceRow = btn.closest('tr');
                    const matchedElsewhere = result.data.source_order_id && result.data.matched_order_id && result.data.source_order_id !== result.data.matched_order_id;
                    let row = sourceRow;
                    if (matchedElsewhere) {
                        row = orderRows.find(function(candidate) {
                            const checkbox = candidate.querySelector('input[name="order_ids[]"]');
                            return checkbox && parseInt(checkbox.value, 10) === parseInt(result.data.matched_order_id, 10);
                        }) || null;
                    }
                    if (matchedElsewhere && !row) {
                        if (sourceRow) {
                            const sourceIndex = orderRows.indexOf(sourceRow);
                            if (sourceIndex !== -1) orderRows.splice(sourceIndex, 1);
                            sourceRow.remove();
                        }
                        showAjaxNotice(
                            'success',
                            'Tracking ' + result.data.tracking + ' and Waybill ' + result.data.waybill +
                                ' were matched to WooCommerce order #' + result.data.matched_order_number + '.',
                            'DHL Match: ',
                            false
                        );
                        applyFilters();
                        window.requestAnimationFrame(function() {
                            window.scrollTo(saveScrollX, saveScrollY);
                        });
                        return;
                    }
                    if (trackingInput) trackingInput.value = result.data.tracking;
                    if (waybillInput) waybillInput.value = result.data.waybill;
                    const linkedNumbers = row ? row.querySelector('.wcfh-dhl-linked-numbers') : null;
                    let trackingLink = row ? row.querySelector('.wcfh-dhl-tracking-link') : null;
                    if (!trackingLink && linkedNumbers) {
                        let trackingBadge = linkedNumbers.querySelector('.wcfh-dhl-number-tracking');
                        if (!trackingBadge) {
                            trackingBadge = document.createElement('span');
                            trackingBadge.className = 'wcfh-dhl-number wcfh-dhl-number-tracking';
                            linkedNumbers.insertBefore(trackingBadge, linkedNumbers.firstChild);
                        }
                        trackingBadge.classList.remove('wcfh-dhl-number-missing');
                        trackingBadge.replaceChildren();
                        trackingLink = document.createElement('a');
                        trackingLink.className = 'wcfh-dhl-tracking-link';
                        trackingLink.target = '_blank';
                        trackingLink.rel = 'noopener noreferrer';
                        trackingBadge.appendChild(trackingLink);
                        const unlinkBtn = document.createElement('button');
                        unlinkBtn.type = 'button';
                        unlinkBtn.className = 'wcfh-remove-dhl-btn';
                        unlinkBtn.setAttribute('data-order-id', result.data.matched_order_id || btn.getAttribute('data-order-id'));
                        unlinkBtn.setAttribute('data-tracking', result.data.tracking);
                        unlinkBtn.setAttribute('data-nonce', result.data.unlink_nonce || '');
                        unlinkBtn.title = 'Remove DHL shipping information';
                        unlinkBtn.setAttribute('aria-label', 'Remove DHL shipping information');
                        unlinkBtn.textContent = '×';
                        unlinkBtn.style.cssText = 'border:0;background:transparent;color:#fff;font-size:13px;line-height:1;padding:0;margin:0;cursor:pointer;';
                        trackingBadge.appendChild(unlinkBtn);
                    }
                    if (trackingLink) {
                        trackingLink.textContent = result.data.tracking;
                        trackingLink.href = 'https://www.dhl.com/global-en/home/tracking.html?tracking-id=' + encodeURIComponent(result.data.tracking);
                        const unlinkBtn = trackingLink.parentNode.querySelector('.wcfh-remove-dhl-btn');
                        if (unlinkBtn) {
                            unlinkBtn.setAttribute('data-tracking', result.data.tracking);
                            unlinkBtn.setAttribute('data-nonce', result.data.unlink_nonce || '');
                        }
                    }
                    if (linkedNumbers) {
                        let waybillBadge = row ? row.querySelector('.wcfh-dhl-waybill-badge') : null;
                        if (!waybillBadge) {
                            waybillBadge = document.createElement('span');
                            waybillBadge.className = 'wcfh-dhl-number wcfh-dhl-number-waybill wcfh-dhl-waybill-badge';
                            linkedNumbers.appendChild(waybillBadge);
                        }
                        waybillBadge.replaceChildren();
                        const waybillLink = document.createElement('a');
                        waybillLink.className = 'wcfh-dhl-waybill-link';
                        waybillLink.textContent = result.data.waybill;
                        waybillLink.href = 'https://www.dhl.com/global-en/home/tracking.html?tracking-id=' + encodeURIComponent(result.data.waybill);
                        waybillLink.target = '_blank';
                        waybillLink.rel = 'noopener noreferrer';
                        waybillLink.title = 'Track this waybill on the DHL website';
                        waybillBadge.appendChild(waybillLink);
                        const unlinkWaybillBtn = document.createElement('button');
                        unlinkWaybillBtn.type = 'button';
                        unlinkWaybillBtn.className = 'wcfh-remove-dhl-btn';
                        unlinkWaybillBtn.setAttribute('data-order-id', result.data.matched_order_id || btn.getAttribute('data-order-id'));
                        unlinkWaybillBtn.setAttribute('data-tracking', result.data.waybill);
                        unlinkWaybillBtn.setAttribute('data-nonce', result.data.unlink_nonce || '');
                        unlinkWaybillBtn.title = 'Remove DHL shipping information';
                        unlinkWaybillBtn.setAttribute('aria-label', 'Remove DHL shipping information');
                        unlinkWaybillBtn.textContent = '×';
                        unlinkWaybillBtn.style.cssText = 'border:0;background:transparent;color:#174ea6;font-size:13px;line-height:1;padding:0;margin:0;cursor:pointer;';
                        waybillBadge.appendChild(unlinkWaybillBtn);
                        waybillBadge.classList.remove('wcfh-dhl-number-missing');
                        linkedNumbers.hidden = false;
                        if (!linkedNumbers.querySelector('.wcfh-dhl-manual-flag')) {
                            const manualFlag = document.createElement('span');
                            manualFlag.className = 'wcfh-dhl-manual-flag';
                            manualFlag.title = 'Tracking and waybill linked manually';
                            manualFlag.textContent = 'Manual';
                            linkedNumbers.appendChild(manualFlag);
                        }
                    }
                    if (row) {
                        const statusFlag = row.querySelector('.wcfh-fulfillment-flag-cell');
                        if (
                            statusFlag
                            && result.data.delivery_tag
                            && result.data.delivery_tag_label
                        ) {
                            const monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                            const deliveredTag = document.createElement('span');
                            deliveredTag.className = 'wcfh-fulfillment-flag wcfh-delivery-tag';
                            deliveredTag.style.cssText = 'display:inline-block;background:' + (result.data.delivery_tag === 'unconfirmed' ? '#b45309' : '#7e22ce') + ';color:#fff;padding:4px 8px;border-radius:12px;font-size:11px;font-weight:600;line-height:1.3;';
                            deliveredTag.textContent = '🚚 ' + result.data.delivery_tag_label;
                            statusFlag.replaceChildren(deliveredTag);
                        } else if (statusFlag && result.data.fulfillment_flag) {
                            statusFlag.innerHTML = result.data.fulfillment_flag;
                        }
                        row.classList.remove('wcfh-st-delivered', 'wcfh-delivered-alt', 'wcfh-st-dhl', 'wcfh-dhl-alt', 'wcfh-st-today', 'wcfh-delivery-today-alt', 'wcfh-st-dn', 'wcfh-st-label', 'wcfh-st-done');
                        if (result.data.row_class) row.classList.add(result.data.row_class);
                        row.dataset.fulfillmentStatus = result.data.fulfillment_status || 'dhl_shipped';
                        row.dataset.sortFulfillment = result.data.fulfillment_label || 'DHL shipped';
                        row.dataset.sortDhlDate = result.data.ship_date || '';
                        const shipDate = row.querySelector('.wcfh-dhl-ship-date-cell');
                        if (shipDate) shipDate.textContent = result.data.ship_date_display || '—';
                        if (typeof refreshRowAlternation === 'function') refreshRowAlternation();
                        const pending = row.querySelector('.wcfh-order-pending');
                        if (pending) pending.remove();
                        const targetLinkForm = row.querySelector('.wcfh-manual-dhl-link');
                        if (targetLinkForm) targetLinkForm.hidden = true;
                        if (result.data.matched_po) {
                            const targetPo = row.querySelector('input[name^="po_number["]');
                            if (targetPo) targetPo.value = result.data.matched_po;
                            row.dataset.sortPo = result.data.matched_po;
                        }
                        if (result.data.matched_casa_invoice) {
                            const targetCasa = row.querySelector('.wcfh-casa-invoice-value');
                            if (targetCasa) targetCasa.textContent = result.data.matched_casa_invoice;
                            row.dataset.sortCasa = result.data.matched_casa_invoice;
                        }
                        row.dataset.sortDeliveryDate = result.data.matched_delivery_date || '';
                        row.dataset.refs = result.data.matched_refs || row.dataset.refs || '';
                    }
                    if (box) {
                        box.hidden = true;
                    }
                    if (matchedElsewhere && sourceRow) {
                        const sourceIndex = orderRows.indexOf(sourceRow);
                        if (sourceIndex !== -1) orderRows.splice(sourceIndex, 1);
                        sourceRow.remove();
                    }
                    restoreDefaultRowOrder();
                    if (resultEl) {
                        resultEl.textContent = 'Linked ✓';
                        resultEl.style.color = '#1e7e34';
                    }
                    showAjaxNotice(
                        'success',
                        result.data.message || ('Merged into ' + (result.data.matched_order_number || 'existing row') + '.'),
                        matchedElsewhere ? 'DHL Merge: ' : 'DHL Link: ',
                        false
                    );
                    applyFilters();
                    requestAnimationFrame(function() {
                        window.scrollTo(saveScrollX, saveScrollY);
                    });
                })
                .catch(function(error) {
                    if (resultEl) {
                        resultEl.textContent = error && error.name === 'AbortError'
                            ? 'Save timed out. Reload the Hub and check whether the link was saved before retrying.'
                            : (error.message || 'The DHL link could not be saved.');
                        resultEl.style.color = '#b32d2e';
                        if (error.conflictOrder && error.conflictOrder.number) {
                            if (error.conflictOrder.url) {
                                const br = document.createElement('br');
                                const link = document.createElement('a');
                                link.href = error.conflictOrder.url;
                                link.target = '_blank';
                                link.rel = 'noopener noreferrer';
                                link.textContent = 'Open order #' + error.conflictOrder.number;
                                link.style.fontWeight = '600';
                                resultEl.appendChild(br);
                                resultEl.appendChild(link);
                            }
                            if (error.conflictOrder.url && String(error.conflictOrder.id) !== String(btn.getAttribute('data-order-id'))) {
                                const reassignBtn = document.createElement('button');
                                reassignBtn.type = 'button';
                                reassignBtn.className = 'button button-small wcfh-reassign-manual-dhl-link';
                                reassignBtn.textContent = 'Reassign to this order';
                                reassignBtn.style.cssText = 'margin-left:6px;';
                                reassignBtn.setAttribute('data-order-id', btn.getAttribute('data-order-id'));
                                reassignBtn.setAttribute('data-nonce', btn.getAttribute('data-nonce'));
                                reassignBtn.setAttribute('data-reassign-from', error.conflictOrder.id);
                                resultEl.appendChild(reassignBtn);
                            }
                            const currentRow = btn.closest('tr');
                            const currentOrderNumber = currentRow ? String(currentRow.getAttribute('data-order-number') || '').replace(/[^\da-z]/gi, '') : '';
                            const conflictOrderNumber = String(error.conflictOrder.number || error.conflictOrder.tracked_reference || '').replace(/[^\da-z]/gi, '');
                            if (
                                error.conflictOrder.tracked_reference
                                && currentOrderNumber !== conflictOrderNumber
                                && !resultEl.querySelector('.wcfh-merge-manual-dhl-link')
                            ) {
                                const mergeBtn = document.createElement('button');
                                mergeBtn.type = 'button';
                                mergeBtn.className = 'button button-small wcfh-merge-manual-dhl-link';
                                mergeBtn.textContent = 'Merge into ' + error.conflictOrder.tracked_reference;
                                mergeBtn.style.cssText = 'margin-left:6px;';
                                mergeBtn.setAttribute('data-order-id', btn.getAttribute('data-order-id'));
                                mergeBtn.setAttribute('data-nonce', btn.getAttribute('data-nonce'));
                                mergeBtn.setAttribute('data-existing-tracking', error.conflictOrder.tracking || '');
                                resultEl.appendChild(mergeBtn);
                            }
                        }
                    }
                })
                .finally(function() {
                    clearTimeout(timeoutId);
                    btn.disabled = false;
                });

        });

        document.addEventListener('click', function(e) {
            const reassignBtn = e.target.closest('.wcfh-reassign-manual-dhl-link');
            if (!reassignBtn) return;
            const box = reassignBtn.closest('.wcfh-manual-dhl-link');
            const saveBtn = box ? box.querySelector('.wcfh-save-manual-dhl-link') : null;
            if (!saveBtn) return;
            if (!window.confirm('Move these DHL identifiers from the linked order to this order?')) return;
            saveBtn.setAttribute('data-reassign-from', reassignBtn.getAttribute('data-reassign-from'));
            saveBtn.click();
        });

        document.addEventListener('click', function(e) {
            const mergeBtn = e.target.closest('.wcfh-merge-manual-dhl-link');
            if (!mergeBtn) return;
            const box = mergeBtn.closest('.wcfh-manual-dhl-link');
            const trackingInput = box ? box.querySelector('.wcfh-manual-dhl-tracking') : null;
            const waybillInput = box ? box.querySelector('.wcfh-manual-dhl-waybill') : null;
            const saveBtn = box ? box.querySelector('.wcfh-save-manual-dhl-link') : null;
            if (!saveBtn || !trackingInput || !waybillInput) return;
            if (!window.confirm('Merge these tracking and Waybill identifiers into the existing row?')) return;
            saveBtn.setAttribute('data-merge-into-tracking', mergeBtn.getAttribute('data-existing-tracking'));
            saveBtn.click();
        });

        document.addEventListener('input', function(e) {
            if (!e.target.classList || (!e.target.classList.contains('wcfh-manual-dhl-tracking') && !e.target.classList.contains('wcfh-manual-dhl-waybill'))) return;
            const box = e.target.closest('.wcfh-manual-dhl-link');
            const saveBtn = box ? box.querySelector('.wcfh-save-manual-dhl-link') : null;
            if (saveBtn) saveBtn.removeAttribute('data-reassign-from');
            if (saveBtn) saveBtn.removeAttribute('data-merge-into-tracking');
        });

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-remove-dhl-btn');
            if (!btn) return;
            if (!window.confirm('Remove all DHL shipping information from this order? This will not delete the order.')) {
                return;
            }
            btn.disabled = true;
            const row = btn.closest('tr');
            const body = new URLSearchParams();
            body.append('action', 'wcfh_dhl_unlink_ajax');
            body.append('nonce', btn.getAttribute('data-nonce'));
            body.append('order_id', btn.getAttribute('data-order-id'));
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function(response) { return response.json(); })
                .then(function(result) {
                    if (!result || !result.success) {
                        throw new Error(result && result.data && result.data.message ? result.data.message : 'The DHL information could not be removed.');
                    }
                    if (result.data && result.data.remove_row && row) {
                        const rowIndex = orderRows.indexOf(row);
                        if (rowIndex !== -1) orderRows.splice(rowIndex, 1);
                        row.remove();
                        showAjaxNotice('success', result.data.message, 'DHL Shipping: ');
                        applyFilters();
                        return;
                    }
                    if (row) {
                        const linkedNumbers = row.querySelector('.wcfh-dhl-linked-numbers');
                        if (linkedNumbers) {
                            linkedNumbers.replaceChildren();
                            linkedNumbers.hidden = true;
                        }
                        const linkModal = row.querySelector('.wcfh-manual-dhl-link');
                        if (linkModal) {
                            linkModal.hidden = false;
                            const trackingInput = linkModal.querySelector('.wcfh-manual-dhl-tracking');
                            const waybillInput = linkModal.querySelector('.wcfh-manual-dhl-waybill');
                            const resultEl = linkModal.querySelector('.wcfh-manual-dhl-link-result');
                            if (trackingInput) trackingInput.value = '';
                            if (waybillInput) waybillInput.value = '';
                            if (resultEl) resultEl.textContent = '';
                        }
                        const statusFlag = row.querySelector('.wcfh-fulfillment-flag-cell');
                        if (statusFlag && result.data.fulfillment_flag) {
                            statusFlag.innerHTML = result.data.fulfillment_flag;
                        }
                        row.querySelectorAll('.wcfh-delivery-tag').forEach(function(node) { node.remove(); });
                        row.classList.remove('wcfh-st-delivered', 'wcfh-delivered-alt', 'wcfh-st-dhl', 'wcfh-dhl-alt', 'wcfh-st-today', 'wcfh-delivery-today-alt', 'wcfh-st-dn', 'wcfh-st-label', 'wcfh-st-done');
                        if (result.data.row_class) {
                            row.classList.add(result.data.row_class);
                        }
                        row.querySelectorAll('.wcfh-reassign-dhl-btn').forEach(function(node) { node.remove(); });
                        row.querySelectorAll('.wcfh-dhl-reassignment-note').forEach(function(node) { node.remove(); });
                        row.dataset.fulfillmentStatus = result.data.fulfillment_status || 'unprocessed';
                        row.dataset.sortFulfillment = result.data.fulfillment_label || 'Unprocessed';
                        row.dataset.sortDhlDate = '';
                        const shipDate = row.querySelector('.wcfh-dhl-ship-date-cell');
                        if (shipDate) shipDate.textContent = '—';
                        if (typeof refreshRowAlternation === 'function') refreshRowAlternation();
                    }
                    restoreDefaultRowOrder();
                    showAjaxNotice('success', result.data.message, 'DHL Shipping: ');
                    applyFilters();
                })
                .catch(function(error) {
                    alert(error.message || 'The DHL information could not be removed.');
                    btn.disabled = false;
                });
        });

        function showAjaxNotice(type, message, label, scrollToNotice = true) {
            if (!ajaxNoticesEl) return;
            ajaxNoticesEl.innerHTML = '';

            const noticeDiv = document.createElement('div');
            noticeDiv.className = 'notice ' + (type === 'success' ? 'notice-success' : 'notice-error') + ' is-dismissible';

            const p = document.createElement('p');
            const strong = document.createElement('strong');
            strong.textContent = label || (type === 'success' ? 'APC Cancellation: ' : 'APC Cancellation Error: ');
            p.appendChild(strong);
            p.appendChild(document.createTextNode(message));
            noticeDiv.appendChild(p);

            const dismissBtn = document.createElement('button');
            dismissBtn.type = 'button';
            dismissBtn.className = 'notice-dismiss';
            dismissBtn.innerHTML = '<span class="screen-reader-text">Dismiss this notice.</span>';
            dismissBtn.addEventListener('click', function() {
                noticeDiv.remove();
            });
            noticeDiv.appendChild(dismissBtn);

            ajaxNoticesEl.appendChild(noticeDiv);
            if (scrollToNotice) noticeDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        function loadPdfLib() {
            if (window.PDFLib) {
                return Promise.resolve(window.PDFLib);
            }
            return new Promise(function(resolve, reject) {
                const script = document.createElement('script');
                script.src = 'https://cdnjs.cloudflare.com/ajax/libs/pdf-lib/1.17.1/pdf-lib.min.js';
                script.onload = function() {
                    if (window.PDFLib) {
                        resolve(window.PDFLib);
                    } else {
                        reject(new Error('The PDF merging library did not load.'));
                    }
                };
                script.onerror = function() {
                    reject(new Error('Could not load the PDF merging library.'));
                };
                document.head.appendChild(script);
            });
        }

        const mainForm = document.getElementById('wcfh-main-form');
        // Mirror the table's horizontal scroll bar above the list.
        (function() {
            const top = document.getElementById('wcfh-scroll-top');
            const main = document.getElementById('wcfh-scroll-main');
            if (!top || !main) return;
            const sync = function() {
                top.firstElementChild.style.width = main.scrollWidth + 'px';
                top.style.display = main.scrollWidth > main.clientWidth ? '' : 'none';
            };
            let lock = false;
            top.addEventListener('scroll', function() { if (lock) { lock = false; return; } lock = true; main.scrollLeft = top.scrollLeft; });
            main.addEventListener('scroll', function() { if (lock) { lock = false; return; } lock = true; top.scrollLeft = main.scrollLeft; });
            window.addEventListener('resize', sync);
            if (window.ResizeObserver) new ResizeObserver(sync).observe(main.querySelector('table'));
            sync();
        })();
        (function() {
            const modal = document.createElement('div');
            modal.className = 'wcfh-note-modal';
            modal.innerHTML = '<div class="wcfh-note-box"><h3 style="margin:0 0 4px;"></h3><p style="margin:0 0 8px;color:#50575e;font-size:12px;">Printed under this product on the delivery note and saved to the order.</p><textarea rows="5"></textarea><p style="margin:10px 0 0;text-align:right;"><button type="button" class="button wcfh-note-cancel">Cancel</button> <button type="button" class="button button-primary wcfh-note-save">Save note</button></p></div>';
            document.body.appendChild(modal);
            const title = modal.querySelector('h3');
            const area = modal.querySelector('textarea');
            let activeField = null;
            let activeBtn = null;
            const close = function() { modal.classList.remove('open'); activeField = null; activeBtn = null; };
            document.addEventListener('click', function(e) {
                const btn = e.target.closest('.wcfh-dn-note-btn');
                if (!btn) return;
                activeBtn = btn;
                activeField = btn.closest('.wcfh-dn-line').querySelector('.wcfh-dn-note-field');
                title.textContent = 'Product note - Order #' + btn.getAttribute('data-order');
                area.value = activeField ? activeField.value : '';
                modal.classList.add('open');
                area.focus();
            });
            modal.querySelector('.wcfh-note-cancel').addEventListener('click', close);
            modal.addEventListener('click', function(e) { if (e.target === modal) close(); });
            document.addEventListener('keydown', function(e) { if (e.key === 'Escape' && modal.classList.contains('open')) close(); });
            modal.querySelector('.wcfh-note-save').addEventListener('click', function() {
                if (activeField && activeBtn) {
                    activeField.value = area.value.trim();
                    activeBtn.textContent = '📝 ' + (activeField.value !== '' ? 'Note ✓' : 'Note');
                    const shown = activeBtn.closest('.wcfh-dn-line').querySelector('.wcfh-dn-note-display');
                    if (shown) {
                        shown.querySelector('span').textContent = activeField.value;
                        shown.style.display = activeField.value !== '' ? '' : 'none';
                    }
                }
                if (activeField && activeBtn) {
                    const noteBody = new URLSearchParams();
                    noteBody.append('action', 'wcfh_save_dn_note');
                    noteBody.append('nonce', shipDraftNonce);
                    const noteIds = activeField.name.match(/\d+/g);
                    noteBody.append('order_id', noteIds[0]);
                    noteBody.append('item_id', noteIds[1]);
                    noteBody.append('note', activeField.value);
                    fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: noteBody })
                        .then(function(res) { return res.json(); })
                        .then(function(data) { if (!data || !data.success) { alert('The note could not be saved to the order.'); } })
                        .catch(function() { alert('The note could not be saved to the order.'); });
                }
                close();
            });
        })();
        // Keep the APC Labels and Delivery Notes destination buttons in step.
        document.querySelectorAll('.wcfh-dest-radio').forEach(function(radio) {
            radio.addEventListener('change', function() {
                document.querySelectorAll('.wcfh-dest-radio[value="' + radio.value + '"]').forEach(function(other) { other.checked = true; });
            });
        });
        const emailLabelsBtn = document.getElementById('wcfh-email-apc-labels-btn');
        if (mainForm && emailLabelsBtn) {
            mainForm.addEventListener('submit', async function(event) {
                const submitValue = event.submitter ? event.submitter.value : '';
                if (submitValue !== 'email_apc_labels' && submitValue !== 'preview_apc_labels') {
                    return;
                }
                event.preventDefault();
                const isPreview = submitValue === 'preview_apc_labels';

                const selectedIds = Array.from(mainForm.querySelectorAll('input[name="order_ids[]"]:checked'))
                    .map(function(input) { return input.value; });
                if (selectedIds.length === 0) {
                    showAjaxNotice('error', 'Select at least one order with an active APC consignment.');
                    return;
                }

                const targetRadio = mainForm.querySelector('input[name="wcfh_despatch_target"]:checked');
                const targetLocation = targetRadio ? targetRadio.value : 'loc1';
                const actionBtn = event.submitter;
                const originalText = actionBtn.textContent;
                // Open the tab synchronously so popup blockers allow it.
                const previewWin = isPreview ? window.open('', '_blank') : null;
                emailLabelsBtn.disabled = true;
                actionBtn.disabled = true;
                actionBtn.textContent = 'Preparing labels...';

                try {
                    const nonce = <?php echo wp_json_encode( wp_create_nonce( 'wcfh_email_apc_labels' ) ); ?>;
                    const prepareBody = new URLSearchParams();
                    prepareBody.append('action', 'wcfh_prepare_apc_label_email');
                    prepareBody.append('nonce', nonce);
                    prepareBody.append('target_location', targetLocation);
                    if (isPreview) prepareBody.append('preview', '1');
                    prepareBody.append('order_ids', selectedIds.join(','));

                    const prepareResponse = await fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: prepareBody.toString()
                    });
                    const prepareResult = await prepareResponse.json();
                    if (!prepareResponse.ok || !prepareResult.success) {
                        throw new Error(prepareResult && prepareResult.data && prepareResult.data.message ? prepareResult.data.message : 'Could not load the selected APC labels.');
                    }

                    actionBtn.textContent = 'Merging PDF labels...';
                    const pdfLib = await loadPdfLib();
                    const mergedPdf = await pdfLib.PDFDocument.create();
                    for (const label of prepareResult.data.labels) {
                        const raw = atob(label.b64);
                        const pdfBytes = new Uint8Array(raw.length);
                        for (let i = 0; i < raw.length; i++) {
                            pdfBytes[i] = raw.charCodeAt(i);
                        }
                        const sourcePdf = await pdfLib.PDFDocument.load(pdfBytes);
                        const pages = await mergedPdf.copyPages(sourcePdf, sourcePdf.getPageIndices());
                        pages.forEach(function(page) { mergedPdf.addPage(page); });
                    }
                    const mergedBytes = await mergedPdf.save();
                    if (isPreview) {
                        const previewUrl = URL.createObjectURL(new Blob([mergedBytes], { type: 'application/pdf' }));
                        if (!previewWin) {
                            throw new Error('Pop-up blocked. Allow pop-ups and try again.');
                        }
                        const markPrinted = function() {
                            const printedBody = new URLSearchParams();
                            printedBody.append('action', 'wcfh_mark_apc_labels_printed');
                            printedBody.append('nonce', nonce);
                            printedBody.append('order_ids', (prepareResult.data.order_ids || selectedIds).join(','));
                            fetch(ajaxUrl, {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                                body: printedBody.toString()
                            });
                        };
                        const previewDoc = previewWin.document;
                        previewDoc.open();
                        previewDoc.write('<!DOCTYPE html><html><head><title>APC Labels</title></head><body style="margin:0;font-family:Arial,sans-serif;background:#2c3338;"></body></html>');
                        previewDoc.close();
                        const toolbar = previewDoc.createElement('div');
                        toolbar.style.cssText = 'position:sticky;top:0;z-index:10;background:#1d2327;color:#fff;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;';
                        const title = previewDoc.createElement('strong');
                        title.textContent = 'APC Labels Preview';
                        const printButton = previewDoc.createElement('button');
                        printButton.type = 'button';
                        printButton.textContent = 'Print Labels';
                        printButton.disabled = true;
                        printButton.style.cssText = 'background:#2271b1;color:#fff;border:0;border-radius:4px;padding:8px 16px;font-weight:600;cursor:pointer;';
                        const frame = previewDoc.createElement('iframe');
                        frame.src = previewUrl;
                        frame.title = 'APC labels PDF';
                        frame.style.cssText = 'display:block;width:100%;height:calc(100vh - 50px);border:0;background:#fff;';
                        frame.addEventListener('load', function() {
                            printButton.disabled = false;
                        }, { once: true });
                        printButton.addEventListener('click', function() {
                            if (frame.contentWindow) {
                                frame.contentWindow.addEventListener('afterprint', markPrinted, { once: true });
                                frame.contentWindow.focus();
                                frame.contentWindow.print();
                            }
                        });
                        toolbar.appendChild(title);
                        toolbar.appendChild(printButton);
                        previewDoc.body.appendChild(toolbar);
                        previewDoc.body.appendChild(frame);
                        return;
                    }
                    const targetName = prepareResult.data.location_name || targetLocation;
                    const safeName = targetName.replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '') || targetLocation;
                    const now = new Date();
                    const pad = function(value) { return String(value).padStart(2, '0'); };
                    const filename = 'APC-Labels-' + safeName + '-' + now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()) + '-' + pad(now.getHours()) + pad(now.getMinutes()) + '.pdf';
                    const uploadBody = new FormData();
                    uploadBody.append('action', 'wcfh_email_merged_apc_labels');
                    uploadBody.append('nonce', nonce);
                    uploadBody.append('target_location', targetLocation);
                    const commentsField = mainForm.querySelector('textarea[name="wcfh_special_comments"]');
                    uploadBody.append('wcfh_special_comments', commentsField ? commentsField.value : '');
                    uploadBody.append('order_ids', selectedIds.join(','));
                    uploadBody.append('merged_pdf', new Blob([mergedBytes], { type: 'application/pdf' }), filename);

                    actionBtn.textContent = 'Emailing merged PDF...';
                    const sendResponse = await fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: uploadBody
                    });
                    const sendResult = await sendResponse.json();
                    if (!sendResponse.ok || !sendResult.success) {
                        throw new Error(sendResult && sendResult.data && sendResult.data.message ? sendResult.data.message : 'Could not email the merged APC labels.');
                    }

                    showAjaxNotice('success', sendResult.data.message, 'APC Labels: ');
                    const targetLabel = '✉ Sent to ' + (sendResult.data.target_name || targetName);
                    (sendResult.data.order_ids || selectedIds).forEach(function(orderId) {
                        const safeOrderId = parseInt(orderId, 10);
                        if (!Number.isFinite(safeOrderId)) return;
                        const checkbox = mainForm.querySelector('input[name="order_ids[]"][value="' + safeOrderId + '"]');
                        const statusCell = checkbox ? checkbox.closest('tr').querySelector('.wcfh-status-cell') : null;
                        if (!statusCell) return;
                        const existingBadge = statusCell.querySelector('.wcfh-email-badge');
                        if (existingBadge) existingBadge.remove();
                        const badge = document.createElement('span');
                        badge.className = 'wcfh-email-badge';
                        badge.style.cssText = 'display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:10px; margin-bottom:3px;';
                        badge.textContent = targetLabel;
                        statusCell.appendChild(badge);
                        statusCell.appendChild(document.createElement('br'));
                    });
                } catch (error) {
                    if (previewWin) previewWin.close();
                    showAjaxNotice('error', error && error.message ? error.message : 'Could not merge APC labels.', 'APC Labels Error: ');
                } finally {
                    emailLabelsBtn.disabled = false;
                    actionBtn.disabled = false;
                    actionBtn.textContent = originalText;
                }
            });
        }

        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.wcfh-cancel-apc-btn');
            if (!btn) return;

            if (!window.confirm('Are you sure you want to cancel this APC consignment?')) {
                return;
            }

            const orderId = btn.getAttribute('data-order-id');
            const nonce   = btn.getAttribute('data-nonce');
            const row     = btn.closest('tr.wcfh-order-row');

            btn.disabled = true;
            const originalText = btn.textContent;
            btn.textContent = 'Cancelling...';

            const body = new URLSearchParams();
            body.append('action', 'wcfh_cancel_apc_consignment');
            body.append('order_id', orderId);
            body.append('nonce', nonce);

            fetch(ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: body.toString()
            })
            .then(function(response) {
                return response.json().catch(function() {
                    throw new Error('Invalid server response (HTTP ' + response.status + ').');
                });
            })
            .then(function(res) {
                if (res && res.success) {
                    const data = res.data || {};
                    showAjaxNotice('success', data.message || 'APC consignment cancelled.');

                    if (row) {
                        row.setAttribute('data-fulfillment-status', data.fulfillment_status || 'unprocessed');
                        const flagCell = row.querySelector('.wcfh-fulfillment-flag-cell');
                        if (flagCell && data.fulfillment_flag) flagCell.innerHTML = data.fulfillment_flag;
                        if (data.wc_status) {
                            row.setAttribute('data-wc-status', data.wc_status);
                            const wcLabel = row.querySelector('.wcfh-wc-status-label');
                            if (wcLabel) {
                                wcLabel.textContent = data.wc_status;
                            }
                        }

                        const statusCell = row.querySelector('.wcfh-status-cell');
                        if (statusCell) {
                            statusCell.innerHTML = '';
                            if (data.has_po && data.po_display) {
                                const poBadge = document.createElement('span');
                                poBadge.style.cssText = 'display:inline-block; background:#e7f5ea; color:#1e7e34; padding:2px 6px; border-radius:3px; font-size:11px; margin-bottom:4px;';
                                poBadge.textContent = '✓ ' + data.po_display;
                                statusCell.appendChild(poBadge);
                                statusCell.appendChild(document.createElement('br'));
                            }
                            if (data.cancelled_ref) {
                                const cancelBadge = document.createElement('span');
                                cancelBadge.style.cssText = 'display:inline-block; background:#fcf0f1; color:#b32d2e; border:1px solid #f0b8bc; padding:2px 6px; border-radius:3px; font-size:11px; margin-bottom:4px;';
                                cancelBadge.textContent = '✕ APC Cancelled (' + data.cancelled_ref + ')';
                                statusCell.appendChild(cancelBadge);
                            } else if (!data.has_po) {
                                const pendingSpan = document.createElement('span');
                                pendingSpan.style.cssText = 'color:#888; font-size:12px;';
                                pendingSpan.textContent = 'Pending';
                                statusCell.appendChild(pendingSpan);
                            }
                        }
                        applyFilters();
                    }
                } else {
                    const errMsg = (res && res.data && res.data.message) ? res.data.message : 'Could not cancel APC consignment.';
                    showAjaxNotice('error', errMsg);
                    btn.disabled = false;
                    btn.textContent = originalText;
                }
            })
            .catch(function(err) {
                showAjaxNotice('error', err && err.message ? err.message : 'Network error while cancelling APC consignment.');
                btn.disabled = false;
                btn.textContent = originalText;
            });
        });

        const syncApcBtn = document.getElementById('wcfh-sync-apc-btn');
        if (syncApcBtn) {
            syncApcBtn.addEventListener('click', function() {
                syncApcBtn.disabled = true;
                syncApcBtn.textContent = 'Syncing with APC...';

                const body = new URLSearchParams();
                body.append('action', 'wcfh_sync_apc_statuses');
                body.append('nonce', <?php echo wp_json_encode( wp_create_nonce( 'wcfh_sync_apc_nonce' ) ); ?>);

                fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: body.toString()
                })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (res && res.success) {
                        showAjaxNotice('success', res.data.message, 'APC Sync: ');
                        if ((res.data.cancelled && res.data.cancelled.length > 0) ||
                            (res.data.restored && res.data.restored.length > 0)) {
                            setTimeout(function() { window.location.reload(); }, 1500);
                        }
                    } else {
                        showAjaxNotice('error', (res && res.data && res.data.message) ? res.data.message : 'Sync failed.', 'APC Sync Error: ');
                    }
                })
                .catch(function() {
                    showAjaxNotice('error', 'Network error while syncing with APC.', 'APC Sync Error: ');
                })
                .finally(function() {
                    syncApcBtn.disabled = false;
                    syncApcBtn.textContent = '🔄 Sync APC Statuses';
                });
            });
        }

        document.querySelectorAll('.wcfh-box-input').forEach(function(input) {
            input.addEventListener('change', function() {
                const boxes = Math.max(1, parseInt(this.value, 10) || 1);
                const unitW = parseFloat(this.getAttribute('data-unit-weight')) || 8.0;
                const targetId = this.getAttribute('data-target-weight');
                const weightEl = document.getElementById(targetId);
                if (weightEl) {
                    weightEl.value = (boxes * unitW).toFixed(1).replace(/\.0$/, '');
                }
            });
        });
    })();
    </script>
    <?php
}

function wcfh_casafan_po_history_key( $po ) {
    if ( preg_match( '/(\d+)/', (string) $po, $match ) ) {
        return 'po:' . ltrim( $match[1], '0' );
    }
    return 'raw:' . strtolower( preg_replace( '/\s+/', '', trim( (string) $po ) ) );
}

function wcfh_get_casafan_po_history() {
    global $wpdb;
    $history       = array_values( array_filter( (array) get_option( 'wcfh_casafan_po_history', array() ), 'is_array' ) );
    if ( get_option( 'wcfh_casafan_po_history_backfilled' ) ) {
        usort( $history, function( $a, $b ) {
            return (int) ( $b['placed_ts'] ?? 0 ) <=> (int) ( $a['placed_ts'] ?? 0 );
        } );
        return $history;
    }
    $lock_name = 'wcfh_casafan_po_send_' . get_current_blog_id();
    if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) ) {
        usort( $history, function( $a, $b ) {
            return (int) ( $b['placed_ts'] ?? 0 ) <=> (int) ( $a['placed_ts'] ?? 0 );
        } );
        return $history;
    }
    $history = array_values( array_filter( (array) get_option( 'wcfh_casafan_po_history', array() ), 'is_array' ) );
    if ( get_option( 'wcfh_casafan_po_history_backfilled' ) ) {
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        usort( $history, function( $a, $b ) {
            return (int) ( $b['placed_ts'] ?? 0 ) <=> (int) ( $a['placed_ts'] ?? 0 );
        } );
        return $history;
    }
    $legacy_groups = array();

    foreach ( wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array_keys( wc_get_order_statuses() ),
        'limit'      => -1,
        'meta_key'   => '_casafan_po_number',
        'meta_compare' => 'EXISTS',
    ) ) as $order ) {
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) || $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            continue;
        }
        $po = trim( (string) $order->get_meta( '_casafan_po_number' ) );
        $po_key = wcfh_casafan_po_history_key( $po );
        if ( $po === '' ) {
            continue;
        }
        if ( ! isset( $legacy_groups[ $po_key ] ) ) {
            preg_match( '/(\d+)/', $po, $po_digits );
            $legacy_groups[ $po_key ] = array(
                'po'         => isset( $po_digits[1] ) ? 'PO ' . $po_digits[1] : wcfh_format_casafan_po( $po ),
                'placed_ts'  => 0,
                'references' => array(),
                'orders'     => array(),
                'to'         => array(),
                'cc'         => array(),
                'address'    => '',
                'sender'     => 'Historical WooCommerce order data',
                'source'     => 'legacy',
            );
        }
        $placed_at = (string) $order->get_meta( '_wcfh_casafan_po_placed_at' );
        $timestamp = 0;
        if ( $placed_at !== '' ) {
            try {
                $timestamp = ( new DateTime( $placed_at, wp_timezone() ) )->getTimestamp();
            } catch ( Exception $e ) {
                $timestamp = 0;
            }
        }
        if ( ! $timestamp ) {
            $date = $order->get_date_modified() ?: $order->get_date_created();
            $timestamp = $date ? $date->getTimestamp() : 0;
        }
        $matched_event = null;
        foreach ( (array) $order->get_meta( '_wcfh_casafan_po_events' ) as $candidate_event ) {
            if ( is_array( $candidate_event ) && wcfh_casafan_po_history_key( $candidate_event['po'] ?? '' ) === wcfh_casafan_po_history_key( $po ) ) {
                $matched_event = $candidate_event;
                break;
            }
        }
        if ( ! empty( $matched_event['placed_ts'] ) ) {
            $timestamp = (int) $matched_event['placed_ts'];
        }
        if ( $legacy_groups[ $po_key ]['placed_ts'] === 0 || $timestamp < $legacy_groups[ $po_key ]['placed_ts'] ) {
            $legacy_groups[ $po_key ]['placed_ts'] = $timestamp;
        }
        preg_match( '/(\\d+)/', $po, $po_number_match );
        $legacy_po_number = isset( $po_number_match[1] ) ? $po_number_match[1] : '';
        $reference = is_array( $matched_event ) && ! empty( $matched_event['reference'] )
            ? (string) $matched_event['reference']
            : 'PO ' . $legacy_po_number . '/' . $order->get_order_number();
        $legacy_groups[ $po_key ]['references'][] = $reference;
        $items = is_array( $matched_event ) && is_array( $matched_event['items'] ?? null ) ? $matched_event['items'] : array();
        if ( empty( $items ) ) {
            foreach ( $order->get_items() as $item ) {
                $product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
                $items[] = array(
                    'qty' => (int) $item->get_quantity(),
                    'sku' => $product && $product->get_sku() ? $product->get_sku() : 'NO-SKU',
                );
            }
        }
        $legacy_groups[ $po_key ]['orders'][] = array(
            'order_id'     => (int) $order->get_id(),
            'order_number' => (string) $order->get_order_number(),
            'order_url'    => method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : '',
            'items'        => $items,
        );
    }

    $history_before_reconcile = wp_json_encode( $history );
    $history_by_po = array();
    foreach ( $history as $entry ) {
        $po_key = wcfh_casafan_po_history_key( $entry['po'] ?? '' );
        if ( ! isset( $history_by_po[ $po_key ] ) ) {
            $history_by_po[ $po_key ] = $entry;
            continue;
        }
        $current = $history_by_po[ $po_key ];
        $primary = ( $current['source'] ?? 'legacy' ) === 'email' ? $current : ( ( $entry['source'] ?? 'legacy' ) === 'email' ? $entry : $current );
        $secondary = $primary === $current ? $entry : $current;
        $primary['orders'] = array_values( array_filter( (array) ( $primary['orders'] ?? array() ), 'is_array' ) );
        $order_ids = array_fill_keys( array_filter( array_map( function( $item ) {
            return (int) ( $item['order_id'] ?? 0 );
        }, $primary['orders'] ) ), true );
        foreach ( (array) ( $secondary['orders'] ?? array() ) as $history_order ) {
            if ( ! isset( $order_ids[ (int) ( $history_order['order_id'] ?? 0 ) ] ) ) {
                $primary['orders'][] = $history_order;
            }
        }
        $primary['references'] = array_values( array_unique( array_merge(
            array_filter( (array) ( $primary['references'] ?? array() ) ),
            array_filter( (array) ( $secondary['references'] ?? array() ) )
        ) ) );
        $primary['placed_ts'] = min(
            (int) ( $primary['placed_ts'] ?? 0 ) ?: PHP_INT_MAX,
            (int) ( $secondary['placed_ts'] ?? 0 ) ?: PHP_INT_MAX
        );
        if ( $primary['placed_ts'] === PHP_INT_MAX ) {
            $primary['placed_ts'] = 0;
        }
        $primary['source'] = in_array( 'email', array( $current['source'] ?? 'legacy', $entry['source'] ?? 'legacy' ), true ) ? 'email' : 'legacy';
        $history_by_po[ $po_key ] = $primary;
    }
    foreach ( $legacy_groups as $po_key => $legacy ) {
        if ( ! isset( $history_by_po[ $po_key ] ) ) {
            $history_by_po[ $po_key ] = $legacy;
            continue;
        }
        if ( ( $history_by_po[ $po_key ]['source'] ?? 'legacy' ) !== 'email' ) {
            $history_by_po[ $po_key ] = $legacy;
            continue;
        }
        $existing_order_ids = array_fill_keys( array_filter( array_map( function( $item ) {
            return (int) ( $item['order_id'] ?? 0 );
        }, (array) $history_by_po[ $po_key ]['orders'] ) ), true );
        foreach ( (array) $legacy['orders'] as $legacy_order ) {
            if ( ! isset( $existing_order_ids[ (int) ( $legacy_order['order_id'] ?? 0 ) ] ) ) {
                $history_by_po[ $po_key ]['orders'][] = $legacy_order;
                $history_by_po[ $po_key ]['references'][] = $legacy['references'][ array_search( $legacy_order, $legacy['orders'], true ) ] ?? '';
            }
        }
        $history_by_po[ $po_key ]['references'] = array_values( array_filter( array_unique( $history_by_po[ $po_key ]['references'] ) ) );
    }
    $history = array_values( $history_by_po );
    usort( $history, function( $a, $b ) {
        return (int) ( $b['placed_ts'] ?? 0 ) <=> (int) ( $a['placed_ts'] ?? 0 );
    } );
    if ( wp_json_encode( $history ) !== $history_before_reconcile && false === update_option( 'wcfh_casafan_po_history', $history, false ) ) {
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        return $history;
    }
    update_option( 'wcfh_casafan_po_history_backfilled', '1', false );
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    return $history;
}

// 6. Send Sequential PO Email to Casafan
function wcfh_send_casafan_po_email( $order_ids, $xero_invoices, $selected_items = array(), $posted_notes = array(), $note = '', $custom_address = '', $preview_only = false ) {
    $to_raw = wcfh_sanitize_email_list( get_option( 'wcfh_casafan_email', 'casa@henleyfan.com' ) );
    $to     = array_values( array_filter( array_map( 'trim', explode( ',', $to_raw ) ) ) );
    if ( empty( $to ) ) {
        return new WP_Error( 'wcfh_casafan_recipients_missing', 'No valid Casafan recipient email address is configured.' );
    }
    $cc_emails    = array_filter( array_map( 'trim', explode( ',', wcfh_sanitize_email_list( get_option( 'wcfh_casafan_cc_emails', '' ) ) ) ) );
    $cc_emails    = array_values( array_diff( $cc_emails, $to ) );
    $po_num       = (int) get_option( 'wcfh_next_po_number', 2952 );
    $po_reference = 'PO ' . $po_num;
    $subject      = sprintf( 'PO %d - New Purchase Order from Henley Fan', $po_num );
    $admin_name   = trim( (string) get_option( 'wcfh_fulfillment_admin_name', '' ) );
    $message      = trim( sanitize_textarea_field( get_option( 'wcfh_casafan_standard_message', "Hello Casafan Team,\n\nPlease process the following purchase order." ) ) );
    $address      = trim( '' !== $custom_address ? $custom_address : (string) get_option( 'wcfh_casafan_delivery_address', '' ) );
    $rows         = array();
    $pending      = array();
    foreach ( $order_ids as $id ) {
        $order = wc_get_order( $id );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }
        $xero_inv = isset( $xero_invoices[ $id ] ) ? sanitize_text_field( $xero_invoices[ $id ] ) : '';
        $posted_selection = isset( $selected_items[ $id ] ) && is_array( $selected_items[ $id ] ) ? $selected_items[ $id ] : array();
        $items            = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $picked = isset( $posted_selection[ $item_id ] ) && is_array( $posted_selection[ $item_id ] ) ? $posted_selection[ $item_id ] : null;
            if ( null !== $picked && empty( $picked['include'] ) ) {
                continue;
            }
            $qty     = null !== $picked ? min( (int) $item->get_quantity(), max( 1, (int) ( $picked['qty'] ?? $item->get_quantity() ) ) ) : (int) $item->get_quantity();
            $product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
            $sku     = $product && $product->get_sku() ? $product->get_sku() : 'NO-SKU';
            $item_note = isset( $posted_notes[ $id ][ $item_id ] )
                ? sanitize_textarea_field( $posted_notes[ $id ][ $item_id ] )
                : trim( (string) $item->get_meta( '_wcfh_dn_item_note' ) );
            $items[] = array(
                'qty'  => $qty,
                'sku'  => $sku,
                'name' => $item->get_name(),
                'note' => $item_note,
            );
        }
        if ( empty( $items ) ) {
            continue;
        }
        $customer_last_name = trim( (string) ( $order->get_shipping_last_name() ?: $order->get_billing_last_name() ) );
        $rows[] = array(
            'reference' => sprintf( 'PO %d/%s/%s', $po_num, $order->get_order_number(), $customer_last_name !== '' ? $customer_last_name : 'Unknown' ),
            'xero'      => $xero_inv,
            'items'     => $items,
        );
        $pending[] = array(
            'order' => $order,
            'xero'  => $xero_inv,
        );
    }

    if ( empty( $rows ) ) {
        return new WP_Error( 'wcfh_casafan_products_missing', 'None of the selected orders has a selected product to send.' );
    }

    $cell = 'border:1px solid #c8d6c9;padding:7px 9px;vertical-align:top;';
    $body = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#222;max-width:720px">';
    if ( '' !== $message ) {
        $body .= '<div>' . nl2br( esc_html( $message ) ) . '</div>';
    }
    $body .= '<div style="border:2px solid #8bb596;border-radius:4px;padding:14px 16px;margin:16px 0;background:#fff;">';
    $references = array_map( function( $row ) {
        return $row['reference'];
    }, $rows );
    $body .= '<p style="font-size:18px;margin:0 0 14px"><strong>Our ref: ' . esc_html( implode( ' / ', $references ) ) . '</strong></p>';
    if ( '' !== $note ) {
        $body .= '<div style="background:#fff6d6;border-left:4px solid #e0a800;padding:10px 14px;margin:14px 0"><strong>Order note:</strong><br>' . nl2br( esc_html( $note ) ) . '</div>';
    }
    foreach ( $rows as $row ) {
        $body .= '<table style="border-collapse:collapse;width:100%;font-size:13px;margin:0 0 8px"><thead><tr style="background:#e3f4e8"><th style="' . $cell . 'width:55px;text-align:left">Qty</th><th style="' . $cell . 'width:120px;text-align:left">SKU</th><th style="' . $cell . 'text-align:left">Product</th></tr></thead><tbody>';
        foreach ( $row['items'] as $item_index => $item ) {
            $product_note = $item['note'] !== '' ? '<div style="display:block;margin-top:6px;background:#fff6d6;border-left:4px solid #e0a800;border-radius:3px;padding:6px 8px;color:#222;font-size:14px;font-weight:normal;line-height:1.4;">Note: ' . nl2br( esc_html( $item['note'] ) ) . '</div>' : '';
            $body .= '<tr' . ( $item_index % 2 ? ' style="background:#f6faf7"' : '' ) . '><td style="' . $cell . '">' . esc_html( $item['qty'] ) . '</td><td style="' . $cell . '">' . esc_html( $item['sku'] ) . '</td><td style="' . $cell . '">' . esc_html( $item['name'] ) . $product_note . '</td></tr>';
        }
        $body .= '</tbody></table>';
    }
    $bill_name  = trim( (string) get_option( 'wcfh_dn_company_name', 'The Henley Fan Company Ltd' ) );
    $bill_addr  = trim( (string) get_option( 'wcfh_dn_company_address', "Unit 1, 22 Harrison Close\nTwyford, Berkshire, RG10 0LL" ) );
    $bill_addr  = preg_replace( '/^Unit\s+1,\s*/i', '', $bill_addr );
    $bill_phone = trim( (string) get_option( 'wcfh_dn_company_phone', '01256 636 509' ) );
    // Always show the delivery and billing details together.
    {
        $address_lines = '' !== $address ? preg_split( '/\r\n|\r|\n/', $address ) : array();
        $address_html  = implode( '<br>', array_map( function( $line ) {
            $characters = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
            return implode( '<span aria-hidden="true" style="font-size:0;line-height:0">&#8203;</span>', array_map( 'esc_html', $characters ) );
        }, $address_lines ) );
        $address_html = '<div class="wcfh-po-address" style="color:#222;text-decoration:none!important">' . ( '' !== $address ? $address_html : 'Not specified' ) . '</div>';
        $body .= '<table role="presentation" style="border-collapse:collapse;width:100%;margin:16px 0;background:#eaf7ed;"><tr>';
        $body .= '<td style="width:50%;padding:10px 14px;border-left:4px solid #1e8e3e;vertical-align:top;color:#222;text-decoration:none!important"><strong style="color:#222;text-decoration:none!important">Deliver to:</strong><br>' . $address_html . '</td>';
        $bill_plain = function( $text ) {
            $characters = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
            return implode( '<span aria-hidden="true" style="font-size:0;line-height:0">&#8203;</span>', array_map( 'esc_html', $characters ) );
        };
        $bill_name_html  = $bill_plain( $bill_name !== '' ? $bill_name : 'Not specified' );
        $bill_addr_html  = implode( '<br>', array_map( $bill_plain, preg_split( '/\r\n|\r|\n/', $bill_addr ) ) );
        $bill_phone_html = $bill_phone !== '' ? $bill_plain( $bill_phone ) : '';
        $body .= '<td style="width:50%;padding:10px 14px;border-left:1px solid #b9d6c1;vertical-align:top;color:#222"><strong>Bill to:</strong><br>' . $bill_name_html . ( $bill_addr !== '' ? '<br>' . $bill_addr_html : '' ) . ( $bill_phone_html !== '' ? '<br>Tel: ' . $bill_phone_html : '' ) . '<br>VAT No: ' . $bill_plain( 'GB213773712' ) . '<br>Company Reg No: ' . $bill_plain( '07401225' ) . '<br>EORI: ' . $bill_plain( 'GB213773712000' ) . '</td>';
        $body .= '</tr></table>';
    }
    $sender_name  = $admin_name !== '' ? $admin_name : 'Henley Fan Purchasing';
    $body .= '</div><p>Kind regards,<br><strong>' . esc_html( $sender_name ) . '</strong></p>';
    $footer = trim( (string) get_option(
        'wcfh_casafan_email_footer',
        'This e-mail including any attachments is confidential and may be legally privileged. It is intended solely for the use of the individual to whom it is addressed. If you are not the intended recipient, be advised that you have received this e-mail in error and that any use, dissemination, forwarding, printing or copying of this e-mail is strictly prohibited. All our quotes/proformas are valid for 30 days only and subject to our standard terms and conditions which are available on request.'
    ) );
    if ( '' !== $footer ) {
        $body .= '<div style="margin-top:14px;color:#50575e;font-size:10px;line-height:1.45;">' . nl2br( esc_html( $footer ) ) . '</div>';
    }
    $body .= '</div>';

    if ( $preview_only ) {
        return array(
            'subject' => $subject,
            'body'    => $body,
        );
    }

    $headers = array( 'Content-Type: text/html; charset=UTF-8' );
    foreach ( $cc_emails as $cc_email ) {
        $headers[] = 'Cc: ' . $cc_email;
    }
    if ( false === update_option( 'wcfh_next_po_number', $po_num + 1 ) ) {
        return new WP_Error( 'wcfh_casafan_counter_failed', 'The next Casafan PO number could not be reserved, so no email was sent. Please try again.' );
    }
    $sent = wp_mail( $to, $subject, $body, $headers );
    if ( ! $sent ) {
        $current_next = (int) get_option( 'wcfh_next_po_number', 0 );
        if ( $current_next === $po_num + 1 && false === update_option( 'wcfh_next_po_number', $po_num ) ) {
            return new WP_Error( 'wcfh_casafan_counter_failed', 'The email was not sent and the PO reservation could not be rolled back. Do not resend until the PO counter is checked in Settings.' );
        }
    }

    if ( $sent ) {
        $history_order_ids = array();
        foreach ( $pending as $index => $entry ) {
            $order = $entry['order'];
            if ( $entry['xero'] !== '' ) {
                $order->update_meta_data( '_xero_invoice_number', $entry['xero'] );
            }
            $order->update_meta_data( '_casafan_po_number', $po_reference );
            $order->update_meta_data( '_wcfh_casafan_po_placed_at', current_time( 'mysql' ) );
            $po_events = (array) $order->get_meta( '_wcfh_casafan_po_events' );
            $po_events[] = array(
                'po'        => $po_reference,
                'placed_ts' => time(),
                'reference' => $rows[ $index ]['reference'] ?? '',
                'items'     => $rows[ $index ]['items'] ?? array(),
            );
            $order->update_meta_data( '_wcfh_casafan_po_events', $po_events );
            wcfh_advance_fulfillment_status( $order, 'placed' );
            $order->add_order_note( sprintf( '%s emailed to %s (Xero Inv: %s).', $po_reference, implode( ', ', array_merge( $to, $cc_emails ) ), $entry['xero'] ?: 'N/A' ) );
            $order->save();
            $history_order_ids[] = (int) $order->get_id();
        }
        $history_orders = array();
        foreach ( $rows as $index => $row ) {
            $history_orders[] = array(
                'order_id'     => $history_order_ids[ $index ] ?? 0,
                'order_number' => preg_match( '/^PO\\s*\\d+\\/([^\\/]+)/', $row['reference'], $ref_match ) ? $ref_match[1] : '',
                'order_url'    => isset( $pending[ $index ]['order'] ) && method_exists( $pending[ $index ]['order'], 'get_edit_order_url' ) ? $pending[ $index ]['order']->get_edit_order_url() : '',
                'items'        => $row['items'],
            );
        }
        $history = (array) get_option( 'wcfh_casafan_po_history', array() );
        $history[] = array(
            'po'          => $po_reference,
            'placed_ts'   => time(),
            'references'  => array_column( $rows, 'reference' ),
            'orders'      => $history_orders,
            'to'          => $to,
            'cc'          => $cc_emails,
            'address'     => $address,
            'note'        => $note,
            'sender'      => $admin_name !== '' ? $admin_name : wp_get_current_user()->display_name,
            'subject'     => $subject,
            'source'      => 'email',
        );
        if ( false === update_option( 'wcfh_casafan_po_history', array_values( array_filter( $history, 'is_array' ) ), false ) ) {
            delete_option( 'wcfh_casafan_po_history_backfilled' );
            return new WP_Error( 'wcfh_casafan_history_failed', 'The Casafan PO email was sent, but its history record could not be saved. Do not resend it; open the PO history tab to rebuild it from the WooCommerce orders.' );
        }
        return sprintf(
            '<strong>Success!</strong> <strong>%s</strong> emailed to %s for %d order(s). Next PO is now <strong>PO %d</strong>.',
            esc_html( $po_reference ),
            esc_html( implode( ', ', $to ) . ( $cc_emails ? ', cc ' . implode( ', ', $cc_emails ) : '' ) ),
            count( $rows ),
            $po_num + 1
        );
    } else {
        return new WP_Error(
            'wcfh_casafan_send_failed',
            sprintf(
                'WordPress could not send the email to %s. Check your WordPress SMTP mail settings.',
            esc_html( implode( ', ', $to ) )
            )
        );
    }
}

// Helper: Build Historical APC Reference Format -> "15080/ PO 2952/ inv 6534"
function wcfh_build_apc_reference( $order_number, $po_raw, $xero_raw ) {
    $clean_order = trim( (string) $order_number );
    $clean_po    = trim( preg_replace( '/^(?:Casafan\s*)?(?:PO[-\s]*)/i', '', (string) $po_raw ) );
    $clean_inv   = trim( preg_replace( '/^(?:INV[-\s]*)/i', '', (string) $xero_raw ) );

    $ref  = $clean_order;
    $ref .= '/ PO' . ( $clean_po !== '' ? ' ' . $clean_po : '' );
    $ref .= '/ inv' . ( $clean_inv !== '' ? ' ' . $clean_inv : '' );

    return mb_substr( $ref, 0, 35 );
}

// Helper: Extract Base64 PDF Label from JSON or XML
function wcfh_extract_label_from_response( $data, $raw_body ) {
    if ( is_array( $data ) ) {
        $keys_to_check = array( 'Label', 'Labels', 'Base64Label', 'LabelData', 'PDF', 'Pdf', 'Content', 'Image', 'Data', 'Document', 'File' );
        $iterator      = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
        foreach ( $iterator as $key => $value ) {
            if ( is_string( $value ) ) {
                $trimmed = trim( $value );
                if ( strpos( $trimmed, 'JVBERi0' ) === 0 ) {
                    return $trimmed;
                }
                if ( in_array( $key, $keys_to_check, true ) && strlen( $trimmed ) > 200 ) {
                    return $trimmed;
                }
            }
        }
    }
    if ( preg_match( '/(JVBERi0[A-Za-z0-9+\/=\r\n]+)/', $raw_body, $m ) ) {
        return trim( $m[1] );
    }
    if ( preg_match( '/<(?:Label|Labels|Base64Label|LabelData|PDF|Content|Image|Document)>([A-Za-z0-9+\/=\r\n]+)<\//i', $raw_body, $m ) ) {
        if ( strlen( trim( $m[1] ) ) > 200 ) {
            return trim( $m[1] );
        }
    }
    return '';
}

// 7. Send Selected Orders to APC Hypaship API v3
function wcfh_create_apc_hypaship_labels( $order_ids, $xero_invoices, $po_numbers, $parcel_counts, $parcel_weights, $auto_complete, $delivery_notes = array(), $location_key = 'loc1', $selected_items = array() ) {
    $just_booked_transient = 'wcfh_just_booked_ids_' . get_current_user_id();
    delete_transient( $just_booked_transient );

    $location       = wcfh_get_apc_location_config( $location_key );
    $endpoint       = $location['endpoint'];
    $username       = $location['username'];
    $password       = $location['password'];
    $location_name  = $location['name'];
    $service        = get_option( 'wcfh_apc_service_code', 'ND16' );
    $prod_desc      = trim( (string) get_option( 'wcfh_apc_product_description', 'Ceiling fans' ) );
    if ( $prod_desc === '' ) {
        $prod_desc = 'Ceiling fans';
    }
    $default_unit_w = max( 0.1, (float) get_option( 'wcfh_apc_default_item_weight', 8.0 ) );
    $def_len        = max( 1, (int) get_option( 'wcfh_apc_default_length', 40 ) );
    $def_wid        = max( 1, (int) get_option( 'wcfh_apc_default_width', 40 ) );
    $def_hei        = max( 1, (int) get_option( 'wcfh_apc_default_height', 30 ) );

    if ( $endpoint === '' || empty( $password ) ) {
        return sprintf( '<strong>APC Credentials Missing:</strong> Please configure the endpoint and password for %s in <strong>WooCommerce → Fulfillment Settings</strong> before creating labels.', esc_html( $location_name ) );
    }

    $results    = array();
    $booked_ids = array();

    foreach ( $order_ids as $id ) {
        $order = wc_get_order( $id );
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) continue;

        // Duplicate-label prevention
        $existing_apc = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
        $existing_oid = trim( (string) $order->get_meta( '_apc_order_id' ) );
        if ( $existing_apc !== '' || $existing_oid !== '' ) {
            $results[] = sprintf(
                'Order #%s: <strong>Skipped (Duplicate Prevented)</strong> — Already has active APC consignment <code>%s</code>. Cancel the existing APC label first if you need to rebook.',
                $order->get_order_number(),
                esc_html( $existing_apc ?: $existing_oid )
            );
            continue;
        }

        $po_val   = wcfh_format_casafan_po( isset( $po_numbers[ $id ] ) ? $po_numbers[ $id ] : $order->get_meta( '_casafan_po_number' ) );
        $xero_val = isset( $xero_invoices[ $id ] ) ? sanitize_text_field( $xero_invoices[ $id ] ) : wcfh_get_order_invoice_number( $order );

        if ( $po_val !== '' ) {
            $order->update_meta_data( '_casafan_po_number', $po_val );
        }
        if ( $xero_val !== '' ) {
            $order->update_meta_data( '_xero_invoice_number', $xero_val );
        }

        $override_instr = isset( $delivery_notes[ $id ] ) ? sanitize_textarea_field( wp_unslash( $delivery_notes[ $id ] ) ) : null;
        $instructions   = wcfh_build_delivery_instructions( $order, $override_instr );
        $order->update_meta_data( '_apc_delivery_instructions', $instructions );

        $apc_reference = wcfh_build_apc_reference( $order->get_order_number(), $po_val, $xero_val );
        $order->update_meta_data( '_apc_reference', $apc_reference );

        $total_qty = 0;
        $max_l     = 0;
        $max_w     = 0;
        $max_h     = 0;

        $item_selection = isset( $selected_items[ $id ] ) && is_array( $selected_items[ $id ] ) ? $selected_items[ $id ] : array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $product   = $item->get_product();
            $qty       = max( 1, (int) $item->get_quantity() );
            $selection = isset( $item_selection[ $item_id ] ) && is_array( $item_selection[ $item_id ] ) ? $item_selection[ $item_id ] : null;
            if ( $selection !== null ) {
                if ( empty( $selection['include'] ) ) {
                    continue;
                }
                $qty = min( $qty, max( 1, isset( $selection['qty'] ) ? absint( $selection['qty'] ) : $qty ) );
            }
            $total_qty += $qty;

            if ( $product ) {
                $max_l = max( $max_l, (int) round( (float) $product->get_length() ) );
                $max_w = max( $max_w, (int) round( (float) $product->get_width() ) );
                $max_h = max( $max_h, (int) round( (float) $product->get_height() ) );
            }
        }

        $num_pieces   = isset( $parcel_counts[ $id ] ) ? max( 1, intval( $parcel_counts[ $id ] ) ) : max( 1, $total_qty );
        $total_weight = isset( $parcel_weights[ $id ] ) ? max( 0.1, (float) $parcel_weights[ $id ] ) : ( $num_pieces * $default_unit_w );

        $length = $max_l > 0 ? $max_l : $def_len;
        $width  = $max_w > 0 ? $max_w : $def_wid;
        $height = $max_h > 0 ? $max_h : $def_hei;

        $per_box_weight = round( $total_weight / $num_pieces, 2 );
        $items_array    = array();
        for ( $p = 1; $p <= $num_pieces; $p++ ) {
            $items_array[] = array(
                'Type'      => 'PARCEL',
                'Weight'    => $per_box_weight,
                'Length'    => $length,
                'Width'     => $width,
                'Height'    => $height,
                'Reference' => $num_pieces > 1
                    ? wcfh_apc_clean_text( wcfh_apc_clean_text( $apc_reference, 35 - strlen( " $p of $num_pieces" ) ) . " $p of $num_pieces", 35 )
                    : wcfh_apc_clean_text( $apc_reference, 35 ),
            );
        }

        $company_name = trim( (string) $order->get_shipping_company() );
        $person_name  = $order->get_formatted_shipping_full_name() ?: $order->get_formatted_billing_full_name();
        $address_1    = $order->get_shipping_address_1() ?: $order->get_billing_address_1();
        $address_2    = $order->get_shipping_address_2() ?: $order->get_billing_address_2();
        $city         = $order->get_shipping_city() ?: $order->get_billing_city();
        $county       = wcfh_clean_county( $order->get_shipping_state() ) ?: wcfh_clean_county( $order->get_billing_state() );
        $postcode     = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
        $country      = $order->get_shipping_country() ?: 'GB';

        // APC rejects blank required fields and values of 64+ characters, so fall back where data is missing.
        $person_name = wcfh_apc_clean_text( $person_name, 34 );
        if ( $person_name === '' ) {
            $person_name = wcfh_apc_clean_text( $company_name, 34 );
        }
        if ( $person_name === '' ) {
            $person_name = 'The Householder';
        }
        if ( trim( (string) $address_1 ) === '' ) {
            $address_1 = $address_2;
            $address_2 = '';
        }
        if ( trim( (string) $city ) === '' ) {
            $city = $county ?: $address_2;
        }
        $contact_email = sanitize_email( (string) $order->get_billing_email() );
        if ( $contact_email === '' || strlen( $contact_email ) > 60 ) {
            foreach ( explode( ',', wcfh_sanitize_email_list( get_option( 'wcfh_casafan_email', 'casa@henleyfan.com' ) ) ) as $candidate ) {
                $candidate = sanitize_email( trim( $candidate ) );
                if ( $candidate !== '' ) {
                    $contact_email = $candidate;
                    break;
                }
            }
        }

        $apc_order = array(
            'CollectionDate' => date( 'd/m/Y' ),
            'ReadyAt'        => '15:00',
            'ServiceCode'    => $service,
            'Reference'      => wcfh_apc_clean_text( $apc_reference, 35 ),
            'Delivery'       => array(
                'CompanyName'  => wcfh_apc_clean_text( $company_name, 34 ) ?: $person_name,
                'AddressLine1' => wcfh_apc_clean_text( $address_1, 63 ),
                'AddressLine2' => wcfh_apc_clean_text( $address_2, 63 ),
                'City'         => wcfh_apc_clean_text( $city, 31 ),
                'County'       => wcfh_apc_clean_text( $county ?: $city, 31 ),
                'PostalCode'   => strtoupper( wcfh_apc_clean_text( $postcode, 10 ) ),
                'CountryCode'  => $country,
                'Instructions' => wcfh_apc_clean_text( $instructions, 63 ),
                'Contact'      => array(
                    'PersonName'  => $person_name,
                    'PhoneNumber' => wcfh_apc_clean_text( wcfh_get_apc_contact_phone( $order ), 20 ),
                    'Email'       => $contact_email,
                ),
            ),
            'ShipmentDetails' => array(
                'NumberOfPieces'     => $num_pieces,
                'TotalWeight'        => round( $total_weight, 2 ),
                'ProductDescription' => wcfh_apc_clean_text( $prod_desc, 50 ),
                'Items'              => array(
                    'Item' => $items_array,
                ),
            ),
        );

        if ( $location['key'] === 'loc2' && isset( $location['collection']['address1'], $location['collection']['postcode'] ) && $location['collection']['address1'] !== '' && $location['collection']['postcode'] !== '' ) {
            $collection      = $location['collection'];
            $collection_name = wcfh_apc_clean_text( $collection['company'], 34 );
            if ( $collection_name === '' ) {
                $collection_name = wcfh_apc_clean_text( $location['name'], 34 );
            }
            $collection_city = wcfh_apc_clean_text( $collection['city'], 31 );
            $apc_order['Collection'] = array(
                'CompanyName'  => $collection_name,
                'AddressLine1' => wcfh_apc_clean_text( $collection['address1'], 63 ),
                'City'         => $collection_city,
                'County'       => $collection_city,
                'PostalCode'   => strtoupper( wcfh_apc_clean_text( $collection['postcode'], 10 ) ),
                'CountryCode'  => 'GB',
                'Contact'      => array(
                    'PersonName'  => $collection_name,
                    'PhoneNumber' => wcfh_apc_clean_text( $collection['phone'], 20 ),
                    'Email'       => wcfh_get_collection_email( $location ),
                ),
            );
        }

        $payload = array(
            'Orders' => array(
                'Order' => array( $apc_order ),
            ),
        );

        $response = wp_remote_post( $endpoint . '/Orders.json', array(
            'headers' => array(
                'remote-user'  => 'Basic ' . base64_encode( $username . ':' . $password ),
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ),
            'body'    => wp_json_encode( $payload ),
            'timeout' => 30,
        ) );

        if ( is_wp_error( $response ) ) {
            $results[] = sprintf( 'Order #%s: Connection Error (%s)', $order->get_order_number(), $response->get_error_message() );
            continue;
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        $resp_body = wp_remote_retrieve_body( $response );
        $data      = json_decode( $resp_body, true );

        if ( $http_code >= 200 && $http_code < 300 && is_array( $data ) ) {
            $error_msg    = '';
            $apc_order_id = '';
            $waybill      = '';

            $iterator = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
            foreach ( $iterator as $k => $v ) {
                $kl = strtolower( (string) $k );
                if ( in_array( $kl, array( 'errormessage', 'message', 'description', 'errordescription' ), true ) && is_string( $v ) && ! empty( $v ) ) {
                    $error_msg = $v;
                }
                if ( in_array( $kl, array( 'ordernumber', 'orderid', 'order_id', 'order_number' ), true ) && ( is_string( $v ) || is_numeric( $v ) ) && ! empty( $v ) ) {
                    $apc_order_id = (string) $v;
                }
                if ( in_array( $kl, array( 'carrierwaybill', 'waybill', 'consignmentnumber', 'barcode' ), true ) && ( is_string( $v ) || is_numeric( $v ) ) && ! empty( $v ) ) {
                    if ( strlen( (string) $v ) >= strlen( $waybill ) ) {
                        $waybill = (string) $v;
                    }
                }
            }

            if ( ! empty( $error_msg ) && empty( $apc_order_id ) && empty( $waybill ) ) {
                $order->add_order_note( 'APC rejected the booking: ' . $error_msg . ' | Sent: ' . wp_json_encode( $apc_order ) );
                $blank_fields = array();
                array_walk_recursive( $apc_order, function( $v, $k ) use ( &$blank_fields ) {
                    if ( $v === '' && ! in_array( $k, array( 'AddressLine2', 'Instructions' ), true ) ) {
                        $blank_fields[] = $k;
                    } elseif ( is_string( $v ) && strlen( $v ) > 63 ) {
                        $blank_fields[] = $k . ' too long';
                    }
                } );
                $results[] = sprintf( 'Order #%s: APC Rejected — %s%s', $order->get_order_number(), esc_html( $error_msg ), $blank_fields ? ' (problem fields: ' . esc_html( implode( ', ', $blank_fields ) ) . ')' : '' );
                continue;
            }

            if ( empty( $apc_order_id ) && empty( $waybill ) ) {
                $results[] = sprintf(
                    'Order #%s: APC HTTP %d (No Consignment ID returned). Raw APC reply: <code>%s</code>',
                    $order->get_order_number(),
                    $http_code,
                    esc_html( substr( $resp_body, 0, 350 ) )
                );
                continue;
            }

            $order->delete_meta_data( '_apc_label_base64' );
            $order->delete_meta_data( '_apc_label_extra' );
            $order->delete_meta_data( '_apc_label_printed' );
            $order->delete_meta_data( '_apc_last_cancelled_consignment' );
            $all_labels   = wcfh_extract_all_labels_from_response( $data, $resp_body );
            $base64_label = ! empty( $all_labels ) ? $all_labels[0] : '';

            if ( $apc_order_id ) {
                $order->update_meta_data( '_apc_order_id', $apc_order_id );
            }
            $order->update_meta_data( '_apc_location', $location['key'] );
            $order->update_meta_data( '_apc_parcel_count', $num_pieces );
            if ( ! empty( $item_selection ) ) {
                $order->update_meta_data( '_wcfh_booked_items', wp_json_encode( $item_selection ) );
            }
            $order->delete_meta_data( '_apc_labels_emailed_to' );
            if ( $waybill ) {
                $order->update_meta_data( '_apc_consignment_number', wcfh_normalize_waybill( $waybill ) );
            }
            $order->update_meta_data( '_apc_booked_at', current_time( 'mysql' ) );
            if ( ! empty( $all_labels ) ) {
                wcfh_store_label_set( $order, $all_labels );
            }

            if ( empty( $base64_label ) ) {
                sleep( 3 );
                $tmp_log      = array();
                $base64_label = wcfh_get_order_pdf_base64( $order, $tmp_log );
            }

            $tracking_ref = $waybill ?: $apc_order_id;
            $clean_pc     = rawurlencode( preg_replace( '/\s+/', '', $postcode ) );
            $tracking_url = sprintf( 'https://apc-overnight.com/receiving-a-parcel/tracking?track=%s&postcode=%s', rawurlencode( $tracking_ref ), $clean_pc );

            $order->add_order_note( sprintf(
                'APC Hypaship consignment booked via %s (%d box(es), %.1f kg | Ref: %s | Waybill: %s | OrderId: %s | Product: %s | Instructions: %s).',
                $location_name,
                $num_pieces,
                $total_weight,
                $apc_reference,
                $waybill ?: 'N/A',
                $apc_order_id ?: 'N/A',
                $prod_desc,
                $instructions
            ) );

            $completed_note = '';
            if ( $auto_complete ) {
                $customer_note = sprintf(
                    'Your order has been dispatched via APC Overnight (%d parcel(s)). Consignment Number: %s — Track your parcel here: %s',
                    $num_pieces,
                    $tracking_ref,
                    $tracking_url
                );
                $order->add_order_note( $customer_note, 1 );
                $order->update_status( 'completed', 'Auto-completed after APC Hypaship label creation.' );
                $completed_note = ' &amp; Marked Completed';
            }

            $order->save();
            $booked_ids[] = $id;

            $print_url = wp_nonce_url(
                admin_url( 'admin-post.php?action=wcfh_download_apc_label&order_id=' . $id ),
                'wcfh_download_label_' . $id
            );

            $results[] = sprintf(
                'Order #%s: <strong>Booked%s!</strong> via %s (%d box(es), %skg) | Ref: <code>%s</code> | Waybill: <strong>%s</strong> — <a href="%s" target="_blank" class="button button-small" style="margin-left:6px;">🖨️ Single Label</a>',
                $order->get_order_number(),
                $completed_note,
                esc_html( $location_name ),
                $num_pieces,
                round( $total_weight, 1 ),
                esc_html( $apc_reference ),
                esc_html( $tracking_ref ),
                esc_url( $print_url )
            );
        } else {
            $results[] = sprintf(
                'Order #%s: APC API HTTP %d — %s',
                $order->get_order_number(),
                $http_code,
                esc_html( wp_strip_all_tags( substr( $resp_body, 0, 300 ) ) )
            );
        }
    }

    if ( ! empty( $booked_ids ) ) {
        set_transient(
            $just_booked_transient,
            array_values( array_unique( array_map( 'absint', $booked_ids ) ) ),
            120
        );
    }

    $batch_banner = '';
    if ( ! empty( $booked_ids ) ) {
        $batch_url = wp_nonce_url(
            admin_url( 'admin-post.php?action=wcfh_print_batch_labels&order_ids=' . implode( ',', $booked_ids ) ),
            'wcfh_print_batch_nonce'
        );
        $batch_banner = sprintf(
            '<div style="margin-top:12px;"><a href="%s" target="_blank" class="button button-primary button-hero">🖨️ Print All %d Order Labels Together (1 Zebra PDF)</a></div>',
            esc_url( $batch_url ),
            count( $booked_ids )
        );
    }

    return sprintf( '<strong>APC Hypaship Results (%s):</strong><br>• ', esc_html( $location_name ) ) . implode( '<br>• ', $results ) . $batch_banner;
}

// 8. AJAX Handler: Cancel APC Hypaship Consignment
add_action( 'wp_ajax_wcfh_save_ship_draft', 'wcfh_ajax_save_ship_draft' );
function wcfh_ajax_save_ship_draft() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcfh_save_ship_draft', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    $raw   = json_decode( wp_unslash( isset( $_POST['draft'] ) ? (string) $_POST['draft'] : '' ), true );
    $clean = array( 'items' => array(), 'boxes' => 0, 'weight' => 0 );
    if ( is_array( $raw ) ) {
        foreach ( (array) ( $raw['items'] ?? array() ) as $item_id => $line ) {
            if ( is_array( $line ) ) {
                $clean['items'][ absint( $item_id ) ] = array( 'include' => empty( $line['include'] ) ? 0 : 1, 'qty' => max( 1, absint( $line['qty'] ?? 1 ) ) );
            }
        }
        $clean['boxes']  = min( 50, max( 0, absint( $raw['boxes'] ?? 0 ) ) );
        $clean['weight'] = max( 0, round( (float) ( $raw['weight'] ?? 0 ), 1 ) );
    }
    $order->update_meta_data( '_wcfh_ship_draft', wp_json_encode( $clean ) );
    $order->save();
    wp_send_json_success();
}

add_action( 'wp_ajax_wcfh_save_dn_note', 'wcfh_ajax_save_dn_note' );
function wcfh_ajax_save_dn_note() {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcfh_save_ship_draft', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    $item_id = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
    $item    = $order->get_item( $item_id );
    if ( ! $item ) {
        wp_send_json_error( array( 'message' => 'Product line not found.' ), 404 );
    }
    $item->update_meta_data( '_wcfh_dn_item_note', trim( sanitize_textarea_field( wp_unslash( isset( $_POST['note'] ) ? (string) $_POST['note'] : '' ) ) ) );
    $item->save();
    wp_send_json_success();
}

add_action( 'wp_ajax_wcfh_save_order_ref', 'wcfh_ajax_save_order_ref' );
function wcfh_ajax_save_order_ref() {
    global $wpdb;
    if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'wcfh_save_ship_draft', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    $order = wc_get_order( $order_id );
    $field = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : '';
    $keys  = array( 'po_number' => '_casafan_po_number', 'xero_invoice' => '_xero_invoice_number', 'hub_note' => '_wcfh_hub_internal_note' );
    $virtual_order = ! $order && function_exists( 'wcfh_dhl_virtual_unmatched_order_by_id' )
        ? wcfh_dhl_virtual_unmatched_order_by_id( $order_id )
        : null;
    if ( ( ! $order && ! $virtual_order ) || is_a( $order, 'WC_Order_Refund' ) || ! isset( $keys[ $field ] ) ) {
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    $lock_name = 'wcfh_save_order_ref_' . get_current_blog_id() . '_' . $order_id;
    if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) ) ) {
        wp_send_json_error( array( 'message' => 'The Hub is still saving another change to this order. Try again.' ), 409 );
    }
    $value = wp_unslash( isset( $_POST['value'] ) ? (string) $_POST['value'] : '' );
    $revision = isset( $_POST['revision'] ) ? (string) absint( $_POST['revision'] ) : null;
    if ( 'po_number' === $field ) {
        $value = wcfh_format_casafan_po( $value );
    }
    if ( $virtual_order ) {
        $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
        $reference = (string) $virtual_order->get_meta( '_wcfh_temporary_order_reference' );
        $row_number = '';
        foreach ( $tracked as $tracking_number => $tracked_row ) {
            if ( (string) ( $tracked_row['noorder_reference'] ?? '' ) === $reference ) {
                $row_number = (string) $tracking_number;
                break;
            }
        }
        if ( '' === $row_number ) {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
            wp_send_json_error( array( 'message' => 'NOORDER tracking row not found. Reload the Hub.' ), 404 );
        }
        $stored_value = 'hub_note' === $field ? wcfh_format_hub_note( $value ) : sanitize_text_field( $value );
        $tracked_key = 'hub_note' === $field ? 'hub_note' : ( 'po_number' === $field ? 'po' : 'xero_invoice' );
        $revision_key = 'save_revision_' . $field;
        $current_revision = (string) ( $tracked[ $row_number ][ $revision_key ] ?? '' );
        if ( null === $revision || '' === $current_revision || (int) $revision >= (int) $current_revision ) {
            $tracked[ $row_number ][ $tracked_key ] = $stored_value;
            if ( null !== $revision ) {
                $tracked[ $row_number ][ $revision_key ] = $revision;
            }
            update_option( 'wcfh_dhl_tracked', $tracked, false );
        }
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        wp_send_json_success( array( 'value' => $tracked[ $row_number ][ $tracked_key ] ?? $stored_value ) );
    }
    $order = wc_get_order( $order_id );
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    $revision_key = '_wcfh_save_order_ref_revision_' . $field;
    $current_revision = (string) $order->get_meta( $revision_key );
    if ( null === $revision || '' === $current_revision || (int) $revision >= (int) $current_revision ) {
        $order->update_meta_data(
            $keys[ $field ],
            'hub_note' === $field ? wcfh_format_hub_note( $value ) : sanitize_text_field( $value )
        );
        if ( null !== $revision ) {
            $order->update_meta_data( $revision_key, $revision );
        }
    }
    $order->save();
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    wp_send_json_success( array( 'value' => $order->get_meta( $keys[ $field ] ) ) );
}

function wcfh_find_exact_order_by_number( $order_number ) {
    $needle = trim( ltrim( sanitize_text_field( (string) $order_number ), '#' ) );
    if ( '' === $needle ) {
        return null;
    }
    if ( ctype_digit( $needle ) ) {
        $direct = wc_get_order( absint( $needle ) );
        if ( $direct && ! is_a( $direct, 'WC_Order_Refund' ) && 'trash' !== $direct->get_status() && trim( (string) $direct->get_order_number() ) === $needle ) {
            return $direct;
        }
    }
    $matches = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array_keys( wc_get_order_statuses() ),
        'limit'      => 10,
        'meta_key'   => '_order_number',
        'meta_value' => $needle,
    ) );
    foreach ( (array) $matches as $order ) {
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && trim( (string) $order->get_order_number() ) === $needle ) {
            return $order;
        }
    }
    return null;
}

add_action( 'wp_ajax_wcfh_archive_order', 'wcfh_ajax_archive_order' );
function wcfh_ajax_archive_order() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if ( ! $order_id || ! check_ajax_referer( 'wcfh_archive_order_' . $order_id, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Reload the Hub and try again.' ), 403 );
    }
    $order = wc_get_order( $order_id );
    if ( ! $order && function_exists( 'wcfh_dhl_virtual_unmatched_order_by_id' ) ) {
        $virtual_order = wcfh_dhl_virtual_unmatched_order_by_id( $order_id );
        if ( $virtual_order ) {
            if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
                wp_send_json_error( array( 'message' => 'A Casa or DHL email check is already running. Please try again shortly.' ), 409 );
            }
            $reference = (string) $virtual_order->get_meta( '_wcfh_temporary_order_reference' );
            $tracked   = (array) get_option( 'wcfh_dhl_tracked', array() );
            $removed   = 0;
            foreach ( $tracked as $number => $row ) {
                $linked_id   = absint( $row['linked_order_id'] ?? 0 );
                $temporary_id = absint( $row['temporary_order_id'] ?? 0 );
                if (
                    (string) ( $row['noorder_reference'] ?? '' ) === $reference
                    && ! $linked_id
                    && ! $temporary_id
                ) {
                    unset( $tracked[ $number ] );
                    $removed++;
                }
            }
            if ( $removed ) {
                update_option( 'wcfh_dhl_tracked', $tracked, false );
            }
            wcfh_dhl_release_lock();
            if ( ! $removed ) {
                wp_send_json_error( array( 'message' => 'NOORDER tracking row not found.' ), 404 );
            }
            wp_send_json_success( array(
                'message' => sprintf( '%s archived from the Hub. No WooCommerce order was deleted.', $reference ),
            ) );
        }
    }
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
    }
    if ( ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        wp_send_json_error( array( 'message' => 'Only no-match DHL placeholder orders can be archived here.' ), 400 );
    }
    $order->update_meta_data( '_wcfh_archived', '1' );
    $order->add_order_note( sprintf( 'Archived from Henley Fan Fulfillment Hub by %s. WooCommerce order retained.', wp_get_current_user()->display_name ) );
    $order->save();
    wp_send_json_success( array(
        'message' => sprintf( '%s archived from the Hub. The WooCommerce order was retained.', wcfh_dhl_display_order_number( $order ) ),
    ) );
}

add_action( 'wp_ajax_wcfh_reassign_dhl_order', 'wcfh_ajax_reassign_dhl_order' );
function wcfh_ajax_reassign_dhl_order() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $source_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if ( ! $source_id || ! check_ajax_referer( 'wcfh_reassign_dhl_' . $source_id, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Please reload the page and try again.' ), 403 );
    }
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        wp_send_json_error( array( 'message' => 'A Casa or DHL email check is already running. Please try again shortly.' ), 409 );
    }
    $fail = function ( $message, $status ) {
        wcfh_dhl_release_lock();
        wp_send_json_error( array( 'message' => $message ), $status );
    };
    $source = wc_get_order( $source_id );
    $is_virtual_source = false;
    if ( ! $source && function_exists( 'wcfh_dhl_virtual_unmatched_order_by_id' ) ) {
        $source = wcfh_dhl_virtual_unmatched_order_by_id( $source_id );
        $is_virtual_source = (bool) $source;
    }
    if ( ! $source || is_a( $source, 'WC_Order_Refund' ) ) {
        $fail( 'The current WooCommerce order was not found.', 404 );
    }
    if ( ! $source->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $fail( 'Only a temporary missing-order shipment can be reassigned. No changes were made.', 400 );
    }
    $tracking = trim( (string) $source->get_meta( '_wcfh_dhl_tracking' ) );
    $requested_tracking = isset( $_POST['tracking'] )
        ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['tracking'] ) )
        : '';
    if (
        ! $is_virtual_source
        && '' !== $requested_tracking
        && wcfh_dhl_identifier_key( $requested_tracking ) !== wcfh_dhl_identifier_key( $tracking )
    ) {
        $fail( 'The DHL tracking changed since this row was loaded. Reload the Hub before assigning it.', 409 );
    }
    if ( $is_virtual_source && '' !== $requested_tracking ) {
        $tracking = $requested_tracking;
    }
    if ( '' === $tracking ) {
        $fail( 'This order has no DHL shipment to reassign.', 400 );
    }
    $new_order_number = isset( $_POST['new_order_number'] ) ? trim( ltrim( sanitize_text_field( wp_unslash( $_POST['new_order_number'] ) ), '#' ) ) : '';
    $target           = wcfh_find_exact_order_by_number( $new_order_number );
    if ( ! $target ) {
        $fail( sprintf( 'WooCommerce order #%s does not exist. No changes were made.', $new_order_number ), 404 );
    }
    if ( $target->get_id() === $source->get_id() ) {
        $fail( 'Enter a different WooCommerce order number.', 400 );
    }
    if ( 'trash' === $target->get_status() ) {
        $fail( 'Choose an active WooCommerce order; trashed orders cannot receive the DHL shipment.', 400 );
    }
    if ( $target->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $fail( 'Choose a real WooCommerce order, not another temporary shipment row.', 400 );
    }
    $target_tracking = trim( (string) $target->get_meta( '_wcfh_dhl_tracking' ) );
    $tracked_for_assignment = (array) get_option( 'wcfh_dhl_tracked', array() );
    $source_tracked_match = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked_for_assignment );
    $split_assignment = false;
    if (
        '' !== $target_tracking
        && wcfh_dhl_identifier_key( $target_tracking ) !== wcfh_dhl_identifier_key( $tracking )
    ) {
        $source_po = wcfh_dhl_normalize_po_value( $source->get_meta( '_casafan_po_number' ) );
        if ( '' === $source_po ) {
            $source_po = wcfh_dhl_normalize_po_value( $source_tracked_match['row']['po'] ?? '' );
        }
        $target_po = wcfh_dhl_normalize_po_value( $target->get_meta( '_casafan_po_number' ) );
        $split_assignment = '' !== $source_po && $source_po === $target_po;
        if ( $split_assignment && 'completed' === (string) $target->get_status() ) {
            $fail( sprintf(
                'Order #%s is completed. Reopen it before assigning a new split DHL delivery, or choose an active order.',
                $target->get_order_number()
            ), 409 );
        }
    }
    if (
        '' !== $target_tracking
        && wcfh_dhl_identifier_key( $target_tracking ) !== wcfh_dhl_identifier_key( $tracking )
        && ! $split_assignment
    ) {
        $fail( sprintf( 'Order #%s already has DHL tracking %s. No changes were made.', $target->get_order_number(), $target_tracking ), 409 );
    }

    $source_number  = (string) $source->get_order_number();
    $target_number  = (string) $target->get_order_number();
    $tracked        = (array) get_option( 'wcfh_dhl_tracked', array() );
    $source_reference = $is_virtual_source
        ? (string) $source->get_meta( '_wcfh_temporary_order_reference' )
        : '';
    if ( $is_virtual_source && isset( $tracked[ $tracking ] ) && is_array( $tracked[ $tracking ] ) ) {
        $tracked_match = array(
            'number' => $tracking,
            'row'    => $tracked[ $tracking ],
        );
    } else {
        $tracked_match = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked );
    }
    if ( $is_virtual_source && (string) ( $tracked_match['row']['noorder_reference'] ?? '' ) !== $source_reference ) {
        $tracked_match = array();
        $requested_key = wcfh_dhl_identifier_key( $tracking );
        foreach ( $tracked as $candidate_number => $candidate_row ) {
            if ( (string) ( $candidate_row['noorder_reference'] ?? '' ) !== $source_reference ) {
                continue;
            }
            $candidate_ids = array_map( 'wcfh_dhl_identifier_key', array_merge(
                array( (string) $candidate_number, (string) ( $candidate_row['waybill'] ?? '' ) ),
                (array) ( $candidate_row['aliases'] ?? array() )
            ) );
            if ( in_array( $requested_key, $candidate_ids, true ) ) {
                $tracked_match = array(
                    'number' => (string) $candidate_number,
                    'row'    => $candidate_row,
                );
                break;
            }
        }
    }
    $tracked_number = (string) ( $tracked_match['number'] ?? '' );
    if ( ! $is_virtual_source && '' !== $tracked_number && ! empty( $tracked_match['row'] ) ) {
        $resolved_owners = wcfh_dhl_active_tracked_row_owners( $tracked_match['row'], $tracked_number );
        wcfh_dhl_clear_stale_tracked_row_owners( $tracked[ $tracked_number ], $resolved_owners );
        foreach ( $resolved_owners as $resolved_owner ) {
            if (
                ! in_array( $resolved_owner->get_id(), array( $source->get_id(), $target->get_id() ), true )
            ) {
                $fail( sprintf(
                    'Tracking is already assigned to WooCommerce order #%s. Resolve that assignment before reassigning this shipment.',
                    $resolved_owner->get_order_number()
                ), 409 );
            }
        }
    }
    $shipment_row   = wcfh_dhl_hydrate_tracked_row_from_order(
        (array) ( $tracked_match['row'] ?? array() ),
        $source
    );
    $related_tracked_numbers = '' !== $tracked_number ? array( $tracked_number ) : array();
    if ( $is_virtual_source ) {
        if ( '' === $tracked_number || '' === $source_reference ) {
            $fail( 'The NOORDER tracking row could not be found. Reload the Hub and try again.', 409 );
        }
        $matched_reference = (string) ( $tracked_match['row']['noorder_reference'] ?? '' );
        if ( $matched_reference !== $source_reference ) {
            $fail( 'The selected tracking number no longer belongs to this NOORDER row. Reload the Hub and try again.', 409 );
        }
        foreach ( $tracked as $related_number => $related_row ) {
            if ( (string) ( $related_row['noorder_reference'] ?? '' ) !== $source_reference ) {
                continue;
            }
            $related_owners = wcfh_dhl_active_tracked_row_owners( $related_row, (string) $related_number );
            wcfh_dhl_clear_stale_tracked_row_owners( $tracked[ $related_number ], $related_owners );
            foreach ( $related_owners as $related_owner ) {
                if (
                    $related_owner->get_id() !== $target->get_id()
                ) {
                    $fail( sprintf(
                        'Tracking row %s is still assigned to WooCommerce order #%s. Resolve that assignment before moving this NOORDER shipment.',
                        $related_number,
                        $related_owner->get_order_number()
                    ), 409 );
                }
            }
            $related_tracked_numbers[] = (string) $related_number;
            $shipment_row['aliases'] = array_values( array_unique( array_merge(
                (array) ( $shipment_row['aliases'] ?? array() ),
                array( (string) $related_number, (string) ( $related_row['waybill'] ?? '' ) ),
                (array) ( $related_row['aliases'] ?? array() )
            ) ) );
            $shipment_row['unlinked_aliases'] = array_values( array_unique( array_merge(
                (array) ( $shipment_row['unlinked_aliases'] ?? array() ),
                (array) ( $related_row['unlinked_aliases'] ?? array() )
            ) ) );
            wcfh_dhl_merge_delivery_state( $shipment_row, $related_row );
            foreach ( array(
                'waybill', 'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
                'added', 'checked', 'reported', 'source',
                'unlinked_order_id', 'waybill_ambiguous', 'waybill_recheck'
            ) as $shipment_key ) {
                if ( empty( $shipment_row[ $shipment_key ] ) && ! empty( $related_row[ $shipment_key ] ) ) {
                    $shipment_row[ $shipment_key ] = $related_row[ $shipment_key ];
                }
            }
        }
        $related_tracked_numbers = array_values( array_unique( $related_tracked_numbers ) );
        if (
            '' !== $target_tracking
            && ! $split_assignment
            && wcfh_dhl_identifier_key( $target_tracking ) !== wcfh_dhl_identifier_key( $tracking )
        ) {
            $related_identifier_keys = array();
            foreach ( $related_tracked_numbers as $related_number ) {
                $related_row = (array) ( $tracked[ $related_number ] ?? array() );
                $related_identifier_keys = array_merge(
                    $related_identifier_keys,
                    array_map( 'wcfh_dhl_identifier_key', array_merge(
                        array( $related_number, (string) ( $related_row['waybill'] ?? '' ) ),
                        (array) ( $related_row['aliases'] ?? array() )
                    ) )
                );
            }
            if ( ! in_array( wcfh_dhl_identifier_key( $target_tracking ), array_unique( $related_identifier_keys ), true ) ) {
                $fail( sprintf( 'Order #%s already has DHL tracking %s from a different shipment. No changes were made.', $target->get_order_number(), $target_tracking ), 409 );
            }
        }
    }
    if ( $split_assignment ) {
        $link_result = wcfh_dhl_link_split_delivery_rows(
            $tracked,
            $source,
            $tracking,
            (string) ( $shipment_row['waybill'] ?? $source->get_meta( '_wcfh_dhl_waybill' ) ),
            $target
        );
        if ( is_wp_error( $link_result ) ) {
            $fail( $link_result->get_error_message(), 409 );
        }
        if ( ! $link_result ) {
            $fail( 'The NOORDER tracking row could not be found. Reload the Hub before merging this split delivery.', 409 );
        }
        $summary = wcfh_dhl_merge_split_delivery_details(
            $target,
            $source,
            $tracking,
            (string) ( $shipment_row['waybill'] ?? $source->get_meta( '_wcfh_dhl_waybill' ) ),
            $shipment_row
        );
        if ( ! $is_virtual_source ) {
            $source->delete_meta_data( '_wcfh_dhl_tracking' );
            $source->delete_meta_data( '_wcfh_temporary_dhl_tracking' );
            $source->delete_meta_data( '_wcfh_dhl_waybill' );
            $source->delete_meta_data( '_wcfh_dhl_aliases' );
            $source->delete_meta_data( '_wcfh_dhl_ship_date' );
            $source->delete_meta_data( '_wcfh_dhl_delivery_date' );
            $source->delete_meta_data( '_wcfh_dhl_delivered' );
            $source->delete_meta_data( '_wcfh_dhl_delivery_email_ts' );
            $source->update_meta_data( '_wcfh_dhl_reassigned_to', $target->get_id() );
            $source->update_meta_data( '_wcfh_dhl_reassignment_note', $summary );
            $source->add_order_note( $summary );
            $source->save();
            if ( 'cancelled' !== $source->get_status() ) {
                $source->update_status( 'cancelled', 'NOORDER split delivery merged into the matching WooCommerce order.' );
            }
        }
        wcfh_dhl_release_lock();
        wp_send_json_success( array(
            'message' => sprintf(
                'Split DHL delivery %s was merged into the Details/Notes for order #%s. The order’s existing DHL delivery was unchanged.',
                $tracking,
                $target->get_order_number()
            ),
        ) );
    }
    $dhl_ship_date  = trim( (string) $source->get_meta( '_wcfh_dhl_ship_date' ) );
    $source_waybill = trim( (string) $source->get_meta( '_wcfh_dhl_waybill' ) );
    $dhl_ship_date  = '' !== $dhl_ship_date ? $dhl_ship_date : trim( (string) ( $shipment_row['ship_date'] ?? '' ) );
    $source_waybill = '' !== $source_waybill ? $source_waybill : trim( (string) ( $shipment_row['waybill'] ?? '' ) );
    $delivery_tuple = array();
    wcfh_dhl_merge_delivery_state( $delivery_tuple, array(
        'delivery_date'     => $source->get_meta( '_wcfh_dhl_delivery_date' ),
        'delivered'         => (bool) $source->get_meta( '_wcfh_dhl_delivered' ),
        'delivery_email_ts' => $source->get_meta( '_wcfh_dhl_delivery_email_ts' ),
    ) );
    wcfh_dhl_merge_delivery_state( $delivery_tuple, $shipment_row );
    $delivery_date = trim( (string) ( $delivery_tuple['delivery_date'] ?? '' ) );
    $dhl_delivered = ! empty( $delivery_tuple['delivered'] ) ? '1' : '';
    $dhl_aliases    = array_values( array_unique( array_merge(
        (array) $target->get_meta( '_wcfh_dhl_aliases' ),
        (array) $source->get_meta( '_wcfh_dhl_aliases' ),
        (array) ( $shipment_row['aliases'] ?? array() ),
        array_filter( array(
            (string) $target->get_meta( '_wcfh_dhl_waybill' ),
            $source_waybill,
        ) )
    ) ) );
    $audit_note     = sprintf( 'DHL shipment %s reassigned from order #%s to order #%s on %s.', $tracking, $source_number, $target_number, wp_date( 'd M Y H:i' ) );

    $target->update_meta_data( '_wcfh_dhl_tracking', $tracking );
    if ( '' !== $dhl_ship_date && '' === trim( (string) $target->get_meta( '_wcfh_dhl_ship_date' ) ) ) {
        $target->update_meta_data( '_wcfh_dhl_ship_date', $dhl_ship_date );
    }
    $delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $delivery_tuple['delivery_email_ts'] ?? 0 );
    $target_delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $target->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
    $source_delivery_wins = (
        '' !== $delivery_date
        && (
            $delivery_email_ts > $target_delivery_email_ts
            || (
                ! $delivery_email_ts
                && ! $target_delivery_email_ts
                && '' === trim( (string) $target->get_meta( '_wcfh_dhl_delivery_date' ) )
                && ! $target->get_meta( '_wcfh_dhl_delivered' )
                && '' === $dhl_delivered
            )
        )
    );
    if ( $source_delivery_wins ) {
        $target->update_meta_data( '_wcfh_dhl_delivery_date', $delivery_date );
        if ( '' !== $dhl_delivered ) {
            $target->update_meta_data( '_wcfh_dhl_delivered', $dhl_delivered );
        } else {
            $target->delete_meta_data( '_wcfh_dhl_delivered' );
            if ( 'dhl_delivered' === (string) $target->get_meta( '_wcfh_fulfillment_status' ) ) {
                $target->update_meta_data( '_wcfh_fulfillment_status', 'dhl_shipped' );
            }
        }
        if ( $delivery_email_ts ) {
            $target->update_meta_data( '_wcfh_dhl_delivery_email_ts', $delivery_email_ts );
        }
    }
    if (
        '' === trim( (string) $target->get_meta( '_wcfh_hub_internal_note' ) )
        && '' !== trim( (string) ( $shipment_row['hub_note'] ?? '' ) )
    ) {
        $target->update_meta_data( '_wcfh_hub_internal_note', (string) $shipment_row['hub_note'] );
    }
    $manual_linked = (string) $source->get_meta( '_wcfh_dhl_manually_linked' );
    if ( '' !== $manual_linked && '' === trim( (string) $target->get_meta( '_wcfh_dhl_manually_linked' ) ) ) {
        $target->update_meta_data( '_wcfh_dhl_manually_linked', $manual_linked );
    }
    $target_waybill = trim( (string) $target->get_meta( '_wcfh_dhl_waybill' ) );
    wcfh_dhl_store_order_aliases( $target, $tracking, $dhl_aliases, '' !== $target_waybill ? $target_waybill : $source_waybill );
    wcfh_dhl_apply_tracked_metadata_to_order( $target, $tracking, $shipment_row );
    $target->update_meta_data( '_wcfh_dhl_reassignment_note', $audit_note );
    $target->add_order_note( $audit_note );
    if ( $target->get_meta( '_wcfh_dhl_delivered' ) ) {
        $target_status = wcfh_get_order_base_fulfillment_status( $target );
        if ( ! in_array( $target_status, array( 'despatch', 'collected', 'completed' ), true ) ) {
            wcfh_advance_fulfillment_status( $target, 'dhl_delivered' );
        }
    }
    $target->save();

    if ( ! $is_virtual_source ) {
        $source->delete_meta_data( '_wcfh_dhl_tracking' );
        $source->delete_meta_data( '_wcfh_dhl_ship_date' );
        $source->delete_meta_data( '_wcfh_dhl_delivery_date' );
        $source->delete_meta_data( '_wcfh_dhl_delivered' );
        $source->delete_meta_data( '_wcfh_dhl_delivery_email_ts' );
        $source->delete_meta_data( '_wcfh_dhl_aliases' );
        $source->delete_meta_data( '_wcfh_dhl_waybill' );
        $source->delete_meta_data( '_wcfh_dhl_manually_linked' );
        $source->update_meta_data( '_wcfh_dhl_reassigned_to', $target->get_id() );
        $source->update_meta_data( '_wcfh_dhl_reassignment_note', $audit_note );
        $source_fulfillment = (string) $source->get_meta( '_wcfh_fulfillment_status' );
        if ( 'dhl_unmatched' === $source_fulfillment ) {
            $source->delete_meta_data( '_wcfh_fulfillment_status' );
        } elseif ( in_array( $source_fulfillment, array( 'dhl_shipped', 'dhl_delivered' ), true ) ) {
            $source->update_meta_data( '_wcfh_fulfillment_status', 'shipped' );
        }
        $source->add_order_note( $audit_note );
        $source->save();
        if ( $source->get_meta( '_wcfh_temporary_casa_shipment' ) && 'cancelled' !== $source->get_status() ) {
            $source->update_status( 'cancelled', 'Temporary DHL shipment row reassigned to an existing WooCommerce order.' );
        }
    }

    if ( '' !== $tracked_number && isset( $tracked[ $tracked_number ] ) && is_array( $tracked[ $tracked_number ] ) ) {
        foreach ( $related_tracked_numbers as $related_number ) {
            if ( $related_number !== $tracked_number ) {
                unset( $tracked[ $related_number ] );
            }
        }
        unset( $tracked[ $tracked_number ]['temporary_order_id'] );
        $tracked[ $tracked_number ]['linked_order_id'] = $target->get_id();
        $tracked[ $tracked_number ]['unlinked_aliases'] = array_values( array_unique( array_merge(
            (array) ( $tracked[ $tracked_number ]['unlinked_aliases'] ?? array() ),
            (array) ( $shipment_row['unlinked_aliases'] ?? array() )
        ) ) );
        wcfh_dhl_merge_delivery_state( $tracked[ $tracked_number ], $shipment_row );
        foreach ( array(
            'waybill', 'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
            'added', 'checked', 'reported', 'source', 'unlinked_order_id',
            'waybill_ambiguous', 'waybill_recheck'
        ) as $shipment_key ) {
            if ( empty( $tracked[ $tracked_number ][ $shipment_key ] ) && ! empty( $shipment_row[ $shipment_key ] ) ) {
                $tracked[ $tracked_number ][ $shipment_key ] = $shipment_row[ $shipment_key ];
            }
        }
        $tracked[ $tracked_number ]['aliases'] = array_values( array_unique( array_merge(
            (array) ( $tracked[ $tracked_number ]['aliases'] ?? array() ),
            $dhl_aliases
        ) ) );
        $tracked[ $tracked_number ]['linked'] = true;
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    wcfh_dhl_release_lock();

    wp_send_json_success( array(
        'message' => $is_virtual_source
            ? sprintf( 'DHL shipment %s was assigned to order #%s. The temporary NOORDER row has been linked to it.', $tracking, $target_number )
            : sprintf( 'DHL shipment %s was reassigned to order #%s. Both orders have been updated.', $tracking, $target_number ),
    ) );
}

add_action( 'wp_ajax_wcfh_unmerge_dhl_split', 'wcfh_ajax_unmerge_dhl_split' );
function wcfh_ajax_unmerge_dhl_split() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if (
        ! $order_id
        || ! check_ajax_referer( 'wcfh_unmerge_dhl_split_' . $order_id, 'nonce', false )
    ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Reload the Hub and try again.' ), 403 );
    }
    $tracking = isset( $_POST['tracking'] )
        ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['tracking'] ) )
        : '';
    if ( '' === $tracking ) {
        wp_send_json_error( array( 'message' => 'The split tracking number is missing.' ), 400 );
    }
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        wp_send_json_error( array( 'message' => 'A Casa or DHL email check is already running. Try again shortly.' ), 409 );
    }
    $result = wcfh_dhl_unmerge_split_delivery( wc_get_order( $order_id ), $tracking );
    wcfh_dhl_release_lock();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
    }
    wp_send_json_success( array(
        'message' => sprintf(
            'Split DHL delivery %s was unmerged and restored to %s.',
            $result['tracking'],
            $result['reference']
        ),
    ) );
}

add_action( 'wp_ajax_wcfh_cancel_apc_consignment', 'wcfh_ajax_cancel_apc_consignment' );
function wcfh_ajax_cancel_apc_consignment() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized: you do not have permission to manage WooCommerce orders.' ), 403 );
    }

    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if ( ! $order_id ) {
        wp_send_json_error( array( 'message' => 'Invalid order ID.' ), 400 );
    }

    if ( ! check_ajax_referer( 'wcfh_cancel_apc_' . $order_id, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Please reload the page and try again.' ), 403 );
    }

    if ( ! class_exists( 'WooCommerce' ) ) {
        wp_send_json_error( array( 'message' => 'WooCommerce must be active.' ), 500 );
    }

    $order = wc_get_order( $order_id );
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        wp_send_json_error( array( 'message' => 'WooCommerce order not found.' ), 404 );
    }

    $apc_order_id    = trim( (string) $order->get_meta( '_apc_order_id' ) );
    $apc_consignment = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
    $wc_order_number = (string) $order->get_order_number();

    if ( empty( $apc_order_id ) && empty( $apc_consignment ) ) {
        wp_send_json_error( array( 'message' => 'No active APC consignment or Order ID was found on this order.' ), 400 );
    }

    $location = wcfh_get_apc_location_config( $order->get_meta( '_apc_location' ) ?: 'loc1' );
    $endpoint = $location['endpoint'];
    $username = $location['username'];
    $password = $location['password'];
    if ( $endpoint === '' || empty( $password ) ) {
        wp_send_json_error( array( 'message' => sprintf( 'APC Hypaship endpoint or password is missing for %s. Please configure it in WooCommerce → Fulfillment Settings.', $location['name'] ) ), 400 );
    }

    $auth_hdr = 'Basic ' . base64_encode( $username . ':' . $password );
    $headers  = array(
        'remote-user'  => $auth_hdr,
        'Content-Type' => 'application/json',
        'Accept'       => 'application/json',
    );

    $full_waybill = wcfh_normalize_waybill( $apc_consignment );
    $status_fields = array( 'status', 'orderstatus', 'statusname', 'consignmentstatus', 'state', 'event' );
    $get_response_details = function( $data ) use ( $status_fields ) {
        $details = array(
            'code'                => '',
            'description'         => '',
            'statuses'            => array(),
            'has_cancelled_status' => false,
        );
        if ( ! is_array( $data ) ) {
            return $details;
        }

        $iterator = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
        foreach ( $iterator as $key => $value ) {
            $key = strtolower( (string) $key );
            if ( $key === 'code' && is_scalar( $value ) ) {
                $details['code'] = trim( (string) $value );
            }
            if ( in_array( $key, array( 'description', 'errormessage', 'errordescription', 'message' ), true ) && is_string( $value ) && trim( $value ) !== '' ) {
                $details['description'] = trim( $value );
            }
            $is_status_field = in_array( $key, $status_fields, true )
                || strpos( $key, 'status' ) !== false
                || strpos( $key, 'state' ) !== false;
            if ( $is_status_field && is_scalar( $value ) ) {
                $status = trim( (string) $value );
                if ( $status !== '' ) {
                    $details['statuses'][] = $status;
                    if ( stripos( $status, 'cancel' ) !== false ) {
                        $details['has_cancelled_status'] = true;
                    }
                }
            }
        }

        return $details;
    };

    $format_response_details = function( $label, $http_code, $details, $body, $error = '' ) {
        $parts = array( $label . ' HTTP ' . (int) $http_code );
        if ( $details['code'] !== '' ) {
            $parts[] = 'Code ' . $details['code'];
        }
        if ( ! empty( $details['statuses'] ) ) {
            $parts[] = 'Status ' . implode( ', ', array_unique( $details['statuses'] ) );
        }
        if ( $details['description'] !== '' ) {
            $parts[] = 'Description: ' . $details['description'];
        }
        if ( $error !== '' ) {
            $parts[] = 'Error: ' . $error;
        }
        $body_excerpt = trim( wp_strip_all_tags( substr( $body, 0, 500 ) ) );
        if ( $body_excerpt !== '' && $body_excerpt !== $details['description'] ) {
            $parts[] = 'Response: ' . $body_excerpt;
        }

        return implode( '; ', $parts );
    };

    // APC v3 cancel: PUT Orders/{id} with a CancelOrder body; success replies code 121 (122 = already cancelled).
    $put_body = wp_json_encode( array(
        'CancelOrder' => array(
            'Order' => array( 'Status' => 'CANCELLED' ),
        ),
    ) );
    if ( $put_body === false ) {
        wp_send_json_error( array( 'message' => 'Could not encode the APC cancellation request.' ), 500 );
    }

    $candidate_requests = array();

    if ( ! empty( $full_waybill ) ) {
        $candidate_requests[] = array(
            'url'       => $endpoint . '/Orders/' . rawurlencode( $full_waybill ) . '.json?searchtype=CarrierWaybill',
            'target_id' => $full_waybill,
        );
        $candidate_requests[] = array(
            'url'       => $endpoint . '/Orders/' . rawurlencode( $full_waybill ) . '?searchtype=CarrierWaybill',
            'target_id' => $full_waybill,
        );
    }

    if ( ! empty( $apc_order_id ) ) {
        $candidate_requests[] = array(
            'url'       => $endpoint . '/Orders/' . rawurlencode( $apc_order_id ) . '.json',
            'target_id' => $apc_order_id,
        );
    }

    $cancelled          = false;
    $attempt_diagnostics = array();

    foreach ( $candidate_requests as $req ) {
        $response = wp_remote_request( $req['url'], array(
            'method'  => 'PUT',
            'headers' => $headers,
            'timeout' => 30,
            'body'    => $put_body,
        ) );

        $put_http_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
        $put_body_text = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
        $put_data      = json_decode( $put_body_text, true );
        $put_details   = $get_response_details( $put_data );
        $put_error     = is_wp_error( $response ) ? $response->get_error_message() : '';

        if ( in_array( $put_details['code'], array( '121', '122' ), true ) ) {
            $cancelled = true;
            break;
        }

        $verification = wp_remote_get( $req['url'], array(
            'headers' => $headers,
            'timeout' => 20,
        ) );
        if ( is_wp_error( $verification ) ) {
            $attempt_diagnostics[] = $format_response_details( 'PUT ' . $req['target_id'], $put_http_code, $put_details, $put_body_text, $put_error )
                . '; GET ' . $req['target_id'] . ' failed: ' . $verification->get_error_message();
            continue;
        }

        $verify_http_code = wp_remote_retrieve_response_code( $verification );
        $verify_body      = wp_remote_retrieve_body( $verification );
        $verify_data      = json_decode( $verify_body, true );
        $verify_details   = $get_response_details( $verify_data );
        if ( $verify_http_code === 404 || $verify_details['code'] === '107' || $verify_details['has_cancelled_status'] ) {
            $cancelled = true;
            break;
        }

        $attempt_diagnostics[] = $format_response_details( 'PUT ' . $req['target_id'], $put_http_code, $put_details, $put_body_text, $put_error )
            . '; ' . $format_response_details( 'GET ' . $req['target_id'], $verify_http_code, $verify_details, $verify_body );
    }

    if ( ! $cancelled ) {
        wp_send_json_error( array(
            'message' => sprintf(
                'Order #%s could not be cancelled at APC. %s The WooCommerce consignment data was not changed. APC only refuses cancellation once an order has been manifested; check the Manifests page in Hypaship if unsure.',
                $order->get_order_number(),
                implode( ' | ', $attempt_diagnostics )
            ),
        ), 409 );
    }

    $cancelled_ref = $apc_consignment ?: ( $apc_order_id ?: $wc_order_number );
    $order->delete_meta_data( '_apc_consignment_number' );
    $order->delete_meta_data( '_apc_order_id' );
    $order->delete_meta_data( '_apc_booked_at' );
    $order->delete_meta_data( '_apc_label_base64' );
            $order->delete_meta_data( '_apc_label_extra' );
    $order->update_meta_data( '_apc_last_cancelled_consignment', $cancelled_ref );
    $order->update_meta_data( '_apc_cancelled_at', current_time( 'mysql' ) );

    $status_changed = false;
    if ( $order->get_status() === 'completed' ) {
        $order->update_status(
            'processing',
            sprintf( 'Reverted to Processing after APC consignment %s was cancelled via Fulfillment Hub.', $cancelled_ref )
        );
        $status_changed = true;
    } else {
        $order->add_order_note( sprintf( 'APC Hypaship consignment %s cancelled via Fulfillment Hub.', $cancelled_ref ) );
    }

    if ( $order->get_meta( '_wcfh_fulfillment_status' ) === 'despatch' ) {
        $order->delete_meta_data( '_wcfh_fulfillment_status' );
    }
    $order->save();

    $sent_po    = (string) $order->get_meta( '_casafan_po_number' );
    $po_display = wcfh_format_casafan_po( $sent_po );

    wp_send_json_success( array(
        'order_id'           => $order_id,
        'order_number'       => $order->get_order_number(),
        'cancelled_ref'      => $cancelled_ref,
        'wc_status'          => strtolower( (string) $order->get_status() ),
        'fulfillment_status' => wcfh_get_order_fulfillment_status( $order ),
        'fulfillment_flag'   => wcfh_get_fulfillment_flag_html( wcfh_get_order_fulfillment_status( $order ) ),
        'has_po'             => $sent_po !== '',
        'po_display'         => $po_display,
        'message'            => sprintf(
            'Order #%s: APC consignment %s cancelled%s.',
            $order->get_order_number(),
            $cancelled_ref,
            $status_changed ? ' and order status reverted to Processing' : ''
        ),
    ) );
}

// Fulfillment workflow statuses (separate from the WooCommerce order status).
function wcfh_get_fulfillment_statuses() {
    return array(
        'unprocessed' => 'Unprocessed',
        'placed'      => 'Order placed with Casa',
        'pi_confirmed' => 'PI Order Confirmed',
        'confirmed'   => 'Order confirmed from Casa',
        'backorder'   => 'Back order at Casa',
        'shipped'     => 'Order shipped from Casa',
        'dhl_unmatched' => 'Shipped but no matching HFC order no',
        'dhl_shipped' => 'DHL shipped',
        'dhl_delivered' => 'DHL delivered',
        'arrived'     => 'Order arrived at Office',
        'despatch'    => 'Despatch',
        'collected'   => 'Collected',
        'completed'   => 'Complete',
    );
}

function wcfh_get_order_fulfillment_status( $order ) {
    $status = wcfh_get_order_base_fulfillment_status( $order );
    if ( wcfh_dhl_order_is_delivered( $order ) ) {
        if ( in_array( $status, array( 'despatch', 'collected', 'completed' ), true ) ) {
            return $status;
        }
        return 'dhl_delivered';
    }
    if ( in_array( $status, array( 'despatch', 'collected', 'completed' ), true ) ) {
        return $status;
    }
    // DHL tracking on the order means at least "DHL shipped", whatever earlier stage is stored.
    if ( '' !== (string) $order->get_meta( '_wcfh_dhl_tracking' ) && 'dhl_unmatched' !== $status ) {
        $order_of = array_keys( wcfh_get_fulfillment_statuses() );
        if ( array_search( $status, $order_of, true ) < array_search( 'dhl_shipped', $order_of, true ) ) {
            return 'dhl_shipped';
        }
    }
    return $status;
}

function wcfh_get_order_base_fulfillment_status( $order ) {
    $stored = (string) $order->get_meta( '_wcfh_fulfillment_status' );
    if ( isset( wcfh_get_fulfillment_statuses()[ $stored ] ) ) {
        return $stored;
    }
    if ( $order->get_meta( '_apc_consignment_number' ) || $order->get_meta( '_apc_order_id' ) || $order->get_meta( '_wcfh_dn_sent_to' ) || strtolower( (string) $order->get_status() ) === 'completed' ) {
        return 'despatch';
    }
    return $order->get_meta( '_casafan_po_number' ) !== '' ? 'placed' : 'unprocessed';
}

// Moves the stored status forward automatically only when it is still at an earlier stage.
function wcfh_advance_fulfillment_status( $order, $new_status ) {
    $order_of = array_keys( wcfh_get_fulfillment_statuses() );
    $current  = wcfh_get_order_fulfillment_status( $order );
    if ( array_search( $new_status, $order_of, true ) > array_search( $current, $order_of, true ) ) {
        $order->update_meta_data( '_wcfh_fulfillment_status', $new_status );
    }
}

function wcfh_get_fulfillment_flag_html( $status ) {
    $colors   = array(
        'unprocessed' => array( '#e2e4e7', '#3c434a' ),
        'placed'      => array( '#dbeafe', '#1d4ed8' ),
        'pi_confirmed' => array( '#e0e7ff', '#3730a3' ),
        'confirmed'   => array( '#cffafe', '#0e7490' ),
        'backorder'   => array( '#fee2e2', '#b91c1c' ),
        'shipped'     => array( '#fef3c7', '#b45309' ),
        'dhl_unmatched' => array( '#2563eb', '#ffffff' ),
        'dhl_shipped' => array( '#2563eb', '#ffffff' ),
        'dhl_delivered' => array( '#7e22ce', '#ffffff' ),
        'arrived'     => array( '#ede9fe', '#6d28d9' ),
        'despatch'    => array( '#d1fae5', '#047857' ),
        'collected'   => array( '#047857', '#ffffff' ),
        'completed'   => array( '#1e293b', '#ffffff' ),
    );
    $statuses = wcfh_get_fulfillment_statuses();
    $status   = isset( $statuses[ $status ] ) ? $status : 'unprocessed';

    return sprintf(
        '<span class="wcfh-fulfillment-flag" style="display:inline-block;background:%s;color:%s;padding:4px 8px;border-radius:12px;font-size:11px;font-weight:600;line-height:1.3;">🏳 %s</span>',
        esc_attr( $colors[ $status ][0] ),
        esc_attr( $colors[ $status ][1] ),
        esc_html( $statuses[ $status ] )
    );
}

// Completes the selected orders, emails tracking to the customer where an APC consignment exists,
// and records an Actions-history tag plus a WooCommerce order note.
function wcfh_complete_selected_orders( $order_ids ) {
    $completed = array();
    $skipped   = array();
    $completed_ids = array();
    $skipped_ids   = array();
    foreach ( $order_ids as $order_id ) {
        $order = wc_get_order( absint( $order_id ) );
        if ( ! $order ) {
            continue;
        }
        $label = '#' . $order->get_order_number();
        if ( $order->get_status() === 'completed' ) {
            $skipped[] = $label;
            $skipped_ids[] = $order->get_id();
            continue;
        }
        $tracking_ref = (string) ( $order->get_meta( '_apc_consignment_number' ) ?: $order->get_meta( '_apc_order_id' ) );
        if ( $tracking_ref !== '' ) {
            $postcode     = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
            $tracking_url = sprintf( 'https://apc-overnight.com/receiving-a-parcel/tracking?track=%s&postcode=%s', rawurlencode( $tracking_ref ), rawurlencode( preg_replace( '/\s+/', '', (string) $postcode ) ) );
            $parcels      = max( 1, absint( $order->get_meta( '_apc_parcel_count' ) ) );
            $order->add_order_note( sprintf(
                'Your order has been dispatched via APC Overnight (%d parcel(s)). Consignment Number: %s — Track your parcel here: %s',
                $parcels,
                $tracking_ref,
                $tracking_url
            ), 1 );
        }
        $order->update_meta_data( '_wcfh_manually_completed', current_time( 'mysql' ) );
        $order->update_meta_data( '_wcfh_fulfillment_status', 'completed' );
        $order->add_order_note( 'Order marked Complete from the Fulfillment Hub (Complete Selected Orders).' );
        $order->update_status( 'completed', 'Completed via Fulfillment Hub.' );
        $order->save();
        $completed[] = $label;
        $completed_ids[] = $order->get_id();
    }
    // Keep the orders ticked and visible after the page reloads.
    set_transient( 'wcfh_just_booked_ids_' . get_current_user_id(), array_merge( $completed_ids, $skipped_ids ), MINUTE_IN_SECONDS * 5 );

    if ( empty( $completed ) && empty( $skipped ) ) {
        return array( 'type' => 'error', 'message' => 'No valid orders were selected.' );
    }
    $message = empty( $completed ) ? '' : 'Marked Complete (tracking sent to customer where an APC consignment exists): ' . implode( ', ', $completed ) . '.';
    if ( ! empty( $skipped ) ) {
        $message .= ( $message !== '' ? ' ' : '' ) . 'Already complete: ' . implode( ', ', $skipped ) . '.';
    }
    return array( 'type' => empty( $completed ) ? 'warning' : 'success', 'message' => $message );
}

// 10. AJAX Handler: Sync Active Consignments with APC Hypaship
add_action( 'wp_ajax_wcfh_sync_apc_statuses', 'wcfh_ajax_sync_apc_statuses' );
function wcfh_ajax_sync_apc_statuses() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
    }

    if ( ! check_ajax_referer( 'wcfh_sync_apc_nonce', 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security check failed. Reload the page and try again.' ), 403 );
    }

    $active_orders = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array( 'wc-processing', 'wc-completed' ),
        'limit'      => 100,
        'meta_query' => array(
            'relation' => 'OR',
            array( 'key' => '_apc_consignment_number', 'compare' => 'EXISTS' ),
            array( 'key' => '_apc_order_id', 'compare' => 'EXISTS' ),
        ),
    ) );

    $checked   = 0;
    $cancelled = array();
    $cancellation_status_fields = array(
        'status',
        'orderstatus',
        'statusname',
        'consignmentstatus',
        'state',
        'event',
        'description',
    );
    $response_indicates_cancellation = function( $data ) use ( $cancellation_status_fields ) {
        if ( ! is_array( $data ) ) {
            return false;
        }

        $iterator = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
        foreach ( $iterator as $key => $value ) {
            $key = strtolower( (string) $key );
            if ( $key === 'code' && is_scalar( $value ) && trim( (string) $value ) === '107' ) {
                return true;
            }
            if ( in_array( $key, $cancellation_status_fields, true ) && is_scalar( $value ) && stripos( (string) $value, 'cancel' ) !== false ) {
                return true;
            }
        }

        return false;
    };

    foreach ( $active_orders as $order ) {
        if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }
        $apc_oid = trim( (string) $order->get_meta( '_apc_order_id' ) );
        $apc_con = trim( (string) $order->get_meta( '_apc_consignment_number' ) );
        if ( $apc_oid === '' && $apc_con === '' ) {
            continue;
        }

        $location = wcfh_get_apc_location_config( $order->get_meta( '_apc_location' ) ?: 'loc1' );
        if ( $location['endpoint'] === '' || $location['password'] === '' ) {
            wp_send_json_error( array(
                'message' => sprintf( 'APC Hypaship endpoint or password is missing for %s. Please configure it in Fulfillment Settings.', $location['name'] ),
            ), 400 );
        }
        $headers = array(
            'remote-user' => 'Basic ' . base64_encode( $location['username'] . ':' . $location['password'] ),
            'Accept'      => 'application/json',
        );

        $checked++;
        $lookup_urls = array();
        if ( $apc_oid !== '' ) {
            $lookup_urls[] = array(
                'url' => $location['endpoint'] . '/Orders/' . rawurlencode( $apc_oid ) . '.json',
                'not_found_confirms_cancellation' => true,
            );
        }
        if ( $apc_con !== '' ) {
            $norm = wcfh_normalize_waybill( $apc_con );
            $lookup_urls[] = array(
                'url' => $location['endpoint'] . '/Orders/' . rawurlencode( $norm ) . '.json?searchtype=CarrierWaybill',
                'not_found_confirms_cancellation' => false,
            );
        }
        if ( $apc_oid !== '' ) {
            $lookup_urls[] = array(
                'url' => $location['endpoint'] . '/Orders/' . rawurlencode( $apc_oid ) . '/Tracking.json',
                'not_found_confirms_cancellation' => false,
            );
        }

        $is_cancelled_in_apc = false;

        foreach ( $lookup_urls as $lookup ) {
            $res = wp_remote_get( $lookup['url'], array( 'headers' => $headers, 'timeout' => 20 ) );
            if ( is_wp_error( $res ) ) {
                continue;
            }

            $code = wp_remote_retrieve_response_code( $res );
            $body = wp_remote_retrieve_body( $res );
            $data = json_decode( $body, true );

            if ( $code === 404 && $lookup['not_found_confirms_cancellation'] ) {
                $is_cancelled_in_apc = true;
                break;
            }

            if ( $response_indicates_cancellation( $data ) ) {
                $is_cancelled_in_apc = true;
                break;
            }
        }

        if ( $is_cancelled_in_apc ) {
            $ref = $apc_con ?: $apc_oid;
            $order->delete_meta_data( '_apc_consignment_number' );
            $order->delete_meta_data( '_apc_order_id' );
            $order->delete_meta_data( '_apc_booked_at' );
            $order->delete_meta_data( '_apc_label_base64' );
            $order->delete_meta_data( '_apc_label_extra' );
            $order->update_meta_data( '_apc_last_cancelled_consignment', $ref );
            $order->update_meta_data( '_apc_cancelled_at', current_time( 'mysql' ) );
            $order->add_order_note( sprintf( 'Detected manual cancellation of APC consignment %s via Fulfillment Hub sync.', $ref ) );
            $order->save();
            $cancelled[] = '#' . $order->get_order_number();
        }
    }

    $orders_to_recover = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
        'limit'      => 50,
        'orderby'    => 'modified',
        'order'      => 'DESC',
        'meta_query' => array(
            array(
                'key'     => '_apc_last_cancelled_consignment',
                'value'   => '',
                'compare' => '!=',
            ),
        ),
    ) );

    $restored = array();
    foreach ( $orders_to_recover as $order ) {
        if ( ! is_object( $order ) || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }

        $cancelled_ref = trim( (string) $order->get_meta( '_apc_last_cancelled_consignment' ) );
        if ( $cancelled_ref === '' ) {
            continue;
        }

        $location = wcfh_get_apc_location_config( $order->get_meta( '_apc_location' ) ?: 'loc1' );
        if ( $location['endpoint'] === '' || $location['password'] === '' ) {
            continue;
        }

        $waybill = wcfh_normalize_waybill( $cancelled_ref );
        $url     = $location['endpoint'] . '/Orders/' . rawurlencode( $waybill ) . '.json?searchtype=CarrierWaybill';
        $headers = array(
            'remote-user' => 'Basic ' . base64_encode( $location['username'] . ':' . $location['password'] ),
            'Accept'      => 'application/json',
        );
        $response = wp_remote_get( $url, array( 'headers' => $headers, 'timeout' => 20 ) );
        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            continue;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || empty( $data ) || $response_indicates_cancellation( $data ) ) {
            continue;
        }

        $recovered_order_id = '';
        $iterator = new RecursiveIteratorIterator( new RecursiveArrayIterator( $data ) );
        foreach ( $iterator as $key => $value ) {
            $key = strtolower( (string) $key );
            if ( in_array( $key, array( 'ordernumber', 'orderid', 'order_id', 'order_number' ), true ) && ( is_string( $value ) || is_numeric( $value ) ) && (string) $value !== '' ) {
                $recovered_order_id = (string) $value;
            }
        }

        $order->update_meta_data( '_apc_consignment_number', wcfh_normalize_waybill( $cancelled_ref ) );
        if ( $recovered_order_id !== '' ) {
            $order->update_meta_data( '_apc_order_id', $recovered_order_id );
        }
        // A restored consignment keeps its original booking day (the waybill starts with it) so it doesn't land on today's manifest.
        $booked_day = preg_match( '/^(20\d{2})(\d{2})(\d{2})/', $waybill, $day_m ) && checkdate( (int) $day_m[2], (int) $day_m[3], (int) $day_m[1] ) ? sprintf( '%s-%s-%s 00:00:00', $day_m[1], $day_m[2], $day_m[3] ) : current_time( 'mysql' );
        $order->update_meta_data( '_apc_booked_at', $booked_day );
        $order->delete_meta_data( '_apc_last_cancelled_consignment' );
        $order->delete_meta_data( '_apc_cancelled_at' );
        $order->add_order_note( sprintf( 'Restored active APC consignment %s during Fulfillment Hub sync recovery.', $waybill ) );
        $order->save();
        $restored[] = '#' . $order->get_order_number();
    }

    $message = sprintf( 'Checked %d active consignment(s).', $checked );
    if ( ! empty( $cancelled ) ) {
        $message .= sprintf( ' Flagged %d manually cancelled order(s): %s.', count( $cancelled ), implode( ', ', $cancelled ) );
    }
    if ( ! empty( $restored ) ) {
        $message .= sprintf( ' Restored %d active consignment(s): %s.', count( $restored ), implode( ', ', $restored ) );
    }
    if ( empty( $cancelled ) && empty( $restored ) ) {
        $message .= ' All checked consignments remain active.';
    }

    wp_send_json_success( array(
        'checked'   => $checked,
        'cancelled' => $cancelled,
        'restored'  => $restored,
        'message'   => $message,
    ) );
}

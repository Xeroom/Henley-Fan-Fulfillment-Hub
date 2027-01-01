<?php
/**
 * DHL delivery-date tracker for the Fulfillment Hub.
 *
 * Reads CasaFan "tracking number" emails from Gmail (OAuth, read-only), looks the DHL number up
 * and emails the delivery date. Tracking numbers can also be entered by hand.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const WCFH_DHL_PAGE = 'wcfh-dhl-tracker';

add_action( 'admin_menu', function () {
    add_submenu_page( 'woocommerce', 'DHL Tracker', 'DHL Tracker', 'manage_woocommerce', WCFH_DHL_PAGE, 'wcfh_dhl_render_page' );
} );

function wcfh_dhl_settings() {
    return wp_parse_args( (array) get_option( 'wcfh_dhl_settings', array() ), array(
        'api'            => 'parcel_de',
        'api_key'        => '',
        'appname'        => '',
        'app_password'   => '',
        'zip'            => '',
        'client_id'      => '',
        'client_secret'  => '',
        'gmail_account'  => '',
        'notify_to'      => get_option( 'admin_email' ),
        'subject_filter' => 'tracking number',
    ) );
}

function wcfh_dhl_has_gmail_credentials() {
    $settings = wcfh_dhl_settings();
    return '' !== trim( (string) ( $settings['client_id'] ?? '' ) )
        && '' !== trim( (string) ( $settings['client_secret'] ?? '' ) )
        && '' !== trim( (string) get_option( 'wcfh_dhl_refresh_token' ) );
}

function wcfh_dhl_redirect_uri() {
    return admin_url( 'admin-post.php?action=wcfh_dhl_oauth' );
}

function wcfh_dhl_notice_transient_key( $token ) {
    return 'wcfh_dhl_notice_' . get_current_user_id() . '_' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
}

function wcfh_dhl_consume_notice() {
    if ( ! empty( $_GET['wcfh_dhl_notice_key'] ) ) {
        $key = wcfh_dhl_notice_transient_key( sanitize_text_field( wp_unslash( $_GET['wcfh_dhl_notice_key'] ) ) );
        $notice = get_transient( $key );
        if ( false !== $notice ) {
            delete_transient( $key );
            return (string) $notice;
        }
        return '';
    }
    return ! empty( $_GET['wcfh_dhl_notice'] )
        ? rawurldecode( sanitize_text_field( wp_unslash( $_GET['wcfh_dhl_notice'] ) ) )
        : '';
}

function wcfh_dhl_back( $notice ) {
    $page = ( isset( $_REQUEST['wcfh_return'] ) && 'hub' === $_REQUEST['wcfh_return'] ) ? 'wc-casafan-apc-hub' : WCFH_DHL_PAGE;
    $token = wp_generate_password( 24, false, false );
    set_transient( wcfh_dhl_notice_transient_key( $token ), (string) $notice, 5 * MINUTE_IN_SECONDS );
    wp_safe_redirect( add_query_arg( array( 'page' => $page, 'wcfh_dhl_notice_key' => $token ), admin_url( 'admin.php' ) ) );
    exit;
}

function wcfh_dhl_guard( $action ) {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Not allowed.' );
    }
    check_admin_referer( $action );
}

// ---- DHL lookups ----

function wcfh_dhl_lookup( $number, $confirm_waybill = true ) {
    $s = wcfh_dhl_settings();
    return 'unified' === $s['api'] ? wcfh_dhl_lookup_unified( $number, $s, $confirm_waybill ) : wcfh_dhl_lookup_parcel_de( $number, $s, $confirm_waybill );
}

function wcfh_dhl_numeric_candidates( $value ) {
    $candidates = array();
    $walk = function ( $item, $parent_key = '' ) use ( &$walk, &$candidates ) {
        if ( is_array( $item ) || is_object( $item ) ) {
            foreach ( (array) $item as $key => $child ) {
                $walk( $child, (string) $key );
            }
            return;
        }
        if ( ! preg_match( '/(?:waybill|shipment|consignment|tracking|piece|reference|id)/i', $parent_key ) ) {
            return;
        }
        if ( preg_match_all( '/(?<!\d)(\d{8,12})(?!\d)/', (string) $item, $matches ) ) {
            $candidates = array_merge( $candidates, $matches[1] );
        }
    };
    $walk( $value );
    return array_values( array_unique( $candidates ) );
}

function wcfh_dhl_confirmed_waybill_candidates( $tracking, $lookup_value, $additional = array() ) {
    $tracking_keys = array_map( 'wcfh_dhl_identifier_key', wcfh_dhl_identifier_variants( $tracking ) );
    $confirmed    = array();
    $candidates   = array_values( array_unique( array_merge(
        wcfh_dhl_numeric_candidates( $lookup_value ),
        array_map( 'strval', (array) $additional )
    ) ) );
    foreach ( $candidates as $candidate ) {
        if ( in_array( wcfh_dhl_identifier_key( $candidate ), $tracking_keys, true ) ) {
            continue;
        }
        $candidate_info = wcfh_dhl_lookup( $candidate, false );
        if ( empty( $candidate_info['found'] ) ) {
            continue;
        }
        $candidate_keys = array_map( 'wcfh_dhl_identifier_key', array_merge(
            array_values( array_unique( array_filter( (array) ( $candidate_info['identifiers'] ?? array() ) ) ) ),
            array_values( array_unique( array_filter( (array) ( $candidate_info['pieces'] ?? array() ) ) ) )
        ) );
        if ( array_intersect( $tracking_keys, $candidate_keys ) ) {
            $confirmed[] = $candidate;
        }
    }
    return array_values( array_unique( $confirmed ) );
}

function wcfh_dhl_lookup_matches_tracking( $tracking, $info ) {
    $tracking_keys = array_map( 'wcfh_dhl_identifier_key', wcfh_dhl_identifier_variants( $tracking ) );
    $lookup_keys   = array_map( 'wcfh_dhl_identifier_key', array_values( array_unique( array_filter( array_merge(
        (array) ( $info['identifiers'] ?? array() ),
        (array) ( $info['pieces'] ?? array() )
    ) ) ) ) );
    return (bool) array_intersect( $tracking_keys, $lookup_keys );
}

function wcfh_dhl_lookup_unique_piece( $info ) {
    $pieces = array_values( array_filter( (array) ( $info['pieces'] ?? array() ), function ( $piece ) {
        return preg_match( '/^\d{18}$/', (string) wcfh_dhl_identifier_key( $piece ) );
    } ) );
    $piece_keys = array_values( array_unique( array_map( 'wcfh_dhl_identifier_key', $pieces ) ) );
    if ( 1 !== count( $piece_keys ) ) {
        return '';
    }
    return (string) $piece_keys[0];
}

function wcfh_dhl_error( $message ) {
    return array( 'found' => false, 'error' => $message );
}

function wcfh_dhl_http_error( $code, $res ) {
    $body = wp_strip_all_tags( wp_remote_retrieve_body( $res ) );
    $body = trim( preg_replace( '/\s+/', ' ', $body ) );
    return 'DHL returned HTTP ' . $code . ( '' !== $body ? ': ' . mb_substr( $body, 0, 200 ) : '' );
}

function wcfh_dhl_lookup_unified( $number, $s, $confirm_waybill = true ) {
    $res = wp_remote_get( 'https://api-eu.dhl.com/track/shipments?trackingNumber=' . rawurlencode( $number ), array(
        'timeout' => 30,
        'headers' => array( 'DHL-API-Key' => $s['api_key'], 'Accept' => 'application/json' ),
    ) );
    if ( is_wp_error( $res ) ) {
        return wcfh_dhl_error( $res->get_error_message() );
    }
    $code = wp_remote_retrieve_response_code( $res );
    if ( 404 === $code ) {
        return array( 'found' => false );
    }
    if ( 200 !== $code ) {
        return wcfh_dhl_error( wcfh_dhl_http_error( $code, $res ) );
    }
    $data     = json_decode( wp_remote_retrieve_body( $res ), true );
    $shipment = $data['shipments'][0] ?? array();
    if ( ! is_array( $shipment ) || empty( $shipment ) ) {
        return array( 'found' => false );
    }
    $status   = $shipment['status'] ?? array();
    $window   = $shipment['estimatedDeliveryTimeFrame'] ?? array();
    $identifiers = wcfh_dhl_extract_identifiers( $shipment );
    $waybills    = $confirm_waybill
        ? wcfh_dhl_confirmed_waybill_candidates(
            $number,
            $shipment,
            wcfh_dhl_extract_labelled_identifiers( $shipment, 'waybill' )
        )
        : wcfh_dhl_extract_labelled_identifiers( $shipment, 'waybill' );
    $pieces      = wcfh_dhl_extract_labelled_identifiers( $shipment, 'piece' );
    foreach ( array( 'id', 'trackingNumber', 'pieceCode' ) as $identifier_key ) {
        $identifier = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $shipment[ $identifier_key ] ?? '' ) );
        if ( strlen( $identifier ) >= 8 && strlen( $identifier ) <= 20 ) {
            $pieces = array_merge( $pieces, wcfh_dhl_identifier_variants( $identifier ) );
        }
    }
    $pieces      = array_values( array_unique( array_filter( $pieces, function ( $piece ) use ( $waybills ) {
        return ! in_array( $piece, $waybills, true );
    } ) ) );
    $identifiers = array_values( array_unique( array_merge( $identifiers, $pieces, $waybills ) ) );
    $identifiers = array_values( array_unique( $identifiers ) );
    return array(
        'found'       => true,
        'identifiers' => $identifiers,
        'pieces'      => $pieces,
        'waybills'    => $waybills,
        'status'      => $status['description'] ?? ( $status['status'] ?? 'Unknown' ),
        'status_time' => $status['timestamp'] ?? '',
        'estimated'   => $shipment['estimatedTimeOfDelivery'] ?? ( $window['estimatedThrough'] ?? ( $window['estimatedFrom'] ?? '' ) ),
        'delivered'   => 'delivered' === strtolower( (string) ( $status['statusCode'] ?? '' ) ),
    );
}

function wcfh_dhl_lookup_parcel_de( $number, $s, $confirm_waybill = true ) {
    $xml = sprintf(
        '<?xml version="1.0" encoding="UTF-8"?><data appname="%s" password="%s" request="d-get-piece-detail" language-code="en" piece-code="%s" zip-code="%s"/>',
        esc_attr( $s['appname'] ),
        esc_attr( $s['app_password'] ),
        esc_attr( $number ),
        esc_attr( $s['zip'] )
    );
    $res = wp_remote_get( add_query_arg( 'xml', rawurlencode( $xml ), 'https://api-eu.dhl.com/parcel/de/tracking/v0/shipments' ), array(
        'timeout' => 30,
        'headers' => array( 'DHL-API-Key' => $s['api_key'], 'Authorization' => 'Basic ' . base64_encode( $s['appname'] . ':' . $s['app_password'] ) ),
    ) );
    if ( is_wp_error( $res ) ) {
        return wcfh_dhl_error( $res->get_error_message() );
    }
    $code = wp_remote_retrieve_response_code( $res );
    if ( 200 !== $code ) {
        return wcfh_dhl_error( wcfh_dhl_http_error( $code, $res ) );
    }
    $root = simplexml_load_string( wp_remote_retrieve_body( $res ) );
    if ( ! $root ) {
        return wcfh_dhl_error( 'Unreadable DHL response' );
    }
    $shipment = $root->xpath( "//data[@name='piece-shipment']" );
    if ( empty( $shipment ) ) {
        return array( 'found' => false );
    }
    $attrs = array();
    foreach ( $shipment[0]->attributes() as $k => $v ) {
        $attrs[ (string) $k ] = (string) $v;
    }
    $events    = $shipment[0]->xpath( ".//data[@name='piece-event']" );
    $last      = $events ? end( $events ) : null;
    $estimated = '';
    foreach ( $attrs as $k => $v ) {
        if ( '' !== $v && false !== strpos( $k, 'estimated' ) ) {
            $estimated = $v;
            break;
        }
    }
    $identifiers = wcfh_dhl_extract_identifiers( $attrs );
    $waybills    = $confirm_waybill
        ? wcfh_dhl_confirmed_waybill_candidates(
            $number,
            $attrs,
            wcfh_dhl_extract_labelled_identifiers( $attrs, 'waybill' )
        )
        : wcfh_dhl_extract_labelled_identifiers( $attrs, 'waybill' );
    $pieces      = wcfh_dhl_extract_labelled_identifiers( $attrs, 'piece' );
    $pieces      = array_values( array_unique( array_filter( $pieces, function ( $piece ) use ( $waybills ) {
        return ! in_array( $piece, $waybills, true );
    } ) ) );
    if ( empty( $pieces ) && '' !== (string) $number ) {
        $pieces = wcfh_dhl_identifier_variants( $number );
    }
    return array(
        'found'       => true,
        'identifiers' => $identifiers,
        'pieces'      => $pieces,
        'waybills'    => $waybills,
        'status'      => $attrs['short-status'] ?? ( $attrs['status'] ?? ( $last ? (string) $last['event-status'] : 'Unknown' ) ),
        'status_time' => $attrs['status-timestamp'] ?? ( $last ? (string) $last['event-timestamp'] : '' ),
        'estimated'   => $estimated ?: ( $attrs['delivery-date'] ?? '' ),
        'delivered'   => '1' === ( $attrs['delivery-event-flag'] ?? '' ),
    );
}

function wcfh_dhl_track_url( $number ) {
    $number = preg_replace( '/[^A-Za-z0-9]/', '', (string) $number );
    return 'https://www.dhl.com/global-en/home/tracking.html?tracking-id=' . rawurlencode( $number );
}

function wcfh_dhl_tracked_row_for_identifier( $number, $tracked = null ) {
    $tracked = is_array( $tracked ) ? $tracked : (array) get_option( 'wcfh_dhl_tracked', array() );
    $variants = wcfh_dhl_identifier_variants( $number );
    foreach ( $tracked as $tracking => $row ) {
        $known = array_merge(
            wcfh_dhl_identifier_variants( $tracking ),
            (array) ( $row['aliases'] ?? array() )
        );
        if ( array_intersect( $variants, $known ) ) {
            return array( 'number' => (string) $tracking, 'row' => (array) $row );
        }
    }
    return array();
}

function wcfh_dhl_extract_identifiers( $value ) {
    $identifiers = array();
    $walk = function ( $item, $parent_key = '' ) use ( &$walk, &$identifiers ) {
        if ( is_array( $item ) || is_object( $item ) ) {
            foreach ( (array) $item as $key => $child ) {
                $walk( $child, (string) $key );
            }
            return;
        }
        $candidate = trim( (string) $item );
        if (
            preg_match( '/(?:^|[-_.])(piece|waybill|tracking)([-_. ]*(?:code|id|number))?$|^shipment([-_. ]*(?:id|number|code))$/i', $parent_key )
            && preg_match( '/^[A-Za-z0-9 -]{8,30}$/', $candidate )
        ) {
            $candidate = preg_replace( '/[^A-Za-z0-9]/', '', $candidate );
            if ( strlen( $candidate ) >= 8 && strlen( $candidate ) <= 20 ) {
                $identifiers = array_merge( $identifiers, wcfh_dhl_identifier_variants( $candidate ) );
            }
        }
    };
    $walk( $value );
    return array_values( array_unique( $identifiers ) );
}

function wcfh_dhl_extract_labelled_identifiers( $value, $label ) {
    $identifiers = array();
    $walk = function ( $item, $parent_key = '' ) use ( &$walk, &$identifiers, $label ) {
        if ( is_array( $item ) || is_object( $item ) ) {
            foreach ( (array) $item as $key => $child ) {
                $walk( $child, (string) $key );
            }
            return;
        }
        $candidate = preg_replace( '/[^A-Za-z0-9]/', '', (string) $item );
        if ( false !== stripos( $parent_key, $label ) && strlen( $candidate ) >= 8 && strlen( $candidate ) <= 20 ) {
            $identifiers[] = $candidate;
        }
    };
    $walk( $value );
    return array_values( array_unique( $identifiers ) );
}

function wcfh_dhl_identifier_variants( $identifier ) {
    $identifier = preg_replace( '/[^A-Za-z0-9]/', '', (string) $identifier );
    if ( '' === $identifier ) {
        return array();
    }
    $variants = array( $identifier );
    if ( ctype_digit( $identifier ) && strlen( $identifier ) >= 12 ) {
        $unpadded = ltrim( $identifier, '0' );
        if ( '' !== $unpadded ) {
            $variants[] = $unpadded;
            if ( strlen( $unpadded ) === 18 ) {
                $variants[] = '00' . $unpadded;
            }
        }
    }
    return array_values( array_unique( $variants ) );
}

function wcfh_dhl_identifier_key( $identifier ) {
    $identifier = preg_replace( '/[^A-Za-z0-9]/', '', (string) $identifier );
    if ( ctype_digit( $identifier ) && strlen( $identifier ) >= 12 ) {
        return ltrim( $identifier, '0' );
    }
    return $identifier;
}

function wcfh_dhl_report( $number, $info ) {
    $lines = array( 'DHL tracking number: ' . $number );
    if ( ! empty( $info['error'] ) ) {
        $lines[] = 'Lookup failed: ' . $info['error'];
    } elseif ( empty( $info['found'] ) ) {
        $lines[] = 'DHL has no data for this number yet (it is often live a few hours after dispatch).';
    } else {
        if ( $info['delivered'] ) {
            $lines[] = 'Delivered: ' . ( $info['status_time'] ?: 'date not given' );
        } else {
            $lines[] = 'Estimated delivery: ' . ( $info['estimated'] ?: 'not available yet' );
        }
        $lines[] = 'Status: ' . $info['status'] . ' (' . ( $info['status_time'] ?: 'n/a' ) . ')';
    }
    $lines[] = 'Track online: ' . wcfh_dhl_track_url( $number );
    return implode( "\n", $lines );
}

function wcfh_dhl_acquire_lock( $timeout = 0 ) {
    global $wpdb;
    $lock_name = 'wcfh_dhl_run_lock_' . get_current_blog_id();
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, (int) $timeout ) ) === 1;
}

function wcfh_dhl_release_lock() {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'wcfh_dhl_run_lock_' . get_current_blog_id() ) );
}

// Looks a number up, stores the result and emails it when it is new or has changed.
function wcfh_dhl_track( $number, $source = 'manual', $manage_lock = true, $known_waybill = '' ) {
    if ( $manage_lock && ! wcfh_dhl_acquire_lock( 5 ) ) {
        return wcfh_dhl_error( 'A Casa email check is updating DHL tracking. Please try again shortly.' );
    }
    $lookup_tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $existing = wcfh_dhl_tracked_row_for_identifier( $number, $lookup_tracked );
    $stored_waybill = trim( (string) ( $existing['row']['waybill'] ?? '' ) );
    $known_waybill = preg_replace( '/[^A-Za-z0-9]/', '', (string) $known_waybill );
    $lookup_number = $known_waybill ?: $stored_waybill;
    $used_waybill_lookup = '' !== $lookup_number
        && preg_match( '/^\d{8,12}$/', $lookup_number )
        && wcfh_dhl_identifier_key( $lookup_number ) !== wcfh_dhl_identifier_key( $number );
    $waybill_lookup_valid = false;
    $rejected_waybill     = '';
    $canonical_from_waybill = '';
    if ( $used_waybill_lookup ) {
        $info = wcfh_dhl_lookup( $lookup_number, false );
        if ( ! empty( $info['found'] ) && '' !== ( $canonical_from_waybill = wcfh_dhl_lookup_unique_piece( $info ) ) ) {
            $waybill_lookup_valid = true;
        } elseif ( ! empty( $info['found'] ) ) {
            $rejected_waybill = $lookup_number;
            $info = wcfh_dhl_lookup( $number );
        } else {
            $info = wcfh_dhl_lookup( $number );
        }
    } else {
        $info = wcfh_dhl_lookup( $number );
    }
    if ( $waybill_lookup_valid && '' !== $known_waybill && ctype_digit( $known_waybill ) && strlen( $known_waybill ) >= 8 && strlen( $known_waybill ) <= 12 ) {
        $info['waybills'] = array_values( array_unique( array_merge(
            (array) ( $info['waybills'] ?? array() ),
            array( $known_waybill )
        ) ) );
        $info['identifiers'] = array_values( array_unique( array_merge(
            (array) ( $info['identifiers'] ?? array() ),
            array( $known_waybill )
        ) ) );
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $requested_number = (string) $number;
    $candidate_ids = array_values( array_unique( array_merge(
        wcfh_dhl_identifier_variants( $requested_number ),
        (array) ( $info['identifiers'] ?? array() )
    ) ) );
    foreach ( $tracked as $tracked_number => $tracked_row ) {
        if (
            ! empty( $tracked_row['unlinked_order_id'] )
            && array_intersect( $candidate_ids, array_merge(
                wcfh_dhl_identifier_variants( $tracked_number ),
                (array) ( $tracked_row['unlinked_aliases'] ?? array() )
            ) )
        ) {
            $info['tracking_number'] = (string) $tracked_number;
            $info['unlinked']       = true;
            if ( $manage_lock ) {
                wcfh_dhl_release_lock();
            }
            return $info;
        }
    }
    $piece_ids = array_values( array_unique( array_filter( (array) ( $info['pieces'] ?? array() ) ) ) );
    $piece_keys = array_values( array_unique( array_filter( array_map( 'wcfh_dhl_identifier_key', $piece_ids ), function ( $identifier ) {
        return strlen( (string) $identifier ) >= 12;
    } ) ) );
    if ( $used_waybill_lookup && '' !== $canonical_from_waybill ) {
        $number = $canonical_from_waybill;
    } elseif ( $used_waybill_lookup ) {
        $number = (string) ( $existing['number'] ?? $requested_number );
    } elseif ( 1 === count( $piece_keys ) ) {
        $piece_variants = array_values( array_filter( $piece_ids, function ( $identifier ) use ( $piece_keys ) {
            return wcfh_dhl_identifier_key( $identifier ) === $piece_keys[0];
        } ) );
        usort( $piece_variants, function ( $a, $b ) {
            return strlen( $b ) <=> strlen( $a );
        } );
        $number = ! empty( $piece_variants ) ? (string) $piece_variants[0] : $requested_number;
    }
    foreach ( $tracked as $tracked_number => $tracked_row ) {
        $known_ids = array_merge(
            wcfh_dhl_identifier_variants( $tracked_number ),
            (array) ( $tracked_row['aliases'] ?? array() )
        );
        if ( array_intersect( $candidate_ids, $known_ids ) ) {
            $candidate_ids = array_values( array_unique( array_merge(
                $candidate_ids,
                $known_ids,
                wcfh_dhl_identifier_variants( $tracked_number )
            ) ) );
        }
    }
    if ( isset( $tracked[ $number ] ) || $number !== $requested_number ) {
        $merged_row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $candidate_ids, $number );
        if ( ! empty( $merged_row ) ) {
            $tracked[ $number ] = $merged_row;
        }
    }
    $info['tracking_number'] = (string) $number;
    $row = $tracked[ $number ] ?? array( 'added' => time(), 'source' => $source, 'reported' => '' );
    if ( 'gmail' === $source ) {
        $row['source'] = 'gmail';
    }
    $hash    = md5( wp_json_encode( array( $info['found'] ?? false, $info['status'] ?? '', $info['estimated'] ?? '', $info['delivered'] ?? false ) ) );

    $row['checked']   = time();
    if (
        empty( $row['delivery_email_ts'] )
        && '' === trim( (string) ( $row['delivery_date'] ?? '' ) )
        && ! empty( $info['found'] )
        && empty( $info['delivered'] )
    ) {
        $row['estimated'] = (string) ( $info['estimated'] ?? '' );
        $api_date_value = (string) $row['estimated'];
        $api_date_ts = '' !== $api_date_value ? strtotime( $api_date_value ) : false;
        if ( false !== $api_date_ts ) {
            $row['delivery_date'] = wp_date( 'Y-m-d', $api_date_ts );
        }
    }
    $aliases = array_values( array_unique( array_merge(
        (array) ( $row['aliases'] ?? array() ),
        $candidate_ids
    ) ) );
    $row['aliases'] = array_values( array_filter( $aliases, function ( $alias ) use ( $number ) {
        return is_string( $alias ) && $alias !== '' && $alias !== $number;
    } ) );
    if ( '' !== $rejected_waybill ) {
        $row['aliases'] = array_values( array_filter( $row['aliases'], function ( $alias ) use ( $rejected_waybill ) {
            return wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $rejected_waybill );
        } ) );
        if ( wcfh_dhl_identifier_key( (string) ( $row['waybill'] ?? '' ) ) === wcfh_dhl_identifier_key( $rejected_waybill ) ) {
            unset( $row['waybill'] );
            unset( $row['waybill_ambiguous'] );
        }
    }
    $waybills = array_values( array_unique( array_filter( (array) ( $info['waybills'] ?? array() ) ) ) );
    if ( 1 === count( $waybills ) ) {
        $row['waybill'] = $waybills[0];
        unset( $row['waybill_ambiguous'] );
    } elseif ( count( $waybills ) > 1 ) {
        unset( $row['waybill'] );
        $row['waybill_ambiguous'] = true;
    }
    if ( ! empty( $info['found'] ) ) {
        unset( $row['waybill_recheck'] );
    }

    if ( ( $row['reported'] ?? '' ) !== $hash && empty( $info['error'] ) ) {
        $s = wcfh_dhl_settings();
        if ( wp_mail( $s['notify_to'], 'DHL delivery date for ' . $number, wcfh_dhl_report( $number, $info ) ) ) {
            $row['reported'] = $hash;
        }
    }
    $tracked[ $number ] = $row;
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    $matched_orders = empty( $row['split_delivery'] )
        ? wcfh_dhl_find_orders_by_identifiers( array_merge( array( $number ), (array) $row['aliases'] ) )
        : array();
    foreach ( $matched_orders as $linked_order ) {
        $old_tracking = trim( (string) $linked_order->get_meta( '_wcfh_dhl_tracking' ) );
        if ( '' !== $old_tracking && $old_tracking !== $number ) {
            $linked_order->update_meta_data( '_wcfh_dhl_tracking', $number );
            $linked_order->update_meta_data( '_wcfh_dhl_aliases', array_values( array_unique( array_merge(
                (array) $linked_order->get_meta( '_wcfh_dhl_aliases' ),
                array_filter( array( $old_tracking ) )
            ) ) ) );
            $linked_order->add_order_note( sprintf( 'DHL tracking corrected from %s to Piece %s.', $old_tracking, $number ) );
        } elseif ( '' === $old_tracking ) {
            $linked_order->update_meta_data( '_wcfh_dhl_tracking', $number );
        }
        wcfh_dhl_apply_tracked_metadata_to_order( $linked_order, $number, $row );
        if ( 1 === count( $waybills ) ) {
            $linked_tracking = trim( (string) $linked_order->get_meta( '_wcfh_dhl_tracking' ) );
            if ( '' !== $linked_tracking && $linked_tracking !== $number ) {
                $linked_order->update_meta_data( '_wcfh_dhl_tracking', $number );
                $linked_order->add_order_note( sprintf(
                    'DHL tracking identifier %s canonicalized to Piece %s; the previous identifier is retained as Waybill/alias.',
                    $linked_tracking,
                    $number
                ) );
            } elseif ( '' === $linked_tracking ) {
                $linked_order->update_meta_data( '_wcfh_dhl_tracking', $number );
            }
            wcfh_dhl_store_order_aliases(
                $linked_order,
                $number,
                array_merge( array_filter( array( $linked_tracking ) ), (array) $linked_order->get_meta( '_wcfh_dhl_aliases' ), (array) $row['aliases'], array( $waybills[0] ) ),
                $waybills[0]
            );
        } elseif ( count( $waybills ) > 1 ) {
            $linked_order->delete_meta_data( '_wcfh_dhl_waybill' );
        } elseif ( '' !== $rejected_waybill ) {
            $linked_order->update_meta_data( '_wcfh_dhl_aliases', array_values( array_filter(
                (array) $linked_order->get_meta( '_wcfh_dhl_aliases' ),
                function ( $alias ) use ( $rejected_waybill ) {
                    return wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $rejected_waybill );
                }
            ) ) );
            if ( wcfh_dhl_identifier_key( (string) $linked_order->get_meta( '_wcfh_dhl_waybill' ) ) === wcfh_dhl_identifier_key( $rejected_waybill ) ) {
                $linked_order->delete_meta_data( '_wcfh_dhl_waybill' );
            }
        }
        $linked_order->save();
    }
    if ( $manage_lock ) {
        wcfh_dhl_release_lock();
    }
    return $info;
}

// ---- Gmail (read-only OAuth) ----

function wcfh_dhl_gmail_token() {
    if ( ! wcfh_dhl_has_gmail_credentials() ) {
        return new WP_Error( 'wcfh_dhl', 'Gmail is not connected.' );
    }
    $cached = get_transient( 'wcfh_dhl_access_token' );
    if ( $cached ) {
        return $cached;
    }
    $s       = wcfh_dhl_settings();
    $refresh = get_option( 'wcfh_dhl_refresh_token' );
    if ( ! $refresh || ! $s['client_id'] || ! $s['client_secret'] ) {
        return new WP_Error( 'wcfh_dhl', 'Gmail is not connected.' );
    }
    $res = wp_remote_post( 'https://oauth2.googleapis.com/token', array( 'timeout' => 30, 'body' => array(
        'client_id'     => $s['client_id'],
        'client_secret' => $s['client_secret'],
        'refresh_token' => $refresh,
        'grant_type'    => 'refresh_token',
    ) ) );
    if ( is_wp_error( $res ) ) {
        return $res;
    }
    $body = json_decode( wp_remote_retrieve_body( $res ), true );
    if ( empty( $body['access_token'] ) ) {
        return new WP_Error( 'wcfh_dhl', 'Gmail token refresh failed: ' . ( $body['error_description'] ?? 'unknown error' ) );
    }
    set_transient( 'wcfh_dhl_access_token', $body['access_token'], max( 60, (int) ( $body['expires_in'] ?? 3600 ) - 120 ) );
    return $body['access_token'];
}

function wcfh_dhl_gmail_get( $path ) {
    $token = wcfh_dhl_gmail_token();
    if ( is_wp_error( $token ) ) {
        return $token;
    }
    $res = wp_remote_get( 'https://gmail.googleapis.com/gmail/v1/users/me' . $path, array(
        'timeout' => 30,
        'headers' => array( 'Authorization' => 'Bearer ' . $token ),
    ) );
    if ( is_wp_error( $res ) ) {
        return $res;
    }
    if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
        return new WP_Error( 'wcfh_dhl', 'Gmail API returned HTTP ' . wp_remote_retrieve_response_code( $res ) );
    }
    return json_decode( wp_remote_retrieve_body( $res ), true );
}

function wcfh_dhl_part_text( $part ) {
    $text = '';
    if ( ! empty( $part['body']['data'] ) && in_array( $part['mimeType'] ?? '', array( 'text/plain', 'text/html' ), true ) ) {
        $text .= base64_decode( strtr( $part['body']['data'], '-_', '+/' ) ) . "\n";
    }
    foreach ( $part['parts'] ?? array() as $child ) {
        $text .= wcfh_dhl_part_text( $child );
    }
    return $text;
}

function wcfh_dhl_part_html( $part ) {
    $html = '';
    if ( ! empty( $part['body']['data'] ) && 'text/html' === ( $part['mimeType'] ?? '' ) ) {
        $html .= base64_decode( strtr( $part['body']['data'], '-_', '+/' ) ) . "\n";
    }
    foreach ( $part['parts'] ?? array() as $child ) {
        $html .= wcfh_dhl_part_html( $child );
    }
    return $html;
}

function wcfh_dhl_page_links( $html, $base_url = '' ) {
    $links = array();
    $found = array();
    $html = str_replace( array( '\\/', '\\u0026', '\\u003d', '\\u002d' ), array( '/', '&', '=', '-' ), (string) $html );
    if ( preg_match_all( '/<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', (string) $html, $matches, PREG_SET_ORDER ) ) {
        foreach ( $matches as $match ) {
            $found[] = array( $match[2], wp_strip_all_tags( $match[3] ) );
        }
    }
    if ( preg_match_all( '~(?:https?:)?//[A-Za-z0-9._\~:/?\#\[\]@!$&()*+,;=%-]+~i', (string) $html, $raw_urls ) ) {
        foreach ( $raw_urls[0] as $raw_url ) {
            $found[] = array( stripslashes( html_entity_decode( $raw_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), '' );
        }
    }
    foreach ( $found as $match ) {
        $href = trim( html_entity_decode( (string) $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( preg_match( '#^//#', $href ) ) {
            $href = 'https:' . $href;
        } elseif ( '' !== $base_url && ! preg_match( '#^https?://#i', $href ) ) {
            $href = wcfh_dhl_absolute_tracking_url( $href, $base_url );
        }
        $host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
        if ( ! preg_match( '/(?:^|\.)dhl\.(?:com|de|co\.uk)$/i', $host ) ) {
            continue;
        }
        $links[] = array(
            'url'  => $href,
            'text' => trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $match[1] ) ) ),
        );
    }
    $unique = array();
    foreach ( $links as $link ) {
        if ( ! isset( $unique[ $link['url'] ] ) ) {
            $unique[ $link['url'] ] = $link;
        } elseif ( '' !== $link['text'] ) {
            $unique[ $link['url'] ]['text'] = trim( $unique[ $link['url'] ]['text'] . ' ' . $link['text'] );
        }
    }
    return array_values( $unique );
}

function wcfh_dhl_absolute_tracking_url( $url, $base_url ) {
    return WP_Http::make_absolute_url( $url, $base_url );
}

function wcfh_dhl_fetch_tracking_page( $url, &$effective_url = null, &$retryable = false, &$http_code = 0, &$http_error = '', $max_redirects = 5, $timeout = 20, &$response_detail = null ) {
    $effective_url = $url;
    $retryable = false;
    $http_code = 0;
    $http_error = '';
    $response_detail = array(
        'content_type' => '',
        'body_length'  => 0,
        'body_preview' => '',
        'script_sources' => array(),
        'hops' => array(),
    );
    for ( $redirects = 0; $redirects <= $max_redirects; $redirects++ ) {
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( ! preg_match( '/(?:^|\.)dhl\.(?:com|de|co\.uk)$/i', $host ) ) {
            return '';
        }
        $res = wp_safe_remote_get( $url, array(
            'timeout'     => max( 3, (int) $timeout ),
            'redirection' => 0,
            'user-agent'  => 'Mozilla/5.0 (compatible; HenleyFanFulfillmentHub/1.0)',
            'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
            'limit_response_size' => 1048576,
        ) );
        if ( is_wp_error( $res ) ) {
            $retryable = true;
            $http_error = $res->get_error_message();
            return '';
        }
        $code = (int) wp_remote_retrieve_response_code( $res );
        $http_code = $code;
        $response_detail['content_type'] = mb_substr( (string) wp_remote_retrieve_header( $res, 'content-type' ), 0, 120 );
        $response_body = (string) wp_remote_retrieve_body( $res );
        $response_detail['body_length'] = strlen( $response_body );
        $visible_response = wcfh_dhl_visible_tracking_html( $response_body );
        $response_detail['body_preview'] = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $visible_response ) ) );
        $response_detail['body_preview'] = mb_substr( $response_detail['body_preview'], 0, 500 );
        $response_detail['script_sources'] = array();
        if ( preg_match_all( '/<script\b[^>]*\bsrc=(["\'])(.*?)\1/i', $response_body, $scripts ) ) {
            $response_detail['script_sources'] = array_slice( array_map( function ( $source ) {
                return mb_substr( (string) $source, 0, 500 );
            }, array_values( array_unique( $scripts[2] ) ) ), 0, 12 );
        }
        $hop = $response_detail;
        unset( $hop['hops'] );
        $response_detail['hops'][] = $hop;
        if ( $code >= 300 && $code < 400 ) {
            $location = trim( (string) wp_remote_retrieve_header( $res, 'location' ) );
            if ( '' === $location ) {
                return '';
            }
            $url = wcfh_dhl_absolute_tracking_url( $location, $url );
            $effective_url = $url;
            continue;
        }
        if ( 200 === $code ) {
            $effective_url = $url;
            return $response_body;
        }
        $retryable = 408 === $code || 429 === $code || $code >= 500;
        $http_error = 'HTTP ' . $code;
        return '';
    }
    $retryable = true;
    return '';
}

function wcfh_dhl_waybill_in_tracking_page( $html, $tracking, $abroad_only = false ) {
    $tracking_key = wcfh_dhl_identifier_key( $tracking );
    $decoded      = str_replace( array( '\\/', '\\u0026', '\\u003d', '\\u002d' ), array( '/', '&', '=', '-' ), (string) $html );
    $patterns     = array(
        '/["\'](?:waybill|waybillNumber|shipmentNumber|consignmentNumber)["\']\s*:\s*["\']?(\d{8,12})["\']?(?!\d)/i',
        '/\b(?:waybill|shipment\s+(?:number|no\.?)|consignment\s+(?:number|no\.?))\s*(?:[:\-]|\b(?:is|is number))\s*(\d{8,12})(?!\d)/i',
        '/["\'](?:tracking-id|trackingNumber|trackingnumber)["\']\s*:\s*["\']?(\d{8,12})["\']?(?!\d)/i',
    );
    if ( ! $abroad_only ) {
        foreach ( $patterns as $pattern ) {
            if ( ! preg_match_all( $pattern, $decoded, $matches ) ) {
                continue;
            }
            foreach ( array_reverse( $matches[1] ) as $candidate ) {
                $candidate = trim( (string) $candidate );
                if ( preg_match( '/^\d{8,12}$/', $candidate ) && wcfh_dhl_identifier_key( $candidate ) !== $tracking_key ) {
                    return $candidate;
                }
            }
        }
    }
    $label = '(?:shipment\s+tracking\s+abroad|sendungsverfolgung\s+(?:im\s+)?ausland|tracking\s+international)';
    $paired_patterns = array(
        '/["\'](?:label|text|name|title)["\']\s*:\s*["\']' . $label . '["\'](?:(?![{}]).){0,300}["\'](?:href|url|link)["\']\s*:\s*["\'](https?:\/\/[^"\']+)["\']/is',
        '/["\'](?:href|url|link)["\']\s*:\s*["\'](https?:\/\/[^"\']+)["\'](?:(?![{}]).){0,300}["\'](?:label|text|name|title)["\']\s*:\s*["\']' . $label . '["\']/is',
    );
    foreach ( $paired_patterns as $paired_pattern ) {
        if ( ! preg_match_all( $paired_pattern, $decoded, $paired_urls ) ) {
            continue;
        }
        foreach ( $paired_urls[1] as $paired_url ) {
            $paired_url = str_replace( array( '\\/', '\\u0026', '\\u003d' ), array( '/', '&', '=' ), $paired_url );
            $paired_host = strtolower( (string) wp_parse_url( $paired_url, PHP_URL_HOST ) );
            if ( ! preg_match( '/(?:^|\.)dhl\.(?:com|de|co\.uk)$/i', $paired_host ) ) {
                continue;
            }
            parse_str( (string) wp_parse_url( $paired_url, PHP_URL_QUERY ), $query );
            foreach ( array( 'tracking-id', 'trackingNumber', 'trackingnumber', 'waybill' ) as $key ) {
                $candidate = trim( (string) ( $query[ $key ] ?? '' ) );
                if (
                    preg_match( '/^\d{8,12}$/', $candidate )
                    && wcfh_dhl_identifier_key( $candidate ) !== $tracking_key
                ) {
                    return $candidate;
                }
            }
        }
    }
    return '';
}

function wcfh_dhl_public_tracking_urls( $tracking ) {
    $tracking = rawurlencode( preg_replace( '/[^A-Za-z0-9]/', '', (string) $tracking ) );
    return array(
        'https://www.dhl.com/gb-en/home/tracking.html?submit=1&locale=true&tracking-id=' . $tracking,
        'https://www.dhl.com/de-de/home/tracking.html?submit=1&locale=true&tracking-id=' . $tracking,
        'https://www.dhl.com/cis-en/home/tracking.html?submit=1&locale=true&tracking-id=' . $tracking,
        'https://www.dhl.de/en/privatkunden/pakete-empfangen/verfolgen.html?submit=1&lang=en&idc=' . $tracking,
    );
}

function wcfh_dhl_visible_tracking_html( $html ) {
    $html = (string) $html;
    if ( ! class_exists( 'DOMDocument' ) ) {
        return '';
    }
    $previous = libxml_use_internal_errors( true );
    $doc = new DOMDocument();
    $loaded = $doc->loadHTML( '<?xml encoding="utf-8" ?><div id="wcfh-dhl-root">' . $html . '</div>', LIBXML_NONET | LIBXML_NOWARNING );
    libxml_clear_errors();
    libxml_use_internal_errors( $previous );
    if ( ! $loaded ) {
        return '';
    }
    $xpath = new DOMXPath( $doc );
    foreach ( $xpath->query( '//script|//style|//template' ) as $node ) {
        if ( $node->parentNode ) {
            $node->parentNode->removeChild( $node );
        }
    }
    foreach ( $xpath->query( '//*' ) as $node ) {
        if (
            ! $node->hasAttribute( 'hidden' )
            && 'true' !== strtolower( trim( (string) $node->getAttribute( 'aria-hidden' ) ) )
        ) {
            $style = strtolower( preg_replace( '/\s+/', '', (string) $node->getAttribute( 'style' ) ) );
            if ( false === strpos( $style, 'display:none' ) && false === strpos( $style, 'visibility:hidden' ) ) {
                continue;
            }
        }
        if ( $node->parentNode ) {
            $node->parentNode->removeChild( $node );
        }
    }
    $root = $doc->getElementById( 'wcfh-dhl-root' );
    return $root ? $doc->saveHTML( $root ) : '';
}

function wcfh_dhl_visible_page_links( $html, $base_url = '' ) {
    if ( ! class_exists( 'DOMDocument' ) || '' === $html ) {
        return array();
    }
    $previous = libxml_use_internal_errors( true );
    $doc = new DOMDocument();
    $loaded = $doc->loadHTML( '<?xml encoding="utf-8" ?><div id="wcfh-dhl-visible">' . $html . '</div>', LIBXML_NONET | LIBXML_NOWARNING );
    libxml_clear_errors();
    libxml_use_internal_errors( $previous );
    if ( ! $loaded ) {
        return array();
    }
    $links = array();
    foreach ( $doc->getElementsByTagName( 'a' ) as $anchor ) {
        if ( ! $anchor->hasAttribute( 'href' ) ) {
            continue;
        }
        $href = trim( (string) $anchor->getAttribute( 'href' ) );
        if ( preg_match( '#^//#', $href ) ) {
            $href = 'https:' . $href;
        } elseif ( '' !== $base_url && ! preg_match( '#^https?://#i', $href ) ) {
            $href = wcfh_dhl_absolute_tracking_url( $href, $base_url );
        }
        $host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
        if ( ! preg_match( '/(?:^|\.)dhl\.(?:com|de|co\.uk)$/i', $host ) ) {
            continue;
        }
        $links[] = array(
            'url'  => $href,
            'text' => trim( preg_replace( '/\s+/', ' ', $anchor->textContent ) ),
        );
    }
    return $links;
}

function wcfh_dhl_waybill_from_page_url( $tracking, $first_url, &$retryable = false, &$attempt = array() ) {
    $retryable = false;
    $tracking_key = wcfh_dhl_identifier_key( $tracking );
    $attempt = array(
        'url'             => $first_url,
        'http_code'       => 0,
        'http_error'      => '',
        'effective_url'   => $first_url,
        'track_form_seen' => false,
        'abroad_seen'     => false,
        'waybill'         => '',
        'followup_url'    => '',
        'followup_code'   => 0,
        'followup_error'  => '',
        'followup_effective_url' => '',
        'submitted_piece_confirmed' => false,
        'diagnosis' => '',
        'response' => array(),
    );
    $first_effective_url = $first_url;
    $first_page = wcfh_dhl_fetch_tracking_page(
        $first_url,
        $first_effective_url,
        $retryable,
        $attempt['http_code'],
        $attempt['http_error'],
        1,
        6,
        $attempt['response']
    );
    $attempt['effective_url'] = $first_effective_url;
    if ( '' === $first_page ) {
        $attempt['diagnosis'] = 'public page request failed or returned no HTML';
        return '';
    }
    $visible_page = wcfh_dhl_visible_tracking_html( $first_page );
    if ( preg_match_all( '/<form\b[^>]*>(.*?)<\/form>/is', $visible_page, $forms ) ) {
        foreach ( $forms[1] as $form_html ) {
            $tracking_input_seen = (bool) preg_match( '/<input\b[^>]*(?:name|id|data-[\w-]+)=["\'][^"\']*(?:tracking-id|trackingnumber|tracking[\s_-]*id)[^"\']*["\'][^>]*>/i', $form_html );
            $track_control_seen  = (bool) preg_match( '/\b(?:Track|Nachverfolgen|Sendungsverfolgung)\b/i', wp_strip_all_tags( $form_html ) );
            if ( $tracking_input_seen && $track_control_seen ) {
                $attempt['track_form_seen'] = true;
                break;
            }
        }
    }
    $page_text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $visible_page ) ) ) );
    $exact_tracking = preg_replace( '/[^A-Za-z0-9]/', '', (string) $tracking );
    $attempt['submitted_piece_confirmed'] = (bool) preg_match(
        '/(?<![A-Za-z0-9])' . preg_quote( $exact_tracking, '/' ) . '(?![A-Za-z0-9])/',
        $page_text
    ) && ctype_digit( $exact_tracking ) && 20 === strlen( $exact_tracking );
    if (
        $attempt['submitted_piece_confirmed']
        && preg_match( '/waybill\s+number\s*:?\s*(\d{10})(?![A-Za-z0-9])/i', $page_text, $visible_waybill )
        && wcfh_dhl_identifier_key( $visible_waybill[1] ) !== $tracking_key
    ) {
        $attempt['waybill'] = $visible_waybill[1];
        return $visible_waybill[1];
    }
    if ( ! $attempt['submitted_piece_confirmed'] ) {
        if ( ! empty( $attempt['response']['script_sources'] ) ) {
            $attempt['diagnosis'] = 'JavaScript-rendered DHL page: the server received the shell, but shipment details are added only after browser JavaScript/Track interaction';
        } else {
            $attempt['diagnosis'] = 'Public page loaded, but neither the submitted piece nor the waybill is present in server HTML';
        }
        return '';
    }
    $target_url = '';
    $target_waybill = '';
    foreach ( wcfh_dhl_visible_page_links( $visible_page, $first_effective_url ) as $link ) {
        $candidate_url_number = '';
        parse_str( (string) wp_parse_url( $link['url'], PHP_URL_QUERY ), $link_query );
        foreach ( array( 'tracking-id', 'trackingNumber', 'trackingnumber', 'waybill' ) as $query_key ) {
            $query_value = trim( (string) ( $link_query[ $query_key ] ?? '' ) );
            if ( preg_match( '/^\d{10}$/', $query_value ) ) {
                $candidate_url_number = $query_value;
                break;
            }
        }
        if ( preg_match( '/shipment\s+tracking\s+abroad|sendungsverfolgung\s+(?:im\s+)?ausland|tracking\s+international/i', $link['text'] ) ) {
            $target_url = $link['url'];
            $target_waybill = $candidate_url_number;
            $attempt['abroad_seen'] = true;
            break;
        }
    }
    if ( preg_match( '/^\d{10}$/', $target_waybill ) && wcfh_dhl_identifier_key( $target_waybill ) !== $tracking_key ) {
        $attempt['waybill'] = $target_waybill;
        return $target_waybill;
    }
    if ( '' === $target_url ) {
        $attempt['diagnosis'] = 'Submitted result loaded and the Casa piece is visible, but no visible Shipment tracking abroad control/waybill is present in server HTML';
        return '';
    }
    $target_effective_url = $target_url;
    $target_code = 0;
    $target_error = '';
    $attempt['followup_url'] = $target_url;
    $followup_response = array();
    $final_page = wcfh_dhl_fetch_tracking_page( $target_url, $target_effective_url, $retryable, $target_code, $target_error, 1, 6, $followup_response );
    $attempt['followup_code'] = $target_code;
    $attempt['followup_error'] = $target_error;
    $attempt['followup_effective_url'] = $target_effective_url;
    $attempt['followup_response'] = $followup_response;
    if ( '' === $final_page ) {
        $attempt['diagnosis'] = $target_error
            ? 'Shipment tracking abroad follow-up failed: ' . $target_error
            : 'Shipment tracking abroad follow-up returned no HTML';
        return '';
    }
    parse_str( (string) wp_parse_url( $target_effective_url, PHP_URL_QUERY ), $query );
    foreach ( array( 'tracking-id', 'trackingNumber', 'trackingnumber', 'waybill' ) as $key ) {
        $candidate = trim( (string) ( $query[ $key ] ?? '' ) );
        if ( preg_match( '/^\d{10}$/', $candidate ) && wcfh_dhl_identifier_key( $candidate ) !== $tracking_key ) {
            $attempt['waybill'] = $candidate;
            return $candidate;
        }
    }
    $visible_final_page = wcfh_dhl_visible_tracking_html( $final_page );
    $page_text = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $visible_final_page ) ) ) );
    if ( preg_match( '/waybill\s+number\s*[:\-]?\s*(\d{10})(?![A-Za-z0-9])/i', $page_text, $match ) ) {
        $candidate = wcfh_dhl_identifier_key( $match[1] ) !== $tracking_key ? $match[1] : '';
        $attempt['waybill'] = $candidate;
        return $candidate;
    }
    $attempt['waybill'] = '';
    if ( ! empty( $followup_response['script_sources'] ) ) {
        $attempt['diagnosis'] = 'Shipment tracking abroad follow-up is JavaScript-rendered; the server received its shell but no visible waybill';
    } else {
        $attempt['diagnosis'] = 'Shipment tracking abroad follow-up loaded, but no exact 10-digit Waybill Number was visible';
    }
    return '';
}

function wcfh_dhl_waybill_from_tracking_url( $tracking, $email_html, &$retryable = false, &$attempts = null, $public_url_limit = 2 ) {
    $retryable = false;
    $attempts = is_array( $attempts ) ? $attempts : array();
    $tracking_key = wcfh_dhl_identifier_key( $tracking );
    $first_url    = '';
    $visible_email = wcfh_dhl_visible_tracking_html( $email_html );
    foreach ( wcfh_dhl_visible_page_links( $visible_email ) as $link ) {
        $haystack = wp_strip_all_tags( $link['url'] . ' ' . $link['text'] );
        if ( false !== stripos( $haystack, (string) $tracking ) || false !== stripos( $haystack, $tracking_key ) ) {
            $first_url = $link['url'];
            break;
        }
    }
    $urls = array_slice( wcfh_dhl_public_tracking_urls( $tracking ), 0, max( 1, min( 4, (int) $public_url_limit ) ) );
    if ( '' !== $first_url ) {
        array_unshift( $urls, $first_url );
    }
    foreach ( array_values( array_unique( $urls ) ) as $url ) {
        $attempt = array();
        $attempt_retryable = false;
        $waybill = wcfh_dhl_waybill_from_page_url( $tracking, $url, $attempt_retryable, $attempt );
        $attempts[] = $attempt;
        $retryable = $retryable || $attempt_retryable;
        if ( '' !== $waybill ) {
            return $waybill;
        }
    }
    return '';
}

function wcfh_dhl_extract_number( $text ) {
    $text = wp_strip_all_tags( $text );
    if ( preg_match( '/Trackingnummer[^\d]{0,20}(\d{12,20})/i', $text, $m ) || preg_match( '/\b(\d{20}|\d{12,14}|[A-Z]{2}\d{9}[A-Z]{2})\b/', $text, $m ) ) {
        return $m[1];
    }
    return '';
}

function wcfh_dhl_extract_po( $text ) {
    return preg_match( '/\bPO\s*[:#.\-]?\s*(\d{3,8})\b/i', wp_strip_all_tags( $text ), $m ) ? $m[1] : '';
}

function wcfh_dhl_normalize_po_value( $value ) {
    $value = trim( (string) $value );
    return preg_match( '/^\d{3,8}$/', $value ) ? $value : wcfh_dhl_extract_po( $value );
}

function wcfh_dhl_delivery_email_order_ts( $value ) {
    $timestamp = absint( $value );
    return $timestamp && $timestamp < 1000000000000 ? $timestamp * 1000 : $timestamp;
}

function wcfh_dhl_merge_delivery_state( &$target, $source ) {
    $target_ts = wcfh_dhl_delivery_email_order_ts( $target['delivery_email_ts'] ?? 0 );
    $source_ts = wcfh_dhl_delivery_email_order_ts( $source['delivery_email_ts'] ?? 0 );
    $source_date = trim( (string) ( $source['delivery_date'] ?? '' ) );
    $target_date = trim( (string) ( $target['delivery_date'] ?? '' ) );
    $source_delivered = ! empty( $source['delivered'] );
    if ( '' === $source_date ) {
        return false;
    }
    if ( ! $source_ts ) {
        if ( $target_ts || '' !== $target_date || ! empty( $target['delivered'] ) || $source_delivered ) {
            return false;
        }
    } elseif ( $source_ts <= $target_ts ) {
        return false;
    }
    $target['delivery_date'] = $source_date;
    if ( array_key_exists( 'delivered', $source ) ) {
        $target['delivered'] = (bool) $source['delivered'];
    }
    if ( array_key_exists( 'status', $source ) ) {
        $target['status'] = (string) $source['status'];
    }
    if ( array_key_exists( 'estimated', $source ) ) {
        $target['estimated'] = (string) $source['estimated'];
    } else {
        $target['estimated'] = $source_date;
    }
    if ( ! array_key_exists( 'status', $source ) ) {
        $target['status'] = ! empty( $target['delivered'] ) ? 'Delivered' : 'Delivery expected';
    }
    if ( $source_ts ) {
        $target['delivery_email_ts'] = $source_ts;
    }
    return true;
}

function wcfh_dhl_merge_split_delivery_details( $target, $source, $tracking, $waybill, $row = array() ) {
    if ( ! $target || is_a( $target, 'WC_Order_Refund' ) ) {
        return false;
    }
    $tracking = trim( (string) $tracking );
    $waybill  = trim( (string) $waybill );
    $delivery_date = trim( (string) ( $row['delivery_date'] ?? ( $source ? $source->get_meta( '_wcfh_dhl_delivery_date' ) : '' ) ) );
    $delivered = ! empty( $row['delivered'] ) || ( $source && (bool) $source->get_meta( '_wcfh_dhl_delivered' ) );
    $details = array_filter( array(
        '' !== $tracking ? 'Tracking ' . $tracking : '',
        '' !== $waybill ? 'Waybill ' . $waybill : '',
        ! $delivered
        && '' !== trim( (string) ( $row['status'] ?? '' ) )
        && 0 !== stripos( trim( (string) $row['status'] ), 'Error:' )
            ? 'Status ' . trim( (string) $row['status'] )
            : '',
        '' !== $delivery_date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $delivery_date )
            ? ( $delivered ? 'Delivered ' : 'Delivery ' ) . wp_date( 'd M Y', strtotime( $delivery_date . ' 12:00:00' ) )
            : ( $delivered ? 'Delivered' : '' ),
    ) );
    $summary = 'Split delivery: ' . implode( ' / ', $details );
    $source_note = wcfh_format_hub_note(
        $source && '' !== trim( (string) $source->get_meta( '_wcfh_hub_internal_note' ) )
            ? $source->get_meta( '_wcfh_hub_internal_note' )
            : ( $row['hub_note'] ?? '' )
    );
    if ( '' !== $source_note ) {
        $summary .= ' — ' . $source_note;
    }

    $existing_note = wcfh_format_hub_note( $target->get_meta( '_wcfh_hub_internal_note' ) );
    $changed = false;
    if ( '' === $existing_note || false === strpos( $existing_note, $summary ) ) {
        $target->update_meta_data(
            '_wcfh_hub_internal_note',
            '' === $existing_note ? $summary : $existing_note . ' | ' . $summary
        );
        $target->add_order_note( $summary );
        $changed = true;
    }
    $split_deliveries = (array) $target->get_meta( '_wcfh_dhl_split_deliveries' );
    $tracking_key = wcfh_dhl_identifier_key( $tracking );
    $stored_delivery = array(
        'tracking'      => $tracking,
        'waybill'       => $waybill,
        'delivery_date' => $delivery_date,
        'delivered'     => $delivered,
        'status'        => trim( (string) ( $row['status'] ?? '' ) ),
        'summary'       => $summary,
        'source_order_id' => $source && ! $source->get_meta( '_wcfh_virtual_noorder' )
            ? (int) $source->get_id()
            : 0,
        'noorder_reference' => (string) (
            $row['noorder_reference']
            ?? ( $source ? $source->get_meta( '_wcfh_temporary_order_reference' ) : '' )
        ),
        'target_order_number' => (string) $target->get_order_number(),
        'target_order_status' => (string) $target->get_status(),
        'merged_by' => (string) wp_get_current_user()->display_name,
    );
    foreach ( $split_deliveries as $stored_key => $stored ) {
        if ( wcfh_dhl_identifier_key( $stored['tracking'] ?? $stored_key ) === $tracking_key ) {
            unset( $split_deliveries[ $stored_key ] );
        }
    }
    $split_deliveries[ $tracking_key ] = $stored_delivery;
    $target->update_meta_data( '_wcfh_dhl_split_deliveries', array_values( $split_deliveries ) );
    $changed = true;
    if ( $changed ) {
        $target->save();
    }
    return $summary;
}

function wcfh_dhl_split_deliveries_for_order( $order ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return array();
    }
    $primary_key = wcfh_dhl_identifier_key( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
    $deliveries = array();
    foreach ( (array) $order->get_meta( '_wcfh_dhl_split_deliveries' ) as $delivery ) {
        $tracking = trim( (string) ( $delivery['tracking'] ?? '' ) );
        $key = wcfh_dhl_identifier_key( $tracking );
        if ( '' !== $key && $key !== $primary_key ) {
            $deliveries[ $key ] = $delivery;
        }
    }
    foreach ( (array) get_option( 'wcfh_dhl_tracked', array() ) as $number => $row ) {
        if ( absint( $row['linked_order_id'] ?? 0 ) !== (int) $order->get_id() ) {
            continue;
        }
        $key = wcfh_dhl_identifier_key( (string) $number );
        $live_keys = array_values( array_unique( array_filter( array_map(
            'wcfh_dhl_identifier_key',
            array_merge(
                array( (string) $number, (string) ( $row['waybill'] ?? '' ) ),
                (array) ( $row['aliases'] ?? array() )
            )
        ) ) ) );
        if ( '' === $key ) {
            continue;
        }
        $delivery = array();
        foreach ( $deliveries as $delivery_key => $stored_delivery ) {
            $stored = (array) $stored_delivery;
            $stored_keys = array_values( array_filter( array_map(
                'wcfh_dhl_identifier_key',
                array( (string) ( $stored['tracking'] ?? '' ), (string) ( $stored['waybill'] ?? '' ) )
            ) ) );
            if ( array_intersect( $live_keys, $stored_keys ) ) {
                $delivery = array_merge( $delivery, $stored );
                unset( $deliveries[ $delivery_key ] );
            }
        }
        if ( in_array( $primary_key, $live_keys, true ) ) {
            continue;
        }
        $live_delivery = array(
            'tracking'       => (string) $number,
            'waybill'        => (string) ( $row['waybill'] ?? '' ),
            'delivery_date'  => (string) ( $row['delivery_date'] ?? '' ),
            'delivered'      => ! empty( $row['delivered'] ),
            'status'         => (string) ( $row['status'] ?? '' ),
        );
        foreach ( $live_delivery as $field => $value ) {
            if ( '' !== (string) $value || ! array_key_exists( $field, $delivery ) ) {
                $delivery[ $field ] = $value;
            }
        }
        $deliveries[ $key ] = $delivery;
    }
    return array_values( $deliveries );
}

function wcfh_dhl_unmerge_split_delivery( $order, $tracking ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return new WP_Error( 'wcfh_dhl_unmerge_missing_order', 'WooCommerce order not found.' );
    }
    $tracking_key = wcfh_dhl_identifier_key( $tracking );
    if ( '' === $tracking_key ) {
        return new WP_Error( 'wcfh_dhl_unmerge_tracking', 'Choose a valid split DHL tracking number.' );
    }
    $stored_deliveries = (array) $order->get_meta( '_wcfh_dhl_split_deliveries' );
    $split_delivery = array();
    foreach ( $stored_deliveries as $stored_key => $stored ) {
        if (
            $tracking_key !== wcfh_dhl_identifier_key( $stored['tracking'] ?? $stored_key )
            && $tracking_key !== wcfh_dhl_identifier_key( $stored['waybill'] ?? '' )
        ) {
            continue;
        }
        $split_delivery = (array) $stored;
        break;
    }

    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $split_keys = array_values( array_filter( array_map( 'wcfh_dhl_identifier_key', array(
        $tracking,
        (string) ( $split_delivery['waybill'] ?? '' ),
    ) ) ) );
    $affected = array();
    foreach ( $tracked as $number => $row ) {
        if (
            absint( $row['linked_order_id'] ?? 0 ) !== (int) $order->get_id()
            || empty( $row['split_delivery'] )
        ) {
            continue;
        }
        $row_keys = array_values( array_filter( array_map( 'wcfh_dhl_identifier_key', array_merge(
            array( (string) $number, (string) ( $row['waybill'] ?? '' ) ),
            (array) ( $row['aliases'] ?? array() )
        ) ) ) );
        if ( array_intersect( $split_keys, $row_keys ) ) {
            $affected[ (string) $number ] = $row;
        }
    }
    if ( empty( $affected ) ) {
        return new WP_Error(
            'wcfh_dhl_unmerge_not_found',
            'The split tracking row is no longer linked to this WooCommerce order. Reload the Hub.'
        );
    }

    $source_order_id = absint( $split_delivery['source_order_id'] ?? 0 );
    $source_order = $source_order_id ? wc_get_order( $source_order_id ) : null;
    if ( ! $source_order ) {
        $legacy_sources = (array) wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_keys( wc_get_order_statuses() ),
            'limit'      => 100,
            'meta_key'   => '_wcfh_dhl_reassigned_to',
            'meta_value' => (int) $order->get_id(),
        ) );
        foreach ( $legacy_sources as $legacy_source ) {
            if (
                is_a( $legacy_source, 'WC_Order_Refund' )
                || ! $legacy_source->get_meta( '_wcfh_temporary_casa_shipment' )
            ) {
                continue;
            }
            $legacy_note = trim( (string) $legacy_source->get_meta( '_wcfh_dhl_reassignment_note' ) );
            if (
                false !== stripos( $legacy_note, (string) $tracking )
                || in_array( $tracking_key, array_map( 'wcfh_dhl_identifier_key', array(
                    (string) $legacy_source->get_meta( '_wcfh_dhl_tracking' ),
                    (string) $legacy_source->get_meta( '_wcfh_dhl_waybill' ),
                ) ), true )
            ) {
                $source_order = $legacy_source;
                break;
            }
        }
    }
    $reference = trim( (string) ( $split_delivery['noorder_reference'] ?? '' ) );
    if ( ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
        foreach ( $affected as $row ) {
            $candidate = trim( (string) ( $row['noorder_reference'] ?? '' ) );
            if ( preg_match( '/^NOORDER\d+$/', $candidate ) ) {
                $reference = $candidate;
                break;
            }
        }
    }
    if (
        $source_order
        && ! preg_match( '/^NOORDER\d+$/', $reference )
    ) {
        $reference = trim( (string) $source_order->get_meta( '_wcfh_temporary_order_reference' ) );
    }
    if ( ! $source_order && ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
        $reference = wcfh_dhl_next_temporary_order_number();
    }
    if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
        foreach ( $tracked as $number => $row ) {
            if (
                absint( $row['linked_order_id'] ?? 0 ) === (int) $order->get_id()
                && ! empty( $row['split_delivery'] )
                && (
                    (string) ( $row['noorder_reference'] ?? '' ) === $reference
                    || (string) ( $row['split_noorder_reference'] ?? '' ) === $reference
                )
            ) {
                $affected[ (string) $number ] = $row;
            }
        }
    }
    if ( $source_order ) {
        foreach ( $tracked as $number => $row ) {
            if (
                absint( $row['linked_order_id'] ?? 0 ) === (int) $order->get_id()
                && ! empty( $row['split_delivery'] )
                && absint( $row['split_source_order_id'] ?? 0 ) === (int) $source_order->get_id()
            ) {
                $affected[ (string) $number ] = $row;
            }
        }
    }
    $affected_keys = array();
    foreach ( $affected as $affected_number => $affected_row ) {
        $affected_keys = array_merge(
            $affected_keys,
            array_map( 'wcfh_dhl_identifier_key', array_merge(
                array( (string) $affected_number, (string) ( $affected_row['waybill'] ?? '' ) ),
                (array) ( $affected_row['aliases'] ?? array() )
            ) )
        );
    }
    $affected_keys = array_values( array_unique( array_filter( $affected_keys ) ) );
    $removed_summaries = array();
    foreach ( $stored_deliveries as $stored_key => $stored ) {
        $stored_keys = array_values( array_filter( array_map( 'wcfh_dhl_identifier_key', array(
            (string) ( $stored['tracking'] ?? $stored_key ),
            (string) ( $stored['waybill'] ?? '' ),
        ) ) ) );
        $same_reference = preg_match( '/^NOORDER\d+$/', $reference )
            && (string) ( $stored['noorder_reference'] ?? '' ) === $reference;
        if ( $same_reference || array_intersect( $affected_keys, $stored_keys ) ) {
            $removed_summaries[] = trim( (string) ( $stored['summary'] ?? '' ) );
            unset( $stored_deliveries[ $stored_key ] );
        }
    }

    foreach ( $affected as $number => $row ) {
        unset(
            $row['linked_order_id'],
            $row['linked'],
            $row['split_delivery'],
            $row['split_source_order_id'],
            $row['split_noorder_reference']
        );
        if ( $source_order ) {
            $row['temporary_order_id'] = (int) $source_order->get_id();
            if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
                $row['noorder_reference'] = $reference;
            }
        } else {
            $row['noorder_reference'] = $reference;
            unset( $row['temporary_order_id'] );
        }
        $tracked[ $number ] = $row;
    }
    update_option( 'wcfh_dhl_tracked', $tracked, false );

    $order->update_meta_data( '_wcfh_dhl_split_deliveries', array_values( $stored_deliveries ) );
    $removed_summaries = array_values( array_unique( array_filter( $removed_summaries ) ) );
    if ( ! empty( $removed_summaries ) ) {
        $existing_note = wcfh_format_hub_note( $order->get_meta( '_wcfh_hub_internal_note' ) );
        $note_parts = array_values( array_filter( explode( ' | ', $existing_note ), function ( $part ) use ( $removed_summaries ) {
            return ! in_array( trim( $part ), $removed_summaries, true );
        } ) );
        $order->update_meta_data( '_wcfh_hub_internal_note', implode( ' | ', $note_parts ) );
    }
    $order->add_order_note( sprintf(
        'Split DHL delivery %s unmerged from this order by %s. It has been restored to %s for reassignment.',
        $tracking,
        wp_get_current_user()->display_name,
        $source_order ? 'the original temporary order' : $reference
    ) );
    $order->save();

    if ( $source_order && ! is_a( $source_order, 'WC_Order_Refund' ) ) {
        $restored_row = (array) reset( $affected );
        $restored_aliases = array();
        foreach ( $affected as $affected_number => $affected_row ) {
            $restored_aliases = array_merge(
                $restored_aliases,
                array( (string) $affected_number, (string) ( $affected_row['waybill'] ?? '' ) ),
                (array) ( $affected_row['aliases'] ?? array() )
            );
        }
        $restored_aliases = array_values( array_unique( array_filter( $restored_aliases ) ) );
        $source_order->update_meta_data( '_wcfh_dhl_tracking', (string) $tracking );
        $source_order->update_meta_data( '_wcfh_temporary_dhl_tracking', (string) $tracking );
        $source_order->update_meta_data( '_wcfh_dhl_waybill', (string) ( $restored_row['waybill'] ?? '' ) );
        $source_order->update_meta_data( '_wcfh_dhl_aliases', $restored_aliases );
        $source_order->delete_meta_data( '_wcfh_dhl_reassigned_to' );
        $source_order->delete_meta_data( '_wcfh_dhl_reassignment_note' );
        unset( $restored_row['split_delivery'], $restored_row['linked_order_id'] );
        wcfh_dhl_apply_tracked_metadata_to_order( $source_order, $tracking, $restored_row );
        if ( 'cancelled' === $source_order->get_status() ) {
            $source_order->update_status( 'processing', 'Split DHL delivery unmerged and restored for reassignment.' );
        }
        $source_order->save();
    }

    return array(
        'tracking' => (string) $tracking,
        'reference' => $source_order ? (string) $source_order->get_order_number() : $reference,
    );
}

function wcfh_dhl_link_split_delivery_rows( &$tracked, $source, $tracking, $waybill, $target ) {
    $source_id = $source ? (int) $source->get_id() : 0;
    $resolved = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked );
    $resolved_number = (string) ( $resolved['number'] ?? '' );
    if ( '' === $resolved_number ) {
        return new WP_Error(
            'wcfh_dhl_split_delivery_unresolved',
            'The submitted tracking number was not found in the NOORDER shipment. Reload the Hub and try again.'
        );
    }
    if ( wcfh_dhl_identifier_key( $tracking ) !== wcfh_dhl_identifier_key( $resolved_number ) ) {
        return new WP_Error(
            'wcfh_dhl_split_delivery_stale_tracking',
            'The submitted tracking number is an old alias. Reload the Hub and select the current shipment.'
        );
    }
    $reference = trim( (string) (
        $source
            ? $source->get_meta( '_wcfh_temporary_order_reference' )
            : ( $resolved['row']['noorder_reference'] ?? '' )
    ) );
    $shipment_keys = array_values( array_filter( array_map( 'wcfh_dhl_identifier_key', array( $tracking, $waybill ) ) ) );
    $waybill_key = wcfh_dhl_identifier_key( $waybill );
    $waybill_belongs_to_source = $source
        && '' !== $waybill_key
        && wcfh_dhl_identifier_key( $source->get_meta( '_wcfh_dhl_waybill' ) ) === $waybill_key;
    $affected_numbers = array();
    foreach ( $tracked as $number => $row ) {
        $row_keys = array_values( array_filter( array_map( 'wcfh_dhl_identifier_key', array_merge(
            array( (string) $number, (string) ( $row['waybill'] ?? '' ) ),
            (array) ( $row['aliases'] ?? array() )
        ) ) ) );
        $verified_owners = wcfh_dhl_active_tracked_row_owners( $row, (string) $number );
        $verified_owner_ids = array_map( function ( $owner ) {
            return (int) $owner->get_id();
        }, $verified_owners );
        wcfh_dhl_clear_stale_tracked_row_owners( $tracked[ $number ], $verified_owners );
        $matches_shipment = ! empty( array_intersect( $row_keys, $shipment_keys ) );
        $matches_source = (string) $number === $resolved_number
            || ( '' !== $reference && (string) ( $row['noorder_reference'] ?? '' ) === $reference )
            || in_array( $source_id, $verified_owner_ids, true );
        if ( $matches_source && '' !== $waybill_key && in_array( $waybill_key, $row_keys, true ) ) {
            $waybill_belongs_to_source = true;
        }
        if (
            ! $matches_source
            && ! $matches_shipment
        ) {
            continue;
        }
        foreach ( $verified_owners as $resolved_owner ) {
            if ( ! in_array( $resolved_owner->get_id(), array_filter( array( (int) $source_id, (int) $target->get_id() ) ), true ) ) {
                return new WP_Error(
                    'wcfh_dhl_split_delivery_owner',
                    sprintf(
                        'Tracking row %s is already assigned to WooCommerce order #%s. Resolve that assignment before merging the split delivery.',
                        $number,
                        $resolved_owner->get_order_number()
                    )
                );
            }
        }
        if ( $matches_source ) {
            $affected_numbers[] = (string) $number;
        }
    }
    if (
        '' !== $waybill_key
        && ! $waybill_belongs_to_source
    ) {
        return new WP_Error(
            'wcfh_dhl_split_delivery_waybill',
            'The submitted Waybill number was not found in the NOORDER shipment. Reload the Hub and try again.'
        );
    }
    $resolved_row = (array) ( $tracked[ $resolved_number ] ?? $resolved['row'] ?? array() );
    $resolved_owners = wcfh_dhl_active_tracked_row_owners( $resolved_row, $resolved_number );
    $resolved_owner_ids = array_map( function ( $owner ) {
        return (int) $owner->get_id();
    }, $resolved_owners );
    $resolved_belongs_to_source = (string) ( $resolved_row['noorder_reference'] ?? '' ) === $reference
        || in_array( $source_id, $resolved_owner_ids, true )
        || ( '' === $reference && empty( $resolved_owner_ids ) );
    if ( ! $resolved_belongs_to_source ) {
        return new WP_Error(
            'wcfh_dhl_split_delivery_source',
            'The submitted tracking number belongs to a different shipment. Reload the Hub and try again.'
        );
    }
    foreach ( $affected_numbers as $number ) {
        $row = &$tracked[ $number ];
        unset( $row['temporary_order_id'] );
        $row['linked_order_id'] = (int) $target->get_id();
        if ( $source_id ) {
            $row['split_source_order_id'] = $source_id;
        } elseif ( '' !== $reference ) {
            $row['split_noorder_reference'] = $reference;
        }
        $row['linked'] = true;
        $row['split_delivery'] = true;
        unset( $row );
    }
    if ( $affected_numbers ) {
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    return (bool) $affected_numbers;
}

// Orders whose stored PO (e.g. "Casafan PO 2955") contains this exact number.
function wcfh_dhl_find_orders_by_po( $po ) {
    if ( '' === $po || ! function_exists( 'wc_get_orders' ) ) {
        return array();
    }
    $orders = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array_keys( wc_get_order_statuses() ),
        'limit'      => 50,
        'meta_query' => array( array( 'key' => '_casafan_po_number', 'value' => $po, 'compare' => 'LIKE' ) ),
    ) );
    return array_values( array_filter( $orders, function ( $order ) use ( $po ) {
        return ! is_a( $order, 'WC_Order_Refund' )
            && ! $order->get_meta( '_wcfh_temporary_casa_shipment' )
            && preg_match( '/(?<!\d)' . preg_quote( $po, '/' ) . '(?!\d)/', (string) $order->get_meta( '_casafan_po_number' ) );
    } ) );
}

function wcfh_dhl_find_orders_by_invoice( $invoice ) {
    $invoice = trim( (string) $invoice );
    if ( '' === $invoice ) {
        return array();
    }
    $invoice_orders = array();
    if ( function_exists( 'wcfh_normalize_invoice_key' ) && function_exists( 'wcfh_build_xero_invoice_map' ) ) {
        $invoice_map = wcfh_build_xero_invoice_map();
        $invoice_key = wcfh_normalize_invoice_key( $invoice );
        $invoice_orders = array_merge( $invoice_orders, (array) ( $invoice_map[ $invoice_key ] ?? array() ) );
    }
    if ( function_exists( 'wc_get_orders' ) ) {
        $casa_invoice_orders = wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_keys( wc_get_order_statuses() ),
            'limit'      => 50,
            'meta_query' => array(
                array(
                    'key'     => '_wcfh_casa_invoice',
                    'value'   => $invoice,
                    'compare' => 'LIKE',
                ),
            ),
        ) );
        $invoice_orders = array_merge( $invoice_orders, array_values( array_filter(
            (array) $casa_invoice_orders,
            function ( $order ) use ( $invoice ) {
                return function_exists( 'wcfh_normalize_invoice_key' )
                    && wcfh_normalize_invoice_key( $order->get_meta( '_wcfh_casa_invoice' ) )
                        === wcfh_normalize_invoice_key( $invoice );
            }
        ) ) );
    }
    $invoice_orders = array_values( array_filter( array_reduce( $invoice_orders, function ( $unique, $order ) {
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            $unique[ $order->get_id() ] = $order;
        }
        return $unique;
    }, array() ) ) );
    return $invoice_orders;
}

function wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice = '' ) {
    $po_candidates = wcfh_dhl_find_orders_by_po( (string) $po );
    $invoice_candidates = wcfh_dhl_find_orders_by_invoice( $invoice );
    if ( ! empty( $po_candidates ) && ! empty( $invoice_candidates ) ) {
        $invoice_ids = array_fill_keys( array_map( function ( $order ) {
            return (int) $order->get_id();
        }, $invoice_candidates ), true );
        $intersection = array_values( array_filter( $po_candidates, function ( $order ) use ( $invoice_ids ) {
            return isset( $invoice_ids[ (int) $order->get_id() ] );
        } ) );
        if ( ! empty( $intersection ) ) {
            return $intersection;
        }
    }
    $candidates = array_merge( $po_candidates, $invoice_candidates );
    return array_values( array_reduce( $candidates, function ( $unique, $order ) {
        if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            $unique[ $order->get_id() ] = $order;
        }
        return $unique;
    }, array() ) );
}

function wcfh_dhl_find_orders_by_po_invoice( $po, $invoice = '' ) {
    $candidates = wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice );
    return 1 === count( $candidates ) ? $candidates : array();
}

// Puts the DHL number on the order(s) holding this Casa PO and moves them to "DHL shipped". Returns orders updated.
function wcfh_dhl_link_orders( $number, $po, $invoice = '', $matched_orders = null, $known_waybill = '', &$rejections = null ) {
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $resolved = wcfh_dhl_tracked_row_for_identifier( $number, $tracked );
    $aliases = (array) ( $resolved['row']['aliases'] ?? array() );
    if ( ! empty( $resolved['row']['split_delivery'] ) ) {
        return array();
    }
    $waybill = trim( (string) $known_waybill );
    if ( '' === $waybill ) {
        $waybill = trim( (string) ( $resolved['row']['waybill'] ?? '' ) );
    }
    if ( '' !== $waybill ) {
        $aliases = array_values( array_unique( array_merge( $aliases, array( $waybill ) ) ) );
    }
    $linked_order_ids = array();
    $matched_orders = null === $matched_orders
        ? wcfh_dhl_find_orders_by_po_invoice( $po, $invoice )
        : array_values( array_filter( (array) $matched_orders ) );
    foreach ( $matched_orders as $order ) {
        $stored_tracking   = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
        $existing_tracking = preg_match( '/^(?:\d{12,20}|[A-Z]{2}\d{9}[A-Z]{2})$/i', $stored_tracking )
            ? $stored_tracking
            : '';
        $existing_waybill  = trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) );
        $misclassified_waybill = preg_match( '/^\d{8,11}$/', $stored_tracking ) ? $stored_tracking : '';
        $tracked_alias_keys = array_map( 'wcfh_dhl_identifier_key', array_merge(
            (array) ( $resolved['row']['aliases'] ?? array() ),
            array_filter( array(
                (string) ( $resolved['number'] ?? '' ),
                (string) ( $resolved['row']['waybill'] ?? '' ),
                $waybill
            ) )
        ) );
        $existing_alias_keys = array_map( 'wcfh_dhl_identifier_key', array_merge(
            (array) $order->get_meta( '_wcfh_dhl_aliases' ),
            array_filter( array( $existing_tracking, $existing_waybill, $misclassified_waybill ) )
        ) );
        if ( '' === $existing_waybill && '' !== $misclassified_waybill ) {
            $existing_waybill = $misclassified_waybill;
        } elseif (
            '' !== $misclassified_waybill
            && ! in_array( wcfh_dhl_identifier_key( $misclassified_waybill ), array_map(
                'wcfh_dhl_identifier_key',
                wcfh_dhl_identifier_variants( $number )
            ), true )
            && ! in_array( wcfh_dhl_identifier_key( $misclassified_waybill ), $tracked_alias_keys, true )
            && ! in_array( wcfh_dhl_identifier_key( $misclassified_waybill ), $existing_alias_keys, true )
            && wcfh_dhl_identifier_key( $existing_waybill ) !== wcfh_dhl_identifier_key( $misclassified_waybill )
        ) {
            if ( is_array( $rejections ) ) {
                $rejections[] = sprintf(
                    'order #%s stores short tracking %s that conflicts with existing Waybill %s',
                    $order->get_order_number(),
                    $misclassified_waybill,
                    $existing_waybill
                );
            }
            continue;
        }
        if (
            '' !== $existing_tracking
            && wcfh_dhl_identifier_key( $existing_tracking ) !== wcfh_dhl_identifier_key( $number )
        ) {
            if (
                ! in_array( wcfh_dhl_identifier_key( $existing_tracking ), $tracked_alias_keys, true )
                && ! in_array( wcfh_dhl_identifier_key( $number ), $existing_alias_keys, true )
            ) {
                if ( is_array( $rejections ) ) {
                    $rejections[] = sprintf(
                        'order #%s has existing tracking %s, not %s',
                        $order->get_order_number(),
                        $existing_tracking,
                        $number
                    );
                }
                continue;
            }
        }
        if (
            '' !== $existing_waybill
            && '' !== $waybill
            && wcfh_dhl_identifier_key( $existing_waybill ) !== wcfh_dhl_identifier_key( $waybill )
        ) {
            $known_alias_keys = array_map( 'wcfh_dhl_identifier_key', array_merge(
                (array) $resolved['row']['aliases'] ?? array(),
                array_filter( array( (string) ( $resolved['row']['waybill'] ?? '' ) ) )
            ) );
            $existing_alias_keys = array_map( 'wcfh_dhl_identifier_key', array_merge(
                (array) $order->get_meta( '_wcfh_dhl_aliases' ),
                array_filter( array( $existing_waybill, $misclassified_waybill ) )
            ) );
            if (
                ! in_array( wcfh_dhl_identifier_key( $existing_waybill ), $known_alias_keys, true )
                && ! in_array( wcfh_dhl_identifier_key( $waybill ), $existing_alias_keys, true )
            ) {
                if ( is_array( $rejections ) ) {
                    $rejections[] = sprintf(
                        'order #%s has existing Waybill %s, not %s',
                        $order->get_order_number(),
                        $existing_waybill,
                        $waybill
                    );
                }
                continue;
            }
        }
        $order_aliases = array_values( array_unique( array_merge(
            (array) $order->get_meta( '_wcfh_dhl_aliases' ),
            $aliases,
            array_filter( array( $existing_waybill, $misclassified_waybill ) )
        ) ) );
        $order_waybill = '' !== $existing_waybill ? $existing_waybill : $waybill;
        if ( $stored_tracking !== $number ) {
            $order->update_meta_data( '_wcfh_dhl_tracking', $number );
            $order->add_order_note( '' !== $misclassified_waybill
                ? sprintf(
                    'DHL identifiers corrected automatically: tracking %s and Waybill %s for PO %s. %s',
                    $number,
                    $misclassified_waybill,
                    $po,
                    wcfh_dhl_track_url( $number )
                )
                : sprintf( 'Casa shipped via DHL for PO %s. Tracking number %s: %s', $po, $number, wcfh_dhl_track_url( $number ) )
            );
        }
        wcfh_dhl_store_order_aliases( $order, $number, $order_aliases, $order_waybill );
        wcfh_dhl_apply_tracked_metadata_to_order( $order, $number, (array) $resolved['row'], $po, $invoice );
        if ( '' === trim( (string) $order->get_meta( '_wcfh_dhl_ship_date' ) ) ) {
            $ship_date = wcfh_dhl_ship_date_for_number( $number );
            if ( '' !== $ship_date ) {
                $order->update_meta_data( '_wcfh_dhl_ship_date', $ship_date );
            }
        }
        wcfh_advance_fulfillment_status( $order, 'dhl_shipped' );
        $order->save();
        $linked_order_ids[] = $order->get_id();
    }
    return array_values( array_unique( $linked_order_ids ) );
}

function wcfh_dhl_apply_tracked_metadata_to_order( $order, $number, $row, $po = '', $invoice = '' ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) || ! empty( $row['split_delivery'] ) ) {
        return false;
    }
    $changed = false;
    $po_value = wcfh_format_casafan_po( (string) ( $row['po'] ?? $po ) ?: $po );
    if ( '' !== $po_value && '' === trim( (string) $order->get_meta( '_casafan_po_number' ) ) ) {
        $order->update_meta_data( '_casafan_po_number', $po_value );
        $changed = true;
    }
    $casa_invoice = trim( (string) ( $row['invoice'] ?? $invoice ) ?: $invoice );
    if ( '' !== $casa_invoice && '' === trim( (string) $order->get_meta( '_wcfh_casa_invoice' ) ) ) {
        $order->update_meta_data( '_wcfh_casa_invoice', $casa_invoice );
        $changed = true;
    }
    $xero_invoice = trim( (string) ( $row['xero_invoice'] ?? '' ) );
    if ( '' === $xero_invoice && function_exists( 'wcfh_get_order_invoice_number' ) ) {
        $xero_invoice = trim( (string) wcfh_get_order_invoice_number( $order ) );
    }
    if ( '' !== $xero_invoice && '' === trim( (string) $order->get_meta( '_xero_invoice_number' ) ) ) {
        $order->update_meta_data( '_xero_invoice_number', $xero_invoice );
        $changed = true;
    }
    foreach ( array(
        '_wcfh_dhl_ship_date' => 'ship_date',
    ) as $meta_key => $row_key ) {
        $value = trim( (string) ( $row[ $row_key ] ?? '' ) );
        if ( '' !== $value && '' === trim( (string) $order->get_meta( $meta_key ) ) ) {
            $order->update_meta_data( $meta_key, $value );
            $changed = true;
        }
    }
    $delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $row['delivery_email_ts'] ?? 0 );
    $order_delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $order->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
    $delivery_date = trim( (string) ( $row['delivery_date'] ?? '' ) );
    $delivery_tuple_won = '' !== $delivery_date
        && (
            $delivery_email_ts > $order_delivery_email_ts
            || (
                ! $delivery_email_ts
                && ! $order_delivery_email_ts
                && '' === trim( (string) $order->get_meta( '_wcfh_dhl_delivery_date' ) )
                && ! $order->get_meta( '_wcfh_dhl_delivered' )
                && empty( $row['delivered'] )
            )
        );
    if ( $delivery_tuple_won ) {
        $order->update_meta_data( '_wcfh_dhl_delivery_date', $delivery_date );
        $changed = true;
        if ( ! empty( $row['delivered'] ) ) {
            $order->update_meta_data( '_wcfh_dhl_delivered', '1' );
            $changed = true;
        } else {
            $order->delete_meta_data( '_wcfh_dhl_delivered' );
            if ( 'dhl_delivered' === (string) $order->get_meta( '_wcfh_fulfillment_status' ) ) {
                $order->update_meta_data( '_wcfh_fulfillment_status', 'dhl_shipped' );
            }
            $changed = true;
        }
        if ( $delivery_email_ts ) {
            $order->update_meta_data( '_wcfh_dhl_delivery_email_ts', $delivery_email_ts );
            $changed = true;
        }
    }
    if (
        $delivery_tuple_won
        && ! empty( $row['delivered'] )
        && function_exists( 'wcfh_advance_fulfillment_status' )
        && ! in_array( wcfh_get_order_base_fulfillment_status( $order ), array( 'despatch', 'collected', 'completed' ), true )
    ) {
        wcfh_advance_fulfillment_status( $order, 'dhl_delivered' );
        $changed = true;
    }
    if ( $changed ) {
        $order->save();
    }
    return $changed;
}

function wcfh_dhl_hydrate_tracked_row_from_order( $row, $order ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return (array) $row;
    }
    $row = (array) $row;
    foreach ( array(
        'po'            => '_casafan_po_number',
        'invoice'       => '_wcfh_casa_invoice',
        'xero_invoice'  => '_xero_invoice_number',
        'ship_date'     => '_wcfh_dhl_ship_date',
        'delivery_date' => '_wcfh_dhl_delivery_date',
        'delivery_email_ts' => '_wcfh_dhl_delivery_email_ts',
    ) as $row_key => $meta_key ) {
        if ( ! empty( $row[ $row_key ] ) ) {
            continue;
        }
        $value = 'xero_invoice' === $row_key && function_exists( 'wcfh_get_order_invoice_number' )
            ? trim( (string) wcfh_get_order_invoice_number( $order ) )
            : trim( (string) $order->get_meta( $meta_key ) );
        if ( '' !== $value ) {
            $row[ $row_key ] = $value;
        }
    }
    $row_delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $row['delivery_email_ts'] ?? 0 );
    $order_delivery_email_ts = wcfh_dhl_delivery_email_order_ts( $order->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
    if ( $order_delivery_email_ts > $row_delivery_email_ts ) {
        $row['delivery_email_ts'] = $order_delivery_email_ts;
        $row['delivery_date'] = (string) $order->get_meta( '_wcfh_dhl_delivery_date' );
        $row['delivered'] = (bool) $order->get_meta( '_wcfh_dhl_delivered' );
        $row['status'] = $row['delivered'] ? 'Delivered' : 'Delivery expected';
        $row['estimated'] = $row['delivery_date'];
    }
    if (
        ! $row_delivery_email_ts
        && ! $order_delivery_email_ts
        && empty( $row['delivered'] )
        && $order->get_meta( '_wcfh_dhl_delivered' )
    ) {
        $row['delivered'] = true;
    }
    return $row;
}

function wcfh_dhl_transfer_newer_delivery_state( $target, $source ) {
    if ( ! $target || ! $source ) {
        return false;
    }
    $target_ts = wcfh_dhl_delivery_email_order_ts( $target->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
    $source_ts = wcfh_dhl_delivery_email_order_ts( $source->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
    $target_date = trim( (string) $target->get_meta( '_wcfh_dhl_delivery_date' ) );
    $source_date = trim( (string) $source->get_meta( '_wcfh_dhl_delivery_date' ) );
    $source_delivered = (bool) $source->get_meta( '_wcfh_dhl_delivered' );
    if (
        '' === $source_date
        || ( $source_ts && $source_ts <= $target_ts )
        || ( ! $source_ts && ( $target_ts || '' !== $target_date || $target->get_meta( '_wcfh_dhl_delivered' ) || $source_delivered ) )
    ) {
        return false;
    }
    $target->update_meta_data( '_wcfh_dhl_delivery_date', $source_date );
    if ( $source_delivered ) {
        $target->update_meta_data( '_wcfh_dhl_delivered', '1' );
    } else {
        $target->delete_meta_data( '_wcfh_dhl_delivered' );
        if ( 'dhl_delivered' === (string) $target->get_meta( '_wcfh_fulfillment_status' ) ) {
            $target->update_meta_data( '_wcfh_fulfillment_status', 'dhl_shipped' );
        }
    }
    if ( $source_ts ) {
        $target->update_meta_data( '_wcfh_dhl_delivery_email_ts', $source_ts );
    }
    return true;
}

function wcfh_dhl_sync_tracked_order_metadata( $tracking, $row = null ) {
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $resolved = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked );
    $row = is_array( $row ) ? $row : (array) ( $resolved['row'] ?? array() );
    $number = (string) ( $resolved['number'] ?? $tracking );
    if ( '' === $number ) {
        return false;
    }
    $linked_id = absint( $row['linked_order_id'] ?? 0 );
    if ( ! $linked_id ) {
        return false;
    }
    $order = wc_get_order( $linked_id );
    return $order ? wcfh_dhl_apply_tracked_metadata_to_order( $order, $number, $row ) : false;
}

function wcfh_dhl_rematch_temporary_rows( &$tracked ) {
    $matched_count = 0;
    foreach ( $tracked as $number => &$row ) {
        $placeholder_id = absint( $row['temporary_order_id'] ?? 0 );
        $placeholder    = $placeholder_id ? wc_get_order( $placeholder_id ) : null;
        if (
            ! $placeholder
            || is_a( $placeholder, 'WC_Order_Refund' )
            || ! $placeholder->get_meta( '_wcfh_temporary_casa_shipment' )
            || in_array( $placeholder->get_status(), array( 'cancelled', 'trash' ), true )
        ) {
            continue;
        }
        $po = trim( (string) ( $row['po'] ?? '' ) );
        if ( '' === $po ) {
            $po = wcfh_dhl_normalize_po_value( $placeholder->get_meta( '_casafan_po_number' ) );
        }
        $invoice = trim( (string) $placeholder->get_meta( '_wcfh_casa_invoice' ) );
        if ( '' === $invoice ) {
            $invoice = trim( (string) ( $row['invoice'] ?? '' ) );
        }
        $matches = wcfh_dhl_find_orders_by_po_invoice( $po, $invoice );
        if ( '' === $po && '' === $invoice ) {
            continue;
        }
        if ( 1 !== count( $matches ) ) {
            continue;
        }
        $target = $matches[0];
        $source_tracking = trim( (string) $placeholder->get_meta( '_wcfh_dhl_tracking' ) );
        $tracking = '' !== $source_tracking ? $source_tracking : (string) $number;
        $waybill  = trim( (string) $placeholder->get_meta( '_wcfh_dhl_waybill' ) );
        if ( '' === $waybill ) {
            $waybill = trim( (string) ( $row['waybill'] ?? '' ) );
        }
        $link_rejections = array();
        if ( ! wcfh_dhl_link_orders( $tracking, $po, $invoice, $matches, $waybill, $link_rejections ) ) {
            if ( ! empty( $link_rejections ) ) {
                wcfh_dhl_log_history( 'DHL rematch rejected', implode( '; ', $link_rejections ) );
            }
            continue;
        }
        if ( '' !== $invoice && '' === trim( (string) $target->get_meta( '_wcfh_casa_invoice' ) ) ) {
            $target->update_meta_data( '_wcfh_casa_invoice', $invoice );
        }
        wcfh_dhl_transfer_newer_delivery_state( $target, $placeholder );
        foreach ( array(
            '_wcfh_dhl_ship_date',
            '_wcfh_dhl_manually_linked', '_wcfh_casa_invoice', '_casafan_po_number',
            '_xero_invoice_number'
        ) as $key ) {
            if ( '' === trim( (string) $target->get_meta( $key ) ) ) {
                $value = trim( (string) $placeholder->get_meta( $key ) );
                if ( '' !== $value ) {
                    $target->update_meta_data( $key, $value );
                }
            }
        }
        $target->add_order_note( sprintf(
            'DHL shipment %s matched from %s by Casafan PO %s%s. Tracking and Waybill %s were retained.',
            $tracking,
            wcfh_dhl_display_order_number( $placeholder ),
            $po,
            '' !== $invoice ? ' and invoice ' . $invoice : '',
            '' !== $waybill ? $waybill : 'information'
        ) );
        $target->save();
        $row['linked'] = true;
        $row['linked_order_id'] = $target->get_id();
        unset( $row['temporary_order_id'] );
        $placeholder->update_status( 'cancelled', 'Matching WooCommerce order found from Casafan PO and invoice.' );
        $matched_count++;
    }
    unset( $row );
    return $matched_count;
}

function wcfh_dhl_store_order_aliases( $order, $tracking, $aliases, $waybill = '' ) {
    $aliases = array_values( array_unique( array_filter( array_map( function ( $value ) {
        return preg_replace( '/[^A-Za-z0-9]/', '', (string) $value );
    }, (array) $aliases ), function ( $value ) use ( $tracking ) {
        return '' !== $value && $value !== $tracking;
    } ) ) );
    $aliases = array_values( array_filter( $aliases, function ( $alias ) use ( $tracking ) {
        return wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $tracking );
    } ) );
    $order->update_meta_data( '_wcfh_dhl_aliases', $aliases );
    if ( null === $waybill ) {
        $order->delete_meta_data( '_wcfh_dhl_waybill' );
        return;
    }
    if ( '' === trim( (string) $waybill ) ) {
        $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
        $waybill = (string) ( $tracked[ $tracking ]['waybill'] ?? '' );
        if ( '' === $waybill ) {
            $waybill = trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) );
        }
    }
    $explicit_waybill = preg_replace( '/[^A-Za-z0-9]/', '', (string) $waybill );
    if (
        '' !== $explicit_waybill
        && strlen( $explicit_waybill ) <= 12
        && in_array( $explicit_waybill, $aliases, true )
        && wcfh_dhl_identifier_key( $explicit_waybill ) !== wcfh_dhl_identifier_key( $tracking )
    ) {
        $order->update_meta_data( '_wcfh_dhl_waybill', $explicit_waybill );
    } else {
        $numeric_aliases = array_values( array_filter( $aliases, function ( $alias ) use ( $tracking ) {
            return ctype_digit( $alias ) && strlen( $alias ) <= 11 && wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $tracking );
        } ) );
        if ( 1 === count( array_unique( array_map( 'wcfh_dhl_identifier_key', $numeric_aliases ) ) ) ) {
            $order->update_meta_data( '_wcfh_dhl_waybill', $numeric_aliases[0] );
        } else {
            $order->delete_meta_data( '_wcfh_dhl_waybill' );
        }
    }
}

function wcfh_dhl_recover_existing_waybill( $tracking, $waybill ) {
    $tracking = preg_replace( '/[^A-Za-z0-9]/', '', (string) $tracking );
    $waybill  = trim( (string) $waybill );
    if ( '' === $tracking || ! preg_match( '/^\d{8,12}$/', $waybill ) ) {
        return false;
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $match   = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked );
    $number  = (string) ( $match['number'] ?? '' );
    $aliases = array_values( array_unique( array_merge(
        wcfh_dhl_identifier_variants( $tracking ),
        (array) ( $match['row']['aliases'] ?? array() ),
        array( $waybill )
    ) ) );
    if ( '' !== $number && isset( $tracked[ $number ] ) ) {
        $tracked[ $number ]['waybill'] = $waybill;
        $tracked[ $number ]['waybill_recheck'] = true;
        unset( $tracked[ $number ]['waybill_ambiguous'] );
        $tracked[ $number ]['aliases'] = array_values( array_filter( $aliases, function ( $alias ) use ( $number ) {
            return '' !== $alias && wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $number );
        } ) );
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    $updated = 0;
    $order_identifiers = array_values( array_unique( array_merge(
        array_filter( array( $number ) ),
        wcfh_dhl_identifier_variants( $tracking ),
        $aliases
    ) ) );
    foreach ( wcfh_dhl_find_orders_by_identifiers( $order_identifiers ) as $order ) {
        $order_tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
        $canonical      = '' !== $number ? $number : ( '' !== $order_tracking ? $order_tracking : $tracking );
        wcfh_dhl_store_order_aliases(
            $order,
            $canonical,
            array_merge( (array) $order->get_meta( '_wcfh_dhl_aliases' ), $aliases ),
            $waybill
        );
        $order->save();
        $updated++;
    }
    return '' !== $number || $updated > 0;
}

function wcfh_dhl_explicit_waybill_for_identifiers( $tracked, $identifiers ) {
    $waybills = array();
    $ambiguous = false;
    foreach ( (array) $identifiers as $identifier ) {
        if ( ! empty( $tracked[ $identifier ]['waybill'] ) ) {
            $waybills[] = (string) $tracked[ $identifier ]['waybill'];
        }
        if ( ! empty( $tracked[ $identifier ]['waybill_ambiguous'] ) ) {
            $ambiguous = true;
        }
    }
    $waybills = array_values( array_unique( array_filter( $waybills ) ) );
    return $ambiguous || count( $waybills ) > 1 ? null : ( 1 === count( $waybills ) ? $waybills[0] : '' );
}

function wcfh_dhl_ship_date_for_number( $number ) {
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $row     = (array) ( $tracked[ $number ] ?? array() );
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $row['ship_date'] ?? '' ) ) ) {
        return (string) $row['ship_date'];
    }
    return ! empty( $row['added'] ) ? wp_date( 'Y-m-d', (int) $row['added'] ) : '';
}

// Records the Casa proforma invoice number on the order(s) for this PO and moves them to "PI Order Confirmed".
function wcfh_dhl_link_proforma( $po, $proforma ) {
    $count = 0;
    foreach ( wcfh_dhl_find_orders_by_po( $po ) as $order ) {
        if ( (string) $order->get_meta( '_wcfh_casa_proforma' ) !== $proforma ) {
            $order->update_meta_data( '_wcfh_casa_proforma', $proforma );
            $order->add_order_note( sprintf( 'Casa confirmed PO %s with proforma invoice %s.', $po, $proforma ) );
        }
        wcfh_advance_fulfillment_status( $order, 'pi_confirmed' );
        $order->save();
        $count++;
    }
    return $count;
}

function wcfh_dhl_link_invoice( $po, $invoice ) {
    $count = 0;
    foreach ( wcfh_dhl_find_orders_by_po( $po ) as $order ) {
        if ( (string) $order->get_meta( '_wcfh_casa_invoice' ) !== $invoice ) {
            $order->update_meta_data( '_wcfh_casa_invoice', $invoice );
            $order->add_order_note( sprintf( 'Casa processed PO %s from stock, invoice %s received.', $po, $invoice ) );
        }
        $pi_codes  = (array) ( get_option( 'wcfh_dhl_pi_codes', array() )[ $po ] ?? array() );
        $inv_codes = (array) ( get_option( 'wcfh_dhl_inv_codes', array() )[ $po ] ?? array() );
        $missing   = ( $pi_codes && $inv_codes ) ? array_values( array_diff( $pi_codes, $inv_codes ) ) : array();
        if ( $missing ) {
            if ( (string) $order->get_meta( '_wcfh_casa_backorder' ) !== implode( ', ', $missing ) ) {
                $order->update_meta_data( '_wcfh_casa_backorder', implode( ', ', $missing ) );
                $order->add_order_note( 'Back order at Casa (on proforma but not invoiced): ' . implode( ', ', $missing ) );
            }
            wcfh_advance_fulfillment_status( $order, 'backorder' );
        } else {
            wcfh_advance_fulfillment_status( $order, 'confirmed' );
        }
        $order->save();
        $count++;
    }
    foreach ( wc_get_orders( array(
        'type'     => 'shop_order',
        'status'   => array_keys( wc_get_order_statuses() ),
        'limit'    => 100,
        'meta_key' => '_wcfh_temporary_casa_shipment',
        'meta_value' => '1',
    ) ) as $temporary ) {
        $temporary_po = wcfh_dhl_normalize_po_value( $temporary->get_meta( '_casafan_po_number' ) );
        if ( '' !== $temporary_po && $temporary_po === (string) $po ) {
            $temporary->update_meta_data( '_wcfh_casa_invoice', (string) $invoice );
            $temporary->save();
        }
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $tracked_changed = false;
    foreach ( $tracked as &$tracked_row ) {
        if ( wcfh_dhl_normalize_po_value( $tracked_row['po'] ?? '' ) === (string) $po ) {
            $tracked_row['invoice'] = (string) $invoice;
            if ( ! empty( $tracked_row['linked_order_id'] ) ) {
                $linked_order = wc_get_order( absint( $tracked_row['linked_order_id'] ) );
                if ( $linked_order && ! is_a( $linked_order, 'WC_Order_Refund' ) ) {
                    wcfh_dhl_apply_tracked_metadata_to_order( $linked_order, '', $tracked_row, $po, $invoice );
                }
            }
            $tracked_changed = true;
        }
    }
    unset( $tracked_row );
    if ( $tracked_changed ) {
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    return $count;
}

function wcfh_dhl_next_temporary_order_number() {
    $next = max( 1001, (int) get_option( 'wcfh_dhl_next_no_match_number', 1001 ) );
    $number = 'NOORDER' . $next;
    while ( wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
        'limit'      => 1,
        'meta_key'   => '_order_number',
        'meta_value' => $number,
    ) ) ) {
        $next++;
        $number = 'NOORDER' . $next;
    }
    update_option( 'wcfh_dhl_next_no_match_number', $next + 1, false );
    return $number;
}

function wcfh_dhl_ensure_temporary_order_reference( $order ) {
    if ( ! $order || ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        return '';
    }
    $reference = trim( (string) $order->get_meta( '_wcfh_temporary_order_reference' ) );
    if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
        return $reference;
    }
    foreach ( (array) $order->get_meta( '_wcfh_no_match_number_history' ) as $historical_reference ) {
        $historical_reference = trim( (string) $historical_reference );
        if ( preg_match( '/^NOORDER\d+$/', $historical_reference ) ) {
            $reference = $historical_reference;
            break;
        }
    }
    if ( ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
        $reference = trim( (string) $order->get_meta( '_order_number' ) );
    }
    if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
        $order->update_meta_data( '_wcfh_temporary_order_reference', $reference );
        $order->save();
        return $reference;
    }
    $reference = wcfh_dhl_next_temporary_order_number();
    $order->update_meta_data( '_order_number', $reference );
    $order->update_meta_data( '_wcfh_temporary_order_reference', $reference );
    $order->save();
    return $reference;
}

function wcfh_dhl_temporary_order_accepts_row( $order, $row ) {
    if (
        ! $order
        || ! $order->get_meta( '_wcfh_temporary_casa_shipment' )
        || ! in_array( $order->get_status(), array( 'pending', 'processing', 'on-hold' ), true )
    ) {
        return false;
    }
    $row_po = wcfh_dhl_normalize_po_value( $row['po'] ?? '' );
    $order_po = wcfh_dhl_normalize_po_value( $order->get_meta( '_casafan_po_number' ) );
    $row_invoice = trim( (string) ( $row['invoice'] ?? '' ) );
    $order_invoice = trim( (string) $order->get_meta( '_wcfh_casa_invoice' ) );
    if ( '' !== $row_po && '' !== $order_po && $row_po !== $order_po ) {
        return false;
    }
    if (
        '' !== $row_invoice
        && '' !== $order_invoice
        && function_exists( 'wcfh_normalize_invoice_key' )
        && wcfh_normalize_invoice_key( $row_invoice ) !== wcfh_normalize_invoice_key( $order_invoice )
    ) {
        return false;
    }
    $changed = false;
    if ( '' !== $row_po && '' === $order_po ) {
        $order->update_meta_data( '_casafan_po_number', $row_po );
        $changed = true;
    }
    if ( '' !== $row_invoice && '' === $order_invoice ) {
        $order->update_meta_data( '_wcfh_casa_invoice', $row_invoice );
        $changed = true;
    }
    wcfh_dhl_ensure_temporary_order_reference( $order );
    if ( $changed ) {
        $order->save();
    }
    return true;
}

function wcfh_dhl_unmatched_placeholder( $number, $row ) {
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $resolved = wcfh_dhl_tracked_row_for_identifier( $number, $tracked );
    $tracked_number = (string) ( $resolved['number'] ?? $number );
    if ( '' !== $tracked_number && ! empty( $tracked[ $tracked_number ] ) ) {
        $row = array_merge( $tracked[ $tracked_number ], (array) $row );
    }
    $order = $row['temporary_order_id'] ?? 0 ? wc_get_order( absint( $row['temporary_order_id'] ) ) : null;
    if ( $order && ! is_a( $order, 'WC_Order_Refund' ) && 'trash' !== $order->get_status() ) {
        return wcfh_dhl_temporary_order_accepts_row( $order, $row ) ? $order : null;
    }
    $existing = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array_keys( wc_get_order_statuses() ),
        'limit'      => 1,
        'meta_key'   => '_wcfh_temporary_dhl_tracking',
        'meta_value' => (string) $number,
    ) );
    if ( ! empty( $existing ) && ! is_a( $existing[0], 'WC_Order_Refund' ) ) {
        return wcfh_dhl_temporary_order_accepts_row( $existing[0], $row ) ? $existing[0] : null;
    }
    $po = trim( (string) ( $row['po'] ?? '' ) );
    $invoice = trim( (string) ( $row['invoice'] ?? '' ) );
    if ( '' !== $po || '' !== $invoice ) {
        $temporary_matches = array_values( array_filter(
            (array) wc_get_orders( array(
                'type'       => 'shop_order',
                'status'     => array( 'wc-pending', 'wc-processing', 'wc-on-hold' ),
                'limit'      => 100,
                'page'       => $page,
                'meta_key'   => '_wcfh_temporary_casa_shipment',
                'meta_value' => '1',
            ) ),
            function ( $temporary ) use ( $po, $invoice ) {
                if ( ! $temporary || is_a( $temporary, 'WC_Order_Refund' ) ) {
                    return false;
                }
                $temporary_po = wcfh_dhl_normalize_po_value( $temporary->get_meta( '_casafan_po_number' ) );
                $temporary_invoice = trim( (string) $temporary->get_meta( '_wcfh_casa_invoice' ) );
                $po_matches = '' !== $po && $temporary_po === (string) $po;
                $invoice_matches = '' !== $invoice
                    && function_exists( 'wcfh_normalize_invoice_key' )
                    && wcfh_normalize_invoice_key( $temporary_invoice ) === wcfh_normalize_invoice_key( $invoice );
                return $po_matches || $invoice_matches;
            }
        ) );
        if ( 1 === count( $temporary_matches ) ) {
            $reused = $temporary_matches[0];
            if ( ! wcfh_dhl_temporary_order_accepts_row( $reused, $row ) ) {
                return null;
            }
            $old_tracking = trim( (string) $reused->get_meta( '_wcfh_dhl_tracking' ) );
            $aliases = array_values( array_unique( array_merge(
                (array) $reused->get_meta( '_wcfh_dhl_aliases' ),
                array_filter( array( $old_tracking ) ),
                (array) ( $row['aliases'] ?? array() ),
                array_filter( array( (string) ( $row['waybill'] ?? '' ) ) )
            ) ) );
            $reused->update_meta_data( '_wcfh_temporary_dhl_tracking', (string) $number );
            $reused->update_meta_data( '_wcfh_dhl_tracking', (string) $number );
            wcfh_dhl_store_order_aliases(
                $reused,
                (string) $number,
                $aliases,
                (string) ( $row['waybill'] ?? '' )
            );
            $reused->add_order_note( sprintf(
                'Existing %s reused for DHL tracking %s because its Casafan PO or invoice already matches.',
                wcfh_dhl_display_order_number( $reused ),
                $number
            ) );
            $reused->save();
            return $reused;
        }
        if ( count( $temporary_matches ) > 1 ) {
            return null;
        }
    }

    $no_match_reference = trim( (string) ( $row['noorder_reference'] ?? '' ) );
    if ( ! preg_match( '/^NOORDER\d+$/', $no_match_reference ) ) {
        $no_match_reference = wcfh_dhl_next_temporary_order_number();
    }
    $row['noorder_reference'] = $no_match_reference;
    $row['linked'] = false;
    unset( $row['temporary_order_id'], $row['linked_order_id'] );
    $tracked[ $tracked_number ] = $row;
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    return wcfh_dhl_virtual_unmatched_order( $tracked_number, $row );
}

function wcfh_dhl_virtual_unmatched_order_id( $reference ) {
    global $wpdb;
    $reference = (string) $reference;
    $lock_name = 'wcfh_virtual_order_id_' . get_current_blog_id();
    if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) ) ) {
        return 0;
    }
    $map = (array) get_option( 'wcfh_dhl_virtual_order_ids', array() );
    if ( ! empty( $map[ $reference ] ) ) {
        $id = (int) $map[ $reference ];
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        return $id;
    }
    $candidate = max( 2000000001, (int) get_option( 'wcfh_dhl_virtual_order_id_next', 2000000001 ) );
    $used_ids = array_map( 'intval', array_values( $map ) );
    while ( in_array( $candidate, $used_ids, true ) || wc_get_order( $candidate ) ) {
        $candidate++;
    }
    $map[ $reference ] = $candidate;
    update_option( 'wcfh_dhl_virtual_order_ids', $map, false );
    update_option( 'wcfh_dhl_virtual_order_id_next', $candidate + 1, false );
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    return $candidate;
}

function wcfh_dhl_virtual_unmatched_order( $number, $row ) {
    $reference = trim( (string) ( $row['noorder_reference'] ?? '' ) );
    if ( ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
        return null;
    }
    $identifiers = array_values( array_filter( array_map( function ( $identifier ) {
        return preg_replace( '/[^A-Za-z0-9]/', '', (string) $identifier );
    }, array_merge(
        array( $number, (string) ( $row['waybill'] ?? '' ) ),
        (array) ( $row['aliases'] ?? array() )
    ) ) ) );
    $has_dhl_identifier = (bool) array_filter( $identifiers, function ( $identifier ) {
        return (
            ctype_digit( $identifier )
            && strlen( $identifier ) >= 8
            && strlen( $identifier ) <= 20
        ) || preg_match( '/^[A-Z]{2}\d{9}[A-Z]{2}$/i', $identifier );
    } );
    if ( ! $has_dhl_identifier ) {
        return null;
    }
    if ( ! class_exists( 'WC_Order' ) ) {
        return null;
    }
    $order = new WC_Order();
    $virtual_id = wcfh_dhl_virtual_unmatched_order_id( $reference );
    if ( $virtual_id <= 0 ) {
        return null;
    }
    $order->set_id( $virtual_id );
    $order->set_status( 'processing' );
    $order->set_date_created( wc_string_to_datetime( gmdate( 'Y-m-d H:i:s', (int) ( $row['added'] ?? time() ) ) ) );
    $order->set_billing_first_name( 'No matching' );
    $order->set_billing_last_name( 'order found' );
    $order->set_billing_company( 'No matching order found' );
    $order->set_shipping_first_name( 'No matching' );
    $order->set_shipping_last_name( 'order found' );
    $order->set_shipping_company( 'No matching order found' );
    $order->update_meta_data( '_wcfh_virtual_noorder', '1' );
    $order->update_meta_data( '_wcfh_temporary_casa_shipment', '1' );
    $order->update_meta_data( '_wcfh_temporary_order_reference', $reference );
    $order->update_meta_data( '_order_number', $reference );
    $order->update_meta_data( '_wcfh_dhl_tracking', (string) $number );
    $order->update_meta_data( '_wcfh_dhl_waybill', (string) ( $row['waybill'] ?? '' ) );
    $order->update_meta_data( '_wcfh_dhl_aliases', (array) ( $row['aliases'] ?? array() ) );
    $order->update_meta_data( '_wcfh_casa_invoice', (string) ( $row['invoice'] ?? '' ) );
    $order->update_meta_data( '_casafan_po_number', (string) ( $row['po'] ?? '' ) );
    $order->update_meta_data( '_xero_invoice_number', (string) ( $row['xero_invoice'] ?? '' ) );
    $order->update_meta_data( '_wcfh_hub_internal_note', (string) ( $row['hub_note'] ?? '' ) );
    $order->update_meta_data( '_wcfh_fulfillment_status', ! empty( $row['delivered'] ) ? 'dhl_delivered' : 'dhl_unmatched' );
    if ( ! empty( $row['ship_date'] ) ) {
        $order->update_meta_data( '_wcfh_dhl_ship_date', (string) $row['ship_date'] );
    }
    if ( ! empty( $row['delivery_date'] ) ) {
        $order->update_meta_data( '_wcfh_dhl_delivery_date', (string) $row['delivery_date'] );
    }
    if ( ! empty( $row['delivery_email_ts'] ) ) {
        $order->update_meta_data( '_wcfh_dhl_delivery_email_ts', wcfh_dhl_delivery_email_order_ts( $row['delivery_email_ts'] ) );
    }
    if ( ! empty( $row['delivered'] ) ) {
        $order->update_meta_data( '_wcfh_dhl_delivered', '1' );
    }
    return $order;
}

function wcfh_dhl_virtual_unmatched_order_by_id( $order_id ) {
    foreach ( (array) get_option( 'wcfh_dhl_tracked', array() ) as $number => $row ) {
        $reference = trim( (string) ( $row['noorder_reference'] ?? '' ) );
        if (
            '' !== $reference
            && wcfh_dhl_virtual_unmatched_order_id( $reference ) === (int) $order_id
        ) {
            $linked_id = absint( $row['linked_order_id'] ?? 0 );
            if ( $linked_id ) {
                $linked_owner = wc_get_order( $linked_id );
                if (
                    $linked_owner
                    && ! is_a( $linked_owner, 'WC_Order_Refund' )
                    && ! $linked_owner->get_meta( '_wcfh_temporary_casa_shipment' )
                    && ! in_array( $linked_owner->get_status(), array( 'trash', 'cancelled' ), true )
                ) {
                    continue;
                }
            }
            return wcfh_dhl_virtual_unmatched_order( (string) $number, (array) $row );
        }
    }
    return null;
}

function wcfh_dhl_merge_tracked_rows_for_identifiers( &$tracked, $identifiers, $canonical ) {
    $canonical_row = isset( $tracked[ $canonical ] ) && is_array( $tracked[ $canonical ] )
        ? $tracked[ $canonical ]
        : array( 'added' => time(), 'source' => 'dhl_notification' );
    $waybill_values = array_values( array_filter( array( (string) ( $canonical_row['waybill'] ?? '' ) ) ) );
    $waybill_ambiguous = ! empty( $canonical_row['waybill_ambiguous'] );
    foreach ( array_unique( (array) $identifiers ) as $identifier ) {
        if ( empty( $tracked[ $identifier ] ) || ! is_array( $tracked[ $identifier ] ) ) {
            continue;
        }
        $row = $tracked[ $identifier ];
        wcfh_dhl_merge_delivery_state( $canonical_row, $row );
        if ( ! empty( $row['waybill'] ) ) {
            $waybill_values[] = (string) $row['waybill'];
        }
        $waybill_ambiguous = $waybill_ambiguous || ! empty( $row['waybill_ambiguous'] );
        foreach ( array(
            'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
            'added', 'checked', 'reported', 'source',
            'linked_order_id', 'temporary_order_id', 'noorder_reference', 'linked', 'split_delivery'
        ) as $key ) {
            if ( empty( $canonical_row[ $key ] ) && ! empty( $row[ $key ] ) ) {
                $canonical_row[ $key ] = $row[ $key ];
            }
        }
        if ( 'gmail' === ( $row['source'] ?? '' ) ) {
            $canonical_row['source'] = 'gmail';
        }
        if ( ! empty( $row['po'] ) && empty( $row['linked'] ) ) {
            $canonical_row['linked'] = false;
        }
    }
    $canonical_row['aliases'] = array_values( array_filter( array_unique( (array) $identifiers ), function ( $identifier ) use ( $canonical ) {
        return '' !== $identifier && $identifier !== $canonical;
    } ) );
    $waybill_values = array_values( array_unique( array_filter( $waybill_values ) ) );
    if ( ! $waybill_ambiguous && 1 === count( $waybill_values ) ) {
        $canonical_row['waybill'] = $waybill_values[0];
        unset( $canonical_row['waybill_ambiguous'] );
    } else {
        unset( $canonical_row['waybill'] );
        if ( $waybill_ambiguous || count( $waybill_values ) > 1 ) {
            $canonical_row['waybill_ambiguous'] = true;
        } else {
            unset( $canonical_row['waybill_ambiguous'] );
        }
    }
    foreach ( array_unique( (array) $identifiers ) as $identifier ) {
        if ( $identifier !== $canonical ) {
            unset( $tracked[ $identifier ] );
        }
    }
    $tracked[ $canonical ] = $canonical_row;
    return $canonical_row;
}

function wcfh_dhl_identifiers_include_unlinked( $tracked, $identifiers ) {
    foreach ( $tracked as $tracking => $row ) {
        if ( empty( $row['unlinked_order_id'] ) ) {
            continue;
        }
        $protected = array_merge(
            array( (string) $tracking ),
            (array) ( $row['unlinked_aliases'] ?? array() )
        );
        if ( array_intersect( (array) $identifiers, $protected ) ) {
            return true;
        }
    }
    return false;
}

function wcfh_dhl_reconcile_duplicate_temporary_orders( &$tracked, $allow_lookup = true ) {
    $orders = array();
    $page   = 1;
    do {
        $batch = wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_keys( wc_get_order_statuses() ),
            'limit'      => 100,
            'page'       => $page,
            'meta_key'   => '_wcfh_temporary_casa_shipment',
            'meta_value' => '1',
        ) );
        $orders = array_merge( $orders, (array) $batch );
        $page++;
    } while ( count( (array) $batch ) === 100 );
    $orders = array_values( array_filter( $orders, function ( $order ) {
        return $order && ! is_a( $order, 'WC_Order_Refund' )
            && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
    } ) );
    if ( empty( $orders ) ) {
        return 0;
    }

    $records = array();
    foreach ( $orders as $order ) {
        $lookup_waybill_ambiguous = false;
        $primary = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
        if ( '' === $primary ) {
            $primary = trim( (string) $order->get_meta( '_wcfh_temporary_dhl_tracking' ) );
        }
        $identifiers = array_filter( array_merge(
            array( $primary ),
            array( trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) ) ),
            (array) $order->get_meta( '_wcfh_dhl_aliases' )
        ) );
        $identifier_variants = array();
        foreach ( $identifiers as $identifier ) {
            $identifier_variants = array_merge( $identifier_variants, wcfh_dhl_identifier_variants( $identifier ) );
        }
        $identifiers = array_values( array_unique( $identifier_variants ) );
        foreach ( $tracked as $tracking => $row ) {
            $known = array_merge( array( (string) $tracking ), (array) ( $row['aliases'] ?? array() ) );
            if ( array_intersect( $identifiers, $known ) ) {
                $identifiers = array_merge( $identifiers, $known );
            }
        }
        $lookup_candidates = array_values( array_filter( array_unique( (array) $identifiers ), function ( $value ) {
            return strlen( (string) $value ) >= 10;
        } ) );
        if ( empty( $lookup_candidates ) ) {
            $lookup_candidates = array_filter( array( $primary ) );
        }
        if ( $allow_lookup ) {
            foreach ( $lookup_candidates as $lookup_number ) {
                $is_primary_lookup = (bool) array_intersect(
                    wcfh_dhl_identifier_variants( $primary ),
                    wcfh_dhl_identifier_variants( $lookup_number )
                );
                $info = wcfh_dhl_lookup( (string) $lookup_number, $is_primary_lookup );
                if ( ! $is_primary_lookup && ( empty( $info['found'] ) || ! wcfh_dhl_lookup_matches_tracking( $primary, $info ) ) ) {
                    continue;
                }
                if ( ! empty( $info['found'] ) ) {
                    $identifiers = array_merge( $identifiers, (array) ( $info['identifiers'] ?? array() ) );
                    if ( 1 === count( (array) ( $info['waybills'] ?? array() ) ) ) {
                        foreach ( $tracked as $tracked_number => &$tracked_row ) {
                            $known = array_merge(
                                wcfh_dhl_identifier_variants( $tracked_number ),
                                (array) ( $tracked_row['aliases'] ?? array() )
                            );
                            if ( array_intersect( $known, wcfh_dhl_identifier_variants( $lookup_number ) ) ) {
                                $tracked_row['waybill'] = ( $info['waybills'] )[0];
                                unset( $tracked_row['waybill_ambiguous'] );
                            }
                        }
                        unset( $tracked_row );
                    } elseif ( count( (array) ( $info['waybills'] ?? array() ) ) > 1 ) {
                        $lookup_waybill_ambiguous = true;
                        foreach ( $tracked as $tracked_number => &$tracked_row ) {
                            $known = array_merge(
                                wcfh_dhl_identifier_variants( $tracked_number ),
                                (array) ( $tracked_row['aliases'] ?? array() )
                            );
                            if ( array_intersect( $known, wcfh_dhl_identifier_variants( $lookup_number ) ) ) {
                                unset( $tracked_row['waybill'] );
                                $tracked_row['waybill_ambiguous'] = true;
                            }
                        }
                        unset( $tracked_row );
                    }
                }
            }
        }
        $identifiers = array_values( array_unique( array_filter( array_map( function ( $value ) {
            return preg_replace( '/[^A-Za-z0-9]/', '', (string) $value );
        }, $identifiers ) ) ) );
        if ( empty( $identifiers ) ) {
            continue;
        }
        usort( $identifiers, function ( $a, $b ) {
            return strlen( $b ) <=> strlen( $a );
        } );
        $records[] = array(
            'order'       => $order,
            'primary'     => $identifiers[0],
            'identifiers' => $identifiers,
            'waybill_ambiguous' => $lookup_waybill_ambiguous,
        );
    }

    $groups = array();
    foreach ( $records as $record ) {
        $matching = array();
        foreach ( $groups as $index => $group ) {
            if ( array_intersect( $record['identifiers'], $group['identifiers'] ) ) {
                $matching[] = $index;
            }
        }
        if ( empty( $matching ) ) {
            $groups[] = array(
                'records'     => array( $record ),
                'identifiers' => $record['identifiers'],
            );
            continue;
        }
        $group = array(
            'records'     => array( $record ),
            'identifiers' => $record['identifiers'],
        );
        rsort( $matching );
        foreach ( $matching as $index ) {
            $group['records']     = array_merge( $group['records'], $groups[ $index ]['records'] );
            $group['identifiers'] = array_values( array_unique( array_merge( $group['identifiers'], $groups[ $index ]['identifiers'] ) ) );
            array_splice( $groups, $index, 1 );
        }
        $groups[] = $group;
    }

    $merged = 0;
    foreach ( $groups as $group ) {
        $group_orders = array_values( array_filter( array_map( function ( $record ) {
            return $record['order'];
        }, $group['records'] ) ) );
        if ( empty( $group_orders ) ) {
            continue;
        }
        $temporary_group_count = count( $group_orders );
        usort( $group['identifiers'], function ( $a, $b ) {
            return strlen( $b ) <=> strlen( $a );
        } );
        usort( $group_orders, function ( $a, $b ) {
            $a_tracking = trim( (string) $a->get_meta( '_wcfh_dhl_tracking' ) );
            $b_tracking = trim( (string) $b->get_meta( '_wcfh_dhl_tracking' ) );
            return ( strlen( $b_tracking ) <=> strlen( $a_tracking ) ) ?: ( $a->get_id() <=> $b->get_id() );
        } );
        $canonical_order = array_shift( $group_orders );
        $canonical = $group['identifiers'][0] ?? trim( (string) $canonical_order->get_meta( '_wcfh_dhl_tracking' ) );
        $aliases = array_values( array_unique( array_filter( $group['identifiers'] ) ) );
        $group_waybill_ambiguous = ! empty( array_filter( array_map( function ( $record ) {
            return ! empty( $record['waybill_ambiguous'] );
        }, $group['records'] ) ) );
        $has_unlinked_tombstone = false;
        foreach ( $tracked as $tracking => $row ) {
            $protected = array_merge(
                array( (string) $tracking ),
                (array) ( $row['unlinked_aliases'] ?? array() )
            );
            if ( ! empty( $row['unlinked_order_id'] ) && array_intersect( $aliases, $protected ) ) {
                $has_unlinked_tombstone = true;
                break;
            }
        }
        if ( $has_unlinked_tombstone ) {
            continue;
        }
        $real_orders = array_values( array_filter( wcfh_dhl_find_orders_by_identifiers( $aliases ), function ( $order ) {
            return ! $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        foreach ( $real_orders as $real_order ) {
            $aliases = array_values( array_unique( array_merge(
                $aliases,
                array_filter( array(
                    trim( (string) $real_order->get_meta( '_wcfh_dhl_tracking' ) ),
                    trim( (string) $real_order->get_meta( '_wcfh_dhl_waybill' ) )
                ) ),
                (array) $real_order->get_meta( '_wcfh_dhl_aliases' )
            ) ) );
        }
        if ( wcfh_dhl_identifiers_include_unlinked( $tracked, $aliases ) ) {
            continue;
        }
        $expanded_orders = wcfh_dhl_find_orders_by_identifiers( $aliases );
        $real_orders = array_values( array_filter( $expanded_orders, function ( $order ) {
            return ! $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        $expanded_temporary_orders = array_values( array_filter( $expanded_orders, function ( $order ) {
            return $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        $temporary_group_count = count( $expanded_temporary_orders );
        $piece_values = array_values( array_unique( array_filter( array_map( 'wcfh_dhl_identifier_key', $aliases ), function ( $identifier ) {
            return strlen( (string) $identifier ) >= 12;
        } ) ) );
        $candidate_po_values = array_values( array_unique( array_filter( array_map( function ( $order ) {
            return trim( (string) $order->get_meta( '_casafan_po_number' ) );
        }, array_merge( $expanded_temporary_orders, $real_orders ) ) ) ) );
        foreach ( $aliases as $identifier ) {
            if ( ! empty( $tracked[ $identifier ]['po'] ) ) {
                $candidate_po_values[] = trim( (string) $tracked[ $identifier ]['po'] );
            }
        }
        $candidate_po_values = array_values( array_unique( array_filter( $candidate_po_values ) ) );
        if (
            count( $real_orders ) > 1
            || count( $candidate_po_values ) > 1
            || 1 !== count( $piece_values )
            || ( empty( $real_orders ) && 2 !== $temporary_group_count )
            || ( ! empty( $real_orders ) && 1 !== $temporary_group_count )
        ) {
            continue;
        }
        $piece_key = $piece_values[0];
        $piece_variants = array_values( array_filter( $aliases, function ( $identifier ) use ( $piece_key ) {
            return wcfh_dhl_identifier_key( $identifier ) === $piece_key;
        } ) );
        usort( $piece_variants, function ( $a, $b ) {
            return strlen( $b ) <=> strlen( $a );
        } );
        $canonical = $piece_variants[0];
        usort( $expanded_temporary_orders, function ( $a, $b ) {
            $a_tracking = trim( (string) $a->get_meta( '_wcfh_dhl_tracking' ) );
            $b_tracking = trim( (string) $b->get_meta( '_wcfh_dhl_tracking' ) );
            return ( strlen( $b_tracking ) <=> strlen( $a_tracking ) ) ?: ( $a->get_id() <=> $b->get_id() );
        } );
        $canonical_order = array_shift( $expanded_temporary_orders );
        $group_orders = $expanded_temporary_orders;
        if ( ! empty( $real_orders ) ) {
            $survivor = $real_orders[0];
            $aliases = array_values( array_unique( array_merge(
                $aliases,
                array_filter( array( trim( (string) $survivor->get_meta( '_wcfh_dhl_tracking' ) ) ) ),
                (array) $survivor->get_meta( '_wcfh_dhl_aliases' ),
                array_filter( array( trim( (string) $survivor->get_meta( '_wcfh_dhl_waybill' ) ) ) )
            ) ) );
            $duplicates = array_values( array_merge( array( $canonical_order ), $group_orders ) );
        } else {
            $survivor  = $canonical_order;
            $duplicates = $group_orders;
        }
        foreach ( $duplicates as $duplicate ) {
            wcfh_dhl_transfer_newer_delivery_state( $survivor, $duplicate );
            foreach ( array(
                '_wcfh_dhl_ship_date',
                '_wcfh_dhl_manually_linked', '_wcfh_casa_invoice', '_casafan_po_number',
                '_xero_invoice_number'
            ) as $key ) {
                if ( '' === trim( (string) $survivor->get_meta( $key ) ) ) {
                    $value = trim( (string) $duplicate->get_meta( $key ) );
                    if ( '' !== $value ) {
                        $survivor->update_meta_data( $key, $value );
                    }
                }
            }
            $aliases = array_values( array_unique( array_merge(
                $aliases,
                array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_tracking' ) ) ),
                array_filter( array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_waybill' ) ) ) ),
                (array) $duplicate->get_meta( '_wcfh_dhl_aliases' )
            ) ) );
        }
        $survivor->update_meta_data( '_wcfh_dhl_tracking', $canonical );
        $explicit_waybill = $group_waybill_ambiguous
            ? null
            : wcfh_dhl_explicit_waybill_for_identifiers( $tracked, $aliases );
        wcfh_dhl_store_order_aliases(
            $survivor,
            $canonical,
            $aliases,
            $explicit_waybill
        );
        $merged_duplicate_ids = array_merge(
            (array) $survivor->get_meta( '_wcfh_dhl_merged_duplicates' ),
            array_map( function ( $order ) { return $order->get_id(); }, $duplicates )
        );
        foreach ( $duplicates as $duplicate ) {
            $merged_duplicate_ids = array_merge( $merged_duplicate_ids, (array) $duplicate->get_meta( '_wcfh_dhl_merged_duplicates' ) );
        }
        $survivor->update_meta_data( '_wcfh_dhl_merged_duplicates', array_values( array_unique( $merged_duplicate_ids ) ) );
        $survivor_note = sprintf(
            'Merged duplicate DHL shipment rows. Piece/tracking %s and Waybill %s are now retained together.',
            $canonical,
            implode( ', ', array_values( array_filter( array_diff( $aliases, array( $canonical ) ) ) ) )
        );
        $survivor->add_order_note( $survivor_note );
        $survivor->save();
        foreach ( $duplicates as $duplicate ) {
            if ( $duplicate->get_id() === $survivor->get_id() ) {
                continue;
            }
            $duplicate->add_order_note( sprintf( 'Duplicate DHL shipment merged into order #%s. %s', $survivor->get_order_number(), $survivor_note ) );
            $duplicate->update_status( 'cancelled', 'Duplicate DHL Piece/Waybill shipment row merged.' );
            $merged++;
        }
        $canonical_row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $aliases, $canonical );
        if ( $survivor->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            $canonical_row['temporary_order_id'] = $survivor->get_id();
        } else {
            unset( $canonical_row['temporary_order_id'] );
            $canonical_row['linked_order_id'] = $survivor->get_id();
            $canonical_row['linked'] = true;
        }
        $tracked[ $canonical ] = $canonical_row;
    }
    return $merged;
}

add_filter( 'woocommerce_email_subject_new_order', function( $subject, $order ) {
    return $order && $order->get_meta( '_wcfh_temporary_casa_shipment' )
        ? 'New blank missing order created for DHL Shipment'
        : $subject;
}, 10, 2 );

function wcfh_dhl_disable_placeholder_order_email( $enabled, $order ) {
    return $order && $order->get_meta( '_wcfh_temporary_casa_shipment' ) ? false : $enabled;
}

foreach ( array(
    'woocommerce_email_enabled_new_order',
    'woocommerce_email_enabled_customer_processing_order',
    'woocommerce_email_enabled_customer_completed_order',
    'woocommerce_email_enabled_customer_on_hold_order',
    'woocommerce_email_enabled_customer_invoice',
    'woocommerce_email_enabled_customer_refunded_order',
    'woocommerce_email_enabled_customer_partially_refunded_order',
    'woocommerce_email_enabled_customer_note',
    'woocommerce_email_enabled_customer_cancelled_order',
    'woocommerce_email_enabled_cancelled_order',
    'woocommerce_email_enabled_customer_failed_order',
    'woocommerce_email_enabled_failed_order',
) as $email_filter ) {
    add_filter( $email_filter, 'wcfh_dhl_disable_placeholder_order_email', 10, 2 );
}

function wcfh_dhl_display_order_number( $order ) {
    if ( $order && $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $reference = trim( (string) $order->get_meta( '_wcfh_temporary_order_reference' ) );
        if ( ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
            foreach ( (array) $order->get_meta( '_wcfh_no_match_number_history' ) as $historical_reference ) {
                $historical_reference = trim( (string) $historical_reference );
                if ( preg_match( '/^NOORDER\d+$/', $historical_reference ) ) {
                    $reference = $historical_reference;
                    break;
                }
            }
        }
        if ( ! preg_match( '/^NOORDER\d+$/', $reference ) ) {
            $reference = trim( (string) $order->get_meta( '_order_number' ) );
        }
        if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
            return $reference;
        }
    }
    return (string) $order->get_order_number();
}

add_filter( 'woocommerce_order_number', function ( $order_number, $order ) {
    if ( ! $order || ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        return $order_number;
    }
    $reference = trim( (string) $order->get_meta( '_wcfh_temporary_order_reference' ) );
    if ( preg_match( '/^NOORDER\d+$/', $reference ) ) {
        return $reference;
    }
    $reference = trim( (string) $order->get_meta( '_order_number' ) );
    return preg_match( '/^NOORDER\d+$/', $reference ) ? $reference : $order_number;
}, 10, 2 );

add_action( 'admin_init', function () {
    if ( '1' === (string) get_option( 'wcfh_dhl_noorder_reference_repair_v1' ) ) {
        return;
    }
    if ( ! function_exists( 'wc_get_orders' ) ) {
        return;
    }
    $page = 1;
    do {
        $batch = wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
            'limit'      => 100,
            'page'       => $page,
            'meta_key'   => '_wcfh_temporary_casa_shipment',
            'meta_value' => '1',
        ) );
        foreach ( (array) $batch as $temporary_order ) {
            if ( ! $temporary_order || is_a( $temporary_order, 'WC_Order_Refund' ) ) {
                continue;
            }
            wcfh_dhl_ensure_temporary_order_reference( $temporary_order );
        }
        $page++;
    } while ( count( (array) $batch ) === 100 );
    update_option( 'wcfh_dhl_noorder_reference_repair_v1', '1', false );
} );

add_action( 'admin_init', function () {
    if ( '1' === (string) get_option( 'wcfh_dhl_noorder_virtual_migration_v1' ) || ! function_exists( 'wc_get_orders' ) ) {
        return;
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $migrated = 0;
    $failed = 0;
    $cycles = 0;
    do {
        $deleted_in_cycle = 0;
        $batch = wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
            'limit'      => 100,
            'meta_key'   => '_wcfh_temporary_casa_shipment',
            'meta_value' => '1',
        ) );
        foreach ( (array) $batch as $temporary_order ) {
            if ( ! $temporary_order || is_a( $temporary_order, 'WC_Order_Refund' ) ) {
                continue;
            }
            $reference = wcfh_dhl_ensure_temporary_order_reference( $temporary_order );
            $tracking = trim( (string) $temporary_order->get_meta( '_wcfh_dhl_tracking' ) );
            if ( '' === $tracking ) {
                $tracking = trim( (string) $temporary_order->get_meta( '_wcfh_temporary_dhl_tracking' ) );
            }
            if ( '' === $tracking ) {
                foreach ( $tracked as $candidate_number => $candidate_row ) {
                    if ( absint( $candidate_row['temporary_order_id'] ?? 0 ) === $temporary_order->get_id() ) {
                        $tracking = (string) $candidate_number;
                        break;
                    }
                }
            }
            if ( '' !== $reference && '' !== $tracking ) {
                $resolved = wcfh_dhl_tracked_row_for_identifier( $tracking, $tracked );
                $tracked_number = (string) ( $resolved['number'] ?? $tracking );
                $row = (array) ( $resolved['row'] ?? array() );
                $temporary_xero = trim( (string) $temporary_order->get_meta( '_xero_invoice_number' ) );
                if ( '' === trim( (string) ( $row['xero_invoice'] ?? '' ) ) && '' !== $temporary_xero ) {
                    $row['xero_invoice'] = $temporary_xero;
                }
                $linked_id = absint( $row['linked_order_id'] ?? 0 );
                $linked_order = $linked_id ? wc_get_order( $linked_id ) : null;
                if (
                    $linked_order
                    && ! is_a( $linked_order, 'WC_Order_Refund' )
                    && ! $linked_order->get_meta( '_wcfh_temporary_casa_shipment' )
                    && ! in_array( $linked_order->get_status(), array( 'trash', 'cancelled' ), true )
                ) {
                    $tracked[ $tracked_number ] = $row;
                    if ( false !== $temporary_order->delete( true ) ) {
                        $migrated++;
                        $deleted_in_cycle++;
                    } else {
                        $failed++;
                    }
                    continue;
                }
                $row['noorder_reference'] = $reference;
                $row['po'] = $row['po'] ?? wcfh_dhl_normalize_po_value( $temporary_order->get_meta( '_casafan_po_number' ) );
                $row['invoice'] = $row['invoice'] ?? (string) $temporary_order->get_meta( '_wcfh_casa_invoice' );
                $row['waybill'] = $row['waybill'] ?? (string) $temporary_order->get_meta( '_wcfh_dhl_waybill' );
                $row['aliases'] = array_values( array_unique( array_merge(
                    (array) ( $row['aliases'] ?? array() ),
                    (array) $temporary_order->get_meta( '_wcfh_dhl_aliases' )
                ) ) );
                $row['hub_note'] = $row['hub_note'] ?? (string) $temporary_order->get_meta( '_wcfh_hub_internal_note' );
                $row['added'] = (int) ( $row['added'] ?? ( $temporary_order->get_date_created() ? $temporary_order->get_date_created()->getTimestamp() : time() ) );
                $row['source'] = $row['source'] ?? 'legacy_noorder';
                unset( $row['temporary_order_id'], $row['linked_order_id'] );
                $tracked[ $tracked_number ] = $row;
            }
            if ( false !== $temporary_order->delete( true ) ) {
                $migrated++;
                $deleted_in_cycle++;
            } else {
                $failed++;
            }
        }
        $cycles++;
    } while ( count( (array) $batch ) === 100 && $deleted_in_cycle > 0 && $cycles < 100 );
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    if ( 0 === $failed ) {
        update_option( 'wcfh_dhl_noorder_virtual_migration_v1', '1', false );
    }
    if ( $migrated ) {
        wcfh_dhl_log_history( 'NOORDER virtual migration', sprintf( 'Moved %d temporary WooCommerce orders to tracking-only NOORDER references.', $migrated ) );
    }
}, 20 );

function wcfh_dhl_recent_shipment_orders() {
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $groups  = array();
    foreach ( $tracked as $tracking => $row ) {
        $ids = array_values( array_unique( array_merge(
            wcfh_dhl_identifier_variants( $tracking ),
            array_values( array_filter( array_map( function ( $identifier ) {
                return preg_replace( '/[^A-Za-z0-9]/', '', (string) $identifier );
            }, (array) ( $row['aliases'] ?? array() ) ) ) )
        ) ) );
        foreach ( array_filter( array(
            absint( $row['temporary_order_id'] ?? 0 ),
            absint( $row['linked_order_id'] ?? 0 ),
        ) ) as $order_id ) {
            $tracked_order = wc_get_order( $order_id );
            if ( ! $tracked_order || is_a( $tracked_order, 'WC_Order_Refund' ) ) {
                continue;
            }
            $order_ids = array_merge(
                array(
                    (string) $tracked_order->get_meta( '_wcfh_dhl_tracking' ),
                    (string) $tracked_order->get_meta( '_wcfh_dhl_waybill' ),
                ),
                (array) $tracked_order->get_meta( '_wcfh_dhl_aliases' )
            );
            foreach ( $order_ids as $identifier ) {
                $ids = array_merge( $ids, wcfh_dhl_identifier_variants( $identifier ) );
            }
        }
        $ids = array_values( array_unique( array_filter( $ids ) ) );
        $matching = array();
        foreach ( $groups as $index => $group ) {
            if ( array_intersect( $ids, $group['ids'] ) ) {
                $matching[] = $index;
            }
        }
        $entry = array( 'tracking' => (string) $tracking, 'row' => (array) $row );
        $group = array( 'ids' => $ids, 'entries' => array( $entry ) );
        rsort( $matching );
        foreach ( $matching as $index ) {
            $group['ids']     = array_values( array_unique( array_merge( $group['ids'], $groups[ $index ]['ids'] ) ) );
            $group['entries'] = array_merge( $group['entries'], $groups[ $index ]['entries'] );
            array_splice( $groups, $index, 1 );
        }
        $groups[] = $group;
    }

    $orders = array();
    $seen   = array();
    foreach ( $groups as $group ) {
        $candidates = array();
        foreach ( $group['entries'] as $entry ) {
            $row = $entry['row'];
            $temporary_id = absint( $row['temporary_order_id'] ?? 0 );
            if ( $temporary_id ) {
                $temporary = wc_get_order( $temporary_id );
                if ( $temporary && ! is_a( $temporary, 'WC_Order_Refund' ) && $temporary->get_meta( '_wcfh_temporary_casa_shipment' ) && 'processing' === $temporary->get_status() ) {
                    $candidates[] = array( 'order' => $temporary, 'real' => false );
                }
            }
            if ( ! empty( $row['noorder_reference'] ) && empty( $row['linked_order_id'] ) && empty( $row['temporary_order_id'] ) ) {
                $virtual = wcfh_dhl_virtual_unmatched_order( (string) $entry['tracking'], (array) $row );
                if ( $virtual ) {
                    $candidates[] = array( 'order' => $virtual, 'real' => false );
                }
            }
            $linked_id = absint( $row['linked_order_id'] ?? 0 );
            if ( $linked_id && time() - (int) ( $row['added'] ?? 0 ) <= 7 * DAY_IN_SECONDS ) {
                $linked = wc_get_order( $linked_id );
                if ( $linked && ! is_a( $linked, 'WC_Order_Refund' ) && ! $linked->get_meta( '_wcfh_temporary_casa_shipment' ) && ! in_array( $linked->get_status(), array( 'trash', 'cancelled' ), true ) ) {
                    $candidates[] = array( 'order' => $linked, 'real' => true );
                }
            }
            if ( time() - (int) ( $row['added'] ?? 0 ) <= 7 * DAY_IN_SECONDS && ! empty( $row['po'] ) ) {
                foreach ( wcfh_dhl_find_orders_by_po( (string) $row['po'] ) as $po_order ) {
                    if ( $po_order && ! in_array( $po_order->get_status(), array( 'trash', 'cancelled' ), true ) ) {
                        $candidates[] = array( 'order' => $po_order, 'real' => true );
                    }
                }
            }
        }
        $unique = array();
        $real_orders = array();
        foreach ( $candidates as $candidate ) {
            if ( $candidate['real'] ) {
                $real_orders[ $candidate['order']->get_id() ] = $candidate['order'];
            } else {
                $unique[ $candidate['order']->get_id() ] = $candidate;
            }
        }
        foreach ( $real_orders as $real_order ) {
            if ( ! isset( $seen[ $real_order->get_id() ] ) ) {
                $orders[] = $real_order;
                $seen[ $real_order->get_id() ] = true;
            }
        }
        if ( empty( $unique ) ) {
            continue;
        }
        usort( $unique, function ( $a, $b ) {
            if ( $a['real'] !== $b['real'] ) {
                return $a['real'] ? -1 : 1;
            }
            $a_tracking = trim( (string) $a['order']->get_meta( '_wcfh_dhl_tracking' ) );
            $b_tracking = trim( (string) $b['order']->get_meta( '_wcfh_dhl_tracking' ) );
            $length = strlen( $b_tracking ) <=> strlen( $a_tracking );
            return $length ?: $a['order']->get_id() <=> $b['order']->get_id();
        } );
        $survivor = array_values( $unique )[0]['order'];
        if ( ! isset( $seen[ $survivor->get_id() ] ) ) {
            $orders[] = $survivor;
            $seen[ $survivor->get_id() ] = true;
        }
    }
    foreach ( (array) $tracked as $tracking => $row ) {
        if ( empty( $row['noorder_reference'] ) ) {
            continue;
        }
        $live_real_owner = false;
        $live_temporary_owner = false;
        $linked_id = absint( $row['linked_order_id'] ?? 0 );
        if ( $linked_id ) {
            $linked_owner = wc_get_order( $linked_id );
            $live_real_owner = $linked_owner
                && ! is_a( $linked_owner, 'WC_Order_Refund' )
                && ! $linked_owner->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $linked_owner->get_status(), array( 'trash', 'cancelled' ), true );
        }
        $temporary_id = absint( $row['temporary_order_id'] ?? 0 );
        if ( $temporary_id ) {
            $temporary_owner = wc_get_order( $temporary_id );
            $live_temporary_owner = $temporary_owner
                && ! is_a( $temporary_owner, 'WC_Order_Refund' )
                && $temporary_owner->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $temporary_owner->get_status(), array( 'trash', 'cancelled' ), true );
        }
        if ( $live_real_owner || $live_temporary_owner ) {
            continue;
        }
        $virtual = wcfh_dhl_virtual_unmatched_order( (string) $tracking, (array) $row );
        if ( ! $virtual || isset( $seen[ $virtual->get_id() ] ) ) {
            continue;
        }
        $orders[] = $virtual;
        $seen[ $virtual->get_id() ] = true;
    }
    return $orders;
}

function wcfh_dhl_reconcile_dashboard_duplicates() {
    if ( get_transient( 'wcfh_dhl_duplicate_repair_running' ) ) {
        return 0;
    }
    set_transient( 'wcfh_dhl_duplicate_repair_running', 1, 2 * MINUTE_IN_SECONDS );
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        return 0;
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $merged  = wcfh_dhl_reconcile_duplicate_temporary_orders( $tracked, false );
    if ( $merged ) {
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    wcfh_dhl_release_lock();
    if ( ! wp_next_scheduled( 'wcfh_dhl_reconcile_duplicates_background' ) ) {
        wp_schedule_single_event( time() + 5, 'wcfh_dhl_reconcile_duplicates_background' );
    }
    return $merged;
}

add_action( 'wcfh_dhl_reconcile_duplicates_background', function () {
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        return;
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $merged  = wcfh_dhl_reconcile_duplicate_temporary_orders( $tracked, true );
    if ( $merged ) {
        update_option( 'wcfh_dhl_tracked', $tracked, false );
    }
    wcfh_dhl_release_lock();
} );

// Collects PDF attachment ids from a Gmail message payload.
function wcfh_dhl_pdf_attachments( $part ) {
    $out = array();
    if ( ! empty( $part['body']['attachmentId'] ) && preg_match( '/\.pdf$/i', (string) ( $part['filename'] ?? '' ) ) ) {
        $out[] = $part['body']['attachmentId'];
    }
    foreach ( $part['parts'] ?? array() as $child ) {
        $out = array_merge( $out, wcfh_dhl_pdf_attachments( $child ) );
    }
    return $out;
}

// Best-effort plain text from a simple PDF (inflates streams, reads Tj/TJ strings).
function wcfh_dhl_pdf_text( $pdf ) {
    $text = '';
    if ( ! preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m ) ) {
        return '';
    }
    foreach ( $m[1] as $raw ) {
        $data = function_exists( 'gzuncompress' ) ? @gzuncompress( $raw ) : false;
        if ( false === $data && function_exists( 'gzinflate' ) ) {
            $data = @gzinflate( substr( $raw, 2 ) );
        }
        if ( false === $data ) {
            $data = $raw;
        }
        if ( preg_match_all( '/\[(.*?)\]\s*TJ|\(((?:[^()\\\\]|\\\\.)*)\)\s*Tj/s', $data, $t, PREG_SET_ORDER ) ) {
            foreach ( $t as $hit ) {
                $chunk = $hit[2] ?? '';
                if ( '' !== ( $hit[1] ?? '' ) && preg_match_all( '/\(((?:[^()\\\\]|\\\\.)*)\)/s', $hit[1], $q ) ) {
                    $chunk = implode( '', $q[1] );
                }
                $text .= stripcslashes( $chunk ) . ' ';
            }
            $text .= "\n";
        }
    }
    return $text;
}

function wcfh_dhl_pdf_texts( $msg ) {
    $out = '';
    foreach ( wcfh_dhl_pdf_attachments( $msg['payload'] ?? array() ) as $aid ) {
        $att = wcfh_dhl_gmail_get( '/messages/' . rawurlencode( $msg['id'] ) . '/attachments/' . rawurlencode( $aid ) );
        if ( is_wp_error( $att ) || empty( $att['data'] ) ) {
            continue;
        }
        $pdf  = (string) base64_decode( strtr( $att['data'], '-_', '+/' ) );
        $out .= "\n" . wcfh_dhl_pdf_text( $pdf );
    }
    return $out;
}

// Henley SKUs ("your code no.") printed on a Casa PI/invoice.
function wcfh_dhl_pdf_codes( $text ) {
    preg_match_all( '/your\s*code\s*no\.?\s*:?\s*([A-Z0-9]{5,})/i', $text, $m );
    return array_values( array_unique( array_map( 'strtoupper', $m[1] ) ) );
}

function wcfh_dhl_header( $msg, $name ) {
    foreach ( $msg['payload']['headers'] ?? array() as $h ) {
        if ( 0 === strcasecmp( $h['name'] ?? '', $name ) ) {
            return (string) $h['value'];
        }
    }
    return '';
}

// Returns the number of new tracking emails handled, or a WP_Error.
function wcfh_dhl_poll_mailbox() {
    $s    = wcfh_dhl_settings();
    $list = wcfh_dhl_gmail_get( '/messages?maxResults=50&q=' . rawurlencode( 'in:inbox newer_than:30d (subject:"' . $s['subject_filter'] . '" OR subject:"Proforma Invoice" OR subject:"CasaFan Invoice")' ) );
    if ( is_wp_error( $list ) ) {
        return $list;
    }
    $casa_list = wcfh_dhl_gmail_get( '/messages?maxResults=50&q=' . rawurlencode( 'in:inbox newer_than:30d (subject:"Proforma Invoice" OR subject:"CasaFan Invoice")' ) );
    if ( is_wp_error( $casa_list ) ) {
        return $casa_list;
    }
    $casa_recheck_ids = array_values( array_filter( array_map( 'strval', array_column(
        (array) ( $casa_list['messages'] ?? array() ),
        'id'
    ) ) ) );
    foreach ( (array) ( $casa_list['messages'] ?? array() ) as $casa_item ) {
        $list['messages'][] = $casa_item;
    }
    $seen                  = (array) get_option( 'wcfh_dhl_seen_msgs2', array() );
    $waybill_migration_version = '4';
    $stored_migration_version  = (string) get_option( 'wcfh_dhl_waybill_link_migration_done', '' );
    $rescan_seen_waybills      = $stored_migration_version !== $waybill_migration_version;
    if (
        $rescan_seen_waybills
        && (string) get_option( 'wcfh_dhl_waybill_migration_active_version', '' ) !== $waybill_migration_version
    ) {
        delete_option( 'wcfh_dhl_waybill_migration_pending' );
        delete_option( 'wcfh_dhl_waybill_migration_token' );
        delete_option( 'wcfh_dhl_waybill_migration_listed' );
        update_option( 'wcfh_dhl_waybill_migration_active_version', $waybill_migration_version, false );
    }
    $retry_msg_ids          = array_values( array_filter( array_map( 'strval', (array) get_option( 'wcfh_dhl_waybill_retry_msgs', array() ) ) ) );
    $retry_attempts         = (array) get_option( 'wcfh_dhl_waybill_retry_attempts', array() );
    $migration_pending      = array_values( array_filter( array_map( 'strval', (array) get_option( 'wcfh_dhl_waybill_migration_pending', array() ) ) ) );
    $migration_listed       = (bool) get_option( 'wcfh_dhl_waybill_migration_listed', false );
    $migration_batch_ids    = array();
    $count                  = 0;
    if ( $rescan_seen_waybills ) {
        if ( empty( $migration_pending ) && ! $migration_listed ) {
            $page_token = trim( (string) get_option( 'wcfh_dhl_waybill_migration_token', '' ) );
            $path = '/messages?maxResults=50&q=' . rawurlencode( 'in:inbox subject:"' . $s['subject_filter'] . '"' );
            if ( '' !== $page_token ) {
                $path .= '&pageToken=' . rawurlencode( $page_token );
            }
            $tracking_list = wcfh_dhl_gmail_get( $path );
            if ( is_wp_error( $tracking_list ) ) {
                return $tracking_list;
            }
            foreach ( $tracking_list['messages'] ?? array() as $tracking_item ) {
                $migration_pending[] = (string) $tracking_item['id'];
            }
            $page_token = trim( (string) ( $tracking_list['nextPageToken'] ?? '' ) );
            $migration_pending = array_values( array_unique( $migration_pending ) );
            update_option( 'wcfh_dhl_waybill_migration_pending', $migration_pending, false );
            update_option( 'wcfh_dhl_waybill_migration_token', $page_token, false );
            $migration_listed = '' === $page_token;
            update_option( 'wcfh_dhl_waybill_migration_listed', $migration_listed ? '1' : '0', false );
        }
        $migration_batch_ids = array_slice( $migration_pending, 0, 25 );
        foreach ( $migration_batch_ids as $migration_msg_id ) {
            $list['messages'][] = array( 'id' => $migration_msg_id );
        }
    }
    foreach ( $retry_msg_ids as $retry_msg_id ) {
        $list['messages'][] = array( 'id' => $retry_msg_id );
    }
    $GLOBALS['wcfh_dhl_found'] = array();
    $message_items_by_id = array();
    foreach ( (array) ( $list['messages'] ?? array() ) as $message_item ) {
        $message_items_by_id[ (string) $message_item['id'] ] = $message_item;
    }
    $message_items = array_values( $message_items_by_id );
    foreach ( $message_items as $item ) {
        $is_seen = in_array( $item['id'], $seen, true );
        $is_migration = in_array( (string) $item['id'], $migration_batch_ids, true );
        $should_retry = in_array( (string) $item['id'], $retry_msg_ids, true );
        $is_casa_recheck = in_array( (string) $item['id'], $casa_recheck_ids, true );
        if ( $is_seen && ! $is_migration && ! $should_retry && ! $is_casa_recheck ) {
            continue;
        }
        $msg = wcfh_dhl_gmail_get( '/messages/' . rawurlencode( $item['id'] ) . '?format=full' );
        if ( is_wp_error( $msg ) ) {
            if ( preg_match( '/HTTP (404|410)\b/', $msg->get_error_message() ) ) {
                $retry_msg_ids       = array_values( array_diff( $retry_msg_ids, array( (string) $item['id'] ) ) );
                $migration_pending  = array_values( array_diff( $migration_pending, array( (string) $item['id'] ) ) );
                unset( $retry_attempts[ (string) $item['id'] ] );
                update_option( 'wcfh_dhl_waybill_retry_msgs', $retry_msg_ids, false );
                update_option( 'wcfh_dhl_waybill_retry_attempts', $retry_attempts, false );
                update_option( 'wcfh_dhl_waybill_migration_pending', $migration_pending, false );
                continue;
            }
            update_option( 'wcfh_dhl_seen_msgs2', array_slice( $seen, -200 ), false );
            update_option( 'wcfh_dhl_waybill_retry_msgs', array_values( array_unique( $retry_msg_ids ) ), false );
            update_option( 'wcfh_dhl_waybill_migration_pending', $migration_pending, false );
            return $msg;
        }
        $text    = wcfh_dhl_part_text( $msg['payload'] ?? array() );
        $subject = wcfh_dhl_header( $msg, 'Subject' );
        if ( $is_seen || $is_migration || $should_retry ) {
            if ( preg_match( '/Proforma\s+Invoice\s+(?:number\s*)?(?:[:#-]\s*)?(\d+)/i', $subject, $seen_pi ) ) {
                $seen_po = wcfh_dhl_extract_po( $subject . ' ' . $text );
                if ( '' === $seen_po ) {
                    $seen_po = wcfh_dhl_extract_po( wcfh_dhl_pdf_texts( $msg ) );
                }
                if ( '' !== $seen_po ) {
                    wcfh_dhl_link_proforma( $seen_po, $seen_pi[1] );
                }
            } elseif ( preg_match( '/\bInvoice\s*(?:No\.?|Number)?\s*(?:[:#-]\s*)?(\d+)/i', $subject, $seen_invoice ) ) {
                $seen_po = wcfh_dhl_extract_po( $subject . ' ' . $text );
                if ( '' === $seen_po ) {
                    $seen_po = wcfh_dhl_extract_po( wcfh_dhl_pdf_texts( $msg ) );
                }
                if ( '' !== $seen_po ) {
                    wcfh_dhl_link_invoice( $seen_po, $seen_invoice[1] );
                }
            }
            $old_number = wcfh_dhl_extract_number( $text );
            if ( '' !== $old_number ) {
                $seen_po = wcfh_dhl_extract_po( $subject . ' ' . $text );
                if ( '' !== $seen_po ) {
                    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
                    $resolved = wcfh_dhl_tracked_row_for_identifier( $old_number, $tracked );
                    $resolved_number = (string) ( $resolved['number'] ?? $old_number );
                    if ( '' !== $resolved_number && ! empty( $tracked[ $resolved_number ] ) ) {
                        $tracked[ $resolved_number ]['po'] = wcfh_format_casafan_po( $seen_po );
                        wcfh_dhl_sync_tracked_order_metadata( $resolved_number, $tracked[ $resolved_number ] );
                        update_option( 'wcfh_dhl_tracked', $tracked, false );
                    }
                }
                $retryable   = false;
                $old_waybill = wcfh_dhl_waybill_from_tracking_url( $old_number, wcfh_dhl_part_html( $msg['payload'] ?? array() ), $retryable );
                if ( '' !== $old_waybill ) {
                    wcfh_dhl_recover_existing_waybill( $old_number, $old_waybill );
                    $retry_msg_ids = array_values( array_diff( $retry_msg_ids, array( (string) $item['id'] ) ) );
                    unset( $retry_attempts[ (string) $item['id'] ] );
                } elseif ( $retryable ) {
                    $attempt_key = (string) $item['id'];
                    $retry_attempts[ $attempt_key ] = (int) ( $retry_attempts[ $attempt_key ] ?? 0 ) + 1;
                    if ( $retry_attempts[ $attempt_key ] <= 2 ) {
                        $retry_msg_ids[] = $attempt_key;
                        $retry_msg_ids   = array_values( array_unique( $retry_msg_ids ) );
                    } else {
                        $retry_msg_ids = array_values( array_diff( $retry_msg_ids, array( $attempt_key ) ) );
                        unset( $retry_attempts[ $attempt_key ] );
                    }
                } else {
                    $retry_msg_ids = array_values( array_diff( $retry_msg_ids, array( (string) $item['id'] ) ) );
                    unset( $retry_attempts[ (string) $item['id'] ] );
                }
            }
            $migration_pending = array_values( array_diff( $migration_pending, array( (string) $item['id'] ) ) );
            update_option( 'wcfh_dhl_waybill_retry_msgs', array_values( array_unique( $retry_msg_ids ) ), false );
            update_option( 'wcfh_dhl_waybill_retry_attempts', $retry_attempts, false );
            update_option( 'wcfh_dhl_waybill_migration_pending', $migration_pending, false );
            continue;
        }
        $seen[] = $item['id'];
        if ( preg_match( '/Proforma\s+Invoice\s+(?:number\s+)?(\d+)/i', $subject, $pi ) ) {
            $po = wcfh_dhl_extract_po( $subject . ' ' . $text );
            if ( '' !== $po ) {
                $codes = wcfh_dhl_pdf_codes( wcfh_dhl_pdf_texts( $msg ) );
                if ( $codes ) {
                    $all        = (array) get_option( 'wcfh_dhl_pi_codes', array() );
                    $all[ $po ] = $codes;
                    update_option( 'wcfh_dhl_pi_codes', array_slice( $all, -100, null, true ), false );
                }
                $pending        = (array) get_option( 'wcfh_dhl_pending_pi', array() );
                $pending[ $po ] = $pi[1];
                update_option( 'wcfh_dhl_pending_pi', $pending, false );
                $GLOBALS['wcfh_dhl_found'][] = array( 'Proforma ' . $pi[1], $po );
                $count++;
            }
            continue;
        }
        if ( preg_match( '/Invoice\s+No\.?\s*(\d+)/i', $subject, $inv ) ) {
            $po = wcfh_dhl_extract_po( $subject . ' ' . $text );
            $pdf_text = wcfh_dhl_pdf_texts( $msg );
            if ( '' === $po ) {
                $po = wcfh_dhl_extract_po( $pdf_text );
            }
            if ( '' !== $po ) {
                $codes = wcfh_dhl_pdf_codes( $pdf_text );
                if ( $codes ) {
                    $all        = (array) get_option( 'wcfh_dhl_inv_codes', array() );
                    $all[ $po ] = $codes;
                    update_option( 'wcfh_dhl_inv_codes', array_slice( $all, -100, null, true ), false );
                }
                $pending        = (array) get_option( 'wcfh_dhl_pending_inv', array() );
                $pending[ $po ] = $inv[1];
                update_option( 'wcfh_dhl_pending_inv', $pending, false );
                $GLOBALS['wcfh_dhl_found'][] = array( 'Invoice ' . $inv[1], $po );
                $count++;
            } else {
                $nopo   = (array) get_option( 'wcfh_dhl_inv_nopo', array() );
                $nopo[] = $inv[1];
                update_option( 'wcfh_dhl_inv_nopo', array_slice( array_unique( $nopo ), -20 ), false );
            }
            continue;
        }
        $number = wcfh_dhl_extract_number( $text );
        if ( $number ) {
            $retryable     = false;
            $known_waybill = wcfh_dhl_waybill_from_tracking_url( $number, wcfh_dhl_part_html( $msg['payload'] ?? array() ), $retryable );
            if ( $retryable ) {
                $attempt_key = (string) $item['id'];
                $retry_attempts[ $attempt_key ] = (int) ( $retry_attempts[ $attempt_key ] ?? 0 ) + 1;
                if ( $retry_attempts[ $attempt_key ] <= 2 ) {
                    $retry_msg_ids[] = $attempt_key;
                    $retry_msg_ids   = array_values( array_unique( $retry_msg_ids ) );
                } else {
                    $retry_msg_ids = array_values( array_diff( $retry_msg_ids, array( $attempt_key ) ) );
                    unset( $retry_attempts[ $attempt_key ] );
                }
                update_option( 'wcfh_dhl_waybill_retry_msgs', $retry_msg_ids, false );
            } elseif ( '' !== $known_waybill ) {
                $retry_msg_ids = array_values( array_diff( $retry_msg_ids, array( (string) $item['id'] ) ) );
                unset( $retry_attempts[ (string) $item['id'] ] );
            }
            $track_result  = wcfh_dhl_track( $number, 'gmail', false, $known_waybill );
            if ( ! empty( $track_result['tracking_number'] ) ) {
                $number = (string) $track_result['tracking_number'];
            }
            if ( ! empty( $track_result['unlinked'] ) ) {
                $GLOBALS['wcfh_dhl_found'][] = array( 'Tracking ' . $number . ' (manually unlinked)', '' );
                $count++;
                continue;
            }
            $po = wcfh_dhl_extract_po( $text );
            $email_date = wcfh_dhl_header( $msg, 'Date' );
            $ship_date  = '';
            if ( '' !== $email_date ) {
                try {
                    $ship_date = ( new DateTime( $email_date ) )->format( 'Y-m-d' );
                } catch ( Exception $e ) {
                    $ship_date = '';
                }
            }
            if ( '' === $ship_date ) {
                $sent_ts  = ! empty( $msg['internalDate'] ) ? (int) ( $msg['internalDate'] / 1000 ) : time();
                $ship_date = wp_date( 'Y-m-d', $sent_ts );
            }
            $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
            if ( ! empty( $tracked[ $number ] ) ) {
                $tracked[ $number ]['ship_date'] = $ship_date;
                $tracked[ $number ]['aliases'] = array_values( array_unique( array_merge(
                    (array) ( $tracked[ $number ]['aliases'] ?? array() ),
                    array_values( array_diff( wcfh_dhl_notification_numbers( $subject, $text ), array( $number ) ) )
                ) ) );
            }
            if ( '' !== $po ) {
                $tracked[ $number ]['po'] = $po;
                if ( empty( $tracked[ $number ]['unlinked_order_id'] ) ) {
                    $tracked[ $number ]['linked'] = false;
                }
            }
            update_option( 'wcfh_dhl_tracked', $tracked, false );
            $GLOBALS['wcfh_dhl_found'][] = array( 'Tracking ' . $number, $po );
            $count++;
        }
    }
    update_option( 'wcfh_dhl_seen_msgs2', array_slice( $seen, -200 ), false );
    update_option( 'wcfh_dhl_waybill_retry_msgs', array_values( array_unique( $retry_msg_ids ) ), false );
    update_option( 'wcfh_dhl_waybill_retry_attempts', $retry_attempts, false );
    update_option( 'wcfh_dhl_waybill_migration_pending', $migration_pending, false );
    if ( $rescan_seen_waybills && $migration_listed && empty( $migration_pending ) && empty( $retry_msg_ids ) ) {
        update_option( 'wcfh_dhl_waybill_link_migration_done', $waybill_migration_version, false );
        delete_option( 'wcfh_dhl_waybill_migration_token' );
    }
    return $count;
}

// Cron: poll Gmail for new numbers, then re-check anything not yet delivered (emails only on change).
function wcfh_dhl_run() {
    if ( ! wcfh_dhl_acquire_lock() ) {
        return new WP_Error( 'wcfh_dhl_busy', 'A Casa email check is already running. Please try again shortly.' );
    }
    $result = wcfh_dhl_has_gmail_credentials() ? wcfh_dhl_poll_mailbox() : 0;
    if ( is_wp_error( $result ) ) {
        wcfh_dhl_release_lock();
        return $result;
    }
    $linked    = 0;
    $details   = array();
    $unmatched = array();
    $tracked   = (array) get_option( 'wcfh_dhl_tracked', array() );
    wcfh_dhl_reconcile_duplicate_temporary_orders( $tracked );
    foreach ( $tracked as $number => $row ) {
        if ( ! empty( $row['unlinked_order_id'] ) ) {
            continue;
        }
        $placeholder_id = absint( $row['temporary_order_id'] ?? 0 );
        $placeholder    = $placeholder_id ? wc_get_order( $placeholder_id ) : null;
        if ( $placeholder && ( is_a( $placeholder, 'WC_Order_Refund' ) || ! $placeholder->get_meta( '_wcfh_temporary_casa_shipment' ) ) ) {
            $placeholder = null;
        }
        $po = trim( (string) ( $row['po'] ?? '' ) );
        if ( '' === $po && $placeholder ) {
            $placeholder_po = trim( (string) $placeholder->get_meta( '_casafan_po_number' ) );
            $po = preg_match( '/^\d{3,8}$/', $placeholder_po )
                ? $placeholder_po
                : wcfh_dhl_extract_po( $placeholder_po );
            if ( '' !== $po ) {
                $tracked[ $number ]['po'] = $po;
            }
        }
        if ( ! empty( $row['linked'] ) && ! $placeholder ) {
            continue;
        }
        if ( 'gmail' !== ( $row['source'] ?? '' ) && ! $placeholder ) {
            continue;
        }
        $invoice = $placeholder ? trim( (string) $placeholder->get_meta( '_wcfh_casa_invoice' ) ) : trim( (string) ( $row['invoice'] ?? '' ) );
        $real_candidates = '' !== $po || '' !== $invoice
            ? wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice )
            : array();
        if ( count( $real_candidates ) > 1 ) {
            $details[] = $number . ' -> PO/invoice matches multiple WooCommerce orders; left unchanged';
            $unmatched[] = '' !== $po ? $po : 'invoice ' . $invoice;
            continue;
        }
        $matched_orders = 1 === count( $real_candidates ) ? $real_candidates : array();
        $known_waybill = $placeholder ? trim( (string) $placeholder->get_meta( '_wcfh_dhl_waybill' ) ) : trim( (string) ( $row['waybill'] ?? '' ) );
        $link_rejections = array();
        $linked_order_ids = ! empty( $matched_orders )
            ? wcfh_dhl_link_orders( (string) $number, $po, $invoice, $matched_orders, $known_waybill, $link_rejections )
            : array();
        if ( ! empty( $linked_order_ids ) ) {
            if ( '' !== $invoice ) {
                foreach ( $matched_orders as $matched_order ) {
                    if (
                        in_array( $matched_order->get_id(), $linked_order_ids, true )
                        && '' === trim( (string) $matched_order->get_meta( '_wcfh_casa_invoice' ) )
                    ) {
                        $matched_order->update_meta_data( '_wcfh_casa_invoice', $invoice );
                        $matched_order->save();
                    }
                }
            }
            if ( $placeholder ) {
                foreach ( $matched_orders as $matched_order ) {
                    if ( ! in_array( $matched_order->get_id(), $linked_order_ids, true ) ) {
                        continue;
                    }
                    if ( '' !== $invoice && '' === trim( (string) $matched_order->get_meta( '_wcfh_casa_invoice' ) ) ) {
                        $matched_order->update_meta_data( '_wcfh_casa_invoice', $invoice );
                    }
                    wcfh_dhl_transfer_newer_delivery_state( $matched_order, $placeholder );
                    foreach ( array(
                        '_wcfh_dhl_ship_date',
                        '_wcfh_dhl_manually_linked',
                        '_wcfh_casa_invoice',
                        '_casafan_po_number',
                        '_xero_invoice_number',
                    ) as $transfer_key ) {
                        if ( '' !== trim( (string) $matched_order->get_meta( $transfer_key ) ) ) {
                            continue;
                        }
                        $transfer_value = trim( (string) $placeholder->get_meta( $transfer_key ) );
                        if ( '' !== $transfer_value ) {
                            $matched_order->update_meta_data( $transfer_key, $transfer_value );
                        }
                    }
                    $matched_order->save();
                }
            }
            $tracked[ $number ]['linked'] = true;
            unset( $tracked[ $number ]['temporary_order_id'] );
            unset( $tracked[ $number ]['linked_order_id'] );
            if ( 1 === count( $linked_order_ids ) ) {
                $tracked[ $number ]['linked_order_id'] = $linked_order_ids[0];
            }
            $linked += count( $linked_order_ids );
            if ( $placeholder_id ) {
                if ( $placeholder && 'cancelled' !== $placeholder->get_status() ) {
                    $placeholder->update_status( 'cancelled', 'Matching Henley Fan order linked from CasaFan tracking email.' );
                    $placeholder->save();
                }
            }
        } elseif ( 1 === count( $real_candidates ) ) {
            $details[] = $number . ' -> matched WooCommerce order could not accept the DHL identifiers: '
                . ( $link_rejections ? implode( '; ', $link_rejections ) : 'unknown metadata conflict' )
                . '; no NOORDER row created';
            $unmatched[] = '' !== $po ? $po : 'invoice ' . $invoice;
            continue;
        } elseif ( 'gmail' === ( $row['source'] ?? '' ) || $placeholder ) {
            $placeholder = wcfh_dhl_unmatched_placeholder( (string) $number, $row );
            if ( $placeholder ) {
                if ( $placeholder->get_meta( '_wcfh_virtual_noorder' ) ) {
                    $tracked[ $number ]['noorder_reference'] = $placeholder->get_meta( '_wcfh_temporary_order_reference' );
                    unset( $tracked[ $number ]['temporary_order_id'] );
                } else {
                    $tracked[ $number ]['temporary_order_id'] = $placeholder->get_id();
                }
            }
            $unmatched[] = '' !== $po ? $po : 'unknown for DHL ' . $number;
        }
    }
    wcfh_dhl_reconcile_duplicate_temporary_orders( $tracked );
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    $pending = (array) get_option( 'wcfh_dhl_pending_pi', array() );
    $pi_done = 0;
    foreach ( $pending as $po => $proforma ) {
        $po = (string) $po;
        if ( wcfh_dhl_link_proforma( $po, (string) $proforma ) ) {
            unset( $pending[ $po ] );
            $pi_done++;
        } else {
            $unmatched[] = $po;
        }
    }
    update_option( 'wcfh_dhl_pending_pi', $pending, false );
    $pending = (array) get_option( 'wcfh_dhl_pending_inv', array() );
    $inv_done = 0;
    foreach ( $pending as $po => $invoice ) {
        $po = (string) $po;
        if ( wcfh_dhl_link_invoice( $po, (string) $invoice ) ) {
            unset( $pending[ $po ] );
            $inv_done++;
        } else {
            $unmatched[] = $po;
        }
    }
    update_option( 'wcfh_dhl_pending_inv', $pending, false );
    wcfh_dhl_rematch_temporary_rows( $tracked );
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    $summary = $linked . ' order(s) marked DHL shipped, ' . $pi_done . ' marked PI Order Confirmed, ' . $inv_done . ' Casa invoice(s) saved.';
    // Only mention problems once; anything already reported on an earlier check is not repeated.
    $reported = (array) get_option( 'wcfh_dhl_reported', array() );
    $nopo     = array_diff( (array) get_option( 'wcfh_dhl_inv_nopo', array() ), $reported );
    if ( $nopo ) {
        $summary .= ' No PO found in Casa invoice(s) ' . implode( ', ', $nopo ) . '.';
    }
    $unmatched = array_diff( array_unique( $unmatched ), $reported );
    if ( $unmatched ) {
        $summary .= ' No order with Casafan PO ' . implode( ', ', $unmatched ) . ' yet.';
    }
    update_option( 'wcfh_dhl_reported', array_slice( array_values( array_unique( array_merge( $reported, $nopo, $unmatched ) ) ), -200 ), false );
    foreach ( (array) ( $GLOBALS['wcfh_dhl_found'] ?? array() ) as $found ) {
        $order_nos = array();
        if ( '' !== $found[1] ) {
            foreach ( wcfh_dhl_find_orders_by_po( $found[1] ) as $o ) {
                $order_nos[] = '#' . $o->get_order_number();
            }
        }
        $details[] = $found[0] . ' (PO ' . ( '' !== $found[1] ? $found[1] : 'not found' ) . ') -> ' . ( $order_nos ? 'order ' . implode( ', ', $order_nos ) : 'no matching order' );
    }
    if ( ! empty( $details ) ) {
        $summary .= ' Found: ' . implode( '; ', $details ) . '.';
    }
    update_option( 'wcfh_dhl_last_summary', $summary, false );
    foreach ( (array) get_option( 'wcfh_dhl_tracked', array() ) as $number => $row ) {
        if ( ! empty( $row['unlinked_order_id'] ) ) {
            continue;
        }
        $age = time() - (int) ( $row['added'] ?? 0 );
        $needs_waybill_recheck = ! empty( $row['waybill_recheck'] );
        if (
            $needs_waybill_recheck
            || (
                empty( $row['delivered'] )
                && $age < 60 * DAY_IN_SECONDS
                && time() - (int) ( $row['checked'] ?? 0 ) > 20 * MINUTE_IN_SECONDS
            )
        ) {
            wcfh_dhl_track( (string) $number, $row['source'] ?? 'manual', false, (string) ( $row['waybill'] ?? '' ) );
        }
    }
    wcfh_dhl_release_lock();
    if (
        wcfh_dhl_has_gmail_credentials()
        && (string) get_option( 'wcfh_dhl_waybill_link_migration_done', '' ) !== '4'
        && ! wp_next_scheduled( 'wcfh_dhl_waybill_migration_background' )
    ) {
        wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'wcfh_dhl_waybill_migration_background' );
    }
    return $result;
}

add_action( 'wcfh_dhl_waybill_migration_background', function () {
    if ( ! wcfh_dhl_has_gmail_credentials() || (string) get_option( 'wcfh_dhl_waybill_link_migration_done', '' ) === '4' ) {
        return;
    }
    wcfh_dhl_run();
} );

add_action( 'admin_init', function () {
    if (
        wcfh_dhl_has_gmail_credentials()
        && (string) get_option( 'wcfh_dhl_waybill_link_migration_done', '' ) !== '4'
        && ! wp_next_scheduled( 'wcfh_dhl_waybill_migration_background' )
    ) {
        wp_schedule_single_event( time() + 30, 'wcfh_dhl_waybill_migration_background' );
    }
    if (
        wcfh_dhl_has_gmail_credentials()
        && ! (bool) get_option( 'wcfh_dhl_notification_placeholders_v8', false )
        && (int) get_option( 'wcfh_dhl_notification_recovery_attempts', 0 ) <= 3
        && ! wp_next_scheduled( 'wcfh_dhl_notification_recovery_background' )
    ) {
        wp_schedule_single_event( time() + 60, 'wcfh_dhl_notification_recovery_background' );
    }
}, 20 );

// Hourly, but only runs Mon-Fri 08:00-18:00 (site time); the Check button works any time.
add_action( 'admin_init', function () {
    if ( 'hourly' !== wp_get_schedule( 'wcfh_dhl_cron' ) ) {
        wp_clear_scheduled_hook( 'wcfh_dhl_cron' );
        wp_schedule_event( time() + 60, 'hourly', 'wcfh_dhl_cron' );
    }
} );
add_action( 'wcfh_dhl_cron', function () {
    $day  = (int) wp_date( 'N' );
    $hour = (int) wp_date( 'G' );
    if ( $day <= 5 && $hour >= 8 && $hour < 18 ) {
        $result = wcfh_dhl_run();
        if ( is_wp_error( $result ) || (int) $result > 0 ) {
            wcfh_dhl_log_history( 'Casa emails, hourly', is_wp_error( $result ) ? 'Gmail error: ' . $result->get_error_message() : 'New tracking emails found: ' . (int) $result . '. ' . get_option( 'wcfh_dhl_last_summary', '' ) );
        }
    }
} );

// ---- DHL notification emails (delivery day) ----

// Reads a delivery date (Y-m-d) from a DHL notification.
function wcfh_dhl_notification_date( $subject, $text, $sent_ts, &$confirmed_delivered = null ) {
    $content = $subject . ' . ' . $text;
    $content = preg_replace( '/<[^>]+>/u', ' ', $content );
    $text = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = trim( preg_replace( '/[\s\x{00a0}\x{2007}\x{202f}]+/u', ' ', $text ) );
    $confirmed_delivered = (bool) preg_match(
        '/\b(?:has\s+been|was|is)\s+delivered\b|\bshipment\s+(?:has\s+been|was|is)\s+delivered\b|\bdelivery\s+(?:was\s+)?completed\b/i',
        $text
    );
    // Prefer DHL's explicit estimated-delivery phrase over dates elsewhere in the email.
    $date_text = $text;
    if ( preg_match( '/(?:was\s+)?delivered\s+on\s+(.{0,80})/i', $text, $on ) ) {
        $date_text = $on[1];
    } elseif ( preg_match( '/(?:estimated\s+)?(?:for\s+)?delivery\s+on\s+(.{0,80})/i', $text, $on ) ) {
        $date_text = $on[1];
    }
    $months = 'Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?';
    $parse_month_date = function ( $day, $month, $year, $sent_ts ) use ( $confirmed_delivered ) {
        $year_was_empty = '' === $year;
        $month_numbers = array(
            'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
            'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8,
            'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        );
        $month_number = $month_numbers[ strtolower( substr( $month, 0, 3 ) ) ] ?? 0;
        $day = (int) $day;
        if ( $year_was_empty ) {
            $year = (int) wp_date( 'Y', $sent_ts );
            $sent_date = ( new DateTimeImmutable( '@' . $sent_ts ) )->setTimezone( wp_timezone() );
            if ( $confirmed_delivered ) {
                if (
                    ( $month_number * 100 + $day )
                    > ( (int) $sent_date->format( 'm' ) * 100 + (int) $sent_date->format( 'd' ) )
                ) {
                    $year--;
                }
            } else {
                $cutoff = $sent_date->modify( '-31 days' );
                if (
                    (int) $cutoff->format( 'Y' ) === $year
                    && ( $month_number * 100 + $day ) < ( (int) $cutoff->format( 'm' ) * 100 + (int) $cutoff->format( 'd' ) )
                ) {
                    $year++;
                }
            }
        } else {
            $year = (int) $year;
        }
        if ( ! checkdate( $month_number, $day, $year ) ) {
            return $confirmed_delivered ? wp_date( 'Y-m-d', $sent_ts ) : '';
        }
        try {
            $candidate = new DateTimeImmutable(
                sprintf( '%04d-%02d-%02d 12:00:00', $year, $month_number, $day ),
                wp_timezone()
            );
        } catch ( Exception $e ) {
            return $confirmed_delivered ? wp_date( 'Y-m-d', $sent_ts ) : '';
        }
        return $candidate->format( 'Y-m-d' );
    };
    if ( preg_match( '/\b(?:Mon(?:day)?|Tue(?:sday)?|Wed(?:nesday)?|Thu(?:rsday)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?)?,?\s*(\d{1,2})(?:st|nd|rd|th)?\s+(' . $months . ')\b(?:,?\s+(\d{4}))?/i', $date_text, $m ) ) {
        return $parse_month_date( $m[1], $m[2], $m[3] ?? '', $sent_ts );
    }
    if ( preg_match( '/\b(?:Mon(?:day)?|Tue(?:sday)?|Wed(?:nesday)?|Thu(?:rsday)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?)?,?\s*(' . $months . ')\s+(\d{1,2})(?:st|nd|rd|th)?\b(?:,?\s+(\d{4}))?/i', $date_text, $m ) ) {
        return $parse_month_date( $m[2], $m[1], $m[3] ?? '', $sent_ts );
    }
    if ( preg_match( '/\b(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})\b/', $date_text, $m ) ) {
        if ( checkdate( (int) $m[2], (int) $m[1], (int) $m[3] ) ) {
            return sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
        }
    }
    if ( preg_match( '/\b(\d{4})-(\d{2})-(\d{2})\b/', $date_text, $m ) ) {
        $ts = strtotime( $m[1] . '-' . $m[2] . '-' . $m[3] );
        if ( false !== $ts && date( 'Y-m-d', $ts ) === $m[0] ) {
            return $m[0];
        }
    }
    if (
        ! $confirmed_delivered
        && ( preg_match( '/\btoday\b/i', $subject ) || preg_match( '/deliver\w*[^.]{0,40}\btoday\b|\btoday\b[^.]{0,40}deliver/i', $text ) )
    ) {
        return wp_date( 'Y-m-d', $sent_ts );
    }
    return $confirmed_delivered ? wp_date( 'Y-m-d', $sent_ts ) : '';
}

function wcfh_dhl_notification_numbers( $subject, $text ) {
    $content = wp_strip_all_tags( $subject . ' ' . $text );
    $numbers = array();
    if ( preg_match_all( '/(?:Waybill|Piece|Tracking)\s*(?:No\.?|number|code)?\s*:?\s*([A-Z]{2}\d{9}[A-Z]{2}|\d{8,20})/i', $content, $matches ) ) {
        foreach ( $matches[1] as $candidate ) {
            $candidate = preg_replace( '/[^A-Za-z0-9]/', '', $candidate );
            if ( strlen( $candidate ) >= 8 && strlen( $candidate ) <= 20 ) {
                $numbers = array_merge( $numbers, wcfh_dhl_identifier_variants( $candidate ) );
            }
        }
    }
    $extracted = wcfh_dhl_extract_number( $content );
    if ( '' !== $extracted ) {
        $numbers = array_merge( $numbers, wcfh_dhl_identifier_variants( $extracted ) );
    }
    foreach ( wcfh_dhl_notification_waybills( $subject, $text ) as $waybill ) {
        $numbers = array_merge( $numbers, wcfh_dhl_identifier_variants( $waybill ) );
    }
    return array_values( array_unique( $numbers ) );
}

function wcfh_dhl_notification_waybills( $subject, $text ) {
    $content = wp_strip_all_tags( $subject . ' ' . $text );
    $waybills = array();
    if ( preg_match_all( '/Waybill\s*(?:No\.?|number)?\s*:?\s*(\d{8,12})/i', $content, $matches ) ) {
        foreach ( $matches[1] as $candidate ) {
            $waybills = array_merge( $waybills, wcfh_dhl_identifier_variants( $candidate ) );
        }
    }
    return array_values( array_unique( array_filter( $waybills, function ( $waybill ) {
        return strlen( $waybill ) <= 12;
    } ) ) );
}

function wcfh_dhl_resolve_tracking_number( $notification_numbers, &$tracked, &$known_identifiers, &$unlinked = false ) {
    $notification_numbers = array_values( array_unique( array_map( 'strval', (array) $notification_numbers ) ) );
    $known_identifiers = $notification_numbers;
    $unlinked = false;
    foreach ( $tracked as $tracking => $row ) {
        $ignored = array_merge( array( (string) $tracking ), (array) ( $row['unlinked_aliases'] ?? array() ) );
        if ( ! empty( $row['unlinked_order_id'] ) && array_intersect( $notification_numbers, $ignored ) ) {
            $known_identifiers = array_values( array_unique( array_merge( $known_identifiers, $ignored ) ) );
            $unlinked = true;
            return (string) $tracking;
        }
    }
    foreach ( $notification_numbers as $notification_number ) {
        $candidate = preg_replace( '/[^A-Za-z0-9]/', '', (string) $notification_number );
        if ( ! ctype_digit( $candidate ) || strlen( $candidate ) < 8 || strlen( $candidate ) > 12 ) {
            continue;
        }
        $lookup = wcfh_dhl_lookup( $candidate, false );
        if ( empty( $lookup['found'] ) ) {
            continue;
        }
        $canonical_piece = wcfh_dhl_lookup_unique_piece( $lookup );
        if ( '' === $canonical_piece ) {
            continue;
        }
        $known_identifiers = array_values( array_unique( array_merge(
            $known_identifiers,
            array( $canonical_piece, $candidate ),
            (array) ( $lookup['identifiers'] ?? array() ),
            (array) ( $lookup['pieces'] ?? array() )
        ) ) );
        return (string) $canonical_piece;
    }
    foreach ( $tracked as $tracking => $row ) {
        if ( ! empty( $row['unlinked_order_id'] ) ) {
            continue;
        }
        $aliases = (array) ( $row['aliases'] ?? array() );
        if ( array_intersect( $notification_numbers, $aliases ) ) {
            $known_identifiers = array_values( array_unique( array_merge( $known_identifiers, $aliases, array( (string) $tracking ) ) ) );
            return (string) $tracking;
        }
    }
    // Existing shipments predate alias storage. Ask DHL for the identifiers of each recent
    // canonical Piece once so a short Waybill email can be linked during the v2 recovery pass.
    foreach ( $tracked as $tracking => &$row ) {
        if (
            ! empty( $row['unlinked_order_id'] )
            || (
            ( 'gmail' !== ( $row['source'] ?? '' ) && empty( $row['linked'] ) )
            || ! empty( $row['aliases'] )
            || time() - (int) ( $row['added'] ?? 0 ) > 60 * DAY_IN_SECONDS
            )
        ) {
            continue;
        }
        $lookup = wcfh_dhl_lookup( (string) $tracking );
        if ( empty( $lookup['found'] ) ) {
            continue;
        }
        $row['aliases'] = array_values( array_unique( array_merge(
            (array) ( $row['aliases'] ?? array() ),
            array_values( array_diff( (array) ( $lookup['identifiers'] ?? array() ), array( (string) $tracking ) ) )
        ) ) );
        if ( array_intersect( $notification_numbers, $row['aliases'] ) ) {
            $known_identifiers = array_values( array_unique( array_merge(
                $known_identifiers,
                $row['aliases'],
                array( (string) $tracking )
            ) ) );
            unset( $row );
            return (string) $tracking;
        }
    }
    unset( $row );

    foreach ( $notification_numbers as $number ) {
        $lookup = wcfh_dhl_lookup( $number );
        if ( is_wp_error( $lookup ) || empty( $lookup['found'] ) ) {
            continue;
        }
        $candidates = array_values( array_unique( array_merge( $notification_numbers, (array) ( $lookup['identifiers'] ?? array() ) ) ) );
        $known_identifiers = array_values( array_unique( array_merge( $known_identifiers, $candidates ) ) );
        foreach ( $tracked as $tracking => &$row ) {
            if ( ! empty( $row['unlinked_order_id'] ) ) {
                $ignored = array_values( array_unique( array_merge( array( (string) $tracking ), (array) ( $row['unlinked_aliases'] ?? array() ) ) ) );
                if ( array_intersect( $candidates, $ignored ) ) {
                    $known_identifiers = array_values( array_unique( array_merge( $known_identifiers, $ignored ) ) );
                    $unlinked = true;
                    unset( $row );
                    return (string) $tracking;
                }
                continue;
            }
            $known = array_merge( array( (string) $tracking ), (array) ( $row['aliases'] ?? array() ) );
            if ( array_intersect( $candidates, $known ) ) {
                $row['aliases'] = array_values( array_unique( array_merge( (array) ( $row['aliases'] ?? array() ), array_diff( $candidates, array( (string) $tracking ) ) ) ) );
                $known_identifiers = array_values( array_unique( array_merge( $known_identifiers, $row['aliases'] ) ) );
                unset( $row );
                return (string) $tracking;
            }
        }
        unset( $row );
    }
    foreach ( $notification_numbers as $candidate ) {
        if ( isset( $tracked[ $candidate ] ) && empty( $tracked[ $candidate ]['unlinked_order_id'] ) && ( 'gmail' === ( $tracked[ $candidate ]['source'] ?? '' ) || ! empty( $tracked[ $candidate ]['linked'] ) ) ) {
            return $candidate;
        }
    }
    foreach ( $notification_numbers as $candidate ) {
        if ( isset( $tracked[ $candidate ] ) && empty( $tracked[ $candidate ]['unlinked_order_id'] ) ) {
            return $candidate;
        }
    }
    return '';
}

function wcfh_dhl_find_orders_by_identifiers( $identifiers, $include_trash = false ) {
    $statuses = array_keys( wc_get_order_statuses() );
    if ( $include_trash ) {
        $statuses[] = 'trash';
    }
    $orders = array();
    foreach ( array_values( array_unique( array_map( 'strval', (array) $identifiers ) ) ) as $identifier ) {
        foreach ( array( '_wcfh_dhl_tracking', '_wcfh_dhl_waybill' ) as $key ) {
            $page = 1;
            do {
                $matches = wc_get_orders( array(
                    'type'       => 'shop_order',
                    'status'     => $statuses,
                    'limit'      => 100,
                    'page'       => $page,
                    'meta_key'   => $key,
                    'meta_value' => $identifier,
                ) );
                foreach ( (array) $matches as $order ) {
                    if ( ! is_a( $order, 'WC_Order_Refund' ) ) {
                        $orders[ $order->get_id() ] = $order;
                    }
                }
                $page++;
            } while ( count( (array) $matches ) === 100 );
        }
        $page = 1;
        do {
            $alias_matches = wc_get_orders( array(
                'type'         => 'shop_order',
                'status'         => $statuses,
                'limit'        => 100,
                'page'         => $page,
                'meta_key'     => '_wcfh_dhl_aliases',
                'meta_value'   => $identifier,
                'meta_compare' => 'LIKE',
            ) );
            foreach ( (array) $alias_matches as $order ) {
                if ( ! is_a( $order, 'WC_Order_Refund' ) ) {
                    $orders[ $order->get_id() ] = $order;
                }
            }
            $page++;
        } while ( count( (array) $alias_matches ) === 100 );
    }
    return array_values( array_filter( $orders, function ( $order ) use ( $identifiers ) {
        $known = array_merge(
            array( trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) ), trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) ) ),
            (array) $order->get_meta( '_wcfh_dhl_aliases' )
        );
        return (bool) array_intersect( (array) $identifiers, array_filter( $known ) );
    } ) );
}

function wcfh_dhl_find_orders_by_exact_waybills( $waybills, $tracked_override = null ) {
    $waybill_keys = array_values( array_unique( array_filter( array_map(
        'wcfh_dhl_identifier_key',
        (array) $waybills
    ) ) ) );
    if ( empty( $waybill_keys ) ) {
        return array();
    }
    $orders = array();
    foreach ( wcfh_dhl_find_orders_by_identifiers( (array) $waybills ) as $candidate ) {
        if ( in_array( (string) $candidate->get_status(), array( 'cancelled', 'trash' ), true ) ) {
            continue;
        }
        $candidate_keys = array_values( array_unique( array_filter( array_map(
            'wcfh_dhl_identifier_key',
            array( (string) $candidate->get_meta( '_wcfh_dhl_waybill' ) )
        ) ) ) );
        foreach ( (array) $candidate->get_meta( '_wcfh_dhl_split_deliveries' ) as $split_delivery ) {
            $candidate_keys[] = wcfh_dhl_identifier_key( (string) ( $split_delivery['waybill'] ?? '' ) );
        }
        if ( array_intersect( $waybill_keys, array_filter( $candidate_keys ) ) ) {
            $orders[ $candidate->get_id() ] = $candidate;
        }
    }
    $tracked = is_array( $tracked_override )
        ? $tracked_override
        : (array) get_option( 'wcfh_dhl_tracked', array() );
    foreach ( $tracked as $number => $row ) {
        if ( ! in_array( wcfh_dhl_identifier_key( (string) ( $row['waybill'] ?? '' ) ), $waybill_keys, true ) ) {
            continue;
        }
        foreach ( wcfh_dhl_active_tracked_row_owners( $row, (string) $number ) as $owner ) {
            $orders[ $owner->get_id() ] = $owner;
        }
    }
    return array_values( $orders );
}

function wcfh_dhl_test_linkage_rows( $limit = 8 ) {
    $orders = wc_get_orders( array(
        'type'       => 'shop_order',
        'status'     => array( 'processing' ),
        'limit'      => max( 1, min( 50, (int) $limit ) ),
        'orderby'    => 'date',
        'order'      => 'DESC',
        'meta_key'   => '_wcfh_temporary_casa_shipment',
        'meta_value' => '1',
    ) );
    $rows = array();
    foreach ( (array) $orders as $order ) {
        if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
            continue;
        }
        $tracking = preg_replace( '/[^A-Za-z0-9]/', '', trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) ) );
        if ( '' === $tracking ) {
            continue;
        }
        $info = wcfh_dhl_lookup( $tracking, false );
        $public_retryable = false;
        $public_attempts  = array();
        $public_waybill   = wcfh_dhl_waybill_from_tracking_url( $tracking, '', $public_retryable, $public_attempts, 4 );
        $candidate_ids = array_values( array_unique( array_filter( array_merge(
            (array) ( $info['identifiers'] ?? array() ),
            (array) ( $info['pieces'] ?? array() ),
            (array) ( $info['waybills'] ?? array() )
        ), function ( $identifier ) use ( $tracking ) {
            $identifier = (string) $identifier;
            return preg_match( '/^\d{8,12}$/', $identifier )
                && wcfh_dhl_identifier_key( $identifier ) !== wcfh_dhl_identifier_key( $tracking );
        } ) ) );
        $candidate_results = array();
        foreach ( array_slice( $candidate_ids, 0, 5 ) as $candidate ) {
            $reverse = wcfh_dhl_lookup( (string) $candidate, false );
            $candidate_results[] = array(
                'number'    => (string) $candidate,
                'found'     => ! empty( $reverse['found'] ),
                'confirmed' => ! empty( $reverse['found'] ) && wcfh_dhl_lookup_matches_tracking( $tracking, $reverse ),
                'error'     => (string) ( $reverse['error'] ?? '' ),
            );
        }
        $rows[] = array(
            'order_id'          => $order->get_id(),
            'order_number'      => $order->get_order_number(),
            'tracking'          => $tracking,
            'stored_waybill'    => trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) ),
            'lookup_found'      => ! empty( $info['found'] ),
            'lookup_status'     => (string) ( $info['status'] ?? '' ),
            'lookup_error'      => (string) ( $info['error'] ?? '' ),
            'identifiers'       => array_slice( array_values( array_unique( array_filter( (array) ( $info['identifiers'] ?? array() ) ) ) ), 0, 10 ),
            'candidate_results' => $candidate_results,
            'public_waybill'    => $public_waybill,
            'public_attempts'   => $public_attempts,
            'public_retryable'  => $public_retryable,
        );
    }
    return array(
        'ran_at' => time(),
        'rows'   => $rows,
    );
}

function wcfh_dhl_linkage_test_html() {
    $test = (array) get_option( 'wcfh_dhl_last_linkage_test', array() );
    if ( empty( $test['ran_at'] ) ) {
        return '';
    }
    $rows_html = '';
    foreach ( (array) $test['rows'] as $row ) {
        $candidate_parts = array();
        foreach ( (array) ( $row['candidate_results'] ?? array() ) as $candidate ) {
            $label = $candidate['confirmed'] ? 'confirmed' : ( $candidate['found'] ? 'not linked back' : 'no result' );
            if ( '' !== (string) ( $candidate['error'] ?? '' ) ) {
                $label .= ': ' . $candidate['error'];
            }
            $candidate_parts[] = esc_html( $candidate['number'] ) . ' — ' . esc_html( $label );
        }
        $rows_html .= '<tr>'
            . '<td><a href="' . esc_url( admin_url( 'post.php?post=' . absint( $row['order_id'] ) . '&action=edit' ) ) . '">' . esc_html( $row['order_number'] ) . '</a></td>'
            . '<td><code>' . esc_html( $row['tracking'] ) . '</code></td>'
            . '<td>' . esc_html( $row['stored_waybill'] ?: 'None stored' ) . '</td>'
            . '<td>' . ( $row['lookup_found'] ? '<strong style="color:#1e7e34;">Found</strong>' : '<strong style="color:#b32d2e;">No result</strong>' ) . '<br>' . esc_html( $row['lookup_status'] ?: $row['lookup_error'] ?: 'No detail returned' ) . '</td>'
            . '<td>' . ( $candidate_parts ? implode( '<br>', $candidate_parts ) : '<strong style="color:#b32d2e;">No short identifiers returned by DHL</strong>' ) . '<br><span style="color:#646970;">API identifiers: ' . esc_html( implode( ', ', (array) $row['identifiers'] ) ?: 'none' ) . '</span></td>'
            . '<td>'
            . ( ! empty( $row['public_waybill'] )
                ? '<strong style="color:#1e7e34;">Found ' . esc_html( $row['public_waybill'] ) . '</strong>'
                : '<strong style="color:#b32d2e;">No public waybill</strong>' )
            . '<br>';
        foreach ( (array) ( $row['public_attempts'] ?? array() ) as $public_attempt ) {
            $rows_html .= esc_html( ( $public_attempt['http_code'] ? 'HTTP ' . $public_attempt['http_code'] : 'Request failed' ) . ' — ' . ( $public_attempt['url'] ?? '' ) );
            if ( ! empty( $public_attempt['http_error'] ) ) {
                $rows_html .= '<br><span style="color:#b32d2e;">' . esc_html( $public_attempt['http_error'] ) . '</span>';
            }
            $rows_html .= '<br><span style="color:#646970;">'
                . ( ! empty( $public_attempt['track_form_seen'] ) ? 'Track form seen; ' : 'Track form not seen; ' )
                . ( ! empty( $public_attempt['submitted_piece_confirmed'] ) ? 'submitted piece confirmed; ' : 'submitted piece not confirmed; ' )
                . ( ! empty( $public_attempt['abroad_seen'] ) ? 'abroad control seen; ' : 'abroad control not seen; ' )
                . ( ! empty( $public_attempt['waybill'] ) ? 'result: ' . esc_html( $public_attempt['waybill'] ) . '; ' : 'result: no waybill; ' )
                . 'effective URL: ' . esc_html( $public_attempt['effective_url'] ?? '' )
                . '</span><br>';
            if ( ! empty( $public_attempt['diagnosis'] ) ) {
                $rows_html .= '<strong style="color:#b32d2e;">Diagnosis: ' . esc_html( $public_attempt['diagnosis'] ) . '</strong><br>';
            }
            $response = (array) ( $public_attempt['response'] ?? array() );
            $hops = (array) ( $response['hops'] ?? array() );
            foreach ( array_slice( $hops, 0, max( 0, count( $hops ) - 1 ) ) as $hop_index => $hop ) {
                $rows_html .= '<span style="color:#646970;">Redirect hop ' . (int) ( $hop_index + 1 )
                    . ': ' . esc_html( $hop['content_type'] ?? 'unknown type' )
                    . '; ' . number_format_i18n( (int) ( $hop['body_length'] ?? 0 ) ) . ' bytes'
                    . ( ! empty( $hop['body_preview'] ) ? '; text: ' . esc_html( $hop['body_preview'] ) : '; no readable body' )
                    . '</span><br>';
            }
            $rows_html .= '<span style="color:#646970;">Response: '
                . esc_html( $response['content_type'] ?? 'unknown type' )
                . '; ' . number_format_i18n( (int) ( $response['body_length'] ?? 0 ) ) . ' bytes'
                . ( ! empty( $response['body_preview'] ) ? '; text: ' . esc_html( $response['body_preview'] ) : '; no readable body' )
                . '</span><br>';
            if ( ! empty( $response['script_sources'] ) ) {
                $rows_html .= '<span style="color:#646970;overflow-wrap:anywhere;">Scripts: '
                    . esc_html( implode( ', ', array_map( 'strval', $response['script_sources'] ) ) )
                    . '</span><br>';
            }
            if ( ! empty( $public_attempt['followup_url'] ) ) {
                $rows_html .= '<span style="color:#646970;">Follow-up: '
                    . ( ! empty( $public_attempt['followup_code'] ) ? 'HTTP ' . (int) $public_attempt['followup_code'] : 'request failed' )
                    . ' — ' . esc_html( $public_attempt['followup_url'] );
                if ( ! empty( $public_attempt['followup_error'] ) ) {
                    $rows_html .= ' — ' . esc_html( $public_attempt['followup_error'] );
                }
                if ( ! empty( $public_attempt['followup_effective_url'] ) ) {
                    $rows_html .= ' — effective: ' . esc_html( $public_attempt['followup_effective_url'] );
                }
                $rows_html .= '</span><br>';
                $followup_response = (array) ( $public_attempt['followup_response'] ?? array() );
                foreach ( array_slice( (array) ( $followup_response['hops'] ?? array() ), 0, -1 ) as $hop_index => $hop ) {
                    $rows_html .= '<span style="color:#646970;">Follow-up redirect hop ' . (int) ( $hop_index + 1 )
                        . ': ' . esc_html( $hop['content_type'] ?? 'unknown type' )
                        . '; ' . number_format_i18n( (int) ( $hop['body_length'] ?? 0 ) ) . ' bytes'
                        . ( ! empty( $hop['body_preview'] ) ? '; text: ' . esc_html( $hop['body_preview'] ) : '; no readable body' )
                        . '</span><br>';
                }
                $rows_html .= '<span style="color:#646970;">Follow-up response: '
                    . esc_html( $followup_response['content_type'] ?? 'unknown type' )
                    . '; ' . number_format_i18n( (int) ( $followup_response['body_length'] ?? 0 ) ) . ' bytes'
                    . ( ! empty( $followup_response['body_preview'] ) ? '; text: ' . esc_html( $followup_response['body_preview'] ) : '; no readable body' )
                    . '</span><br>';
                if ( ! empty( $followup_response['script_sources'] ) ) {
                    $rows_html .= '<span style="color:#646970;overflow-wrap:anywhere;">Follow-up scripts: '
                        . esc_html( implode( ', ', array_map( 'strval', $followup_response['script_sources'] ) ) )
                        . '</span><br>';
                }
            }
        }
        $rows_html .= '</td>'
            . '</tr>';
    }
    $settings   = wcfh_dhl_settings();
    $auth_error = false;
    foreach ( (array) $test['rows'] as $row ) {
        if ( false !== strpos( (string) ( $row['lookup_error'] ?? '' ), 'HTTP 401' ) ) {
            $auth_error = true;
            break;
        }
    }
    $config_note = '<div style="margin:8px 0 10px;padding:10px 12px;border-left:4px solid #2271b1;background:#f0f6fc;">'
        . '<strong>DHL API configuration:</strong> mode ' . esc_html( $settings['api'] )
        . '; API key ' . ( '' !== trim( (string) $settings['api_key'] ) ? 'saved' : 'missing' );
    if ( 'parcel_de' === $settings['api'] ) {
        $config_note .= '; business login ' . ( '' !== trim( (string) $settings['appname'] ) ? 'saved' : 'missing' )
            . '; business password ' . ( '' !== trim( (string) $settings['app_password'] ) ? 'saved' : 'missing' )
            . '; recipient postcode ' . ( '' !== trim( (string) $settings['zip'] ) ? 'saved' : 'not set' );
    }
    $config_note .= '.</div>';
    if ( $auth_error ) {
        $config_note .= '<div style="margin:0 0 10px;padding:10px 12px;border-left:4px solid #d63638;background:#fcf0f1;">'
            . '<strong>The lookup did not run.</strong> DHL returned HTTP 401 Unauthorized for the Casa tracking numbers. '
            . 'Correct the saved DHL API key and the credentials required by the selected API mode in WooCommerce → DHL Tracker, then rerun this read-only test. '
            . 'Until a 401 is resolved, parsing or migration changes cannot retrieve a waybill.'
            . '</div>';
    }
    return '<div style="width:100%;max-width:100%;padding:10px 0 0;box-sizing:border-box;clear:both;">'
        . '<details open style="border:1px solid #c3c4c7;background:#fff;padding:8px 10px;">'
        . '<summary style="font-weight:600;cursor:pointer;">DHL tracking-to-waybill lookup test — '
        . esc_html( count( $test['rows'] ) ) . ' row(s), run ' . esc_html( wp_date( 'd M Y H:i:s', (int) $test['ran_at'] ) )
        . ' (read-only)</summary>'
        . '<p class="description">This test does not change orders or tracker data. “Confirmed” requires DHL to return the original 20-digit Casa piece when the short candidate is looked up.</p>'
        . $config_note
        . '<div style="width:100%;max-width:100%;overflow-x:auto;overflow-y:visible;-webkit-overflow-scrolling:touch;"><table class="widefat striped" style="width:100%;min-width:1500px;table-layout:fixed;"><thead><tr><th style="width:100px;">Order</th><th style="width:190px;">Casa tracking</th><th style="width:130px;">Stored waybill</th><th style="width:330px;">Private API lookup</th><th style="width:350px;">API candidates and reverse lookup</th><th style="width:450px;">Public DHL page submit test</th></tr></thead><tbody>'
        . ( $rows_html ? '' : '<tr><td colspan="6">No active processing temporary DHL shipment rows were found.</td></tr>' )
        . $rows_html
        . '</tbody></table></div></details></div>';
}

// ['today'|'later', label] for an order with a DHL delivery date today or in the future; null otherwise.
function wcfh_dhl_delivery_tag( $order ) {
    $date = (string) $order->get_meta( '_wcfh_dhl_delivery_date' );
    if ( '' === $date ) {
        $tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
        $resolved = wcfh_dhl_tracked_row_for_identifier( $tracking );
        $row      = (array) ( $resolved['row'] ?? array() );
        $date = (string) ( $row['delivery_date'] ?? '' );
    }
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
        return null;
    }
    $delivered = wcfh_dhl_order_is_delivered( $order );
    $today = wp_date( 'Y-m-d' );
    if ( $delivered ) {
        return array( $date === $today ? 'today' : 'delivered', 'Delivered ' . wp_date( 'd M Y', strtotime( $date . ' 12:00:00' ) ) );
    }
    if ( $date < $today ) {
        return array( 'unconfirmed', 'Delivery unconfirmed ' . wp_date( 'd M Y', strtotime( $date . ' 12:00:00' ) ) );
    }
    if ( $date === $today ) {
        return array( 'today', 'Delivery today' );
    }
    return array( 'later', 'Delivery on ' . wp_date( 'l jS', strtotime( $date . ' 12:00:00' ) ) );
}

function wcfh_dhl_order_is_delivered( $order ) {
    if ( $order->get_meta( '_wcfh_dhl_delivered' ) ) {
        return true;
    }
    $tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
    $resolved = wcfh_dhl_tracked_row_for_identifier( $tracking );
    return ! empty( $resolved['row']['delivered'] );
}

// Reads DHL's own notification emails and records the delivery day on the matching order. Returns a summary or WP_Error.
function wcfh_dhl_poll_notifications() {
    if ( ! wcfh_dhl_has_gmail_credentials() ) {
        return new WP_Error( 'wcfh_dhl', 'Gmail is not connected.' );
    }
    if ( ! wcfh_dhl_acquire_lock() ) {
        return new WP_Error( 'wcfh_dhl_busy', 'A Casa or DHL email check is already running. Please try again shortly.' );
    }
    $recover_unmatched = ! get_option( 'wcfh_dhl_notification_placeholders_v8', false );
    $retry_seen_dates = ! get_option( 'wcfh_dhl_notification_retry_dates_v1', false );
    $recover_seen_delivered = ! get_option( 'wcfh_dhl_notification_recover_delivered_v2', false );
    $recover_seen_text = ! get_option( 'wcfh_dhl_notification_recover_text_v1', false );
    $recover_seen_waybill = ! get_option( 'wcfh_dhl_notification_recover_waybill_v2', false );
    $seen = (array) get_option( 'wcfh_dhl_seen_notif', array() );
    $notification_query = $recover_unmatched || $recover_seen_delivered || $recover_seen_text || $recover_seen_waybill
        ? 'in:inbox newer_than:60d (from:dhl OR subject:"DHL On Demand")'
        : 'in:inbox newer_than:7d (from:dhl OR subject:"DHL On Demand")';
    $list = wcfh_dhl_gmail_get( '/messages?maxResults=50&q=' . rawurlencode( $notification_query ) );
    if ( is_wp_error( $list ) ) {
        wcfh_dhl_release_lock();
        return $list;
    }
    $messages = (array) ( $list['messages'] ?? array() );
    while ( ! empty( $list['nextPageToken'] ) ) {
        $list = wcfh_dhl_gmail_get( '/messages?maxResults=50&pageToken=' . rawurlencode( $list['nextPageToken'] ) . '&q=' . rawurlencode( $notification_query ) );
        if ( is_wp_error( $list ) ) {
            wcfh_dhl_release_lock();
            return $list;
        }
        $page_messages   = (array) ( $list['messages'] ?? array() );
        $messages        = array_merge( $messages, $page_messages );
    }
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    wcfh_dhl_reconcile_duplicate_temporary_orders( $tracked );
    $messages = array_reverse( $messages );
    $placeholder_failed = false;
    $lines   = array();
    $checked = 0;
    foreach ( $messages as $item ) {
        if (
            ! $recover_unmatched
            && ! $retry_seen_dates
            && ! $recover_seen_delivered
            && ! $recover_seen_text
            && ! $recover_seen_waybill
            && in_array( $item['id'], $seen, true )
        ) {
            continue;
        }
        $already_seen = in_array( $item['id'], $seen, true );
        $msg = wcfh_dhl_gmail_get( '/messages/' . rawurlencode( $item['id'] ) . '?format=full' );
        if ( is_wp_error( $msg ) ) {
            update_option( 'wcfh_dhl_tracked', $tracked, false );
            update_option( 'wcfh_dhl_seen_notif', array_slice( $seen, -200 ), false );
            wcfh_dhl_release_lock();
            return $msg;
        }
        if ( ! $already_seen ) {
            $seen[] = $item['id'];
        }
        $subject = wcfh_dhl_header( $msg, 'Subject' );
        $text    = wcfh_dhl_part_text( $msg['payload'] ?? array() );
        $snippet = trim( html_entity_decode( (string) ( $msg['snippet'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( '' !== $snippet && false === stripos( $text, $snippet ) ) {
            $text = trim( $text . ' ' . $snippet );
        }
        $notification_numbers = wcfh_dhl_notification_numbers( $subject, $text );
        $notification_waybills = wcfh_dhl_notification_waybills( $subject, $text );
        if ( empty( $notification_numbers ) ) {
            continue;
        }
        $resolved_identifiers = array();
        $tracking_unlinked = false;
        $number = wcfh_dhl_resolve_tracking_number( $notification_numbers, $tracked, $resolved_identifiers, $tracking_unlinked );
        $number = '' !== $number ? $number : $notification_numbers[0];
        $checked++;
        if ( $tracking_unlinked ) {
            $lines[] = implode( ', ', $notification_numbers ) . ' -> ignored because this DHL shipment was manually unlinked';
            continue;
        }
        if ( isset( $tracked[ $number ] ) && is_array( $tracked[ $number ] ) ) {
            if ( 1 === count( $notification_waybills ) ) {
                $tracked[ $number ]['waybill'] = $notification_waybills[0];
                unset( $tracked[ $number ]['waybill_ambiguous'] );
            } elseif ( count( $notification_waybills ) > 1 ) {
                unset( $tracked[ $number ]['waybill'] );
                $tracked[ $number ]['waybill_ambiguous'] = true;
            }
        }
        $sent_order = ! empty( $msg['internalDate'] ) ? (int) $msg['internalDate'] : 0;
        $sent = $sent_order > 0 ? (int) ( $sent_order / 1000 ) : time();
        $confirmed_delivered = false;
        $date = wcfh_dhl_notification_date( $subject, $text, $sent, $confirmed_delivered );
        if ( '' === $date ) {
            $seen = array_values( array_filter( $seen, function ( $seen_id ) use ( $item ) {
                return $seen_id !== $item['id'];
            } ) );
        }
        $identifiers = array_values( array_unique( array_merge( array( $number ), $notification_numbers, $resolved_identifiers ) ) );
        $orders = wcfh_dhl_find_orders_by_identifiers( $identifiers );
        $exact_waybill_orders = wcfh_dhl_find_orders_by_exact_waybills( $notification_waybills, $tracked );
        if ( 1 === count( $exact_waybill_orders ) ) {
            $orders = $exact_waybill_orders;
            $tracked_match = wcfh_dhl_tracked_row_for_identifier( $number, $tracked );
            if ( ! empty( $tracked_match['row'] ) ) {
                $tracked_match['row']['linked_order_id'] = (int) $exact_waybill_orders[0]->get_id();
                $tracked[ (string) $tracked_match['number'] ] = $tracked_match['row'];
            }
        }
        $identifier_temporary_orders = array_values( array_filter( $orders, function ( $order ) {
            return $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        if ( 1 === count( $identifier_temporary_orders ) ) {
            $identifier_temporary = $identifier_temporary_orders[0];
            $tracked_match = (array) ( wcfh_dhl_tracked_row_for_identifier( $number, $tracked )['row'] ?? array() );
            $match_po = wcfh_dhl_normalize_po_value( $tracked_match['po'] ?? '' );
            if ( '' === $match_po ) {
                $match_po = wcfh_dhl_normalize_po_value( $identifier_temporary->get_meta( '_casafan_po_number' ) );
            }
            $match_invoice = trim( (string) $identifier_temporary->get_meta( '_wcfh_casa_invoice' ) );
            if ( '' === $match_invoice ) {
                $match_invoice = trim( (string) ( $tracked_match['invoice'] ?? '' ) );
            }
            $reference_candidates = wcfh_dhl_real_order_candidates_by_po_invoice( $match_po, $match_invoice );
            if ( count( $reference_candidates ) > 1 ) {
                $lines[] = implode( ', ', $notification_numbers ) . ' -> left unchanged because the PO/invoice matches multiple WooCommerce orders';
                continue;
            }
            if ( $sent_order <= 0 ) {
                $lines[] = $number . ' -> delivery update ignored because the Gmail message has no timestamp';
                continue;
            }
            if ( 1 === count( $reference_candidates ) ) {
                $reference_target = $reference_candidates[0];
                $link_rejections = array();
                $linked_ids = wcfh_dhl_link_orders(
                    (string) $number,
                    $match_po,
                    $match_invoice,
                    $reference_candidates,
                    (string) ( $tracked_match['waybill'] ?? $identifier_temporary->get_meta( '_wcfh_dhl_waybill' ) ),
                    $link_rejections
                );
                if ( 1 !== count( $linked_ids ) ) {
                    $lines[] = implode( ', ', $notification_numbers ) . ' -> matched WooCommerce order could not accept the DHL identifiers: '
                        . ( $link_rejections ? implode( '; ', $link_rejections ) : 'unknown metadata conflict' )
                        . '; NOORDER retained';
                } else {
                    wcfh_dhl_transfer_newer_delivery_state( $reference_target, $identifier_temporary );
                    foreach ( array(
                        '_wcfh_dhl_ship_date',
                        '_wcfh_dhl_manually_linked',
                        '_wcfh_casa_invoice',
                        '_casafan_po_number',
                        '_xero_invoice_number',
                    ) as $transfer_key ) {
                        if ( '' !== trim( (string) $reference_target->get_meta( $transfer_key ) ) ) {
                            continue;
                        }
                        $transfer_value = trim( (string) $identifier_temporary->get_meta( $transfer_key ) );
                        if ( '' !== $transfer_value ) {
                            $reference_target->update_meta_data( $transfer_key, $transfer_value );
                        }
                    }
                    $reference_target->save();
                    if ( '' !== $match_invoice && '' === trim( (string) $reference_target->get_meta( '_wcfh_casa_invoice' ) ) ) {
                        $reference_target->update_meta_data( '_wcfh_casa_invoice', $match_invoice );
                        $reference_target->save();
                    }
                    $identifier_temporary->update_status( 'cancelled', 'NOORDER shipment matched to an existing WooCommerce order by Casafan PO or invoice.' );
                    $tracked_match['linked_order_id'] = $reference_target->get_id();
                    $tracked_match['linked'] = true;
                    unset( $tracked_match['temporary_order_id'] );
                    $tracked[ $number ] = $tracked_match;
                    $orders = array( $reference_target );
                }
            }
        }
        $real_orders = array_values( array_filter( $orders, function ( $order ) {
            return ! $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        $temporary_candidates = array_values( array_filter( $orders, function ( $order ) {
            return $order->get_meta( '_wcfh_temporary_casa_shipment' )
                && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
        } ) );
        if (
            count( $real_orders ) > 1
            || count( $temporary_candidates ) > 1
            || ( ! empty( $real_orders ) && ! empty( $temporary_candidates ) )
        ) {
            $lines[] = implode( ', ', $notification_numbers ) . ' -> left unchanged because the identifier currently matches multiple orders; the guarded duplicate repair will reconcile it';
            continue;
        }
        if ( ! empty( $real_orders ) ) {
            $orders = $real_orders;
            $survivor = $real_orders[0];
            $piece_values = array_values( array_unique( array_filter( array_map( 'wcfh_dhl_identifier_key', $identifiers ), function ( $identifier ) {
                return strlen( (string) $identifier ) >= 12;
            } ) ) );
            $previous_tracking = trim( (string) $survivor->get_meta( '_wcfh_dhl_tracking' ) );
            $piece_variants = 1 === count( $piece_values )
                ? array_values( array_filter( $identifiers, function ( $identifier ) use ( $piece_values ) {
                    return wcfh_dhl_identifier_key( $identifier ) === $piece_values[0];
                } ) )
                : array();
            usort( $piece_variants, function ( $a, $b ) {
                return strlen( $b ) <=> strlen( $a );
            } );
            $canonical = ! empty( $piece_variants ) ? $piece_variants[0] : $previous_tracking;
            if ( '' !== $canonical ) {
                $number = $canonical;
                if ( $previous_tracking !== '' && $previous_tracking !== $number ) {
                    $survivor->update_meta_data( '_wcfh_dhl_tracking', $number );
                    $survivor->add_order_note( sprintf(
                        'DHL tracking identifier %s canonicalized to Piece %s; the previous identifier is retained as Waybill/alias.',
                        $previous_tracking,
                        $number
                    ) );
                } elseif ( '' === $previous_tracking ) {
                    $survivor->update_meta_data( '_wcfh_dhl_tracking', $number );
                }
                $all_aliases = array_values( array_unique( array_merge(
                    $identifiers,
                    array_filter( array( $previous_tracking ) ),
                    (array) $survivor->get_meta( '_wcfh_dhl_aliases' ),
                    array_filter( array( trim( (string) $survivor->get_meta( '_wcfh_dhl_waybill' ) ) ) )
                ) ) );
                if ( wcfh_dhl_identifiers_include_unlinked( $tracked, $all_aliases ) ) {
                    $lines[] = implode( ', ', $notification_numbers ) . ' -> ignored because an expanded DHL identifier is manually unlinked';
                    continue;
                }
                if ( ! empty( $all_aliases ) ) {
                    $explicit_waybill = 1 === count( $notification_waybills )
                        ? $notification_waybills[0]
                        : ( count( $notification_waybills ) > 1 ? null : '' );
                    wcfh_dhl_store_order_aliases( $survivor, $number, $all_aliases, $explicit_waybill );
                    $survivor->save();
                    $tracked_row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $all_aliases, $number );
                    if ( is_string( $explicit_waybill ) && '' !== $explicit_waybill ) {
                        $tracked_row['waybill'] = $explicit_waybill;
                        unset( $tracked_row['waybill_ambiguous'] );
                    } elseif ( null === $explicit_waybill ) {
                        unset( $tracked_row['waybill'] );
                        $tracked_row['waybill_ambiguous'] = true;
                    }
                    $tracked_row['linked_order_id'] = $survivor->get_id();
                    $tracked_row['linked'] = true;
                    $tracked[ $number ] = $tracked_row;
                    $resolved_identifiers = array_values( array_unique( array_merge(
                        $resolved_identifiers,
                        $all_aliases
                    ) ) );
                }
            }
            $real_orders = array();
            $temporary_candidates = array();
        } elseif ( ! empty( $temporary_candidates ) ) {
            $orders = $temporary_candidates;
            if ( 1 === count( $temporary_candidates ) ) {
                $temporary_order = $temporary_candidates[0];
                $temporary_tracking = trim( (string) $temporary_order->get_meta( '_wcfh_dhl_tracking' ) );
                $piece_keys = array_values( array_unique( array_filter( array_map( 'wcfh_dhl_identifier_key', array_merge( $notification_numbers, $resolved_identifiers ) ), function ( $identifier ) {
                    return strlen( (string) $identifier ) >= 12;
                } ) ) );
                if ( 1 === count( $piece_keys ) ) {
                    $piece_variants = array_values( array_filter( array_merge( $notification_numbers, $resolved_identifiers ), function ( $identifier ) use ( $piece_keys ) {
                        return wcfh_dhl_identifier_key( $identifier ) === $piece_keys[0];
                    } ) );
                    usort( $piece_variants, function ( $a, $b ) {
                        return strlen( $b ) <=> strlen( $a );
                    } );
                    if ( ! empty( $piece_variants ) ) {
                        $number = $piece_variants[0];
                    }
                } elseif ( '' !== $temporary_tracking ) {
                    $number = $temporary_tracking;
                }
                if ( '' !== $temporary_tracking && $temporary_tracking !== $number ) {
                    $temporary_order->update_meta_data( '_wcfh_dhl_tracking', $number );
                    $temporary_order->add_order_note( sprintf(
                        'DHL temporary shipment identifier %s canonicalized to Piece %s; the previous identifier is retained as Waybill/alias.',
                        $temporary_tracking,
                        $number
                    ) );
                    $temporary_order->save();
                }
                $merge_identifiers = array_values( array_unique( array_merge(
                    array( $number, $temporary_tracking ),
                    $notification_numbers,
                    $resolved_identifiers,
                    (array) $temporary_order->get_meta( '_wcfh_dhl_aliases' )
                ) ) );
                $tracked_row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $merge_identifiers, $number );
                $tracked_row['temporary_order_id'] = $temporary_order->get_id();
                if ( 1 === count( $notification_waybills ) ) {
                    $tracked_row['waybill'] = $notification_waybills[0];
                    unset( $tracked_row['waybill_ambiguous'] );
                } elseif ( count( $notification_waybills ) > 1 ) {
                    unset( $tracked_row['waybill'] );
                    $tracked_row['waybill_ambiguous'] = true;
                }
                $tracked[ $number ] = $tracked_row;
            }
        } else {
            $orders = array();
        }
        $is_destructive_merge = count( $temporary_candidates ) > 1
            || ( ! empty( $temporary_candidates ) && ! empty( $real_orders ) );
        if ( $is_destructive_merge ) {
            $piece_values = array_values( array_unique( array_filter( array_map( 'wcfh_dhl_identifier_key', $identifiers ), function ( $identifier ) {
                return strlen( (string) $identifier ) >= 12;
            } ) ) );
            $po_values = array_values( array_unique( array_filter( array_map( function ( $order ) {
                return trim( (string) $order->get_meta( '_casafan_po_number' ) );
            }, array_merge( $real_orders, $temporary_candidates ) ) ) ) );
            foreach ( $identifiers as $identifier ) {
                if ( ! empty( $tracked[ $identifier ]['po'] ) ) {
                    $po_values[] = trim( (string) $tracked[ $identifier ]['po'] );
                }
            }
            $po_values = array_values( array_unique( array_filter( $po_values ) ) );
            if (
                count( $piece_values ) !== 1
                || count( $po_values ) > 1
                || count( $real_orders ) > 1
                || ( empty( $real_orders ) && 2 !== count( $temporary_candidates ) )
                || ( ! empty( $real_orders ) && 1 !== count( $temporary_candidates ) )
            ) {
                $lines[] = implode( ', ', $notification_numbers ) . ' -> duplicate merge skipped because the DHL identifiers or orders are ambiguous';
                continue;
            }
        }
        if ( ! empty( $real_orders ) ) {
            $orders = $real_orders;
            $survivor = $real_orders[0];
            $canonical = trim( (string) $survivor->get_meta( '_wcfh_dhl_tracking' ) );
            if ( '' !== $canonical ) {
                $number = $canonical;
                $tracked[ $number ] = isset( $tracked[ $number ] ) && is_array( $tracked[ $number ] )
                    ? $tracked[ $number ]
                    : array( 'added' => $sent, 'source' => 'dhl_notification' );
                if ( 1 === count( $notification_waybills ) ) {
                    $tracked[ $number ]['waybill'] = $notification_waybills[0];
                    unset( $tracked[ $number ]['waybill_ambiguous'] );
                } elseif ( count( $notification_waybills ) > 1 ) {
                    unset( $tracked[ $number ]['waybill'] );
                    $tracked[ $number ]['waybill_ambiguous'] = true;
                }
                $tracked[ $number ]['aliases'] = array_values( array_unique( array_merge(
                    (array) ( $tracked[ $number ]['aliases'] ?? array() ),
                    array_values( array_diff( array_merge( $notification_numbers, $resolved_identifiers ), array( $number ) ) )
                ) ) );
            }
            $all_aliases = array_values( array_unique( array_merge(
                $identifiers,
                (array) $survivor->get_meta( '_wcfh_dhl_aliases' ),
                array_filter( array( trim( (string) $survivor->get_meta( '_wcfh_dhl_waybill' ) ) ) )
            ) ) );
            $merged_ids = (array) $survivor->get_meta( '_wcfh_dhl_merged_duplicates' );
            foreach ( array_values( array_unique( array_merge( array( $number ), $notification_numbers, $resolved_identifiers ) ) ) as $alias ) {
                if ( empty( $tracked[ $alias ] ) || ! is_array( $tracked[ $alias ] ) ) {
                    continue;
                }
                $old_row = $tracked[ $alias ];
                $tracked[ $number ]['aliases'] = array_values( array_unique( array_merge(
                    (array) ( $tracked[ $number ]['aliases'] ?? array() ),
                    array( $alias ),
                    (array) ( $old_row['aliases'] ?? array() )
                ) ) );
                wcfh_dhl_merge_delivery_state( $tracked[ $number ], $old_row );
                foreach ( array(
                    'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
                    'added', 'checked', 'reported'
                ) as $copy_key ) {
                    if ( empty( $tracked[ $number ][ $copy_key ] ) && ! empty( $old_row[ $copy_key ] ) ) {
                        $tracked[ $number ][ $copy_key ] = $old_row[ $copy_key ];
                    }
                }
                if ( ! empty( $old_row['temporary_order_id'] ) ) {
                    $duplicate = wc_get_order( absint( $old_row['temporary_order_id'] ) );
                    if ( $duplicate && $duplicate->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
                        $tracked[ $number ]['aliases'] = array_values( array_unique( array_merge(
                            $tracked[ $number ]['aliases'],
                            (array) $duplicate->get_meta( '_wcfh_dhl_aliases' )
                        ) ) );
                        if ( 'cancelled' !== $duplicate->get_status() ) {
                            $duplicate->add_order_note( sprintf(
                                'Temporary DHL shipment row closed because waybill %s matches existing order #%s with tracking %s.',
                                $alias,
                                $real_orders[0]->get_order_number(),
                                $number
                            ) );
                            $duplicate->update_status( 'cancelled', 'DHL waybill alias matched an existing WooCommerce order.' );
                        }
                    }
                }
                if ( $alias === $number ) {
                    unset( $tracked[ $number ]['temporary_order_id'] );
                } else {
                    unset( $tracked[ $alias ] );
                }
            }
            foreach ( $temporary_candidates as $duplicate ) {
                wcfh_dhl_transfer_newer_delivery_state( $survivor, $duplicate );
                foreach ( array(
                    '_wcfh_dhl_ship_date',
                    '_wcfh_dhl_manually_linked', '_wcfh_casa_invoice', '_casafan_po_number',
                    '_xero_invoice_number'
                ) as $transfer_key ) {
                    if ( '' === trim( (string) $survivor->get_meta( $transfer_key ) ) ) {
                        $value = trim( (string) $duplicate->get_meta( $transfer_key ) );
                        if ( '' !== $value ) {
                            $survivor->update_meta_data( $transfer_key, $value );
                        }
                    }
                }
                $all_aliases = array_values( array_unique( array_merge(
                    $all_aliases,
                    array_filter( array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_tracking' ) ) ) ),
                    array_filter( array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_waybill' ) ) ) ),
                    (array) $duplicate->get_meta( '_wcfh_dhl_aliases' )
                ) ) );
                $merged_ids = array_values( array_unique( array_merge(
                    $merged_ids,
                    array( $duplicate->get_id() ),
                    (array) $duplicate->get_meta( '_wcfh_dhl_merged_duplicates' )
                ) ) );
                if ( 'cancelled' !== $duplicate->get_status() ) {
                    $duplicate->add_order_note( sprintf(
                        'Temporary DHL shipment merged into existing order #%s after Piece/Waybill reconciliation.',
                        $survivor->get_order_number()
                    ) );
                    $duplicate->update_status( 'cancelled', 'DHL Piece/Waybill matched an existing WooCommerce order.' );
                }
            }
            wcfh_dhl_store_order_aliases( $survivor, $number, $all_aliases );
            $survivor->update_meta_data( '_wcfh_dhl_merged_duplicates', $merged_ids );
            $survivor->add_order_note( sprintf(
                'DHL Piece/tracking %s and Waybill %s reconciled to this order.',
                $number,
                implode( ', ', array_values( array_filter( array_diff( $all_aliases, array( $number ) ) ) ) )
            ) );
            $survivor->save();
            $tracked_row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $all_aliases, $number );
            unset( $tracked_row['temporary_order_id'] );
            $tracked_row['linked_order_id'] = $survivor->get_id();
            $tracked_row['linked'] = true;
            $tracked[ $number ] = $tracked_row;
            $resolved_identifiers = array_values( array_unique( array_merge(
                $resolved_identifiers,
                $all_aliases
            ) ) );
        } elseif ( ! empty( $orders ) ) {
            $temporary_orders = array_values( array_filter( $orders, function ( $order ) {
                return $order->get_meta( '_wcfh_temporary_casa_shipment' )
                    && ! in_array( $order->get_status(), array( 'cancelled', 'trash' ), true );
            } ) );
            if ( count( $temporary_orders ) === 2 ) {
                usort( $temporary_orders, function ( $a, $b ) {
                    $a_tracking = trim( (string) $a->get_meta( '_wcfh_dhl_tracking' ) );
                    $b_tracking = trim( (string) $b->get_meta( '_wcfh_dhl_tracking' ) );
                    $length = strlen( $b_tracking ) <=> strlen( $a_tracking );
                    return $length ?: $a->get_id() <=> $b->get_id();
                } );
                $canonical_order = array_shift( $temporary_orders );
                $canonical_tracking = trim( (string) $canonical_order->get_meta( '_wcfh_dhl_tracking' ) );
                $aliases = array_values( array_unique( array_merge(
                    array( $canonical_tracking ),
                    $notification_numbers,
                    $resolved_identifiers,
                    (array) ( $tracked[ $canonical_tracking ]['aliases'] ?? array() ),
                    array_filter( array( trim( (string) $canonical_order->get_meta( '_wcfh_dhl_waybill' ) ) ) ),
                    (array) $canonical_order->get_meta( '_wcfh_dhl_aliases' )
                ) ) );
                foreach ( $temporary_orders as $duplicate ) {
                    $aliases = array_values( array_unique( array_merge(
                        $aliases,
                        array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_tracking' ) ) ),
                        array_filter( array( trim( (string) $duplicate->get_meta( '_wcfh_dhl_waybill' ) ) ) ),
                        (array) $duplicate->get_meta( '_wcfh_dhl_aliases' )
                    ) ) );
                    wcfh_dhl_transfer_newer_delivery_state( $canonical_order, $duplicate );
                    foreach ( array(
                        '_wcfh_dhl_ship_date',
                        '_wcfh_dhl_manually_linked', '_wcfh_casa_invoice', '_casafan_po_number',
                        '_xero_invoice_number'
                    ) as $transfer_key ) {
                        if ( '' === trim( (string) $canonical_order->get_meta( $transfer_key ) ) ) {
                            $value = trim( (string) $duplicate->get_meta( $transfer_key ) );
                            if ( '' !== $value ) {
                                $canonical_order->update_meta_data( $transfer_key, $value );
                            }
                        }
                    }
                    $duplicate_note = sprintf(
                        'Duplicate DHL shipment row merged into temporary order #%s. Piece %s and Waybill %s are retained together on the surviving row.',
                        $canonical_order->get_order_number(),
                        $canonical_tracking,
                        implode( ', ', array_values( array_diff( $aliases, array( $canonical_tracking ) ) ) )
                    );
                    $duplicate->add_order_note( $duplicate_note );
                    $duplicate->update_status( 'cancelled', $duplicate_note );
                }
                wcfh_dhl_store_order_aliases( $canonical_order, $canonical_tracking, $aliases );
                $merged_duplicate_ids = array_merge(
                    (array) $canonical_order->get_meta( '_wcfh_dhl_merged_duplicates' ),
                    array_map( function ( $order ) { return $order->get_id(); }, $temporary_orders )
                );
                foreach ( $temporary_orders as $duplicate_order ) {
                    $merged_duplicate_ids = array_merge( $merged_duplicate_ids, (array) $duplicate_order->get_meta( '_wcfh_dhl_merged_duplicates' ) );
                }
                $canonical_order->update_meta_data( '_wcfh_dhl_merged_duplicates', array_values( array_unique( $merged_duplicate_ids ) ) );
                $canonical_order->add_order_note( sprintf(
                    'Merged duplicate DHL shipment rows. Tracking %s and Waybill %s now belong to this order.',
                    $canonical_tracking,
                    implode( ', ', array_values( array_diff( $aliases, array( $canonical_tracking ) ) ) )
                ) );
                $canonical_order->save();
                $number = $canonical_tracking;
                $orders = array( $canonical_order );
                $resolved_identifiers = array_values( array_unique( array_merge( $resolved_identifiers, $aliases ) ) );

                $tracked[ $number ] = isset( $tracked[ $number ] ) && is_array( $tracked[ $number ] )
                    ? $tracked[ $number ]
                    : array( 'added' => $sent, 'source' => 'dhl_notification' );
                foreach ( $aliases as $alias ) {
                    if ( empty( $tracked[ $alias ] ) || ! is_array( $tracked[ $alias ] ) ) {
                        continue;
                    }
                    $alias_row = $tracked[ $alias ];
                    wcfh_dhl_merge_delivery_state( $tracked[ $number ], $alias_row );
                    foreach ( array(
                        'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
                        'added', 'checked', 'reported'
                    ) as $copy_key ) {
                        if ( empty( $tracked[ $number ][ $copy_key ] ) && ! empty( $alias_row[ $copy_key ] ) ) {
                            $tracked[ $number ][ $copy_key ] = $alias_row[ $copy_key ];
                        }
                    }
                    if ( 'gmail' === ( $alias_row['source'] ?? '' ) ) {
                        $tracked[ $number ]['source'] = 'gmail';
                    }
                    if ( ! empty( $alias_row['po'] ) && empty( $alias_row['linked'] ) ) {
                        $tracked[ $number ]['linked'] = false;
                    }
                }
                $tracked[ $number ]['aliases'] = array_values( array_diff( $aliases, array( $number ) ) );
                $tracked[ $number ]['temporary_order_id'] = $canonical_order->get_id();
                foreach ( $aliases as $alias ) {
                    if ( $alias !== $number ) {
                        unset( $tracked[ $alias ] );
                    }
                }
            }
        }
        $created_placeholder = false;
        if ( ! $orders ) {
            $tracked_row = isset( $tracked[ $number ] ) && is_array( $tracked[ $number ] )
                ? $tracked[ $number ]
                : array(
                    'added'  => $sent,
                    'source' => 'dhl_notification',
                );
            $tracked_row['aliases'] = array_values( array_unique( array_merge(
                (array) ( $tracked_row['aliases'] ?? array() ),
                array_values( array_diff( array_merge( $notification_numbers, $resolved_identifiers ), array( $number ) ) )
            ) ) );
            if ( 1 === count( $notification_waybills ) ) {
                $tracked_row['waybill'] = $notification_waybills[0];
                unset( $tracked_row['waybill_ambiguous'] );
            } elseif ( count( $notification_waybills ) > 1 ) {
                unset( $tracked_row['waybill'] );
                $tracked_row['waybill_ambiguous'] = true;
            }
            $po = wcfh_dhl_normalize_po_value( $tracked_row['po'] ?? '' );
            $invoice = trim( (string) ( $tracked_row['invoice'] ?? '' ) );
            $real_candidates = wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice );
            if ( count( $real_candidates ) > 1 ) {
                $lines[] = $number . ' -> PO/invoice matches multiple WooCommerce orders; no NOORDER row created';
                continue;
            }
            if ( 1 === count( $real_candidates ) ) {
                $link_rejections = array();
                $linked_ids = wcfh_dhl_link_orders(
                    (string) $number,
                    $po,
                    $invoice,
                    $real_candidates,
                    (string) ( $tracked_row['waybill'] ?? '' ),
                    $link_rejections
                );
                if ( 1 !== count( $linked_ids ) ) {
                    $lines[] = $number . ' -> matched WooCommerce order could not accept the DHL identifiers: '
                        . ( $link_rejections ? implode( '; ', $link_rejections ) : 'unknown metadata conflict' )
                        . '; no NOORDER row created';
                    continue;
                }
                $matched_order = $real_candidates[0];
                if ( '' !== $invoice && '' === trim( (string) $matched_order->get_meta( '_wcfh_casa_invoice' ) ) ) {
                    $matched_order->update_meta_data( '_wcfh_casa_invoice', $invoice );
                    $matched_order->save();
                }
                $tracked_row['linked_order_id'] = $matched_order->get_id();
                $tracked_row['linked'] = true;
                $tracked[ $number ] = $tracked_row;
                $orders = array( $matched_order );
            } else {
                $placeholder = wcfh_dhl_unmatched_placeholder( $number, $tracked_row );
                if ( ! $placeholder ) {
                    $placeholder_failed = true;
                    $seen = array_values( array_filter( $seen, function ( $seen_id ) use ( $item ) {
                        return $seen_id !== $item['id'];
                    } ) );
                    $lines[] = $number . ' -> no matching order; temporary order could not be created';
                    continue;
                }
                if ( $placeholder->get_meta( '_wcfh_virtual_noorder' ) ) {
                    $tracked_row['noorder_reference'] = $placeholder->get_meta( '_wcfh_temporary_order_reference' );
                    unset( $tracked_row['temporary_order_id'] );
                } else {
                    $tracked_row['temporary_order_id'] = $placeholder->get_id();
                }
                $tracked[ $number ]                  = $tracked_row;
                $orders = array( $placeholder );
                $created_placeholder = true;
            }
        }
        foreach ( $orders as $order ) {
            if ( $order->get_meta( '_wcfh_virtual_noorder' ) ) {
                continue;
            }
            $explicit_waybill = 1 === count( $notification_waybills )
                ? $notification_waybills[0]
                : ( count( $notification_waybills ) > 1 ? null : '' );
            wcfh_dhl_store_order_aliases( $order, trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) ), array_merge(
                (array) $order->get_meta( '_wcfh_dhl_aliases' ),
                $notification_numbers,
                $resolved_identifiers
            ), $explicit_waybill );
            $order->save();
        }
        if ( '' === $date ) {
            $existing_delivery_date = trim( (string) ( $tracked[ $number ]['delivery_date'] ?? '' ) );
            if (
                '' === $existing_delivery_date
                && empty( $tracked[ $number ]['delivery_email_ts'] )
            ) {
                $lookup = wcfh_dhl_lookup( $number );
                if ( ! is_wp_error( $lookup ) && ! empty( $lookup['found'] ) && empty( $lookup['delivered'] ) ) {
                    $tracked[ $number ]['estimated'] = (string) ( $lookup['estimated'] ?? '' );
                    $api_date_value = (string) $tracked[ $number ]['estimated'];
                    $api_date_ts = '' !== $api_date_value ? strtotime( $api_date_value ) : false;
                    if ( false !== $api_date_ts ) {
                        $tracked[ $number ]['delivery_date'] = wp_date( 'Y-m-d', $api_date_ts );
                        $existing_delivery_date = $tracked[ $number ]['delivery_date'];
                        update_option( 'wcfh_dhl_tracked', $tracked, false );
                        foreach ( $orders as $order ) {
                            if ( $order->get_meta( '_wcfh_virtual_noorder' ) ) {
                                continue;
                            }
                            if ( '' === trim( (string) $order->get_meta( '_wcfh_dhl_delivery_date' ) ) ) {
                                $order->update_meta_data( '_wcfh_dhl_delivery_date', $existing_delivery_date );
                                $order->save();
                            }
                        }
                    }
                }
            }
            if ( '' !== $existing_delivery_date ) {
                $lines[] = $number . ' -> DHL tracking date ' . wp_date( 'D jS M', strtotime( $existing_delivery_date . ' 12:00:00' ) )
                    . ' retained/recovered (email had no delivery date)';
                continue;
            }
            $lines[] = $created_placeholder
                ? $number . ' -> created ' . wcfh_dhl_display_order_number( $orders[0] ) . ' (no delivery date in email)'
                : $number . ' (no delivery date in email; matching order already exists)';
            continue;
        }
        $delivery_email_ts = absint( $tracked[ $number ]['delivery_email_ts'] ?? 0 );
        if ( $delivery_email_ts && $delivery_email_ts < 1000000000000 ) {
            $delivery_email_ts *= 1000;
        }
        foreach ( $orders as $order ) {
            $order_delivery_email_ts = absint( $order->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
            if ( $order_delivery_email_ts && $order_delivery_email_ts < 1000000000000 ) {
                $order_delivery_email_ts *= 1000;
            }
            $delivery_email_ts = max( $delivery_email_ts, $order_delivery_email_ts );
        }
        if ( $delivery_email_ts >= $sent_order ) {
            $lines[] = $number . ' -> ignored older delivery update from ' . wp_date( 'D j M Y H:i', $sent );
            continue;
        }
        $delivery_date = $date;
        $is_delivered = $confirmed_delivered;
        $tracked[ $number ]['delivery_date'] = $delivery_date;
        $tracked[ $number ]['delivered'] = $is_delivered;
        $tracked[ $number ]['status'] = $is_delivered ? 'Delivered' : 'Delivery expected';
        $tracked[ $number ]['estimated'] = $delivery_date;
        $tracked[ $number ]['delivery_email_ts'] = $sent_order;
        foreach ( $orders as $order ) {
            if ( $order->get_meta( '_wcfh_virtual_noorder' ) ) {
                $lines[] = $number . ' -> ' . wcfh_dhl_display_order_number( $order ) . ': '
                    . ( $is_delivered ? 'delivered' : wp_date( 'D jS M', strtotime( $date . ' 12:00:00' ) ) );
                continue;
            }
            $order->update_meta_data( '_wcfh_dhl_delivery_date', $delivery_date );
            $order_delivery_email_ts = absint( $order->get_meta( '_wcfh_dhl_delivery_email_ts' ) );
            if ( $order_delivery_email_ts && $order_delivery_email_ts < 1000000000000 ) {
                $order_delivery_email_ts *= 1000;
            }
            if ( $sent_order > $order_delivery_email_ts ) {
                $order->update_meta_data( '_wcfh_dhl_delivery_email_ts', $sent_order );
            }
            if ( $is_delivered ) {
                $order->update_meta_data( '_wcfh_dhl_delivered', '1' );
                wcfh_advance_fulfillment_status( $order, 'dhl_delivered' );
            } else {
                $order->delete_meta_data( '_wcfh_dhl_delivered' );
                if ( 'dhl_delivered' === (string) $order->get_meta( '_wcfh_fulfillment_status' ) ) {
                    $order->update_meta_data( '_wcfh_fulfillment_status', 'dhl_shipped' );
                }
            }
            $order->save();
            $label = $is_delivered
                ? 'delivered'
                : ( wcfh_dhl_delivery_tag( $order )[1] ?? wp_date( 'D jS M', strtotime( $date . ' 12:00:00' ) ) );
            $lines[] = $number . ' -> ' . ( $created_placeholder ? 'created temporary order #' : 'order #' ) . $order->get_order_number() . ': ' . $label;
        }
    }
    update_option( 'wcfh_dhl_tracked', $tracked, false );
    update_option( 'wcfh_dhl_seen_notif', array_slice( $seen, -200 ), false );
    update_option( 'wcfh_dhl_notification_retry_dates_v1', true, false );
    update_option( 'wcfh_dhl_notification_recover_delivered_v2', true, false );
    update_option( 'wcfh_dhl_notification_recover_text_v1', true, false );
    update_option( 'wcfh_dhl_notification_recover_waybill_v2', true, false );
    if ( ! $placeholder_failed ) {
        update_option( 'wcfh_dhl_notification_placeholders_v8', true, false );
    }
    wcfh_dhl_release_lock();
    return 'Checked DHL notification emails: ' . $checked . ' new.' . ( $lines ? ' ' . implode( '; ', $lines ) . '.' : '' );
}

add_action( 'wcfh_dhl_notification_recovery_background', function () {
    if ( ! wcfh_dhl_has_gmail_credentials() || get_option( 'wcfh_dhl_notification_placeholders_v8', false ) ) {
        return;
    }
    $result = wcfh_dhl_poll_notifications();
    if ( ! is_wp_error( $result ) && get_option( 'wcfh_dhl_notification_placeholders_v8', false ) ) {
        delete_option( 'wcfh_dhl_notification_recovery_attempts' );
        return;
    }
    $attempts = (int) get_option( 'wcfh_dhl_notification_recovery_attempts', 0 ) + 1;
    update_option( 'wcfh_dhl_notification_recovery_attempts', $attempts, false );
    if ( $attempts < 3 && ! wp_next_scheduled( 'wcfh_dhl_notification_recovery_background' ) ) {
        wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'wcfh_dhl_notification_recovery_background' );
    } elseif ( $attempts >= 3 ) {
        update_option( 'wcfh_dhl_notification_placeholders_v8', '1', false );
    }
} );

// Keeps a log of email checks for the last 3 days, shown under the check buttons on the hub.
function wcfh_dhl_log_history( $type, $message ) {
    $cutoff  = time() - 3 * DAY_IN_SECONDS;
    $history = array_filter( (array) get_option( 'wcfh_dhl_history', array() ), function ( $row ) use ( $cutoff ) {
        return (int) ( $row['t'] ?? 0 ) >= $cutoff;
    } );
    $history[] = array( 't' => time(), 'type' => $type, 'msg' => mb_substr( wp_strip_all_tags( (string) $message ), 0, 600 ) );
    update_option( 'wcfh_dhl_history', array_slice( array_values( $history ), -100 ), false );
}

function wcfh_dhl_history_html() {
    $cutoff  = time() - 3 * DAY_IN_SECONDS;
    $history = array_reverse( array_filter( (array) get_option( 'wcfh_dhl_history', array() ), function ( $row ) use ( $cutoff ) {
        return (int) ( $row['t'] ?? 0 ) >= $cutoff;
    } ) );
    if ( ! $history ) {
        return '<p class="description" style="margin:8px 0 0;">No email checks recorded in the last 3 days.</p>';
    }
    $html = '<div style="margin-top:8px;max-height:160px;overflow:auto;border:1px solid #dcdcde;background:#fff;padding:6px 10px;font-size:12px;"><strong>Email check history (last 3 days)</strong><ul style="margin:4px 0 0;">';
    foreach ( $history as $row ) {
        $html .= '<li style="margin:2px 0;"><span style="color:#50575e;">' . esc_html( wp_date( 'D j M, H:i', (int) $row['t'] ) ) . '</span> <em>(' . esc_html( $row['type'] ) . ')</em> ' . esc_html( $row['msg'] ) . '</li>';
    }
    return $html . '</ul></div>';
}

// Next occurrence of one scheduled weekday time (site time).
function wcfh_dhl_next_notif_time( $at ) {
    $now = time();
    $next = new DateTime( wp_date( 'Y-m-d' ) . ' ' . $at, wp_timezone() );
    do {
        $ts = $next->getTimestamp();
        if ( $ts > $now && (int) $next->format( 'N' ) <= 5 ) {
            return $ts;
        }
        $next->modify( '+1 day' );
    } while ( true );
}

add_action( 'init', function () {
    wp_clear_scheduled_hook( 'wcfh_dhl_notif_cron' );
    foreach ( array(
        'wcfh_dhl_notif_cron_0700' => '07:00',
        'wcfh_dhl_notif_cron_0930' => '09:30',
    ) as $hook => $at ) {
        if ( ! wp_next_scheduled( $hook ) ) {
            wp_schedule_single_event( wcfh_dhl_next_notif_time( $at ), $hook );
        }
    }
} );

function wcfh_dhl_run_scheduled_notifications( $at, $hook ) {
    // Re-arm first so a failed or interrupted poll cannot remove the next check.
    if ( ! wp_next_scheduled( $hook ) ) {
        wp_schedule_single_event( wcfh_dhl_next_notif_time( $at ), $hook );
    }
    if ( wcfh_dhl_has_gmail_credentials() ) {
        $result = wcfh_dhl_poll_notifications();
        wcfh_dhl_log_history( 'DHL notifications, scheduled', is_wp_error( $result ) ? 'Gmail error: ' . $result->get_error_message() : $result );
    }
}

add_action( 'wcfh_dhl_notif_cron_0700', function () {
    wcfh_dhl_run_scheduled_notifications( '07:00', 'wcfh_dhl_notif_cron_0700' );
} );
add_action( 'wcfh_dhl_notif_cron_0930', function () {
    wcfh_dhl_run_scheduled_notifications( '09:30', 'wcfh_dhl_notif_cron_0930' );
} );

add_action( 'admin_post_wcfh_dhl_notif_now', function () {
    wcfh_dhl_guard( 'wcfh_dhl_notif_now' );
    $result = wcfh_dhl_poll_notifications();
    $text   = is_wp_error( $result ) ? 'Gmail error: ' . $result->get_error_message() : $result;
    wcfh_dhl_log_history( 'DHL notifications, button', $text );
    wcfh_dhl_back( $text );
} );

add_action( 'admin_post_wcfh_dhl_check_all', function () {
    wcfh_dhl_guard( 'wcfh_dhl_check_all' );
    $casa_result = wcfh_dhl_run();
    $casa_text   = is_wp_error( $casa_result )
        ? 'Casa Gmail error: ' . $casa_result->get_error_message()
        : 'Checked Casa emails. New tracking emails found: ' . (int) $casa_result . '. ' . get_option( 'wcfh_dhl_last_summary', '' );
    wcfh_dhl_log_history( 'Casa emails, combined button', $casa_text );

    $notif_result = wcfh_dhl_poll_notifications();
    $notif_text   = is_wp_error( $notif_result )
        ? 'DHL notifications Gmail error: ' . $notif_result->get_error_message()
        : $notif_result;
    wcfh_dhl_log_history( 'DHL notifications, combined button', $notif_text );

    wcfh_dhl_back( trim( $casa_text . ' ' . $notif_text ) );
} );

add_action( 'admin_post_wcfh_dhl_reset_unassigned', function () {
    wcfh_dhl_guard( 'wcfh_dhl_reset_unassigned' );
    if ( ! wcfh_dhl_acquire_lock( 10 ) ) {
        wcfh_dhl_back( 'A Casa or DHL email check is running. Wait for it to finish before resetting Hub tracking.' );
    }

    $temporary_ids = array();
    $page = 1;
    do {
        $batch = wc_get_orders( array(
            'type'       => 'shop_order',
            'status'     => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
            'limit'      => 100,
            'page'       => $page,
            'meta_key'   => '_wcfh_temporary_casa_shipment',
            'meta_value' => '1',
            'return'     => 'ids',
        ) );
        $temporary_ids = array_merge( $temporary_ids, array_map( 'absint', (array) $batch ) );
        $page++;
    } while ( count( (array) $batch ) === 100 );
    $temporary_ids = array_values( array_unique( array_filter( $temporary_ids ) ) );

    $deleted_orders = 0;
    $failed_order_ids = array();
    foreach ( $temporary_ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            continue;
        }
        if ( false === $order->delete( true ) ) {
            $failed_order_ids[] = $order_id;
            continue;
        }
        $deleted_orders++;
    }
    $failed_order_map = array_fill_keys( $failed_order_ids, true );

    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $removed_tracking = 0;
    foreach ( $tracked as $number => $row ) {
        $linked_id = absint( $row['linked_order_id'] ?? 0 );
        $temporary_id = absint( $row['temporary_order_id'] ?? 0 );
        $unlinked_id = absint( $row['unlinked_order_id'] ?? 0 );
        $linked_order = $linked_id ? wc_get_order( $linked_id ) : null;
        $unlinked_order = $unlinked_id ? wc_get_order( $unlinked_id ) : null;
        $assigned_to_real_order = $linked_order
            && ! is_a( $linked_order, 'WC_Order_Refund' )
            && ! $linked_order->get_meta( '_wcfh_temporary_casa_shipment' )
            && ! in_array( $linked_order->get_status(), array( 'trash', 'cancelled' ), true );
        $retained_by_real_unlink = $unlinked_order
            && ! is_a( $unlinked_order, 'WC_Order_Refund' )
            && ! $unlinked_order->get_meta( '_wcfh_temporary_casa_shipment' )
            && ! in_array( $unlinked_order->get_status(), array( 'trash', 'cancelled' ), true );
        $failed_identifier_owner = false;
        if ( ! $assigned_to_real_order ) {
            $identifiers = array_values( array_unique( array_filter( array_merge(
                array( (string) $number, (string) ( $row['waybill'] ?? '' ) ),
                (array) ( $row['aliases'] ?? array() )
            ) ) ) );
            foreach ( wcfh_dhl_find_orders_by_identifiers( $identifiers ) as $owner_order ) {
                if ( isset( $failed_order_map[ (int) $owner_order->get_id() ] ) ) {
                    $failed_identifier_owner = true;
                    continue;
                }
                if (
                    $owner_order
                    && ! is_a( $owner_order, 'WC_Order_Refund' )
                    && ! $owner_order->get_meta( '_wcfh_temporary_casa_shipment' )
                    && ! in_array( $owner_order->get_status(), array( 'trash', 'cancelled' ), true )
                ) {
                    $assigned_to_real_order = true;
                    break;
                }
            }
        }
        $failed_temporary_owner = isset( $failed_order_map[ $temporary_id ] ) || isset( $failed_order_map[ $unlinked_id ] );
        if ( $assigned_to_real_order || $retained_by_real_unlink || $failed_temporary_owner || $failed_identifier_owner ) {
            continue;
        }
        unset( $tracked[ $number ] );
        $removed_tracking++;
    }

    update_option( 'wcfh_dhl_tracked', $tracked, false );
    foreach ( array(
        'wcfh_dhl_seen_msgs2',
        'wcfh_dhl_seen_notif',
        'wcfh_dhl_waybill_retry_msgs',
        'wcfh_dhl_waybill_retry_attempts',
        'wcfh_dhl_waybill_migration_pending',
        'wcfh_dhl_waybill_migration_token',
        'wcfh_dhl_waybill_migration_listed',
        'wcfh_dhl_waybill_link_migration_done',
        'wcfh_dhl_waybill_migration_active_version',
        'wcfh_dhl_notification_recovery_attempts',
        'wcfh_dhl_notification_placeholders_v8',
    ) as $option ) {
        delete_option( $option );
    }
    update_option( 'wcfh_dhl_last_summary', '', false );
    wcfh_dhl_release_lock();

    wcfh_dhl_log_history(
        'Hub tracking reset',
        sprintf(
            'Deleted %d unassigned order(s) and cleared %d unassigned tracking row(s). Matched WooCommerce orders were preserved.',
            $deleted_orders,
            $removed_tracking
        )
    );
    $failure_note = empty( $failed_order_ids )
        ? ''
        : sprintf( ' Warning: %d NOORDER row(s) could not be deleted and were retained for retry: %s.', count( $failed_order_ids ), implode( ', ', array_map( 'strval', $failed_order_ids ) ) );
    wcfh_dhl_back( sprintf(
        'Hub tracking reset: permanently deleted %d NOORDER row(s) and cleared %d unassigned tracking/waybill mapping(s). Matched WooCommerce orders were preserved. Run Check Casa & DHL Emails Now to rebuild.',
        $deleted_orders,
        $removed_tracking
    ) . $failure_note );
} );

add_action( 'admin_post_wcfh_dhl_test_linkage', function () {
    wcfh_dhl_guard( 'wcfh_dhl_test_linkage' );
    $test = wcfh_dhl_test_linkage_rows( 8 );
    update_option( 'wcfh_dhl_last_linkage_test', $test, false );
    wcfh_dhl_log_history( 'DHL linkage test', sprintf( 'Read-only linkage test completed for %d active temporary shipment row(s).', count( $test['rows'] ) ) );
    wcfh_dhl_back( 'DHL tracking-to-waybill lookup test completed. Results are shown below the email controls.' );
} );

// ---- Admin actions ----

add_action( 'admin_post_wcfh_dhl_save', function () {
    wcfh_dhl_guard( 'wcfh_dhl_save' );
    $old = wcfh_dhl_settings();
    $in  = wp_unslash( $_POST );
    $new = array(
        'api'            => in_array( $in['api'] ?? '', array( 'parcel_de', 'unified' ), true ) ? $in['api'] : 'parcel_de',
        'appname'        => sanitize_text_field( $in['appname'] ?? '' ),
        'zip'            => sanitize_text_field( $in['zip'] ?? '' ),
        'client_id'      => sanitize_text_field( $in['client_id'] ?? '' ),
        'gmail_account'  => sanitize_email( $in['gmail_account'] ?? '' ),
        'notify_to'      => sanitize_email( $in['notify_to'] ?? '' ) ?: get_option( 'admin_email' ),
        'subject_filter' => sanitize_text_field( $in['subject_filter'] ?? '' ) ?: 'tracking number',
    );
    // Blank secret fields keep the stored value.
    foreach ( array( 'api_key', 'app_password', 'client_secret' ) as $secret ) {
        $new[ $secret ] = '' !== trim( (string) ( $in[ $secret ] ?? '' ) ) ? sanitize_text_field( $in[ $secret ] ) : $old[ $secret ];
    }
    update_option( 'wcfh_dhl_settings', $new, false );
    delete_transient( 'wcfh_dhl_access_token' );
    wcfh_dhl_back( 'Settings saved.' );
} );

add_action( 'admin_post_wcfh_dhl_lookup', function () {
    wcfh_dhl_guard( 'wcfh_dhl_lookup' );
    $number = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['tracking_number'] ?? '' ) );
    if ( '' === $number ) {
        wcfh_dhl_back( 'Enter a tracking number.' );
    }
    $info = wcfh_dhl_track( $number, 'manual' );
    wcfh_dhl_back( str_replace( "\n", ' | ', wcfh_dhl_report( $number, $info ) ) . ' (also emailed to you if new or changed)' );
} );

add_action( 'admin_post_wcfh_dhl_run_now', function () {
    wcfh_dhl_guard( 'wcfh_dhl_run_now' );
    $result = wcfh_dhl_run();
    $text   = is_wp_error( $result ) ? 'Gmail error: ' . $result->get_error_message() : 'Checked. New tracking emails found: ' . (int) $result . '. ' . get_option( 'wcfh_dhl_last_summary', '' );
    wcfh_dhl_log_history( 'Casa emails, button', $text );
    wcfh_dhl_back( $text );
} );

function wcfh_dhl_unlink_order_shipping( $order ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return new WP_Error( 'wcfh_dhl_unlink_order', 'Order not found.' );
    }
    $number = (string) $order->get_meta( '_wcfh_dhl_tracking' );
    $waybill = (string) $order->get_meta( '_wcfh_dhl_waybill' );
    $dhl_aliases = (array) $order->get_meta( '_wcfh_dhl_aliases' );
    $order->delete_meta_data( '_wcfh_dhl_tracking' );
    $order->delete_meta_data( '_wcfh_temporary_dhl_tracking' );
    $order->delete_meta_data( '_wcfh_dhl_aliases' );
    $order->delete_meta_data( '_wcfh_dhl_waybill' );
    $order->delete_meta_data( '_wcfh_dhl_ship_date' );
    $order->delete_meta_data( '_wcfh_dhl_delivery_date' );
    $order->delete_meta_data( '_wcfh_dhl_delivered' );
    $order->delete_meta_data( '_wcfh_dhl_delivery_email_ts' );
    $order->delete_meta_data( '_wcfh_dhl_reassigned_to' );
    $order->delete_meta_data( '_wcfh_dhl_reassignment_note' );
    $order->delete_meta_data( '_wcfh_dhl_merged_duplicates' );
    $order->delete_meta_data( '_wcfh_dhl_split_deliveries' );
    $order->delete_meta_data( '_wcfh_dhl_manually_linked' );
    if ( in_array( (string) $order->get_meta( '_wcfh_fulfillment_status' ), array( 'dhl_shipped', 'dhl_unmatched', 'dhl_delivered' ), true ) ) {
        $order->delete_meta_data( '_wcfh_fulfillment_status' );
    }
    $order->add_order_note( sprintf(
        'DHL shipping information removed manually. Tracking %s%s, dates and delivered status were cleared.',
        '' !== $number ? $number : 'not set',
        '' !== $waybill ? ', Waybill ' . $waybill : ''
    ) );
    $order->save();

    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    if ( '' !== $number ) {
        $resolved = wcfh_dhl_tracked_row_for_identifier( $number, $tracked );
        $canonical_number = ! empty( $resolved['number'] ) ? (string) $resolved['number'] : $number;
        $row = (array) ( $resolved['row'] ?? array( 'added' => time(), 'source' => 'manual_unlink', 'linked' => true ) );
        $identifier_closure = array_merge(
            wcfh_dhl_identifier_variants( $canonical_number ),
            wcfh_dhl_identifier_variants( $number ),
            (array) ( $row['aliases'] ?? array() ),
            $dhl_aliases,
            array_filter( array( $waybill, (string) ( $row['waybill'] ?? '' ) ) )
        );
        $owned_rows = array();
        do {
            $changed = false;
            foreach ( $tracked as $tracked_number => $tracked_row ) {
                $known = array_merge(
                    wcfh_dhl_identifier_variants( $tracked_number ),
                    (array) ( $tracked_row['aliases'] ?? array() ),
                    array_filter( array( (string) ( $tracked_row['waybill'] ?? '' ) ) )
                );
                $owned = absint( $tracked_row['linked_order_id'] ?? 0 ) === $order->get_id()
                    || absint( $tracked_row['temporary_order_id'] ?? 0 ) === $order->get_id();
                if ( $owned || array_intersect( $identifier_closure, $known ) ) {
                    $expanded = array_values( array_unique( array_merge( $identifier_closure, $known ) ) );
                    if ( count( $expanded ) !== count( $identifier_closure ) ) {
                        $identifier_closure = $expanded;
                        $changed = true;
                    }
                    if ( $owned ) {
                        $owned_rows[ (string) $tracked_number ] = $tracked_row;
                    }
                }
            }
        } while ( $changed );
        if ( ! empty( $owned_rows ) ) {
            uksort( $owned_rows, function ( $a, $b ) {
                return strlen( $b ) <=> strlen( $a );
            } );
            $canonical_number = (string) array_key_first( $owned_rows );
            $row = $owned_rows[ $canonical_number ];
        }
        $identifier_closure = array_values( array_unique( array_filter( $identifier_closure ) ) );
        if (
            empty( $row['linked_order_id'] )
            || absint( $row['linked_order_id'] ) === $order->get_id()
            || absint( $row['temporary_order_id'] ?? 0 ) === $order->get_id()
        ) {
            unset( $row['linked_order_id'], $row['temporary_order_id'] );
            $row['unlinked_order_id'] = $order->get_id();
            $row['unlinked_aliases'] = array_values( array_unique( array_merge(
                (array) ( $row['unlinked_aliases'] ?? array() ),
                (array) ( $row['aliases'] ?? array() ),
                $dhl_aliases,
                $identifier_closure
            ) ) );
            unset(
                $row['aliases'],
                $row['waybill'],
                $row['delivery_date'],
                $row['delivered'],
                $row['delivery_email_ts'],
                $row['status'],
                $row['estimated'],
                $row['split_delivery'],
                $row['linked']
            );
            $row['waybill_ambiguous'] = true;
            foreach ( array_keys( $tracked ) as $tracked_number ) {
                $known = array_merge(
                    wcfh_dhl_identifier_variants( $tracked_number ),
                    (array) ( $tracked[ $tracked_number ]['aliases'] ?? array() ),
                    array_filter( array( (string) ( $tracked[ $tracked_number ]['waybill'] ?? '' ) ) )
                );
                $owned = absint( $tracked[ $tracked_number ]['linked_order_id'] ?? 0 ) === $order->get_id()
                    || absint( $tracked[ $tracked_number ]['temporary_order_id'] ?? 0 ) === $order->get_id();
                if ( $tracked_number !== $canonical_number && ( $owned || array_intersect( $identifier_closure, $known ) ) ) {
                    unset( $tracked[ $tracked_number ] );
                }
            }
            $tracked[ $canonical_number ] = $row;
            update_option( 'wcfh_dhl_tracked', $tracked, false );
        }
    }
    return array(
        'order'              => $order,
        'tracking'           => $number,
        'fulfillment_status' => wcfh_get_order_fulfillment_status( $order ),
        'fulfillment_flag'   => wcfh_get_fulfillment_flag_html( wcfh_get_order_fulfillment_status( $order ) ),
    );
}

add_action( 'admin_post_wcfh_dhl_unlink', function () {
    wcfh_dhl_guard( 'wcfh_dhl_unlink' );
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        wcfh_dhl_back( 'A Casa or DHL email check is running. Please try unlinking this shipment again shortly.' );
    }
    $result = wcfh_dhl_unlink_order_shipping( wc_get_order( absint( $_REQUEST['order_id'] ?? 0 ) ) );
    wcfh_dhl_release_lock();
    wcfh_dhl_back( is_wp_error( $result ) ? $result->get_error_message() : 'DHL shipping information removed from the order.' );
} );

function wcfh_dhl_temporary_order_matches_real_order( $temporary, $real_order ) {
    if (
        ! $temporary
        || ! $temporary->get_meta( '_wcfh_temporary_casa_shipment' )
        || ! $real_order
        || $real_order->get_meta( '_wcfh_temporary_casa_shipment' )
    ) {
        return false;
    }
    $po = wcfh_dhl_normalize_po_value( $temporary->get_meta( '_casafan_po_number' ) );
    $invoice = trim( (string) $temporary->get_meta( '_wcfh_casa_invoice' ) );
    $matches = wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice );
    if ( 1 === count( $matches ) && $matches[0]->get_id() === $real_order->get_id() ) {
        return true;
    }
    return false;
}

function wcfh_dhl_active_tracked_row_owners( $row, $tracking = '' ) {
    $row_identifiers = array_values( array_filter( array_map(
        'wcfh_dhl_identifier_key',
        array_merge(
            array( (string) $tracking, (string) ( $row['waybill'] ?? '' ) ),
            (array) ( $row['aliases'] ?? array() )
        )
    ) ) );
    if ( empty( $row_identifiers ) ) {
        $row_identifiers = array();
    }
    $owners = array();
    foreach ( array_unique( array_filter( array(
        absint( $row['linked_order_id'] ?? 0 ),
        absint( $row['temporary_order_id'] ?? 0 ),
    ) ) ) as $owner_id ) {
        $owner = wc_get_order( $owner_id );
        if (
            $owner
            && ! is_a( $owner, 'WC_Order_Refund' )
            && ! in_array( $owner->get_status(), array( 'trash', 'cancelled' ), true )
        ) {
            $owner_identifiers = array_values( array_filter( array_map(
                'wcfh_dhl_identifier_key',
                array_merge(
                    array(
                        (string) $owner->get_meta( '_wcfh_dhl_tracking' ),
                        (string) $owner->get_meta( '_wcfh_dhl_waybill' ),
                    ),
                    (array) $owner->get_meta( '_wcfh_dhl_aliases' )
                )
            ) ) );
            foreach ( (array) $owner->get_meta( '_wcfh_dhl_split_deliveries' ) as $split_delivery ) {
                $owner_identifiers = array_values( array_unique( array_merge(
                    $owner_identifiers,
                    array_filter( array_map( 'wcfh_dhl_identifier_key', array(
                        (string) ( $split_delivery['tracking'] ?? '' ),
                        (string) ( $split_delivery['waybill'] ?? '' ),
                    ) ) )
                ) ) );
            }
            if ( array_intersect( $row_identifiers, $owner_identifiers ) ) {
                $owners[ $owner->get_id() ] = $owner;
            }
        }
    }
    return array_values( $owners );
}

function wcfh_dhl_active_tracked_row_owner( $row, $tracking = '' ) {
    $owners = wcfh_dhl_active_tracked_row_owners( $row, $tracking );
    return $owners ? reset( $owners ) : null;
}

function wcfh_dhl_clear_stale_tracked_row_owners( &$row, $verified_owners ) {
    $verified_ids = array_fill_keys( array_map( function ( $owner ) {
        return (int) $owner->get_id();
    }, (array) $verified_owners ), true );
    foreach ( array( 'linked_order_id', 'temporary_order_id' ) as $key ) {
        $owner_id = absint( $row[ $key ] ?? 0 );
        if ( $owner_id && empty( $verified_ids[ $owner_id ] ) ) {
            unset( $row[ $key ] );
        }
    }
}

function wcfh_dhl_manual_link_order( $order, $tracking, $waybill, $reassign_from_order_id = 0, $merge_into_tracking = '' ) {
    if ( ! $order || is_a( $order, 'WC_Order_Refund' ) ) {
        return new WP_Error( 'wcfh_dhl_manual_link', 'Order not found.' );
    }
    $tracking = trim( (string) $tracking );
    $waybill  = trim( (string) $waybill );
    if (
        ! preg_match( '/^(?:\d{12,20}|[A-Z]{2}\d{9}[A-Z]{2})$/i', $tracking )
        || ! preg_match( '/^\d{10}$/', $waybill )
    ) {
        return new WP_Error( 'wcfh_dhl_manual_link', 'Enter a 12–20 digit tracking number (or DHL letter-prefixed identifier) and the exact 10-digit DHL Waybill Number.' );
    }
    if ( wcfh_dhl_identifier_key( $tracking ) === wcfh_dhl_identifier_key( $waybill ) ) {
        return new WP_Error( 'wcfh_dhl_manual_link', 'The tracking and waybill numbers must be different.' );
    }
    $merge_into_tracking = preg_replace( '/[^A-Za-z0-9]/', '', (string) $merge_into_tracking );
    $source_order = $order;
    $temporary_sources = array();
    $reassign_metadata = array();
    $reassign_source = $reassign_from_order_id ? wc_get_order( absint( $reassign_from_order_id ) ) : null;
    if ( $reassign_source && ( is_a( $reassign_source, 'WC_Order_Refund' ) || $reassign_source->get_id() === $source_order->get_id() ) ) {
        $reassign_source = null;
    }
    if ( $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $po = wcfh_dhl_normalize_po_value( $order->get_meta( '_casafan_po_number' ) );
        $invoice = trim( (string) $order->get_meta( '_wcfh_casa_invoice' ) );
        $real_matches = wcfh_dhl_real_order_candidates_by_po_invoice( $po, $invoice );
        if ( 1 === count( $real_matches ) ) {
            $order = $real_matches[0];
            $temporary_sources[ $source_order->get_id() ] = $source_order;
        } elseif ( count( $real_matches ) > 1 ) {
            return new WP_Error(
                'wcfh_dhl_manual_ambiguous_match',
                'The Casafan PO or invoice matches multiple WooCommerce orders. Resolve that mismatch before linking the DHL numbers.'
            );
        }
    }
    if ( $order->get_meta( '_wcfh_virtual_noorder' ) ) {
        $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
        $reference = (string) $order->get_meta( '_wcfh_temporary_order_reference' );
        $row_number = '';
        foreach ( $tracked as $candidate_number => $candidate_row ) {
            if (
                (string) ( $candidate_row['noorder_reference'] ?? '' ) === $reference
                && ! wcfh_dhl_active_tracked_row_owner( $candidate_row, (string) $candidate_number )
            ) {
                $row_number = (string) $candidate_number;
                break;
            }
        }
        if ( '' === $row_number ) {
            return new WP_Error( 'wcfh_dhl_virtual_missing', 'The NOORDER tracking row could not be found. Reload the Hub.' );
        }
        $virtual_row = wcfh_dhl_hydrate_tracked_row_from_order( $tracked[ $row_number ], $order );
        $virtual_aliases = array_values( array_unique( array_merge(
            (array) ( $virtual_row['aliases'] ?? array() ),
            wcfh_dhl_identifier_variants( $row_number ),
            wcfh_dhl_identifier_variants( $tracking ),
            wcfh_dhl_identifier_variants( $waybill ),
            array_filter( array( (string) ( $virtual_row['waybill'] ?? '' ) ) )
        ) ) );
        $submitted_identifier_keys = array_values( array_filter( array_map(
            'wcfh_dhl_identifier_key',
            array( $tracking, $waybill )
        ) ) );
        $same_reference_rows = array();
        foreach ( $tracked as $candidate_number => $candidate_row ) {
            $candidate_reference = (string) ( $candidate_row['noorder_reference'] ?? '' );
            if (
                $candidate_reference !== $reference
                || wcfh_dhl_active_tracked_row_owner( $candidate_row, (string) $candidate_number )
            ) {
                continue;
            }
            $same_reference_row = wcfh_dhl_hydrate_tracked_row_from_order( $candidate_row, null );
            $virtual_aliases = array_values( array_unique( array_merge(
                $virtual_aliases,
                array( (string) $candidate_number, (string) ( $same_reference_row['waybill'] ?? '' ) ),
                (array) ( $same_reference_row['aliases'] ?? array() )
            ) ) );
            wcfh_dhl_merge_delivery_state( $virtual_row, $same_reference_row );
            foreach ( array(
                'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
                'added', 'checked', 'reported', 'source'
            ) as $copy_key ) {
                if ( empty( $virtual_row[ $copy_key ] ) && ! empty( $same_reference_row[ $copy_key ] ) ) {
                    $virtual_row[ $copy_key ] = $same_reference_row[ $copy_key ];
                }
            }
            $same_reference_rows[] = (string) $candidate_number;
        }
        foreach ( $tracked as $candidate_number => $candidate_row ) {
            if ( in_array( (string) $candidate_number, $same_reference_rows, true ) ) {
                continue;
            }
            $candidate_owners = wcfh_dhl_active_tracked_row_owners( $candidate_row, (string) $candidate_number );
            wcfh_dhl_clear_stale_tracked_row_owners( $tracked[ $candidate_number ], $candidate_owners );
            $candidate_owner = $candidate_owners ? reset( $candidate_owners ) : null;
            $candidate_reference = (string) ( $candidate_row['noorder_reference'] ?? '' );
            $candidate_ids = array_map( 'wcfh_dhl_identifier_key', array_merge(
                array( (string) $candidate_number, (string) ( $candidate_row['waybill'] ?? '' ) ),
                (array) ( $candidate_row['aliases'] ?? array() )
            ) );
            if ( array_intersect( $candidate_ids, $submitted_identifier_keys ) ) {
                if ( count( $candidate_owners ) > 1 ) {
                    $owner_numbers = implode( ', #', array_map( function ( $owner ) {
                        return (string) $owner->get_order_number();
                    }, $candidate_owners ) );
                    return new WP_Error(
                        'wcfh_dhl_manual_multiple_owners',
                        'These DHL identifiers are still assigned to multiple orders (#' . $owner_numbers . '). Resolve the ownership conflict before merging.'
                    );
                }
                if (
                    '' !== $merge_into_tracking
                    && wcfh_dhl_identifier_key( $candidate_number ) === wcfh_dhl_identifier_key( $merge_into_tracking )
                ) {
                    $existing_row = wcfh_dhl_hydrate_tracked_row_from_order( $candidate_row, $candidate_owner );
                    $existing_row['aliases'] = array_values( array_unique( array_merge(
                        (array) ( $existing_row['aliases'] ?? array() ),
                        (array) $virtual_aliases,
                        array( $row_number, $tracking, $waybill, (string) ( $virtual_row['waybill'] ?? '' ) )
                    ) ) );
                    $existing_row['waybill'] = ! empty( $existing_row['waybill'] )
                        ? (string) $existing_row['waybill']
                        : (string) $waybill;
                    wcfh_dhl_merge_delivery_state( $existing_row, $virtual_row );
                    foreach ( array(
                        'po', 'invoice', 'xero_invoice', 'hub_note', 'ship_date',
                        'added', 'checked', 'reported', 'source'
                    ) as $copy_key ) {
                        if ( empty( $existing_row[ $copy_key ] ) && ! empty( $virtual_row[ $copy_key ] ) ) {
                            $existing_row[ $copy_key ] = $virtual_row[ $copy_key ];
                        }
                    }
                    foreach ( $same_reference_rows as $same_reference_number ) {
                        unset( $tracked[ $same_reference_number ] );
                    }
                    $tracked[ $candidate_number ] = $existing_row;
                    update_option( 'wcfh_dhl_tracked', $tracked, false );
                    $existing_order = $candidate_owner;
                    $resolved_order = $existing_order && ! is_a( $existing_order, 'WC_Order_Refund' )
                        ? $existing_order
                        : wcfh_dhl_virtual_unmatched_order( $candidate_number, $existing_row );
                    if ( ! $resolved_order ) {
                        return new WP_Error( 'wcfh_dhl_merge_result', 'The existing tracking row was merged, but its Hub row could not be reconstructed. Reload the Hub.' );
                    }
                    if ( $existing_order && ! $existing_order->get_meta( '_wcfh_virtual_noorder' ) ) {
                        wcfh_dhl_apply_tracked_metadata_to_order(
                            $existing_order,
                            $candidate_number,
                            $existing_row,
                            (string) ( $existing_row['po'] ?? '' ),
                            (string) ( $existing_row['invoice'] ?? '' )
                        );
                    }
                    return array(
                        'order' => $resolved_order,
                        'tracking' => (string) $candidate_number,
                        'waybill' => (string) ( $existing_row['waybill'] ?? $waybill ),
                        'source_order_id' => $order->get_id(),
                        'matched_order_id' => wcfh_dhl_virtual_unmatched_order_id( (string) ( $existing_row['noorder_reference'] ?? '' ) ),
                        'matched_po' => (string) ( $existing_row['po'] ?? '' ),
                        'matched_casa_invoice' => (string) ( $existing_row['invoice'] ?? '' ),
                        'matched_delivery_date' => (string) ( $existing_row['delivery_date'] ?? '' ),
                        'matched_refs' => strtolower( implode( ' ', array_filter( array(
                            (string) $candidate_number,
                            (string) ( $existing_row['waybill'] ?? '' ),
                            (string) ( $existing_row['po'] ?? '' ),
                            (string) ( $existing_row['xero_invoice'] ?? '' ),
                        ) ) ) ),
                        'reassigned_from_order_id' => 0,
                        'reassigned_from_po' => '',
                        'reassigned_from_casa_invoice' => '',
                        'reassigned_from_refs' => '',
                        'reassigned_from_fulfillment_status' => '',
                        'reassigned_from_fulfillment_label' => '',
                        'reassigned_from_fulfillment_flag' => '',
                        'reassigned_from_row_class' => '',
                    );
                }
                if ( $candidate_owner && ! is_a( $candidate_owner, 'WC_Order_Refund' ) ) {
                    $candidate_reference = (string) $candidate_owner->get_order_number();
                }
                if (
                    ! $candidate_owner
                    && (
                        ! empty( $candidate_row['linked_order_id'] )
                        || ! empty( $candidate_row['temporary_order_id'] )
                    )
                ) {
                    unset(
                        $tracked[ $candidate_number ]['linked_order_id'],
                        $tracked[ $candidate_number ]['temporary_order_id']
                    );
                    continue;
                }
                $error = new WP_Error(
                    'wcfh_dhl_manual_conflict',
                    sprintf(
                        'These DHL identifiers already belong to %s (tracking %s%s).',
                        $candidate_reference ?: 'another tracking row',
                        $candidate_number,
                        ! empty( $candidate_row['waybill'] ) ? ', Waybill ' . $candidate_row['waybill'] : ''
                    )
                );
                $error->add_data( array(
                    'order_id'          => $candidate_owner ? $candidate_owner->get_id() : 0,
                    'order_number'      => $candidate_reference ?: (string) $candidate_number,
                    'order_url'         => $candidate_owner ? $candidate_owner->get_edit_order_url() : '',
                    'existing_tracking' => (string) $candidate_number,
                    'existing_waybill'  => (string) ( $candidate_row['waybill'] ?? '' ),
                    'tracked_reference' => $candidate_reference,
                ), 'wcfh_dhl_manual_conflict' );
                return $error;
            }
        }
        foreach ( $same_reference_rows as $same_reference_number ) {
            unset( $tracked[ $same_reference_number ] );
        }
        $virtual_row['noorder_reference'] = $reference;
        $virtual_row['waybill'] = $waybill;
        $virtual_row['aliases'] = array_values( array_filter( array_unique( array_merge(
            $virtual_aliases,
            array( $waybill )
        ) ), function ( $alias ) use ( $tracking ) {
            return wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $tracking );
        } ) );
        unset( $virtual_row['temporary_order_id'], $virtual_row['linked_order_id'], $virtual_row['waybill_ambiguous'] );
        $tracked[ $tracking ] = $virtual_row;
        update_option( 'wcfh_dhl_tracked', $tracked, false );
        $order->update_meta_data( '_wcfh_dhl_tracking', $tracking );
        $order->update_meta_data( '_wcfh_dhl_waybill', $waybill );
        return array(
            'order'    => $order,
            'tracking' => $tracking,
            'waybill'  => $waybill,
            'source_order_id' => $order->get_id(),
            'matched_po' => (string) $order->get_meta( '_casafan_po_number' ),
            'matched_casa_invoice' => (string) $order->get_meta( '_wcfh_casa_invoice' ),
            'matched_delivery_date' => (string) ( $virtual_row['delivery_date'] ?? '' ),
            'matched_refs' => strtolower( trim( implode( ' ', array_filter( array(
                (string) $order->get_meta( '_casafan_po_number' ),
                function_exists( 'wcfh_get_order_invoice_number' ) ? wcfh_get_order_invoice_number( $order ) : '',
            ) ) ) ) ),
            'reassigned_from_order_id' => 0,
            'reassigned_from_po' => '',
            'reassigned_from_casa_invoice' => '',
            'reassigned_from_refs' => '',
            'reassigned_from_fulfillment_status' => '',
            'reassigned_from_fulfillment_label' => '',
            'reassigned_from_fulfillment_flag' => '',
            'reassigned_from_row_class' => '',
        );
    }
    $stored_tracking = trim( (string) $order->get_meta( '_wcfh_dhl_tracking' ) );
    $old_waybill     = trim( (string) $order->get_meta( '_wcfh_dhl_waybill' ) );
    $old_tracking    = preg_match( '/^(?:\d{12,20}|[A-Z]{2}\d{9}[A-Z]{2})$/i', $stored_tracking )
        ? $stored_tracking
        : '';
    if ( '' === $old_waybill && preg_match( '/^\d{8,11}$/', $stored_tracking ) ) {
        $old_waybill = $stored_tracking;
    }
    if (
        '' !== $old_tracking
        && wcfh_dhl_identifier_key( $old_tracking ) !== wcfh_dhl_identifier_key( $tracking )
    ) {
        $source_po = wcfh_dhl_normalize_po_value( $source_order->get_meta( '_casafan_po_number' ) );
        $target_po = wcfh_dhl_normalize_po_value( $order->get_meta( '_casafan_po_number' ) );
        if (
            $source_order->get_meta( '_wcfh_temporary_casa_shipment' )
            && $source_order->get_id() !== $order->get_id()
            && '' !== $source_po
            && $source_po === $target_po
        ) {
            if ( 'completed' === (string) $order->get_status() ) {
                return new WP_Error(
                    'wcfh_dhl_completed_split_target',
                    sprintf(
                        'Order #%s is completed. Reopen it before adding a new split DHL delivery, or choose an active order.',
                        $order->get_order_number()
                    )
                );
            }
            $split_tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
            $split_match = wcfh_dhl_tracked_row_for_identifier( $tracking, $split_tracked );
            $split_row = wcfh_dhl_hydrate_tracked_row_from_order(
                (array) ( $split_match['row'] ?? array() ),
                $source_order
            );
            $link_result = wcfh_dhl_link_split_delivery_rows( $split_tracked, $source_order, $tracking, $waybill, $order );
            if ( is_wp_error( $link_result ) ) {
                return $link_result;
            }
            if ( ! $link_result ) {
                return new WP_Error(
                    'wcfh_dhl_split_delivery_missing',
                    'The NOORDER tracking row could not be found. Reload the Hub before merging this split delivery.'
                );
            }
            $summary = wcfh_dhl_merge_split_delivery_details(
                $order,
                $source_order,
                $tracking,
                $waybill,
                $split_row
            );
            if ( ! $source_order->get_meta( '_wcfh_virtual_noorder' ) ) {
                $source_order->delete_meta_data( '_wcfh_dhl_tracking' );
                $source_order->delete_meta_data( '_wcfh_temporary_dhl_tracking' );
                $source_order->delete_meta_data( '_wcfh_dhl_waybill' );
                $source_order->delete_meta_data( '_wcfh_dhl_aliases' );
                $source_order->delete_meta_data( '_wcfh_dhl_ship_date' );
                $source_order->delete_meta_data( '_wcfh_dhl_delivery_date' );
                $source_order->delete_meta_data( '_wcfh_dhl_delivered' );
                $source_order->delete_meta_data( '_wcfh_dhl_delivery_email_ts' );
                $source_order->update_meta_data( '_wcfh_dhl_reassigned_to', $order->get_id() );
                $source_order->update_meta_data( '_wcfh_dhl_reassignment_note', $summary );
                $source_order->add_order_note( $summary );
                $source_order->save();
                if ( 'cancelled' !== $source_order->get_status() ) {
                    $source_order->update_status( 'cancelled', 'NOORDER split delivery merged into the matching WooCommerce order.' );
                }
            }
            return array(
                'order' => $order,
                'tracking' => $old_tracking,
                'waybill' => $old_waybill,
                'source_order_id' => $source_order->get_id(),
                'matched_po' => (string) $order->get_meta( '_casafan_po_number' ),
                'matched_casa_invoice' => (string) $order->get_meta( '_wcfh_casa_invoice' ),
                'matched_delivery_date' => (string) $order->get_meta( '_wcfh_dhl_delivery_date' ),
                'matched_refs' => strtolower( implode( ' ', array_filter( array(
                    $order->get_meta( '_apc_consignment_number' ),
                    $order->get_meta( '_apc_order_id' ),
                    $order->get_meta( '_casafan_po_number' ),
                    function_exists( 'wcfh_get_order_invoice_number' ) ? wcfh_get_order_invoice_number( $order ) : '',
                ) ) ) ),
                'reassigned_from_order_id' => 0,
                'reassigned_from_po' => '',
                'reassigned_from_casa_invoice' => '',
                'reassigned_from_refs' => '',
                'reassigned_from_fulfillment_status' => '',
                'reassigned_from_fulfillment_label' => '',
                'reassigned_from_fulfillment_flag' => '',
                'reassigned_from_row_class' => '',
            );
        }
        $error = new WP_Error(
            'wcfh_dhl_manual_conflict',
            sprintf(
                'WooCommerce order #%s already has DHL tracking %s. No changes were made.',
                $order->get_order_number(),
                $old_tracking
            )
        );
        $error->add_data( array(
            'order_id'     => $order->get_id(),
            'order_number' => $order->get_order_number(),
            'order_url'    => $order->get_edit_order_url(),
        ), 'wcfh_dhl_manual_conflict' );
        return $error;
    }
    if (
        '' !== $old_waybill
        && wcfh_dhl_identifier_key( $old_waybill ) !== wcfh_dhl_identifier_key( $waybill )
    ) {
        $error = new WP_Error(
            'wcfh_dhl_manual_conflict',
            sprintf(
                'WooCommerce order #%s already has DHL Waybill %s. No changes were made.',
                $order->get_order_number(),
                $old_waybill
            )
        );
        $error->add_data( array(
            'order_id'     => $order->get_id(),
            'order_number' => $order->get_order_number(),
            'order_url'    => $order->get_edit_order_url(),
        ), 'wcfh_dhl_manual_conflict' );
        return $error;
    }
    $aliases = array_values( array_unique( array_filter( array_merge(
        wcfh_dhl_identifier_variants( $tracking ),
        wcfh_dhl_identifier_variants( $waybill ),
        wcfh_dhl_identifier_variants( $old_tracking ),
        (array) $order->get_meta( '_wcfh_dhl_aliases' )
    ) ) ) );
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    $identifier_keys = array_values( array_unique( array_map( 'wcfh_dhl_identifier_key', $aliases ) ) );
    $real_identifier_owners = array();
    if ( $source_order->get_meta( '_wcfh_temporary_casa_shipment' ) && ! $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $selected_order_ids = array_values( array_unique( array_map( 'wcfh_dhl_identifier_key', array_merge(
            array_filter( array( $stored_tracking, $old_waybill ) ),
            (array) $order->get_meta( '_wcfh_dhl_aliases' )
        ) ) ) );
        if ( array_intersect( $selected_order_ids, $identifier_keys ) ) {
            $real_identifier_owners[ $order->get_id() ] = $order;
            $temporary_sources[ $source_order->get_id() ] = $source_order;
        }
    }
    do {
        $before = count( $identifier_keys );
        foreach ( $tracked as $tracked_number => $row ) {
            $known = array_values( array_unique( array_merge(
                wcfh_dhl_identifier_variants( $tracked_number ),
                (array) ( $row['aliases'] ?? array() ),
                array_filter( array( (string) ( $row['waybill'] ?? '' ) ) )
            ) ) );
            $known_keys = array_values( array_unique( array_map( 'wcfh_dhl_identifier_key', $known ) ) );
            if ( ! array_intersect( $known_keys, $identifier_keys ) ) {
                continue;
            }
            $aliases = array_values( array_unique( array_merge( $aliases, $known ) ) );
            $identifier_keys = array_values( array_unique( array_merge( $identifier_keys, $known_keys ) ) );
            $conflicts = wcfh_dhl_active_tracked_row_owners( $row, (string) $tracked_number );
            wcfh_dhl_clear_stale_tracked_row_owners( $tracked[ $tracked_number ], $conflicts );
            if ( ! $conflicts ) {
                continue;
            }
            foreach ( $conflicts as $conflict ) {
                if ( $conflict->get_id() === $order->get_id() ) {
                    continue;
                }
                if ( wcfh_dhl_temporary_order_matches_real_order( $conflict, $order ) ) {
                    $temporary_sources[ $conflict->get_id() ] = $conflict;
                    continue;
                }
                if ( $reassign_source && $conflict->get_id() === $reassign_source->get_id() ) {
                    continue;
                }
                if ( $source_order->get_meta( '_wcfh_temporary_casa_shipment' ) && ! $conflict->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
                    $real_identifier_owners[ $conflict->get_id() ] = $conflict;
                    $temporary_sources[ $source_order->get_id() ] = $source_order;
                    continue;
                }
                $error = new WP_Error(
                    'wcfh_dhl_manual_conflict',
                    sprintf( 'Those DHL identifiers are already linked to order #%s.', $conflict->get_order_number() )
                );
                $error->add_data( array(
                    'order_id'     => $conflict->get_id(),
                    'order_number' => $conflict->get_order_number(),
                    'order_url'    => $conflict->get_edit_order_url(),
                ), 'wcfh_dhl_manual_conflict' );
                return $error;
            }
        }
    } while ( count( $identifier_keys ) > $before );

    $lookup_aliases = array();
    foreach ( $aliases as $alias ) {
        $key = wcfh_dhl_identifier_key( $alias );
        if ( ctype_digit( (string) $key ) && strlen( $key ) <= 20 ) {
            for ( $length = max( strlen( $key ), 12 ); $length <= 20; $length++ ) {
                $lookup_aliases[] = str_pad( $key, $length, '0', STR_PAD_LEFT );
            }
            $lookup_aliases[] = $alias;
        } else {
            $lookup_aliases[] = $alias;
        }
    }
    $lookup_aliases = array_values( array_unique( $lookup_aliases ) );
    foreach ( wcfh_dhl_find_orders_by_identifiers( $lookup_aliases, true ) as $candidate_order ) {
        if ( is_a( $candidate_order, 'WC_Order_Refund' ) || $candidate_order->get_id() === $order->get_id() ) {
            continue;
        }
        $candidate_ids = array_values( array_unique( array_map( 'wcfh_dhl_identifier_key', array_merge(
            array( (string) $candidate_order->get_meta( '_wcfh_dhl_tracking' ) ),
            array( (string) $candidate_order->get_meta( '_wcfh_dhl_waybill' ) ),
            (array) $candidate_order->get_meta( '_wcfh_dhl_aliases' )
        ) ) ) );
        if ( array_intersect( $candidate_ids, $identifier_keys ) ) {
            if ( wcfh_dhl_temporary_order_matches_real_order( $candidate_order, $order ) ) {
                $temporary_sources[ $candidate_order->get_id() ] = $candidate_order;
                continue;
            }
            if ( $reassign_source && $candidate_order->get_id() === $reassign_source->get_id() ) {
                continue;
            }
            if ( $source_order->get_meta( '_wcfh_temporary_casa_shipment' ) && ! $candidate_order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
                $real_identifier_owners[ $candidate_order->get_id() ] = $candidate_order;
                $temporary_sources[ $source_order->get_id() ] = $source_order;
                continue;
            }
            $error = new WP_Error(
                'wcfh_dhl_manual_conflict',
                sprintf( 'Tracking %s or Waybill %s is already linked to order #%s.', $tracking, $waybill, $candidate_order->get_order_number() )
            );
            $error->add_data( array(
                'order_id'     => $candidate_order->get_id(),
                'order_number' => $candidate_order->get_order_number(),
                'order_url'    => $candidate_order->get_edit_order_url(),
            ), 'wcfh_dhl_manual_conflict' );
            return $error;
        }
    }

    if ( ! empty( $real_identifier_owners ) ) {
        if ( count( $real_identifier_owners ) > 1 ) {
            return new WP_Error(
                'wcfh_dhl_manual_ambiguous_owner',
                'Tracking and Waybill identifiers are split across multiple WooCommerce orders. Resolve that conflict before linking.'
            );
        }
        $resolved_order = reset( $real_identifier_owners );
        $resolved_tracking = trim( (string) $resolved_order->get_meta( '_wcfh_dhl_tracking' ) );
        $resolved_waybill  = trim( (string) $resolved_order->get_meta( '_wcfh_dhl_waybill' ) );
        if ( '' === $resolved_waybill && preg_match( '/^\d{8,11}$/', $resolved_tracking ) ) {
            $resolved_waybill = $resolved_tracking;
            $resolved_tracking = '';
        }
        if (
            ( '' !== $resolved_tracking && wcfh_dhl_identifier_key( $resolved_tracking ) !== wcfh_dhl_identifier_key( $tracking ) )
            || ( '' !== $resolved_waybill && wcfh_dhl_identifier_key( $resolved_waybill ) !== wcfh_dhl_identifier_key( $waybill ) )
        ) {
            return new WP_Error(
                'wcfh_dhl_manual_conflict',
                sprintf( 'WooCommerce order #%s holds different DHL identifiers. No changes were made.', $resolved_order->get_order_number() )
            );
        }
        $order = $resolved_order;
        $old_tracking = $resolved_tracking;
        $old_waybill = $resolved_waybill;
        $aliases = array_values( array_unique( array_merge(
            $aliases,
            (array) $order->get_meta( '_wcfh_dhl_aliases' ),
            array_filter( array( $old_tracking, $old_waybill ) )
        ) ) );
    }

    $row = wcfh_dhl_merge_tracked_rows_for_identifiers( $tracked, $aliases, $tracking );
    $row['waybill'] = $waybill;
    unset( $row['waybill_ambiguous'], $row['waybill_recheck'], $row['unlinked_order_id'], $row['unlinked_aliases'] );
    $metadata_sources = array_merge(
        array_filter( array( $reassign_source, $source_order ) ),
        array_values( $temporary_sources ),
        array_filter( array( $order ) )
    );
    foreach ( array(
        'po'            => '_casafan_po_number',
        'invoice'       => '_wcfh_casa_invoice',
        'xero_invoice'  => '_xero_invoice_number',
        'ship_date'     => '_wcfh_dhl_ship_date',
    ) as $row_key => $meta_key ) {
        if ( ! empty( $row[ $row_key ] ) ) {
            continue;
        }
        foreach ( $metadata_sources as $metadata_source ) {
            $meta_value = 'xero_invoice' === $row_key && function_exists( 'wcfh_get_order_invoice_number' )
                ? trim( (string) wcfh_get_order_invoice_number( $metadata_source ) )
                : trim( (string) $metadata_source->get_meta( $meta_key ) );
            if ( '' !== $meta_value ) {
                $row[ $row_key ] = $meta_value;
                break;
            }
        }
    }
    foreach ( $metadata_sources as $metadata_source ) {
        wcfh_dhl_merge_delivery_state( $row, array(
            'delivery_email_ts' => $metadata_source->get_meta( '_wcfh_dhl_delivery_email_ts' ),
            'delivery_date'     => $metadata_source->get_meta( '_wcfh_dhl_delivery_date' ),
            'delivered'         => (bool) $metadata_source->get_meta( '_wcfh_dhl_delivered' ),
        ) );
    }
    $row['aliases'] = array_values( array_filter( array_unique( array_merge(
        (array) ( $row['aliases'] ?? array() ),
        $aliases
    ) ), function ( $alias ) use ( $tracking ) {
        return wcfh_dhl_identifier_key( $alias ) !== wcfh_dhl_identifier_key( $tracking );
    } ) );
    if ( $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $row['temporary_order_id'] = $order->get_id();
        unset( $row['linked_order_id'] );
    } else {
        $row['linked_order_id'] = $order->get_id();
        $row['linked'] = true;
        unset( $row['temporary_order_id'] );
    }
    if ( $reassign_source ) {
        $source_tracking = trim( (string) $reassign_source->get_meta( '_wcfh_dhl_tracking' ) );
        $source_waybill = trim( (string) $reassign_source->get_meta( '_wcfh_dhl_waybill' ) );
        $source_po = wcfh_dhl_normalize_po_value( $reassign_source->get_meta( '_casafan_po_number' ) );
        $target_po = wcfh_dhl_normalize_po_value( $order->get_meta( '_casafan_po_number' ) );
        $source_invoice = trim( (string) $reassign_source->get_meta( '_wcfh_casa_invoice' ) );
        $target_invoice = trim( (string) $order->get_meta( '_wcfh_casa_invoice' ) );
        if (
            ( '' !== $source_po && '' !== $target_po && $source_po !== $target_po )
            || (
                '' !== $source_invoice
                && '' !== $target_invoice
                && function_exists( 'wcfh_normalize_invoice_key' )
                && wcfh_normalize_invoice_key( $source_invoice ) !== wcfh_normalize_invoice_key( $target_invoice )
            )
        ) {
            return new WP_Error(
                'wcfh_dhl_reassign_order_mismatch',
                'The PO or invoice on the linked order does not match the destination order. Resolve the order mismatch before reassignment.'
            );
        }
        $source_ids = array_map( 'wcfh_dhl_identifier_key', array_merge(
            array_filter( array( $source_tracking, $source_waybill ) ),
            (array) $reassign_source->get_meta( '_wcfh_dhl_aliases' )
        ) );
        foreach ( $tracked as $tracked_row_number => $tracked_row ) {
            $tracked_owner = absint( $tracked_row['linked_order_id'] ?? 0 );
            if ( $tracked_owner !== $reassign_source->get_id() ) {
                continue;
            }
            $source_ids = array_merge(
                $source_ids,
                array_map( 'wcfh_dhl_identifier_key', array_merge(
                    array_filter( array( (string) $tracked_row_number, (string) ( $tracked_row['waybill'] ?? '' ) ) ),
                    (array) ( $tracked_row['aliases'] ?? array() )
                ) )
            );
        }
        $requested_ids = array(
            wcfh_dhl_identifier_key( $tracking ),
            wcfh_dhl_identifier_key( $waybill ),
        );
        $source_ids = array_values( array_unique( array_filter( $source_ids ) ) );
        if ( empty( array_intersect( $requested_ids, $source_ids ) ) ) {
            return new WP_Error( 'wcfh_dhl_reassign_mismatch', 'The linked order no longer owns either DHL identifier. Reload the Hub and try again.' );
        }
        $destination_ids = array_map( 'wcfh_dhl_identifier_key', array_merge(
            array_filter( array(
                (string) $order->get_meta( '_wcfh_dhl_tracking' ),
                (string) $order->get_meta( '_wcfh_dhl_waybill' ),
                (string) $source_order->get_meta( '_wcfh_dhl_tracking' ),
                (string) $source_order->get_meta( '_wcfh_dhl_waybill' ),
            ) ),
            (array) $order->get_meta( '_wcfh_dhl_aliases' ),
            (array) $source_order->get_meta( '_wcfh_dhl_aliases' )
        ) );
        foreach ( $tracked as $tracked_row_number => $tracked_row ) {
            $tracked_owner = absint( $tracked_row['linked_order_id'] ?? 0 ) ?: absint( $tracked_row['temporary_order_id'] ?? 0 );
            if ( ! in_array( $tracked_owner, array( $order->get_id(), $source_order->get_id() ), true ) ) {
                continue;
            }
            $destination_ids = array_merge(
                $destination_ids,
                array_map( 'wcfh_dhl_identifier_key', array_merge(
                    array_filter( array( (string) $tracked_row_number, (string) ( $tracked_row['waybill'] ?? '' ) ) ),
                    (array) ( $tracked_row['aliases'] ?? array() )
                ) )
            );
        }
        $combined_ids = array_values( array_unique( array_filter( array_merge( $source_ids, $destination_ids ) ) ) );
        if ( ! empty( array_diff( $requested_ids, $combined_ids ) ) ) {
            return new WP_Error( 'wcfh_dhl_reassign_mismatch', 'The linked order and this Hub row do not own the complete tracking/waybill pair. Reload the Hub and try again.' );
        }
        foreach ( array(
            '_wcfh_dhl_ship_date',
            '_wcfh_dhl_delivery_date',
            '_wcfh_dhl_delivered',
            '_wcfh_dhl_delivery_email_ts',
            '_wcfh_dhl_manually_linked',
            '_wcfh_casa_invoice',
            '_casafan_po_number',
            '_xero_invoice_number',
        ) as $meta_key ) {
            $reassign_metadata[ $meta_key ] = (string) $reassign_source->get_meta( $meta_key );
        }
        $reassign_source->delete_meta_data( '_wcfh_dhl_tracking' );
        if ( ! $reassign_source->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            $reassign_source->delete_meta_data( '_wcfh_temporary_dhl_tracking' );
        }
        $reassign_source->delete_meta_data( '_wcfh_dhl_aliases' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_waybill' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_ship_date' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_delivery_date' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_delivered' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_delivery_email_ts' );
        $reassign_source->delete_meta_data( '_wcfh_dhl_manually_linked' );
        if ( ! $reassign_source->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
            $reassign_source->delete_meta_data( '_wcfh_casa_invoice' );
            $reassign_source->delete_meta_data( '_casafan_po_number' );
        }
        if ( in_array( (string) $reassign_source->get_meta( '_wcfh_fulfillment_status' ), array( 'dhl_shipped', 'dhl_unmatched', 'dhl_delivered' ), true ) ) {
            $reassign_source->delete_meta_data( '_wcfh_fulfillment_status' );
        }
        $reassign_source->add_order_note( sprintf(
            'DHL tracking %s and Waybill %s reassigned to order #%s.',
            $tracking,
            $waybill,
            $order->get_order_number()
        ) );
        $reassign_source->save();
        if ( $reassign_source->get_meta( '_wcfh_temporary_casa_shipment' ) && 'cancelled' !== $reassign_source->get_status() ) {
            $reassign_source->update_status( 'cancelled', 'NOORDER shipment reassigned to another order.' );
        }
    }
    $tracked[ $tracking ] = $row;
    update_option( 'wcfh_dhl_tracked', $tracked, false );

    $order->update_meta_data( '_wcfh_dhl_tracking', $tracking );
    if ( $order->get_meta( '_wcfh_temporary_casa_shipment' ) ) {
        $order->update_meta_data( '_wcfh_temporary_dhl_tracking', $tracking );
    }
    wcfh_dhl_store_order_aliases( $order, $tracking, array_merge( $row['aliases'], array( $waybill ) ), $waybill );
    wcfh_dhl_apply_tracked_metadata_to_order(
        $order,
        $tracking,
        $row,
        (string) ( $row['po'] ?? '' ),
        (string) ( $row['invoice'] ?? '' )
    );
    foreach ( $reassign_metadata as $meta_key => $meta_value ) {
        if ( in_array( $meta_key, array(
            '_wcfh_dhl_delivery_date',
            '_wcfh_dhl_delivered',
            '_wcfh_dhl_delivery_email_ts',
        ), true ) ) {
            continue;
        }
        if ( '' !== $meta_value && '' === trim( (string) $order->get_meta( $meta_key ) ) ) {
            $order->update_meta_data( $meta_key, $meta_value );
        }
    }
    if ( '' === trim( (string) $order->get_meta( '_wcfh_dhl_manually_linked' ) ) ) {
        $order->update_meta_data( '_wcfh_dhl_manually_linked', current_time( 'mysql' ) );
    }
    $ship_date = wcfh_dhl_ship_date_for_number( $tracking );
    if ( '' !== $ship_date && '' === trim( (string) $order->get_meta( '_wcfh_dhl_ship_date' ) ) ) {
        $order->update_meta_data( '_wcfh_dhl_ship_date', $ship_date );
    }
    $order->add_order_note( sprintf(
        'DHL identifiers manually linked by %s: tracking %s ↔ Waybill %s.',
        wp_get_current_user()->display_name,
        $tracking,
        $waybill
    ) );
    $order->save();
    foreach ( $temporary_sources as $temporary_source ) {
        if (
            $temporary_source->get_id() === $order->get_id()
            || $temporary_source->get_meta( '_wcfh_virtual_noorder' )
        ) {
            continue;
        }
        wcfh_dhl_transfer_newer_delivery_state( $order, $temporary_source );
        foreach ( array(
            '_wcfh_dhl_ship_date',
            '_wcfh_dhl_manually_linked',
            '_wcfh_casa_invoice',
            '_casafan_po_number',
            '_xero_invoice_number',
        ) as $transfer_key ) {
            if ( '' !== trim( (string) $order->get_meta( $transfer_key ) ) ) {
                continue;
            }
            $transfer_value = trim( (string) $temporary_source->get_meta( $transfer_key ) );
            if ( '' !== $transfer_value ) {
                $order->update_meta_data( $transfer_key, $transfer_value );
            }
        }
        $order->save();
        $temporary_source->add_order_note( sprintf(
            'DHL identifiers matched to real WooCommerce order #%s using its Casafan PO or invoice. Tracking %s and Waybill %s were transferred.',
            $order->get_order_number(),
            $tracking,
            $waybill
        ) );
        $temporary_source->update_status( 'cancelled', 'NOORDER shipment matched to an existing WooCommerce order.' );
    }
    return array(
        'order'    => $order,
        'tracking' => $tracking,
        'waybill'  => $waybill,
        'source_order_id' => $source_order->get_id(),
        'matched_po' => (string) $order->get_meta( '_casafan_po_number' ),
        'matched_casa_invoice' => (string) $order->get_meta( '_wcfh_casa_invoice' ),
        'matched_delivery_date' => (string) $order->get_meta( '_wcfh_dhl_delivery_date' ),
        'matched_refs' => strtolower( implode( ' ', array_filter( array(
            $order->get_meta( '_apc_consignment_number' ),
            $order->get_meta( '_apc_order_id' ),
            $order->get_meta( '_casafan_po_number' ),
            function_exists( 'wcfh_get_order_invoice_number' ) ? wcfh_get_order_invoice_number( $order ) : '',
        ) ) ) ),
        'reassigned_from_order_id' => $reassign_source ? $reassign_source->get_id() : 0,
        'reassigned_from_po' => (string) ( $reassign_metadata['_casafan_po_number'] ?? '' ),
        'reassigned_from_casa_invoice' => (string) ( $reassign_metadata['_wcfh_casa_invoice'] ?? '' ),
        'reassigned_from_refs' => $reassign_source ? strtolower( implode( ' ', array_filter( array(
            $reassign_source->get_meta( '_apc_consignment_number' ),
            $reassign_source->get_meta( '_apc_order_id' ),
            $reassign_source->get_meta( '_casafan_po_number' ),
            function_exists( 'wcfh_get_order_invoice_number' ) ? wcfh_get_order_invoice_number( $reassign_source ) : '',
        ) ) ) ) : '',
        'reassigned_from_fulfillment_status' => $reassign_source ? wcfh_get_order_fulfillment_status( $reassign_source ) : '',
        'reassigned_from_fulfillment_label' => $reassign_source ? ( wcfh_get_fulfillment_statuses()[ wcfh_get_order_fulfillment_status( $reassign_source ) ] ?? wcfh_get_order_fulfillment_status( $reassign_source ) ) : '',
        'reassigned_from_fulfillment_flag' => $reassign_source ? wcfh_get_fulfillment_flag_html( wcfh_get_order_fulfillment_status( $reassign_source ) ) : '',
        'reassigned_from_row_class' => $reassign_source
            ? (
                'completed' === $reassign_source->get_status()
                    ? 'wcfh-st-done'
                    : ( ( $reassign_source->get_meta( '_apc_consignment_number' ) || $reassign_source->get_meta( '_apc_order_id' ) )
                        ? ( $reassign_source->get_meta( '_wcfh_dn_sent_to' ) ? 'wcfh-st-dn' : 'wcfh-st-label' )
                        : '' )
            )
            : '',
    );
}

add_action( 'wp_ajax_wcfh_dhl_manual_link', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if ( ! $order_id || ! check_ajax_referer( 'wcfh_dhl_manual_link_' . $order_id, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Reload the Hub and try again.' ), 403 );
    }
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        wp_send_json_error( array( 'message' => 'A Casa or DHL email check is running. Please try again shortly.' ), 409 );
    }
    $manual_order = wc_get_order( $order_id );
    if ( ! $manual_order ) {
        $manual_order = wcfh_dhl_virtual_unmatched_order_by_id( $order_id );
    }
    $result = wcfh_dhl_manual_link_order(
        $manual_order,
        isset( $_POST['tracking'] ) ? wp_unslash( $_POST['tracking'] ) : '',
        isset( $_POST['waybill'] ) ? wp_unslash( $_POST['waybill'] ) : '',
        isset( $_POST['reassign_from_order_id'] ) ? absint( $_POST['reassign_from_order_id'] ) : 0,
        isset( $_POST['merge_into_tracking'] ) ? wp_unslash( $_POST['merge_into_tracking'] ) : ''
    );
    wcfh_dhl_release_lock();
    if ( is_wp_error( $result ) ) {
        $status = 'wcfh_dhl_manual_conflict' === $result->get_error_code() ? 409 : 400;
        $data = array( 'message' => $result->get_error_message() );
        $conflict = $result->get_error_data( $result->get_error_code() );
        if ( is_array( $conflict ) ) {
            $data['conflict_order'] = array(
                'id'     => absint( $conflict['order_id'] ?? 0 ),
                'number' => (string) ( $conflict['order_number'] ?? '' ),
                'url'    => esc_url_raw( (string) ( $conflict['order_url'] ?? '' ) ),
                'tracking' => (string) ( $conflict['existing_tracking'] ?? '' ),
                'waybill' => (string) ( $conflict['existing_waybill'] ?? '' ),
                'tracked_reference' => (string) ( $conflict['tracked_reference'] ?? '' ),
            );
        }
        wp_send_json_error( $data, $status );
    }
    $fulfillment_status = wcfh_get_order_fulfillment_status( $result['order'] );
    $delivery_tag       = wcfh_dhl_delivery_tag( $result['order'] );
    if (
        wcfh_dhl_order_is_delivered( $result['order'] )
        || ( $delivery_tag && 'unconfirmed' === $delivery_tag[0] )
    ) {
        $row_class = 'wcfh-st-delivered';
    } elseif ( $delivery_tag && in_array( $delivery_tag[0], array( 'today', 'later' ), true ) ) {
        $row_class = 'wcfh-st-today';
    } elseif ( 'completed' === $result['order']->get_status() ) {
        $row_class = 'wcfh-st-done';
    } else {
        $row_class = 'wcfh-st-dhl';
    }
    $ship_date = (string) $result['order']->get_meta( '_wcfh_dhl_ship_date' );
    $ship_dt   = DateTime::createFromFormat( '!Y-m-d', $ship_date, wp_timezone() );
    wp_send_json_success( array(
        'message'            => sprintf(
            'Order #%s now links DHL tracking %s to Waybill %s.',
            $result['order']->get_order_number(),
            $result['tracking'],
            $result['waybill']
        ),
        'tracking'           => $result['tracking'],
        'waybill'            => $result['waybill'],
        'source_order_id'    => $result['source_order_id'],
        'matched_po'         => $result['matched_po'],
        'matched_casa_invoice' => $result['matched_casa_invoice'],
        'matched_delivery_date' => $result['matched_delivery_date'],
        'matched_refs' => $result['matched_refs'],
        'reassigned_from_order_id' => $result['reassigned_from_order_id'],
        'reassigned_from_po' => $result['reassigned_from_po'],
        'reassigned_from_casa_invoice' => $result['reassigned_from_casa_invoice'],
        'reassigned_from_refs' => $result['reassigned_from_refs'],
        'reassigned_from_fulfillment_status' => $result['reassigned_from_fulfillment_status'],
        'reassigned_from_fulfillment_label' => $result['reassigned_from_fulfillment_label'],
        'reassigned_from_fulfillment_flag' => $result['reassigned_from_fulfillment_flag'],
        'reassigned_from_row_class' => $result['reassigned_from_row_class'],
        'matched_order_id'   => $result['order']->get_id(),
        'matched_order_number' => $result['order']->get_order_number(),
        'matched_order_url'  => $result['order']->get_edit_order_url(),
        'unlink_nonce'       => wp_create_nonce( 'wcfh_dhl_unlink_' . $result['order']->get_id() ),
        'fulfillment_status' => $fulfillment_status,
        'fulfillment_label'  => wcfh_get_fulfillment_statuses()[ $fulfillment_status ] ?? $fulfillment_status,
        'fulfillment_flag'   => wcfh_get_fulfillment_flag_html( $fulfillment_status ),
        'delivery_tag'       => $delivery_tag ? $delivery_tag[0] : '',
        'delivery_tag_label' => $delivery_tag ? $delivery_tag[1] : '',
        'row_class'          => $row_class,
        'ship_date'          => $ship_date,
        'ship_date_display'  => $ship_dt ? $ship_dt->format( 'd M y' ) : '—',
    ) );
} );

add_action( 'wp_ajax_wcfh_dhl_unlink_ajax', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
    }
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    if ( ! $order_id || ! check_ajax_referer( 'wcfh_dhl_unlink_' . $order_id, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Security verification failed. Reload the Hub and try again.' ), 403 );
    }
    if ( ! wcfh_dhl_acquire_lock( 5 ) ) {
        wp_send_json_error( array( 'message' => 'A Casa or DHL email check is running. Please try again shortly.' ), 409 );
    }
    $unlink_order = wc_get_order( $order_id );
    if ( ! $unlink_order ) {
        $virtual_order = wcfh_dhl_virtual_unmatched_order_by_id( $order_id );
        if ( ! $virtual_order ) {
            wcfh_dhl_release_lock();
            wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
        }
        $reference = (string) $virtual_order->get_meta( '_wcfh_temporary_order_reference' );
        $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
        $removed = 0;
        foreach ( $tracked as $number => $row ) {
            if ( (string) ( $row['noorder_reference'] ?? '' ) !== $reference ) {
                continue;
            }
            unset( $tracked[ $number ] );
            $removed++;
        }
        if ( ! $removed ) {
            wcfh_dhl_release_lock();
            wp_send_json_error( array( 'message' => 'NOORDER tracking row not found.' ), 404 );
        }
        update_option( 'wcfh_dhl_tracked', $tracked, false );
        wcfh_dhl_release_lock();
        wp_send_json_success( array(
            'message'            => sprintf( 'NOORDER %s tracking information removed from the Hub.', $reference ),
            'fulfillment_status' => 'unprocessed',
            'fulfillment_label'  => 'Unprocessed',
            'fulfillment_flag'   => wcfh_get_fulfillment_flag_html( 'unprocessed' ),
            'row_class'          => '',
            'remove_row'         => true,
        ) );
    }
    $result = wcfh_dhl_unlink_order_shipping( $unlink_order );
    wcfh_dhl_release_lock();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ), 404 );
    }
    wp_send_json_success( array(
        'message'            => sprintf( 'DHL shipping information removed from order #%s.', $result['order']->get_order_number() ),
        'fulfillment_status' => $result['fulfillment_status'],
        'fulfillment_label'  => wcfh_get_fulfillment_statuses()[ $result['fulfillment_status'] ] ?? $result['fulfillment_status'],
        'fulfillment_flag'   => $result['fulfillment_flag'],
        'row_class'          => 'completed' === $result['order']->get_status()
            ? 'wcfh-st-done'
            : ( ( $result['order']->get_meta( '_apc_consignment_number' ) || $result['order']->get_meta( '_apc_order_id' ) )
                ? ( $result['order']->get_meta( '_wcfh_dn_sent_to' ) ? 'wcfh-st-dn' : 'wcfh-st-label' )
                : '' ),
    ) );
} );

add_action( 'admin_post_wcfh_dn_unmark', function () {
    wcfh_dhl_guard( 'wcfh_dn_unmark' );
    $order = wc_get_order( absint( $_REQUEST['order_id'] ?? 0 ) );
    if ( $order ) {
        $order->delete_meta_data( '_wcfh_dn_sent_to' );
        if ( 'despatch' === (string) $order->get_meta( '_wcfh_fulfillment_status' ) ) {
            if ( '' !== (string) $order->get_meta( '_wcfh_dhl_tracking' ) ) {
                $order->update_meta_data( '_wcfh_fulfillment_status', 'dhl_shipped' );
            } else {
                $order->delete_meta_data( '_wcfh_fulfillment_status' );
            }
        }
        $order->add_order_note( 'DN Sent marker cleared manually.' );
        $order->save();
    }
    wcfh_dhl_back( 'DN Sent marker cleared.' );
} );

add_action( 'admin_post_wcfh_dhl_connect', function () {
    wcfh_dhl_guard( 'wcfh_dhl_connect' );
    $s = wcfh_dhl_settings();
    if ( ! $s['client_id'] || ! $s['client_secret'] ) {
        wcfh_dhl_back( 'Save the Google client ID and secret first.' );
    }
    $args = array(
        'client_id'     => $s['client_id'],
        'redirect_uri'  => wcfh_dhl_redirect_uri(),
        'response_type' => 'code',
        'scope'         => 'https://www.googleapis.com/auth/gmail.readonly',
        'access_type'   => 'offline',
        'prompt'        => 'select_account consent',
        'state'         => wp_create_nonce( 'wcfh_dhl_oauth' ),
    );
    if ( $s['gmail_account'] ) {
        $args['login_hint'] = $s['gmail_account'];
    }
    wp_redirect( 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( $args ) );
    exit;
} );

add_action( 'admin_post_wcfh_dhl_oauth', function () {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ), 'wcfh_dhl_oauth' ) ) {
        wp_die( 'Invalid request.' );
    }
    $s   = wcfh_dhl_settings();
    $res = wp_remote_post( 'https://oauth2.googleapis.com/token', array( 'timeout' => 30, 'body' => array(
        'code'          => sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ),
        'client_id'     => $s['client_id'],
        'client_secret' => $s['client_secret'],
        'redirect_uri'  => wcfh_dhl_redirect_uri(),
        'grant_type'    => 'authorization_code',
    ) ) );
    $body = is_wp_error( $res ) ? array() : json_decode( wp_remote_retrieve_body( $res ), true );
    if ( empty( $body['refresh_token'] ) ) {
        wcfh_dhl_back( 'Google did not return a refresh token. Try Connect again.' );
    }
    update_option( 'wcfh_dhl_refresh_token', $body['refresh_token'], false );
    delete_transient( 'wcfh_dhl_access_token' );
    wcfh_dhl_back( 'Gmail connected.' );
} );

add_action( 'admin_post_wcfh_dhl_disconnect', function () {
    wcfh_dhl_guard( 'wcfh_dhl_disconnect' );
    delete_option( 'wcfh_dhl_refresh_token' );
    delete_transient( 'wcfh_dhl_access_token' );
    wcfh_dhl_back( 'Gmail disconnected.' );
} );

// ---- Page ----

function wcfh_dhl_render_page() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    $s         = wcfh_dhl_settings();
    $connected = (bool) get_option( 'wcfh_dhl_refresh_token' );
    $post      = esc_url( admin_url( 'admin-post.php' ) );
    $secret    = function ( $value ) {
        return $value ? 'placeholder="(saved - leave blank to keep)"' : '';
    };

    echo '<div class="wrap"><h1>DHL Tracker</h1>';
    $dhl_notice = wcfh_dhl_consume_notice();
    if ( '' !== $dhl_notice ) {
        echo '<div class="notice notice-info"><p>' . esc_html( $dhl_notice ) . '</p></div>';
    }

    echo '<h2>Look up a tracking number</h2><form method="post" action="' . $post . '">';
    wp_nonce_field( 'wcfh_dhl_lookup' );
    echo '<input type="hidden" name="action" value="wcfh_dhl_lookup"><input type="text" name="tracking_number" class="regular-text" placeholder="00340434267299354911"> ';
    submit_button( 'Look up and email me', 'primary', '', false );
    echo '</form>';

    echo '<h2>Tracked shipments</h2>';
    $tracked = (array) get_option( 'wcfh_dhl_tracked', array() );
    if ( ! $tracked ) {
        echo '<p>None yet.</p>';
    } else {
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Number</th><th>Status</th><th>Est. delivery</th><th>Checked</th><th>Source</th></tr></thead><tbody>';
        foreach ( array_reverse( $tracked, true ) as $number => $row ) {
            printf(
                '<tr><td><a href="%s" target="_blank" rel="noopener">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_url( wcfh_dhl_track_url( (string) $number ) ),
                esc_html( (string) $number ),
                esc_html( $row['status'] ?? '' ),
                esc_html( ! empty( $row['delivered'] ) ? 'Delivered' : ( $row['estimated'] ?? '' ) ),
                esc_html( ! empty( $row['checked'] ) ? human_time_diff( $row['checked'] ) . ' ago' : '' ),
                esc_html( $row['source'] ?? '' )
            );
        }
        echo '</tbody></table>';
    }

    echo '<h2>Gmail</h2><p>Status: <strong>' . ( $connected ? 'Connected' : 'Not connected' ) . '</strong>. Checked hourly, Mon–Fri 8am–6pm, for inbox emails whose subject contains "' . esc_html( $s['subject_filter'] ) . '".</p>';
    echo '<form method="post" action="' . $post . '" style="display:inline">';
    wp_nonce_field( $connected ? 'wcfh_dhl_disconnect' : 'wcfh_dhl_connect' );
    echo '<input type="hidden" name="action" value="' . ( $connected ? 'wcfh_dhl_disconnect' : 'wcfh_dhl_connect' ) . '">';
    submit_button( $connected ? 'Disconnect Gmail' : 'Connect Gmail', 'secondary', '', false );
    echo '</form> <form method="post" action="' . $post . '" style="display:inline">';
    wp_nonce_field( 'wcfh_dhl_run_now' );
    echo '<input type="hidden" name="action" value="wcfh_dhl_run_now">';
    submit_button( 'Check now', 'secondary', '', false );
    echo '</form>';

    echo '<h2>Settings</h2><form method="post" action="' . $post . '">';
    wp_nonce_field( 'wcfh_dhl_save' );
    echo '<input type="hidden" name="action" value="wcfh_dhl_save"><table class="form-table">';
    $row = function ( $label, $html ) {
        echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>';
    };
    $row( 'DHL API', '<select name="api"><option value="parcel_de"' . selected( $s['api'], 'parcel_de', false ) . '>Parcel DE Tracking</option><option value="unified"' . selected( $s['api'], 'unified', false ) . '>Shipment Tracking - Unified</option></select>' );
    $row( 'DHL API key', '<input type="password" name="api_key" class="regular-text" autocomplete="off" ' . $secret( $s['api_key'] ) . '>' );
    $row( 'DHL business login (Parcel DE only)', '<input type="text" name="appname" value="' . esc_attr( $s['appname'] ) . '" placeholder="user" autocomplete="off"> <input type="password" name="app_password" autocomplete="off" ' . $secret( $s['app_password'] ) . '>' );
    $row( 'Recipient postcode (Parcel DE, optional)', '<input type="text" name="zip" value="' . esc_attr( $s['zip'] ) . '">' );
    $row( 'Gmail account to read', '<input type="email" name="gmail_account" class="regular-text" value="' . esc_attr( $s['gmail_account'] ) . '" placeholder="peter@henleyfan.com"> <span class="description">Save, then click Connect Gmail; Google will pre-select this account.</span>' );
    $row( 'Email results to', '<input type="email" name="notify_to" class="regular-text" value="' . esc_attr( $s['notify_to'] ) . '">' );
    $row( 'Email subject contains', '<input type="text" name="subject_filter" class="regular-text" value="' . esc_attr( $s['subject_filter'] ) . '">' );
    $row( 'Google OAuth client ID', '<input type="text" name="client_id" class="large-text" value="' . esc_attr( $s['client_id'] ) . '">' );
    $row( 'Google OAuth client secret', '<input type="password" name="client_secret" class="regular-text" autocomplete="off" ' . $secret( $s['client_secret'] ) . '>' );
    echo '</table><p class="description">The Google client must be a <em>Web application</em> with this authorised redirect URI: <code>' . esc_html( wcfh_dhl_redirect_uri() ) . '</code></p>';
    submit_button( 'Save settings' );
    echo '</form></div>';
}

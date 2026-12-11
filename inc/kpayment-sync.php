<?php
/**
 * KPayment background sync.
 *
 * Marks Bookings as paid even when the customer never comes back to /payment-callback/
 * (e.g. paid the QR in a banking app and closed the browser).
 *
 *  1. WP-Cron every 5 minutes: re-checks recent "wait" Bookings that have a KBank transaction ID.
 *  2. Webhook  POST /wp-json/kpayment/v1/notify : KBank "Notify URL". The payload is only used to
 *     find the Booking; payment is always re-checked with the KBank API, never trusted from the request.
 *
 * Include from functions.php:
 *     require_once __DIR__ . '/inc/kpayment-sync.php';
 */

if (!defined('ABSPATH')) {
    exit;
}

const KPAY_BOOKING_POST_TYPE = 'booking_logs';
const KPAY_STATUS_FIELD_KEY  = 'field_63e5777ab87d6'; // ACF "Status" (wait / paid / walkin)

function kpay_log($message, $booking_id = 0, $transaction_id = '') {
    error_log(sprintf(
        '[KPayment Sync] %s | booking_id=%d | transaction_id=%s',
        sanitize_text_field($message),
        absint($booking_id),
        sanitize_text_field((string) $transaction_id)
    ));
}

/**
 * KBank settings of a Booking's branch, Production or Sandbox.
 *
 * Environment:
 *  - $id contains "_test_" -> Sandbox, "_prod_" -> Production (an existing transaction is always
 *    checked where it was created, even if the branch Status was changed afterwards);
 *  - otherwise the branch ACF "status" field: "san" = Sandbox, anything else = Production.
 *
 * Returns array: env ('pro'|'san'), secret_key, public_key, mid, api_host, ui_host.
 */
function kpay_branch_config($pid, $id = '') {
    $cfg = array(
        'env'        => 'pro',
        'secret_key' => '',
        'public_key' => '',
        'mid'        => '',
        'api_host'   => 'https://kpaymentgateway-services.kasikornbank.com',
        'ui_host'    => 'https://kpaymentgateway.kasikornbank.com',
    );

    $id = (string) $id;
    if (strpos($id, '_test_') !== false) {
        $cfg['env'] = 'san';
    }

    $slug   = get_field('branch', $pid);
    $branch = $slug ? get_term_by('slug', $slug, 'branchs') : false;
    if (!$branch || is_wp_error($branch)) {
        kpay_log('Branch not found for booking; branch=' . (string) $slug, $pid, $id);
        return $cfg;
    }

    $acf_id = 'branchs_' . $branch->term_id;
    $get = function ($name) use ($acf_id, $branch) {
        $v = get_field($name, $acf_id);
        if ($v === null || $v === false || $v === '') {
            $v = get_field($name, $branch);
        }
        return trim((string) $v);
    };

    if (strpos($id, '_test_') !== false) {
        $env = 'san';
    } elseif (strpos($id, '_prod_') !== false) {
        $env = 'pro';
    } else {
        $env = ($get('status') === 'san') ? 'san' : 'pro';
    }

    $sfx = ($env === 'san') ? '_sanbox' : '';
    $cfg['env']        = $env;
    $cfg['secret_key'] = $get('secret_key' . $sfx);
    $cfg['public_key'] = $get('public_key' . $sfx);
    $cfg['mid']        = $get('mid' . $sfx);
    if ($env === 'san') {
        $cfg['api_host'] = 'https://dev-kpaymentgateway-services.kasikornbank.com';
        $cfg['ui_host']  = 'https://dev-kpaymentgateway.kasikornbank.com';
    }
    return $cfg;
}

/**
 * Ask KBank about one transaction ID. Returns the decoded object or null.
 */
function kpay_inquiry($id, $cfg, $is_qr) {
    // QR order/charge IDs use the "Inquiry QR Transaction" endpoint; card charges use the card endpoint.
    $url = $cfg['api_host'] . ($is_qr ? '/qr/v2/qr/' : '/card/v2/charge/') . rawurlencode($id);

    $response = wp_remote_get($url, array(
        'timeout'     => 20,
        'redirection' => 2,
        'headers'     => array(
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'no-cache',
            'x-api-key'     => $cfg['secret_key'],
        ),
    ));

    if (is_wp_error($response)) {
        return null;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response));

    return ($code >= 200 && $code < 300 && is_object($data)) ? $data : null;
}

/**
 * Re-check a Booking with KBank and mark it paid if a matching, paid transaction exists.
 * $extra_ids: IDs from a webhook (charge ID / order ID) to try first.
 * Returns true if the Booking is paid after the call.
 */
function kpay_verify_booking($pid, $extra_ids = array()) {
    $pid = absint($pid);
    if (!$pid || get_post_type($pid) !== KPAY_BOOKING_POST_TYPE) {
        return false;
    }
    if ((string) get_field('status', $pid) === 'paid') {
        return true;
    }

    $transition_id = (string) get_post_meta($pid, 'transition_id', true);
    $known_orders  = array_values(array_unique(array_filter(array_map('strval', array_merge(
        array($transition_id),
        (array) get_post_meta($pid, 'kpayment_qr_orders', false)
    )))));

    $candidates = array_values(array_unique(array_filter(array_map('strval', array_merge((array) $extra_ids, $known_orders)))));
    $candidates = array_slice($candidates, 0, 6);
    if (!$candidates) {
        return false;
    }

    $paid_states = array('authorized', 'captured', 'settled');
    $is_qr_booking = (bool) array_filter($known_orders, function ($o) { return strpos($o, 'order_') === 0; });

    foreach ($candidates as $id) {
        $cfg = kpay_branch_config($pid, $id);
        if ($cfg['secret_key'] === '') {
            kpay_log('Branch Secret Key is missing (' . $cfg['env'] . ')', $pid, $id);
            continue;
        }
        $data = kpay_inquiry($id, $cfg, $is_qr_booking || strpos($id, 'order_') === 0);
        if (!$data) {
            continue;
        }
        $status = isset($data->status) ? strtolower((string) $data->status) : '';
        $state  = isset($data->transaction_state) ? strtolower((string) $data->transaction_state) : '';
        if ($status !== 'success' || !in_array($state, $paid_states, true)) {
            continue;
        }

        // The transaction must belong to this Booking.
        $belongs = in_array($id, $known_orders, true);
        if (!$belongs && !empty($data->order_id)) {
            $belongs = in_array((string) $data->order_id, $known_orders, true);
        }
        if (!$belongs && isset($data->ref_1) && (string) $data->ref_1 === (string) $pid) {
            $belongs = true; // card charge created with ref_1 = Booking ID
        }
        if (!$belongs) {
            kpay_log('Paid transaction does not belong to this booking', $pid, $id);
            continue;
        }

        // Amount must cover the deposit, in THB.
        $expected = get_field('deposit', $pid);
        if ($expected === null || $expected === '' || $expected === false) {
            $expected = get_field('deposit', get_field('room', $pid));
        }
        $expected = round((float) str_replace(array(',', ' '), '', (string) $expected), 2);
        $paid     = isset($data->amount) ? round((float) $data->amount, 2) : -1;
        $currency = isset($data->currency) ? strtoupper((string) $data->currency) : 'THB';
        if ($expected <= 0 || $paid < $expected || $currency !== 'THB') {
            kpay_log(sprintf('Amount mismatch; expected=%.2f, paid=%.2f %s', $expected, $paid, $currency), $pid, $id);
            continue;
        }

        update_field(KPAY_STATUS_FIELD_KEY, 'paid', $pid);
        if ((string) get_field('status', $pid) !== 'paid') {
            kpay_log('Could not update ACF status to paid', $pid, $id);
            return false;
        }

        $ref = !empty($data->reference_order) ? (string) $data->reference_order : (!empty($data->id) ? (string) $data->id : $id);
        update_field('kpayment_ref_number', sanitize_text_field($ref), $pid);
        if (!empty($data->id)) {
            update_post_meta($pid, 'kpayment_charge_id', sanitize_text_field((string) $data->id));
            update_post_meta($pid, 'kpayment_env', $cfg['env']);
        }
        if (!get_post_meta($pid, 'paid_at', true)) {
            update_post_meta($pid, 'paid_at', current_time('mysql'));
        }
        if (get_post_status($pid) !== 'publish') {
            wp_update_post(array('ID' => $pid, 'post_status' => 'publish'));
        }

        kpay_log('Payment verified and booking marked paid', $pid, $id);
        return true;
    }

    return false;
}

/* ------------------------------------------------------------------------
 * 1) WP-Cron: every 5 minutes, re-check recent unpaid Bookings.
 * --------------------------------------------------------------------- */

add_filter('cron_schedules', function ($schedules) {
    $schedules['kpay_five_minutes'] = array('interval' => 300, 'display' => 'Every 5 minutes (KPayment)');
    return $schedules;
});

add_action('init', function () {
    if (!wp_next_scheduled('kpay_sync_pending')) {
        wp_schedule_event(time() + 60, 'kpay_five_minutes', 'kpay_sync_pending');
    }
});

add_action('kpay_sync_pending', function () {
    $ids = get_posts(array(
        'post_type'        => KPAY_BOOKING_POST_TYPE,
        'post_status'      => 'any',
        'fields'           => 'ids',
        'numberposts'      => 30,
        'orderby'          => 'date',
        'order'            => 'DESC',
        'no_found_rows'    => true,
        'suppress_filters' => true,
        'date_query'       => array(array('after' => '6 hours ago', 'inclusive' => true)),
        'meta_query'       => array(
            'relation' => 'AND',
            array('key' => 'status', 'value' => 'wait'),
            array('key' => 'transition_id', 'value' => '', 'compare' => '!='),
        ),
    ));

    foreach ($ids as $pid) {
        kpay_verify_booking($pid);
    }
});

/* ------------------------------------------------------------------------
 * 2) Webhook: KBank Notify URL -> https://booking.karaoke.co.th/wp-json/kpayment/v1/notify
 * --------------------------------------------------------------------- */

/**
 * Handle one KBank notify payload (array). Always returns normally; callers answer HTTP 200.
 */
function kpay_handle_notify($body, $source) {
    $body      = is_array($body) ? $body : array();
    $charge_id = isset($body['id']) ? sanitize_text_field((string) $body['id']) : '';
    $order_id  = isset($body['order_id']) ? sanitize_text_field((string) $body['order_id']) : '';
    $ref_1     = isset($body['ref_1']) ? absint($body['ref_1']) : 0;

    kpay_log(sprintf('Webhook received (%s); order_id=%s, ref_1=%s, status=%s, state=%s',
        $source,
        $order_id,
        $ref_1,
        isset($body['status']) ? sanitize_text_field((string) $body['status']) : '',
        isset($body['transaction_state']) ? sanitize_text_field((string) $body['transaction_state']) : ''
    ), $ref_1, $charge_id);

    // Find the Booking: card charge -> ref_1 / transition_id; QR -> order ID history.
    $pid = 0;
    if ($ref_1 && get_post_type($ref_1) === KPAY_BOOKING_POST_TYPE) {
        $pid = $ref_1;
    }
    foreach (array(array('transition_id', $charge_id), array('transition_id', $order_id), array('kpayment_qr_orders', $order_id)) as $lookup) {
        if ($pid || $lookup[1] === '') {
            continue;
        }
        $found = get_posts(array(
            'post_type'        => KPAY_BOOKING_POST_TYPE,
            'post_status'      => 'any',
            'fields'           => 'ids',
            'numberposts'      => 1,
            'no_found_rows'    => true,
            'suppress_filters' => true,
            'meta_key'         => $lookup[0],
            'meta_value'       => $lookup[1],
        ));
        $pid = $found ? (int) $found[0] : 0;
    }

    if (!$pid) {
        kpay_log('Webhook: booking not found; order_id=' . $order_id, 0, $charge_id);
        return;
    }

    $paid = kpay_verify_booking($pid, array($charge_id, $order_id));
    kpay_log('Webhook processed; booking ' . ($paid ? 'paid' : 'not paid'), $pid, $charge_id);
}

// 2a) REST route: https://booking.karaoke.co.th/wp-json/kpayment/v1/notify
add_action('rest_api_init', function () {
    register_rest_route('kpayment/v1', '/notify', array(
        'methods'             => 'POST',
        'permission_callback' => '__return_true', // payload is never trusted; we re-check with KBank
        'callback'            => function (WP_REST_Request $request) {
            $body = $request->get_json_params();
            kpay_handle_notify(is_array($body) ? $body : $request->get_params(), 'rest');
            return new WP_REST_Response(array('received' => true), 200);
        },
    ));
});

// 2b) URL given to KBank: https://booking.karaoke.co.th/payment-notify  (POST only; GET falls through to WordPress)
// Runs on wp_loaded (after init), so ACF get_field() is ready; on early init it returns empty values.
add_action('wp_loaded', function () {
    if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
        return;
    }
    $path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
    if (untrailingslashit((string) $path) !== '/payment-notify') {
        return;
    }

    $raw  = file_get_contents('php://input');
    $body = json_decode((string) $raw, true);
    if (!is_array($body)) {
        $body = wp_unslash($_POST);
    }

    kpay_handle_notify($body, 'payment-notify');

    nocache_headers();
    status_header(200);
    header('Content-Type: application/json; charset=UTF-8');
    echo wp_json_encode(array('received' => true));
    exit;
});
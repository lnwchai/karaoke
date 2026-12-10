<?php
/**
 * Template Name: Payment Callback
 *
 * KBank Payment Gateway callback / payment-result verification.
 *
 * Flows that reach this template (from this theme):
 *  - Card, no 3DS : main.js redirects  GET  /payment-callback/?logid={booking_id}
 *  - Card, 3DS    : KBank POSTs back   POST /payment-callback/  (objectId, status) — may have no logid
 *  - QR           : kpayment.min.js    POST /payment-callback/?logid={booking_id}&type=qr
 *
 * The payment is never trusted from the request; it is always re-checked against the KBank API
 * using the transaction ID saved on the Booking (post meta `transition_id`).
 */

nocache_headers();

$booking_post_type = 'booking_logs';

$pid  = isset($_GET['logid']) ? absint($_GET['logid']) : 0;
$type = isset($_GET['type']) ? sanitize_key(wp_unslash($_GET['type'])) : 'card';
$type = ($type === 'qr') ? 'qr' : 'card';

$posted_object_id = isset($_POST['objectId']) ? sanitize_text_field(wp_unslash($_POST['objectId'])) : '';

$payment_page = home_url('/booking/payment/');
$success_page = home_url('/booking/success/');

$redirect_payment = static function ($booking_id) use ($payment_page) {
    $url = $booking_id ? add_query_arg('logid', absint($booking_id), $payment_page) : $payment_page;
    wp_safe_redirect($url);
    exit;
};

$redirect_success = static function ($booking_id) use ($success_page) {
    wp_safe_redirect(add_query_arg('logid', absint($booking_id), $success_page));
    exit;
};

$payment_log = static function ($message, $booking_id = 0, $transaction_id = '') {
    error_log(sprintf(
        '[KPayment Callback] %s | booking_id=%d | transaction_id=%s',
        sanitize_text_field($message),
        absint($booking_id),
        sanitize_text_field((string) $transaction_id)
    ));
};

/*
 * Card 3DS: KBank posts back to the URL configured for the merchant, which may not carry ?logid=.
 * Find the Booking that owns this charge ID instead (the ID was saved by change_card_request()).
 */
if (!$pid && $posted_object_id !== '' && $type === 'card') {
    $found = get_posts(array(
        'post_type'        => $booking_post_type,
        'post_status'      => 'any',
        'meta_key'         => 'transition_id',
        'meta_value'       => $posted_object_id,
        'fields'           => 'ids',
        'numberposts'      => 1,
        'no_found_rows'    => true,
        'suppress_filters' => true,
    ));
    $pid = $found ? (int) $found[0] : 0;
}

if (!$pid || get_post_type($pid) !== $booking_post_type) {
    $payment_log('Missing or invalid booking ID', $pid, $posted_object_id);
    wp_safe_redirect($payment_page);
    exit;
}

// Already paid (e.g. the customer refreshed this page): no need to ask KBank again.
if ((string) get_field('status', $pid) === 'paid') {
    $payment_log('Booking already paid; redirect to success', $pid);
    $redirect_success($pid);
}

$transition_id = (string) get_post_meta($pid, 'transition_id', true);
if ($transition_id === '') {
    $payment_log('Transaction ID is missing from booking post meta', $pid);
    $redirect_payment($pid);
}

// A posted objectId must be the transaction created for this Booking.
if ($type === 'card' && $posted_object_id !== '' && !hash_equals($transition_id, $posted_object_id)) {
    $payment_log('Posted objectId does not match saved transition_id', $pid, $posted_object_id);
    $redirect_payment($pid);
}

$branch_slug = get_field('branch', $pid);
$branch      = $branch_slug ? get_term_by('slug', $branch_slug, 'branchs') : false;

if (!$branch || is_wp_error($branch)) {
    $payment_log('Branch not found for booking', $pid, $transition_id);
    $redirect_payment($pid);
}

/*
 * Production / Sandbox.
 * Branch (taxonomy "branchs") ACF fields:
 *   status            : pro = Production, san = Sandbox
 *   secret_key        : production secret key
 *   secret_key_sanbox : sandbox secret key
 *
 * The saved transaction ID decides first, because KBank IDs carry the environment
 * ("chrg_test_..." / "order_test_..." in Sandbox, "..._prod_..." in Production). A booking
 * made while the branch was in Sandbox is still checked against Sandbox after the branch
 * is switched back to Production, and the other way round.
 * The branch setting is used only when the ID does not say.
 */
$branch_acf_id = 'branchs_' . $branch->term_id;
$branch_mode   = (string) get_field('status', $branch_acf_id);
if ($branch_mode === '') {
    $branch_mode = (string) get_field('status', $branch);
}

if (strpos($transition_id, '_test_') !== false) {
    $kpay_env = 'san';
} elseif (strpos($transition_id, '_prod_') !== false) {
    $kpay_env = 'pro';
} else {
    $kpay_env = ($branch_mode === 'san') ? 'san' : 'pro';
}

$key_field  = ($kpay_env === 'san') ? 'secret_key_sanbox' : 'secret_key';
$secret_key = (string) get_field($key_field, $branch_acf_id);
if ($secret_key === '') {
    $secret_key = (string) get_field($key_field, $branch);
}
if ($secret_key === '') {
    $payment_log('Branch ' . $key_field . ' is missing (' . $kpay_env . ')', $pid, $transition_id);
    $redirect_payment($pid);
}

$kpay_host = ($kpay_env === 'san')
    ? 'https://dev-kpaymentgateway-services.kasikornbank.com'
    : 'https://kpaymentgateway-services.kasikornbank.com';

// Pick the endpoint from the saved ID itself: QR orders are "order_...", card charges are "chrg_...".
if (strpos($transition_id, 'order_') === 0) {
    $type = 'qr';
} elseif (strpos($transition_id, 'chrg_') === 0) {
    $type = 'card';
}

/*
 * IDs to check with KBank.
 *  - Card: the saved charge ID.
 *  - QR  : the saved order ID, every earlier QR order created for this Booking (Payment Loading can be
 *          reopened, which creates a new order), and the chargeId KBank's QR form posts back.
 * QR uses the "Inquiry QR Transaction" endpoint /qr/v2/qr/{charge_id | order_id}, which returns
 * transaction_state. The old /qr/v2/order/ endpoint only describes the order and never says whether it was paid.
 */
$candidate_ids = array($transition_id);
$known_orders  = array($transition_id);

if ($type === 'qr') {
    $old_orders   = array_reverse((array) get_post_meta($pid, 'kpayment_qr_orders', false));
    $known_orders = array_values(array_unique(array_filter(array_map('strval', array_merge($known_orders, $old_orders)))));
    $candidate_ids = $known_orders;

    $posted_charge_id = isset($_POST['chargeId']) ? sanitize_text_field(wp_unslash($_POST['chargeId'])) : '';
    if ($posted_charge_id !== '' && strpos($posted_charge_id, 'chrg_') === 0) {
        array_unshift($candidate_ids, $posted_charge_id);
    }
    $candidate_ids = array_slice(array_values(array_unique($candidate_ids)), 0, 6);
}

$endpoint = ($type === 'qr')
    ? $kpay_host . '/qr/v2/qr/'
    : $kpay_host . '/card/v2/charge/';

// Paid states. Settled / Captured cover a revisit after KBank's settlement.
$paid_states = array('authorized', 'captured', 'settled');
$transaction = null;

foreach ($candidate_ids as $candidate_id) {
    $response = wp_remote_get($endpoint . rawurlencode($candidate_id), array(
        'timeout'     => 20,
        'redirection' => 2,
        'headers'     => array(
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'no-cache',
            'x-api-key'     => $secret_key,
        ),
    ));

    if (is_wp_error($response)) {
        $payment_log('KBank API request failed: ' . $response->get_error_message(), $pid, $candidate_id);
        continue;
    }

    $http_code = (int) wp_remote_retrieve_response_code($response);
    $body      = wp_remote_retrieve_body($response);
    $data      = json_decode($body);

    if ($http_code < 200 || $http_code >= 300 || !is_object($data)) {
        $payment_log('Invalid KBank API response; HTTP ' . $http_code . ' (' . $type . ') body=' . substr($body, 0, 300), $pid, $candidate_id);
        continue;
    }

    $api_status = isset($data->status) ? strtolower((string) $data->status) : 'missing';
    $state      = isset($data->transaction_state) ? strtolower((string) $data->transaction_state) : 'missing';

    // Debug: what KBank returned (no card data / keys). Remove once QR and card are confirmed.
    $payment_log('KBank response (' . $type . ', ' . $kpay_env . '): ' . wp_json_encode(array(
        'fields'            => array_keys(get_object_vars($data)),
        'status'            => $api_status,
        'transaction_state' => $state,
        'amount'            => isset($data->amount) ? $data->amount : null,
        'currency'          => isset($data->currency) ? $data->currency : null,
        'id'                => isset($data->id) ? $data->id : null,
        'order_id'          => isset($data->order_id) ? $data->order_id : null,
        'reference_order'   => isset($data->reference_order) ? $data->reference_order : null,
        'ref_1'             => isset($data->ref_1) ? $data->ref_1 : null,
        'expected_deposit'  => get_field('deposit', $pid),
    )), $pid, $candidate_id);

    if ($api_status !== 'success' || !in_array($state, $paid_states, true)) {
        continue;
    }

    // A QR charge must belong to one of this Booking's orders.
    if ($type === 'qr' && strpos($candidate_id, 'chrg_') === 0) {
        $charge_order = isset($data->order_id) ? (string) $data->order_id : '';
        if ($charge_order === '' || !in_array($charge_order, $known_orders, true)) {
            $payment_log('QR charge does not belong to this booking; order_id=' . $charge_order, $pid, $candidate_id);
            continue;
        }
    }

    $transaction   = $data;
    $transition_id = $candidate_id;
    break;
}

if (!$transaction) {
    $payment_log('Transaction not paid (checked ' . count($candidate_ids) . ' ID)', $pid, implode(',', $candidate_ids));
    $redirect_payment($pid);
}

// Card charges are created with ref_1 = Booking ID.
if ($type === 'card' && isset($transaction->ref_1) && (string) $transaction->ref_1 !== '') {
    if ((string) $transaction->ref_1 !== (string) $pid) {
        $payment_log('KBank ref_1 does not match booking ID', $pid, $transition_id);
        $redirect_payment($pid);
    }
}

/*
 * Amount check. change_card_request() takes amount and currency from the browser, so a tampered
 * request could create a cheaper charge for this Booking. Compare with the deposit saved on the Booking.
 */
$expected_amount = get_field('deposit', $pid);
if ($expected_amount === null || $expected_amount === '' || $expected_amount === false) {
    $expected_amount = get_field('deposit', get_field('room', $pid));
}
$expected_amount = round((float) str_replace(array(',', ' '), '', (string) $expected_amount), 2);
$paid_amount     = isset($transaction->amount) ? round((float) $transaction->amount, 2) : -1;
$paid_currency   = isset($transaction->currency) ? strtoupper((string) $transaction->currency) : 'THB';

if ($expected_amount <= 0 || $paid_amount < $expected_amount || $paid_currency !== 'THB') {
    $payment_log(
        sprintf('Amount mismatch; expected=%.2f THB, paid=%.2f %s', $expected_amount, $paid_amount, $paid_currency),
        $pid,
        $transition_id
    );
    $redirect_payment($pid);
}

// Mark paid. post_date is kept as the booking time (it is part of the Reservation No.); payment time goes to meta.
// Field key of "Status" (Booking logs group, Button Group: wait / paid / walkin) — avoids name lookup issues.
$updated = update_field('field_63e5777ab87d6', 'paid', $pid);
if (!$updated && (string) get_field('status', $pid) !== 'paid') {
    $payment_log('Could not update ACF status to paid', $pid, $transition_id);
    $redirect_payment($pid);
}

// KBank reference for this payment, shown in the Booking (ACF "kpayment_ref_number").
// reference_order is the merchant reference KBank shows in its back office; fall back to the charge / order ID.
$kpayment_ref = '';
if (!empty($transaction->reference_order)) {
    $kpayment_ref = (string) $transaction->reference_order;
} elseif (!empty($transaction->id)) {
    $kpayment_ref = (string) $transaction->id;
} else {
    $kpayment_ref = (string) $transition_id;
}
update_field('kpayment_ref_number', sanitize_text_field($kpayment_ref), $pid);
if (!empty($transaction->id)) {
    update_post_meta($pid, 'kpayment_charge_id', sanitize_text_field((string) $transaction->id));
}

update_post_meta($pid, 'kpayment_env', $kpay_env);

if (!get_post_meta($pid, 'paid_at', true)) {
    update_post_meta($pid, 'paid_at', current_time('mysql'));
}

if (get_post_status($pid) !== 'publish') {
    $post_update = wp_update_post(array(
        'ID'          => $pid,
        'post_status' => 'publish',
    ), true);

    if (is_wp_error($post_update)) {
        $payment_log('Could not publish booking: ' . $post_update->get_error_message(), $pid, $transition_id);
        $redirect_payment($pid);
    }
}

$payment_log('Payment verified and booking marked paid (' . $kpay_env . ')', $pid, $transition_id);
$redirect_success($pid);
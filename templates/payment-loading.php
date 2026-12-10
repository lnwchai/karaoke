<?php
/**
 * Template Name: Payment Loading
 */

$pid  = isset($_GET['logid']) ? absint($_GET['logid']) : 0;
$type = isset($_GET['type']) ? sanitize_text_field($_GET['type']) : 'qr';
$room = get_field('room', $pid);

// Deposit of the room; fall back to the deposit saved on the Booking itself.
$amount = get_field('deposit', $room);
if ($amount === null || $amount === false || $amount === '') {
    $amount = get_field('deposit', $pid);
}
$amount = str_replace(array(',', ' '), '', (string) $amount);

// Production / Sandbox keys and hosts, chosen by the branch "Status" field (pro / san).
// kpay_branch_config() is in inc/kpayment-sync.php (loaded from functions.php).
if (function_exists('kpay_branch_config')) {
    $kpay = kpay_branch_config($pid);
} else {
    error_log('[KPayment Loading] inc/kpayment-sync.php is not loaded');
    wp_die(esc_html__('Payment is temporarily unavailable. Please try again later.', 'karaoke'));
}
$secret_key = $kpay['secret_key'];
$public_key = $kpay['public_key'];
$mid        = $kpay['mid'];
$kpay_js    = $kpay['ui_host'] . '/ui/v2/kpayment.min.js';
$branch_label = strtoupper((string) get_field('branch', $pid)) . ($kpay['env'] === 'san' ? ' SANDBOX' : '');
?>
<?php get_header(); ?>
<main id="main" class="site-main page-main">
    <div class="payment-action">
        <div class="icon">
            <img src="https://booking.karaoke.co.th/wp-content/uploads/2023/06/loading-circle.gif" alt="" srcset="">
        </div>
        <div class="info">
            <h3><?php echo __('Processing, please wait', 'karaoke'); ?></h3>
        </div>
        <div class="back-home">
            <a href="<?php echo esc_url( home_url('/') ); ?>"><?php echo esc_html__('Back to home', 'karaoke'); ?></a>
        </div>
    </div>
    <?php if( $type == 'qr' ): ?>
        <?php
        $field = array(
            "amount" => $amount,
            "currency" => 'THB',
            "description" => get_the_title( $pid ),
            "source_type" => "qr",
            // Must be unique per order: the old "BOOKING-{id}{Ymd}" failed when the page was opened twice in a day.
            "reference_order" => "BOOKING-".$pid."-".current_time('YmdHis')
        );

        $curl = curl_init();

        curl_setopt_array($curl, array(
            CURLOPT_URL => $kpay['api_host'] . '/qr/v2/order',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode( $field ),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'x-api-key: ' .  $secret_key
            ),
        ));

        $response = curl_exec($curl);
        curl_close($curl);
        $data = json_decode($response);
        if ( is_object( $data ) && !empty( $data->id ) ) {
            update_post_meta( $pid, 'transition_id', $data->id );
            // Keep every QR order of this Booking, so Payment Callback can still find one that was paid
            // even if this page was opened again and a newer order replaced transition_id.
            add_post_meta( $pid, 'kpayment_qr_orders', $data->id );
            update_post_meta( $pid, 'kpayment_env', $kpay['env'] );
        } else {
            error_log( '[KPayment Loading] QR order create failed (' . $kpay['env'] . ') | booking_id=' . absint( $pid ) . ' | response=' . substr( (string) $response, 0, 300 ) );
            $data = (object) array( 'id' => '' );
        }
        ?>
        <form method="POST" action="/payment-callback/?logid=<?php echo $pid; ?>&type=qr">
            <script type="text/javascript"
                src="<?php echo esc_url( $kpay_js ); ?>"
                data-apikey="<?php echo esc_attr( $public_key ); ?>"
                data-amount="<?php echo esc_attr( $amount ); ?>"
                data-currency="THB"
                data-payment-methods="qr"
                data-name="URBAN BUSSINESS GROUP ( QR <?php echo esc_attr( $branch_label ); ?> )"
                data-order-id="<?php echo esc_attr( $data->id ); ?>">
            </script>
        </form>
    <?php else: ?>
        <form method="POST" onsubmit="return kpaymentForm( this );" >
            <script type="text/javascript" src="<?php echo esc_url( $kpay_js ); ?>"
            data-apikey="<?php echo esc_attr( $public_key ); ?>"
            data-amount="<?php echo esc_attr( $amount ); ?>"
            data-currency="THB"
            data-payment-methods="card"
            data-name="URBAN BUSSINESS GROUP ( <?php echo esc_attr( $branch_label ); ?> )"
            data-mid="<?php echo esc_attr( $mid ); ?>">
            </script>
            <input type="hidden" class="payment-id" value="<?php echo $pid; ?>">
        </form>
    <?php endif; ?>
    <script>
        window.onload = setTimeout( function(){
            const payBtn = document.querySelector('.pay-button');
            if( payBtn != null ){
                payBtn.click();
            }
        }, 3000);
    </script>
</main>
<?php get_footer(); ?>
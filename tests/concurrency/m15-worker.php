<?php
/**
 * Race one close and settle an allowed order before the connection closes.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';
$order                  = wc_get_order( (int) $args[0] );
$veto                   = Payment_Veto::check( $order, 'close', array( 'amount' => null, 'method' => null, 'cashier_id' => 1 ) );
$answer                 = array( 'order' => $order->get_id(), 'result' => 'allowed' );
if ( null === $veto ) {
	$order->set_status( 'completed' );
	$order->save();
} else {
	$answer['result'] = $veto->get_error_code();
	$credit           = $veto->get_error_data()['detail']['store_credit'] ?? array();
	if ( isset( $credit['applied_now'] ) ) {
		$answer['applied_now'] = $credit['applied_now'];
	}
}
WP_CLI::line( wp_json_encode( $answer ) );

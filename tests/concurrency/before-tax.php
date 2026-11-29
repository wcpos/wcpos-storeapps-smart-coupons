<?php
/**
 * Check a before-tax shortfall after Smart Coupons loads with the option enabled.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';
$fixtures               = array( 'product' => 0, 'coupons' => array(), 'orders' => array(), 'pass' => false );
try {
	$product = new WC_Product_Simple();
	$product->set_name( 'Before-tax contract product' );
	$product->set_regular_price( '100' );
	$product->set_tax_status( 'none' );
	$fixtures['product'] = $product->save();

	$code   = 'before-tax-' . wp_generate_uuid4();
	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	$coupon->set_discount_type( 'smart_coupon' );
	$coupon->set_amount( '50' );
	$fixtures['coupons'][] = $coupon->save();

	$order = new WC_Order();
	$order->set_created_via( 'woocommerce-pos' );
	$order->set_status( 'pos-open' );
	$fixtures['orders'][] = $order->save();
	$order->add_product( $product, 1 );
	$order->calculate_totals();
	$order->save();
	$result = $order->apply_coupon( $code );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
	$items = array_values( $order->get_items( 'coupon' ) );
	if ( 1 !== count( $items ) || 50.0 !== (float) $items[0]->get_discount() ) {
		throw new RuntimeException( 'Expected a 50 credit line before the balance change.' );
	}
	$coupon->set_amount( '20' );
	$coupon->save();
	$veto  = Payment_Veto::check( $order, 'close', array( 'amount' => null, 'method' => null, 'cashier_id' => 1 ) );
	$fresh = wc_get_order( $order->get_id() );

	$fixtures['result']       = is_wp_error( $veto ) ? $veto->get_error_code() : 'allowed';
	$fixtures['applied_now']  = is_wp_error( $veto ) ? ( $veto->get_error_data()['detail']['store_credit']['applied_now'] ?? null ) : null;
	$fixtures['total']        = (float) $fresh->get_total();
	$fixtures['contribution'] = (float) ( $fresh->get_meta( 'smart_coupons_contribution' )[ $code ] ?? 0 );
	$fixtures['pass']         = 'wcpos_store_credit_insufficient' === $fixtures['result'] && 20.0 === $fixtures['applied_now'] && 80.0 === $fixtures['total'] && 20.0 === $fixtures['contribution'];
} catch ( Throwable $error ) {
	$fixtures['error'] = $error->getMessage();
}
WP_CLI::line( wp_json_encode( $fixtures ) );

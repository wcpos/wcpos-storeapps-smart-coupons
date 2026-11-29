<?php
/**
 * Create or delete committed M15 fixtures in the development environment.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$cleanup = static function ( array $fixtures ) {
	foreach ( $fixtures['orders'] as $id ) {
		wc_get_order( $id )->delete( true );
	}
	foreach ( $fixtures['coupons'] as $id ) {
		( new WC_Coupon( $id ) )->delete( true );
	}
	if ( $fixtures['product'] ) {
		wc_get_product( $fixtures['product'] )->delete( true );
	}
};

if ( 'cleanup' === ( $args[0] ?? '' ) ) {
	$cleanup( json_decode( $args[1], true ) );
	return;
}

$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';
$fixtures               = array( 'product' => 0, 'coupons' => array(), 'orders' => array() );
try {
	$product = new WC_Product_Simple();
	$product->set_name( 'M15 concurrency product' );
	$product->set_regular_price( '100' );
	$fixtures['product'] = $product->save();
	$prefix              = 'm15-' . wp_generate_uuid4();
	foreach ( array( 's' => '50', 'a' => '100', 'b' => '100' ) as $name => $balance ) {
		$coupon = new WC_Coupon();
		$coupon->set_code( "$prefix-$name" );
		$coupon->set_discount_type( 'smart_coupon' );
		$coupon->set_amount( $balance );
		$fixtures['coupons'][ $name ] = $coupon->save();
	}
	foreach ( array( array( 's' ), array( 's' ), array( 'a', 'b' ), array( 'b', 'a' ) ) as $names ) {
		$order = new WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$fixtures['orders'][] = $order->save();
		$order->add_product( $product, count( $names ) );
		$order->calculate_totals();
		$order->save();
		foreach ( $names as $name ) {
			$result = $order->apply_coupon( "$prefix-$name" );
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( $result->get_error_message() );
			}
		}
		$items = array_values( wc_get_order( $order->get_id() )->get_items( 'coupon' ) );
		foreach ( $names as $index => $name ) {
			$expected = 's' === $name ? 50.0 : 100.0;
			if ( "$prefix-$name" !== $items[ $index ]->get_code() || $expected !== (float) $items[ $index ]->get_discount() ) {
				throw new RuntimeException( 'Fixture does not hold the expected credit.' );
			}
		}
	}
	WP_CLI::line( wp_json_encode( $fixtures ) );
} catch ( Throwable $error ) {
	$cleanup( $fixtures );
	throw $error;
}

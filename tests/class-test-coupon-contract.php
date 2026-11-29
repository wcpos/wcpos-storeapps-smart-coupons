<?php
/**
 * Integration tests for the WCPOS coupon contract.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

use WCPOS\WooCommercePOS\API\V2\Coupon_Types_Controller;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;

/** Exercise the registered filters with WooCommerce and StoreApps. */
class Test_Coupon_Contract extends WP_UnitTestCase {
	private const DESCRIPTOR = array(
		'type'     => 'smart_coupon',
		'calc'     => 'store',
		'offline'  => 'none',
		'provider' => 'wcpos-storeapps-smart-coupons',
	);

	private $previous_uri;

	/** Use the same front-end checkout context as the POS coupon form. */
	public function set_up(): void {
		parent::set_up();
		$this->previous_uri     = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';
	}

	/** Named locks outlive the test transaction. */
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'SELECT RELEASE_ALL_LOCKS()' );
		if ( null === $this->previous_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->previous_uri;
		}
		parent::tear_down();
	}

	/** Sign in for a coupon-types or current-revision REST read. */
	private function sign_in(): void {
		$user = wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'read_private_shop_orders' );
	}

	/** Create a real store-credit coupon (or the standard-discount control). */
	private function coupon( string $code = 'contract-credit', string $balance = '50', string $type = 'smart_coupon' ): WC_Coupon {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $balance );
		$coupon->save();
		return $coupon;
	}

	/** Build a saved POS order and let the real plugins calculate each line. */
	private function order( array $coupons, string $price = '100' ): WC_Order {
		$product = new WC_Product_Simple();
		$product->set_name( 'Contract product' );
		$product->set_regular_price( $price );
		$product->save();
		$order = new WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();
		foreach ( $coupons as $coupon ) {
			$this->assertNotWPError( $order->apply_coupon( $coupon->get_code() ) );
		}
		return $order;
	}

	/** Simulate a balance spent on another order. */
	private function set_balance( WC_Coupon $coupon, string $balance ): void {
		$coupon->set_amount( $balance );
		$coupon->save();
	}

	/** Ask the registered veto filter as core would. */
	private function veto( WC_Order $order, string $kind = 'close', bool $offline = false ) {
		$context = array( 'amount' => null, 'method' => null, 'cashier_id' => 1 );
		if ( 'record' === $kind ) {
			$context['recorded_offline'] = $offline;
		}
		return apply_filters( 'wcpos_payment_pre_capture', null, $order, $kind, $context );
	}

	/** Detect even a same-second save; compare the persisted timestamp and item ids too. */
	private function snapshot( WC_Order $order ): array {
		$fresh = wc_get_order( $order->get_id() );
		return array( did_action( 'woocommerce_before_order_object_save' ), (string) $fresh->get_date_modified(), array_keys( $fresh->get_items( 'coupon' ) ) );
	}

	/** Read the revision with the same serializer as the payment gate. */
	private function revision( WC_Order $order ): string {
		$state = Order_Serializer::current_state( $order->get_id() );
		$this->assertNotWPError( $state );
		return $state['revision'];
	}

	/** Check the single-shortfall response and persisted new totals. */
	private function assert_recomputed( $error, WC_Order $order, WC_Coupon $coupon ): void {
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
		$this->assertSame( __( 'The store credit balance has changed since it was added. The order total has been updated; take the new amount.', 'wcpos-storeapps-smart-coupons' ), $error->get_error_message() );
		$code = wc_format_coupon_code( $coupon->get_code() );
		$this->assertSame( array( 'code' => $code, 'applied_before' => 50.0, 'applied_now' => 20.0 ), $error->get_error_data()['detail']['store_credit'] );
		$fresh = wc_get_order( $order->get_id() );
		$items = array_values( $fresh->get_items( 'coupon' ) );
		$this->assertCount( 1, $items );
		$this->assertSame( $code, $items[0]->get_code() );
		$this->assertSame( 20.0, (float) $items[0]->get_discount() );
		$this->assertSame( 80.0, (float) $fresh->get_total() );
		$this->assertSame( 20.0, (float) $fresh->get_meta( 'smart_coupons_contribution' )[ $code ] );
	}

	/** Keep earlier providers before the single StoreApps declaration. */
	public function test_declares_smart_coupon_type(): void {
		$first = array( 'type' => 'other' );
		$this->assertSame( array( $first, self::DESCRIPTOR ), apply_filters( 'wcpos_coupon_type_descriptors', array( $first ) ) );
	}

	/** Do not coerce a malformed declaration list. */
	public function test_declaration_leaves_non_array_input_alone(): void {
		$this->assertSame( 'unchanged', apply_filters( 'wcpos_coupon_type_descriptors', 'unchanged' ) );
	}

	/** Dispatch an administrator's GET through the core controller. */
	public function test_coupon_types_route_lists_smart_coupon(): void {
		$this->sign_in();
		$server = rest_get_server();
		( new Coupon_Types_Controller() )->register_routes();
		$response = $server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/coupon-types' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['schema'] );
		$this->assertContains( self::DESCRIPTOR, $response->get_data()['coupon_types'] );
	}

	/** An earlier refusal wins before any SQL including GET_LOCK. */
	public function test_veto_passes_through_existing_error(): void {
		global $wpdb;
		$order   = $this->order( array( $this->coupon() ) );
		$error   = new WP_Error( 'earlier', 'Earlier refusal' );
		$queries = $wpdb->num_queries;
		$this->assertSame( $error, apply_filters( 'wcpos_payment_pre_capture', $error, $order, 'close', array() ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	/** Orders without outstanding POS store credit. */
	public static function ignored_orders(): array {
		return array( array( 'non-pos' ), array( 'standard' ), array( 'deducted' ) );
	}

	/**
	 * No change to unrelated or settled orders.
	 *
	 * @dataProvider ignored_orders
	 */
	public function test_veto_ignores_orders_it_does_not_own( string $case ): void {
		$this->sign_in();
		$coupon = $this->coupon( 'contract-credit', '50', 'standard' === $case ? 'fixed_cart' : 'smart_coupon' );
		$order  = $this->order( array( $coupon ) );
		if ( 'non-pos' === $case ) {
			$order->set_created_via( 'checkout' );
			$order->delete_meta_data( '_pos' );
			$order->save();
		} elseif ( 'deducted' === $case ) {
			$item = array_values( $order->get_items( 'coupon' ) )[0];
			$item->update_meta_data( 'sc_coupon_deduction_done', 'yes' );
			$item->save();
		}
		$this->set_balance( $coupon, '20' );
		$revision = $this->revision( $order );
		$before   = $this->snapshot( $order );
		$this->assertNull( $this->veto( $order ) );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assertSame( $revision, $this->revision( $order ) );
	}

	/** Each command sees both the exact and excess balance cases. */
	public static function covered_lines(): array {
		$cases = array();
		foreach ( array( 'record', 'intent', 'submit', 'capture', 'close' ) as $kind ) {
			foreach ( array( '100', '150' ) as $balance ) {
				$cases[ "$kind-$balance" ] = array( $kind, $balance );
			}
		}
		return $cases;
	}

	/**
	 * Coverage is measured against the amount applied, without rewriting lines.
	 *
	 * @dataProvider covered_lines
	 */
	public function test_veto_allows_when_balance_covers_line( string $kind, string $balance ): void {
		$coupon = $this->coupon( 'contract-credit', $balance );
		$order  = $this->order( array( $coupon ) );
		$this->assertSame( 100.0, (float) $order->get_meta( 'smart_coupons_contribution' )[ $coupon->get_code() ] );
		$before = $this->snapshot( $order );
		$this->assertNull( $this->veto( $order, $kind ) );
		$this->assertSame( $before, $this->snapshot( $order ) );
	}

	/** A changed live balance requires a new amount at the till. */
	public function test_veto_refuses_and_recomputes_when_balance_short(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$this->set_balance( $coupon, '20' );
		$this->assert_recomputed( $this->veto( $order ), $order, $coupon );
	}

	/** The response from core is based on the saved recompute. */
	public function test_core_veto_answer_carries_recomputed_order(): void {
		$this->sign_in();
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$this->set_balance( $coupon, '20' );
		$error = Payment_Veto::check( $order, 'close', array( 'amount' => null, 'method' => null, 'cashier_id' => get_current_user_id() ) );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
		$data = $error->get_error_data();
		$this->assertTrue( $data['vetoed'] );
		$this->assertSame( 20.0, $data['detail']['store_credit']['applied_now'] );
		$this->assertSame( 80.0, (float) $data['order']['total'] );
	}

	/** Zero credit may be a zero-valued line or a rejected reapplication. */
	public function test_veto_refuses_when_balance_is_zero(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$this->set_balance( $coupon, '0' );
		$error = $this->veto( $order );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
		$detail = $error->get_error_data()['detail']['store_credit'];
		$items  = array_values( wc_get_order( $order->get_id() )->get_items( 'coupon' ) );
		$this->assertSame( 0.0, $detail['applied_now'] );
		if ( array_key_exists( 'removed', $detail ) ) {
			$this->assertTrue( $detail['removed'] );
			$this->assertCount( 0, $items );
		} else {
			$this->assertCount( 1, $items );
			$this->assertSame( $coupon->get_code(), $items[0]->get_code() );
			$this->assertSame( 0.0, (float) $items[0]->get_discount() );
		}
	}

	/** The replacement is appended, but retains the till's identity. */
	public function test_recompute_keeps_one_line_with_its_uuid(): void {
		$coupon = $this->coupon();
		$other  = $this->coupon( 'second-credit', '10' );
		$order  = $this->order( array( $coupon, $other ) );
		$item   = array_values( $order->get_items( 'coupon' ) )[0];
		$uuid   = wp_generate_uuid4();
		$this->assertSame( $coupon->get_code(), $item->get_code() );
		$item->update_meta_data( '_woocommerce_pos_uuid', $uuid );
		$item->save();
		$this->set_balance( $coupon, '20' );
		$error = $this->veto( $order );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
		$items = array_values( wc_get_order( $order->get_id() )->get_items( 'coupon' ) );
		$this->assertCount( 2, $items );
		$this->assertSame( $other->get_code(), $items[0]->get_code() );
		$this->assertSame( $coupon->get_code(), $items[1]->get_code() );
		$this->assertSame( $uuid, $items[1]->get_meta( '_woocommerce_pos_uuid' ) );
		$this->assertFalse( $items[1]->meta_exists( 'sc_coupon_deduction_done' ) );
		$contribution = wc_get_order( $order->get_id() )->get_meta( 'smart_coupons_contribution' );
		$this->assertCount( 2, $contribution );
		$this->assertSame( 20.0, (float) $contribution[ $coupon->get_code() ] );
		$this->assertSame( 10.0, (float) $contribution[ $other->get_code() ] );
	}

	/** Split legs do not deduct before paid. */
	public function test_split_legs_allow_without_deducting(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$order->set_status( 'pos-partial' );
		$order->save();
		$this->assertNull( $this->veto( $order, 'record' ) );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pos-partial', $fresh->get_status() );
		$this->assertSame( 50.0, (float) ( new WC_Coupon( $coupon->get_id() ) )->get_amount() );
		$this->assertNull( $this->veto( $fresh ) );
	}

	/** An actual completed-order deduction is not checked or spent again. */
	public function test_paid_and_deducted_order_is_not_vetoed(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ), '40' );
		$order->set_status( 'completed' );
		$order->save();
		$fresh = wc_get_order( $order->get_id() );
		$item  = array_values( $fresh->get_items( 'coupon' ) )[0];
		$this->assertSame( 'yes', $item->get_meta( 'sc_coupon_deduction_done' ) );
		$this->assertSame( 10.0, (float) ( new WC_Coupon( $coupon->get_id() ) )->get_amount() );
		$this->assertNull( $this->veto( $fresh ) );
		$this->assertSame( 10.0, (float) ( new WC_Coupon( $coupon->get_id() ) )->get_amount() );
	}

	public function test_trashed_coupon_line_is_refused(): void {
		$option   = 'woocommerce_delete_smart_coupon_after_usage';
		$previous = get_option( $option );
		try {
			update_option( $option, 'yes' );
			$coupon = $this->coupon();
			$first  = $this->order( array( $coupon ) );
			$second = $this->order( array( $coupon ) );
			$first->set_status( 'completed' );
			$first->save();
			$this->assertSame( 'trash', get_post_status( $coupon->get_id() ) );
			$error = $this->veto( $second );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
			$this->assertSame( array( 'code' => $coupon->get_code(), 'applied_before' => 50.0, 'applied_now' => 0.0, 'removed' => true ), $error->get_error_data()['detail']['store_credit'] );
			$this->assertNotContains( $coupon->get_code(), wc_get_order( $second->get_id() )->get_coupon_codes() );
		} finally {
			if ( false === $previous ) {
				delete_option( $option );
			} else {
				update_option( $option, $previous );
			}
		}
	}

	public function test_unpublished_coupon_has_no_balance(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		wp_trash_post( $coupon->get_id() );
		$this->assertSame( 'trash', get_post_status( $coupon->get_id() ) );
		$this->assertSame( 50.0, (float) get_post_meta( $coupon->get_id(), 'coupon_amount', true ) );
		$error = $this->veto( $order );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_store_credit_insufficient', $error->get_error_code() );
	}

	/** Only the offline record bypasses the shortfall. */
	public function test_offline_record_is_allowed_and_close_refuses(): void {
		global $wpdb;
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$this->set_balance( $coupon, '20' );
		$before = $this->snapshot( $order );
		$this->assertNull( $this->veto( $order, 'record', true ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', 'wcpos_sc_' . $coupon->get_id() ) ) );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assert_recomputed( $this->veto( $order ), $order, $coupon );
	}

	/** Hold a coupon's advisory lock on an independent database connection. */
	private function lock_elsewhere( WC_Coupon $coupon ): mysqli {
		$parts = explode( ':', DB_HOST, 2 );
		$conn  = new mysqli( $parts[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( $parts[1] ?? 3306 ) );
		$id    = $coupon->get_id();
		$this->assertSame( '1', $conn->query( "SELECT GET_LOCK('wcpos_sc_{$id}', 0)" )->fetch_row()[0] );
		return $conn;
	}

	public function test_offline_record_allows_even_when_lock_is_busy(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$conn   = $this->lock_elsewhere( $coupon );
		try {
			$before  = $this->snapshot( $order );
			$start   = microtime( true );
			$result  = $this->veto( $order, 'record', true );
			$elapsed = microtime( true ) - $start;
			$this->assertNull( $result );
			$this->assertGreaterThanOrEqual( 4.8, $elapsed );
			$this->assertLessThan( 7.0, $elapsed );
			$this->assertSame( $before, $this->snapshot( $order ) );
		} finally {
			$conn->close();
		}
	}

	/** Wait for a contested lock, then refuse without saving. */
	public function test_lock_timeout_refuses_busy(): void {
		$coupon = $this->coupon();
		$order  = $this->order( array( $coupon ) );
		$conn   = $this->lock_elsewhere( $coupon );
		try {
			$before  = $this->snapshot( $order );
			$start   = microtime( true );
			$error   = $this->veto( $order );
			$elapsed = microtime( true ) - $start;
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_store_credit_busy', $error->get_error_code() );
			$this->assertSame( __( 'Store credit is being used on another sale. Try again.', 'wcpos-storeapps-smart-coupons' ), $error->get_error_message() );
			$this->assertGreaterThanOrEqual( 4.8, $elapsed );
			$this->assertLessThan( 7.0, $elapsed );
			$this->assertSame( $before, $this->snapshot( $order ) );
		} finally {
			$conn->close();
		}
	}

	public function test_offline_record_allowed_even_when_bridge_throws(): void {
		$order  = $this->order( array( $this->coupon() ) );
		$before = $this->snapshot( $order );
		$throw  = static function () {
			throw new \RuntimeException( 'Coupon items unavailable' );
		};
		add_filter( 'woocommerce_order_get_items', $throw );
		try {
			$this->assertNull( $this->veto( $order, 'record', true ) );
		} finally {
			remove_filter( 'woocommerce_order_get_items', $throw );
		}
		$this->assertSame( $before, $this->snapshot( $order ) );
	}

	public function test_throw_before_balance_read_refuses_busy(): void {
		$order = $this->order( array( $this->coupon() ) );
		$throw = static function () {
			throw new \RuntimeException( 'Coupon items unavailable' );
		};
		add_filter( 'woocommerce_order_get_items', $throw );
		try {
			$error = $this->veto( $order );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_store_credit_busy', $error->get_error_code() );
		} finally {
			remove_filter( 'woocommerce_order_get_items', $throw );
		}
	}

	/** A balance read that throws must fail closed. */
	public function test_own_exception_refuses_busy(): void {
		$order = $this->order( array( $this->coupon() ) );
		$throw = static function () {
			throw new RuntimeException( 'Balance unavailable' );
		};
		add_filter( 'woocommerce_coupon_get_amount', $throw );
		try {
			$error = $this->veto( $order );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_store_credit_busy', $error->get_error_code() );
		} finally {
			remove_filter( 'woocommerce_coupon_get_amount', $throw );
		}
	}

	/** Lower-id lock survives a timeout on the first coupon in line order. */
	public function test_locks_taken_in_ascending_coupon_id(): void {
		global $wpdb;
		$first  = $this->coupon( 'credit-a' );
		$second = $this->coupon( 'credit-b' );
		$this->assertLessThan( $second->get_id(), $first->get_id() );
		$order = $this->order( array( $second, $first ) );
		$conn  = $this->lock_elsewhere( $second );
		try {
			$error = $this->veto( $order );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_store_credit_busy', $error->get_error_code() );
			$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', 'wcpos_sc_' . $first->get_id() ) ) );
		} finally {
			$conn->close();
		}
	}
}

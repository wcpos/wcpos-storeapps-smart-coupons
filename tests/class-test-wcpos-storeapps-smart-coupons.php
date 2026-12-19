<?php

use WCPOS\StoreAppsSmartCoupons\Plugin;

if ( ! defined( 'WC_SC_PLUGIN_FILE' ) ) {
	define( 'WC_SC_PLUGIN_FILE', __FILE__ );
}

add_filter(
	'woocommerce_coupon_discount_types',
	static function ( array $discount_types ): array {
		$discount_types['smart_coupon'] = 'Store Credit';
		return $discount_types;
	}
);

class Test_Wcpos_Storeapps_Smart_Coupons extends WP_UnitTestCase {
	private function create_store_credit_coupon( string $code, string $amount, string $original_amount = '', string $description = '' ): WC_Coupon {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'smart_coupon' );
		$coupon->set_amount( $amount );
		if ( '' !== $description ) {
			$coupon->set_description( $description );
		}
		if ( '' !== $original_amount ) {
			$coupon->update_meta_data( 'wc_sc_original_amount', $original_amount );
		}
		$coupon->save();

		return $coupon;
	}

	private function create_fixed_cart_coupon( string $code, string $amount ): WC_Coupon {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->save();

		return $coupon;
	}

	private function create_pos_order_with_coupon( string $code, string $coupon_discount, string $coupon_discount_tax = '0' ): WC_Order {
		$order = new WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		$item = new WC_Order_Item_Coupon();
		$item->set_code( $code );
		$item->set_discount( $coupon_discount );
		$item->set_discount_tax( $coupon_discount_tax );
		$order->add_item( $item );

		return $order;
	}

	private function add_product_line( WC_Order $order, string $subtotal, string $total, string $subtotal_tax = '0', string $total_tax = '0' ): void {
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Test product' );
		$item->set_quantity( 1 );
		$item->set_subtotal( $subtotal );
		$item->set_total( $total );
		$item->set_subtotal_tax( $subtotal_tax );
		$item->set_total_tax( $total_tax );
		$order->add_item( $item );
	}

	private function add_fee_line( WC_Order $order, string $total, string $total_tax = '0' ): void {
		$item = new WC_Order_Item_Fee();
		$item->set_name( 'Manager discount' );
		$item->set_total( $total );
		$item->set_total_tax( $total_tax );
		$order->add_item( $item );
	}

	/**
	 * @dataProvider explicit_coupon_discount_provider
	 */
	public function test_pos_order_coupon_lines_capture_explicit_smart_coupon_usage( string $coupon_discount, string $coupon_discount_tax, float $expected ): void {
		$this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', $coupon_discount, $coupon_discount_tax );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => $expected ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function explicit_coupon_discount_provider(): array {
		return array(
			'positive discount'               => array( '35', '0', 35.0 ),
			'negative POS discount'           => array( '-35', '0', 35.0 ),
			'negative discount including tax' => array( '-30', '-5', 35.0 ),
		);
	}

	public function test_pos_order_zero_coupon_line_uses_order_discount_total_for_single_smart_coupon(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$order->set_discount_total( '35' );
		$order->set_discount_tax( '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 35.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_order_zero_coupon_line_can_infer_full_store_credit_payment_from_reduced_order_total(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$this->add_product_line( $order, '35', '35' );
		$order->set_total( '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 35.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_order_zero_coupon_line_preserves_negative_fees_when_inferring_from_reduced_order_total(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$this->add_product_line( $order, '100', '100' );
		$this->add_fee_line( $order, '-10' );
		$order->set_total( '40' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 50.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_order_zero_coupon_line_infers_tax_exclusive_credit_when_smart_coupons_apply_before_tax(): void {
		update_option( 'woocommerce_smart_coupon_apply_before_tax', 'yes' );

		try {
			$this->create_store_credit_coupon( 'STORE100', '100' );
			$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
			$this->add_product_line( $order, '100', '50', '20', '10' );
			$order->set_cart_tax( '10' );
			$order->set_total( '60' );

			Plugin::instance()->capture_pos_order_contribution( true, $order );

			$this->assertEquals(
				array( 'store100' => 50.0 ),
				$order->get_meta( 'smart_coupons_contribution' )
			);
		} finally {
			update_option( 'woocommerce_smart_coupon_apply_before_tax', 'no' );
		}
	}

	public function test_pos_order_zero_coupon_lines_do_not_guess_when_multiple_store_credit_coupons_are_ambiguous(): void {
		$this->create_store_credit_coupon( 'STORE50A', '50' );
		$this->create_store_credit_coupon( 'STORE50B', '50' );

		$order = $this->create_pos_order_with_coupon( 'STORE50A', '0', '0' );
		$item  = new WC_Order_Item_Coupon();
		$item->set_code( 'STORE50B' );
		$item->set_discount( '0' );
		$item->set_discount_tax( '0' );
		$order->add_item( $item );
		$order->set_discount_total( '35' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertSame( '', $order->get_meta( 'smart_coupons_contribution' ) );
	}

	public function test_pos_order_zero_store_credit_line_subtracts_regular_coupon_discount_from_order_discount_total(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$this->create_fixed_cart_coupon( 'SAVE20', '20' );

		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$item  = new WC_Order_Item_Coupon();
		$item->set_code( 'SAVE20' );
		$item->set_discount( '20' );
		$item->set_discount_tax( '0' );
		$order->add_item( $item );
		$order->set_discount_total( '55' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 35.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_order_zero_store_credit_line_does_not_infer_when_regular_coupon_discount_is_also_zero(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$this->create_fixed_cart_coupon( 'SAVE20', '20' );

		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$item  = new WC_Order_Item_Coupon();
		$item->set_code( 'SAVE20' );
		$item->set_discount( '0' );
		$item->set_discount_tax( '0' );
		$order->add_item( $item );
		$order->set_discount_total( '55' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertSame( '', $order->get_meta( 'smart_coupons_contribution' ) );
	}

	public function test_pos_order_zero_store_credit_line_allows_zero_amount_regular_coupon_with_order_discount_total(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$this->create_fixed_cart_coupon( 'FREESHIP', '0' );

		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		$item  = new WC_Order_Item_Coupon();
		$item->set_code( 'FREESHIP' );
		$item->set_discount( '0' );
		$item->set_discount_tax( '0' );
		$order->add_item( $item );
		$order->set_discount_total( '35' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 35.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_checkout_apply_and_remove_gift_card_adjusts_order_total(): void {
		if ( ! class_exists( 'WC_Smart_Coupons' ) ) {
			$this->markTestSkipped( 'StoreApps Smart Coupons source is not available in this test environment.' );
		}

		$previous_request_uri   = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';

		try {
			$gift = $this->create_store_credit_coupon( 'GIFT25', '25' );

			$product = new WC_Product_Simple();
			$product->set_name( 'POS checkout product' );
			$product->set_regular_price( '10.00' );
			$product->save();

			$order = new WC_Order();
			$order->set_created_via( 'woocommerce-pos' );
			$order->add_product( $product, 1 );
			$order->calculate_totals();
			$order->save();

			// Same call the WCPOS checkout coupon form makes on a plain front-end POST.
			$result = $order->apply_coupon( $gift->get_code() );

			$this->assertNotWPError( $result );
			$this->assertEquals( 10.0, (float) $order->get_discount_total() );
			$this->assertEquals( 0.0, (float) $order->get_total() );
			$this->assertEquals(
				array( 'gift25' => 10.0 ),
				array_map( 'floatval', (array) $order->get_meta( 'smart_coupons_contribution' ) )
			);

			$order->remove_coupon( $gift->get_code() );

			$this->assertEquals( 0.0, (float) $order->get_discount_total() );
			$this->assertEquals( 10.0, (float) $order->get_total() );
			$this->assertSame( '', $order->get_meta( 'smart_coupons_contribution' ) );

			$reloaded = wc_get_order( $order->get_id() );
			$this->assertEquals( 10.0, (float) $reloaded->get_total() );
			$this->assertSame( '', $reloaded->get_meta( 'smart_coupons_contribution' ) );
		} finally {
			if ( null === $previous_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $previous_request_uri;
			}
		}
	}

	public function test_pos_open_to_completed_transition_deducts_store_credit_balance_once(): void {
		if ( ! class_exists( 'WC_SC_Coupon_Process' ) || ! is_callable( array( 'WC_SC_Coupon_Process', 'get_instance' ) ) ) {
			$this->markTestSkipped( 'StoreApps Smart Coupons source is not available in this test environment.' );
		}

		$this->create_store_credit_coupon( 'POSGIFT25', '25' );

		$order = $this->create_pos_order_with_coupon( 'POSGIFT25', '10', '0' );
		$order->set_status( 'pos-open' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$this->assertEquals(
			array( 'posgift25' => 10.0 ),
			array_map( 'floatval', (array) $order->get_meta( 'smart_coupons_contribution' ) )
		);

		// StoreApps has no hook covering pos-open -> completed; the extension must trigger the deduction.
		$order->set_status( 'completed' );
		$order->save();

		$this->assertEquals( 15.0, (float) ( new WC_Coupon( 'POSGIFT25' ) )->get_amount() );

		// Re-firing the transition must not deduct again (sc_coupon_deduction_done guard).
		Plugin::instance()->deduct_store_credit_on_pos_status_change( $order->get_id(), 'pos-open', 'completed', $order );

		$this->assertEquals( 15.0, (float) ( new WC_Coupon( 'POSGIFT25' ) )->get_amount() );
	}

	/**
	 * @dataProvider storeapps_balance_regression_provider
	 */
	public function test_storeapps_balance_update_uses_positive_pos_contribution( string $coupon_discount, string $order_discount_total, float $expected_balance ): void {
		if ( ! class_exists( 'WC_SC_Coupon_Process' ) || ! is_callable( array( 'WC_SC_Coupon_Process', 'get_instance' ) ) ) {
			$this->markTestSkipped( 'StoreApps Smart Coupons source is not available in this test environment.' );
		}

		$this->create_store_credit_coupon( 'STORE10', '10' );
		$order = $this->create_pos_order_with_coupon( 'STORE10', $coupon_discount, '0' );
		$order->set_discount_total( $order_discount_total );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		WC_SC_Coupon_Process::get_instance()->update_smart_coupon_balance( $order->get_id() );

		$this->assertEquals( $expected_balance, (float) ( new WC_Coupon( 'STORE10' ) )->get_amount() );
	}

	public function storeapps_balance_regression_provider(): array {
		return array(
			'positive POS discount subtracts' => array( '2', '2', 8.0 ),
			'negative POS discount subtracts' => array( '-2', '0', 8.0 ),
			'zero POS discount subtracts'     => array( '0', '2', 8.0 ),
		);
	}

	public function test_pos_order_recalculation_reports_rest_context_while_store_credit_coupon_present(): void {
		$previous_request_uri   = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';

		try {
			$this->create_store_credit_coupon( 'STORE100', '100' );

			$order = new WC_Order();
			$order->set_created_via( 'woocommerce-pos' );
			$item = new WC_Order_Item_Coupon();
			$item->set_code( 'STORE100' );
			$order->add_item( $item );
			$order->save();

			$this->assertFalse( WC()->is_rest_api_request() );

			$seen  = array();
			$probe = static function () use ( &$seen ): void {
				$seen[] = WC()->is_rest_api_request();
			};
			// Same hook and priority StoreApps uses for its order-context gate check.
			add_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );

			try {
				$order->calculate_totals();
			} finally {
				remove_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );
			}

			$this->assertSame( array( true ), $seen );
			$this->assertFalse( WC()->is_rest_api_request(), 'Gate must close after totals are calculated.' );
		} finally {
			if ( null === $previous_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $previous_request_uri;
			}
		}
	}

	public function test_non_pos_order_recalculation_does_not_report_rest_context(): void {
		$previous_request_uri   = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/checkout/';

		try {
			$this->create_store_credit_coupon( 'STORE100', '100' );

			$order = new WC_Order();
			$order->set_created_via( 'checkout' );
			$item = new WC_Order_Item_Coupon();
			$item->set_code( 'STORE100' );
			$order->add_item( $item );
			$order->save();

			$seen  = array();
			$probe = static function () use ( &$seen ): void {
				$seen[] = WC()->is_rest_api_request();
			};
			add_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );

			try {
				$order->calculate_totals();
			} finally {
				remove_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );
			}

			$this->assertSame( array( false ), $seen );
		} finally {
			if ( null === $previous_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $previous_request_uri;
			}
		}
	}

	public function test_paid_pos_order_recalculation_does_not_report_rest_context(): void {
		$previous_request_uri   = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/wcpos-checkout/order-pay/1/';

		try {
			$this->create_store_credit_coupon( 'STORE100', '100' );

			$order = new WC_Order();
			$order->set_created_via( 'woocommerce-pos' );
			$order->set_status( 'processing' );
			$item = new WC_Order_Item_Coupon();
			$item->set_code( 'STORE100' );
			$order->add_item( $item );
			$order->save();

			$seen  = array();
			$probe = static function () use ( &$seen ): void {
				$seen[] = WC()->is_rest_api_request();
			};
			add_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );

			try {
				$order->calculate_totals();
			} finally {
				remove_action( 'woocommerce_order_after_calculate_totals', $probe, 10 );
			}

			$this->assertSame( array( false ), $seen );
		} finally {
			if ( null === $previous_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $previous_request_uri;
			}
		}
	}

	public function test_prune_removes_contribution_entries_for_removed_coupons(): void {
		$this->create_store_credit_coupon( 'STOREA', '50' );
		$this->create_store_credit_coupon( 'STOREB', '50' );

		$order = $this->create_pos_order_with_coupon( 'STOREA', '10', '0' );
		$order->update_meta_data(
			'smart_coupons_contribution',
			array(
				'storea' => 10.0,
				'storeb' => 20.0,
			)
		);

		Plugin::instance()->prune_removed_coupon_contributions( true, $order );

		$this->assertEquals(
			array( 'storea' => 10.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_prune_deletes_contribution_meta_when_all_coupons_removed(): void {
		$order = new WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( 'smart_coupons_contribution', array( 'storea' => 10.0 ) );

		Plugin::instance()->prune_removed_coupon_contributions( true, $order );

		$this->assertSame( '', $order->get_meta( 'smart_coupons_contribution' ) );
	}

	public function test_prune_leaves_paid_orders_untouched(): void {
		$order = new WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'completed' );
		$order->update_meta_data( 'smart_coupons_contribution', array( 'storea' => 10.0 ) );

		Plugin::instance()->prune_removed_coupon_contributions( true, $order );

		$this->assertEquals(
			array( 'storea' => 10.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
	}

	public function test_pos_order_sub_cent_total_residue_is_not_recorded_as_store_credit_usage(): void {
		$this->create_store_credit_coupon( 'STORE100', '100' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '0', '0' );
		// Tax-inclusive pricing leaves float residue: 9.090909 + 0.91 = 10.000909 vs a 10.00 total.
		$this->add_product_line( $order, '9.090909', '9.090909', '0.91', '0.91' );
		$order->set_total( '10.00' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertSame( '', $order->get_meta( 'smart_coupons_contribution' ) );
	}

	public function test_pos_order_coupon_lines_create_smart_coupons_contribution_meta(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );

		$this->assertEquals(
			array( 'store100' => 35.0 ),
			$order->get_meta( 'smart_coupons_contribution' )
		);
		$this->assertEquals( 'no', $order->get_meta( 'wc_sc_environment' )['apply_before_tax'] );

		$order->save();
		Plugin::instance()->add_store_credit_audit_note_after_status_change( $order->get_id(), 'pending', 'completed', $order );

		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'StoreApps Smart Coupons store credit recorded for WCPOS', $notes[0]->content );
		$this->assertStringContainsString( 'store100', $notes[0]->content );
		$this->assertStringContainsString( '35', $notes[0]->content );

		$coupon->set_amount( '65' );
		$coupon->save();

		Plugin::instance()->set_receipt_order_context( $order->get_id(), $order );
		try {
			$receipt_coupon_description = ( new WC_Coupon( 'STORE100' ) )->get_description();
		} finally {
			Plugin::instance()->clear_receipt_order_context();
		}

		$this->assertStringContainsString( 'Gift card', $receipt_coupon_description );
		$this->assertStringContainsString( 'Store credit balance:', $receipt_coupon_description );
		$this->assertStringContainsString( '65', $receipt_coupon_description );
	}

	/**
	 * WCPOS < 1.10 fetches receipts from wcpos/v1 and WCPOS >= 1.10 from wcpos/v2; both must set the receipt context.
	 *
	 * @dataProvider wcpos_receipt_route_provider
	 */
	public function test_rest_receipt_request_appends_store_credit_balance_for_wcpos_receipt_routes( string $rest_namespace ): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		$request = new WP_REST_Request( 'GET', '/' . $rest_namespace . '/receipts/' . $order->get_id() );
		$request->set_param( 'order_id', $order->get_id() );

		Plugin::instance()->set_rest_receipt_order_context( null, array(), $request );
		try {
			$description_during_request = ( new WC_Coupon( 'STORE100' ) )->get_description();
		} finally {
			Plugin::instance()->clear_rest_receipt_order_context( null, array(), $request );
		}
		$description_after_request = ( new WC_Coupon( 'STORE100' ) )->get_description();

		$this->assertStringContainsString( 'Gift card', $description_during_request );
		$this->assertStringContainsString( 'Store credit balance:', $description_during_request );
		$this->assertStringContainsString( '65', $description_during_request );
		$this->assertSame( 'Gift card', $description_after_request );
	}

	/**
	 * REST namespaces WCPOS has served receipts from.
	 *
	 * @return array
	 */
	public function wcpos_receipt_route_provider(): array {
		return array(
			'wcpos/v1 (WCPOS < 1.10)'  => array( 'wcpos/v1' ),
			'wcpos/v2 (WCPOS >= 1.10)' => array( 'wcpos/v2' ),
		);
	}

	/**
	 * Non-receipt WCPOS routes must not leak the balance label into coupon descriptions.
	 */
	public function test_rest_request_outside_wcpos_receipt_routes_does_not_append_store_credit_balance(): void {
		$this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$request = new WP_REST_Request( 'GET', '/wcpos/v2/orders/' . $order->get_id() );
		$request->set_param( 'id', $order->get_id() );

		Plugin::instance()->set_rest_receipt_order_context( null, array(), $request );
		try {
			$description = ( new WC_Coupon( 'STORE100' ) )->get_description();
		} finally {
			Plugin::instance()->clear_rest_receipt_order_context( null, array(), $request );
		}

		$this->assertSame( 'Gift card', $description );
	}

	/**
	 * WCPOS >= 1.10 captures its fiscal receipt snapshot on woocommerce_payment_complete at priority 10.
	 */
	public function test_payment_complete_appends_store_credit_balance_while_wcpos_captures_fiscal_snapshot(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		// WCPOS builds its fiscal receipt snapshot on this hook at priority 10.
		$description_during_snapshot = null;
		$snapshot_builder            = static function () use ( &$description_during_snapshot ): void {
			$description_during_snapshot = ( new WC_Coupon( 'STORE100' ) )->get_description();
		};
		add_action( 'woocommerce_payment_complete', $snapshot_builder, 10 );
		try {
			do_action( 'woocommerce_payment_complete', $order->get_id() );
		} finally {
			remove_action( 'woocommerce_payment_complete', $snapshot_builder, 10 );
		}
		$description_after = ( new WC_Coupon( 'STORE100' ) )->get_description();

		$this->assertStringContainsString( 'Gift card', $description_during_snapshot );
		$this->assertStringContainsString( 'Store credit balance:', $description_during_snapshot );
		$this->assertStringContainsString( '65', $description_during_snapshot );
		$this->assertSame( 'Gift card', $description_after );
	}

	/**
	 * Online orders paid with store credit are not POS receipts and must keep their plain description.
	 */
	public function test_payment_complete_for_non_pos_order_does_not_append_store_credit_balance(): void {
		$this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );
		$order->set_created_via( 'checkout' );
		$order->update_meta_data( 'smart_coupons_contribution', array( 'store100' => 35.0 ) );
		$order->save();

		$description_during_snapshot = null;
		$snapshot_builder            = static function () use ( &$description_during_snapshot ): void {
			$description_during_snapshot = ( new WC_Coupon( 'STORE100' ) )->get_description();
		};
		add_action( 'woocommerce_payment_complete', $snapshot_builder, 10 );
		try {
			do_action( 'woocommerce_payment_complete', $order->get_id() );
		} finally {
			remove_action( 'woocommerce_payment_complete', $snapshot_builder, 10 );
		}

		$this->assertSame( 'Gift card', $description_during_snapshot );
	}

	/**
	 * WCPOS >= 1.10.8 filters its receipt payload; store-credit rows on POS orders get flagged and relabelled.
	 */
	public function test_receipt_data_filter_marks_store_credit_rows_on_pos_orders(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$this->create_fixed_cart_coupon( 'SUMMER10', '10' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		$data = array(
			'discounts' => array(
				array(
					'label'         => 'Gift card',
					'code'          => 'store100',
					'discount_type' => 'smart_coupon',
					'total'         => 35.0,
				),
				array(
					'label'         => 'summer10',
					'code'          => 'summer10',
					'discount_type' => 'fixed_cart',
					'total'         => 10.0,
				),
			),
		);

		$filtered = Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' );

		$this->assertTrue( $filtered['discounts'][0]['gift_card'] );
		$this->assertStringContainsString( 'Gift card', $filtered['discounts'][0]['label'] );
		$this->assertStringContainsString( 'Store credit balance:', $filtered['discounts'][0]['label'] );
		$this->assertStringContainsString( '65', $filtered['discounts'][0]['label'] );
		$this->assertSame( $data['discounts'][1], $filtered['discounts'][1] );
	}

	/**
	 * Online orders are not POS receipts; the payload passes through untouched.
	 */
	public function test_receipt_data_filter_leaves_non_pos_orders_alone(): void {
		$this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );
		$order->set_created_via( 'checkout' );
		$order->update_meta_data( 'smart_coupons_contribution', array( 'store100' => 35.0 ) );
		$order->save();

		$data = array(
			'discounts' => array(
				array(
					'label'         => 'Gift card',
					'code'          => 'store100',
					'discount_type' => 'smart_coupon',
					'total'         => 35.0,
				),
			),
		);

		$this->assertSame( $data, Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' ) );
	}

	/**
	 * The filter and the description hook produce the same label, so WCPOS 1.10.8+ receipts do not print the balance twice.
	 */
	public function test_receipt_data_filter_does_not_duplicate_balance_already_in_description(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		$data = array(
			'discounts' => array(
				array(
					'label' => 'Gift card',
					'code'  => 'store100',
				),
			),
		);

		Plugin::instance()->set_receipt_order_context( $order->get_id(), $order );
		try {
			$filtered = Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' );
		} finally {
			Plugin::instance()->clear_receipt_order_context();
		}

		$this->assertSame( 1, substr_count( $filtered['discounts'][0]['label'], 'Store credit balance:' ) );
	}

	/**
	 * WCPOS 2.0 runs the current hook and then checks for deprecated callbacks.
	 */
	public function test_receipt_callback_uses_only_the_supported_hook(): void {
		$callback = array( Plugin::instance(), 'mark_store_credit_receipt_rows' );
		if ( defined( 'WCPOS\WooCommercePOS\VERSION' ) && version_compare( \WCPOS\WooCommercePOS\VERSION, '2.0.0', '>=' ) ) {
			$this->assertSame( 10, has_filter( 'wcpos_receipt_data', $callback ) );
			$this->assertFalse( has_filter( 'woocommerce_pos_receipt_data', $callback ) );
		} else {
			$this->assertSame( 10, has_filter( 'woocommerce_pos_receipt_data', $callback ) );
			$this->assertFalse( has_filter( 'wcpos_receipt_data', $callback ) );
		}
	}

	/**
	 * End to end through WCPOS's own receipt builder: the row comes out flagged and relabelled.
	 */
	public function test_wcpos_receipt_builder_emits_flagged_store_credit_row(): void {
		if ( ! class_exists( '\WCPOS\WooCommercePOS\Services\Receipt_Data_Builder' ) ) {
			$this->markTestSkipped( 'WCPOS receipt builder not available.' );
		}

		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );
		$this->add_product_line( $order, '50', '15' );
		$order->set_discount_total( '35' );
		$order->set_total( '15' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		$payload = ( new \WCPOS\WooCommercePOS\Services\Receipt_Data_Builder() )->build( $order, 'live' );

		if ( ! array_key_exists( 'discount_type', $payload['discounts'][0] ) ) {
			$this->markTestSkipped( 'WCPOS receipt builder predates the woocommerce_pos_receipt_data filter.' );
		}

		$row = $payload['discounts'][0];
		$this->assertSame( 'store100', $row['code'] );
		$this->assertSame( 'smart_coupon', $row['discount_type'] );
		$this->assertTrue( $row['gift_card'] );
		$this->assertStringContainsString( 'Gift card', $row['label'] );
		$this->assertStringContainsString( 'Store credit balance:', $row['label'] );
		$this->assertStringContainsString( '65', $row['label'] );
		$this->assertSame( 1, substr_count( $row['label'], 'Store credit balance:' ) );
	}

	/**
	 * A gift card with no description keeps WCPOS's code label as the base, so the card stays identifiable.
	 */
	public function test_receipt_data_filter_keeps_code_label_when_description_is_empty(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->set_amount( '65' );
		$coupon->save();

		$data = array(
			'discounts' => array(
				array(
					'label'         => 'store100',
					'code'          => 'store100',
					'discount_type' => 'smart_coupon',
				),
			),
		);

		$filtered = Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' );

		$this->assertTrue( $filtered['discounts'][0]['gift_card'] );
		$this->assertStringStartsWith( 'store100', $filtered['discounts'][0]['label'] );
		$this->assertStringContainsString( 'Store credit balance:', $filtered['discounts'][0]['label'] );
		$this->assertStringContainsString( '65', $filtered['discounts'][0]['label'] );
	}

	/**
	 * A deleted gift card is still flagged from the captured discount_type; only the balance is unavailable.
	 */
	public function test_receipt_data_filter_flags_deleted_store_credit_coupon_from_captured_type(): void {
		$coupon = $this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order  = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$coupon->delete( true );

		$data = array(
			'discounts' => array(
				array(
					'label'         => 'store100',
					'code'          => 'store100',
					'discount_type' => 'smart_coupon',
				),
			),
		);

		$filtered = Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' );

		$this->assertTrue( $filtered['discounts'][0]['gift_card'] );
		$this->assertSame( 'store100', $filtered['discounts'][0]['label'] );
	}

	/**
	 * A deleted ordinary coupon is not flagged just because the order carries a contribution for some other code.
	 */
	public function test_receipt_data_filter_ignores_deleted_non_store_credit_rows(): void {
		$this->create_store_credit_coupon( 'STORE100', '100', '', 'Gift card' );
		$order = $this->create_pos_order_with_coupon( 'STORE100', '35', '0' );

		Plugin::instance()->capture_pos_order_contribution( true, $order );
		$order->save();

		$data = array(
			'discounts' => array(
				array(
					'label'         => 'summer10',
					'code'          => 'summer10',
					'discount_type' => 'fixed_cart',
				),
			),
		);

		$this->assertSame( $data, Plugin::instance()->mark_store_credit_receipt_rows( $data, $order, 'live' ) );
	}
}

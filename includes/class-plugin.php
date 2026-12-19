<?php
/**
 * Main plugin class.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

namespace WCPOS\StoreAppsSmartCoupons;

use WC_Coupon;
use WC_Order;
use WC_Order_Item_Coupon;

/**
 * StoreApps Smart Coupons compatibility hooks for WCPOS.
 */
class Plugin {
	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Order currently being rendered for a WCPOS receipt.
	 *
	 * @var WC_Order|null
	 */
	private $receipt_order = null;

	/**
	 * Whether the StoreApps order-context gate is currently forced open.
	 *
	 * @var bool
	 */
	private $storeapps_gate_open = false;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'woocommerce_order_before_calculate_totals', array( $this, 'open_storeapps_order_context_gate' ), 5, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'prune_removed_coupon_contributions' ), 25, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'capture_pos_order_contribution' ), 30, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'close_storeapps_order_context_gate' ), 999 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'deduct_store_credit_on_pos_status_change' ), 20, 4 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'add_store_credit_audit_note_after_status_change' ), 30, 4 );
		add_action( 'woocommerce_pos_before_template_render', array( $this, 'set_receipt_order_context' ), 10, 2 );
		add_action( 'woocommerce_pos_after_template_render', array( $this, 'clear_receipt_order_context' ) );
		add_action( 'woocommerce_payment_complete', array( $this, 'set_payment_complete_receipt_order_context' ), 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'clear_receipt_order_context' ), 999 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'set_rest_receipt_order_context' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'clear_rest_receipt_order_context' ), 10, 3 );
		add_filter( 'woocommerce_coupon_get_description', array( $this, 'append_store_credit_receipt_label' ), 10, 2 );
		// WCPOS may load after this extension. Register only one hook per receipt.
		add_action(
			'plugins_loaded',
			function () {
				$hook = defined( 'WCPOS\WooCommercePOS\VERSION' ) && version_compare( \WCPOS\WooCommercePOS\VERSION, '2.0.0', '>=' )
					? 'wcpos_receipt_data'
					: 'woocommerce_pos_receipt_data';
				add_filter( $hook, array( $this, 'mark_store_credit_receipt_rows' ), 10, 3 );
			}
		);
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'wcpos-storeapps-smart-coupons', false, dirname( plugin_basename( dirname( __DIR__ ) . '/wcpos-storeapps-smart-coupons.php' ) ) . '/languages' );
	}

	/**
	 * Force StoreApps' order-context store-credit logic to run for POS order recalculations.
	 *
	 * StoreApps only applies `smart_coupon` store credit to an order when the
	 * request is a wp-admin order-edit AJAX action, a WooCommerce REST API
	 * request, or a `store-api` order. The WCPOS checkout coupon form is a
	 * plain front-end POST handled via WC_Order::apply_coupon(), so none of
	 * those gates open and the gift card validates but discounts nothing.
	 * While a POS order carrying a store-credit coupon recalculates totals,
	 * report a REST context so StoreApps' own discount logic runs.
	 *
	 * @param bool     $and_taxes Whether taxes are (re)calculated.
	 * @param WC_Order $order     Order object.
	 */
	public function open_storeapps_order_context_gate( $and_taxes, $order ): void {
		unset( $and_taxes );

		if ( $this->storeapps_gate_open || ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() ) {
			return;
		}

		if ( ! \function_exists( 'WC' ) || ! is_callable( array( WC(), 'is_rest_api_request' ) ) ) {
			return;
		}

		// Contexts StoreApps already handles on its own.
		if ( WC()->is_rest_api_request() ) {
			return;
		}

		// Never rewrite store-credit usage on an order that has been paid.
		if ( $order->is_paid() ) {
			return;
		}

		if ( ! $this->order_has_store_credit_coupon( $order ) ) {
			return;
		}

		add_filter( 'woocommerce_is_rest_api_request', array( $this, 'force_rest_api_request_context' ), 100 );
		$this->storeapps_gate_open = true;
	}

	/**
	 * Stop reporting a REST context once the POS order recalculation finishes.
	 */
	public function close_storeapps_order_context_gate(): void {
		if ( ! $this->storeapps_gate_open ) {
			return;
		}

		remove_filter( 'woocommerce_is_rest_api_request', array( $this, 'force_rest_api_request_context' ), 100 );
		$this->storeapps_gate_open = false;
	}

	/**
	 * Filter callback used while the StoreApps order-context gate is open.
	 *
	 * @return bool
	 */
	public function force_rest_api_request_context(): bool {
		return true;
	}

	/**
	 * Drop smart_coupons_contribution entries for coupons no longer on a POS order.
	 *
	 * StoreApps' recalculation only adds or updates contribution entries for
	 * coupons still present on the order. When a store-credit coupon is removed
	 * at the POS checkout, its stale entry would otherwise still be deducted
	 * from the gift-card balance when the order is paid.
	 *
	 * @param bool     $and_taxes Whether taxes are (re)calculated.
	 * @param WC_Order $order     Order object.
	 */
	public function prune_removed_coupon_contributions( $and_taxes, $order ): void {
		unset( $and_taxes );

		if ( ! $order instanceof WC_Order || ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() ) {
			return;
		}

		if ( $order->is_paid() ) {
			return;
		}

		$contribution = $order->get_meta( 'smart_coupons_contribution', true );
		if ( ! is_array( $contribution ) || empty( $contribution ) ) {
			return;
		}

		$present = array();
		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( $coupon_item instanceof WC_Order_Item_Coupon ) {
				$present[ wc_format_coupon_code( $coupon_item->get_code() ) ] = true;
			}
		}

		$changed = false;
		foreach ( array_keys( $contribution ) as $code ) {
			if ( ! isset( $present[ wc_format_coupon_code( (string) $code ) ] ) ) {
				unset( $contribution[ $code ] );
				$changed = true;
			}
		}

		if ( ! $changed ) {
			return;
		}

		if ( empty( $contribution ) ) {
			$order->delete_meta_data( 'smart_coupons_contribution' );
		} else {
			$order->update_meta_data( 'smart_coupons_contribution', $contribution );
		}
	}

	/**
	 * Check whether the order carries at least one StoreApps store-credit coupon line.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function order_has_store_credit_coupon( WC_Order $order ): bool {
		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			if ( $this->is_store_credit_coupon( new WC_Coupon( $coupon_item->get_code() ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Capture StoreApps' smart_coupons_contribution meta for POS REST orders.
	 *
	 * StoreApps normally populates this from WC()->cart during checkout. WCPOS
	 * creates orders through REST, so the cart contribution can be absent even
	 * though coupon line totals were calculated correctly.
	 *
	 * @param bool     $and_taxes Whether taxes were calculated.
	 * @param WC_Order $order     Order object.
	 */
	public function capture_pos_order_contribution( $and_taxes, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! $this->is_pos_order( $order ) ) {
			return;
		}

		if ( ! $this->is_storeapps_available() ) {
			return;
		}

		$existing = $order->get_meta( 'smart_coupons_contribution', true );
		if ( is_array( $existing ) && ! empty( $existing ) ) {
			return;
		}

		$contribution       = array();
		$smart_coupon_items = array();
		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$code = $coupon_item->get_code();
			if ( '' === $code ) {
				continue;
			}

			$coupon = new WC_Coupon( $code );
			if ( ! $this->is_store_credit_coupon( $coupon ) ) {
				continue;
			}

			$smart_coupon_items[] = $coupon_item;
			$used                 = abs( (float) $coupon_item->get_discount() );
			if ( $this->store_credit_includes_tax( $order ) ) {
				$used += abs( (float) $coupon_item->get_discount_tax() );
			}

			if ( $used <= 0 ) {
				$used = $this->infer_single_store_credit_usage( $order, $coupon, $smart_coupon_items );
			}

			// POS line items can carry sub-cent float residue; never record it as credit usage.
			$used = round( $used, wc_get_price_decimals() );

			if ( $used <= 0 ) {
				continue;
			}

			$formatted_code                  = wc_format_coupon_code( $code );
			$contribution[ $formatted_code ] = (float) wc_format_decimal( $used );
		}

		if ( empty( $contribution ) ) {
			return;
		}

		$order->update_meta_data( 'smart_coupons_contribution', $contribution );
		$order->update_meta_data(
			'wc_sc_environment',
			array(
				'sc_version'       => $this->get_storeapps_version(),
				'apply_before_tax' => get_option( 'woocommerce_smart_coupon_apply_before_tax', 'no' ),
			)
		);
	}

	/**
	 * Infer usage for POS payloads that include a smart-coupon line but no line discount.
	 *
	 * Some POS order payloads carry coupon discounts as zero or signed values even
	 * when the order value was paid by store credit. StoreApps requires a positive
	 * smart_coupons_contribution amount. Only infer a zero line when there is a
	 * single smart-coupon line, because splitting an order-level discount across
	 * multiple store-credit coupons would be guesswork.
	 *
	 * @param WC_Order              $order              Order object.
	 * @param WC_Coupon             $coupon             Store credit coupon.
	 * @param WC_Order_Item_Coupon[] $smart_coupon_items Smart coupon lines seen so far.
	 * @return float
	 */
	private function infer_single_store_credit_usage( WC_Order $order, WC_Coupon $coupon, array $smart_coupon_items ): float {
		if ( 1 !== count( $smart_coupon_items ) || $this->order_has_multiple_store_credit_coupons( $order ) ) {
			return 0.0;
		}

		if ( $this->order_has_ambiguous_zero_value_non_store_credit_coupon( $order ) ) {
			return 0.0;
		}

		$non_store_credit_usage = $this->get_non_store_credit_coupon_usage( $order );
		$used                   = abs( (float) $order->get_discount_total() );
		if ( $this->store_credit_includes_tax( $order ) ) {
			$used += abs( (float) $order->get_discount_tax() );
		}
		$used = round( $used - $non_store_credit_usage, wc_get_price_decimals() );

		if ( $used <= 0 ) {
			$used = round( $this->infer_store_credit_usage_from_reduced_order_total( $order ) - $non_store_credit_usage, wc_get_price_decimals() );
		}

		if ( $used <= 0 ) {
			return 0.0;
		}

		return min( $used, abs( (float) $coupon->get_amount() ) );
	}

	/**
	 * Check if the order has more than one StoreApps store-credit coupon line.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function order_has_multiple_store_credit_coupons( WC_Order $order ): bool {
		$count = 0;

		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$coupon = new WC_Coupon( $coupon_item->get_code() );
			if ( $this->is_store_credit_coupon( $coupon ) ) {
				++$count;
			}

			if ( $count > 1 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether a non-store-credit coupon line has hidden discount usage.
	 *
	 * POS payloads can include zero-value coupons such as free-shipping codes
	 * alongside the store-credit coupon. Those are not ambiguous when the coupon
	 * has no monetary amount; order-level discount totals can still be attributed
	 * to the single store-credit line. A zero line for a monetary coupon is
	 * ambiguous because the order-level discount could include that coupon's
	 * hidden usage.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function order_has_ambiguous_zero_value_non_store_credit_coupon( WC_Order $order ): bool {
		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$coupon = new WC_Coupon( $coupon_item->get_code() );
			if ( $this->is_store_credit_coupon( $coupon ) ) {
				continue;
			}

			$used = abs( (float) $coupon_item->get_discount() );
			if ( $this->store_credit_includes_tax( $order ) ) {
				$used += abs( (float) $coupon_item->get_discount_tax() );
			}

			if ( $used <= 0 && abs( (float) $coupon->get_amount() ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get coupon usage already attributable to non-store-credit coupon lines.
	 *
	 * @param WC_Order $order Order object.
	 * @return float
	 */
	private function get_non_store_credit_coupon_usage( WC_Order $order ): float {
		$used = 0.0;

		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
				continue;
			}

			$coupon = new WC_Coupon( $coupon_item->get_code() );
			if ( $this->is_store_credit_coupon( $coupon ) ) {
				continue;
			}

			$used += abs( (float) $coupon_item->get_discount() );
			if ( $this->store_credit_includes_tax( $order ) ) {
				$used += abs( (float) $coupon_item->get_discount_tax() );
			}
		}

		return $used;
	}

	/**
	 * Infer store credit usage from an order total already reduced by coupons.
	 *
	 * @param WC_Order $order Order object.
	 * @return float
	 */
	private function infer_store_credit_usage_from_reduced_order_total( WC_Order $order ): float {
		$pre_coupon_total = 0.0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$pre_coupon_total += abs( (float) $item->get_subtotal() );
			if ( $this->store_credit_includes_tax( $order ) ) {
				$pre_coupon_total += abs( (float) $item->get_subtotal_tax() );
			}
		}

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$pre_coupon_total += abs( (float) $item->get_total() );
			if ( $this->store_credit_includes_tax( $order ) ) {
				$pre_coupon_total += abs( (float) $item->get_total_tax() );
			}
		}

		foreach ( $order->get_items( 'fee' ) as $item ) {
			$pre_coupon_total += (float) $item->get_total();
			if ( $this->store_credit_includes_tax( $order ) ) {
				$pre_coupon_total += (float) $item->get_total_tax();
			}
		}

		$remaining_total = abs( (float) $order->get_total() );
		if ( ! $this->store_credit_includes_tax( $order ) ) {
			$remaining_total -= abs( (float) $order->get_total_tax() );
		}

		$used = $pre_coupon_total - $remaining_total;

		return $used > 0 ? $used : 0.0;
	}

	/**
	 * Deduct store-credit balances when a POS order transitions to a paid status.
	 *
	 * StoreApps' update_smart_coupon_balance only runs on transitions from
	 * `pending`/`failed` to a paid status, and its third-party status handler
	 * bails whenever either side of the transition is a core status. WCPOS
	 * orders move from `pos-open`/`pos-partial` to `processing`/`completed`,
	 * so no StoreApps hook fires and the gift-card balance is never reduced.
	 * update_smart_coupon_balance marks each coupon line with
	 * `sc_coupon_deduction_done`, so invoking it here cannot double-deduct.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Previous order status.
	 * @param string   $new_status New order status.
	 * @param WC_Order $order      Order object.
	 */
	public function deduct_store_credit_on_pos_status_change( $order_id, $old_status, $new_status, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order instanceof WC_Order || ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() ) {
			return;
		}

		// StoreApps' own transition hooks already cover these old statuses.
		if ( in_array( $old_status, array( 'pending', 'failed' ), true ) ) {
			return;
		}

		$paid_statuses = array_unique( array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ) );
		if ( ! in_array( $new_status, $paid_statuses, true ) ) {
			return;
		}

		if ( ! $this->order_has_store_credit_coupon( $order ) ) {
			return;
		}

		if ( ! class_exists( 'WC_SC_Coupon_Process' ) || ! is_callable( array( 'WC_SC_Coupon_Process', 'get_instance' ) ) ) {
			return;
		}

		$processor = \WC_SC_Coupon_Process::get_instance();
		if ( is_callable( array( $processor, 'update_smart_coupon_balance' ) ) ) {
			$processor->update_smart_coupon_balance( $order_id );
		}
	}

	/**
	 * Add a private order note after StoreApps has processed a POS store-credit status change.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Previous order status.
	 * @param string   $new_status New order status.
	 * @param WC_Order $order      Order object.
	 */
	public function add_store_credit_audit_note_after_status_change( $order_id, $old_status, $new_status, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order instanceof WC_Order || ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() ) {
			return;
		}

		if ( ! in_array( $new_status, array( 'processing', 'completed', 'on-hold' ), true ) ) {
			return;
		}

		if ( 'yes' === $order->get_meta( '_wcpos_storeapps_smart_coupons_audit_note_added', true ) ) {
			return;
		}

		$contribution = $order->get_meta( 'smart_coupons_contribution', true );
		if ( empty( $contribution ) || ! is_array( $contribution ) ) {
			return;
		}

		$lines = array();
		foreach ( $contribution as $code => $used ) {
			$coupon = new WC_Coupon( $code );
			if ( ! $this->is_store_credit_coupon( $coupon ) ) {
				continue;
			}

			$lines[] = sprintf(
				/* translators: 1: coupon code, 2: used amount, 3: current coupon balance */
				__( 'Coupon %1$s used %2$s. Current balance: %3$s.', 'wcpos-storeapps-smart-coupons' ),
				'<code>' . esc_html( wc_format_coupon_code( $code ) ) . '</code>',
				'<strong>' . wp_kses_post( $this->format_order_price( $order, (float) $used ) ) . '</strong>',
				wp_kses_post( $this->format_order_price( $order, (float) $coupon->get_amount() ) )
			);
		}

		if ( empty( $lines ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: store-credit audit lines */
				__( 'StoreApps Smart Coupons store credit recorded for WCPOS: %s', 'wcpos-storeapps-smart-coupons' ),
				implode( ' ', $lines )
			)
		);
		$order->update_meta_data( '_wcpos_storeapps_smart_coupons_audit_note_added', 'yes' );
		$order->save_meta_data();
	}

	/**
	 * Format an amount using the order currency.
	 *
	 * @param WC_Order $order  Order object.
	 * @param float    $amount Amount.
	 * @return string
	 */
	private function format_order_price( WC_Order $order, float $amount ): string {
		return wc_price(
			$amount,
			array(
				'currency' => $order->get_currency(),
			)
		);
	}

	/**
	 * Set receipt context while WCPOS renders a server-side receipt template.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order    Order object.
	 */
	public function set_receipt_order_context( $order_id, $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->receipt_order = $order;
			return;
		}

		$order               = wc_get_order( $order_id );
		$this->receipt_order = $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Clear receipt context after WCPOS renders a server-side receipt template.
	 */
	public function clear_receipt_order_context(): void {
		$this->receipt_order = null;
	}

	/**
	 * Set receipt context while WCPOS captures a fiscal receipt snapshot.
	 *
	 * WCPOS >= 1.10 builds an immutable "fiscal" receipt snapshot on
	 * `woocommerce_payment_complete` (priority 10) and serves it whenever a
	 * receipt is requested in fiscal mode. The snapshot is written once and never
	 * rebuilt, so the store-credit label has to be present at capture time.
	 * Store-credit deduction runs on the status transition inside
	 * `WC_Order::payment_complete()`, before this hook fires, so the balance
	 * captured here is the post-deduction balance.
	 *
	 * @param int $order_id Order ID.
	 */
	public function set_payment_complete_receipt_order_context( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! $this->is_pos_order( $order ) ) {
			return;
		}

		$this->receipt_order = $order;
	}

	/**
	 * Set receipt context while WCPOS REST receipt data is being built.
	 *
	 * @param mixed            $response Current REST response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public function set_rest_receipt_order_context( $response, $handler, $request ) {
		unset( $handler );

		if ( ! $request instanceof \WP_REST_Request || ! $this->is_wcpos_receipt_route( $request->get_route() ) ) {
			return $response;
		}

		$order_id = (int) $request->get_param( 'order_id' );
		if ( ! $order_id ) {
			$order_id = (int) $request->get_param( 'id' );
		}

		$order               = $order_id ? wc_get_order( $order_id ) : null;
		$this->receipt_order = $order instanceof WC_Order ? $order : null;

		return $response;
	}

	/**
	 * Clear receipt context after WCPOS REST receipt data is built.
	 *
	 * @param mixed            $response Current REST response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public function clear_rest_receipt_order_context( $response, $handler, $request ) {
		unset( $handler );

		if ( $request instanceof \WP_REST_Request && $this->is_wcpos_receipt_route( $request->get_route() ) ) {
			$this->receipt_order = null;
		}

		return $response;
	}

	/**
	 * Check whether a REST route is a WCPOS receipt endpoint.
	 *
	 * WCPOS 1.10 introduced the `wcpos/v2` namespace and the POS app now fetches
	 * receipts from `/wcpos/v2/receipts/{order_id}`. Older apps still use `v1`,
	 * so match any version rather than pinning one.
	 *
	 * @param string $route REST route.
	 * @return bool
	 */
	private function is_wcpos_receipt_route( string $route ): bool {
		return 1 === preg_match( '#^/wcpos/v\d+/receipts/#', $route );
	}

	/**
	 * Append StoreApps store-credit balance text to coupon descriptions during WCPOS receipt rendering.
	 *
	 * WCPOS receipt templates already render coupon descriptions in the discount
	 * label. This keeps the integration inside the existing coupon/discount
	 * framework instead of adding receipt-template-specific data.
	 *
	 * @param string    $description Coupon description.
	 * @param WC_Coupon $coupon      Coupon object.
	 * @return string
	 */
	public function append_store_credit_receipt_label( $description, $coupon ): string {
		if ( ! $this->receipt_order instanceof WC_Order || ! $coupon instanceof WC_Coupon ) {
			return (string) $description;
		}

		$balance_label = $this->get_store_credit_balance_label( $this->receipt_order, $coupon );
		if ( null === $balance_label ) {
			return (string) $description;
		}

		return $this->compose_store_credit_label( (string) $description, $balance_label );
	}

	/**
	 * Mark store-credit rows in the WCPOS receipt payload.
	 *
	 * WCPOS 2.x filters receipts through `wcpos_receipt_data`; older versions
	 * use `woocommerce_pos_receipt_data`. For POS orders
	 * paid with StoreApps store credit this adds `gift_card => true` to the
	 * matching `discounts[]` row and puts the balance text on the row label, so a
	 * template can print "Gift Card" instead of "Discount" without any
	 * StoreApps-specific field in WCPOS itself.
	 *
	 * @param array    $data  Receipt data.
	 * @param WC_Order $order Order the receipt is for.
	 * @param string   $mode  Receipt mode.
	 * @return array
	 */
	public function mark_store_credit_receipt_rows( $data, $order, $mode ) {
		unset( $mode );

		if ( ! is_array( $data ) || ! $order instanceof WC_Order || empty( $data['discounts'] ) || ! is_array( $data['discounts'] ) ) {
			return $data;
		}

		if ( ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() ) {
			return $data;
		}

		$contribution = $order->get_meta( 'smart_coupons_contribution', true );
		if ( empty( $contribution ) || ! is_array( $contribution ) ) {
			return $data;
		}

		foreach ( $data['discounts'] as $index => $row ) {
			if ( ! is_array( $row ) || empty( $row['code'] ) ) {
				continue;
			}

			$code = wc_format_coupon_code( (string) $row['code'] );
			if ( ! array_key_exists( $code, $contribution ) ) {
				continue;
			}

			// The coupon post may be gone or retyped since the sale; the row's captured
			// discount_type (WCPOS >= 1.10.8) still identifies it as store credit.
			$coupon = new WC_Coupon( $code );
			if ( ! $coupon->get_id() ) {
				$coupon = null;
			}

			$captured_type = isset( $row['discount_type'] ) ? (string) $row['discount_type'] : '';
			if ( 'smart_coupon' !== $captured_type && ( null === $coupon || ! $this->is_store_credit_coupon( $coupon ) ) ) {
				continue;
			}

			$data['discounts'][ $index ]['gift_card'] = true;

			// The balance needs the live coupon. Keep WCPOS's own label (description or
			// code) as the base so the card stays identifiable when it has no description.
			if ( null !== $coupon ) {
				$data['discounts'][ $index ]['label'] = $this->compose_store_credit_label(
					isset( $row['label'] ) ? (string) $row['label'] : '',
					$this->format_store_credit_balance_label( $order, $coupon )
				);
			}
		}

		return $data;
	}

	/**
	 * Build the "Store credit balance" text for a store-credit coupon used on a POS order.
	 *
	 * @param WC_Order  $order  Order the receipt is for.
	 * @param WC_Coupon $coupon Coupon behind a discount row.
	 * @return string|null Null when the coupon is not store credit recorded against this POS order.
	 */
	private function get_store_credit_balance_label( WC_Order $order, WC_Coupon $coupon ): ?string {
		if ( ! $this->is_pos_order( $order ) || ! $this->is_storeapps_available() || ! $this->is_store_credit_coupon( $coupon ) ) {
			return null;
		}

		$contribution = $order->get_meta( 'smart_coupons_contribution', true );
		if ( empty( $contribution ) || ! is_array( $contribution ) ) {
			return null;
		}

		if ( ! array_key_exists( wc_format_coupon_code( $coupon->get_code() ), $contribution ) ) {
			return null;
		}

		return $this->format_store_credit_balance_label( $order, $coupon );
	}

	/**
	 * Format the "Store credit balance" text for a coupon's current amount.
	 *
	 * @param WC_Order  $order  Order the receipt is for (supplies the currency).
	 * @param WC_Coupon $coupon Store-credit coupon.
	 * @return string
	 */
	private function format_store_credit_balance_label( WC_Order $order, WC_Coupon $coupon ): string {
		return sprintf(
			/* translators: %s: current store-credit balance */
			__( 'Store credit balance: %s', 'wcpos-storeapps-smart-coupons' ),
			$this->format_order_price_plain( $order, (float) $coupon->get_amount() )
		);
	}

	/**
	 * Append the balance text to a coupon description, once.
	 *
	 * @param string $description   Coupon description, possibly already carrying the balance text.
	 * @param string $balance_label Balance text.
	 * @return string
	 */
	private function compose_store_credit_label( string $description, string $balance_label ): string {
		$description = trim( wp_strip_all_tags( $description ) );
		if ( '' !== $description && false !== strpos( $description, $balance_label ) ) {
			return $description;
		}

		return '' === $description ? $balance_label : $description . ' — ' . $balance_label;
	}

	/**
	 * Format an amount for text-only receipt labels.
	 *
	 * @param WC_Order $order  Order object.
	 * @param float    $amount Amount.
	 * @return string
	 */
	private function format_order_price_plain( WC_Order $order, float $amount ): string {
		return html_entity_decode(
			wp_strip_all_tags( $this->format_order_price( $order, $amount ) ),
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8'
		);
	}

	/**
	 * Check whether StoreApps Smart Coupons is active enough to expose behavior.
	 *
	 * @return bool
	 */
	private function is_storeapps_available(): bool {
		return class_exists( 'WC_Smart_Coupons' ) || defined( 'WC_SC_PLUGIN_FILE' );
	}

	/**
	 * Check whether a coupon is a StoreApps store-credit coupon.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @return bool
	 */
	private function is_store_credit_coupon( WC_Coupon $coupon ): bool {
		return is_callable( array( $coupon, 'is_type' ) ) && $coupon->is_type( 'smart_coupon' );
	}

	/**
	 * Determine whether an order was created by WCPOS.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function is_pos_order( WC_Order $order ): bool {
		if ( function_exists( 'wcpos_is_pos_order' ) ) {
			return wcpos_is_pos_order( $order );
		}

		if ( function_exists( 'woocommerce_pos_is_pos_order' ) ) {
			return woocommerce_pos_is_pos_order( $order );
		}

		return 'woocommerce-pos' === $order->get_created_via() || '1' === $order->get_meta( '_pos', true );
	}

	/**
	 * Determine whether StoreApps includes tax in stored-credit usage.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private function store_credit_includes_tax( WC_Order $order ): bool {
		$environment = $order->get_meta( 'wc_sc_environment', true );
		$before_tax  = is_array( $environment ) && isset( $environment['apply_before_tax'] )
			? $environment['apply_before_tax']
			: get_option( 'woocommerce_smart_coupon_apply_before_tax', 'no' );

		return 'yes' !== $before_tax;
	}

	/**
	 * Get StoreApps plugin version if available.
	 *
	 * @return string
	 */
	private function get_storeapps_version(): string {
		global $woocommerce_smart_coupon;

		if ( is_object( $woocommerce_smart_coupon ) && isset( $woocommerce_smart_coupon->plugin_data['Version'] ) ) {
			return (string) $woocommerce_smart_coupon->plugin_data['Version'];
		}

		return '';
	}
}

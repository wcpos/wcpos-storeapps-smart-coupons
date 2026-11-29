<?php
/**
 * WCPOS store credit declaration and pre-capture checks.
 *
 * @package WCPOS\StoreAppsSmartCoupons
 */

namespace WCPOS\StoreAppsSmartCoupons;

/** StoreApps' answers to the WCPOS coupon and payment contracts. */
final class Coupon_Contract {
	/** Register the store's declaration and payment veto. */
	public static function register(): void {
		add_filter( 'wcpos_coupon_type_descriptors', array( self::class, 'declare_types' ) );
		add_filter( 'wcpos_payment_pre_capture', array( self::class, 'pre_capture' ), 10, 4 );
	}

	/**
	 * Append our descriptor when both sides support the contract.
	 *
	 * @param mixed $descriptors Incoming declarations.
	 * @return mixed
	 */
	public static function declare_types( $descriptors ) {
		if ( ! is_array( $descriptors ) || ! class_exists( '\WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto' ) || ! self::is_storeapps_available() ) {
			return $descriptors;
		}
		$descriptors[] = array(
			'type'     => 'smart_coupon',
			'calc'     => 'store',
			'offline'  => 'none',
			'provider' => 'wcpos-storeapps-smart-coupons',
		);
		return $descriptors;
	}

	/**
	 * Compare unsettled credit with the locked live balance before taking payment.
	 *
	 * @param null|\WP_Error $veto    Incoming veto.
	 * @param \WC_Order      $order   Order under core's order lock.
	 * @param string         $kind    Payment command.
	 * @param array          $context Payment context.
	 * @return null|\WP_Error
	 */
	public static function pre_capture( $veto, $order, $kind, $context ) {
		global $wpdb;

		if ( is_wp_error( $veto ) ) {
			return $veto;
		}

		// R13: the sale has already been made offline, so serialise when possible and never refuse it.
		$offline = 'record' === $kind && ! empty( $context['recorded_offline'] );
		try {
			if ( ! $order instanceof \WC_Order || ! self::is_pos_order( $order ) || ! self::is_storeapps_available() ) {
				return $veto;
			}
			$ids   = array();
			$lines = array();
			foreach ( $order->get_items( 'coupon' ) as $item ) {
				if ( 'yes' === $item->get_meta( 'sc_coupon_deduction_done' ) ) {
					continue;
				}
				$code = wc_format_coupon_code( $item->get_code() );
				$id   = wc_get_coupon_id_by_code( $code );
				if ( ! $id ) {
					$info = json_decode( (string) $item->get_meta( 'coupon_info', true ), true );
					if ( ! is_array( $info ) || 'smart_coupon' !== ( $info[2] ?? null ) ) {
						continue;
					}
					$id = (int) ( $info[0] ?? 0 );
				} elseif ( ! self::is_store_credit_coupon( new \WC_Coupon( $id ) ) ) {
					continue;
				}
				$lines[ $code ] = $item;
				$ids[ $code ]   = $id;
			}
			asort( $ids, SORT_NUMERIC );
			foreach ( $ids as $id ) {
				if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'wcpos_sc_' . $id, 5 ) ) && ! $offline ) {
					return self::busy();
				}
			}
			if ( ! $lines || $offline ) {
				return $veto;
			}

			$contribution = $order->get_meta( 'smart_coupons_contribution' );
			$short        = array();
			$decimals     = wc_get_price_decimals();
			foreach ( $lines as $code => $item ) {
				clean_post_cache( $ids[ $code ] );
				$live = ( $ids[ $code ] > 0 && 'publish' === get_post_status( $ids[ $code ] ) ) ? (float) ( new \WC_Coupon( $ids[ $code ] ) )->get_amount() : 0.0;
				$need = is_array( $contribution ) && array_key_exists( $code, $contribution ) ? (float) $contribution[ $code ] : self::line_credit( $order, $item );
				if ( round( $live, $decimals ) < round( $need, $decimals ) ) {
					$short[ $code ] = $need;
				}
			}
			if ( ! $short ) {
				return $veto;
			}

			$details = array();
			foreach ( $short as $code => $need ) {
				$uuid         = $lines[ $code ]->get_meta( '_woocommerce_pos_uuid' );
				$contribution = $order->get_meta( 'smart_coupons_contribution' );
				if ( is_array( $contribution ) ) {
					unset( $contribution[ $code ] );
					$order->update_meta_data( 'smart_coupons_contribution', $contribution );
				}
				$order->remove_coupon( (string) $code );
				$result = $order->apply_coupon( (string) $code );
				$detail = array(
					'code'           => (string) $code,
					'applied_before' => $need,
					'applied_now'    => 0.0,
				);
				if ( is_wp_error( $result ) ) {
					$detail['removed'] = true;
				} else {
					foreach ( $order->get_items( 'coupon' ) as $item ) {
						if ( wc_format_coupon_code( $item->get_code() ) !== (string) $code ) {
							continue;
						}
						if ( '' !== $uuid ) {
							$item->update_meta_data( '_woocommerce_pos_uuid', $uuid );
						}
						$detail['applied_now'] = self::line_credit( $order, $item );
						break;
					}
					$contribution = $order->get_meta( 'smart_coupons_contribution' );
					$contribution = is_array( $contribution ) ? $contribution : array();
					if ( 0.0 === $detail['applied_now'] ) {
						unset( $contribution[ $code ] );
					} else {
						$contribution[ $code ] = $detail['applied_now'];
					}
					$order->update_meta_data( 'smart_coupons_contribution', $contribution );
				}
				$order->save();
				$details[] = $detail;
			}
			return new \WP_Error(
				'wcpos_store_credit_insufficient',
				__( 'The store credit balance has changed since it was added. The order total has been updated; take the new amount.', 'wcpos-storeapps-smart-coupons' ),
				array( 'detail' => array( 'store_credit' => 1 === count( $details ) ? $details[0] : $details ) )
			);
		} catch ( \Throwable $e ) {
			return $offline ? $veto : self::busy();
		}
	}

	/** Refuse when the balance cannot be checked under the coupon lock. */
	private static function busy(): \WP_Error {
		return new \WP_Error( 'wcpos_store_credit_busy', __( 'Store credit is being used on another sale. Try again.', 'wcpos-storeapps-smart-coupons' ) );
	}

	/** Check that StoreApps is available. */
	private static function is_storeapps_available(): bool {
		return class_exists( 'WC_Smart_Coupons' ) || defined( 'WC_SC_PLUGIN_FILE' );
	}

	/**
	 * Identify store credit rather than a core discount.
	 *
	 * @param \WC_Coupon $coupon Coupon object.
	 */
	private static function is_store_credit_coupon( \WC_Coupon $coupon ): bool {
		return is_callable( array( $coupon, 'is_type' ) ) && $coupon->is_type( 'smart_coupon' );
	}

	/**
	 * Determine whether WCPOS created the order.
	 *
	 * @param \WC_Order $order Order object.
	 */
	private static function is_pos_order( \WC_Order $order ): bool {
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
	 * @param \WC_Order $order Order object.
	 */
	private static function store_credit_includes_tax( \WC_Order $order ): bool {
		$environment = $order->get_meta( 'wc_sc_environment', true );
		$before_tax  = is_array( $environment ) && isset( $environment['apply_before_tax'] )
			? $environment['apply_before_tax']
			: get_option( 'woocommerce_smart_coupon_apply_before_tax', 'no' );
		return 'yes' !== $before_tax;
	}

	/**
	 * Read the credit carried on the line in store price precision.
	 *
	 * @param \WC_Order             $order Order object.
	 * @param \WC_Order_Item_Coupon $item  Coupon line.
	 */
	private static function line_credit( \WC_Order $order, \WC_Order_Item_Coupon $item ): float {
		$credit = abs( (float) $item->get_discount() );
		if ( self::store_credit_includes_tax( $order ) ) {
			$credit += abs( (float) $item->get_discount_tax() );
		}
		return round( $credit, wc_get_price_decimals() );
	}
}

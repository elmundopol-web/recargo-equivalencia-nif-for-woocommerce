<?php
/**
 * Tax Calculator Engine for Recargo de Equivalencia (and Pro Extensibility Hooks).
 *
 * Implements:
 * 1. Mandatory Geographic Filter:
 *    - Recargo de Equivalencia applies ONLY if country === 'ES' and province is NOT in ('TF', 'GC', 'CE', 'ML').
 *    - IRPF withholding (Pro hook) applies ONLY if billing_country === 'ES'.
 * 2. Tolerant Numeric Tax Rate Matching: abs( $applied_rate - $target_iva ) < 0.01.
 * 3. Exact Cent-Level Bracket Rounding on post-coupon net base ($item['line_total'])
 *    injected via $cart->add_fee( $label, $quota, false ) ($taxable = false) so stores
 *    with 'woocommerce_prices_include_tax = yes' never suffer base erosion.
 *
 * @package Fiskalyn_Recargo_Equivalencia_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFES_Tax_Calculator {

	/**
	 * Spanish provinces/territories excluded from IVA and Recargo de Equivalencia (IGIC / IPSI).
	 *
	 * @var array
	 */
	const EXCLUDED_RE_PROVINCES = array( 'TF', 'GC', 'CE', 'ML' );

	/**
	 * Latest computed fiscal breakdown during the current request.
	 *
	 * @var array
	 */
	private static $latest_breakdown = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'calculate_cart_fees' ), 25, 1 );
	}

	/**
	 * Pure check: is a given Country and Province/State eligible for Recargo de Equivalencia?
	 *
	 * Mandatory rule: Country must be 'ES' and province must NOT be Santa Cruz de Tenerife (TF),
	 * Las Palmas (GC), Ceuta (CE), or Melilla (ML).
	 *
	 * @param string $country ISO-2 country code.
	 * @param string $state   Province/State code.
	 * @return bool
	 */
	public static function is_eligible_for_re( $country, $state ) {
		$clean_country = strtoupper( trim( (string) $country ) );
		$clean_state   = strtoupper( trim( (string) $state ) );

		if ( 'ES' !== $clean_country ) {
			return false;
		}

		if ( in_array( $clean_state, self::EXCLUDED_RE_PROVINCES, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Pure check: is a given Billing Country eligible for Spanish IRPF withholding?
	 *
	 * Mandatory rule: Billing country must be 'ES'.
	 *
	 * @param string $billing_country ISO-2 billing country code.
	 * @return bool
	 */
	public static function is_eligible_for_irpf( $billing_country ) {
		return 'ES' === strtoupper( trim( (string) $billing_country ) );
	}

	/**
	 * Match an effective IVA percentage against configured Recargo de Equivalencia brackets
	 * using tolerant floating-point comparison: abs( $rate - $target_iva ) < 0.01.
	 *
	 * @param float $iva_rate_percent Effective IVA percentage applied to the line (e.g. 21.0).
	 * @param array $rate_map         Configured rate brackets.
	 * @return string|null Matched bracket key or null if no match.
	 */
	public static function match_rate_bracket_key( $iva_rate_percent, $rate_map ) {
		$rate = (float) $iva_rate_percent;
		if ( $rate <= 0 ) {
			return null;
		}

		foreach ( $rate_map as $key => $bracket ) {
			if ( ! isset( $bracket['iva'], $bracket['re'] ) ) {
				continue;
			}
			$target_iva = (float) $bracket['iva'];
			if ( abs( $rate - $target_iva ) < 0.01 && (float) $bracket['re'] > 0 ) {
				return (string) $key;
			}
		}

		return null;
	}

	/**
	 * Pure mathematical engine: group normalized line items by matched IVA bracket
	 * and compute rounded Recargo de Equivalencia quotas per bracket.
	 *
	 * Separating this logic into a pure deterministic method ensures 100% unit-test coverage
	 * for mixed-VAT carts, coupons, shipping lines, and cent-level rounding.
	 *
	 * @param array $normalized_lines Array of items: array( 'net_base' => float, 'iva_rate' => float, 'is_shipping' => bool ).
	 * @param array $rate_map         Bracket definitions keyed by slug.
	 * @param int   $decimals         Currency decimals (default 2).
	 * @return array {
	 *     @type array $brackets   Computed brackets with base > 0 and re_quota > 0.
	 *     @type float $total_re   Sum of all rounded R.E. quotas.
	 *     @type float $total_base Sum of all matched net bases.
	 * }
	 */
	public static function compute_re_brackets_from_lines( $normalized_lines, $rate_map, $decimals = 2 ) {
		$accumulated = array();

		foreach ( $rate_map as $key => $bracket ) {
			$accumulated[ $key ] = array(
				'key'          => (string) $key,
				'iva_rate'     => (float) $bracket['iva'],
				're_rate'      => (float) $bracket['re'],
				'net_base'     => 0.0,
				're_quota'     => 0.0,
				'label_format' => isset( $bracket['label'] ) ? (string) $bracket['label'] : 'Recargo de Equivalencia ({rate}%)',
			);
		}

		foreach ( $normalized_lines as $line ) {
			$net_base = isset( $line['net_base'] ) ? (float) $line['net_base'] : 0.0;
			$iva_rate = isset( $line['iva_rate'] ) ? (float) $line['iva_rate'] : 0.0;

			if ( $net_base <= 0 || $iva_rate <= 0 ) {
				continue;
			}

			$matched_key = self::match_rate_bracket_key( $iva_rate, $rate_map );
			if ( null !== $matched_key && isset( $accumulated[ $matched_key ] ) ) {
				$accumulated[ $matched_key ]['net_base'] += $net_base;
			}
		}

		$active_brackets = array();
		$total_re        = 0.0;
		$total_base      = 0.0;

		foreach ( $accumulated as $key => $data ) {
			$rounded_base = round( $data['net_base'], $decimals );
			if ( $rounded_base <= 0 ) {
				continue;
			}

			$re_quota = round( $rounded_base * ( $data['re_rate'] / 100.0 ), $decimals );
			if ( $re_quota <= 0 ) {
				continue;
			}

			$data['net_base']          = $rounded_base;
			$data['re_quota']          = $re_quota;
			$active_brackets[ $key ]   = $data;
			$total_re                 += $re_quota;
			$total_base               += $rounded_base;
		}

		return array(
			'brackets'   => $active_brackets,
			'total_re'   => round( $total_re, $decimals ),
			'total_base' => round( $total_base, $decimals ),
		);
	}

	/**
	 * Get configured Recargo de Equivalencia rate map.
	 *
	 * In the Free version, returns the General rate bracket (default 21% IVA -> 5,2% R.E.).
	 * The Pro Add-on hooks into 'rfes_recargo_rate_map' to append Reduced (10% -> 1,4%)
	 * and Super-reduced (4% -> 0,5%) brackets.
	 *
	 * @return array
	 */
	public static function get_rate_map() {
		$settings = RFES_Plugin::get_settings();
		$gen_iva  = isset( $settings['re_general_iva'] ) ? (float) str_replace( ',', '.', $settings['re_general_iva'] ) : 21.0;
		$gen_re   = isset( $settings['re_general_rate'] ) ? (float) str_replace( ',', '.', $settings['re_general_rate'] ) : 5.2;
		$label    = ! empty( $settings['re_fee_label'] )
			? $settings['re_fee_label']
			: __( 'Recargo de Equivalencia ({rate}% s/ {base})', 'fiskalyn-recargo-equivalencia-for-woocommerce' );

		$map = array(
			'general' => array(
				'iva'   => $gen_iva > 0 ? $gen_iva : 21.0,
				're'    => $gen_re >= 0 ? $gen_re : 5.2,
				'label' => $label,
			),
		);

		return apply_filters( 'rfes_recargo_rate_map', $map, $settings );
	}

	/**
	 * Determine current customer's tax location and billing location.
	 *
	 * @return array {
	 *     @type string $tax_country     Effective country for VAT/R.E.
	 *     @type string $tax_state       Effective province/state for VAT/R.E.
	 *     @type string $billing_country Billing country for IRPF.
	 *     @type string $billing_state   Billing province/state.
	 * }
	 */
	public static function get_customer_locations() {
		$billing_country = 'ES';
		$billing_state   = '';
		$tax_country     = 'ES';
		$tax_state       = '';

		if ( function_exists( 'WC' ) && WC()->customer ) {
			$customer        = WC()->customer;
			$billing_country = (string) $customer->get_billing_country();
			$billing_state   = (string) $customer->get_billing_state();

			$tax_based_on = get_option( 'woocommerce_tax_based_on', 'billing' );
			if ( 'shipping' === $tax_based_on && $customer->get_shipping_country() ) {
				$tax_country = (string) $customer->get_shipping_country();
				$tax_state   = (string) $customer->get_shipping_state();
			} elseif ( 'base' === $tax_based_on ) {
				$base_loc    = wc_get_base_location();
				$tax_country = isset( $base_loc['country'] ) ? (string) $base_loc['country'] : 'ES';
				$tax_state   = isset( $base_loc['state'] ) ? (string) $base_loc['state'] : '';
			} else {
				$tax_country = $billing_country;
				$tax_state   = $billing_state;
			}
		}

		return array(
			'tax_country'     => $tax_country,
			'tax_state'       => $tax_state,
			'billing_country' => $billing_country,
			'billing_state'   => $billing_state,
		);
	}

	/**
	 * Determine active fiscal regime for the current cart/session.
	 *
	 * In Free: returns 're' if Recargo is enabled and logged-in user has the minorista role/flag,
	 * otherwise 'particular'.
	 * In Pro: filtered via 'rfes_active_fiscal_regime' to support live Checkout Block / Classic selector
	 * ('particular', 're', 'irpf').
	 *
	 * @param WC_Cart|null $cart WooCommerce cart object.
	 * @return string 'particular' | 're' | 'irpf'.
	 */
	public static function get_active_fiscal_regime( $cart = null ) {
		$settings = RFES_Plugin::get_settings();
		$regime   = 'particular';

		if ( 'yes' === $settings['enable_recargo'] && RFES_Role_Manager::is_user_in_recargo_regime() ) {
			$regime = 're';
		}

		return (string) apply_filters( 'rfes_active_fiscal_regime', $regime, $cart );
	}

	/**
	 * Extract effective IVA rate percentage applied to a cart item or shipping tax array.
	 *
	 * @param array  $tax_amounts Associative array of rate_id => tax_amount.
	 * @param float  $net_base    Line net base amount.
	 * @param string $tax_class   Fallback product tax class if tax array is empty.
	 * @return float Effective IVA percentage (e.g. 21.0, 10.0, 4.0).
	 */
	public static function resolve_line_iva_percentage( $tax_amounts, $net_base, $tax_class = '' ) {
		if ( is_array( $tax_amounts ) && ! empty( $tax_amounts ) && class_exists( 'WC_Tax' ) ) {
			foreach ( $tax_amounts as $rate_id => $tax_val ) {
				if ( (float) $tax_val > 0 || $net_base > 0 ) {
					$percent = WC_Tax::get_rate_percent_value( $rate_id );
					if ( (float) $percent > 0 ) {
						return (float) $percent;
					}
				}
			}
		}

		// Fallback: calculate effective percentage from sum of taxes / net_base if available.
		if ( is_array( $tax_amounts ) && $net_base > 0 ) {
			$sum_tax = array_sum( array_map( 'floatval', $tax_amounts ) );
			if ( $sum_tax > 0 ) {
				return round( ( $sum_tax / $net_base ) * 100.0, 2 );
			}
		}

		return 0.0;
	}

	/**
	 * Format a Recargo de Equivalencia fee label replacing {rate} and {base}.
	 *
	 * @param string $template  Label template.
	 * @param float  $re_rate   Recargo percentage (e.g. 5.2).
	 * @param float  $net_base  Net taxable base for this bracket.
	 * @param float  $iva_rate  IVA bracket percentage (e.g. 21).
	 * @return string Clean text fee label.
	 */
	public static function format_fee_label( $template, $re_rate, $net_base, $iva_rate ) {
		$rate_str = str_replace( '.', ',', (string) round( $re_rate, 2 ) );
		$iva_str  = str_replace( '.', ',', (string) round( $iva_rate, 1 ) );
		$base_str = number_format( $net_base, 2, ',', '.' ) . ' €';

		$label = str_replace(
			array( '{rate}', '{base}', '{iva}' ),
			array( $rate_str, $base_str, $iva_str ),
			$template
		);

		return wp_strip_all_tags( $label );
	}

	/**
	 * Hook into woocommerce_cart_calculate_fees to apply Recargo de Equivalencia
	 * (and allow Pro add-on to apply multirate R.E. + shipping + IRPF withholding).
	 *
	 * @param WC_Cart $cart WooCommerce cart object.
	 */
	public function calculate_cart_fees( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		if ( ! $cart || ! is_a( $cart, 'WC_Cart' ) ) {
			return;
		}

		$locations = self::get_customer_locations();
		$regime    = self::get_active_fiscal_regime( $cart );
		$decimals  = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		$breakdown = array(
			'fiscal_regime'   => $regime,
			'tax_country'     => $locations['tax_country'],
			'tax_state'       => $locations['tax_state'],
			'billing_country' => $locations['billing_country'],
			'billing_state'   => $locations['billing_state'],
			're_eligible'     => self::is_eligible_for_re( $locations['tax_country'], $locations['tax_state'] ),
			'irpf_eligible'   => self::is_eligible_for_irpf( $locations['billing_country'] ),
			're_brackets'     => array(),
			'total_re_quota'  => 0.0,
			'irpf_rate'       => 0.0,
			'irpf_base'       => 0.0,
			'irpf_quota'      => 0.0,
		);

		// Apply Recargo de Equivalencia if regime === 're' and geographic filter passes.
		if ( 're' === $regime && $breakdown['re_eligible'] ) {
			$normalized_lines = array();

			foreach ( $cart->get_cart() as $cart_item ) {
				$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
				if ( ! $product || ! $product->is_taxable() ) {
					continue;
				}

				// $cart_item['line_total'] is ALWAYS the net post-coupon taxable base without VAT.
				$net_base    = isset( $cart_item['line_total'] ) ? (float) $cart_item['line_total'] : 0.0;
				$tax_amounts = isset( $cart_item['line_tax_data']['total'] ) && is_array( $cart_item['line_tax_data']['total'] )
					? $cart_item['line_tax_data']['total']
					: array();

				$iva_rate = self::resolve_line_iva_percentage( $tax_amounts, $net_base, $product->get_tax_class() );

				if ( $net_base > 0 && $iva_rate > 0 ) {
					$normalized_lines[] = array(
						'net_base'    => $net_base,
						'iva_rate'    => $iva_rate,
						'is_shipping' => false,
					);
				}
			}

			// Allow Pro add-on to include shipping net base in Recargo de Equivalencia brackets.
			$include_shipping = (bool) apply_filters( 'rfes_include_shipping_in_re', false, $cart );
			if ( $include_shipping && (float) $cart->get_shipping_total() > 0 ) {
				$ship_base  = (float) $cart->get_shipping_total();
				$ship_taxes = $cart->get_shipping_taxes();
				$ship_iva   = self::resolve_line_iva_percentage( $ship_taxes, $ship_base );

				if ( $ship_iva > 0 ) {
					$normalized_lines[] = array(
						'net_base'    => $ship_base,
						'iva_rate'    => $ship_iva,
						'is_shipping' => true,
					);
				}
			}

			$rate_map = self::get_rate_map();
			$computed = self::compute_re_brackets_from_lines( $normalized_lines, $rate_map, $decimals );

			foreach ( $computed['brackets'] as $b_key => $bracket ) {
				$fee_label = self::format_fee_label(
					$bracket['label_format'],
					$bracket['re_rate'],
					$bracket['net_base'],
					$bracket['iva_rate']
				);

				// Inject as non-taxable fee ($taxable = false) so product base and VAT remain intact.
				$cart->add_fee( $fee_label, $bracket['re_quota'], false );
			}

			$breakdown['re_brackets']    = $computed['brackets'];
			$breakdown['total_re_quota'] = $computed['total_re'];
		}

		/**
		 * Filter the computed fiscal breakdown after Recargo de Equivalencia calculation.
		 * Used by the Pro Add-on to calculate and inject negative IRPF withholding fees (-15% / -7%)
		 * when $regime === 'irpf' and $breakdown['irpf_eligible'] === true.
		 *
		 * @param array   $breakdown Fiscal breakdown structure.
		 * @param WC_Cart $cart      WooCommerce cart instance.
		 */
		$breakdown = apply_filters( 'rfes_cart_fiscal_breakdown', $breakdown, $cart );

		self::set_latest_breakdown( $breakdown );
	}

	/**
	 * Store latest fiscal breakdown in runtime memory and WooCommerce session.
	 *
	 * @param array $breakdown Fiscal breakdown array.
	 */
	public static function set_latest_breakdown( $breakdown ) {
		self::$latest_breakdown = is_array( $breakdown ) ? $breakdown : array();

		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'rfes_current_breakdown', self::$latest_breakdown );
		}
	}

	/**
	 * Retrieve latest fiscal breakdown from runtime memory or WooCommerce session.
	 *
	 * @return array
	 */
	public static function get_latest_breakdown() {
		if ( ! empty( self::$latest_breakdown ) ) {
			return self::$latest_breakdown;
		}

		if ( function_exists( 'WC' ) && WC()->session ) {
			$from_session = WC()->session->get( 'rfes_current_breakdown' );
			if ( is_array( $from_session ) ) {
				return $from_session;
			}
		}

		return array();
	}
}

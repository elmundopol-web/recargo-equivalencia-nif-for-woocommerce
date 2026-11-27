<?php
/**
 * Algorithmic Validator for Spanish Tax Identification Numbers (NIF, DNI, NIE, CIF).
 *
 * Implements official AEAT / Orden EHA/451/2008 rules:
 * - Standard DNI/NIF (8 digits + Modulo 23 control letter)
 * - NIE (X/Y/Z + 7 digits + Modulo 23 control letter)
 * - Special Personal NIF (K/L/M + 7 digits + control char)
 * - Corporate & Entity CIF (A-H, J, N, P-S, U, V, W + 7 digits + even/odd checksum)
 * - Entity classification for Article 149 LIVA (Recargo de Equivalencia eligibility)
 *
 * @package Fiskalyn_Recargo_Equivalencia_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFES_NIF_Validator {

	/**
	 * Modulo 23 control table for Spanish DNI/NIE.
	 *
	 * @var string
	 */
	const MOD23_LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

	/**
	 * CIF control letter mapping (0 => J, 1 => A, ..., 9 => I).
	 *
	 * @var string
	 */
	const CIF_CONTROL_LETTERS = 'JABCDEFGHI';

	/**
	 * Normalize a raw NIF/NIE/CIF input string.
	 *
	 * Strips whitespace, hyphens, dots, slashes, and optional leading 'ES' country prefix.
	 *
	 * @param string $raw_input Raw tax ID entered by customer.
	 * @return string Normalized uppercase 9-character string.
	 */
	public static function normalize( $raw_input ) {
		$cleaned = strtoupper( trim( (string) $raw_input ) );
		$cleaned = preg_replace( '/[\s\-\.\/\_]+/', '', $cleaned );

		// Strip leading ES prefix if followed by a 9-char Spanish tax ID (e.g., ESB12345678 or ES12345678Z).
		if ( 0 === strpos( $cleaned, 'ES' ) && 11 === strlen( $cleaned ) ) {
			$cleaned = substr( $cleaned, 2 );
		}

		return $cleaned;
	}

	/**
	 * Validate a Spanish NIF, NIE, or CIF and return detailed result.
	 *
	 * @param string $raw_input Raw tax ID string.
	 * @return array {
	 *     @type bool   $valid       Whether the tax ID is valid.
	 *     @type string $normalized  Cleaned uppercase tax ID.
	 *     @type string $type        'dni' | 'nie' | 'nif_especial' | 'cif' | 'invalid'.
	 *     @type string $entity_type 'persona_fisica' | 'entidad_sin_personalidad' | 'sociedad_mercantil' | 'unknown'.
	 *     @type string $error       Human-readable error reason if invalid.
	 * }
	 */
	public static function validate( $raw_input ) {
		$norm = self::normalize( $raw_input );

		if ( empty( $norm ) ) {
			return array(
				'valid'       => false,
				'normalized'  => '',
				'type'        => 'invalid',
				'entity_type' => 'unknown',
				'error'       => __( 'El campo NIF / NIE / CIF está vacío.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		if ( 9 !== strlen( $norm ) ) {
			return array(
				'valid'       => false,
				'normalized'  => $norm,
				'type'        => 'invalid',
				'entity_type' => 'unknown',
				'error'       => __( 'El NIF / NIE / CIF español debe tener exactamente 9 caracteres.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		// 1. Standard DNI / NIF: 8 digits + 1 letter.
		if ( preg_match( '/^([0-9]{8})([A-Z])$/', $norm, $m ) ) {
			$number   = (int) $m[1];
			$letter   = $m[2];
			$expected = substr( self::MOD23_LETTERS, $number % 23, 1 );

			if ( $letter === $expected ) {
				return array(
					'valid'       => true,
					'normalized'  => $norm,
					'type'        => 'dni',
					'entity_type' => 'persona_fisica',
					'error'       => '',
				);
			}

			return array(
				'valid'       => false,
				'normalized'  => $norm,
				'type'        => 'invalid',
				'entity_type' => 'persona_fisica',
				'error'       => __( 'La letra de control del DNI / NIF no es correcta.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		// 2. NIE: X, Y, or Z + 7 digits + 1 letter.
		if ( preg_match( '/^([XYZ])([0-9]{7})([A-Z])$/', $norm, $m ) ) {
			$prefix_map = array(
				'X' => '0',
				'Y' => '1',
				'Z' => '2',
			);
			$number     = (int) ( $prefix_map[ $m[1] ] . $m[2] );
			$letter     = $m[3];
			$expected   = substr( self::MOD23_LETTERS, $number % 23, 1 );

			if ( $letter === $expected ) {
				return array(
					'valid'       => true,
					'normalized'  => $norm,
					'type'        => 'nie',
					'entity_type' => 'persona_fisica',
					'error'       => '',
				);
			}

			return array(
				'valid'       => false,
				'normalized'  => $norm,
				'type'        => 'invalid',
				'entity_type' => 'persona_fisica',
				'error'       => __( 'La letra de control del NIE no es correcta.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		// 3. Special Personal NIF: K, L, or M + 7 digits + control char.
		if ( preg_match( '/^([KLM])([0-9]{7})([A-Z0-9])$/', $norm, $m ) ) {
			$digits       = $m[2];
			$control      = $m[3];
			$mod23_letter = substr( self::MOD23_LETTERS, (int) $digits % 23, 1 );
			$cif_check    = self::compute_cif_control( $digits );

			if ( $control === $mod23_letter || $control === $cif_check['letter'] || $control === $cif_check['digit'] ) {
				return array(
					'valid'       => true,
					'normalized'  => $norm,
					'type'        => 'nif_especial',
					'entity_type' => 'persona_fisica',
					'error'       => '',
				);
			}

			return array(
				'valid'       => false,
				'normalized'  => $norm,
				'type'        => 'invalid',
				'entity_type' => 'persona_fisica',
				'error'       => __( 'El dígito o letra de control del NIF especial (K/L/M) no es válido.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		// 4. Corporate / Entity CIF: [ABCDEFGHJNPQRSUVW] + 7 digits + control digit/letter.
		if ( preg_match( '/^([ABCDEFGHJNPQRSUVW])([0-9]{7})([0-9A-J])$/', $norm, $m ) ) {
			$org_letter = $m[1];
			$digits     = $m[2];
			$control    = $m[3];
			$expected   = self::compute_cif_control( $digits );

			// Entities that allow Recargo de Equivalencia under Art. 149 LIVA: E (Comunidad de Bienes) & J (Sociedad Civil).
			$entity_type = in_array( $org_letter, array( 'E', 'J' ), true )
				? 'entidad_sin_personalidad'
				: 'sociedad_mercantil';

			// Numeric-only control letters: A, B, E, H.
			$must_be_digit = in_array( $org_letter, array( 'A', 'B', 'E', 'H' ), true );
			// Letter-only control letters: P, Q, R, S, N, W.
			$must_be_letter = in_array( $org_letter, array( 'P', 'Q', 'R', 'S', 'N', 'W' ), true );

			$is_valid_cif = false;
			if ( $must_be_digit ) {
				$is_valid_cif = ( $control === $expected['digit'] );
			} elseif ( $must_be_letter ) {
				$is_valid_cif = ( $control === $expected['letter'] );
			} else {
				$is_valid_cif = ( $control === $expected['digit'] || $control === $expected['letter'] );
			}

			if ( $is_valid_cif ) {
				return array(
					'valid'       => true,
					'normalized'  => $norm,
					'type'        => 'cif',
					'entity_type' => $entity_type,
					'error'       => '',
				);
			}

			return array(
				'valid'       => false,
				'normalized'  => $norm,
				'type'        => 'invalid',
				'entity_type' => $entity_type,
				'error'       => __( 'El carácter de control del CIF no es válido.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			);
		}

		return array(
			'valid'       => false,
			'normalized'  => $norm,
			'type'        => 'invalid',
			'entity_type' => 'unknown',
			'error'       => __( 'El formato del NIF / NIE / CIF introducido no es válido.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
		);
	}

	/**
	 * Compute official CIF control digit and control letter for a 7-digit block.
	 *
	 * @param string $seven_digits 7 numeric characters.
	 * @return array {
	 *     @type string $digit  Control digit ('0'..'9').
	 *     @type string $letter Control letter ('J', 'A'..'I').
	 * }
	 */
	public static function compute_cif_control( $seven_digits ) {
		$sum_even = 0;
		$sum_odd  = 0;

		for ( $i = 0; $i < 7; $i++ ) {
			$d = (int) $seven_digits[ $i ];
			// 1-indexed position: ($i + 1). Odd positions are 1, 3, 5, 7 ($i = 0, 2, 4, 6).
			if ( 0 === ( $i % 2 ) ) {
				$doubled  = $d * 2;
				$sum_odd += (int) floor( $doubled / 10 ) + ( $doubled % 10 );
			} else {
				$sum_even += $d;
			}
		}

		$total         = $sum_even + $sum_odd;
		$unit_digit    = $total % 10;
		$control_digit = ( 10 - $unit_digit ) % 10;

		return array(
			'digit'  => (string) $control_digit,
			'letter' => substr( self::CIF_CONTROL_LETTERS, $control_digit, 1 ),
		);
	}

	/**
	 * Check whether a validated tax ID is eligible for Recargo de Equivalencia under Art. 149 LIVA.
	 *
	 * Corporate entities (S.L., S.A., Cooperativas, etc.) are excluded by law from Recargo de Equivalencia.
	 * Only individuals (DNI, NIE, K/L/M) and Comunidades de Bienes / Sociedades Civiles (E, J) qualify.
	 *
	 * @param string $raw_input Raw tax ID.
	 * @return bool
	 */
	public static function can_apply_recargo_equivalencia( $raw_input ) {
		$res = self::validate( $raw_input );
		if ( ! $res['valid'] ) {
			return false;
		}
		return in_array( $res['entity_type'], array( 'persona_fisica', 'entidad_sin_personalidad' ), true );
	}
}

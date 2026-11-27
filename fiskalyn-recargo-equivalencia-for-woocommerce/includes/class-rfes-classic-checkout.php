<?php
/**
 * Classic & Basic Block Checkout Field, Validation & Dual HPOS Order Persistence.
 *
 * Implements:
 * 1. Classic Checkout billing field ('billing_rfes_tax_id') and validation.
 * 2. Basic Checkout Blocks NIF/CIF field via WooCommerce's native
 *    woocommerce_register_additional_checkout_field() API, guarded by
 *    apply_filters( 'rfes_enable_free_blocks_nif_field', true ) so the Pro Add-on
 *    can cleanly disable it when injecting its full Inner Block selector.
 * 3. Dual HPOS Order Metadata Persistence ('_rfes_tax_id', '_rfes_fiscal_regime', '_rfes_breakdown')
 *    on both 'woocommerce_checkout_create_order' and 'woocommerce_store_api_checkout_update_order_from_request'
 *    using exclusively $order->update_meta_data() and $order->get_meta().
 *
 * @package Fiskalyn_Recargo_Equivalencia_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFES_Classic_Checkout {

	/**
	 * Native WooCommerce Blocks additional field ID for the Free version.
	 *
	 * @var string
	 */
	const BLOCK_FIELD_ID = 'rfes/tax-id';

	/**
	 * Tax calculator instance.
	 *
	 * @var RFES_Tax_Calculator
	 */
	private $calculator;

	/**
	 * Constructor.
	 *
	 * @param RFES_Tax_Calculator $calculator Tax calculator engine.
	 */
	public function __construct( $calculator ) {
		$this->calculator = $calculator;

		// 1. Classic Checkout billing field & validation.
		add_filter( 'woocommerce_billing_fields', array( $this, 'register_billing_nif_field' ), 25, 1 );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_classic_checkout_fields' ) );

		// 2. Native Checkout Blocks NIF/CIF field (Additional Checkout Fields API) for Free users.
		add_action( 'woocommerce_init', array( $this, 'register_free_blocks_additional_nif_field' ) );
		add_action( 'woocommerce_set_additional_field_value', array( $this, 'sync_additional_block_field_to_hpos' ), 10, 4 );

		// 3. Dual HPOS Order Metadata Persistence (Classic Checkout + Store API Checkout Blocks).
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order_fiscal_meta_classic' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_order_fiscal_meta_blocks' ), 20, 2 );

		// 4. Display fiscal metadata in Admin Order screen, Customer Order View, and Emails (100% HPOS).
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_order_fiscal_box' ), 10, 1 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'append_nif_to_order_totals_table' ), 20, 2 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render_email_fiscal_summary' ), 15, 4 );
	}

	/**
	 * Register basic NIF / NIE / CIF field in WooCommerce Checkout Blocks using
	 * the native Additional Checkout Fields API (`woocommerce_register_additional_checkout_field`).
	 *
	 * Protected by `apply_filters( 'rfes_enable_free_blocks_nif_field', true )` so the Pro Add-on
	 * disables it cleanly when mounting its interactive Inner Block.
	 */
	public function register_free_blocks_additional_nif_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		$settings = RFES_Plugin::get_settings();
		if ( 'yes' !== $settings['enable_nif_field'] ) {
			return;
		}

		/**
		 * Filter whether to register the Free basic NIF/CIF field in Checkout Blocks.
		 * The Pro Add-on returns false here to avoid duplicate fields when rendering its Inner Block.
		 *
		 * @param bool  $enabled  Whether the free block NIF field is enabled. Default true.
		 * @param array $settings Plugin settings.
		 */
		if ( ! apply_filters( 'rfes_enable_free_blocks_nif_field', true, $settings ) ) {
			return;
		}

		$label = ! empty( $settings['nif_field_label'] ) ? $settings['nif_field_label'] : __( 'NIF / NIE / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' );

		// WooCommerce only runs validate_callback on non-empty values, so the field itself must be
		// registered as required when the customer's regime needs a tax ID (e.g. Recargo de Equivalencia).
		$is_required = self::is_nif_field_required( RFES_Tax_Calculator::get_active_fiscal_regime(), $settings );

		// Pre-fill the field with the tax ID saved on the customer's profile.
		add_filter( 'woocommerce_get_default_value_for_' . self::BLOCK_FIELD_ID, array( $this, 'default_blocks_nif_value' ), 10, 3 );

		woocommerce_register_additional_checkout_field(
			array(
				'id'                => self::BLOCK_FIELD_ID,
				'label'             => $label,
				'optionalLabel'     => sprintf(
					/* translators: %s: field label (e.g. NIF / NIE / CIF) */
					__( '%s (opcional)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
					$label
				),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => $is_required,
				// The Additional Checkout Fields API does not allow 'placeholder' (WC 8.6+ triggers _doing_it_wrong).
				'attributes'        => array(
					'autocomplete' => 'tax-id',
					'title'        => __( 'Formato: 12345678Z (DNI), X1234567L (NIE) o B12345678 (CIF)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
				),
				'sanitize_callback' => function ( $field_value ) {
					return RFES_NIF_Validator::normalize( $field_value );
				},
				'validate_callback' => function ( $field_value ) use ( $settings ) {
					$clean_val       = RFES_NIF_Validator::normalize( $field_value );
					$locations       = RFES_Tax_Calculator::get_customer_locations();
					$billing_country = $locations['billing_country'];
					$regime          = RFES_Tax_Calculator::get_active_fiscal_regime();

					$errors = self::validate_checkout_tax_id_and_regime( $clean_val, $billing_country, $regime, $settings );
					if ( ! empty( $errors ) ) {
						return new WP_Error( 'rfes_invalid_blocks_nif', $errors[0] );
					}
					return true;
				},
			)
		);
	}

	/**
	 * Whether the NIF / NIE / CIF field is mandatory for the given fiscal regime.
	 *
	 * @param string $regime   Active fiscal regime ('particular', 're', 'irpf', ...).
	 * @param array  $settings Plugin settings.
	 * @return bool
	 */
	public static function is_nif_field_required( $regime, $settings ) {
		$requirement = isset( $settings['nif_requirement'] ) ? $settings['nif_requirement'] : 'required_for_re';
		$is_required = ( 'always' === $requirement ) || ( 'required_for_re' === $requirement && 're' === $regime );

		/**
		 * Filter whether the NIF / NIE / CIF field is required at checkout.
		 *
		 * @param bool   $is_required Whether the field is required.
		 * @param string $regime      Active fiscal regime.
		 * @param array  $settings    Plugin settings.
		 */
		return (bool) apply_filters( 'rfes_is_nif_required_for_checkout', $is_required, $regime, $settings );
	}

	/**
	 * Default value for the Checkout Blocks NIF field: the tax ID saved on the customer's profile.
	 *
	 * @param mixed   $value     Default value (null).
	 * @param string  $group     Field group.
	 * @param WC_Data $wc_object Customer or order object.
	 * @return mixed
	 */
	public function default_blocks_nif_value( $value, $group, $wc_object ) {
		if ( null !== $value || ! is_a( $wc_object, 'WC_Customer' ) || $wc_object->get_id() <= 0 ) {
			return $value;
		}
		$saved = RFES_Role_Manager::get_user_tax_id( $wc_object->get_id() );
		return '' !== $saved ? $saved : $value;
	}

	/**
	 * Sync the native Checkout Block additional field ('rfes/tax-id') directly to HPOS order meta
	 * and customer user meta whenever WooCommerce saves additional fields.
	 *
	 * @param string               $key       Additional field ID.
	 * @param mixed                $value     Sanitized field value.
	 * @param string               $group     Field group ('billing', 'shipping', 'other').
	 * @param WC_Order|WC_Customer $wc_object Order or Customer object.
	 */
	public function sync_additional_block_field_to_hpos( $key, $value, $group, $wc_object ) {
		if ( self::BLOCK_FIELD_ID !== $key ) {
			return;
		}

		$clean_nif = RFES_NIF_Validator::normalize( (string) $value );
		if ( empty( $clean_nif ) ) {
			return;
		}

		if ( is_a( $wc_object, 'WC_Order' ) ) {
			$wc_object->update_meta_data( '_rfes_tax_id', $clean_nif );
		} elseif ( is_a( $wc_object, 'WC_Customer' ) && $wc_object->get_id() > 0 ) {
			update_user_meta( $wc_object->get_id(), '_rfes_user_tax_id', $clean_nif );
			update_user_meta( $wc_object->get_id(), 'billing_rfes_tax_id', $clean_nif );
		}
	}

	/**
	 * Add the NIF / NIE / CIF field to WooCommerce Classic Checkout billing fields.
	 *
	 * @param array $fields Existing billing fields.
	 * @return array
	 */
	public function register_billing_nif_field( $fields ) {
		$settings = RFES_Plugin::get_settings();
		if ( 'yes' !== $settings['enable_nif_field'] ) {
			return $fields;
		}

		$regime      = RFES_Tax_Calculator::get_active_fiscal_regime();
		$is_required = self::is_nif_field_required( $regime, $settings );

		$default_nif = RFES_Role_Manager::get_user_tax_id();
		if ( empty( $default_nif ) && function_exists( 'WC' ) && WC()->session ) {
			$session_nif = (string) WC()->session->get( 'rfes_tax_id', '' );
			if ( ! empty( $session_nif ) ) {
				$default_nif = $session_nif;
			}
		}

		$fields['billing_rfes_tax_id'] = array(
			'type'        => 'text',
			'label'       => ! empty( $settings['nif_field_label'] ) ? $settings['nif_field_label'] : __( 'NIF / NIE / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			'placeholder' => ! empty( $settings['nif_field_placeholder'] ) ? $settings['nif_field_placeholder'] : __( 'Ej: 12345678Z o B12345678', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			'required'    => $is_required,
			'class'       => array( 'form-row-wide', 'rfes-nif-field-row' ),
			'clear'       => true,
			'priority'    => 32,
			'default'     => $default_nif,
		);

		return $fields;
	}

	/**
	 * Validate NIF / NIE / CIF and Recargo de Equivalencia eligibility on Classic Checkout submission.
	 */
	public function validate_classic_checkout_fields() {
		$settings = RFES_Plugin::get_settings();
		if ( 'yes' !== $settings['enable_nif_field'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies checkout nonce prior to firing woocommerce_checkout_process.
		$raw_nif = isset( $_POST['billing_rfes_tax_id'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_rfes_tax_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$billing_country = isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : 'ES';

		$regime = RFES_Tax_Calculator::get_active_fiscal_regime();

		// When the billing field is registered as required, WooCommerce already shows its own
		// "is a required field" notice for an empty value: avoid a second, duplicate message.
		if ( '' === RFES_NIF_Validator::normalize( $raw_nif ) && self::is_nif_field_required( $regime, $settings ) ) {
			return;
		}

		$errors = self::validate_checkout_tax_id_and_regime( $raw_nif, $billing_country, $regime, $settings );

		foreach ( $errors as $err_msg ) {
			wc_add_notice( $err_msg, 'error' );
		}
	}

	/**
	 * Pure validation helper shared between Classic Checkout and Store API Checkout Blocks.
	 *
	 * @param string $raw_nif         Submitted tax ID.
	 * @param string $billing_country Billing country ISO-2 code.
	 * @param string $regime          Active fiscal regime ('particular', 're', 'irpf').
	 * @param array  $settings        Plugin settings.
	 * @return array List of translated error strings (empty if valid).
	 */
	public static function validate_checkout_tax_id_and_regime( $raw_nif, $billing_country, $regime, $settings = null ) {
		if ( null === $settings ) {
			$settings = RFES_Plugin::get_settings();
		}

		$errors      = array();
		$clean_nif   = RFES_NIF_Validator::normalize( $raw_nif );
		$requirement = isset( $settings['nif_requirement'] ) ? $settings['nif_requirement'] : 'required_for_re';
		$is_required = ( 'always' === $requirement )
			|| ( 'required_for_re' === $requirement && 're' === $regime )
			|| ( 'irpf' === $regime );

		$is_required = (bool) apply_filters( 'rfes_is_nif_required_for_checkout', $is_required, $regime, $settings );

		if ( $is_required && empty( $clean_nif ) ) {
			$errors[] = __( 'Por favor, introduce tu NIF, NIE o CIF para continuar con el régimen fiscal seleccionado.', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
			return $errors;
		}

		if ( ! empty( $clean_nif ) && 'ES' === strtoupper( trim( $billing_country ) ) && 'yes' === $settings['validate_spanish_nif'] ) {
			$validation = RFES_NIF_Validator::validate( $clean_nif );
			if ( ! $validation['valid'] ) {
				$errors[] = $validation['error'];
				return $errors;
			}

			// Enforce Art. 149 LIVA: corporate CIFs (S.L., S.A., etc.) cannot use Recargo de Equivalencia.
			if ( 're' === $regime && 'yes' === $settings['block_corporate_cif_re'] && ! RFES_NIF_Validator::can_apply_recargo_equivalencia( $clean_nif ) ) {
				$errors[] = __( 'Según el Art. 149 de la Ley del IVA, las sociedades mercantiles (CIF de S.L., S.A., etc.) no pueden tributar en Recargo de Equivalencia (reservado a personas físicas autónomas o Comunidades de Bienes).', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
			}
		}

		return $errors;
	}

	/**
	 * Hook 1 (Classic Checkout): Save fiscal metadata on WC_Order using 100% HPOS CRUD methods.
	 *
	 * @param WC_Order $order Order instance being created.
	 * @param array    $data  Posted checkout data.
	 */
	public function save_order_fiscal_meta_classic( $order, $data ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$raw_nif = '';
		if ( isset( $data['billing_rfes_tax_id'] ) ) {
			$raw_nif = sanitize_text_field( $data['billing_rfes_tax_id'] );
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WC_Checkout.
			$raw_nif = isset( $_POST['billing_rfes_tax_id'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_rfes_tax_id'] ) ) : '';
		}

		if ( empty( $raw_nif ) && function_exists( 'WC' ) && WC()->session ) {
			$raw_nif = (string) WC()->session->get( 'rfes_tax_id', '' );
		}

		$regime    = RFES_Tax_Calculator::get_active_fiscal_regime();
		$breakdown = RFES_Tax_Calculator::get_latest_breakdown();

		self::persist_hpos_fiscal_meta( $order, $raw_nif, $regime, $breakdown );
	}

	/**
	 * Hook 2 (Checkout Blocks / Store API): Save fiscal metadata on WC_Order using 100% HPOS CRUD methods.
	 *
	 * Extracts the NIF from:
	 * 1. Pro Store API extension payload ('extensions' -> 'rfes-b2b-spain' -> 'tax_id')
	 * 2. Free native Additional Checkout Field ('additional_fields' -> 'rfes/tax-id' or '_wc_other/rfes/tax-id')
	 * 3. Active WooCommerce session ('rfes_tax_id') or logged-in customer profile.
	 *
	 * @param WC_Order        $order   Order instance.
	 * @param WP_REST_Request $request Store API REST request.
	 */
	public function save_order_fiscal_meta_blocks( $order, $request ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$raw_nif = (string) $order->get_meta( '_rfes_tax_id', true );

		if ( empty( $raw_nif ) && is_a( $request, 'WP_REST_Request' ) ) {
			// 1. Check Pro Store API extension payload.
			$extensions = $request->get_param( 'extensions' );
			if ( is_array( $extensions ) && isset( $extensions['rfes-b2b-spain']['tax_id'] ) ) {
				$raw_nif = sanitize_text_field( $extensions['rfes-b2b-spain']['tax_id'] );
			}

			// 2. Check Free native Additional Checkout Field payload in Store API request.
			if ( empty( $raw_nif ) ) {
				$add_fields = $request->get_param( 'additional_fields' );
				if ( is_array( $add_fields ) && ! empty( $add_fields[ self::BLOCK_FIELD_ID ] ) ) {
					$raw_nif = sanitize_text_field( $add_fields[ self::BLOCK_FIELD_ID ] );
				}
			}
		}

		// 3. Check order meta written by WooCommerce Additional Checkout Fields API.
		if ( empty( $raw_nif ) ) {
			$wc_other_nif = (string) $order->get_meta( '_wc_other/' . self::BLOCK_FIELD_ID, true );
			if ( ! empty( $wc_other_nif ) ) {
				$raw_nif = $wc_other_nif;
			}
		}

		if ( empty( $raw_nif ) && function_exists( 'WC' ) && WC()->session ) {
			$raw_nif = (string) WC()->session->get( 'rfes_tax_id', '' );
		}
		if ( empty( $raw_nif ) ) {
			$raw_nif = RFES_Role_Manager::get_user_tax_id( $order->get_customer_id() );
		}

		$regime    = RFES_Tax_Calculator::get_active_fiscal_regime();
		$breakdown = RFES_Tax_Calculator::get_latest_breakdown();

		self::persist_hpos_fiscal_meta( $order, $raw_nif, $regime, $breakdown );
	}

	/**
	 * Unified 100% HPOS-native metadata persistence on WC_Order.
	 *
	 * Exclusively uses $order->update_meta_data() CRUD API.
	 *
	 * @param WC_Order $order     Order object.
	 * @param string   $raw_nif   Customer tax ID.
	 * @param string   $regime    Fiscal regime ('particular', 're', 'irpf').
	 * @param array    $breakdown Detailed accounting breakdown.
	 */
	public static function persist_hpos_fiscal_meta( $order, $raw_nif, $regime, $breakdown ) {
		$clean_nif    = RFES_NIF_Validator::normalize( $raw_nif );
		$clean_regime = sanitize_key( $regime );

		if ( ! empty( $clean_nif ) ) {
			$order->update_meta_data( '_rfes_tax_id', $clean_nif );

			// Also save on customer user profile if logged in.
			$customer_id = $order->get_customer_id();
			if ( $customer_id > 0 ) {
				update_user_meta( $customer_id, '_rfes_user_tax_id', $clean_nif );
				update_user_meta( $customer_id, 'billing_rfes_tax_id', $clean_nif );
			}
		}

		$order->update_meta_data( '_rfes_fiscal_regime', ! empty( $clean_regime ) ? $clean_regime : 'particular' );

		if ( is_array( $breakdown ) && ! empty( $breakdown ) ) {
			$order->update_meta_data( '_rfes_breakdown', $breakdown );
		}
	}

	/**
	 * Get human-readable label for a stored fiscal regime slug.
	 *
	 * @param string $regime Regime slug.
	 * @return string
	 */
	public static function get_regime_label( $regime ) {
		switch ( $regime ) {
			case 're':
				return __( 'Minorista con Recargo de Equivalencia', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
			case 'irpf':
				return __( 'Profesional / Empresa con Retención IRPF', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
			case 'empresa':
				return __( 'Empresa / Profesional (Factura con NIF/CIF)', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
			case 'particular':
			default:
				return __( 'Particular / Régimen General IVA', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
		}
	}

	/**
	 * Display NIF/CIF and Fiscal Regime box in WooCommerce Admin Order details (HPOS compatible).
	 *
	 * @param WC_Order $order Order object.
	 */
	public function render_admin_order_fiscal_box( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$tax_id    = (string) $order->get_meta( '_rfes_tax_id', true );
		$regime    = (string) $order->get_meta( '_rfes_fiscal_regime', true );
		$breakdown = $order->get_meta( '_rfes_breakdown', true );

		if ( empty( $tax_id ) && ( empty( $regime ) || 'particular' === $regime ) ) {
			return;
		}
		?>
		<div class="rfes-admin-order-box" style="margin-top:12px;padding:10px 12px;background:#f0fdf4;border-left:4px solid #0f766e;border-radius:4px;">
			<p style="margin:0 0 4px;">
				<strong><?php esc_html_e( 'Datos Fiscales España:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong>
			</p>
			<?php if ( ! empty( $tax_id ) ) : ?>
				<p style="margin:2px 0;">
					<strong><?php esc_html_e( 'NIF / NIE / CIF:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong>
					<code><?php echo esc_html( $tax_id ); ?></code>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $regime ) ) : ?>
				<p style="margin:2px 0;">
					<strong><?php esc_html_e( 'Régimen:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong>
					<?php echo esc_html( self::get_regime_label( $regime ) ); ?>
				</p>
			<?php endif; ?>
			<?php if ( is_array( $breakdown ) && ! empty( $breakdown['total_re_quota'] ) && (float) $breakdown['total_re_quota'] > 0 ) : ?>
				<p style="margin:2px 0;">
					<strong><?php esc_html_e( 'Total Recargo Equivalencia:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong>
					<?php echo wp_kses_post( wc_price( (float) $breakdown['total_re_quota'], array( 'currency' => $order->get_currency() ) ) ); ?>
				</p>
			<?php endif; ?>
			<?php if ( is_array( $breakdown ) && ! empty( $breakdown['irpf_quota'] ) && (float) $breakdown['irpf_quota'] > 0 ) : ?>
				<p style="margin:2px 0;">
					<strong><?php esc_html_e( 'Retención IRPF Aplicada:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong>
					-<?php echo wp_kses_post( wc_price( (float) $breakdown['irpf_quota'], array( 'currency' => $order->get_currency() ) ) ); ?>
					(<?php echo esc_html( (string) $breakdown['irpf_rate'] ); ?>%)
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Append customer's NIF/CIF row to frontend order details and invoice tables (HPOS compatible).
	 *
	 * @param array    $total_rows Existing total rows.
	 * @param WC_Order $order      Order object.
	 * @return array
	 */
	public function append_nif_to_order_totals_table( $total_rows, $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return $total_rows;
		}

		$tax_id = (string) $order->get_meta( '_rfes_tax_id', true );
		if ( ! empty( $tax_id ) ) {
			$settings = RFES_Plugin::get_settings();
			$label    = ! empty( $settings['nif_field_label'] ) ? $settings['nif_field_label'] : __( 'NIF / NIE / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' );

			$total_rows['rfes_tax_id'] = array(
				'label' => esc_html( $label ) . ':',
				'value' => esc_html( $tax_id ),
			);
		}

		return $total_rows;
	}

	/**
	 * Output fiscal regime and NIF summary in WooCommerce order emails.
	 *
	 * @param WC_Order $order         Order object.
	 * @param bool     $sent_to_admin Whether email is sent to admin.
	 * @param bool     $plain_text    Whether email is plain text.
	 * @param WC_Email $email         Email object.
	 */
	public function render_email_fiscal_summary( $order, $sent_to_admin, $plain_text, $email = null ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		$tax_id = (string) $order->get_meta( '_rfes_tax_id', true );
		$regime = (string) $order->get_meta( '_rfes_fiscal_regime', true );

		if ( empty( $tax_id ) && ( empty( $regime ) || 'particular' === $regime ) ) {
			return;
		}

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'NIF / NIE / CIF:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ) . ' ' . esc_html( $tax_id ) . "\n";
			echo esc_html__( 'Régimen Fiscal:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ) . ' ' . esc_html( self::get_regime_label( $regime ) ) . "\n";
			return;
		}

		echo '<p style="margin:12px 0;"><strong>' . esc_html__( 'NIF / NIE / CIF:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ) . '</strong> ' . esc_html( $tax_id );
		if ( ! empty( $regime ) && 'particular' !== $regime ) {
			echo ' &mdash; <strong>' . esc_html__( 'Régimen Fiscal:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ) . '</strong> ' . esc_html( self::get_regime_label( $regime ) );
		}
		echo '</p>';
	}
}

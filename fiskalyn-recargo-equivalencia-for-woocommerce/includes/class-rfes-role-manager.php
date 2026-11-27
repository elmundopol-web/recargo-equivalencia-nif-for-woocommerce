<?php
/**
 * Role & User Fiscal Profile Manager for Recargo de Equivalencia.
 *
 * Registers the 'rfes_minorista_re' role ('Minorista con Recargo de Equivalencia'),
 * renders fiscal fields on the WordPress user edit screen, and determines whether
 * a logged-in customer has Recargo de Equivalencia enabled by role or user meta.
 *
 * @package Fiskalyn_Recargo_Equivalencia_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFES_Role_Manager {

	/**
	 * Role slug for retail merchants under Recargo de Equivalencia.
	 *
	 * @var string
	 */
	const ROLE_SLUG = 'rfes_minorista_re';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( __CLASS__, 'register_minorista_role' ) );
		add_action( 'show_user_profile', array( $this, 'render_user_fiscal_fields' ) );
		add_action( 'edit_user_profile', array( $this, 'render_user_fiscal_fields' ) );
		add_action( 'personal_options_update', array( $this, 'save_user_fiscal_fields' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_user_fiscal_fields' ) );
	}

	/**
	 * Ensure the 'rfes_minorista_re' user role exists with standard customer capabilities.
	 */
	public static function register_minorista_role() {
		if ( get_role( self::ROLE_SLUG ) ) {
			return;
		}

		$customer_role = get_role( 'customer' );
		$capabilities  = $customer_role ? $customer_role->capabilities : array( 'read' => true );

		add_role(
			self::ROLE_SLUG,
			__( 'Minorista con Recargo de Equivalencia', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			$capabilities
		);
	}

	/**
	 * Check if a user ID is marked for Recargo de Equivalencia by role or individual user flag.
	 *
	 * @param int $user_id WordPress User ID (defaults to current logged-in user).
	 * @return bool
	 */
	public static function is_user_in_recargo_regime( $user_id = 0 ) {
		if ( $user_id <= 0 ) {
			$user_id = get_current_user_id();
		}
		if ( $user_id <= 0 ) {
			return false;
		}

		// 1. Check explicit per-user override toggle.
		$user_toggle = get_user_meta( $user_id, '_rfes_user_apply_re', true );
		if ( 'yes' === $user_toggle ) {
			return true;
		}

		// 2. Check user's roles against configured Recargo de Equivalencia roles.
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->roles ) || ! is_array( $user->roles ) ) {
			return false;
		}

		$settings      = RFES_Plugin::get_settings();
		$allowed_roles = isset( $settings['re_roles'] ) && is_array( $settings['re_roles'] )
			? $settings['re_roles']
			: array( self::ROLE_SLUG );

		$matched = array_intersect( $user->roles, $allowed_roles );
		return ! empty( $matched );
	}

	/**
	 * Get stored NIF/NIE/CIF for a user ID.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function get_user_tax_id( $user_id = 0 ) {
		if ( $user_id <= 0 ) {
			$user_id = get_current_user_id();
		}
		if ( $user_id <= 0 ) {
			return '';
		}
		$tax_id = (string) get_user_meta( $user_id, '_rfes_user_tax_id', true );
		if ( '' === $tax_id ) {
			$tax_id = (string) get_user_meta( $user_id, 'billing_rfes_tax_id', true );
		}
		return $tax_id;
	}

	/**
	 * Render fiscal profile fields on the WordPress user edit screen.
	 *
	 * @param WP_User $user User object being edited.
	 */
	public function render_user_fiscal_fields( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		$tax_id   = self::get_user_tax_id( $user->ID );
		$apply_re = get_user_meta( $user->ID, '_rfes_user_apply_re', true );
		$has_role = in_array( self::ROLE_SLUG, (array) $user->roles, true );

		wp_nonce_field( 'rfes_save_user_fiscal_profile', 'rfes_user_fiscal_nonce' );
		?>
		<h2><?php esc_html_e( 'Fiskalyn — Datos fiscales del cliente (WooCommerce)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="rfes_user_tax_id"><?php esc_html_e( 'NIF / NIE / CIF Fiscal', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
				<td>
					<input type="text" name="rfes_user_tax_id" id="rfes_user_tax_id" value="<?php echo esc_attr( $tax_id ); ?>" class="regular-text" placeholder="12345678Z" />
					<p class="description">
						<?php esc_html_e( 'Identificador fiscal del cliente que se precargará automáticamente en sus pedidos de WooCommerce.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Régimen de Recargo de Equivalencia', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
				<td>
					<label for="rfes_user_apply_re">
						<input type="checkbox" name="rfes_user_apply_re" id="rfes_user_apply_re" value="yes" <?php checked( 'yes' === $apply_re || $has_role ); ?> />
						<?php esc_html_e( 'Aplicar automáticamente el Recargo de Equivalencia a las compras de este cliente (si su dirección está en Península o Baleares).', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Save fiscal profile fields from user edit screen.
	 *
	 * @param int $user_id User ID.
	 */
	public function save_user_fiscal_fields( $user_id ) {
		if ( ! isset( $_POST['rfes_user_fiscal_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rfes_user_fiscal_nonce'] ) ), 'rfes_save_user_fiscal_profile' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		if ( isset( $_POST['rfes_user_tax_id'] ) ) {
			$raw_nif = sanitize_text_field( wp_unslash( $_POST['rfes_user_tax_id'] ) );
			$norm    = RFES_NIF_Validator::normalize( $raw_nif );
			update_user_meta( $user_id, '_rfes_user_tax_id', $norm );
			update_user_meta( $user_id, 'billing_rfes_tax_id', $norm );
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			$apply_re = isset( $_POST['rfes_user_apply_re'] ) ? 'yes' : 'no';
			update_user_meta( $user_id, '_rfes_user_apply_re', $apply_re );
		}
	}
}

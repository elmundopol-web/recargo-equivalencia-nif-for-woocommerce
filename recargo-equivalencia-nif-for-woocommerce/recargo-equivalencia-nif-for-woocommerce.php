<?php
/**
 * Plugin Name:       Nexo – Recargo de Equivalencia y NIF/CIF for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/recargo-equivalencia-nif-for-woocommerce/
 * Description:       Fiscalidad B2B España para WooCommerce: aplica el Recargo de Equivalencia por rol de cliente minorista (con filtro geográfico Península/Baleares) y añade validación algorítmica oficial de NIF, NIE y CIF en el checkout. 100% compatible con HPOS.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Fiscalidad B2B España
 * Author URI:        https://payhip.com/NexoWP
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       recargo-equivalencia-nif-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Recargo_Equivalencia_NIF_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RFES_VERSION', '1.0.0' );
define( 'RFES_PLUGIN_FILE', __FILE__ );
define( 'RFES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'RFES_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'RFES_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'RFES_PRO_UPGRADE_URL', 'https://payhip.com/NexoWP' );

/**
 * Declare explicit compatibility with WooCommerce HPOS (custom_order_tables)
 * and WooCommerce Cart & Checkout Blocks.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Main Bootstrap Class for Recargo de Equivalencia y NIF/CIF for WooCommerce (Free Core).
 */
final class RFES_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var RFES_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Role manager instance.
	 *
	 * @var RFES_Role_Manager
	 */
	public $role_manager;

	/**
	 * Tax calculator instance.
	 *
	 * @var RFES_Tax_Calculator
	 */
	public $tax_calculator;

	/**
	 * Classic checkout & HPOS order manager instance.
	 *
	 * @var RFES_Classic_Checkout
	 */
	public $checkout;

	/**
	 * Admin settings instance.
	 *
	 * @var RFES_Admin_Settings
	 */
	public $admin;

	/**
	 * Get singleton instance.
	 *
	 * @return RFES_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init_modules' ), 20 );
		add_filter( 'plugin_action_links_' . RFES_PLUGIN_BASENAME, array( $this, 'filter_action_links' ) );
	}

	/**
	 * Get plugin settings merged with safe defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'enable_recargo'           => 'yes',
			're_general_iva'           => '21',
			're_general_rate'          => '5.2',
			're_fee_label'             => 'Recargo de Equivalencia ({rate}% s/ {base})',
			're_roles'                 => array( 'rfes_minorista_re' ),
			'block_corporate_cif_re'   => 'yes',
			'enable_nif_field'         => 'yes',
			'nif_field_label'          => 'NIF / NIE / CIF',
			'nif_field_placeholder'    => 'Ej: 12345678Z o B12345678',
			'nif_requirement'          => 'required_for_re',
			'validate_spanish_nif'     => 'yes',
			'delete_data_on_uninstall' => 'no',
		);

		$saved = get_option( 'rfes_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Check whether the Pro Add-on plugin is active.
	 *
	 * @return bool
	 */
	public static function is_pro_addon_active() {
		return (bool) apply_filters( 'rfes_is_pro_addon_active', false );
	}

	/**
	 * Load core classes and initialize hooks once WooCommerce is loaded.
	 */
	public function init_modules() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'render_missing_wc_notice' ) );
			return;
		}

		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-nif-validator.php';
		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-role-manager.php';
		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-tax-calculator.php';
		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-classic-checkout.php';
		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-admin-settings.php';

		$this->role_manager   = new RFES_Role_Manager();
		$this->tax_calculator = new RFES_Tax_Calculator();
		$this->checkout       = new RFES_Classic_Checkout( $this->tax_calculator );
		$this->admin          = new RFES_Admin_Settings();

		/**
		 * Fires after the Free core modules of Recargo de Equivalencia & NIF/CIF are initialized.
		 * Used by the Pro Add-on to attach its multirate, IRPF, Checkout Block, and PDF Invoice modules.
		 *
		 * @param RFES_Plugin $plugin Main plugin instance.
		 */
		do_action( 'rfes_loaded', $this );
	}

	/**
	 * Admin notice if WooCommerce is not active.
	 */
	public function render_missing_wc_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'Recargo de Equivalencia y NIF/CIF requiere que WooCommerce esté instalado y activo.', 'recargo-equivalencia-nif-for-woocommerce' );
		echo '</p></div>';
	}

	/**
	 * Add quick links on the WordPress Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function filter_action_links( $links ) {
		$settings_url = admin_url( 'admin.php?page=rfes-fiscalidad-espana' );
		$custom       = array(
			'settings' => '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Ajustes Fiscales', 'recargo-equivalencia-nif-for-woocommerce' ) . '</a>',
		);

		if ( ! self::is_pro_addon_active() ) {
			$pro_url       = apply_filters( 'rfes_pro_upgrade_url', RFES_PRO_UPGRADE_URL );
			$custom['pro'] = '<a href="' . esc_url( $pro_url ) . '" target="_blank" rel="noopener noreferrer" style="color:#0f766e;font-weight:700;">' . esc_html__( 'Versión Pro (Bloques + IRPF + Multitasa)', 'recargo-equivalencia-nif-for-woocommerce' ) . '</a>';
		}

		return array_merge( $custom, $links );
	}

	/**
	 * Activation hook: initialize default settings and register the 'rfes_minorista_re' role.
	 */
	public static function activate() {
		require_once RFES_PLUGIN_DIR . 'includes/class-rfes-role-manager.php';
		RFES_Role_Manager::register_minorista_role();

		$existing = get_option( 'rfes_settings', false );
		if ( false === $existing || ! is_array( $existing ) ) {
			update_option( 'rfes_settings', self::get_settings() );
		}
	}
}

register_activation_hook( __FILE__, array( 'RFES_Plugin', 'activate' ) );

/**
 * Access the singleton instance of RFES_Plugin.
 *
 * @return RFES_Plugin
 */
function rfes_plugin() {
	return RFES_Plugin::instance();
}

rfes_plugin();

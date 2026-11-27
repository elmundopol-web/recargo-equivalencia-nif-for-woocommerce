<?php
/**
 * Admin Settings Page for Fiskalyn – Recargo de Equivalencia y NIF/CIF for WooCommerce (Free Core).
 *
 * Located under WooCommerce -> Fiscalidad España.
 * Exposes extensible tabs ('rfes_admin_tabs' and 'rfes_render_admin_tab_{$tab}')
 * so the Pro Add-on attaches seamlessly without duplicating menu entries.
 *
 * @package Fiskalyn_Recargo_Equivalencia_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFES_Admin_Settings {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 58 );
		add_action( 'admin_init', array( $this, 'handle_form_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
	}

	/**
	 * Add submenu under WooCommerce.
	 */
	public function register_submenu() {
		add_submenu_page(
			'woocommerce',
			__( 'Fiskalyn (Recargo de Equivalencia y NIF/CIF)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			__( 'Fiscalidad España', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			'manage_woocommerce',
			'rfes-fiscalidad-espana',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Enqueue local admin CSS only on our settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_styles( $hook_suffix ) {
		if ( false === strpos( $hook_suffix, 'rfes-fiscalidad-espana' ) ) {
			return;
		}

		wp_enqueue_style(
			'rfes-admin-css',
			RFES_PLUGIN_URL . 'assets/css/rfes-admin.css',
			array(),
			RFES_VERSION
		);
	}

	/**
	 * Handle saving core Free settings with strict nonce and capability checks.
	 */
	public function handle_form_save() {
		if ( ! isset( $_POST['rfes_save_free_settings'] ) ) {
			return;
		}

		check_admin_referer( 'rfes_save_settings_action', 'rfes_settings_nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$current = RFES_Plugin::get_settings();

		$current['enable_recargo']         = isset( $_POST['enable_recargo'] ) ? 'yes' : 'no';
		$current['re_general_iva']         = isset( $_POST['re_general_iva'] ) ? sanitize_text_field( wp_unslash( $_POST['re_general_iva'] ) ) : '21';
		$current['re_general_rate']        = isset( $_POST['re_general_rate'] ) ? sanitize_text_field( wp_unslash( $_POST['re_general_rate'] ) ) : '5.2';
		$current['re_fee_label']           = isset( $_POST['re_fee_label'] ) ? sanitize_text_field( wp_unslash( $_POST['re_fee_label'] ) ) : 'Recargo de Equivalencia ({rate}% s/ {base})';
		$current['block_corporate_cif_re'] = isset( $_POST['block_corporate_cif_re'] ) ? 'yes' : 'no';

		$posted_roles = isset( $_POST['re_roles'] ) && is_array( $_POST['re_roles'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['re_roles'] ) )
			: array( RFES_Role_Manager::ROLE_SLUG );

		$current['re_roles']               = ! empty( $posted_roles ) ? array_values( $posted_roles ) : array( RFES_Role_Manager::ROLE_SLUG );
		$current['enable_nif_field']       = isset( $_POST['enable_nif_field'] ) ? 'yes' : 'no';
		$current['nif_field_label']        = isset( $_POST['nif_field_label'] ) ? sanitize_text_field( wp_unslash( $_POST['nif_field_label'] ) ) : 'NIF / NIE / CIF';
		$current['nif_field_placeholder']  = isset( $_POST['nif_field_placeholder'] ) ? sanitize_text_field( wp_unslash( $_POST['nif_field_placeholder'] ) ) : 'Ej: 12345678Z o B12345678';

		$allowed_req = array( 'optional', 'required_for_re', 'always' );
		$posted_req  = isset( $_POST['nif_requirement'] ) ? sanitize_key( wp_unslash( $_POST['nif_requirement'] ) ) : 'required_for_re';
		$current['nif_requirement']        = in_array( $posted_req, $allowed_req, true ) ? $posted_req : 'required_for_re';

		$current['validate_spanish_nif']     = isset( $_POST['validate_spanish_nif'] ) ? 'yes' : 'no';
		$current['delete_data_on_uninstall'] = isset( $_POST['delete_data_on_uninstall'] ) ? 'yes' : 'no';

		update_option( 'rfes_settings', $current );

		add_settings_error(
			'rfes_notices',
			'rfes_settings_saved',
			__( 'Ajustes de Fiscalidad España guardados correctamente.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
			'updated'
		);
	}

	/**
	 * Render the admin settings screen.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permisos suficientes para acceder a esta página.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		$is_pro     = RFES_Plugin::is_pro_addon_active();
		$settings   = RFES_Plugin::get_settings();

		$default_tabs = array(
			'general' => __( '1. Recargo de Equivalencia y NIF/CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ),
		);

		if ( ! $is_pro ) {
			$default_tabs['pro_info'] = __( '2. Selector en Bloques, Multitasa e IRPF (Pro)', 'fiskalyn-recargo-equivalencia-for-woocommerce' );
		}

		$tabs = apply_filters( 'rfes_admin_tabs', $default_tabs, $is_pro );
		?>
		<div class="wrap rfes-admin-wrap">
			<div class="rfes-header">
				<div>
					<span class="rfes-badge-es">ESPAÑA B2B · HPOS</span>
					<h1><?php esc_html_e( 'Fiskalyn — Recargo de Equivalencia y NIF/CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></h1>
					<p><?php esc_html_e( 'Gestión fiscal para WooCommerce compatible con HPOS: Recargo de Equivalencia con filtro geográfico (Península/Baleares) y validación algorítmica de NIF, NIE y CIF.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></p>
				</div>
				<div class="rfes-version-box">
					<span>v<?php echo esc_html( RFES_VERSION ); ?></span>
					<?php if ( $is_pro ) : ?>
						<span class="rfes-pill-pro"><?php esc_html_e( 'ADD-ON PRO ACTIVO', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></span>
					<?php else : ?>
						<span class="rfes-pill-free"><?php esc_html_e( 'VERSIÓN FREE', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<?php settings_errors( 'rfes_notices' ); ?>

			<nav class="nav-tab-wrapper rfes-tabs">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=rfes-fiscalidad-espana&tab=' . $tab_key ) ); ?>"
					   class="nav-tab <?php echo $active_tab === $tab_key ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="rfes-tab-content">
				<?php
				if ( 'general' === $active_tab ) {
					$this->render_general_tab( $settings );
				} elseif ( 'pro_info' === $active_tab && ! $is_pro ) {
					$this->render_pro_info_tab();
				} else {
					/**
					 * Render custom tab registered by the Pro Add-on.
					 *
					 * @param array $settings Current core settings.
					 */
					do_action( 'rfes_render_admin_tab_' . $active_tab, $settings );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Tab 1: Core Recargo de Equivalencia & NIF/CIF Settings.
	 *
	 * @param array $settings Current settings array.
	 */
	private function render_general_tab( $settings ) {
		global $wp_roles;
		$all_roles = isset( $wp_roles->roles ) && is_array( $wp_roles->roles ) ? $wp_roles->roles : array();
		$re_roles  = isset( $settings['re_roles'] ) && is_array( $settings['re_roles'] ) ? $settings['re_roles'] : array( RFES_Role_Manager::ROLE_SLUG );
		?>
		<div class="rfes-card">
			<form method="post" action="">
				<?php wp_nonce_field( 'rfes_save_settings_action', 'rfes_settings_nonce' ); ?>

				<h2><?php esc_html_e( 'A. Configuración del Recargo de Equivalencia (Por Rol de Usuario)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'El Recargo de Equivalencia se aplica automáticamente sobre la base imponible neta post-descuento solo cuando la dirección fiscal/envío está en España (excluyendo Canarias, Ceuta y Melilla).', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
				</p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Activar Recargo de Equivalencia', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enable_recargo" value="yes" <?php checked( $settings['enable_recargo'], 'yes' ); ?> />
								<?php esc_html_e( 'Aplicar Recargo de Equivalencia a los clientes minoristas asignados', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Roles sujetos a Recargo de Equivalencia', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $all_roles as $role_key => $role_data ) : ?>
									<label style="display:inline-block;margin:0 16px 8px 0;">
										<input type="checkbox" name="re_roles[]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, $re_roles, true ) ); ?> />
										<?php echo esc_html( translate_user_role( $role_data['name'] ) ); ?> (<code><?php echo esc_html( $role_key ); ?></code>)
									</label><br>
								<?php endforeach; ?>
								<p class="description">
									<?php esc_html_e( 'También puedes activar el Recargo de Equivalencia para un cliente individual desde Usuarios -> Editar Usuario.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="re_general_iva"><?php esc_html_e( 'Tramo IVA General (%)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="re_general_iva" name="re_general_iva" value="<?php echo esc_attr( $settings['re_general_iva'] ); ?>" class="small-text" /> %
							&rarr;
							<label for="re_general_rate"><strong><?php esc_html_e( 'Recargo Equivalencia (%):', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong></label>
							<input type="text" id="re_general_rate" name="re_general_rate" value="<?php echo esc_attr( $settings['re_general_rate'] ); ?>" class="small-text" /> %
							<p class="description">
								<?php esc_html_e( 'Por defecto en España: productos con 21% de IVA llevan un +5,2% de Recargo de Equivalencia.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="re_fee_label"><?php esc_html_e( 'Formato del Concepto en Carrito y Factura', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="re_fee_label" name="re_fee_label" value="<?php echo esc_attr( $settings['re_fee_label'] ); ?>" class="regular-text" style="width:100%;max-width:420px;" />
							<p class="description">
								<?php esc_html_e( 'Variables disponibles: {rate} (porcentaje R.E., ej: 5,2), {base} (base imponible neta del tramo), {iva} (tipo de IVA, ej: 21).', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Restricción Legal Art. 149 Ley del IVA', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="block_corporate_cif_re" value="yes" <?php checked( $settings['block_corporate_cif_re'], 'yes' ); ?> />
								<?php esc_html_e( 'Impedir aplicar Recargo de Equivalencia si el cliente introduce un CIF de Sociedad Mercantil (S.L., S.A., etc.)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<hr>

				<h2><?php esc_html_e( 'B. Campo y Validación Algorítmica de NIF / NIE / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mostrar Campo NIF / NIE / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enable_nif_field" value="yes" <?php checked( $settings['enable_nif_field'], 'yes' ); ?> />
								<?php esc_html_e( 'Añadir campo NIF / NIE / CIF en los datos de facturación del checkout y guardarlo en el pedido (HPOS)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="nif_field_label"><?php esc_html_e( 'Etiqueta del Campo', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="nif_field_label" name="nif_field_label" value="<?php echo esc_attr( $settings['nif_field_label'] ); ?>" class="regular-text" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="nif_field_placeholder"><?php esc_html_e( 'Texto de Ejemplo (Placeholder)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="nif_field_placeholder" name="nif_field_placeholder" value="<?php echo esc_attr( $settings['nif_field_placeholder'] ); ?>" class="regular-text" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="nif_requirement"><?php esc_html_e( 'Obligatoriedad del NIF / CIF', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></label></th>
						<td>
							<select id="nif_requirement" name="nif_requirement">
								<option value="required_for_re" <?php selected( $settings['nif_requirement'], 'required_for_re' ); ?>><?php esc_html_e( 'Obligatorio solo cuando aplica Recargo de Equivalencia (Opcional para particulares)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></option>
								<option value="always" <?php selected( $settings['nif_requirement'], 'always' ); ?>><?php esc_html_e( 'Obligatorio siempre para todos los compradores', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></option>
								<option value="optional" <?php selected( $settings['nif_requirement'], 'optional' ); ?>><?php esc_html_e( 'Opcional siempre', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Validación Oficial AEAT (Módulo 23 y CIF)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="validate_spanish_nif" value="yes" <?php checked( $settings['validate_spanish_nif'], 'yes' ); ?> />
								<?php esc_html_e( 'Verificar algorítmicamente la letra o dígito de control de DNI, NIE y CIF cuando el país de facturación es España (ES)', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Limpieza al Desinstalar', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="delete_data_on_uninstall" value="yes" <?php checked( $settings['delete_data_on_uninstall'], 'yes' ); ?> />
								<?php esc_html_e( 'Eliminar ajustes del plugin y el rol minorista si se desinstala el plugin', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="rfes_save_free_settings" class="button button-primary button-large">
						<?php esc_html_e( 'Guardar Ajustes Fiscales', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Render Tab 2: Informational card about the Pro Add-on (shown only when Pro is not active).
	 */
	private function render_pro_info_tab() {
		$pro_url = apply_filters( 'rfes_pro_upgrade_url', RFES_PRO_UPGRADE_URL );
		?>
		<div class="rfes-card rfes-pro-card">
			<h2><?php esc_html_e( 'Automatiza el Checkout de Bloques, Multitasa (21% / 10% / 4% + Envío) y Retención de IRPF con el Add-on Pro', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></h2>
			<p>
				<?php esc_html_e( '¿Tus clientes minoristas o autónomos compran por primera vez sin tener el rol asignado de antemano, o usas el nuevo Checkout de Bloques de WooCommerce?', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
			</p>
			<ul class="rfes-pro-list">
				<li>&#10003; <strong><?php esc_html_e( 'Selector Fiscal en Vivo en Checkout Blocks (React) y Clásico:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong> <?php esc_html_e( 'El comprador elige en el propio checkout si es Particular, Minorista con Recargo de Equivalencia o Profesional/Empresa con IRPF y el carrito se recalcula al instante sin recargar.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></li>
				<li>&#10003; <strong><?php esc_html_e( 'Recargo de Equivalencia Multitasa + Gastos de Envío:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Desglosa automáticamente carritos mixtos con productos al 21% (+5,2%), 10% (+1,4%), 4% (+0,5%) y aplica el recargo correspondiente al envío.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></li>
				<li>&#10003; <strong><?php esc_html_e( 'Retención de IRPF para Autónomos (-15% y -7%):', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Descuenta automáticamente el IRPF sobre la base imponible neta solo cuando el comprador es Empresa o Autónomo en España.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></li>
				<li>&#10003; <strong><?php esc_html_e( 'Integración Nativa con WooCommerce PDF Invoices & Packing Slips:', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Imprime el NIF/CIF, el régimen fiscal y las líneas desglosadas de R.E. e IRPF directamente en tus facturas PDF.', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?></li>
			</ul>
			<p style="margin-top:20px;">
				<a href="<?php echo esc_url( $pro_url ); ?>" class="button button-primary button-hero" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Conseguir Add-on Pro (Descarga Instantánea) →', 'fiskalyn-recargo-equivalencia-for-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}
}

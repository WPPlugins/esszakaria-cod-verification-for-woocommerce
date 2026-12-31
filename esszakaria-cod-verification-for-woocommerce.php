<?php
/**
 * Plugin Name: Esszakaria COD Verification and Cart Recovery for WooCommerce
 * Description: Confirm Cash on Delivery orders via WhatsApp click-to-chat links, recover abandoned carts, and flag suspicious repeat orders. Arabic, French and English templates included.
 * Version: 1.0.1
 * Author: AI Content System
 * Author URI: https://aicontentsystemhq.gumroad.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: esszakaria-cod-verification-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 9.5
 *
 * @package COD_WhatsApp_Confirm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CODWC_VERSION', '1.0.1' );
define( 'CODWC_PLUGIN_FILE', __FILE__ );
define( 'CODWC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CODWC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CODWC_OPTION', 'codwc_settings' );

/**
 * Main plugin class.
 */
final class CODWC_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var CODWC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return CODWC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: register hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );

		// Order lifecycle.
		add_action( 'woocommerce_checkout_order_created', array( $this, 'on_order_created' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_order_completed' ), 20 );

		// Public confirm / cancel endpoint.
		add_action( 'template_redirect', array( $this, 'handle_confirm_cancel' ) );

		// Abandoned cart capture.
		add_action( 'wp_enqueue_scripts', array( $this, 'checkout_assets' ) );
		add_action( 'wp_ajax_codwc_capture_cart', array( $this, 'ajax_capture_cart' ) );
		add_action( 'wp_ajax_nopriv_codwc_capture_cart', array( $this, 'ajax_capture_cart' ) );

		// Admin order list column (legacy posts table + HPOS).
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'order_columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'order_column_content_legacy' ), 10, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'order_columns' ) );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'order_column_content_hpos' ), 10, 2 );

		// Declare HPOS compatibility.
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
	}

	/**
	 * Activation: create abandoned carts table and default options.
	 */
	public static function activate() {
		global $wpdb;
		$table   = $wpdb->prefix . 'codwc_abandoned_carts';
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_hash VARCHAR(64) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(32) NOT NULL DEFAULT '',
			cart_total DECIMAL(18,2) NOT NULL DEFAULT 0,
			items_count INT(11) NOT NULL DEFAULT 0,
			recovered TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY session_hash (session_hash),
			KEY email (email),
			KEY phone (phone)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		if ( false === get_option( CODWC_OPTION ) ) {
			add_option( CODWC_OPTION, self::default_settings() );
		}
	}

	/**
	 * Deactivation: nothing destructive; data is removed only on uninstall.
	 */
	public static function deactivate() {
		// Intentionally empty.
	}


	/**
	 * Declare WooCommerce HPOS compatibility.
	 */
	public function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CODWC_PLUGIN_FILE, true );
		}
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'enabled'            => 1,
			'store_number'       => '',
			'country_code'       => '212',
			'language'           => 'ar',
			'enable_confirm'     => 1,
			'enable_abandoned'   => 1,
			'enable_shipped'     => 1,
			'enable_suspicious'  => 1,
			'suspicious_limit'   => 3,
			'token_expiry_hours' => 48,
			'template_confirm'   => '',
			'template_abandoned' => '',
			'template_shipped'   => '',
		);
	}

	/**
	 * Get settings merged with defaults.
	 *
	 * @return array
	 */
	public function settings() {
		$saved = get_option( CODWC_OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::default_settings(), $saved );
	}

	/**
	 * Default message templates per language.
	 *
	 * @param string $type confirm|abandoned|shipped.
	 * @param string $lang ar|fr|en.
	 * @return string
	 */
	public function default_template( $type, $lang ) {
		$templates = array(
			'ar' => array(
				'confirm'   => "مرحباً {name} 👋\nشكراً لطلبك رقم #{order_id} بمبلغ {total} (الدفع عند الاستلام).\nللتأكيد اضغط هنا: {confirm_url}\nللإلغاء اضغط هنا: {cancel_url}",
				'abandoned' => "مرحباً {name} 👋\nلاحظنا أنك لم تكمل طلبك بمبلغ {total}. هل تحتاج مساعدة؟ أكمل طلبك من هنا: {cart_url}",
				'shipped'   => "مرحباً {name} 👋\nطلبك رقم #{order_id} تم شحنه وهو في الطريق إليك. المبلغ عند الاستلام: {total}. شكراً لثقتك!",
			),
			'fr' => array(
				'confirm'   => "Bonjour {name} 👋\nMerci pour votre commande n°{order_id} d'un montant de {total} (paiement à la livraison).\nPour confirmer : {confirm_url}\nPour annuler : {cancel_url}",
				'abandoned' => "Bonjour {name} 👋\nVous n'avez pas terminé votre commande de {total}. Besoin d'aide ? Finalisez ici : {cart_url}",
				'shipped'   => "Bonjour {name} 👋\nVotre commande n°{order_id} a été expédiée. Montant à payer à la livraison : {total}. Merci !",
			),
			'en' => array(
				'confirm'   => "Hello {name} 👋\nThank you for order #{order_id} totaling {total} (Cash on Delivery).\nConfirm here: {confirm_url}\nCancel here: {cancel_url}",
				'abandoned' => "Hello {name} 👋\nYou left items worth {total} in your cart. Need help? Complete your order here: {cart_url}",
				'shipped'   => "Hello {name} 👋\nYour order #{order_id} has shipped. Amount due on delivery: {total}. Thank you!",
			),
		);
		$lang = isset( $templates[ $lang ] ) ? $lang : 'en';
		return isset( $templates[ $lang ][ $type ] ) ? $templates[ $lang ][ $type ] : '';
	}

	/**
	 * Resolve template: custom setting or language default.
	 *
	 * @param string $type Template type.
	 * @return string
	 */
	public function template( $type ) {
		$settings = $this->settings();
		$key      = 'template_' . $type;
		if ( ! empty( $settings[ $key ] ) ) {
			return $settings[ $key ];
		}
		return $this->default_template( $type, $settings['language'] );
	}

	/**
	 * Replace placeholders in a template.
	 *
	 * @param string $template Template text.
	 * @param array  $values   Placeholder values.
	 * @return string
	 */
	public function fill_template( $template, $values ) {
		foreach ( $values as $key => $value ) {
			$template = str_replace( '{' . $key . '}', (string) $value, $template );
		}
		return $template;
	}

	/**
	 * Normalize a phone number to international digits for wa.me.
	 *
	 * @param string $phone Raw phone.
	 * @return string Digits only, may be empty.
	 */
	public function normalize_phone( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		$settings = $this->settings();
		$cc       = preg_replace( '/\D+/', '', (string) $settings['country_code'] );
		if ( '' !== $cc && 0 === strpos( $digits, '0' ) ) {
			$digits = $cc . substr( $digits, 1 );
		}
		return $digits;
	}

	/**
	 * Build a wa.me click-to-chat URL.
	 *
	 * @param string $phone   Recipient phone.
	 * @param string $message Prefilled message.
	 * @return string
	 */
	public function wa_link( $phone, $message ) {
		$digits = $this->normalize_phone( $phone );
		if ( '' === $digits ) {
			return '';
		}
		return 'https://wa.me/' . $digits . '?text=' . rawurlencode( $message );
	}

	/* ---------------------------------------------------------------------
	 * Admin settings
	 * ------------------------------------------------------------------- */

	/**
	 * Register admin menu page.
	 */
	public function admin_menu() {
		$capability = 'manage_woocommerce';
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page(
				'woocommerce',
				__( 'Esszakaria COD Verification', 'esszakaria-cod-verification-for-woocommerce' ),
				__( 'Esszakaria COD', 'esszakaria-cod-verification-for-woocommerce' ),
				$capability,
				'esszakaria-cod-verification-for-woocommerce',
				array( $this, 'settings_page' )
			);
		} else {
			add_options_page(
				__( 'Esszakaria COD Verification', 'esszakaria-cod-verification-for-woocommerce' ),
				__( 'Esszakaria COD', 'esszakaria-cod-verification-for-woocommerce' ),
				'manage_options',
				'esszakaria-cod-verification-for-woocommerce',
				array( $this, 'settings_page' )
			);
		}
	}

	/**
	 * Register settings with sanitization.
	 */
	public function register_settings() {
		register_setting(
			'codwc_settings_group',
			CODWC_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::default_settings(),
			)
		);
	}

	/**
	 * Sanitize settings input.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$defaults = self::default_settings();
		$input    = is_array( $input ) ? $input : array();
		$output   = $defaults;

		foreach ( array( 'enabled', 'enable_confirm', 'enable_abandoned', 'enable_shipped', 'enable_suspicious' ) as $key ) {
			$output[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}
		$output['store_number']       = isset( $input['store_number'] ) ? sanitize_text_field( wp_unslash( $input['store_number'] ) ) : '';
		$output['country_code']       = isset( $input['country_code'] ) ? preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $input['country_code'] ) ) ) : '212';
		$lang                         = isset( $input['language'] ) ? sanitize_key( wp_unslash( $input['language'] ) ) : 'ar';
		$output['language']           = in_array( $lang, array( 'ar', 'fr', 'en' ), true ) ? $lang : 'ar';
		$output['suspicious_limit']   = isset( $input['suspicious_limit'] ) ? max( 2, min( 20, absint( $input['suspicious_limit'] ) ) ) : 3;
		$output['token_expiry_hours'] = isset( $input['token_expiry_hours'] ) ? max( 1, min( 720, absint( $input['token_expiry_hours'] ) ) ) : 48;
		foreach ( array( 'template_confirm', 'template_abandoned', 'template_shipped' ) as $key ) {
			$output[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( wp_unslash( $input[ $key ] ) ) : '';
		}
		return $output;
	}

	/**
	 * Enqueue admin CSS on our page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'esszakaria-cod-verification-for-woocommerce' ) ) {
			return;
		}
		wp_enqueue_style( 'codwc-admin', CODWC_PLUGIN_URL . 'assets/admin.css', array(), CODWC_VERSION );
	}

	/**
	 * Render settings page + abandoned carts list.
	 */
	public function settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'esszakaria-cod-verification-for-woocommerce' ) );
		}
		$s = $this->settings();
		?>
		<div class="wrap codwc-wrap">
			<h1><?php esc_html_e( 'Esszakaria COD Verification and Cart Recovery for WooCommerce', 'esszakaria-cod-verification-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'When a Cash on Delivery order is placed, the plugin adds an order note with a WhatsApp click-to-chat link containing secure confirm/cancel links for the customer. No messages are sent automatically and no external API is used.', 'esszakaria-cod-verification-for-woocommerce' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'codwc_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable plugin', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( CODWC_OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?> /> <?php esc_html_e( 'Enabled', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="codwc-store-number"><?php esc_html_e( 'Store WhatsApp number', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></th>
						<td><input id="codwc-store-number" type="text" class="regular-text" name="<?php echo esc_attr( CODWC_OPTION ); ?>[store_number]" value="<?php echo esc_attr( $s['store_number'] ); ?>" placeholder="+212600000000" />
						<p class="description"><?php esc_html_e( 'Your store number in international format. Shown to customers on the confirmation page.', 'esszakaria-cod-verification-for-woocommerce' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="codwc-country-code"><?php esc_html_e( 'Default country code', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></th>
						<td><input id="codwc-country-code" type="text" class="small-text" name="<?php echo esc_attr( CODWC_OPTION ); ?>[country_code]" value="<?php echo esc_attr( $s['country_code'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Used when a customer phone starts with 0 (for example 212 for Morocco).', 'esszakaria-cod-verification-for-woocommerce' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="codwc-language"><?php esc_html_e( 'Template language', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></th>
						<td>
							<select id="codwc-language" name="<?php echo esc_attr( CODWC_OPTION ); ?>[language]">
								<option value="ar" <?php selected( $s['language'], 'ar' ); ?>><?php esc_html_e( 'Arabic', 'esszakaria-cod-verification-for-woocommerce' ); ?></option>
								<option value="fr" <?php selected( $s['language'], 'fr' ); ?>><?php esc_html_e( 'French', 'esszakaria-cod-verification-for-woocommerce' ); ?></option>
								<option value="en" <?php selected( $s['language'], 'en' ); ?>><?php esc_html_e( 'English', 'esszakaria-cod-verification-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Features', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( CODWC_OPTION ); ?>[enable_confirm]" value="1" <?php checked( $s['enable_confirm'], 1 ); ?> /> <?php esc_html_e( 'Order confirmation links for COD orders', 'esszakaria-cod-verification-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( CODWC_OPTION ); ?>[enable_abandoned]" value="1" <?php checked( $s['enable_abandoned'], 1 ); ?> /> <?php esc_html_e( 'Abandoned cart capture at checkout', 'esszakaria-cod-verification-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( CODWC_OPTION ); ?>[enable_shipped]" value="1" <?php checked( $s['enable_shipped'], 1 ); ?> /> <?php esc_html_e( 'Shipped message link on completed orders', 'esszakaria-cod-verification-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( CODWC_OPTION ); ?>[enable_suspicious]" value="1" <?php checked( $s['enable_suspicious'], 1 ); ?> /> <?php esc_html_e( 'Flag suspicious repeat orders (same phone)', 'esszakaria-cod-verification-for-woocommerce' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codwc-suspicious-limit"><?php esc_html_e( 'Suspicious order limit (24h)', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></th>
						<td><input id="codwc-suspicious-limit" type="number" min="2" max="20" class="small-text" name="<?php echo esc_attr( CODWC_OPTION ); ?>[suspicious_limit]" value="<?php echo esc_attr( $s['suspicious_limit'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="codwc-token-expiry"><?php esc_html_e( 'Confirm link expiry (hours)', 'esszakaria-cod-verification-for-woocommerce' ); ?></label></th>
						<td><input id="codwc-token-expiry" type="number" min="1" max="720" class="small-text" name="<?php echo esc_attr( CODWC_OPTION ); ?>[token_expiry_hours]" value="<?php echo esc_attr( $s['token_expiry_hours'] ); ?>" /></td>
					</tr>
					<?php
					$fields = array(
						'template_confirm'   => __( 'Order confirmation template', 'esszakaria-cod-verification-for-woocommerce' ),
						'template_abandoned' => __( 'Abandoned cart template', 'esszakaria-cod-verification-for-woocommerce' ),
						'template_shipped'   => __( 'Shipped template', 'esszakaria-cod-verification-for-woocommerce' ),
					);
					foreach ( $fields as $key => $label ) :
						$type = str_replace( 'template_', '', $key );
						?>
					<tr>
						<th scope="row"><label for="codwc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<textarea id="codwc-<?php echo esc_attr( $key ); ?>" class="large-text" rows="4" name="<?php echo esc_attr( CODWC_OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" placeholder="<?php echo esc_attr( $this->default_template( $type, $s['language'] ) ); ?>"><?php echo esc_textarea( $s[ $key ] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Leave empty to use the built-in template for the selected language. Placeholders: {name} {order_id} {total} {confirm_url} {cancel_url} {cart_url}', 'esszakaria-cod-verification-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php $this->abandoned_carts_table(); ?>
		</div>
		<?php
	}

	/**
	 * Render recent abandoned carts with WhatsApp recovery links.
	 */
	private function abandoned_carts_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'codwc_abandoned_carts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin list of plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE recovered = %d ORDER BY updated_at DESC LIMIT %d", 0, 50 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
		?>
		<h2><?php esc_html_e( 'Abandoned carts', 'esszakaria-cod-verification-for-woocommerce' ); ?></h2>
		<?php if ( empty( $rows ) ) : ?>
			<p><?php esc_html_e( 'No abandoned carts captured yet.', 'esszakaria-cod-verification-for-woocommerce' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Date', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Email', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Phone', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Total', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Items', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Recover', 'esszakaria-cod-verification-for-woocommerce' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$message = $this->fill_template(
					$this->template( 'abandoned' ),
					array(
						'name'     => '',
						'order_id' => '',
						'total'    => number_format_i18n( (float) $row->cart_total, 2 ),
						'cart_url' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
					)
				);
				$link = $this->wa_link( $row->phone, $message );
				?>
				<tr>
					<td><?php echo esc_html( $row->updated_at ); ?></td>
					<td><?php echo esc_html( $row->email ); ?></td>
					<td><?php echo esc_html( $row->phone ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (float) $row->cart_total, 2 ) ); ?></td>
					<td><?php echo esc_html( $row->items_count ); ?></td>
					<td>
						<?php if ( $link ) : ?>
							<a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $link ); ?>"><?php esc_html_e( 'WhatsApp', 'esszakaria-cod-verification-for-woocommerce' ); ?></a>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Order handling
	 * ------------------------------------------------------------------- */

	/**
	 * On new checkout order: COD confirmation setup + suspicious check + cart cleanup.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function on_order_created( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$settings = $this->settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$this->mark_cart_recovered( $order );

		if ( ! empty( $settings['enable_suspicious'] ) ) {
			$this->check_suspicious( $order, $settings );
		}

		if ( empty( $settings['enable_confirm'] ) || 'cod' !== $order->get_payment_method() ) {
			return;
		}

		$token  = wp_generate_password( 32, false, false );
		$expiry = time() + ( absint( $settings['token_expiry_hours'] ) * HOUR_IN_SECONDS );
		$order->update_meta_data( '_codwc_token_hash', hash( 'sha256', $token ) );
		$order->update_meta_data( '_codwc_token_expiry', $expiry );
		$order->update_meta_data( '_codwc_confirm_status', 'pending' );
		$order->save();

		$confirm_url = add_query_arg(
			array(
				'codwc_action' => 'confirm',
				'order_id'     => $order->get_id(),
				'token'        => $token,
			),
			home_url( '/' )
		);
		$cancel_url  = add_query_arg(
			array(
				'codwc_action' => 'cancel',
				'order_id'     => $order->get_id(),
				'token'        => $token,
			),
			home_url( '/' )
		);

		$message = $this->fill_template(
			$this->template( 'confirm' ),
			array(
				'name'        => $order->get_billing_first_name(),
				'order_id'    => $order->get_order_number(),
				'total'       => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
				'confirm_url' => $confirm_url,
				'cancel_url'  => $cancel_url,
				'cart_url'    => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
			)
		);

		$link = $this->wa_link( $order->get_billing_phone(), $message );
		if ( $link ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: WhatsApp click-to-chat URL. */
					__( 'Esszakaria COD: send confirmation message to customer: %s', 'esszakaria-cod-verification-for-woocommerce' ),
					$link
				)
			);
		} else {
			$order->add_order_note( __( 'Esszakaria COD: customer phone missing or invalid, confirmation link not generated for WhatsApp.', 'esszakaria-cod-verification-for-woocommerce' ) );
		}
	}

	/**
	 * On completed order: add shipped WhatsApp link note.
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_order_completed( $order_id ) {
		$settings = $this->settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['enable_shipped'] ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$message = $this->fill_template(
			$this->template( 'shipped' ),
			array(
				'name'        => $order->get_billing_first_name(),
				'order_id'    => $order->get_order_number(),
				'total'       => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
				'confirm_url' => '',
				'cancel_url'  => '',
				'cart_url'    => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
			)
		);
		$link = $this->wa_link( $order->get_billing_phone(), $message );
		if ( $link ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: WhatsApp click-to-chat URL. */
					__( 'Esszakaria COD: send shipped message to customer: %s', 'esszakaria-cod-verification-for-woocommerce' ),
					$link
				)
			);
		}
	}

	/**
	 * Flag suspicious repeat orders from same phone in 24 hours.
	 *
	 * @param WC_Order $order    Order object.
	 * @param array    $settings Plugin settings.
	 */
	private function check_suspicious( $order, $settings ) {
		$phone = $order->get_billing_phone();
		if ( '' === trim( (string) $phone ) || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'limit'        => 50,
				'date_created' => '>' . ( time() - DAY_IN_SECONDS ),
				'meta_key'     => '_billing_phone', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded 24h lookup.
				'meta_value'   => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'return'       => 'ids',
			)
		);
		$count = is_array( $orders ) ? count( $orders ) : 0;
		if ( $count >= absint( $settings['suspicious_limit'] ) ) {
			$order->update_meta_data( '_codwc_suspicious', 'yes' );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: %d: number of orders from same phone in 24 hours. */
					__( 'Esszakaria COD: suspicious order — %d orders from the same phone number in the last 24 hours. Verify before shipping.', 'esszakaria-cod-verification-for-woocommerce' ),
					$count
				)
			);
		}
	}

	/**
	 * Public confirm/cancel endpoint.
	 */
	public function handle_confirm_cancel() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public token link; token is the credential, verified below with hash_equals + expiry.
		if ( ! isset( $_GET['codwc_action'], $_GET['order_id'], $_GET['token'] ) ) {
			return;
		}
		$action   = sanitize_key( wp_unslash( $_GET['codwc_action'] ) );
		$order_id = absint( wp_unslash( $_GET['order_id'] ) );
		$token    = sanitize_text_field( wp_unslash( $_GET['token'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $action, array( 'confirm', 'cancel' ), true ) || ! $order_id || '' === $token || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			$this->result_page( __( 'Order not found.', 'esszakaria-cod-verification-for-woocommerce' ), 404 );
		}

		$stored_hash = (string) $order->get_meta( '_codwc_token_hash' );
		$expiry      = (int) $order->get_meta( '_codwc_token_expiry' );
		if ( '' === $stored_hash || ! hash_equals( $stored_hash, hash( 'sha256', $token ) ) ) {
			$this->result_page( __( 'This link is invalid.', 'esszakaria-cod-verification-for-woocommerce' ), 403 );
		}
		if ( $expiry && time() > $expiry ) {
			$this->result_page( __( 'This link has expired. Please contact the store.', 'esszakaria-cod-verification-for-woocommerce' ), 410 );
		}

		$current = (string) $order->get_meta( '_codwc_confirm_status' );
		if ( 'confirmed' === $current || 'cancelled' === $current ) {
			$this->result_page( __( 'This order has already been processed. Thank you!', 'esszakaria-cod-verification-for-woocommerce' ), 200 );
		}

		if ( 'confirm' === $action ) {
			$order->update_meta_data( '_codwc_confirm_status', 'confirmed' );
			$order->save();
			$order->add_order_note( __( 'Esszakaria COD: customer confirmed the order via WhatsApp link.', 'esszakaria-cod-verification-for-woocommerce' ) );
			if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
				$order->update_status( 'processing', __( 'COD order confirmed by customer via WhatsApp.', 'esszakaria-cod-verification-for-woocommerce' ) );
			}
			$this->result_page( __( 'Thank you! Your order is confirmed. We will contact you for delivery.', 'esszakaria-cod-verification-for-woocommerce' ), 200 );
		}

		$order->update_meta_data( '_codwc_confirm_status', 'cancelled' );
		$order->save();
		$order->add_order_note( __( 'Esszakaria COD: customer cancelled the order via WhatsApp link.', 'esszakaria-cod-verification-for-woocommerce' ) );
		if ( ! $order->has_status( array( 'completed', 'cancelled', 'refunded' ) ) ) {
			$order->update_status( 'cancelled', __( 'COD order cancelled by customer via WhatsApp.', 'esszakaria-cod-verification-for-woocommerce' ) );
		}
		$this->result_page( __( 'Your order has been cancelled. Thank you for letting us know.', 'esszakaria-cod-verification-for-woocommerce' ), 200 );
	}

	/**
	 * Simple result page for confirm/cancel.
	 *
	 * @param string $message Message to show.
	 * @param int    $status  HTTP status.
	 */
	private function result_page( $message, $status ) {
		$settings = $this->settings();
		$extra    = '';
		if ( ! empty( $settings['store_number'] ) ) {
			$link = $this->wa_link( $settings['store_number'], __( 'Hello, I need help with my order.', 'esszakaria-cod-verification-for-woocommerce' ) );
			if ( $link ) {
				$extra = '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Contact the store on WhatsApp', 'esszakaria-cod-verification-for-woocommerce' ) . '</a></p>';
			}
		}
		wp_die(
			'<p>' . esc_html( $message ) . '</p>' . $extra . '<p><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to store', 'esszakaria-cod-verification-for-woocommerce' ) . '</a></p>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra built with esc_url/esc_html above.
			esc_html__( 'Order confirmation', 'esszakaria-cod-verification-for-woocommerce' ),
			array( 'response' => absint( $status ) )
		);
	}

	/* ---------------------------------------------------------------------
	 * Abandoned cart
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue checkout capture script.
	 */
	public function checkout_assets() {
		$settings = $this->settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['enable_abandoned'] ) ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		wp_enqueue_script( 'codwc-checkout', CODWC_PLUGIN_URL . 'assets/checkout.js', array(), CODWC_VERSION, true );
		wp_localize_script(
			'codwc-checkout',
			'codwcData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'codwc_capture_cart' ),
			)
		);
	}

	/**
	 * AJAX: capture checkout email/phone + cart snapshot.
	 */
	public function ajax_capture_cart() {
		check_ajax_referer( 'codwc_capture_cart', 'nonce' );
		$settings = $this->settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['enable_abandoned'] ) ) {
			wp_send_json_error( array( 'message' => 'disabled' ), 403 );
		}

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$phone = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		if ( '' === $email && '' === $phone ) {
			wp_send_json_error( array( 'message' => 'missing_contact' ), 400 );
		}
		if ( '' !== $email && ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => 'invalid_email' ), 400 );
		}

		$total = 0.0;
		$count = 0;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			$total = (float) WC()->cart->get_total( 'edit' );
			$count = (int) WC()->cart->get_cart_contents_count();
		}
		if ( $count < 1 ) {
			wp_send_json_error( array( 'message' => 'empty_cart' ), 400 );
		}

		$session_hash = '';
		if ( function_exists( 'WC' ) && WC()->session ) {
			$session_hash = hash( 'sha256', (string) WC()->session->get_customer_id() );
		}
		if ( '' === $session_hash ) {
			$session_hash = hash( 'sha256', $email . '|' . $phone );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'codwc_abandoned_carts';
		$now   = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE session_hash = %s AND recovered = %d LIMIT 1", $session_hash, 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
		$data     = array(
			'session_hash' => $session_hash,
			'email'        => $email,
			'phone'        => $phone,
			'cart_total'   => $total,
			'items_count'  => $count,
			'updated_at'   => $now,
		);
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $data, array( 'id' => absint( $existing ) ) );
		} else {
			$data['created_at'] = $now;
			$data['recovered']  = 0;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $table, $data );
		}
		wp_send_json_success( array( 'saved' => true ) );
	}

	/**
	 * Mark abandoned carts matching the order as recovered.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function mark_cart_recovered( $order ) {
		global $wpdb;
		$table = $wpdb->prefix . 'codwc_abandoned_carts';
		$email = $order->get_billing_email();
		$phone = $order->get_billing_phone();
		if ( '' === $email && '' === $phone ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET recovered = %d WHERE recovered = %d AND (email = %s OR phone = %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
				1,
				0,
				$email,
				$phone
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Admin order column
	 * ------------------------------------------------------------------- */

	/**
	 * Add confirmation column to orders list.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function order_columns( $columns ) {
		$columns['codwc_status'] = __( 'Esszakaria COD', 'esszakaria-cod-verification-for-woocommerce' );
		return $columns;
	}

	/**
	 * Legacy column content.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 */
	public function order_column_content_legacy( $column, $post_id ) {
		if ( 'codwc_status' !== $column ) {
			return;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $post_id ) : null;
		$this->render_status_badge( $order );
	}

	/**
	 * HPOS column content.
	 *
	 * @param string   $column Column key.
	 * @param WC_Order $order  Order object.
	 */
	public function order_column_content_hpos( $column, $order ) {
		if ( 'codwc_status' !== $column ) {
			return;
		}
		$this->render_status_badge( $order );
	}

	/**
	 * Render confirmation status badge.
	 *
	 * @param WC_Order|null $order Order object.
	 */
	private function render_status_badge( $order ) {
		if ( ! $order ) {
			echo '—';
			return;
		}
		$status = (string) $order->get_meta( '_codwc_confirm_status' );
		if ( '' === $status ) {
			echo '—';
			return;
		}
		$labels = array(
			'pending'   => __( 'Pending', 'esszakaria-cod-verification-for-woocommerce' ),
			'confirmed' => __( 'Confirmed', 'esszakaria-cod-verification-for-woocommerce' ),
			'cancelled' => __( 'Cancelled', 'esszakaria-cod-verification-for-woocommerce' ),
		);
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
		echo '<span class="codwc-badge codwc-' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
		if ( 'yes' === (string) $order->get_meta( '_codwc_suspicious' ) ) {
			echo ' <span class="codwc-badge codwc-suspicious">' . esc_html__( 'Suspicious', 'esszakaria-cod-verification-for-woocommerce' ) . '</span>';
		}
	}
}

register_activation_hook( CODWC_PLUGIN_FILE, array( 'CODWC_Plugin', 'activate' ) );
register_deactivation_hook( CODWC_PLUGIN_FILE, array( 'CODWC_Plugin', 'deactivate' ) );

CODWC_Plugin::instance();

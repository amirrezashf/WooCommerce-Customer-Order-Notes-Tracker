<?php
/**
 * Plugin Name: WooCommerce Customer Order Notes Tracker
 * Plugin URI: https://github.com/amirrezashf/WooCommerce-Customer-Order-Notes-Tracker
 * Description: Adds a customer-note count column to My Account orders and tracks unread customer notes per order.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Amirreza Shayesteh Far
 * Author URI: https://amirrezaa.ir/
 * License: GPL-3.0
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: woocommerce-customer-order-notes-tracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WC_Customer_Order_Notes_Tracker {
	const VERSION = '1.0.0';
	const HANDLE = 'wc-customer-order-notes-tracker';
	const AJAX_ACTION = 'wc_cont_mark_seen';
	const NONCE_ACTION = 'wc_cont_seen_notes';
	const META_PREFIX = '_wc_cont_seen_customer_notes_';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
	}

	public function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}

	public function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'dependency_notice' ) );
			return;
		}

		add_filter(
			'woocommerce_my_account_my_orders_columns',
			array( $this, 'add_notes_column' )
		);

		add_action(
			'woocommerce_my_account_my_orders_column_order-notes-count',
			array( $this, 'render_notes_column' )
		);

		add_action(
			'wp_ajax_' . self::AJAX_ACTION,
			array( $this, 'ajax_mark_seen' )
		);

		add_action(
			'template_redirect',
			array( $this, 'mark_seen_server_side' ),
			20
		);

		add_action(
			'wp_enqueue_scripts',
			array( $this, 'enqueue_assets' )
		);
	}

	public function dependency_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__(
			'WooCommerce Customer Order Notes Tracker requires WooCommerce to be installed and active.',
			'woocommerce-customer-order-notes-tracker'
		);
		echo '</p></div>';
	}

	public function add_notes_column( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'order-status' === $key ) {
				$new_columns['order-notes-count'] = apply_filters(
					'wc_cont_notes_column_label',
					__( 'یادداشت‌ها', 'woocommerce-customer-order-notes-tracker' )
				);
			}
		}

		if ( ! isset( $new_columns['order-notes-count'] ) ) {
			$new_columns['order-notes-count'] = apply_filters(
				'wc_cont_notes_column_label',
				__( 'یادداشت‌ها', 'woocommerce-customer-order-notes-tracker' )
			);
		}

		return $new_columns;
	}

	public function render_notes_column( $order ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( $user_id <= 0 || (int) $order->get_user_id() !== $user_id ) {
			return;
		}

		$order_id = $order->get_id();
		$total = $this->customer_notes_count( $order_id );
		$seen = max(
			0,
			(int) get_user_meta(
				$user_id,
				$this->seen_meta_key( $order_id ),
				true
			)
		);
		$unread = max( 0, $total - $seen );
		?>
		<div class="wc-cont-notes-count">
			<strong class="wc-cont-notes-total">
				<?php echo esc_html( $this->persian_digits( $total ) ); ?>
			</strong>

			<?php if ( $unread > 0 ) : ?>
				<div class="wc-cont-notes-unread">
					<?php
					echo esc_html(
						sprintf(
							__( '%s یادداشت جدید دارید!', 'woocommerce-customer-order-notes-tracker' ),
							$this->persian_digits( $unread )
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public function ajax_mark_seen() {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}

		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$order_id = isset( $_POST['order_id'] )
			? absint( wp_unslash( $_POST['order_id'] ) )
			: 0;

		if ( $order_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'invalid_order_id' ), 400 );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => 'order_not_found' ), 404 );
		}

		$user_id = get_current_user_id();

		if ( (int) $order->get_user_id() !== $user_id ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$total = $this->mark_seen( $order_id, $user_id );

		wp_send_json_success( array( 'seen' => $total ) );
	}

	public function mark_seen_server_side() {
		if ( ! is_user_logged_in() || ! $this->is_view_order_page() ) {
			return;
		}

		$order_id = $this->view_order_id();

		if ( $order_id <= 0 ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if (
			! $order instanceof WC_Order
			|| (int) $order->get_user_id() !== get_current_user_id()
		) {
			return;
		}

		$this->mark_seen( $order_id, get_current_user_id() );
	}

	public function enqueue_assets() {
		if (
			! is_user_logged_in()
			|| ! function_exists( 'is_account_page' )
			|| ! is_account_page()
		) {
			return;
		}

		wp_register_style( self::HANDLE, false, array(), self::VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, $this->css() );

		if ( ! $this->is_view_order_page() ) {
			return;
		}

		$order_id = $this->view_order_id();
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if (
			! $order instanceof WC_Order
			|| (int) $order->get_user_id() !== get_current_user_id()
		) {
			return;
		}

		wp_register_script( self::HANDLE, false, array(), self::VERSION, true );
		wp_enqueue_script( self::HANDLE );

		$settings = array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'action'  => self::AJAX_ACTION,
			'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
			'orderId' => $order_id,
			'delay'   => (int) apply_filters( 'wc_cont_ajax_delay', 150 ),
		);

		wp_add_inline_script(
			self::HANDLE,
			$this->javascript( $settings )
		);
	}

	private function customer_notes_count( $order_id ) {
		$notes = wc_get_order_notes(
			array(
				'order_id' => absint( $order_id ),
				'type'     => 'customer',
				'orderby'  => 'date_created',
				'order'    => 'ASC',
			)
		);

		return is_array( $notes ) ? count( $notes ) : 0;
	}

	private function mark_seen( $order_id, $user_id ) {
		$total = $this->customer_notes_count( $order_id );

		update_user_meta(
			$user_id,
			$this->seen_meta_key( $order_id ),
			$total
		);

		do_action(
			'wc_cont_order_notes_marked_seen',
			$order_id,
			$user_id,
			$total
		);

		return $total;
	}

	private function seen_meta_key( $order_id ) {
		return self::META_PREFIX . absint( $order_id );
	}

	private function is_view_order_page() {
		return function_exists( 'is_wc_endpoint_url' )
			&& function_exists( 'is_account_page' )
			&& is_account_page()
			&& is_wc_endpoint_url( 'view-order' );
	}

	private function view_order_id() {
		return $this->is_view_order_page()
			? absint( get_query_var( 'view-order' ) )
			: 0;
	}

	private function persian_digits( $value ) {
		return str_replace(
			array( '0','1','2','3','4','5','6','7','8','9' ),
			array( '۰','۱','۲','۳','۴','۵','۶','۷','۸','۹' ),
			(string) $value
		);
	}

	private function javascript( $settings ) {
		return sprintf(
			'(function(){
				"use strict";
				if(window.__wcContSeenRequestSent){return;}
				window.__wcContSeenRequestSent=true;

				var settings=%s;
				var data=new FormData();
				data.append("action",settings.action);
				data.append("nonce",settings.nonce);
				data.append("order_id",String(settings.orderId));

				window.setTimeout(function(){
					fetch(settings.ajaxUrl,{
						method:"POST",
						credentials:"same-origin",
						body:data
					}).catch(function(){});
				},Math.max(0,Number(settings.delay)||0));
			}());',
			wp_json_encode( $settings )
		);
	}

	private function css() {
		return '
.wc-cont-notes-count{
	line-height:1.6;
	text-align:center;
}
.wc-cont-notes-total{
	display:inline-block;
	font-size:15px;
}
.wc-cont-notes-unread{
	color:#16a34a;
	font-size:12px;
	font-weight:600;
	margin-top:8px;
}
@media(max-width:768px){
	.woocommerce-orders-table__cell-order-notes-count,
	.wc-cont-notes-count{
		text-align:right!important;
	}
	.wc-cont-notes-unread{
		margin-top:4px;
	}
}
';
	}
}

WC_Customer_Order_Notes_Tracker::instance();

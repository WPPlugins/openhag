<?php
/**
 * Admin screens: the settings page (connect, switch on, store default rule,
 * exclusions, preview), category rules, the product "Negotiation" tab,
 * variation lowest prices, a products-list column and bulk actions.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Admin {
	const PAGE = 'openhag';

	/** Query argument holding the nonce on the way back from the OpenHag website. */
	const RETURN_NONCE = '_openhag_nonce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_openhag_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_openhag_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_openhag_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_init', array( __CLASS__, 'connect_return' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPENHAG_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'product_cat_add_form_fields', array( __CLASS__, 'category_add_fields' ) );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'category_edit_fields' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'save_category' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'save_category' ) );

		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'product_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation' ), 10, 2 );

		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'OpenHag', 'openhag' ), __( 'OpenHag', 'openhag' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'openhag' ) . '</a>' );
		return $links;
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	/** Lets the browser leave WP admin for the OpenHag website only. */
	private static function allow_openhag_host() {
		$host = wp_parse_url( Api::base(), PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
	}

	private static function state_key() {
		return 'openhag_connect_state_' . get_current_user_id();
	}

	/**
	 * Connect: sends the merchant to the OpenHag website to sign in (or create a
	 * free account) and approve this website. No key is copied by hand.
	 */
	public static function connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'openhag' ) );
		}
		check_admin_referer( 'openhag_connect' );
		$state = wp_generate_password( 32, false, false );
		set_transient( self::state_key(), $state, 15 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'site'     => rawurlencode( home_url( '/' ) ),
				'state'    => $state,
				'return'   => rawurlencode( add_query_arg( self::RETURN_NONCE, wp_create_nonce( 'openhag_connect_return' ), admin_url( 'admin.php?page=' . self::PAGE ) ) ),
				'platform' => 'woocommerce',
			),
			Api::base() . '/connect'
		);
		self::allow_openhag_host();
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/**
	 * Back from the OpenHag website with a short-lived grant. The state must
	 * match the one this admin user was given, so a grant cannot be planted
	 * from another browser. The service then checks the site itself.
	 */
	public static function connect_return() {
		$page      = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only routes the request; the nonce is checked below.
		$cancelled = isset( $_GET['openhag_connect'] ) && 'cancelled' === sanitize_key( wp_unslash( $_GET['openhag_connect'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		$granted   = isset( $_GET['openhag_grant'], $_GET['openhag_state'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		if ( self::PAGE !== $page || ( ! $cancelled && ! $granted ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'openhag' ) );
		}
		$nonce = isset( $_GET[ self::RETURN_NONCE ] ) ? sanitize_key( wp_unslash( $_GET[ self::RETURN_NONCE ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'openhag_connect_return' ) ) {
			delete_transient( self::state_key() );
			set_transient( 'openhag_notice_' . get_current_user_id(), array( 'error', __( 'That connection link has expired or was started elsewhere. Click Connect to try again.', 'openhag' ) ), 60 );
			self::back();
		}
		if ( $cancelled ) {
			delete_transient( self::state_key() );
			set_transient( 'openhag_notice_' . get_current_user_id(), array( 'info', __( 'Connection cancelled. Nothing was changed.', 'openhag' ) ), 60 );
			self::back();
		}
		$grant    = isset( $_GET['openhag_grant'] ) ? sanitize_text_field( wp_unslash( $_GET['openhag_grant'] ) ) : '';
		$state    = isset( $_GET['openhag_state'] ) ? sanitize_text_field( wp_unslash( $_GET['openhag_state'] ) ) : '';
		$expected = get_transient( self::state_key() );
		delete_transient( self::state_key() );
		if ( ! is_string( $expected ) || '' === $state || ! hash_equals( $expected, $state ) ) {
			set_transient( 'openhag_notice_' . get_current_user_id(), array( 'error', __( 'That connection link has expired or was started elsewhere. Click Connect to try again.', 'openhag' ) ), 60 );
			self::back();
		}
		$r = Api::connect( $grant, $state );
		if ( is_wp_error( $r ) ) {
			set_transient( 'openhag_notice_' . get_current_user_id(), array( 'error', $r->get_error_message() ), 60 );
		} else {
			set_transient( 'openhag_notice_' . get_current_user_id(), array( 'success', __( 'Connected to your OpenHag account. Set your rules below, then switch the chat on.', 'openhag' ) ), 60 );
		}
		self::back();
	}

	public static function disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'openhag' ) );
		}
		check_admin_referer( 'openhag_disconnect' );
		Api::disconnect();
		self::back();
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'openhag' ) );
		}
		check_admin_referer( 'openhag_save' );
		$in = isset( $_POST['openhag'] ) && is_array( $_POST['openhag'] ) ? wp_unslash( $_POST['openhag'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Settings::sanitize.
		update_option( Settings::OPTION, Settings::sanitize( $in ) );
		set_transient( 'openhag_notice_' . get_current_user_id(), array( 'success', __( 'Settings saved.', 'openhag' ) ), 60 );
		self::back();
	}

	public static function notices() {
		$key = 'openhag_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( $n ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'woocommerce_page_' . self::PAGE === $screen->id && null === Rules::factor() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Your store currency is not supported yet (INR, USD, EUR, GBP, AUD and JPY are).', 'openhag' ) . '</p></div>';
		}
	}

	private static function select( $name, $value, array $options, $id = '' ) {
		printf( '<select name="%s" id="%s">', esc_attr( $name ), esc_attr( $id ? $id : $name ) );
		foreach ( $options as $k => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $k ),
				selected( (string) $value, (string) $k, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * The store's plan and this month's use. Paid plans are bought and managed
	 * on the OpenHag website; this box only shows where the store stands.
	 */
	private static function plan_box( $status ) {
		echo '<h2>' . esc_html__( 'Plan', 'openhag' ) . '</h2>';
		if ( ! $status ) {
			echo '<p>' . esc_html__( 'Could not load your plan just now. The chat keeps working; try reloading this page in a few minutes.', 'openhag' ) . '</p>';
			return;
		}
		$plan  = $status['plan'];
		$used  = (int) ( $status['usage']['chats'] ?? 0 );
		$limit = (int) ( $plan['chats'] ?? 0 );
		$vused = (int) ( $status['usage']['voiceChats'] ?? 0 );
		$vmax  = (int) ( $plan['voiceChats'] ?? 0 );
		$reset = ! empty( $status['resetsAt'] ) ? strtotime( $status['resetsAt'] ) : 0;
		echo '<p><strong>' . esc_html( $plan['name'] ?? '' ) . '</strong> &middot; ';
		if ( ! empty( $status['metered'] ) ) {
			/* translators: 1: chats used, 2: chats included */
			printf( esc_html__( '%1$s of %2$s chats used this month', 'openhag' ), esc_html( number_format_i18n( $used ) ), esc_html( number_format_i18n( $limit ) ) );
			if ( $vmax > 0 ) {
				/* translators: 1: voice chats used, 2: voice chats included */
				echo ' &middot; ' . sprintf( esc_html__( '%1$s of %2$s voice chats', 'openhag' ), esc_html( number_format_i18n( $vused ) ), esc_html( number_format_i18n( $vmax ) ) );
			}
			if ( $reset ) {
				/* translators: %s: date the monthly count starts again (UTC) */
				echo ' &middot; ' . sprintf( esc_html__( 'resets %s', 'openhag' ), esc_html( wp_date( get_option( 'date_format' ), $reset, new \DateTimeZone( 'UTC' ) ) ) );
			}
		} else {
			/* translators: %s: chats included each month */
			printf( esc_html__( '%s chats a month', 'openhag' ), esc_html( number_format_i18n( $limit ) ) );
			if ( $vmax > 0 ) {
				/* translators: %s: voice chats included each month */
				echo ' &middot; ' . sprintf( esc_html__( 'voice included (%s voice chats)', 'openhag' ), esc_html( number_format_i18n( $vmax ) ) );
			}
		}
		echo '</p>';
		if ( ! empty( $status['metered'] ) && $limit > 0 && $used >= $limit ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( "This month's chats are used up, so the OpenHag service hides the button until the count resets. Shoppers can still buy at the listed price.", 'openhag' ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'A chat counts when the shopper sends their first message. Chats run on the OpenHag service, so how many you get each month, voice and the cart page depend on your OpenHag plan.', 'openhag' ) . ' ';
		if ( ! empty( $status['pricingUrl'] ) ) {
			printf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $status['pricingUrl'] ), esc_html__( 'Compare plans', 'openhag' ) );
		}
		echo '</p>';
		self::billing_box( $status );
	}

	/** The Connect button: also used to link an already-connected store to an OpenHag account. */
	private static function connect_button( $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'openhag_connect' );
		echo '<input type="hidden" name="action" value="openhag_connect">';
		printf( '<button class="button button-primary">%s</button></form>', esc_html( $label ) );
	}

	/**
	 * Billing line and one link to the OpenHag website, where plans are chosen,
	 * paid for, changed and cancelled. Nothing about payment happens in WordPress.
	 */
	private static function billing_box( $status ) {
		if ( empty( $status['account']['linked'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Link this store to your OpenHag account to choose a plan and manage billing. You sign in on the OpenHag website; no key to copy.', 'openhag' ) . '</p></div>';
			self::connect_button( __( 'Link to my OpenHag account', 'openhag' ) );
			return;
		}
		$b = isset( $status['billing'] ) && is_array( $status['billing'] ) ? $status['billing'] : array();
		if ( ! empty( $b['summary'] ) ) {
			// Wording comes from the OpenHag service (renewal, scheduled change, cancellation), the same as on the website.
			$line = esc_html( $b['summary'] );
			echo '<p>' . ( ! empty( $b['warn'] ) ? '<strong>' . $line . '</strong>' : $line ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		} elseif ( ! empty( $b['active'] ) ) {
			$when = ! empty( $b['renewsAt'] ) ? wp_date( get_option( 'date_format' ), strtotime( $b['renewsAt'] ) ) : '';
			echo '<p>';
			echo esc_html( 'year' === ( $b['interval'] ?? '' ) ? __( 'Billed yearly', 'openhag' ) : __( 'Billed monthly', 'openhag' ) );
			if ( $when ) {
				echo ' &middot; ';
				/* translators: %s: date */
				echo esc_html( sprintf( ! empty( $b['cancelAtPeriodEnd'] ) ? __( 'ends on %s', 'openhag' ) : __( 'renews on %s', 'openhag' ), $when ) );
			}
			echo '</p>';
		}
		$manage = ! empty( $status['manageUrl'] ) ? $status['manageUrl'] : Api::base() . '/dashboard';
		echo '<p>';
		printf(
			'<a class="button button-primary" href="%s" target="_blank" rel="noopener">%s <span aria-hidden="true">&#8599;</span></a> ',
			esc_url( $manage ),
			esc_html( ! empty( $b['active'] ) ? __( 'Manage plan on OpenHag', 'openhag' ) : __( 'See plans and upgrade on OpenHag', 'openhag' ) )
		);
		printf( '<a class="button" href="%s">%s</a>', esc_url( wp_nonce_url( add_query_arg( 'openhag_refresh', '1', admin_url( 'admin.php?page=' . self::PAGE ) ), 'openhag_refresh' ) ), esc_html__( 'Refresh plan', 'openhag' ) );
		echo '</p><p class="description">' . esc_html__( 'Plans, payments, invoices and cancellation are handled on the OpenHag website (payments by Stripe). Back here, click Refresh plan to see a change straight away.', 'openhag' ) . '</p>';
	}

	private static function styles() {
		return array(
			'firm'     => __( 'Firm (moves slowly)', 'openhag' ),
			'balanced' => __( 'Balanced', 'openhag' ),
			'generous' => __( 'Generous (moves quickly)', 'openhag' ),
		);
	}

	public static function page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s          = Settings::get();
		$store      = Api::store();
		$sym        = get_woocommerce_currency_symbol();
		// "Refresh plan": read the plan again instead of using the cached one.
		$refresh = isset( $_GET['openhag_refresh'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'openhag_refresh' );
		$status  = $store ? Api::status( $refresh ) : null;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'OpenHag', 'openhag' ); ?></h1>
			<p><?php esc_html_e( 'Shoppers can make an offer on a product and agree a price in a quick chat, by text or voice. You set how low it may go, and that price is never crossed.', 'openhag' ); ?></p>

			<h2><?php esc_html_e( '1. Connection', 'openhag' ); ?></h2>
			<?php if ( $store ) : ?>
				<p>
					<?php
					/* translators: %s: store domain */
					printf( esc_html__( 'Connected as %s.', 'openhag' ), '<strong>' . esc_html( $store['store'] ) . '</strong>' );
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'openhag_disconnect' ); ?>
					<input type="hidden" name="action" value="openhag_disconnect">
					<button class="button"><?php esc_html_e( 'Disconnect', 'openhag' ); ?></button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'Connect this store to OpenHag. You sign in to the OpenHag website (or create a free account) and approve this site; OpenHag then checks that you control it. No keys to copy, and no WooCommerce passwords are shared.', 'openhag' ); ?></p>
				<?php self::connect_button( __( 'Connect to OpenHag', 'openhag' ) ); ?>
			<?php endif; ?>

			<?php
			if ( $store ) {
				self::plan_box( $status );
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'openhag_save' ); ?>
				<input type="hidden" name="action" value="openhag_save">

				<h2><?php esc_html_e( '2. Switch on', 'openhag' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Price chat', 'openhag' ); ?></th><td>
						<label><input type="checkbox" name="openhag[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'On', 'openhag' ); ?></label>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Test mode', 'openhag' ); ?></th><td>
						<label><input type="checkbox" name="openhag[test_mode]" value="1" <?php checked( $s['test_mode'] ); ?>> <?php esc_html_e( 'Only store managers (logged in) see the chat', 'openhag' ); ?></label>
						<p class="description"><?php esc_html_e( 'Untick when you are happy, to show it to every shopper.', 'openhag' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Who can negotiate', 'openhag' ); ?></th><td>
						<?php self::select( 'openhag[who]', $s['who'], array( 'all' => __( 'Everyone', 'openhag' ), 'logged_in' => __( 'Logged-in customers only', 'openhag' ) ), 'openhag_who' ); ?>
					</td></tr>
					<tr><th scope="row"><label for="openhag_placement"><?php esc_html_e( 'Show the button on', 'openhag' ); ?></label></th><td>
						<?php
						self::select(
							'openhag[placement]',
							$s['placement'],
							array(
								'product' => __( 'Product pages', 'openhag' ),
								'cart'    => __( 'Cart page', 'openhag' ),
								'both'    => __( 'Product pages and cart page', 'openhag' ),
							),
							'openhag_placement'
						);
						?>
						<p class="description"><?php esc_html_e( 'On a product page the shopper negotiates that product. On the cart page they negotiate one price for the whole cart; each product\'s lowest price still applies, so the cart never goes below the sum of those.', 'openhag' ); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="openhag_label"><?php esc_html_e( 'Button text', 'openhag' ); ?></label></th><td>
						<input type="text" id="openhag_label" name="openhag[label]" value="<?php echo esc_attr( $s['label'] ); ?>" placeholder="<?php esc_attr_e( 'Make an offer', 'openhag' ); ?>">
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Credit', 'openhag' ); ?></th><td>
						<label><input type="checkbox" name="openhag[credit]" value="1" <?php checked( $s['credit'] ); ?>> <?php esc_html_e( 'Show "Powered by OpenHag" in the chat window', 'openhag' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default. Nothing is added to your pages unless you tick this.', 'openhag' ); ?></p>
					</td></tr>
				</table>

				<h2><?php esc_html_e( '3. Store-wide rule', 'openhag' ); ?></h2>
				<p><?php esc_html_e( 'Applies to every product unless a category or product has its own rule. Set it as a percentage so it fits products at any price.', 'openhag' ); ?></p>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Lowest price', 'openhag' ); ?></th><td>
						<?php self::select( 'openhag[floor_type]', $s['floor_type'], array( 'percent_off' => __( 'At most this % off the price', 'openhag' ), 'cost_plus' => __( 'Cost + this % margin', 'openhag' ) ), 'openhag_floor_type' ); ?>
						<input type="number" step="0.5" min="0" max="500" name="openhag[floor_value]" value="<?php echo esc_attr( $s['floor_value'] ); ?>" style="width:90px"> %
						<p class="description"><?php esc_html_e( 'Cost + margin works only for products with a cost set (Negotiation tab, or a cost-of-goods plugin).', 'openhag' ); ?></p>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Style', 'openhag' ); ?></th><td><?php self::select( 'openhag[style]', $s['style'], self::styles(), 'openhag_style' ); ?></td></tr>
					<tr><th scope="row"><label for="openhag_rounds"><?php esc_html_e( 'Counter-offers before the final price', 'openhag' ); ?></label></th><td>
						<input type="number" id="openhag_rounds" min="1" max="8" name="openhag[max_rounds]" value="<?php echo esc_attr( $s['max_rounds'] ); ?>" style="width:70px">
					</td></tr>
					<tr><th scope="row"><label for="openhag_validity"><?php esc_html_e( 'Agreed price is held for', 'openhag' ); ?></label></th><td>
						<input type="number" id="openhag_validity" min="5" max="1440" name="openhag[validity]" value="<?php echo esc_attr( $s['validity'] ); ?>" style="width:80px"> <?php esc_html_e( 'minutes', 'openhag' ); ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Buy more, pay less', 'openhag' ); ?></th><td>
						<?php esc_html_e( 'From', 'openhag' ); ?> <input type="number" min="0" max="99" name="openhag[unlock_qty]" value="<?php echo esc_attr( $s['unlock_qty'] ); ?>" style="width:60px">
						<?php esc_html_e( 'units, allow a further', 'openhag' ); ?> <input type="number" step="0.5" min="0" max="50" name="openhag[unlock_pct]" value="<?php echo esc_attr( $s['unlock_pct'] ); ?>" style="width:70px"> % <?php esc_html_e( 'off (0 = off)', 'openhag' ); ?>
					</td></tr>
				</table>

				<h2><?php esc_html_e( '4. Safety net (always applies)', 'openhag' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="openhag_cap"><?php esc_html_e( 'Never more than', 'openhag' ); ?></label></th><td>
						<input type="number" id="openhag_cap" step="0.5" min="1" max="90" name="openhag[cap]" value="<?php echo esc_attr( $s['cap'] ); ?>" style="width:80px"> <?php esc_html_e( '% off, whatever any rule says', 'openhag' ); ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Sale items', 'openhag' ); ?></th><td>
						<label><input type="checkbox" name="openhag[include_sale]" value="1" <?php checked( $s['include_sale'] ); ?>> <?php esc_html_e( 'Allow negotiation on items already on sale (starts from the sale price)', 'openhag' ); ?></label>
					</td></tr>
					<tr><th scope="row"><label for="openhag_stock"><?php esc_html_e( 'Minimum stock', 'openhag' ); ?></label></th><td>
						<input type="number" id="openhag_stock" min="0" name="openhag[min_stock]" value="<?php echo esc_attr( $s['min_stock'] ); ?>" style="width:80px">
						<p class="description"><?php esc_html_e( 'Hide the chat when stock is below this number (0 = ignore).', 'openhag' ); ?></p>
					</td></tr>
				</table>
				<?php submit_button( __( 'Save settings', 'openhag' ) ); ?>
			</form>

			<h2><?php esc_html_e( '5. Categories and products', 'openhag' ); ?></h2>
			<p>
				<?php esc_html_e( 'Give a category its own rule under Products → Categories, or one product under its "Negotiation" tab. Sizes can have their own lowest price in each variation. To turn negotiation off for many products at once, select them in the Products list and choose "Negotiation: turn off" from Bulk actions.', 'openhag' ); ?>
			</p>
			<?php self::preview( $sym ); ?>
		</div>
		<?php
	}

	/** Which rule each product gets, and the lowest price it allows. */
	private static function preview( $sym ) {
		$paged  = isset( $_GET['openhag_page'] ) ? max( 1, absint( $_GET['openhag_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$q      = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 25,
				'paged'          => $paged,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$factor = Rules::factor();
		echo '<h3>' . esc_html__( 'Preview', 'openhag' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'The rule and lowest possible price for each product, with your saved settings. Shoppers never see the lowest price.', 'openhag' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'openhag' ) . '</th><th>' . esc_html__( 'Price', 'openhag' ) . '</th><th>' . esc_html__( 'Rule used', 'openhag' ) . '</th><th>' . esc_html__( 'Lowest possible price', 'openhag' ) . '</th></tr></thead><tbody>';
		foreach ( $q->posts as $post ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				continue;
			}
			$rows = array();
			if ( $product->is_type( 'variable' ) ) {
				foreach ( array_slice( $product->get_children(), 0, 8 ) as $vid ) {
					$v = wc_get_product( $vid );
					if ( $v ) {
						$rows[] = array( $v->get_name(), Rules::resolve( $product, $v ), $v );
					}
				}
			} else {
				$rows[] = array( $product->get_name(), Rules::resolve( $product ), $product );
			}
			foreach ( $rows as $row ) {
				list( $name, $r, $p ) = $row;
				$price = $p->get_price();
				echo '<tr><td><a href="' . esc_url( get_edit_post_link( $product->get_id() ) ) . '">' . esc_html( $name ) . '</a></td>';
				echo '<td>' . ( '' !== $price ? wp_kses_post( wc_price( $price ) ) : '–' ) . '</td>';
				if ( $r['ok'] && $factor ) {
					// Rupees and yen are agreed in whole units, so show the floor rounded up.
					$lowest = in_array( get_woocommerce_currency(), array( 'INR', 'JPY' ), true ) ? ceil( $r['floor'] / $factor ) * $factor : $r['floor'];
					$pct    = round( ( 1 - $lowest / $r['list'] ) * 100, 1 );
					echo '<td>' . esc_html( Rules::source_label( $r['source'] ) ) . '</td>';
					echo '<td>' . wp_kses_post( wc_price( $lowest / $factor ) ) . ' <span class="description">(' . esc_html( $pct ) . '% ' . esc_html__( 'off', 'openhag' ) . ')</span></td>';
				} else {
					$reason = Rules::REASONS[ $r['reason'] ] ?? $r['reason'];
					echo '<td colspan="2"><span class="description">' . esc_html( $reason ) . '</span></td>';
				}
				echo '</tr>';
			}
		}
		echo '</tbody></table>';
		if ( $q->max_num_pages > 1 ) {
			echo '<p>';
			for ( $i = 1; $i <= $q->max_num_pages; $i++ ) {
				if ( $i === $paged ) {
					echo '<strong>' . (int) $i . '</strong> ';
				} else {
					echo '<a href="' . esc_url( add_query_arg( 'openhag_page', $i, admin_url( 'admin.php?page=' . self::PAGE ) ) ) . '">' . (int) $i . '</a> ';
				}
			}
			echo '</p>';
		}
	}

	// ---------------------------------------------------------------- Categories

	private static function category_fields( $r ) {
		?>
		<p><label><?php esc_html_e( 'Negotiation', 'openhag' ); ?></label>
		<?php self::select( 'openhag_mode', $r['mode'], array( 'inherit' => __( 'Use parent category or store rule', 'openhag' ), 'custom' => __( 'Own rule for this category', 'openhag' ), 'off' => __( 'Off for this category', 'openhag' ) ) ); ?></p>
		<p><label><?php esc_html_e( 'Lowest price', 'openhag' ); ?></label>
		<?php self::select( 'openhag_floor_type', $r['floor_type'], array( 'percent_off' => __( 'At most this % off', 'openhag' ), 'cost_plus' => __( 'Cost + this % margin', 'openhag' ) ) ); ?>
		<input type="number" step="0.5" min="0" max="500" name="openhag_floor_value" value="<?php echo esc_attr( $r['floor_value'] ); ?>" style="width:90px"> %</p>
		<p><label><?php esc_html_e( 'Style', 'openhag' ); ?></label>
		<?php self::select( 'openhag_style', $r['style'], array( '' => __( 'Store default', 'openhag' ) ) + self::styles() ); ?></p>
		<?php wp_nonce_field( 'openhag_category', 'openhag_category_nonce' ); ?>
		<?php
	}

	public static function category_add_fields() {
		echo '<div class="form-field"><h3>' . esc_html__( 'OpenHag', 'openhag' ) . '</h3>';
		self::category_fields(
			array(
				'mode'        => 'inherit',
				'floor_type'  => 'percent_off',
				'floor_value' => '',
				'style'       => '',
			)
		);
		echo '</div>';
	}

	public static function category_edit_fields( $term ) {
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'OpenHag', 'openhag' ) . '</th><td>';
		self::category_fields( Rules::category_rule( $term->term_id ) );
		echo '</td></tr>';
	}

	public static function save_category( $term_id ) {
		if ( ! isset( $_POST['openhag_category_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['openhag_category_nonce'] ) ), 'openhag_category' ) || ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		$mode  = isset( $_POST['openhag_mode'] ) ? sanitize_key( wp_unslash( $_POST['openhag_mode'] ) ) : 'inherit';
		$type  = isset( $_POST['openhag_floor_type'] ) ? sanitize_key( wp_unslash( $_POST['openhag_floor_type'] ) ) : 'percent_off';
		$value = isset( $_POST['openhag_floor_value'] ) ? sanitize_text_field( wp_unslash( $_POST['openhag_floor_value'] ) ) : '';
		$style = isset( $_POST['openhag_style'] ) ? sanitize_key( wp_unslash( $_POST['openhag_style'] ) ) : '';
		update_term_meta( $term_id, 'openhag_mode', in_array( $mode, array( 'inherit', 'custom', 'off' ), true ) ? $mode : 'inherit' );
		update_term_meta( $term_id, 'openhag_floor_type', in_array( $type, array( 'percent_off', 'cost_plus' ), true ) ? $type : 'percent_off' );
		$max = 'cost_plus' === $type ? 500 : 90;
		update_term_meta( $term_id, 'openhag_floor_value', ( is_numeric( $value ) && $value >= 0 && $value <= $max ) ? (float) $value : '' );
		update_term_meta( $term_id, 'openhag_style', in_array( $style, array( 'firm', 'balanced', 'generous' ), true ) ? $style : '' );
	}

	// ------------------------------------------------------------------ Products

	public static function product_tab( $tabs ) {
		$tabs['openhag_negotiation'] = array(
			'label'    => __( 'Negotiation', 'openhag' ),
			'target'   => 'openhag_negotiation_data',
			'class'    => array(),
			'priority' => 75,
		);
		return $tabs;
	}

	public static function product_panel() {
		global $post;
		$r = Rules::product_rule( $post->ID );
		echo '<div id="openhag_negotiation_data" class="panel woocommerce_options_panel"><div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'      => '_openhag_mode',
				'label'   => __( 'Negotiation', 'openhag' ),
				'value'   => $r['mode'],
				'options' => array(
					'inherit' => __( 'Use category or store rule', 'openhag' ),
					'custom'  => __( 'Own rule for this product', 'openhag' ),
					'off'     => __( 'Off for this product', 'openhag' ),
				),
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_openhag_floor_type',
				'label'   => __( 'Lowest price set as', 'openhag' ),
				'value'   => $r['floor_type'],
				'options' => array(
					'percent_off' => __( 'At most this % off', 'openhag' ),
					'fixed'       => __( 'A fixed price', 'openhag' ),
					'cost_plus'   => __( 'Cost + this % margin', 'openhag' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_openhag_floor_value',
				'label'       => __( 'Value', 'openhag' ),
				'value'       => $r['floor_value'],
				'type'        => 'number',
				'desc_tip'    => true,
				'description' => __( 'A percentage, or a price for "fixed price". Shoppers never see it.', 'openhag' ),
				'custom_attributes' => array(
					'step' => 'any',
					'min'  => '0',
				),
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_openhag_style',
				'label'   => __( 'Style', 'openhag' ),
				'value'   => $r['style'],
				'options' => array( '' => __( 'Store default', 'openhag' ) ) + self::styles(),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_openhag_cost',
				/* translators: %s: currency symbol */
				'label'       => sprintf( __( 'Cost (%s)', 'openhag' ), get_woocommerce_currency_symbol() ),
				'value'       => get_post_meta( $post->ID, '_openhag_cost', true ),
				'type'        => 'number',
				'desc_tip'    => true,
				'description' => __( 'Optional. What this product costs you; used by "cost + margin" rules. Never shown to shoppers.', 'openhag' ),
				'custom_attributes' => array(
					'step' => 'any',
					'min'  => '0',
				),
			)
		);
		echo '</div></div>';
	}

	public static function save_product( $product ) {
		// WooCommerce checks this nonce before it saves a product; checked again here so this handler stands on its own.
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) || ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}
		$mode  = isset( $_POST['_openhag_mode'] ) ? sanitize_key( wp_unslash( $_POST['_openhag_mode'] ) ) : 'inherit';
		$type  = isset( $_POST['_openhag_floor_type'] ) ? sanitize_key( wp_unslash( $_POST['_openhag_floor_type'] ) ) : 'percent_off';
		$value = isset( $_POST['_openhag_floor_value'] ) ? sanitize_text_field( wp_unslash( $_POST['_openhag_floor_value'] ) ) : '';
		$style = isset( $_POST['_openhag_style'] ) ? sanitize_key( wp_unslash( $_POST['_openhag_style'] ) ) : '';
		$cost  = isset( $_POST['_openhag_cost'] ) ? sanitize_text_field( wp_unslash( $_POST['_openhag_cost'] ) ) : '';
		$type  = in_array( $type, array( 'percent_off', 'fixed', 'cost_plus' ), true ) ? $type : 'percent_off';
		$max   = 'percent_off' === $type ? 90 : ( 'cost_plus' === $type ? 500 : PHP_INT_MAX );
		$product->update_meta_data( '_openhag_mode', in_array( $mode, array( 'inherit', 'custom', 'off' ), true ) ? $mode : 'inherit' );
		$product->update_meta_data( '_openhag_floor_type', $type );
		$product->update_meta_data( '_openhag_floor_value', ( is_numeric( $value ) && $value > 0 && $value <= $max ) ? wc_format_decimal( $value ) : '' );
		$product->update_meta_data( '_openhag_style', in_array( $style, array( 'firm', 'balanced', 'generous' ), true ) ? $style : '' );
		$product->update_meta_data( '_openhag_cost', ( is_numeric( $cost ) && $cost >= 0 ) ? wc_format_decimal( $cost ) : '' );
	}

	public static function variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input(
			array(
				'id'            => "_openhag_floor_{$loop}",
				'name'          => "_openhag_floor[{$loop}]",
				/* translators: %s: currency symbol */
				'label'         => sprintf( __( 'Negotiation lowest price (%s)', 'openhag' ), get_woocommerce_currency_symbol() ),
				'value'         => get_post_meta( $variation->ID, '_openhag_floor', true ),
				'wrapper_class' => 'form-row form-row-full',
				'type'          => 'number',
				'desc_tip'      => true,
				'description'   => __( 'Optional. Overrides the product, category and store rule for this option. Shoppers never see it.', 'openhag' ),
				'custom_attributes' => array(
					'step' => 'any',
					'min'  => '0',
				),
			)
		);
	}

	public static function save_variation( $variation_id, $loop ) {
		// WooCommerce checks this nonce before it saves variations; checked again here so this handler stands on its own.
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['security'] ) ), 'save-variations' ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$v = isset( $_POST['_openhag_floor'][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST['_openhag_floor'][ $loop ] ) ) : '';
		update_post_meta( $variation_id, '_openhag_floor', ( is_numeric( $v ) && $v > 0 ) ? wc_format_decimal( $v ) : '' );
	}

	// ------------------------------------------------------- List column and bulk

	public static function column( $cols ) {
		$cols['openhag_negotiation'] = __( 'Negotiation', 'openhag' );
		return $cols;
	}

	public static function column_value( $col, $post_id ) {
		if ( 'openhag_negotiation' !== $col ) {
			return;
		}
		$mode   = get_post_meta( $post_id, '_openhag_mode', true ) ?: 'inherit';
		$labels = array(
			'inherit' => '—',
			'custom'  => __( 'Own rule', 'openhag' ),
			'off'     => __( 'Off', 'openhag' ),
		);
		echo esc_html( $labels[ $mode ] ?? '—' );
	}

	public static function bulk_actions( $actions ) {
		$actions['openhag_off']     = __( 'Negotiation: turn off', 'openhag' );
		$actions['openhag_inherit'] = __( 'Negotiation: use category or store rule', 'openhag' );
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'openhag_off', 'openhag_inherit' ), true ) || ! current_user_can( 'edit_products' ) ) {
			return $redirect;
		}
		// WordPress checks this nonce before running bulk actions; checked again here so this handler stands on its own.
		if ( ! isset( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'bulk-posts' ) ) {
			return $redirect;
		}
		foreach ( $ids as $id ) {
			if ( current_user_can( 'edit_product', (int) $id ) ) {
				update_post_meta( (int) $id, '_openhag_mode', 'openhag_off' === $action ? 'off' : 'inherit' );
			}
		}
		return add_query_arg( 'openhag_bulk', count( $ids ), $redirect );
	}
}

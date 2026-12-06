<?php
/**
 * "Settings" tab: payment methods, tax groups, receipt options, product details,
 * the "When to create receipts" mode and trigger, the change log.
 *
 * One form on admin-post.php; unsaved edits trigger a browser warning.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Page;
use MasterKasa\Events;
use MasterKasa\Install\Schema;
use MasterKasa\Receipts\Fx;
use MasterKasa\Settings\PaymentMethods;
use MasterKasa\Settings\Settings as Store;
use MasterKasa\Settings\TaxLetters;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own registers table: WordPress has no API for it. The name is a Schema constant passed via %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * "Settings" tab.
 */
final class Settings {

	/** Save action. */
	const SAVE_ACTION = 'masterkasa_settings_save';

	/** Change log events. */
	const JOURNAL_EVENTS = array( 'payment_method.changed', 'payment_method.discovered', 'tax_mapping.changed' );

	/**
	 * Payment means labels.
	 *
	 * @return array<string,string>
	 */
	public static function means_labels() {
		return array(
			'card'             => __( 'Card', 'masterkasa' ),
			'cash'             => __( 'Cash', 'masterkasa' ),
			'other_cashless'   => __( 'Other cashless (named)', 'masterkasa' ),
			'certificate'      => __( 'Gift certificate', 'masterkasa' ),
			'account_transfer' => __( 'Transfer from a bank account', 'masterkasa' ),
		);
	}

	/**
	 * Card channel labels.
	 *
	 * @return array<string,string>
	 */
	public static function channel_labels() {
		return array(
			'online' => __( 'Online (internet acquiring)', 'masterkasa' ),
			'pos'    => __( 'POS terminal', 'masterkasa' ),
		);
	}

	/**
	 * "Money received" labels.
	 *
	 * @return array<string,string>
	 */
	public static function money_labels() {
		return array(
			'payment'   => __( 'when the order is paid', 'masterkasa' ),
			'completed' => __( 'when the order is completed', 'masterkasa' ),
		);
	}

	/**
	 * Active register (only masterkasa_settings[active_register_id]).
	 *
	 * @return object|null
	 */
	public static function active_register() {
		global $wpdb;
		$id = (int) Store::get( 'active_register_id' );
		if ( ! $id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table_name( $wpdb->prefix, 'registers' ), $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Register groups from JSON.
	 *
	 * @param object|null $register Register.
	 * @return array<int,array<string,mixed>>
	 */
	public static function groups( $register ) {
		if ( ! $register ) {
			return array();
		}
		$g = json_decode( (string) $register->tax_groups, true );
		return is_array( $g ) ? array_values( array_filter( $g, 'is_array' ) ) : array();
	}

	/**
	 * "New payment methods" banner (the tab and Overview).
	 *
	 * @param bool $link Link to the "Settings" tab.
	 * @return void
	 */
	public static function render_new_methods_banner( $link ) {
		$fresh = PaymentMethods::unacknowledged();
		if ( ! $fresh ) {
			return;
		}
		echo '<div class="notice notice-warning inline masterkasa-banner" data-banner="new_methods"><p>';
		/* translators: %s: list of payment method IDs. */
		echo esc_html( sprintf( __( 'New payment methods: %s. Receipts are not created for them until you switch them on.', 'masterkasa' ), implode( ', ', $fresh ) ) );
		echo ' ' . esc_html__( 'Saving the settings marks all listed methods as reviewed.', 'masterkasa' ) . '</p>';
		if ( $link ) {
			echo '<p><a class="button" href="' . esc_url( Page::url( 'settings' ) ) . '">' . esc_html__( 'Open settings', 'masterkasa' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		PaymentMethods::sync_installed();
		$s = Store::all();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-masterkasa-dirty-guard="1">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		wp_nonce_field( self::SAVE_ACTION );

		self::render_methods();
		self::render_mode( $s );
		self::render_tax( $s );
		self::render_receipt_options( $s );
		self::render_item_fields( $s );

		echo '<p class="submit">';
		submit_button( __( 'Save settings', 'masterkasa' ), 'primary', 'submit', false );
		echo '</p></form>';

		RegisterSettings::render_tax_change();
		RegisterSettings::render_reader();
		self::render_journal();
	}

	/**
	 * "Payment methods" section.
	 *
	 * @return void
	 */
	private static function render_methods() {
		$installed = PaymentMethods::installed();
		$methods   = PaymentMethods::all();
		echo '<h2>' . esc_html__( 'Payment methods', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Choose which payment methods get a fiscal receipt and how the payment is printed. New methods appear switched off.', 'masterkasa' ) . '</p>';
		self::render_new_methods_banner( false );
		if ( ! $methods ) {
			echo '<p>' . esc_html__( 'No payment methods are installed in WooCommerce.', 'masterkasa' ) . '</p>';
			return;
		}
		echo '<div class="masterkasa-scroll"><table class="widefat striped masterkasa-methods"><thead><tr>';
		foreach ( array( __( 'Payment method', 'masterkasa' ), __( 'Receipt', 'masterkasa' ), __( 'Payment kind on receipt', 'masterkasa' ), __( 'Details', 'masterkasa' ), __( 'Money received', 'masterkasa' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $methods as $m ) {
			$gw   = (string) $m->gateway;
			$name = 'methods[' . $gw . ']';
			$id   = 'masterkasa-method-' . sanitize_html_class( $gw );
			echo '<tr data-masterkasa-method="' . esc_attr( $gw ) . '">';
			echo '<td><div class="masterkasa-line"><strong>' . esc_html( isset( $installed[ $gw ] ) ? $installed[ $gw ] : $gw ) . '</strong></div><div><code>' . esc_html( $gw ) . '</code>';
			if ( ! (int) $m->acknowledged ) {
				echo ' <span class="masterkasa-badge-new">' . esc_html__( 'New', 'masterkasa' ) . '</span>';
			}
			echo '</div>';
			if ( ! isset( $installed[ $gw ] ) ) {
				echo '<span class="description">' . esc_html__( 'Not installed in WooCommerce now: the setting applies to earlier orders with this method.', 'masterkasa' ) . '</span>';
			}
			echo '</td>';
			echo '<td><input type="hidden" name="' . esc_attr( $name . '[fiscalize]' ) . '" value="0"><label class="masterkasa-line masterkasa-line-check"><input type="checkbox" name="' . esc_attr( $name . '[fiscalize]' ) . '" value="1"' . checked( (int) $m->fiscalize, 1, false ) . '> <span>' . esc_html__( 'Create a receipt', 'masterkasa' ) . '</span></label></td>';
			echo '<td><label class="screen-reader-text" for="' . esc_attr( $id . '-means' ) . '">' . esc_html__( 'On the receipt as', 'masterkasa' ) . '</label><select id="' . esc_attr( $id . '-means' ) . '" name="' . esc_attr( $name . '[means]' ) . '" data-masterkasa-means="1">';
			foreach ( self::means_labels() as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $m->means, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td><td>';
			self::render_details( $m, $name, $id );
			echo '</td><td><label class="screen-reader-text" for="' . esc_attr( $id . '-money' ) . '">' . esc_html__( 'Money received', 'masterkasa' ) . '</label><select id="' . esc_attr( $id . '-money' ) . '" name="' . esc_attr( $name . '[money_received]' ) . '">';
			foreach ( self::money_labels() as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $m->money_received, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( '“Money received” tells when the receipt is due. Cash on delivery is paid when the parcel is handed over, so for it choose “when the order is completed”: WooCommerce marks such orders as paid already at “Processing”.', 'masterkasa' ) . '</p>';
	}

	/**
	 * "When to create receipts" and "Trigger" sections.
	 *
	 * @param array<string,mixed> $s Settings.
	 * @return void
	 */
	private static function render_mode( array $s ) {
		$uah = Fx::currency_ok( get_woocommerce_currency() );
		echo '<h2>' . esc_html__( 'When to create receipts', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'By hand from the order or the order list, or automatically as soon as an order is paid or completed.', 'masterkasa' ) . '</p>';
		echo '<fieldset><p><label><input type="radio" name="mode" value="MANUAL"' . checked( 'MANUAL' === $s['mode'] || ! $uah, true, false ) . '> ' . esc_html__( 'Manually — a Fiscalize button on each order', 'masterkasa' ) . '</label></p>';
		echo '<p><label><input type="radio" name="mode" value="AUTO"' . checked( 'AUTO' === $s['mode'] && $uah, true, false ) . disabled( $uah, false, false ) . '> ' . esc_html__( 'Automatically — right after the trigger below', 'masterkasa' ) . '</label></p>';
		if ( ! $uah ) {
			echo '<p class="description">' . esc_html__( 'Automatic mode needs a store in hryvnias or conversion at the NBU rate (Receipt options below).', 'masterkasa' ) . '</p>';
		}
		echo '</fieldset>';
		echo '<h3>' . esc_html__( 'Trigger', 'masterkasa' ) . '</h3><fieldset>';
		$triggers = array(
			'PAID'              => __( 'Order is paid', 'masterkasa' ),
			'FULFILLED'         => __( 'Order is completed', 'masterkasa' ),
			'PAID_OR_FULFILLED' => __( 'Paid or completed — whichever comes first', 'masterkasa' ),
		);
		foreach ( $triggers as $k => $label ) {
			echo '<p><label><input type="radio" name="auto_trigger" value="' . esc_attr( $k ) . '"' . checked( (string) $s['auto_trigger'], $k, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p class="description">' . esc_html__( 'A receipt is only created for money received: a completed but unpaid order waits. The trigger applies in automatic mode.', 'masterkasa' ) . '</p></fieldset>';
	}

	/**
	 * "Details" column by payment means (admin.js shows the right one when the means changes).
	 *
	 * @param object $m    Payment method.
	 * @param string $name Field name prefix.
	 * @param string $id   ID prefix.
	 * @return void
	 */
	private static function render_details( $m, $name, $id ) {
		$means = (string) $m->means;
		$open  = static function ( $kind ) use ( $means ) {
			echo '<div data-masterkasa-for="' . esc_attr( $kind ) . '"' . ( $kind === $means ? '' : ' hidden' ) . '>';
		};
		$open( 'other_cashless' );
		echo '<label class="screen-reader-text" for="' . esc_attr( $id . '-name' ) . '">' . esc_html__( 'Name on the receipt', 'masterkasa' ) . '</label><input type="text" id="' . esc_attr( $id . '-name' ) . '" name="' . esc_attr( $name . '[means_name]' ) . '" value="' . esc_attr( (string) $m->means_name ) . '" maxlength="128"><span class="description">' . esc_html__( 'Name on the receipt, printed in capitals, e.g. ПЛАТІЖ NOVAPAY.', 'masterkasa' ) . '</span></div>';
		$open( 'card' );
		echo '<label class="screen-reader-text" for="' . esc_attr( $id . '-channel' ) . '">' . esc_html__( 'Card payment', 'masterkasa' ) . '</label><select id="' . esc_attr( $id . '-channel' ) . '" name="' . esc_attr( $name . '[card_channel]' ) . '">';
		foreach ( self::channel_labels() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $m->card_channel ? (string) $m->card_channel : 'online', $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		if ( 'pos' === (string) $m->card_channel ) {
			echo '<span class="description">' . esc_html__( 'A POS terminal receipt needs the acquirer, terminal ID, card mask, payment system and authorization code.', 'masterkasa' ) . '</span>';
		}
		echo '</div>';
		$open( 'certificate' );
		echo '<span class="description masterkasa-line">' . esc_html__( 'Tax service: handing goods over against a certificate is a settlement operation — it needs a receipt with the goods and the «gift certificate» payment form. The sale of the certificate itself has its own receipt.', 'masterkasa' ) . '</span></div>';
		$open( 'cash' );
		echo '<span class="masterkasa-line">—</span></div>';
		$open( 'account_transfer' );
		echo '<span class="masterkasa-line">—</span></div>';
	}

	/**
	 * "Tax groups" section.
	 *
	 * @param array<string,mixed> $s Settings.
	 * @return void
	 */
	private static function render_tax( array $s ) {
		echo '<h2>' . esc_html__( 'Tax groups', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Match WooCommerce tax rates to the tax groups of the active register. A VAT payer needs a group letter on every line.', 'masterkasa' ) . '</p>';
		$register = self::active_register();
		if ( ! $register ) {
			echo '<p>' . esc_html__( 'Choose an active register first.', 'masterkasa' ) . '</p>';
			return;
		}
		$groups = self::groups( $register );
		/* translators: %s: register name. */
		echo '<p><strong>' . esc_html( sprintf( __( 'Groups of register «%s»', 'masterkasa' ), $register->name ? (string) $register->name : (string) $register->fiscal_number ) ) . '</strong></p>';
		if ( ! $groups ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Kasa has not reported this register\'s tax groups yet — they arrive with the next register state update. Until then no receipts are created on it.', 'masterkasa' ) . '</p></div>';
			return;
		}
		echo '<ul class="masterkasa-list">';
		foreach ( $groups as $g ) {
			echo '<li>' . esc_html( TaxLetters::group_label( $g ) ) . '</li>';
		}
		echo '</ul>';
		$map     = (array) $s['tax_letter_map'];
		$problem = TaxLetters::letter_problem( $groups, $map, (string) $register->default_tax_letter, $register->shipping_tax_letter ? (string) $register->shipping_tax_letter : null );
		if ( null !== $problem ) {
			/* translators: %s: tax group letter. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'Letter «%s» is not among the register\'s groups: receipts with it are not created. Pick a group for «No tax» above or change the register\'s groups.', 'masterkasa' ), $problem ) ) . '</p></div>';
		}
		if ( 1 === count( $groups ) ) {
			/* translators: %s: tax group label. */
			echo '<p>' . esc_html( sprintf( __( 'One group — every receipt line and shipping use it: %s.', 'masterkasa' ), TaxLetters::group_label( $groups[0] ) ) ) . '</p>';
			return;
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( TaxLetters::wc_rate_keys() as $rate ) {
			$fid   = 'masterkasa-rate-' . str_replace( '.', '-', $rate );
			$label = self::rate_label( $rate );
			echo '<tr><th scope="row"><label for="' . esc_attr( $fid ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $fid ) . '" name="' . esc_attr( 'tax_map[' . $rate . ']' ) . '"><option value="">' . esc_html__( 'Automatic', 'masterkasa' ) . '</option>';
			foreach ( $groups as $g ) {
				echo '<option value="' . esc_attr( (string) $g['letter'] ) . '"' . selected( isset( $map[ $rate ] ) ? $map[ $rate ] : '', (string) $g['letter'], false ) . '>' . esc_html( TaxLetters::group_label( $g ) ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Rate label: "No tax" or "Rate 20%".
	 *
	 * @param string $rate Rate key.
	 * @return string
	 */
	private static function rate_label( $rate ) {
		if ( TaxLetters::NO_TAX === $rate ) {
			return __( 'No tax', 'masterkasa' );
		}
		/* translators: %s: tax rate, percent. */
		return sprintf( __( 'Rate %s%%', 'masterkasa' ), rtrim( rtrim( $rate, '0' ), '.' ) );
	}

	/**
	 * "Receipt options" section.
	 *
	 * @param array<string,mixed> $s Settings.
	 * @return void
	 */
	private static function render_receipt_options( array $s ) {
		echo '<h2>' . esc_html__( 'Receipt options', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'What the receipt says for shipping and how the customer gets it.', 'masterkasa' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="masterkasa-shipping-name">' . esc_html__( 'Shipping line name', 'masterkasa' ) . '</label></th><td><input type="text" class="regular-text" id="masterkasa-shipping-name" name="shipping_item_name" maxlength="' . esc_attr( (string) Store::SHIPPING_MAX ) . '" value="' . esc_attr( (string) $s['shipping_item_name'] ) . '"><p class="description">' . esc_html__( 'Empty — «Доставка». The shipping method name is added in brackets when it differs.', 'masterkasa' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Email the receipt to the customer', 'masterkasa' ) . '</th><td><input type="hidden" name="send_receipt_email" value="0"><label><input type="checkbox" name="send_receipt_email" value="1"' . checked( true === $s['send_receipt_email'], true, false ) . '> ' . esc_html__( 'Email the receipt to the customer', 'masterkasa' ) . '</label><p class="description">' . esc_html__( 'The billing email and first name of the order go to Kasa with the receipt; Kasa sends the letter. While no email channel is set up in Kasa, the receipt is still issued and stays available by its public link.', 'masterkasa' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Receipt link for the customer', 'masterkasa' ) . '</th><td><input type="hidden" name="link_in_emails" value="0"><label><input type="checkbox" name="link_in_emails" value="1"' . checked( true === $s['link_in_emails'], true, false ) . '> ' . esc_html__( 'In WooCommerce emails “Processing order” and “Completed order”', 'masterkasa' ) . '</label><br><input type="hidden" name="link_in_account" value="0"><label><input type="checkbox" name="link_in_account" value="1"' . checked( true === $s['link_in_account'], true, false ) . '> ' . esc_html__( 'On the order page in “My account”', 'masterkasa' ) . '</label><p class="description">' . esc_html__( 'The customer sees the link to the issued fiscal receipt and “Check in the tax service”. Test receipts are not shown.', 'masterkasa' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Orders in another currency', 'masterkasa' ) . '</th><td><input type="hidden" name="fx_nbu" value="0"><label><input type="checkbox" name="fx_nbu" value="1"' . checked( true === $s['fx_nbu'], true, false ) . '> ' . esc_html__( 'Fiscalize orders in another currency in hryvnias at the NBU rate', 'masterkasa' ) . '</label><p class="description">' . esc_html__( 'A fiscal receipt is always in hryvnias. The amounts are converted at the official rate of the National Bank of Ukraine for the day the receipt is issued (Kyiv time); the rate is requested from bank.gov.ua once per currency and day. Off — such orders are skipped as “Not in hryvnias”.', 'masterkasa' ) . '</p></td></tr></tbody></table>';
	}

	/**
	 * "Product details on the receipt" section.
	 *
	 * @param array<string,mixed> $s Settings.
	 * @return void
	 */
	private static function render_item_fields( array $s ) {
		echo '<h2>' . esc_html__( 'Product details on the receipt', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Printed only when filled in on the product. Turn off what the customer does not need — the tape is narrow.', 'masterkasa' ) . '</p>';
		$rows = array(
			'print_sku'          => array( __( 'SKU', 'masterkasa' ), __( 'Your own product code from the product or variation.', 'masterkasa' ) ),
			'print_variant_code' => array( __( 'Product code (variation ID)', 'masterkasa' ), __( 'Used when the SKU is empty: the variation ID, or the product ID for a simple product.', 'masterkasa' ) ),
			'print_barcode'      => array( __( 'Barcode', 'masterkasa' ), __( 'The «GTIN, UPC, EAN or ISBN» field of the product or variation, 6–14 digits.', 'masterkasa' ) ),
			'print_uktzed'       => array( __( 'UKTZED code', 'masterkasa' ), __( 'Required for excisable goods — without it the receipt is rejected.', 'masterkasa' ) ),
		);
		echo '<fieldset class="masterkasa-fieldset">';
		foreach ( $rows as $key => $text ) {
			echo '<p><input type="hidden" name="' . esc_attr( $key ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $text[0] ) . '</label><br><span class="description">' . esc_html( $text[1] ) . '</span></p>';
		}
		echo '</fieldset>';
		echo '<h3>' . esc_html__( 'Where the UKTZED code comes from', 'masterkasa' ) . '</h3>';
		echo '<p>' . esc_html__( 'The code lives on the product: the «Receipt (MasterKasa)» tab of the product data and each variation (an empty variation field takes the product value), quick and bulk edit in the product list, and CSV export and import. Excisable goods need all 10 digits; others may use 4, 6 or 8.', 'masterkasa' ) . '</p>';
		echo '<div class="masterkasa-actions"><a class="button" href="' . esc_url( admin_url( 'edit.php?post_type=product' ) ) . '">' . esc_html__( 'Bulk edit', 'masterkasa' ) . '</a>';
		echo '<a class="button" href="' . esc_url( \MasterKasa\Product\Fields::export_url() ) . '">' . esc_html__( 'Download UKTZED codes (CSV)', 'masterkasa' ) . '</a>';
		echo '</div><p class="description">' . esc_html__( 'Different codes for many products: download the CSV, fill in the code column in a spreadsheet and upload the file in Products → Import with “Update existing products” on. Variations are separate rows. If the spreadsheet drops a leading zero, MasterKasa puts it back.', 'masterkasa' ) . '</p>';
	}

	/**
	 * Log field value in words.
	 *
	 * @param string $field Field.
	 * @param mixed  $v     Value.
	 * @param bool   $tax   Whether it is the tax map.
	 * @return string
	 */
	private static function value_text( $field, $v, $tax ) {
		if ( null === $v || '' === $v ) {
			return $tax ? __( 'Automatic', 'masterkasa' ) : '—';
		}
		if ( 'fiscalize' === $field ) {
			return (int) $v ? __( 'yes', 'masterkasa' ) : __( 'no', 'masterkasa' );
		}
		$maps = array(
			'means'          => self::means_labels(),
			'card_channel'   => self::channel_labels(),
			'money_received' => self::money_labels(),
		);
		return isset( $maps[ $field ][ $v ] ) ? $maps[ $field ][ $v ] : (string) $v;
	}

	/**
	 * Change line: "field: old → new; …".
	 *
	 * @param array<string,mixed> $diff Diff.
	 * @param bool                $tax  Whether it is the tax map.
	 * @return string
	 */
	private static function fields_text( array $diff, $tax ) {
		$labels = array(
			'fiscalize'      => __( 'Create a receipt', 'masterkasa' ),
			'means'          => __( 'On the receipt as', 'masterkasa' ),
			'means_name'     => __( 'Name on the receipt', 'masterkasa' ),
			'card_channel'   => __( 'Card payment', 'masterkasa' ),
			'money_received' => __( 'Money received', 'masterkasa' ),
		);
		$parts  = array();
		foreach ( $diff as $field => $change ) {
			$field   = (string) $field;
			$label   = $tax ? self::rate_label( $field ) : ( isset( $labels[ $field ] ) ? $labels[ $field ] : $field );
			$change  = is_array( $change ) ? $change : array();
			$parts[] = $label . ': ' . self::value_text( $field, isset( $change['from'] ) ? $change['from'] : null, $tax ) . ' → ' . self::value_text( $field, isset( $change['to'] ) ? $change['to'] : null, $tax );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Log line in words.
	 *
	 * @param object $e Event.
	 * @return string
	 */
	public static function journal_line( $e ) {
		$p = json_decode( (string) $e->payload, true );
		$p = is_array( $p ) ? $p : array();
		if ( 'payment_method.discovered' === $e->event ) {
			/* translators: %s: list of payment method IDs. */
			$line = sprintf( __( 'New methods found: %s', 'masterkasa' ), implode( ', ', isset( $p['gateways'] ) ? (array) $p['gateways'] : array() ) );
		} elseif ( 'tax_mapping.changed' === $e->event ) {
			/* translators: %s: changed fields. */
			$line = sprintf( __( 'Tax groups: %s', 'masterkasa' ), self::fields_text( isset( $p['diff'] ) ? (array) $p['diff'] : array(), true ) );
		} else {
			/* translators: 1: payment method ID, 2: changed fields. */
			$line = sprintf( __( '%1$s: %2$s', 'masterkasa' ), isset( $p['gateway'] ) ? (string) $p['gateway'] : '', self::fields_text( isset( $p['diff'] ) ? (array) $p['diff'] : array(), false ) );
		}
		if ( ! empty( $p['by'] ) ) {
			$user = get_userdata( (int) $p['by'] );
			/* translators: %s: user display name. */
			$line .= ' (' . sprintf( __( 'by %s', 'masterkasa' ), $user ? $user->display_name : '#' . (int) $p['by'] ) . ')';
		}
		return $line;
	}

	/**
	 * "Change log" section: the latest 20.
	 *
	 * @return void
	 */
	private static function render_journal() {
		$rows = array();
		foreach ( self::JOURNAL_EVENTS as $event ) {
			$rows = array_merge( $rows, Events::latest( $event, 20 ) );
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return (int) $b->id - (int) $a->id;
			}
		);
		$rows = array_slice( $rows, 0, 20 );
		echo '<h2>' . esc_html__( 'Change log', 'masterkasa' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No changes yet.', 'masterkasa' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped masterkasa-journal"><tbody>';
		foreach ( $rows as $e ) {
			echo '<tr><td class="masterkasa-col-date">' . esc_html( Page::date( $e->created_at ) ) . '</td><td>' . esc_html( self::journal_line( $e ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Saves the form.
	 *
	 * @param array<string,mixed> $post    Form data (after wp_unslash).
	 * @param int                 $user_id Who saved.
	 * @return void
	 */
	public static function save( array $post, $user_id ) {
		$patches = array();
		foreach ( isset( $post['methods'] ) && is_array( $post['methods'] ) ? $post['methods'] : array() as $gw => $fields ) {
			if ( is_array( $fields ) ) {
				$clean = array();
				foreach ( $fields as $k => $v ) {
					$clean[ sanitize_key( (string) $k ) ] = sanitize_text_field( is_scalar( $v ) ? (string) $v : '' );
				}
				$patches[ sanitize_text_field( (string) $gw ) ] = $clean;
			}
		}
		PaymentMethods::save( $patches, $user_id );

		$old = (array) Store::get( 'tax_letter_map' );
		$new = $old;
		if ( isset( $post['tax_map'] ) && is_array( $post['tax_map'] ) ) {
			$raw = array();
			foreach ( $post['tax_map'] as $rate => $letter ) {
				if ( is_scalar( $letter ) && '' !== (string) $letter ) {
					$raw[ (string) $rate ] = sanitize_text_field( (string) $letter );
				}
			}
			$new = TaxLetters::normalize_map( $raw );
		}
		$diff = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $k ) {
			$from = isset( $old[ $k ] ) ? $old[ $k ] : null;
			$to   = isset( $new[ $k ] ) ? $new[ $k ] : null;
			if ( $from !== $to ) {
				$diff[ $k ] = array(
					'from' => $from,
					'to'   => $to,
				);
			}
		}
		if ( $diff ) {
			Events::log(
				'tax_mapping.changed',
				array(
					'by'   => (int) $user_id,
					'diff' => $diff,
				)
			);
		}

		$fx     = isset( $post['fx_nbu'] ) && '1' === (string) $post['fx_nbu'];
		$uah    = 'UAH' === get_woocommerce_currency() || $fx;
		$fields = array(
			'fx_nbu'             => $fx,
			'mode'               => $uah && isset( $post['mode'] ) && 'AUTO' === $post['mode'] ? 'AUTO' : 'MANUAL',
			'auto_trigger'       => isset( $post['auto_trigger'] ) && in_array( $post['auto_trigger'], array( 'PAID', 'FULFILLED', 'PAID_OR_FULFILLED' ), true ) ? (string) $post['auto_trigger'] : 'PAID',
			'send_receipt_email' => isset( $post['send_receipt_email'] ) && '1' === (string) $post['send_receipt_email'],
			'link_in_emails'     => isset( $post['link_in_emails'] ) && '1' === (string) $post['link_in_emails'],
			'link_in_account'    => isset( $post['link_in_account'] ) && '1' === (string) $post['link_in_account'],
			'setup_mode_ack'     => true,
			'tax_letter_map'     => $new,
			'shipping_item_name' => Store::shipping_name( isset( $post['shipping_item_name'] ) && is_scalar( $post['shipping_item_name'] ) ? sanitize_text_field( (string) $post['shipping_item_name'] ) : '' ),
		);
		foreach ( Store::PRINT_FLAGS as $flag ) {
			$fields[ $flag ] = isset( $post[ $flag ] ) && '1' === (string) $post[ $flag ];
		}
		Store::update( $fields );
	}
}

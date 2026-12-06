<?php
/**
 * Product details on the receipt: UKTZED code, excisable goods kind, name for the receipt.
 *
 * Metas _masterkasa_uktzed, _masterkasa_excise_kind and _masterkasa_receipt_name on the product and each
 * variation; an empty variation field inherits the product value. The fields are in their own "Receipt
 * (MasterKasa)" tab of the product data, in variations, quick and bulk edit, and CSV columns.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Product;

use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/*
 * Saving of a product or variation, quick and bulk edit and CSV import are called by WooCommerce/WordPress
 * after checking their own nonce (WC_Admin_Meta_Boxes::save_meta_boxes, WC_AJAX::save_variations, inline-save,
 * bulk_edit_posts): the nonce is already verified here.
 */
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

/**
 * Product fields.
 */
final class Fields {

	/** Excisable goods kinds (the Kasa goodsType enum). */
	const GOODS_TYPES = array( 'alcohol', 'tobacco', 'fuel', 'excise_other' );

	/** Name length on the receipt. */
	const NAME_MAX = 256;

	/** The "no change" value in bulk edit. */
	const NO_CHANGE = '__keep';

	/** The "clear" value in bulk edit. */
	const CLEAR = '__clear';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_fields' ), 20, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
		add_action( 'woocommerce_product_quick_edit_end', array( __CLASS__, 'quick_edit_fields' ) );
		add_action( 'woocommerce_product_bulk_edit_end', array( __CLASS__, 'bulk_edit_fields' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( __CLASS__, 'save_quick_edit' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'save_bulk_edit' ) );
		add_action( 'add_inline_data', array( __CLASS__, 'inline_data' ), 10, 2 );
		add_filter( 'woocommerce_product_export_column_names', array( __CLASS__, 'csv_columns' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( __CLASS__, 'csv_columns' ) );
		foreach ( self::csv_keys() as $key => $meta ) {
			add_filter(
				'woocommerce_product_export_product_column_' . $key,
				static function ( $value, $product ) use ( $meta ) {
					unset( $value );
					return $product instanceof \WC_Product ? (string) $product->get_meta( $meta, true, 'edit' ) : '';
				},
				10,
				2
			);
		}
		add_filter( 'woocommerce_csv_product_import_mapping_options', array( __CLASS__, 'csv_columns' ) );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', array( __CLASS__, 'csv_default_mapping' ) );
		add_filter( 'woocommerce_product_import_pre_insert_product_object', array( __CLASS__, 'csv_import' ), 10, 2 );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( __CLASS__, 'export_uktzed' ) );
		add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'export_link_in_list' ) );
	}

	/** UKTZED codes export action (admin-post, GET with a nonce: read-only). */
	const EXPORT_ACTION = 'masterkasa_uktzed_export';

	/** Products per query during export. */
	const EXPORT_PAGE = 200;

	/**
	 * The "Download UKTZED codes (CSV)" link.
	 *
	 * @return string
	 */
	public static function export_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::EXPORT_ACTION ), self::EXPORT_ACTION );
	}

	/**
	 * Export button above the product list (inside the list form, hence a link and not a form).
	 *
	 * @param string $which top | bottom.
	 * @return void
	 */
	public static function export_link_in_list( $which ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'top' !== $which || ! $screen || 'edit-product' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="alignleft actions"><a class="button" href="' . esc_url( self::export_url() ) . '">' . esc_html__( 'Download UKTZED codes (CSV)', 'masterkasa' ) . '</a></div>';
	}

	/**
	 * CSV for editing codes in a spreadsheet and loading them back with the standard WooCommerce import (Products
	 * → Import, "Update existing products"): the headers and column format are those of the WooCommerce export,
	 * and the code column is the same as in that export ("MasterKasa: UKTZED code"). Variations are separate rows.
	 *
	 * @return void
	 */
	public static function export_uktzed() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'masterkasa' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::EXPORT_ACTION );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=masterkasa-uktzed-' . gmdate( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		echo "\xEF\xBB\xBF"; // BOM: makes Excel read UTF-8.
		$labels = self::csv_columns( array() );
		self::put_csv(
			$out,
			array(
				__( 'ID', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce export header, recognized by the WooCommerce import.
				__( 'Type', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- same as above.
				__( 'SKU', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- same as above.
				__( 'Name', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- same as above.
				__( 'Parent', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- same as above.
				$labels['masterkasa_uktzed'],
			)
		);
		$page = 1;
		do {
			$products = wc_get_products(
				array(
					'status'  => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'type'    => array_diff( array_keys( wc_get_product_types() ), array( 'variation' ) ),
					'limit'   => self::EXPORT_PAGE,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			foreach ( (array) $products as $product ) {
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				self::put_csv( $out, self::export_row( $product ) );
				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $child_id ) {
						$child = wc_get_product( $child_id );
						if ( $child instanceof \WC_Product ) {
							self::put_csv( $out, self::export_row( $child ) );
						}
					}
				}
			}
			++$page;
			$full = is_array( $products ) && self::EXPORT_PAGE === count( $products );
		} while ( $full );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.
		exit;
	}

	/**
	 * Export row: ID, type, SKU, name, parent (id:N, as in the WooCommerce export), code.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array<int,string>
	 */
	private static function export_row( $product ) {
		$parent = (int) $product->get_parent_id();
		return array(
			(string) $product->get_id(),
			(string) $product->get_type(),
			(string) $product->get_sku( 'edit' ),
			(string) $product->get_name( 'edit' ),
			$parent ? 'id:' . $parent : '',
			(string) $product->get_meta( Options::PRODUCT_META_UKTZED, true, 'edit' ),
		);
	}

	/**
	 * CSV row; values a spreadsheet would take for a formula are escaped with an apostrophe (as in the WooCommerce
	 * export).
	 *
	 * @param resource          $out Stream.
	 * @param array<int,string> $row Values.
	 * @return void
	 */
	private static function put_csv( $out, array $row ) {
		fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $row ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- php://output stream.
	}

	/**
	 * Protection against spreadsheet formulas: a leading =, +, -, @, tab or carriage return.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}

	// ── Pure functions ─────────────────────────────────────────────────────

	/**
	 * UKTZED code for saving: without spaces and dots; 4, 6, 8 or 10 digits; empty gives ''.
	 *
	 * @param mixed $value Input.
	 * @return string|null Normalized code, '' if empty, null if the code is invalid.
	 */
	public static function normalize_uktzed_input( $value ) {
		$v = preg_replace( '/[\s.]+/u', '', is_scalar( $value ) ? (string) $value : '' );
		if ( '' === $v ) {
			return '';
		}
		return 1 === preg_match( '/^(\d{4}|\d{6}|\d{8}|\d{10})$/', (string) $v ) ? (string) $v : null;
	}

	/**
	 * UKTZED code on reading: digits only, length 4, 6, 8 or 10, otherwise null.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	public static function normalize_uktzed( $value ) {
		$digits = (string) preg_replace( '/\D/', '', is_scalar( $value ) ? (string) $value : '' );
		return in_array( strlen( $digits ), array( 4, 6, 8, 10 ), true ) ? $digits : null;
	}

	/**
	 * A spreadsheet (Excel) strips the leading zero of a code stored as a number: 0101210000 → 101210000. A
	 * UKTZED code has 4, 6, 8 or 10 digits, so an odd number of digits (3, 5, 7, 9) means a lost zero, which is
	 * restored.
	 *
	 * @param mixed $value Value from the CSV.
	 * @return string
	 */
	public static function restore_leading_zero( $value ) {
		$v = preg_replace( '/[\s.]+/u', '', is_scalar( $value ) ? (string) $value : '' );
		return 1 === preg_match( '/^(\d{3}|\d{5}|\d{7}|\d{9})$/', (string) $v ) ? '0' . $v : (string) $v;
	}

	/**
	 * Excisable goods kind.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	public static function normalize_goods_type( $value ) {
		$v = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
		return in_array( $v, self::GOODS_TYPES, true ) ? $v : null;
	}

	/**
	 * Name on the receipt: a Ukrainian translation that differs from the name gives "uk (base)"; no longer than
	 * 256, truncated with "…".
	 *
	 * @param string      $title    Product name.
	 * @param string|null $title_uk Ukrainian name.
	 * @return string
	 */
	public static function receipt_name( $title, $title_uk = null ) {
		$base = trim( (string) $title );
		$uk   = null === $title_uk ? '' : trim( (string) $title_uk );
		$name = ( '' !== $uk && mb_strtolower( $uk ) !== mb_strtolower( $base ) ) ? $uk . ' (' . $base . ')' : ( '' !== $uk ? $uk : $base );
		return self::truncate( $name );
	}

	/**
	 * Truncates to 256 with "…".
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function truncate( $name ) {
		return mb_strlen( $name ) > self::NAME_MAX ? mb_substr( $name, 0, self::NAME_MAX - 1 ) . '…' : $name;
	}

	/**
	 * Kind labels.
	 *
	 * @return array<string,string>
	 */
	public static function goods_type_labels() {
		return array(
			'alcohol'      => __( 'Alcoholic beverages', 'masterkasa' ),
			'tobacco'      => __( 'Tobacco products', 'masterkasa' ),
			'fuel'         => __( 'Fuel', 'masterkasa' ),
			'excise_other' => __( 'Other excisable goods', 'masterkasa' ),
		);
	}

	// ── Reading for the pipeline ───────────────────────────────────────────

	/**
	 * Item details: a variation inherits empty fields from the product.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param string|null $title   Name from the order line (the product name by default).
	 * @return array{uktzed:?string,goods_type:?string,receipt_name:string}
	 */
	public static function for_item( $product, $title = null ) {
		$parent = null;
		if ( $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$parent = $parent instanceof \WC_Product ? $parent : null;
		}
		$own    = static function ( $p, $key ) {
			return $p ? trim( (string) $p->get_meta( $key, true, 'edit' ) ) : '';
		};
		$uktzed = self::normalize_uktzed( $own( $product, Options::PRODUCT_META_UKTZED ) );
		if ( null === $uktzed ) {
			$uktzed = self::normalize_uktzed( $own( $parent, Options::PRODUCT_META_UKTZED ) );
		}
		$kind = self::normalize_goods_type( $own( $product, Options::PRODUCT_META_EXCISE_KIND ) );
		if ( null === $kind ) {
			$kind = self::normalize_goods_type( $own( $parent, Options::PRODUCT_META_EXCISE_KIND ) );
		}
		$name = $own( $product, Options::PRODUCT_META_RECEIPT_NAME );
		if ( '' === $name && $parent ) {
			$name = $own( $parent, Options::PRODUCT_META_RECEIPT_NAME );
		}
		$name = '' !== $name ? self::truncate( $name ) : self::receipt_name( null !== $title ? (string) $title : $product->get_name(), self::uk_title( $product ) );
		return array(
			'uktzed'       => $uktzed,
			'goods_type'   => $kind,
			'receipt_name' => $name,
		);
	}

	/**
	 * Ukrainian product name through WPML or Polylang (no hard dependency).
	 *
	 * @param \WC_Product $product Product.
	 * @return string|null
	 */
	public static function uk_title( $product ) {
		$id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$other = null;
		if ( function_exists( 'pll_get_post' ) ) {
			$other = pll_get_post( $id, 'uk' );
		} elseif ( has_filter( 'wpml_object_id' ) ) {
			/**
			 * WPML filter (not our hook): id of the post translation to uk; false means the untranslated post is not
			 * returned.
			 *
			 * @since 0.4.0
			 */
			$other = apply_filters( 'wpml_object_id', $id, 'product', false, 'uk' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a WPML API call, not our own hook.
		}
		if ( ! $other || (int) $other === (int) $id ) {
			return null;
		}
		$title = get_the_title( (int) $other );
		return '' !== $title ? wp_specialchars_decode( $title, ENT_QUOTES ) : null;
	}

	// ── Product data ───────────────────────────────────────────────────────

	/**
	 * The "Receipt (MasterKasa)" tab in the product data.
	 *
	 * @param array<string,array<string,mixed>> $tabs Tabs.
	 * @return array<string,array<string,mixed>>
	 */
	public static function tab( $tabs ) {
		$tabs['masterkasa'] = array(
			'label'    => __( 'Receipt (MasterKasa)', 'masterkasa' ),
			'target'   => 'masterkasa_product_data',
			'class'    => array(),
			'priority' => 80,
		);
		return $tabs;
	}

	/**
	 * Fields of the product tab.
	 *
	 * @return void
	 */
	public static function panel() {
		global $product_object;
		$p = $product_object instanceof \WC_Product ? $product_object : null;
		echo '<div id="masterkasa_product_data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => Options::PRODUCT_META_UKTZED,
				'label'       => __( 'UKTZED code', 'masterkasa' ),
				'value'       => $p ? (string) $p->get_meta( Options::PRODUCT_META_UKTZED, true, 'edit' ) : '',
				'desc_tip'    => true,
				'description' => __( 'Product subcategory code by UKTZED: 4, 6, 8 or 10 digits. Excisable goods need all 10 digits.', 'masterkasa' ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'          => Options::PRODUCT_META_EXCISE_KIND,
				'label'       => __( 'Excisable goods kind', 'masterkasa' ),
				'value'       => $p ? (string) $p->get_meta( Options::PRODUCT_META_EXCISE_KIND, true, 'edit' ) : '',
				'options'     => array( '' => __( 'Not excisable', 'masterkasa' ) ) + self::goods_type_labels(),
				'desc_tip'    => true,
				'description' => __( 'Only for excisable goods: alcohol, tobacco, fuel. For alcohol, excise stamps are entered for each receipt.', 'masterkasa' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Options::PRODUCT_META_RECEIPT_NAME,
				'label'             => __( 'Name on the receipt', 'masterkasa' ),
				'value'             => $p ? (string) $p->get_meta( Options::PRODUCT_META_RECEIPT_NAME, true, 'edit' ) : '',
				'desc_tip'          => true,
				'description'       => __( 'Leave empty to print the product name (with its Ukrainian translation, if WPML or Polylang has one). Up to 256 characters.', 'masterkasa' ),
				'custom_attributes' => array( 'maxlength' => (string) self::NAME_MAX ),
			)
		);
		echo '</div></div>';
	}

	/**
	 * Values from the form: code (validated), kind, name.
	 *
	 * @param mixed  $uktzed Code input.
	 * @param mixed  $kind   Kind input.
	 * @param mixed  $name   Name input.
	 * @param string $label  What is being saved (for the error text).
	 * @return array<string,string> Meta → value; the code is left out if invalid.
	 */
	private static function values( $uktzed, $kind, $name, $label ) {
		$out  = array();
		$code = self::normalize_uktzed_input( is_string( $uktzed ) ? $uktzed : '' );
		if ( null === $code ) {
			if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
				/* translators: %s: product or variation name. */
				\WC_Admin_Meta_Boxes::add_error( sprintf( __( 'MasterKasa: the UKTZED code of «%s» is not saved — it must have 4, 6, 8 or 10 digits.', 'masterkasa' ), $label ) );
			}
		} else {
			$out[ Options::PRODUCT_META_UKTZED ] = $code;
		}
		$k                                        = is_string( $kind ) ? sanitize_key( wp_unslash( $kind ) ) : '';
		$out[ Options::PRODUCT_META_EXCISE_KIND ] = (string) self::normalize_goods_type( $k );
		$out[ Options::PRODUCT_META_RECEIPT_NAME ] = self::truncate( sanitize_text_field( is_string( $name ) ? $name : '' ) );
		return $out;
	}

	/**
	 * Writes metas (an empty value deletes the meta).
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string,string> $values  Meta → value.
	 * @return void
	 */
	private static function apply( $product, array $values ) {
		foreach ( $values as $key => $value ) {
			if ( '' === $value ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, $value );
			}
		}
	}

	/**
	 * Saves the product (WC saves the object itself after the hook).
	 *
	 * @param \WC_Product $product Product.
	 * @return void
	 */
	public static function save_product( $product ) {
		if ( ! isset( $_POST[ Options::PRODUCT_META_UKTZED ] ) && ! isset( $_POST[ Options::PRODUCT_META_EXCISE_KIND ] ) ) {
			return;
		}
		self::apply(
			$product,
			self::values(
				isset( $_POST[ Options::PRODUCT_META_UKTZED ] ) ? sanitize_text_field( wp_unslash( $_POST[ Options::PRODUCT_META_UKTZED ] ) ) : '',
				isset( $_POST[ Options::PRODUCT_META_EXCISE_KIND ] ) ? sanitize_text_field( wp_unslash( $_POST[ Options::PRODUCT_META_EXCISE_KIND ] ) ) : '',
				isset( $_POST[ Options::PRODUCT_META_RECEIPT_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ Options::PRODUCT_META_RECEIPT_NAME ] ) ) : '',
				$product->get_name()
			)
		);
	}

	/**
	 * Variation fields: an empty value inherits the product (the placeholder is the product value).
	 *
	 * @param int      $loop           Variation number.
	 * @param mixed    $variation_data Data.
	 * @param \WP_Post $variation      Variation.
	 * @return void
	 */
	public static function variation_fields( $loop, $variation_data, $variation ) {
		unset( $variation_data );
		$v = wc_get_product( $variation->ID );
		if ( ! $v ) {
			return;
		}
		$parent      = wc_get_product( $v->get_parent_id() );
		$inherit     = static function ( $key ) use ( $parent ) {
			$value = $parent ? (string) $parent->get_meta( $key, true, 'edit' ) : '';
			/* translators: %s: value inherited from the product. */
			return '' !== $value ? sprintf( __( 'From the product: %s', 'masterkasa' ), $value ) : __( 'From the product: empty', 'masterkasa' );
		};
		$kind_parent = $parent ? (string) $parent->get_meta( Options::PRODUCT_META_EXCISE_KIND, true, 'edit' ) : '';
		$labels      = self::goods_type_labels();
		echo '<div class="masterkasa-variation">';
		woocommerce_wp_text_input(
			array(
				'id'            => Options::PRODUCT_META_UKTZED . '_' . $loop,
				'name'          => Options::PRODUCT_META_UKTZED . '[' . $loop . ']',
				'label'         => __( 'UKTZED code (MasterKasa)', 'masterkasa' ),
				'value'         => (string) $v->get_meta( Options::PRODUCT_META_UKTZED, true, 'edit' ),
				'placeholder'   => $inherit( Options::PRODUCT_META_UKTZED ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_select(
			array(
				'id'            => Options::PRODUCT_META_EXCISE_KIND . '_' . $loop,
				'name'          => Options::PRODUCT_META_EXCISE_KIND . '[' . $loop . ']',
				'label'         => __( 'Excisable goods kind (MasterKasa)', 'masterkasa' ),
				'value'         => (string) $v->get_meta( Options::PRODUCT_META_EXCISE_KIND, true, 'edit' ),
				/* translators: %s: kind inherited from the product. */
				'options'       => array( '' => sprintf( __( 'As the product: %s', 'masterkasa' ), isset( $labels[ $kind_parent ] ) ? $labels[ $kind_parent ] : __( 'not excisable', 'masterkasa' ) ) ) + $labels,
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Options::PRODUCT_META_RECEIPT_NAME . '_' . $loop,
				'name'              => Options::PRODUCT_META_RECEIPT_NAME . '[' . $loop . ']',
				'label'             => __( 'Name on the receipt (MasterKasa)', 'masterkasa' ),
				'value'             => (string) $v->get_meta( Options::PRODUCT_META_RECEIPT_NAME, true, 'edit' ),
				'placeholder'       => $inherit( Options::PRODUCT_META_RECEIPT_NAME ),
				'wrapper_class'     => 'form-row form-row-full',
				'custom_attributes' => array( 'maxlength' => (string) self::NAME_MAX ),
			)
		);
		echo '</div>';
	}

	/**
	 * Saves the variation.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param int                   $i         Index in the form.
	 * @return void
	 */
	public static function save_variation( $variation, $i ) {
		if ( ! isset( $_POST[ Options::PRODUCT_META_UKTZED ][ $i ] ) ) {
			return;
		}
		$get = static function ( $key ) use ( $i ) {
			return isset( $_POST[ $key ][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ][ $i ] ) ) : '';
		};
		self::apply( $variation, self::values( $get( Options::PRODUCT_META_UKTZED ), $get( Options::PRODUCT_META_EXCISE_KIND ), $get( Options::PRODUCT_META_RECEIPT_NAME ), $variation->get_name() ) );
	}

	// ── Product lists ──────────────────────────────────────────────────────

	/**
	 * Hidden row data for quick edit (admin.js puts them into the fields).
	 *
	 * @param \WP_Post $post             Post.
	 * @param mixed    $post_type_object Type.
	 * @return void
	 */
	public static function inline_data( $post, $post_type_object ) {
		unset( $post_type_object );
		if ( 'product' !== $post->post_type ) {
			return;
		}
		$p = wc_get_product( $post->ID );
		if ( ! $p ) {
			return;
		}
		foreach ( array( Options::PRODUCT_META_UKTZED, Options::PRODUCT_META_EXCISE_KIND ) as $key ) {
			echo '<div class="' . esc_attr( 'masterkasa' . $key ) . '">' . esc_html( (string) $p->get_meta( $key, true, 'edit' ) ) . '</div>';
		}
	}

	/**
	 * Quick edit fields.
	 *
	 * @return void
	 */
	public static function quick_edit_fields() {
		echo '<br class="clear"><div class="inline-edit-group masterkasa-quick-edit">';
		echo '<label class="alignleft"><span class="title">' . esc_html__( 'UKTZED', 'masterkasa' ) . '</span><span class="input-text-wrap"><input type="text" name="' . esc_attr( Options::PRODUCT_META_UKTZED ) . '" class="text" value=""></span></label>';
		echo '<label class="alignleft"><span class="title">' . esc_html__( 'Excise', 'masterkasa' ) . '</span><span class="input-text-wrap"><select name="' . esc_attr( Options::PRODUCT_META_EXCISE_KIND ) . '"><option value="">' . esc_html__( 'Not excisable', 'masterkasa' ) . '</option>';
		foreach ( self::goods_type_labels() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></label></div>';
	}

	/**
	 * Bulk edit fields: "No change" by default.
	 *
	 * @return void
	 */
	public static function bulk_edit_fields() {
		echo '<div class="inline-edit-group masterkasa-bulk-edit">';
		echo '<label class="alignleft"><span class="title">' . esc_html__( 'UKTZED', 'masterkasa' ) . '</span><span class="input-text-wrap"><input type="text" name="' . esc_attr( Options::PRODUCT_META_UKTZED ) . '" class="text" value="" placeholder="' . esc_attr__( '— No change —', 'masterkasa' ) . '"></span></label>';
		echo '<label class="alignleft"><span class="title">' . esc_html__( 'Excise', 'masterkasa' ) . '</span><span class="input-text-wrap"><select name="' . esc_attr( Options::PRODUCT_META_EXCISE_KIND ) . '"><option value="' . esc_attr( self::NO_CHANGE ) . '">' . esc_html__( '— No change —', 'masterkasa' ) . '</option><option value="' . esc_attr( self::CLEAR ) . '">' . esc_html__( 'Not excisable', 'masterkasa' ) . '</option>';
		foreach ( self::goods_type_labels() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></label></div>';
	}

	/**
	 * Saves quick edit (the name is not edited there).
	 *
	 * @param \WC_Product $product Product.
	 * @return void
	 */
	public static function save_quick_edit( $product ) {
		if ( ! isset( $_REQUEST[ Options::PRODUCT_META_UKTZED ] ) ) {
			return;
		}
		$values = self::values(
			sanitize_text_field( wp_unslash( $_REQUEST[ Options::PRODUCT_META_UKTZED ] ) ),
			isset( $_REQUEST[ Options::PRODUCT_META_EXCISE_KIND ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ Options::PRODUCT_META_EXCISE_KIND ] ) ) : '',
			'',
			$product->get_name()
		);
		unset( $values[ Options::PRODUCT_META_RECEIPT_NAME ] );
		self::apply( $product, $values );
		$product->save();
	}

	/**
	 * Saves bulk edit: an empty code and "No change" change nothing.
	 *
	 * @param \WC_Product $product Product.
	 * @return void
	 */
	public static function save_bulk_edit( $product ) {
		$code  = isset( $_REQUEST[ Options::PRODUCT_META_UKTZED ] ) ? self::normalize_uktzed_input( sanitize_text_field( wp_unslash( $_REQUEST[ Options::PRODUCT_META_UKTZED ] ) ) ) : '';
		$kind  = isset( $_REQUEST[ Options::PRODUCT_META_EXCISE_KIND ] ) ? sanitize_key( wp_unslash( $_REQUEST[ Options::PRODUCT_META_EXCISE_KIND ] ) ) : self::NO_CHANGE;
		$dirty = false;
		if ( is_string( $code ) && '' !== $code ) {
			$product->update_meta_data( Options::PRODUCT_META_UKTZED, $code );
			$dirty = true;
		}
		if ( self::CLEAR === $kind ) {
			$product->delete_meta_data( Options::PRODUCT_META_EXCISE_KIND );
			$dirty = true;
		} elseif ( null !== self::normalize_goods_type( $kind ) ) {
			$product->update_meta_data( Options::PRODUCT_META_EXCISE_KIND, $kind );
			$dirty = true;
		}
		if ( $dirty ) {
			$product->save();
		}
	}

	// ── CSV ────────────────────────────────────────────────────────────────

	/**
	 * CSV columns: column key → meta.
	 *
	 * @return array<string,string>
	 */
	public static function csv_keys() {
		return array(
			'masterkasa_uktzed'       => Options::PRODUCT_META_UKTZED,
			'masterkasa_excise_kind'  => Options::PRODUCT_META_EXCISE_KIND,
			'masterkasa_receipt_name' => Options::PRODUCT_META_RECEIPT_NAME,
		);
	}

	/**
	 * CSV column labels (export and import mapping options).
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public static function csv_columns( $columns ) {
		$columns['masterkasa_uktzed']       = __( 'MasterKasa: UKTZED code', 'masterkasa' );
		$columns['masterkasa_excise_kind']  = __( 'MasterKasa: excisable goods kind', 'masterkasa' );
		$columns['masterkasa_receipt_name'] = __( 'MasterKasa: name on the receipt', 'masterkasa' );
		return $columns;
	}

	/**
	 * Automatic import mapping by the export column header.
	 *
	 * @param array<string,string> $columns Header → key.
	 * @return array<string,string>
	 */
	public static function csv_default_mapping( $columns ) {
		foreach ( self::csv_columns( array() ) as $key => $label ) {
			$columns[ $label ] = $key;
		}
		return $columns;
	}

	/**
	 * Import: an invalid UKTZED code and an unknown kind are skipped.
	 *
	 * @param mixed $product Product (WC_Product).
	 * @param mixed $data    CSV row after mapping.
	 * @return mixed
	 */
	public static function csv_import( $product, $data ) {
		if ( ! $product instanceof \WC_Product || ! is_array( $data ) ) {
			return $product;
		}
		if ( isset( $data['masterkasa_uktzed'] ) ) {
			$code = self::normalize_uktzed_input( self::restore_leading_zero( $data['masterkasa_uktzed'] ) );
			if ( null !== $code ) {
				self::apply( $product, array( Options::PRODUCT_META_UKTZED => $code ) );
			}
		}
		if ( isset( $data['masterkasa_excise_kind'] ) ) {
			self::apply( $product, array( Options::PRODUCT_META_EXCISE_KIND => (string) self::normalize_goods_type( $data['masterkasa_excise_kind'] ) ) );
		}
		if ( isset( $data['masterkasa_receipt_name'] ) ) {
			self::apply( $product, array( Options::PRODUCT_META_RECEIPT_NAME => self::truncate( sanitize_text_field( (string) $data['masterkasa_receipt_name'] ) ) ) );
		}
		return $product;
	}
}

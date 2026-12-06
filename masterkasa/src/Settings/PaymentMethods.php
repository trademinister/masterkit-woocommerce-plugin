<?php
/**
 * Payment methods: WooCommerce gateways → means of payment on the receipt.
 *
 * The list holds all installed gateways, not only those seen in orders,
 * with the column for when the money is received
 * (money_received: payment | completed).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Settings;

use MasterKasa\Events;
use MasterKasa\Install\Schema;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table: WordPress has no API for it. The name is a Schema constant through %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * List, suggestions, saving.
 */
final class PaymentMethods {

	/** Means of payment, in the order of the list on the screen. */
	const MEANS = array( 'card', 'cash', 'other_cashless', 'certificate', 'account_transfer' );

	/** When the money counts as received: on payment or on order completion. */
	const MONEY_RECEIVED = array( 'payment', 'completed' );

	/** Length of the means name on the receipt. */
	const MEANS_NAME_MAX = 128;

	/** Fields whose changes are written to the log. */
	const DIFF_FIELDS = array( 'fiscalize', 'means', 'means_name', 'card_channel', 'money_received' );

	/**
	 * Rules by gateway name, the first match wins. Names follow the Kasa means of payment table.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function rules() {
		return array(
			array(
				'test'       => '/nova\s*pay|нова\s*пошт|nova\s*poshta|novaposhta/iu',
				'means'      => 'other_cashless',
				'means_name' => 'ПЛАТІЖ NOVAPAY',
			),
			array(
				'test'       => '/укрпошт|ukrposhta|ukrpost/iu',
				'means'      => 'other_cashless',
				'means_name' => 'НАКЛАДЕНИЙ ПЛАТІЖ УКРПОШТА',
			),
			array(
				'test'       => '/частин|розстроч|paypart|instalment|installment|oplata\s*chastyn|pay\s*later/iu',
				'means'      => 'other_cashless',
				'means_name' => 'ПЕРЕКАЗ БАНКІВСЬКОЇ УСТАНОВИ',
			),
			array(
				'test'  => '/gift[_\s-]?card|сертифікат|certificate/iu',
				'means' => 'certificate',
			),
			array(
				'test'  => '/iban|bank\s*(deposit|transfer)|переказ|рахун|invoice|wire/iu',
				'means' => 'account_transfer',
			),
			// A generic "Cash on Delivery" in Ukraine is mostly Nova Poshta cash on delivery.
			array(
				'test'       => '/\bcod\b|cash\s*on\s*delivery|наложен|накладен|при\s*отриман/iu',
				'means'      => 'other_cashless',
				'means_name' => 'ПЛАТІЖ NOVAPAY',
			),
			array(
				'test'  => '/cash|готів|налич/iu',
				'means' => 'cash',
			),
			array(
				'test'    => '/\bpos\b|terminal|термінал/iu',
				'means'   => 'card',
				'channel' => 'pos',
			),
		);
	}

	/**
	 * Suggestions by WooCommerce gateway id, checked before the rules().
	 *
	 * @param string $id Gateway id.
	 * @return array<string,string>|null
	 */
	private static function woo_rule( $id ) {
		$id = strtolower( $id );
		if ( 'cod' === $id ) {
			// Like the general COD rule: in Ukraine it is a NovaPay cash on delivery payment. The money comes on completion.
			return array(
				'means'          => 'other_cashless',
				'means_name'     => 'ПЛАТІЖ NOVAPAY',
				'money_received' => 'completed',
			);
		}
		if ( 'bacs' === $id ) {
			return array( 'means' => 'account_transfer' );
		}
		if ( 1 === preg_match( '/liqpay|wayforpay|mono|fondy|portmone/', $id ) ) {
			return array(
				'means'   => 'card',
				'channel' => 'online',
			);
		}
		return null;
	}

	/**
	 * Suggestion for a new gateway: WooCommerce id table → rules by id → rules by name.
	 * Only the gift certificate is enabled: handing over goods
	 * for a certificate is a settlement operation, the DPS requires a receipt.
	 *
	 * @param string $id    Gateway id.
	 * @param string $title Gateway name.
	 * @return array{fiscalize:int,means:string,means_name:?string,card_channel:?string,money_received:string}
	 */
	public static function suggest( $id, $title = '' ) {
		$rule = self::woo_rule( (string) $id );
		if ( null === $rule ) {
			foreach ( array( (string) $id, (string) $title ) as $name ) {
				foreach ( self::rules() as $r ) {
					if ( '' !== trim( $name ) && 1 === preg_match( $r['test'], trim( $name ) ) ) {
						$rule = $r;
						break 2;
					}
				}
			}
		}
		if ( null === $rule ) {
			return array(
				'fiscalize'      => 0,
				'means'          => 'card',
				'means_name'     => null,
				'card_channel'   => 'online',
				'money_received' => 'payment',
			);
		}
		$means = $rule['means'];
		return array(
			'fiscalize'      => 'certificate' === $means ? 1 : 0,
			'means'          => $means,
			'means_name'     => isset( $rule['means_name'] ) ? $rule['means_name'] : null,
			'card_channel'   => 'card' === $means ? ( isset( $rule['channel'] ) ? $rule['channel'] : 'online' ) : null,
			'money_received' => isset( $rule['money_received'] ) ? $rule['money_received'] : 'payment',
		);
	}

	/**
	 * Sanitize an edit: an unknown means → card;
	 * the channel only for card; the name only for other_cashless, in upper case, ≤128.
	 *
	 * @param array<string,mixed> $patch fiscalize, means, means_name, card_channel, money_received.
	 * @return array{fiscalize:int,means:string,means_name:?string,card_channel:?string,money_received:string}
	 */
	public static function sanitize( array $patch ) {
		$means   = isset( $patch['means'] ) && in_array( $patch['means'], self::MEANS, true ) ? (string) $patch['means'] : 'card';
		$channel = 'card' === $means ? ( isset( $patch['card_channel'] ) && 'pos' === $patch['card_channel'] ? 'pos' : 'online' ) : null;
		$name    = null;
		if ( 'other_cashless' === $means ) {
			$name = mb_substr( mb_strtoupper( trim( isset( $patch['means_name'] ) ? (string) $patch['means_name'] : '' ) ), 0, self::MEANS_NAME_MAX );
			$name = '' === $name ? null : $name;
		}
		return array(
			'fiscalize'      => ! empty( $patch['fiscalize'] ) ? 1 : 0,
			'means'          => $means,
			'means_name'     => $name,
			'card_channel'   => $channel,
			'money_received' => isset( $patch['money_received'] ) && in_array( $patch['money_received'], self::MONEY_RECEIVED, true ) ? (string) $patch['money_received'] : 'payment',
		);
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, 'payment_methods' );
	}

	/**
	 * Installed WooCommerce gateways: id → name.
	 *
	 * @return array<string,string>
	 */
	public static function installed() {
		$out = array();
		if ( ! function_exists( 'WC' ) ) {
			return $out;
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( is_object( $gateway ) && ! empty( $gateway->id ) ) {
				$title                        = method_exists( $gateway, 'get_method_title' ) ? (string) $gateway->get_method_title() : '';
				$out[ (string) $gateway->id ] = wp_strip_all_tags( '' !== $title ? $title : (string) $gateway->get_title() );
			}
		}
		return $out;
	}

	/**
	 * Add new gateways (disabled and not reviewed); only those actually created go to the log.
	 * Also used for a gateway from an order that is not among the installed ones.
	 *
	 * @param array<string,string> $gateways Id → name.
	 * @return string[] Created ids.
	 */
	public static function discover( array $gateways ) {
		global $wpdb;
		$created = array();
		$now     = gmdate( 'Y-m-d H:i:s' );
		foreach ( $gateways as $id => $title ) {
			$id = mb_substr( trim( (string) $id ), 0, 100 );
			if ( '' === $id ) {
				continue;
			}
			$s = self::suggest( $id, (string) $title );
			// INSERT IGNORE on UNIQUE gateway: two parallel requests create no duplicate and do not double the log.
			$n = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (gateway, fiscalize, means, means_name, card_channel, money_received, acknowledged, created_at, updated_at) VALUES (%s, %d, %s, %s, %s, %s, 0, %s, %s)',
					self::table(),
					$id,
					$s['fiscalize'],
					$s['means'],
					(string) $s['means_name'],
					(string) $s['card_channel'],
					$s['money_received'],
					$now,
					$now
				)
			);
			if ( $n ) {
				// %s cannot do NULL: empty strings become NULL in a separate query.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET means_name = NULLIF(means_name, ''), card_channel = NULLIF(card_channel, '') WHERE gateway = %s", self::table(), $id ) );
				$created[] = $id;
			}
		}
		if ( $created ) {
			Events::log( 'payment_method.discovered', array( 'gateways' => $created ) );
		}
		return $created;
	}

	/**
	 * Sync with the installed WooCommerce gateways (a WC call, not Kasa).
	 *
	 * @return string[] Created ids.
	 */
	public static function sync_installed() {
		return self::discover( self::installed() );
	}

	/**
	 * All methods in the order they were found.
	 *
	 * @return array<int,object>
	 */
	public static function all() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', self::table() ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Method by gateway id.
	 *
	 * @param string $gateway Gateway id.
	 * @return object|null
	 */
	public static function get( $gateway ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE gateway = %s', self::table(), (string) $gateway ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Methods not reviewed yet (the new payment methods banner), up to 10.
	 *
	 * @return string[]
	 */
	public static function unacknowledged() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT gateway FROM %i WHERE acknowledged = %d ORDER BY id LIMIT 10', self::table(), 0 ) );
		return is_array( $ids ) ? array_map( 'strval', $ids ) : array();
	}

	/**
	 * Save the edits: up to 100, an unknown gateway is skipped, every
	 * shown row becomes reviewed; only a non-empty diff goes to the log.
	 *
	 * @param array<string,mixed> $patches Gateway id → fields.
	 * @param int                 $user_id Who saved.
	 * @return int How many were changed.
	 */
	public static function save( array $patches, $user_id ) {
		global $wpdb;
		$changed = 0;
		foreach ( array_slice( $patches, 0, 100, true ) as $gateway => $patch ) {
			$row = self::get( (string) $gateway );
			if ( ! $row || ! is_array( $patch ) ) {
				continue;
			}
			$next = self::sanitize( $patch );
			$diff = array();
			foreach ( self::DIFF_FIELDS as $f ) {
				$from = 'fiscalize' === $f ? (int) $row->$f : ( null === $row->$f ? null : (string) $row->$f );
				if ( $from !== $next[ $f ] ) {
					$diff[ $f ] = array(
						'from' => $from,
						'to'   => $next[ $f ],
					);
				}
			}
			if ( ! $diff && (int) $row->acknowledged ) {
				continue;
			}
			$wpdb->update(
				self::table(),
				$next + array(
					'acknowledged' => 1,
					'updated_by'   => (int) $user_id,
					'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => (int) $row->id )
			);
			if ( $diff ) {
				++$changed;
				Events::log(
					'payment_method.changed',
					array(
						'gateway' => (string) $gateway,
						'by'      => (int) $user_id,
						'diff'    => $diff,
					)
				);
			}
		}
		return $changed;
	}
}

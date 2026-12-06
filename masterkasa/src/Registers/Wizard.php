<?php
/**
 * DPS applications: key notice J/F1391105, 20-OPP (trade point), 1-PRRO (register),
 * 5-PRRO (cashier or seal): submission, polling for DPS receipts, the email with the result.
 * Kasa signs them itself with the stored key (signWith), no browser is needed.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Registers;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Mail\Outbox;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * New fiscal register wizard.
 */
final class Wizard {

	/** Wizard steps. */
	const STEPS = array( 'notice', 'point', 'register', 'signer' );
	/** Application paths. */
	const FORM_PATH = array(
		'TRADE_POINT'       => '/v1/trade-points',
		'TRADE_POINT_CLOSE' => '/v1/trade-point-requests',
		'REGISTRATION'      => '/v1/registrations',
		'SIGNER'            => '/v1/signer-registrations',
		'KEP_NOTICE'        => '/v1/kep-notices',
	);
	/** Polling: 1 min, 5 min, 15 min, then every 15. */
	const FORM_BACKOFF = array( 60, 300, 900 );
	/** Do not poll longer than a day. */
	const FORM_MAX_AGE = 86400;
	/** Statuses in flight. */
	const IN_FLIGHT = array( 'confirmed', 'submitted', 'accepted', 'sent' );
	/** Final statuses. */
	const FINAL = array( 'registered', 'rejected', 'closed' );
	/** Application names in the email are in Ukrainian: that is how the DPS calls them. */
	const FORM_TITLE = array(
		'TRADE_POINT'       => '20-ОПП: господарська одиниця',
		'TRADE_POINT_CLOSE' => '20-ОПП: закриття господарської одиниці',
		'REGISTRATION'      => '1-ПРРО: каса',
		'SIGNER'            => '5-ПРРО: касир або печатка',
		'KEP_NOTICE'        => 'J1391105: повідомлення про ключ',
	);
	/** Positions in the notice (Kasa KEP_SIGNER_TYPES). */
	const POSITIONS = array( 'Директор', 'Печатка', 'Уповноважена особа' );
	/** Object types. */
	const OBJECT_TYPES = array( '321', '378', '468' );
	/** Object state. */
	const OBJECT_STATES = array( '2', '8' );
	/** Kind of ownership right. */
	const OWNERSHIPS = array( '1', '7' );
	/** 5-PRRO role. */
	const SIGNER_TYPES = array( 'cashier', 'chief_cashier', 'revoke' );

	/**
	 * Field errors of a step: field → code (required | taxId | phone | katottg). Checked before
	 * the confirmation dialog.
	 *
	 * @param string               $step   notice | point | register | signer.
	 * @param array<string,string> $fields Fields.
	 * @return array<string,string>
	 */
	public static function validate( $step, array $fields ) {
		$req = array(
			'notice'   => array( 'fullName', 'taxId', 'phone' ),
			'point'    => array( 'name', 'katottg', 'street', 'building' ),
			'register' => array( 'tradePointId' ),
			'signer'   => array(),
		);
		$err = array();
		foreach ( isset( $req[ $step ] ) ? $req[ $step ] : array() as $f ) {
			if ( '' === trim( isset( $fields[ $f ] ) ? (string) $fields[ $f ] : '' ) ) {
				$err[ $f ] = 'required';
			}
		}
		if ( 'notice' === $step ) {
			if ( ! isset( $err['taxId'] ) && ! preg_match( '/^(\d{10}|\d{9}|[А-ЯІЇЄҐ]{2}\d{6})$/u', trim( (string) $fields['taxId'] ) ) ) {
				$err['taxId'] = 'taxId';
			}
			if ( ! isset( $err['phone'] ) && ! preg_match( '/^\+?[0-9() -]{5,20}$/', trim( (string) $fields['phone'] ) ) ) {
				$err['phone'] = 'phone';
			}
		}
		if ( 'point' === $step && ! isset( $err['katottg'] ) && ! preg_match( '/^UA\d{17}$/', trim( (string) $fields['katottg'] ) ) ) {
			$err['katottg'] = 'katottg';
		}
		return $err;
	}

	/**
	 * "Already exists, take the existing one" from the details of a 409 error.
	 *
	 * @param KasaException $e   Error.
	 * @param string        $key Field of details.
	 * @return string|null
	 */
	public static function adopt_id( KasaException $e, $key ) {
		$d = is_array( $e->details ) ? $e->details : array();
		return isset( $d[ $key ] ) && is_string( $d[ $key ] ) && '' !== $d[ $key ] ? $d[ $key ] : null;
	}

	/**
	 * Submit an application. A submission failure is not an error: the row stays confirmed, polling will retry.
	 *
	 * @param string              $kind    Kind.
	 * @param string              $kasa_id Id in Kasa.
	 * @param string              $ref     Signing key.
	 * @param array<string,mixed> $extra   Columns of dps_forms.
	 * @return string Status.
	 */
	public static function submit_form( $kind, $kasa_id, $ref, array $extra = array() ) {
		$status     = 'confirmed';
		$submission = null;
		try {
			$res = Connection::admin_client()->post(
				self::FORM_PATH[ $kind ] . '/' . rawurlencode( $kasa_id ) . '/submit',
				array(
					'body'            => array(
						'credentialRef' => $ref,
						'mode'          => 'sync',
					),
					'idempotency_key' => 'submit:' . $kind . ':' . $kasa_id,
					'timeout'         => 60,
				)
			);
			$sub = isset( $res['submission'] ) && is_array( $res['submission'] ) ? $res['submission'] : null;
			if ( empty( $res['accepted'] ) && $sub ) {
				$submission = isset( $sub['id'] ) ? (string) $sub['id'] : null;
				$status     = 'rejected' === ( isset( $sub['status'] ) ? $sub['status'] : '' ) ? 'rejected' : 'submitted';
			} else {
				$status = 'submitted';
			}
		} catch ( KasaException $e ) {
			Events::log(
				'dps.form_submit_failed',
				array(
					'kind' => $kind,
					'code' => $e->error_code,
				)
			);
		}
		global $wpdb;
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s AND kasa_id = %s', Store::t( 'dps_forms' ), $kind, $kasa_id ) );
		$fields = array(
			'status'        => $status,
			'submission_id' => $submission,
			'poll_after'    => Store::now( 60 ),
		);
		if ( is_object( $row ) ) {
			Store::update( 'dps_forms', (int) $row->id, $fields );
		} else {
			Store::insert(
				'dps_forms',
				$fields + $extra + array(
					'kind'           => $kind,
					'kasa_id'        => $kasa_id,
					'credential_ref' => $ref,
				)
			);
		}
		Events::log(
			'dps.form_submitted',
			array(
				'kind'   => $kind,
				'kasaId' => $kasa_id,
				'status' => $status,
			)
		);
		return $status;
	}

	/**
	 * Key notice J/F1391105: the attempt number is in the idempotency key,
	 * so a new one is submitted after a DPS rejection.
	 *
	 * @param string               $ref    Key.
	 * @param array<string,string> $fields fullName, taxId, position, phone.
	 * @return string Id in Kasa.
	 * @throws KasaException Kasa refused.
	 */
	public static function submit_kep_notice( $ref, array $fields ) {
		global $wpdb;
		$position = in_array( isset( $fields['position'] ) ? $fields['position'] : '', self::POSITIONS, true ) ? $fields['position'] : 'Директор';
		$attempt  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE kind = %s AND credential_ref = %s', Store::t( 'dps_forms' ), 'KEP_NOTICE', $ref ) );
		$res      = Connection::admin_client()->post(
			'/v1/kep-notices',
			array(
				'body'            => array(
					'signers'  => array(
						array(
							'fullName'   => trim( (string) $fields['fullName'] ),
							'taxId'      => trim( (string) $fields['taxId'] ),
							'position'   => $position,
							'signerType' => $position,
						),
					),
					'phone'    => trim( (string) $fields['phone'] ),
					'signWith' => $ref,
				),
				'idempotency_key' => 'kep-notice:' . $ref . ':' . $attempt,
				'timeout'         => 60,
			)
		);
		self::submit_form( 'KEP_NOTICE', (string) $res['id'], $ref, array( 'name' => mb_substr( trim( (string) $fields['fullName'] ), 0, 255 ) ) );
		return (string) $res['id'];
	}

	/**
	 * 20-OPP. A point already registered with the DPS fiscal server is not submitted again:
	 * such a submission would hang as confirmed.
	 *
	 * @param string               $ref  Key.
	 * @param array<string,string> $form Fields of the point step.
	 * @return string Point id.
	 * @throws KasaException Kasa refused.
	 */
	public static function create_trade_point( $ref, array $form ) {
		$body = array(
			'name'               => trim( (string) $form['name'] ),
			'objectTypeCode'     => in_array( isset( $form['objectTypeCode'] ) ? $form['objectTypeCode'] : '', self::OBJECT_TYPES, true ) ? $form['objectTypeCode'] : '321',
			'katottg'            => trim( (string) $form['katottg'] ),
			'street'             => trim( (string) $form['street'] ),
			'building'           => trim( (string) $form['building'] ),
			'objectStateCode'    => (int) ( in_array( isset( $form['objectStateCode'] ) ? $form['objectStateCode'] : '', self::OBJECT_STATES, true ) ? $form['objectStateCode'] : 2 ),
			'ownershipRightCode' => (int) ( in_array( isset( $form['ownershipRightCode'] ) ? $form['ownershipRightCode'] : '', self::OWNERSHIPS, true ) ? $form['ownershipRightCode'] : 1 ),
			'signWith'           => $ref,
		);
		foreach ( array( 'settlement', 'apartment' ) as $opt ) {
			if ( '' !== trim( isset( $form[ $opt ] ) ? (string) $form[ $opt ] : '' ) ) {
				$body[ $opt ] = trim( (string) $form[ $opt ] );
			}
		}
		$registered = false;
		try {
			$res = Connection::admin_client()->post(
				'/v1/trade-points',
				array(
					'body'            => $body,
					'idempotency_key' => 'trade-point:' . $body['katottg'] . ':' . $body['street'] . ':' . $body['building'],
					'timeout'         => 60,
				)
			);
			$id  = (string) $res['id'];
		} catch ( KasaException $e ) {
			$id = self::adopt_id( $e, 'tradePointId' );
			if ( null === $id ) {
				throw $e;
			}
			$registered = 'TRADE_POINT_ALREADY_REGISTERED' === $e->error_code;
		}
		if ( ! $registered ) {
			self::submit_form( 'TRADE_POINT', $id, $ref, array( 'name' => mb_substr( $body['name'], 0, 255 ) ) );
		}
		Registry::refresh();
		return $id;
	}

	/**
	 * 1-PRRO. If the DPS already has such a register, its number is returned (connect it instead of registering).
	 *
	 * @param string $ref         Key.
	 * @param string $trade_point Point in Kasa.
	 * @param string $name        Name ('' means Kasa sets "MasterKasa").
	 * @return array{id?:string,existingFiscalNumber?:string}
	 * @throws KasaException Kasa refused.
	 */
	public static function create_registration( $ref, $trade_point, $name ) {
		$body = array(
			'tradePointId' => $trade_point,
			'prroType'     => 'internet',
			'offlineMode'  => 'offline',
			'signWith'     => $ref,
		);
		if ( '' !== trim( (string) $name ) ) {
			$body['name'] = mb_substr( trim( (string) $name ), 0, 128 );
		}
		try {
			$res = Connection::admin_client()->post(
				'/v1/registrations',
				array(
					'body'            => $body,
					'idempotency_key' => 'registration:' . $trade_point . ':' . ( isset( $body['name'] ) ? $body['name'] : '' ),
					'timeout'         => 60,
				)
			);
		} catch ( KasaException $e ) {
			$fn = self::adopt_id( $e, 'fiscalNumber' );
			if ( null !== $fn ) {
				return array( 'existingFiscalNumber' => $fn );
			}
			throw $e;
		}
		self::submit_form(
			'REGISTRATION',
			(string) $res['id'],
			$ref,
			array(
				'trade_point_id' => $trade_point,
				'name'           => isset( $body['name'] ) ? $body['name'] : null,
				'prro_type'      => 'internet',
				'action'         => 'register',
			)
		);
		return array( 'id' => (string) $res['id'] );
	}

	/**
	 * 5-PRRO. The certificate is already in the registry → already.
	 *
	 * @param string $key       The key being declared.
	 * @param string $type      cashier | chief_cashier | revoke.
	 * @param string $sign_with Signing key.
	 * @return array{id?:string,already?:bool}
	 * @throws KasaException Kasa refused.
	 */
	public static function create_signer( $key, $type, $sign_with ) {
		$type = in_array( $type, self::SIGNER_TYPES, true ) ? $type : 'cashier';
		try {
			$res = Connection::admin_client()->post(
				'/v1/signer-registrations',
				array(
					'body'            => array(
						'credentialRef' => $key,
						'signerType'    => $type,
						'signWith'      => $sign_with,
					),
					'idempotency_key' => 'signer:' . $key . ':' . $type,
					'timeout'         => 60,
				)
			);
		} catch ( KasaException $e ) {
			if ( 'SIGNER_REGISTRATION_EXISTS' === $e->error_code ) {
				return array( 'already' => true );
			}
			throw $e;
		}
		self::submit_form( 'SIGNER', (string) $res['id'], $sign_with, array( 'action' => $type ) );
		return array( 'id' => (string) $res['id'] );
	}

	/**
	 * Delay before the next poll.
	 *
	 * @param int $attempts Attempts.
	 * @return int Seconds.
	 */
	public static function backoff( $attempts ) {
		$i = min( max( 1, (int) $attempts ), count( self::FORM_BACKOFF ) ) - 1;
		return self::FORM_BACKOFF[ $i ];
	}

	/**
	 * Whether any applications are in flight (polling every 60 s is needed only then).
	 *
	 * @return bool
	 */
	public static function has_in_flight() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s) AND poll_after IS NOT NULL', Store::t( 'dps_forms' ), 'confirmed', 'submitted', 'accepted', 'sent' ) );
	}

	/**
	 * Poll the applications (every 60 s).
	 *
	 * @param int $limit At most.
	 * @return int
	 */
	public static function poll( $limit = 20 ) {
		global $wpdb;
		$due = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status IN (%s, %s, %s, %s) AND poll_after IS NOT NULL AND poll_after <= %s ORDER BY poll_after LIMIT %d', Store::t( 'dps_forms' ), 'confirmed', 'submitted', 'accepted', 'sent', Store::now(), (int) $limit ) );
		$due = is_array( $due ) ? $due : array();
		foreach ( $due as $form ) {
			try {
				self::poll_one( $form );
			} catch ( KasaException $e ) {
				Store::update(
					'dps_forms',
					(int) $form->id,
					array(
						'poll_attempts' => (int) $form->poll_attempts + 1,
						'last_error'    => mb_substr( $e->merchant_message(), 0, 1000 ),
						'poll_after'    => Store::now( 900 ),
					)
				);
			}
		}
		return count( $due );
	}

	/**
	 * One poll of an application.
	 *
	 * @param object $form Row of dps_forms.
	 * @return void
	 * @throws KasaException Kasa is unavailable.
	 */
	private static function poll_one( $form ) {
		$client = Connection::admin_client();
		$path   = self::FORM_PATH[ $form->kind ] . '/' . rawurlencode( (string) $form->kasa_id );
		if ( 'confirmed' === $form->status && $form->credential_ref && (int) $form->poll_attempts > 0 ) {
			try {
				$client->post(
					$path . '/submit',
					array(
						'body'            => array(
							'credentialRef' => (string) $form->credential_ref,
							'mode'          => 'sync',
						),
						'idempotency_key' => 'submit:' . $form->kind . ':' . $form->kasa_id . ':' . (int) $form->poll_attempts,
						'timeout'         => 60,
					)
				);
			} catch ( KasaException $e ) {
				Events::log( 'dps.form_resubmit_failed', array( 'code' => $e->error_code ) );
			}
		}
		$view     = $client->get( $path );
		$status   = isset( $view['status'] ) ? substr( (string) $view['status'], 0, 32 ) : (string) $form->status;
		$attempts = (int) $form->poll_attempts + 1;
		$final    = in_array( $status, self::FINAL, true );
		$old      = time() - Store::ts( $form->created_at ) > self::FORM_MAX_AGE;
		$fn       = isset( $view['fiscalNumber'] ) && is_string( $view['fiscalNumber'] ) ? $view['fiscalNumber'] : $form->fiscal_number;
		$receipt  = isset( $view['receipt'] ) && is_string( $view['receipt'] ) ? $view['receipt'] : $form->receipt_text;
		Store::update(
			'dps_forms',
			(int) $form->id,
			array(
				'status'        => $status,
				'fiscal_number' => $fn,
				'receipt_text'  => $receipt,
				'poll_attempts' => $attempts,
				'poll_after'    => $final || $old ? null : Store::now( self::backoff( $attempts ) ),
			)
		);
		if ( $status === $form->status ) {
			return;
		}
		Events::log(
			'dps.form_status',
			array(
				'kind' => (string) $form->kind,
				'from' => (string) $form->status,
				'to'   => $status,
			)
		);
		if ( $final ) {
			self::mail_result( (int) $form->id, (string) $form->kind, $form->name, $fn, $status, $receipt );
		}
		if ( 'registered' !== $status ) {
			return;
		}
		if ( 'KEP_NOTICE' === $form->kind && $form->credential_ref ) {
			// DPS receipt No. 2 has arrived: the key will be checked on the next tick of the automatic check.
			$c = \MasterKasa\Keys\Credentials::get( (string) $form->credential_ref );
			if ( $c ) {
				Store::update( 'credentials', (int) $c->id, array( 'dps_checked_at' => \MasterKasa\Keys\Verification::NEVER ) );
			}
		}
		if ( 'REGISTRATION' === $form->kind && 'cancel' === $form->action && $fn ) {
			$reg = Store::by( 'registers', 'fiscal_number', (string) $fn );
			if ( $reg ) {
				Store::update(
					'registers',
					(int) $reg->id,
					array(
						'status'    => 'CLOSED',
						'closed_at' => Store::now(),
					)
				);
				Events::log( 'register.closed', array( 'fiscalNumber' => (string) $fn ) );
			}
		}
		Registry::refresh();
	}

	/**
	 * Email with the result of an application, in Ukrainian: it quotes the DPS receipt.
	 *
	 * @param int         $id      Row of dps_forms.
	 * @param string      $kind    Kind.
	 * @param string|null $name    Name.
	 * @param string|null $fiscal  Fiscal number.
	 * @param string      $status  registered | rejected | closed.
	 * @param string|null $receipt DPS receipt.
	 * @return void
	 */
	public static function mail_result( $id, $kind, $name, $fiscal, $status, $receipt ) {
		$title = isset( self::FORM_TITLE[ $kind ] ) ? self::FORM_TITLE[ $kind ] : $kind;
		$head  = 'registered' === $status ? 'Податкова прийняла заяву' : ( 'rejected' === $status ? 'Податкова відхилила заяву' : 'Заяву закрито' );
		$lines = array_filter(
			array(
				$head . ': ' . $title . '.',
				$name ? 'Назва: ' . $name : '',
				$fiscal ? 'Фіскальний номер: ' . $fiscal : '',
				$receipt ? "\nКвитанція ДПС:\n" . $receipt : '',
				"\nМагазин: " . home_url(),
			)
		);
		Outbox::enqueue( 'dps_form_result', 'MasterKasa: ' . mb_strtolower( $head ) . ' — ' . $title, implode( "\n", $lines ), 'dps_form:' . $id . ':' . $status );
	}

	/**
	 * Latest applications (for screens).
	 *
	 * @param int $limit How many.
	 * @return array<int,object>
	 */
	public static function recent( $limit = 20 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', Store::t( 'dps_forms' ), (int) $limit ) );
		return is_array( $rows ) ? $rows : array();
	}
}

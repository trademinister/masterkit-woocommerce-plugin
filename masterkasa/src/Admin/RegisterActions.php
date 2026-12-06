<?php
/**
 * Actions of the "Signing keys" and "Registers" tabs and of the tax groups and accountant access section:
 * all are forms on admin-post.php (nonce, manage_woocommerce); Kasa is called only from here, not while rendering the screen.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Kasa\KasaException;
use MasterKasa\Keys\Credentials;
use MasterKasa\Keys\Verification;
use MasterKasa\Lifecycle;
use MasterKasa\Reader\Access;
use MasterKasa\Registers\Registry;
use MasterKasa\Registers\Shifts;
use MasterKasa\Registers\TaxGroups;
use MasterKasa\Registers\Wizard;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

// Every handler starts with Actions::guard(): manage_woocommerce and check_admin_referer().
// phpcs:disable WordPress.Security.NonceVerification.Missing

/**
 * Handlers.
 */
final class RegisterActions {

	/** Saved wizard fields and errors (user transient). */
	const WIZARD_PREFIX = 'masterkasa_wizard_';
	/** Shift report text to display (user transient). */
	const REPORT_PREFIX = 'masterkasa_report_';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		$map = array(
			'masterkasa_key_connect'     => 'key_connect',
			'masterkasa_key_rotate'      => 'key_rotate',
			'masterkasa_key_freeze'      => 'key_freeze',
			'masterkasa_key_unfreeze'    => 'key_unfreeze',
			'masterkasa_key_disconnect'  => 'key_disconnect',
			'masterkasa_key_drop_twin'   => 'key_drop_twin',
			'masterkasa_key_verify'      => 'key_verify',
			'masterkasa_key_answer'      => 'key_answer',
			'masterkasa_key_notice'      => 'key_notice',
			'masterkasa_reg_sync'        => 'reg_sync',
			'masterkasa_reg_activate'    => 'reg_activate',
			'masterkasa_reg_connect'     => 'reg_connect',
			'masterkasa_reg_key'         => 'reg_key',
			'masterkasa_reg_signer'      => 'reg_signer',
			'masterkasa_reg_close'       => 'reg_close',
			'masterkasa_reg_close_point' => 'reg_close_point',
			'masterkasa_shift_open'      => 'shift_open',
			'masterkasa_shift_close'     => 'shift_close',
			'masterkasa_report'          => 'report',
			'masterkasa_wizard'          => 'wizard',
			'masterkasa_tax_groups'      => 'tax_groups',
			'masterkasa_reader_issue'    => 'reader_issue',
			'masterkasa_reader_reissue'  => 'reader_reissue',
			'masterkasa_reader_revoke'   => 'reader_revoke',
		);
		foreach ( $map as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Form field (string without slashes).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function field( $name ) {
		return isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST[ $name ] ) ) ) : '';
	}

	/**
	 * Runs an action and reports a Kasa error.
	 *
	 * @param string                   $tab  Tab to return to on error.
	 * @param callable                 $action Action.
	 * @param array<string,string|int> $args URL parameters on error.
	 * @return mixed
	 */
	private static function run( $tab, callable $action, array $args = array() ) {
		try {
			return $action();
		} catch ( KasaException $e ) {
			Page::notice( 'error', Messages::for_exception( $e ) );
			Actions::back( $tab, $args );
		}
		return null;
	}

	// ── Signing keys ────────────────────────────────────────────────────────

	/**
	 * "Connect a DepositSign key" → Kasa page.
	 *
	 * @return void
	 */
	public static function key_connect() {
		Actions::guard( 'masterkasa_key_connect' );
		Actions::follow(
			self::run(
				'keys',
				static function () {
					return Credentials::start_connect( get_current_user_id() );
				}
			),
			'keys'
		);
	}

	/**
	 * "Replace token" → Kasa page.
	 *
	 * @return void
	 */
	public static function key_rotate() {
		Actions::guard( 'masterkasa_key_rotate' );
		$ref = self::field( 'credential' );
		Actions::follow(
			self::run(
				'keys',
				static function () use ( $ref ) {
					return Credentials::start_rotate( get_current_user_id(), $ref );
				}
			),
			'keys'
		);
	}

	/**
	 * "Freeze".
	 *
	 * @return void
	 */
	public static function key_freeze() {
		Actions::guard( 'masterkasa_key_freeze' );
		$ref = self::field( 'credential' );
		self::run(
			'keys',
			static function () use ( $ref ) {
				Credentials::set_frozen( $ref, true );
			}
		);
		Page::notice( 'success', __( 'Key frozen', 'masterkasa' ) );
		Actions::back( 'keys' );
	}

	/**
	 * "Unfreeze".
	 *
	 * @return void
	 */
	public static function key_unfreeze() {
		Actions::guard( 'masterkasa_key_unfreeze' );
		$ref = self::field( 'credential' );
		self::run(
			'keys',
			static function () use ( $ref ) {
				Credentials::set_frozen( $ref, false );
			}
		);
		Page::notice( 'success', __( 'Key unfrozen', 'masterkasa' ) );
		Actions::back( 'keys' );
	}

	/**
	 * "Disconnect signing".
	 *
	 * @return void
	 */
	public static function key_disconnect() {
		Actions::guard( 'masterkasa_key_disconnect' );
		$ref = self::field( 'credential' );
		self::run(
			'keys',
			static function () use ( $ref ) {
				Credentials::disconnect( $ref );
				Registry::refresh();
			}
		);
		Page::notice( 'success', __( 'Signing disconnected', 'masterkasa' ) );
		Actions::back( 'keys' );
	}

	/**
	 * "Remove duplicate": a key with the same certificate that signs no registers.
	 *
	 * @return void
	 */
	public static function key_drop_twin() {
		Actions::guard( 'masterkasa_key_drop_twin' );
		$ref = self::field( 'credential' );
		self::run(
			'keys',
			static function () use ( $ref ) {
				if ( ! Credentials::twin_of( $ref ) ) {
					throw new KasaException( 409, 'CREDENTIAL_NOT_TWIN', 'not a duplicate', 'fix' );
				}
				Credentials::disconnect( $ref, false );
			}
		);
		Page::notice( 'success', __( 'Duplicate key removed', 'masterkasa' ) );
		Actions::back( 'keys' );
	}

	/**
	 * "Check the key again".
	 *
	 * @return void
	 */
	public static function key_verify() {
		Actions::guard( 'masterkasa_key_verify' );
		$ref  = self::field( 'credential' );
		$view = self::run(
			'keys',
			static function () use ( $ref ) {
				return Verification::verify( $ref );
			}
		);
		if ( is_array( $view ) && ! empty( $view['problem'] ) ) {
			Page::notice( 'CABINET_UNAVAILABLE' === $view['problem'] ? 'warning' : 'error', Messages::key_problem( (string) $view['problem'] ) );
		} else {
			Page::notice( 'success', __( 'Key checked', 'masterkasa' ) );
		}
		Actions::back( 'keys' );
	}

	/**
	 * Answer "the key is already registered" / "not yet".
	 *
	 * @return void
	 */
	public static function key_answer() {
		Actions::guard( 'masterkasa_key_answer' );
		$ref    = self::field( 'credential' );
		$answer = self::field( 'answer' );
		Verification::set_answer( $ref, $answer );
		if ( 'registered' === $answer ) {
			self::run(
				'keys',
				static function () use ( $ref ) {
					Verification::verify( $ref );
				}
			);
		}
		Actions::back( 'keys' );
	}

	/**
	 * "Submit notice" (J/F1391105) from the key card or the first wizard step.
	 *
	 * @return void
	 */
	public static function key_notice() {
		Actions::guard( 'masterkasa_key_notice' );
		$from   = 'wizard' === self::field( 'from' ) ? 'wizard' : 'keys';
		$fields = array(
			'fullName' => self::field( 'fullName' ),
			'taxId'    => self::field( 'taxId' ),
			'position' => self::field( 'position' ),
			'phone'    => self::field( 'phone' ),
		);
		$ref    = self::field( 'credential' );
		$back   = 'wizard' === $from ? array(
			'view' => 'new',
			'step' => 'notice',
		) : array();
		$tab    = 'wizard' === $from ? 'registers' : 'keys';
		$errors = Wizard::validate( 'notice', $fields );
		if ( $errors ) {
			self::remember_form( 'notice', $fields, $errors );
			Actions::back( $tab, $back );
		}
		self::run(
			$tab,
			static function () use ( $ref, $fields ) {
				Wizard::submit_kep_notice( $ref, $fields );
			},
			$back
		);
		Page::notice( 'success', 'wizard' === $from ? __( 'Submitted — the tax office usually answers in 5–20 minutes', 'masterkasa' ) : __( 'Notice submitted', 'masterkasa' ) );
		Actions::back(
			$tab,
			'wizard' === $from ? array(
				'view' => 'new',
				'step' => 'point',
				'sent' => 'submit',
			) : array()
		);
	}

	// ── Registers ───────────────────────────────────────────────────────────

	/**
	 * "Update from tax cabinet".
	 *
	 * @return void
	 */
	public static function reg_sync() {
		Actions::guard( 'masterkasa_reg_sync' );
		$ref = self::field( 'credential' );
		self::run(
			'registers',
			static function () use ( $ref ) {
				Registry::sync_from_dps( '' !== $ref ? $ref : null );
			},
			array( 'view' => 'manage' )
		);
		Page::notice( 'success', __( 'Tax cabinet data updated', 'masterkasa' ) );
		Actions::back( 'registers', array( 'view' => self::view() ) );
	}

	/**
	 * Return view from the view field.
	 *
	 * @return string
	 */
	private static function view() {
		$v = self::field( 'view' );
		return in_array( $v, array( 'list', 'manage', 'new' ), true ) ? $v : 'list';
	}

	/**
	 * "Make active".
	 *
	 * @return void
	 */
	public static function reg_activate() {
		Actions::guard( 'masterkasa_reg_activate' );
		$id = (int) self::field( 'register' );
		self::run(
			'registers',
			static function () use ( $id ) {
				Registry::set_active( $id );
			},
			array( 'view' => self::view() )
		);
		Page::notice( 'success', __( 'Register activated', 'masterkasa' ) );
		Actions::back( 'registers', array( 'view' => self::view() ) );
	}

	/**
	 * "Connect": the register in Kasa, then the register key (once the owner is pinned, via the Kasa page).
	 *
	 * @return void
	 */
	public static function reg_connect() {
		Actions::guard( 'masterkasa_reg_connect' );
		$id  = (int) self::field( 'register' );
		$ref = self::field( 'credential' );
		$vat = '1' === self::field( 'vat' );
		$reg = self::run(
			'registers',
			static function () use ( $id, $ref, $vat ) {
				return Registry::connect( $id, $ref, $vat );
			},
			array( 'view' => 'manage' )
		);
		if ( $reg && 'READY' === $reg->status && ! $reg->register_key_cipher ) {
			Actions::follow(
				self::run(
					'registers',
					static function () use ( $reg ) {
						return Lifecycle::start_register_key( get_current_user_id(), (string) $reg->fiscal_number );
					},
					array( 'view' => 'manage' )
				),
				'registers'
			);
		}
		Page::notice( 'success', __( 'Register connected', 'masterkasa' ) );
		Actions::back( 'registers', array( 'view' => 'manage' ) );
	}

	/**
	 * "Confirm the register key" (issue_registrar_key on the Kasa page).
	 *
	 * @return void
	 */
	public static function reg_key() {
		Actions::guard( 'masterkasa_reg_key' );
		$reg = Store::get( 'registers', (int) self::field( 'register' ) );
		if ( ! $reg ) {
			Actions::back( 'registers' );
		}
		Actions::follow(
			self::run(
				'registers',
				static function () use ( $reg ) {
					return Lifecycle::start_register_key( get_current_user_id(), (string) $reg->fiscal_number );
				}
			),
			'registers'
		);
	}

	/**
	 * "Change signer".
	 *
	 * @return void
	 */
	public static function reg_signer() {
		Actions::guard( 'masterkasa_reg_signer' );
		$id  = (int) self::field( 'register' );
		$ref = self::field( 'credential' );
		self::run(
			'registers',
			static function () use ( $id, $ref ) {
				Registry::change_signer( $id, $ref );
			},
			array( 'view' => 'manage' )
		);
		Page::notice( 'success', __( 'Signer changed', 'masterkasa' ) );
		Actions::back( 'registers', array( 'view' => 'manage' ) );
	}

	/**
	 * "Close register" (1-PRRO cancellation).
	 *
	 * @return void
	 */
	public static function reg_close() {
		Actions::guard( 'masterkasa_reg_close' );
		$id  = (int) self::field( 'register' );
		$ref = self::field( 'credential' );
		self::run(
			'registers',
			static function () use ( $id, $ref ) {
				Registry::close_register( $id, $ref );
			},
			array( 'view' => 'manage' )
		);
		Page::notice( 'success', __( 'Closing request submitted', 'masterkasa' ) );
		Actions::back(
			'registers',
			array(
				'view' => 'manage',
				'sent' => 'close',
			)
		);
	}

	/**
	 * "Close trade point" (20-OPP closing).
	 *
	 * @return void
	 */
	public static function reg_close_point() {
		Actions::guard( 'masterkasa_reg_close_point' );
		$point = self::field( 'point' );
		$ref   = self::field( 'credential' );
		self::run(
			'registers',
			static function () use ( $point, $ref ) {
				Registry::close_trade_point( $point, $ref );
			},
			array( 'view' => 'manage' )
		);
		Page::notice( 'success', __( 'Submitted — the tax office usually answers in 5–20 minutes', 'masterkasa' ) );
		Actions::back(
			'registers',
			array(
				'view' => 'manage',
				'sent' => 'close',
			)
		);
	}

	/**
	 * "Open shift".
	 *
	 * @return void
	 */
	public static function shift_open() {
		Actions::guard( 'masterkasa_shift_open' );
		self::shift( true );
	}

	/**
	 * "Close shift (Z-report)".
	 *
	 * @return void
	 */
	public static function shift_close() {
		Actions::guard( 'masterkasa_shift_close' );
		self::shift( false );
	}

	/**
	 * Opens or closes the shift.
	 *
	 * @param bool $open Whether to open.
	 * @return void
	 */
	private static function shift( $open ) {
		$id   = (int) self::field( 'register' );
		$back = 'settings' === self::field( 'from' ) ? 'settings' : 'registers';
		self::run(
			$back,
			static function () use ( $id, $open ) {
				Shifts::set( $id, $open );
			}
		);
		Page::notice( 'success', $open ? __( 'Shift opened', 'masterkasa' ) : __( 'Shift closed', 'masterkasa' ) );
		Actions::back( $back );
	}

	/**
	 * X or Z report: the text goes to the user transient, the screen shows it once.
	 *
	 * @return void
	 */
	public static function report() {
		Actions::guard( 'masterkasa_report' );
		$reg   = Store::get( 'registers', (int) self::field( 'register' ) );
		$shift = self::field( 'shift' );
		if ( ! $reg ) {
			Actions::back( 'registers' );
		}
		$text = self::run(
			'registers',
			static function () use ( $reg, $shift ) {
				return Shifts::report_text( $reg, '' !== $shift ? $shift : null );
			}
		);
		set_transient(
			self::REPORT_PREFIX . get_current_user_id(),
			array(
				'z'    => '' !== $shift,
				'text' => (string) $text,
			),
			300
		);
		Actions::back( 'registers', array( 'report' => 1 ) );
	}

	// ── Wizard ──────────────────────────────────────────────────────────────

	/**
	 * Remembers the fields and errors of the step until the next display.
	 *
	 * @param string               $step   Step.
	 * @param array<string,string> $values Fields.
	 * @param array<string,string> $errors Errors.
	 * @return void
	 */
	public static function remember_form( $step, array $values, array $errors ) {
		set_transient(
			self::WIZARD_PREFIX . get_current_user_id(),
			array(
				'step'   => $step,
				'values' => $values,
				'errors' => $errors,
			),
			600
		);
	}

	/**
	 * Wizard steps point, register, signer.
	 *
	 * @return void
	 */
	public static function wizard() {
		Actions::guard( 'masterkasa_wizard' );
		$step = self::field( 'step' );
		$ref  = self::field( 'credential' );
		$keys = array( 'name', 'objectTypeCode', 'katottg', 'settlement', 'street', 'building', 'apartment', 'objectStateCode', 'ownershipRightCode', 'tradePointId', 'registerName', 'signerKey', 'signerType' );
		$f    = array();
		foreach ( $keys as $k ) {
			$f[ $k ] = self::field( $k );
		}
		$here   = array(
			'view' => 'new',
			'step' => $step,
		);
		$errors = Wizard::validate( $step, $f );
		if ( $errors ) {
			self::remember_form( $step, $f, $errors );
			Actions::back( 'registers', $here );
		}
		$res = self::run(
			'registers',
			static function () use ( $step, $ref, $f ) {
				if ( 'point' === $step ) {
					return array( 'id' => Wizard::create_trade_point( $ref, $f ) );
				}
				if ( 'register' === $step ) {
					return Wizard::create_registration( $ref, $f['tradePointId'], $f['registerName'] );
				}
				if ( 'signer' === $step ) {
					return Wizard::create_signer( '' !== $f['signerKey'] ? $f['signerKey'] : $ref, $f['signerType'], $ref );
				}
				throw new KasaException( 400, 'WIZARD_STEP_UNKNOWN', 'unknown step', 'fix' );
			},
			$here
		);
		if ( ! empty( $res['existingFiscalNumber'] ) ) {
			Page::notice( 'error', __( 'This register already exists in the tax office. Connect it from the Registers page.', 'masterkasa' ) );
			Actions::back( 'registers', $here );
		}
		if ( ! empty( $res['already'] ) ) {
			Page::notice( 'info', __( 'This certificate is already in the tax registry — no need to file 5-ПРРО again. All that is left is to connect the register on the Registers page.', 'masterkasa' ) );
			Actions::back( 'registers', array( 'view' => 'manage' ) );
		}
		Page::notice( 'success', __( 'Submitted — the tax office usually answers in 5–20 minutes', 'masterkasa' ) );
		$next = array(
			'point'    => 'register',
			'register' => 'signer',
		);
		if ( isset( $next[ $step ] ) ) {
			Actions::back(
				'registers',
				array(
					'view' => 'new',
					'step' => $next[ $step ],
					'sent' => 'submit',
				)
			);
		}
		Actions::back(
			'registers',
			array(
				'view' => 'manage',
				'sent' => 'revoke' === $f['signerType'] ? 'submit' : 'signer',
			)
		);
	}

	// ── Settings: register groups and accountant access ───────────────────

	/**
	 * "Apply to register".
	 *
	 * @return void
	 */
	public static function tax_groups() {
		Actions::guard( 'masterkasa_tax_groups' );
		$reg  = Store::get( 'registers', (int) self::field( 'register' ) );
		$keep = isset( $_POST['keep'] ) && is_array( $_POST['keep'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['keep'] ) ) : array();
		$add  = isset( $_POST['add'] ) && is_array( $_POST['add'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['add'] ) ) : array();
		if ( ! $reg ) {
			Actions::back( 'settings' );
		}
		$groups = TaxGroups::compose( Store::json( $reg->tax_groups ), $keep, $add );
		if ( ! $groups ) {
			Page::notice( 'error', __( 'The group set is empty — keep or add at least one group.', 'masterkasa' ) );
			Actions::back( 'settings' );
		}
		self::run(
			'settings',
			static function () use ( $reg, $groups ) {
				TaxGroups::change( (int) $reg->id, $groups );
			}
		);
		Page::notice( 'success', __( 'Register groups changed', 'masterkasa' ) );
		Actions::back( 'settings' );
	}

	/**
	 * "Generate token".
	 *
	 * @return void
	 */
	public static function reader_issue() {
		Actions::guard( 'masterkasa_reader_issue' );
		Actions::follow(
			self::run(
				'settings',
				static function () {
					return Access::start_issue( get_current_user_id() );
				}
			),
			'settings'
		);
	}

	/**
	 * "Generate again".
	 *
	 * @return void
	 */
	public static function reader_reissue() {
		Actions::guard( 'masterkasa_reader_reissue' );
		Actions::follow(
			self::run(
				'settings',
				static function () {
					return Access::start_regenerate( get_current_user_id() );
				}
			),
			'settings'
		);
	}

	/**
	 * "Revoke access".
	 *
	 * @return void
	 */
	public static function reader_revoke() {
		Actions::guard( 'masterkasa_reader_revoke' );
		Actions::follow(
			self::run(
				'settings',
				static function () {
					return Access::start_revoke( get_current_user_id() );
				}
			),
			'settings'
		);
	}
}
// phpcs:enable WordPress.Security.NonceVerification.Missing

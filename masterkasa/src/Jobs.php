<?php
/**
 * Action Scheduler background tasks (group masterkasa) and locks. Main tasks:
 *
 * - masterkasa_setup: setup after connecting (Setup::run_job), retried with backoff;
 * - masterkasa_daily: once a day: offer (GET /v1/billing), site address check, log cleanup;
 * - masterkasa_webhook_event: a Kasa webhook event accepted by the REST route.
 *
 * Every task that uses the plugin keys starts with Connection::background_allowed(): if access is lost
 * or the address has changed, nothing calls Kasa.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Queue and locks.
 */
final class Jobs {

	/** Setup. */
	const SETUP = 'masterkasa_setup';

	/** Daily task. */
	const DAILY = 'masterkasa_daily';

	/** Webhook event. */
	const WEBHOOK = 'masterkasa_webhook_event';

	/** Every 60 s: polling of tax service applications and reconnecting registers after the 5-PRRO form. */
	const REGISTERS_TICK = 'masterkasa_registers_tick';

	/** Every 5 minutes: state of the active register and automatic key checks. */
	const REGISTERS_STATES = 'masterkasa_registers_states';

	/**
	 * Task hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::SETUP, array( Setup::class, 'run_job' ) );
		add_action( self::DAILY, array( __CLASS__, 'daily' ) );
		add_action( self::WEBHOOK, array( Webhook::class, 'process' ) );
		add_action( self::REGISTERS_TICK, array( __CLASS__, 'registers_tick' ) );
		add_action( self::REGISTERS_STATES, array( __CLASS__, 'registers_states' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_ensure_recurring' ) );
	}

	/**
	 * Action Scheduler is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_enqueue_async_action' );
	}

	/**
	 * Schedule the setup in $delay seconds (0 means at once, asynchronously). One task per site.
	 *
	 * @param int $delay Delay in seconds.
	 * @return void
	 */
	public static function schedule_setup( $delay ) {
		if ( ! self::available() ) {
			return;
		}
		// By hook only: with a non-empty group and empty args Action Scheduler unschedules the whole group.
		as_unschedule_all_actions( self::SETUP );
		if ( $delay <= 0 ) {
			as_enqueue_async_action( self::SETUP, array(), Options::AS_GROUP );
		} else {
			as_schedule_single_action( time() + (int) $delay, self::SETUP, array(), Options::AS_GROUP );
		}
	}

	/**
	 * Recurring tasks if connected (checked only in the admin, not on the storefront).
	 *
	 * @return void
	 */
	public static function maybe_ensure_recurring() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) || ! Connection::is_connected() ) {
			return;
		}
		self::ensure_recurring();
	}

	/**
	 * Schedule the recurring tasks that are missing.
	 *
	 * @return void
	 */
	public static function ensure_recurring() {
		if ( ! self::available() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::DAILY, array(), Options::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY, array(), Options::AS_GROUP, true );
		}
		foreach ( array(
			self::REGISTERS_TICK                => MINUTE_IN_SECONDS,
			self::REGISTERS_STATES              => 5 * MINUTE_IN_SECONDS,
			\MasterKasa\Receipts\Delivery::HOOK => 2 * MINUTE_IN_SECONDS,
		) as $hook => $every ) {
			if ( ! as_has_scheduled_action( $hook, array(), Options::AS_GROUP ) ) {
				as_schedule_recurring_action( time() + $every, $every, $hook, array(), Options::AS_GROUP, true );
			}
		}
		// Safety sweep of the receipt queue every 60 s.
		if ( ! as_has_scheduled_action( \MasterKasa\Receipts\Queue::SWEEP, array(), Options::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, MINUTE_IN_SECONDS, \MasterKasa\Receipts\Queue::SWEEP, array(), Options::AS_GROUP, true );
		}
	}

	/**
	 * Unschedule all plugin tasks (disconnection).
	 *
	 * @return void
	 */
	public static function unschedule_all() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		as_unschedule_all_actions( '', array(), Options::AS_GROUP );
	}

	/**
	 * Once a day: log, site address, offer.
	 *
	 * @return void
	 */
	public static function daily() {
		Events::prune();
		if ( Connection::background_allowed() ) {
			Offer::refresh_quietly();
			\MasterKasa\Reader\Access::remind();
		}
	}

	/**
	 * Every 60 s: applications in flight and registers waiting for signing access in the tax service. Does
	 * nothing without access to Kasa or if the site address has changed.
	 *
	 * @return void
	 */
	public static function registers_tick() {
		if ( ! Connection::background_allowed() ) {
			return;
		}
		try {
			if ( Registers\Wizard::has_in_flight() ) {
				Registers\Wizard::poll();
			}
			Registers\Registry::retry_connections();
		} catch ( Kasa\KasaException $e ) {
			Events::log( 'registers.tick_failed', array( 'code' => $e->error_code ) );
		}
	}

	/**
	 * Every 5 minutes: state of the active register and automatic key checks.
	 *
	 * @return void
	 */
	public static function registers_states() {
		if ( ! Connection::background_allowed() ) {
			return;
		}
		try {
			Registers\Registry::refresh_active_state();
			Keys\Verification::recheck_pending();
		} catch ( Kasa\KasaException $e ) {
			Events::log( 'registers.states_failed', array( 'code' => $e->error_code ) );
		}
	}

	/**
	 * Take a lock: add_option is atomic (unique option_name). An expired lock is removed.
	 *
	 * @param string $name Name.
	 * @param int    $ttl  Lifetime in seconds.
	 * @return bool Whether the lock was taken.
	 */
	public static function lock( $name, $ttl ) {
		$option = Options::LOCK_TRANSIENT_PREFIX . $name;
		if ( add_option( $option, (string) ( time() + (int) $ttl ), '', false ) ) {
			return true;
		}
		$until = (int) get_option( $option, 0 );
		if ( $until < time() ) {
			delete_option( $option );
			return add_option( $option, (string) ( time() + (int) $ttl ), '', false );
		}
		return false;
	}

	/**
	 * Release a lock.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public static function unlock( $name ) {
		delete_option( Options::LOCK_TRANSIENT_PREFIX . $name );
	}

	/**
	 * Overdue plugin tasks (for Site Health).
	 *
	 * @return int
	 */
	public static function overdue_count() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$ids = as_get_scheduled_actions(
			array(
				'group'        => Options::AS_GROUP,
				'status'       => 'pending',
				'date'         => gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => 50,
			),
			'ids'
		);
		return count( $ids );
	}
}

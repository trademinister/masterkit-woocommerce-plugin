<?php
/**
 * Tools → Site Health: MasterKasa tests and the section on the Info tab.
 *
 * Only the asynchronous Kasa connection test makes an external request, and only when the site is
 * connected. The other tests read the database and the site settings.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Admin\Page;
use MasterKasa\Install\Schema;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table of registers: WordPress has no API for it. The name is a Schema constant
 * passed through %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Site Health tests.
 */
final class Health {

	/** Badge color of the tests. */
	const BADGE_COLOR = 'blue';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'info' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * List of tests.
	 *
	 * @param array<string,mixed> $tests Tests.
	 * @return array<string,mixed>
	 */
	public static function tests( $tests ) {
		$direct = array(
			'masterkasa_cron'     => 'test_cron',
			'masterkasa_key'      => 'test_encryption_key',
			'masterkasa_webhook'  => 'test_webhook',
			'masterkasa_site_url' => 'test_site_url',
			'masterkasa_keys_ttl' => 'test_keys_ttl',
		);
		foreach ( $direct as $id => $method ) {
			$tests['direct'][ $id ] = array(
				'label' => __( 'MasterKasa', 'masterkasa' ),
				'test'  => array( __CLASS__, $method ),
			);
		}
		if ( Connection::is_connected() ) {
			$tests['async']['masterkasa_kasa'] = array(
				'label'             => __( 'Connection to Kasa', 'masterkasa' ),
				'test'              => rest_url( 'masterkasa/v1/health/kasa' ),
				'has_rest'          => true,
				'async_direct_test' => array( __CLASS__, 'test_kasa' ),
			);
		}
		return $tests;
	}

	/**
	 * REST route for the asynchronous test (manage_woocommerce only).
	 *
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			'masterkasa/v1',
			'/health/kasa',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_kasa' ),
				'permission_callback' => static function () {
					return current_user_can( Page::CAP );
				},
			)
		);
	}

	/**
	 * REST response.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_kasa() {
		return new \WP_REST_Response( self::test_kasa(), 200 );
	}

	/**
	 * Test result.
	 *
	 * @param string $test        Identifier.
	 * @param string $status      good | recommended | critical.
	 * @param string $label       Label.
	 * @param string $description HTML description (already escaped).
	 * @param string $actions     HTML links.
	 * @return array<string,mixed>
	 */
	private static function result( $test, $status, $label, $description, $actions = '' ) {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'MasterKasa', 'masterkasa' ),
				'color' => self::BADGE_COLOR,
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	/**
	 * Link to the Connection tab.
	 *
	 * @return string
	 */
	private static function connection_link() {
		return '<a href="' . esc_url( Page::url( 'connection' ) ) . '">' . esc_html__( 'Open MasterKasa connection', 'masterkasa' ) . '</a>';
	}

	/**
	 * 1. Connection to Kasa: GET /health/live without a key, then GET /v1/tenant with the key.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_kasa() {
		$id = 'masterkasa_kasa';
		if ( ! Connection::is_connected() ) {
			// No external requests before connecting.
			return self::result( $id, 'good', __( 'MasterKasa is not connected', 'masterkasa' ), '<p>' . esc_html__( 'Nothing to check before connecting to Kasa.', 'masterkasa' ) . '</p>' );
		}
		try {
			( new Client( null, null, 'none' ) )->get( '/health/live' );
		} catch ( KasaException $e ) {
			return self::result( $id, 'critical', __( 'Kasa is not reachable from this site', 'masterkasa' ), '<p>' . esc_html( Admin\Messages::for_exception( $e ) ) . '</p>' );
		}
		if ( ! Connection::background_allowed() ) {
			$row = Connection::get();
			return self::result( $id, 'critical', __( 'MasterKasa does not use its Kasa key now', 'masterkasa' ), '<p>' . esc_html( (string) Admin\Messages::text( $row && 'ACCESS_LOST' === $row->setup_status ? 'ACCESS_LOST' : 'SITE_URL_CHANGED' ) ) . '</p>', self::connection_link() );
		}
		try {
			Connection::admin_client( false )->get( '/v1/tenant' );
		} catch ( KasaException $e ) {
			if ( 429 === $e->status ) {
				return self::result( $id, 'recommended', __( 'Kasa temporarily limits requests from this server', 'masterkasa' ), '<p>' . esc_html( (string) Admin\Messages::text( 'RATE_LIMITED' ) ) . '</p>' );
			}
			return self::result( $id, 'critical', __( 'Kasa refused the key of this site', 'masterkasa' ), '<p>' . esc_html( $e->merchant_message() ) . '</p>', self::connection_link() );
		}
		return self::result( $id, 'good', __( 'MasterKasa is connected to Kasa', 'masterkasa' ), '<p>' . esc_html__( 'Kasa answers and accepts the access key of this site.', 'masterkasa' ) . '</p>' );
	}

	/**
	 * 2. WP-Cron and Action Scheduler.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_cron() {
		$id      = 'masterkasa_cron';
		$overdue = Jobs::overdue_count();
		if ( $overdue > 0 ) {
			$desc = '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of overdue background tasks. */
					__( 'MasterKasa has %d background tasks that should have run more than 15 minutes ago. Receipts and setup run in these tasks.', 'masterkasa' ),
					$overdue
				)
			) . '</p>';
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				$desc .= '<p>' . esc_html__( 'WP-Cron is disabled on this site (DISABLE_WP_CRON). Ask the hosting provider or the site administrator to run wp-cron.php from the system cron every minute.', 'masterkasa' ) . '</p>';
			}
			return self::result( $id, 'recommended', __( 'MasterKasa background tasks are late', 'masterkasa' ), $desc );
		}
		return self::result( $id, 'good', __( 'MasterKasa background tasks run on time', 'masterkasa' ), '<p>' . esc_html__( 'No overdue MasterKasa tasks in Action Scheduler.', 'masterkasa' ) . '</p>' );
	}

	/**
	 * 3. MASTERKASA_KEY.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_encryption_key() {
		$id = 'masterkasa_key';
		if ( Connection::key_unreadable() ) {
			return self::result( $id, 'critical', __( 'MasterKasa cannot read its Kasa keys', 'masterkasa' ), '<p>' . esc_html__( 'The keys were encrypted with other WordPress security keys (AUTH_KEY, SECURE_AUTH_KEY), probably changed since. Connect to Kasa again.', 'masterkasa' ) . '</p>', self::connection_link() );
		}
		if ( defined( 'MASTERKASA_KEY' ) && is_string( MASTERKASA_KEY ) && '' !== MASTERKASA_KEY ) {
			return self::result( $id, 'good', __( 'MasterKasa has its own encryption key', 'masterkasa' ), '<p>' . esc_html__( 'The MASTERKASA_KEY constant is defined: changing WordPress security keys does not affect the Kasa keys.', 'masterkasa' ) . '</p>' );
		}
		$desc  = '<p>' . esc_html__( 'MasterKasa encrypts the Kasa access keys with a key derived from AUTH_KEY and SECURE_AUTH_KEY. If those are changed, the stored keys become unreadable and the site has to be connected to Kasa again.', 'masterkasa' ) . '</p>';
		$desc .= '<p>' . esc_html__( 'To avoid this, ask the site administrator to add a separate key to wp-config.php, with a random value of at least 32 characters:', 'masterkasa' ) . '</p>';
		$desc .= "<p><code>define( 'MASTERKASA_KEY', '…' );</code></p>";
		$desc .= '<p>' . esc_html__( 'After adding the constant, connect to Kasa again: keys saved before are encrypted with the old key.', 'masterkasa' ) . '</p>';
		return self::result( $id, 'recommended', __( 'MasterKasa uses the WordPress security keys for encryption', 'masterkasa' ), $desc );
	}

	/**
	 * 4. https for the webhook.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_webhook() {
		$id  = 'masterkasa_webhook';
		$row = Connection::get();
		if ( $row && $row->kasa_webhook_id ) {
			return self::result( $id, 'good', __( 'Kasa notifies this site about receipts', 'masterkasa' ), '<p>' . esc_html__( 'The Kasa webhook is registered.', 'masterkasa' ) . '</p>' );
		}
		$problem = Webhook::public_url_problem();
		if ( null === $problem ) {
			return self::result( $id, 'good', __( 'The site can receive Kasa notifications', 'masterkasa' ), '<p>' . esc_html__( 'The site address is public https. The webhook is registered after connecting to Kasa.', 'masterkasa' ) . '</p>' );
		}
		return self::result( $id, 'recommended', __( 'MasterKasa checks receipts by polling', 'masterkasa' ), '<p>' . esc_html( self::webhook_problem_text( $problem ) ) . '</p>' );
	}

	/**
	 * Why there is no webhook, in words.
	 *
	 * @param string $problem not_https | private_host.
	 * @return string
	 */
	public static function webhook_problem_text( $problem ) {
		return 'not_https' === $problem
			? __( 'The site address is not https, so Kasa cannot send notifications. Receipts work: the plugin asks Kasa for their status itself.', 'masterkasa' )
			: __( 'The site is not reachable from the internet (local or private address), so Kasa cannot send notifications. Receipts work: the plugin asks Kasa for their status itself.', 'masterkasa' );
	}

	/**
	 * 5. Site address match.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_site_url() {
		$id = 'masterkasa_site_url';
		if ( ! Connection::is_connected() ) {
			return self::result( $id, 'good', __( 'MasterKasa is not connected', 'masterkasa' ), '<p>' . esc_html__( 'Nothing to check before connecting to Kasa.', 'masterkasa' ) . '</p>' );
		}
		if ( ! Connection::site_matches() ) {
			Connection::background_allowed();
			return self::result( $id, 'critical', __( 'The site address differs from the one connected to Kasa', 'masterkasa' ), '<p>' . esc_html( (string) Admin\Messages::text( 'SITE_URL_CHANGED' ) ) . '</p>', self::connection_link() );
		}
		return self::result( $id, 'good', __( 'The site address matches the Kasa connection', 'masterkasa' ), '<p>' . esc_html__( 'Receipts are issued only from the address that was connected to Kasa.', 'masterkasa' ) . '</p>' );
	}

	/**
	 * 6. Expiry of the access key and of the register keys.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_keys_ttl() {
		global $wpdb;
		$id   = 'masterkasa_keys_ttl';
		$days = Connection::key_days_left();
		$soon = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE register_key_cipher IS NOT NULL AND register_key_expires_at IS NOT NULL AND register_key_expires_at < %s', Schema::table_name( $wpdb->prefix, 'registers' ), gmdate( 'Y-m-d H:i:s', time() + Connection::KEY_WARN_DAYS * DAY_IN_SECONDS ) ) );
		if ( null !== $days && $days <= Connection::KEY_WARN_DAYS ) {
			/* translators: %d: days until the Kasa access key expires. */
			return self::result( $id, $days <= 0 ? 'critical' : 'recommended', __( 'The Kasa access key of this site expires soon', 'masterkasa' ), '<p>' . esc_html( sprintf( __( 'Days left: %d. Update the access key on the Connection tab.', 'masterkasa' ), max( 0, $days ) ) ) . '</p>', self::connection_link() );
		}
		if ( (int) $soon > 0 ) {
			return self::result( $id, 'recommended', __( 'Register keys expire soon', 'masterkasa' ), '<p>' . esc_html__( 'Some register keys expire within 30 days. Connect to Kasa again to issue new keys.', 'masterkasa' ) . '</p>', self::connection_link() );
		}
		return self::result( $id, 'good', __( 'MasterKasa keys are valid', 'masterkasa' ), '<p>' . esc_html__( 'The access key and register keys are valid for more than 30 days.', 'masterkasa' ) . '</p>' );
	}

	/**
	 * Section on the Info tab for support: no secrets.
	 *
	 * @param array<string,mixed> $info Sections.
	 * @return array<string,mixed>
	 */
	public static function info( $info ) {
		$row                = Connection::get();
		$info['masterkasa'] = array(
			'label'  => __( 'MasterKasa', 'masterkasa' ),
			'fields' => array(
				'version'   => array(
					'label' => __( 'Version', 'masterkasa' ),
					'value' => MASTERKASA_VERSION,
				),
				'tenant'    => array(
					'label' => __( 'Kasa organization ID', 'masterkasa' ),
					'value' => $row && $row->tenant_id ? (string) $row->tenant_id : '—',
				),
				'state'     => array(
					'label' => __( 'Connection state', 'masterkasa' ),
					'value' => $row ? (string) $row->setup_status : 'NONE',
				),
				'site_url'  => array(
					'label' => __( 'Connected site address', 'masterkasa' ),
					'value' => $row && $row->site_url ? (string) $row->site_url : '—',
				),
				'webhook'   => array(
					'label' => __( 'Kasa webhook', 'masterkasa' ),
					'value' => $row && $row->kasa_webhook_id ? __( 'registered', 'masterkasa' ) : __( 'polling', 'masterkasa' ),
				),
				'api_url'   => array(
					'label' => __( 'Kasa address', 'masterkasa' ),
					'value' => Client::base_url(),
				),
				'own_key'   => array(
					'label' => __( 'MASTERKASA_KEY defined', 'masterkasa' ),
					'value' => defined( 'MASTERKASA_KEY' ) ? __( 'yes', 'masterkasa' ) : __( 'no', 'masterkasa' ),
				),
				'db_schema' => array(
					'label' => __( 'Database schema', 'masterkasa' ),
					'value' => MASTERKASA_DB_VERSION,
				),
			),
		);
		return $info;
	}
}

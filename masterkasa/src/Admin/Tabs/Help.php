<?php
/**
 * "Help" tab: short answers, search (?q=), "Quick start", sections, "Still need help?".
 * Every statement matches the plugin's behavior: the DepositSign token is entered on the Kasa page,
 * critical actions are confirmed there too; there are separate sections about WordPress.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Page;

defined( 'ABSPATH' ) || exit;

/**
 * "Help" tab.
 */
final class Help {

	/**
	 * Sections: id → [title, items]. Item: q, k (search words), a, steps, tip, links [text, tab].
	 *
	 * @return array<string,array{title:string,items:array<int,array<string,mixed>>}>
	 */
	public static function sections() {
		/**
		 * Help sections: key → {title, items[{q, k, a, steps?, tip?, links?}]}. The Billing module adds a section about the price.
		 *
		 * @since 0.8.0
		 * @param array<string,array<string,mixed>> $sections Sections.
		 */
		return (array) apply_filters( 'masterkasa_help_sections', self::core_sections() );
	}

	/**
	 * Core sections.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function core_sections() {
		return array(
			'start'    => array(
				'title' => __( 'Getting started', 'masterkasa' ),
				'items' => array(
					array(
						'q'     => __( 'Is the test register fiscal?', 'masterkasa' ),
						'k'     => 'test demo try free',
						'a'     => __( 'No. It prints real-looking receipts marked «ТЕСТОВА КАСА — ЧЕК НЕ Є ФІСКАЛЬНИМ». Use it to try the flow, then switch to a fiscal register.', 'masterkasa' ),
						'links' => array( array( __( 'Open Overview', 'masterkasa' ), 'overview' ) ),
					),
					array(
						'q'     => __( 'Gift cards: when is a receipt needed?', 'masterkasa' ),
						'k'     => 'gift card certificate redemption',
						'a'     => __( 'Twice. The first receipt covers the sale of the gift card itself (money received). The second is issued when the customer takes goods against it: the tax service treats that as a settlement operation — the receipt lists the actual goods, and the payment form is cashless, specified as «gift certificate».', 'masterkasa' ),
						'steps' => array(
							__( 'Settings → Payment methods: turn on the payment method your gift card plugin adds.', 'masterkasa' ),
							__( 'Choose «Gift certificate» in the «Payment kind on receipt» column.', 'masterkasa' ),
						),
						'tip'   => __( 'The receipt for selling the gift card is created the usual way — by the payment method used to buy it.', 'masterkasa' ),
						'links' => array( array( __( 'Open Settings', 'masterkasa' ), 'settings' ) ),
					),
					array(
						'q'     => __( 'When is a receipt created automatically?', 'masterkasa' ),
						'k'     => 'auto trigger paid fulfilled completed gateway',
						'a'     => __( 'On the trigger you choose, for the payment methods you tick, in hryvnias or — with “Orders in another currency” on — at the NBU rate.', 'masterkasa' ),
						'steps' => array(
							__( 'Settings → «Automatically».', 'masterkasa' ),
							__( 'Choose the trigger: paid, completed or whichever comes first.', 'masterkasa' ),
							__( 'Tick the payment methods to fiscalize.', 'masterkasa' ),
						),
						'tip'   => __( 'Completed but unpaid orders (cash on delivery) wait until the money arrives.', 'masterkasa' ),
						'links' => array( array( __( 'Open Settings', 'masterkasa' ), 'settings' ) ),
					),
					array(
						'q'     => __( 'How do I connect the site to MasterKit Kasa again?', 'masterkasa' ),
						'k'     => 'connect reconnect kasa organization email code',
						'a'     => __( 'Connection tab → «Connect again». The Kasa page opens: confirm your email with a code and choose the same organization. New access and register keys are issued for this site; receipts and settings stay.', 'masterkasa' ),
						'links' => array( array( __( 'Open Connection', 'masterkasa' ), 'connection' ) ),
					),
					array(
						'q'     => __( 'The site address has changed', 'masterkasa' ),
						'k'     => 'address domain url move copy staging',
						'a'     => __( 'Kasa keys are bound to the site address, so after a move MasterKasa stops issuing receipts and asks what happened: «This is the same site» confirms the new address on the Kasa page; «This is a copy of the site» removes the keys from the copy only.', 'masterkasa' ),
						'links' => array( array( __( 'Open Overview', 'masterkasa' ), 'overview' ) ),
					),
					array(
						'q'     => __( 'How do I disconnect the site from Kasa?', 'masterkasa' ),
						'k'     => 'disconnect remove uninstall revoke',
						'a'     => __( 'Connection tab → «Disconnect from Kasa». Kasa confirms it on its page with a code from a letter or a DepositSign signature, then revokes the keys of this site. Receipts and their history stay on the site.', 'masterkasa' ),
						'links' => array( array( __( 'Open Connection', 'masterkasa' ), 'connection' ) ),
					),
				),
			),
			'keys'     => array(
				'title' => __( 'Keys and registers', 'masterkasa' ),
				'items' => array(
					array(
						'q'     => __( 'Why don\'t I need codes or extra signatures for every receipt?', 'masterkasa' ),
						'k'     => 'otp code mfa consent sign kep',
						'a'     => __( 'Your DepositSign key token is your consent: MasterKit Kasa signs receipts and tax forms with it on the server. Critical actions — connecting or replacing a key, issuing register keys, bookkeeping access, disconnecting the site — are confirmed once on the Kasa page with your signature or a code from a letter.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q'     => __( 'The tax office does not accept my key', 'masterkasa' ),
						'k'     => 'registry not registered rejected certificate j1391105 f1391105',
						'a'     => __( 'A new key must be registered with the tax office once. MasterKasa submits the notice for you.', 'masterkasa' ),
						'steps' => array(
							__( 'Signing keys → «DepositSign key and your company».', 'masterkasa' ),
							__( 'Fill in «Register the key with the tax office» and submit.', 'masterkasa' ),
							__( 'Wait for the tax office receipt, then about 1.5 hours more. MasterKasa rechecks the key by itself for up to two days: every 15 minutes at first, then hourly.', 'masterkasa' ),
						),
						'tip'   => __( 'Press «Help» next to the key for a step-by-step guide.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q'     => __( 'Only one register can be active — why?', 'masterkasa' ),
						'k'     => 'active register switch one',
						'a'     => __( 'Every order must know exactly which register fiscalizes it. The test register is always there as a fallback.', 'masterkasa' ),
						'links' => array( array( __( 'Open Registers', 'masterkasa' ), 'registers' ) ),
					),
				),
			),
			'kep'      => array(
				'title' => __( 'E-signature (KEP) and DepositSign', 'masterkasa' ),
				'items' => array(
					array(
						'q' => __( 'Why does a register need a qualified e-signature (KEP)?', 'masterkasa' ),
						'k' => 'kep signature qualified electronic why',
						'a' => __( 'Every receipt, every shift open and close, and every form sent to the tax service is signed with a qualified electronic signature (KEP). Without it the tax service rejects the receipt. MasterKasa signs with your key, which is kept in the DepositSign cloud.', 'masterkasa' ),
					),
					array(
						'q'     => __( 'Personal key or electronic seal?', 'masterkasa' ),
						'k'     => 'seal personal sole proprietor cashier company key type',
						'a'     => __( 'A personal KEP signs on behalf of a person — a sole proprietor or a cashier. An electronic seal signs on behalf of the company and is not tied to a cashier: one seal can serve several registers. Kasa detects the type from the certificate.', 'masterkasa' ),
						'tip'   => __( 'A seal is declared for each register with form 5-PRRO — MasterKasa files it for you in the register wizard. Registers sharing a seal share its DepositSign limits, and freezing it or replacing its token affects all of them at once.', 'masterkasa' ),
						'links' => array( array( __( 'Open Registers', 'masterkasa' ), 'registers' ) ),
					),
					array(
						'q'   => __( 'Which keys work?', 'masterkasa' ),
						'k'   => 'dstu 4145 file token hardware dat pfx jks',
						'a'   => __( 'A qualified certificate (DSTU 4145) whose key is kept in DepositSign. Key files (.dat, .pfx, .p12, .jks) and hardware tokens don\'t work: the private key never leaves DepositSign.', 'masterkasa' ),
						'tip' => __( 'A key that requires confirming every signature (2FA) can\'t be used — the register signs automatically when nobody is around.', 'masterkasa' ),
					),
					array(
						'q'     => __( 'How do I connect a DepositSign key?', 'masterkasa' ),
						'k'     => 'connect depositsign client id token password',
						'a'     => __( 'You need three things from your DepositSign account: the Client ID, a token for this specific key, and the key password. They are entered on the Kasa page, not on this site.', 'masterkasa' ),
						'steps' => array(
							__( 'In your DepositSign account, create a token for the key you\'ll sign with.', 'masterkasa' ),
							__( 'In MasterKasa, open Signing keys → «Connect a DepositSign key».', 'masterkasa' ),
							__( 'On the Kasa page, enter the Client ID, token and key password and confirm.', 'masterkasa' ),
							__( 'Back on the site, MasterKasa checks the key in the tax cabinet and loads your company details.', 'masterkasa' ),
						),
						'tip'   => __( 'The first key also confirms the owner of the organization in Kasa and accepts the public offer with the same signature. If the tax service doesn\'t know the key yet, MasterKasa offers to file the KEP notice.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q' => __( 'Where are the token and password stored?', 'masterkasa' ),
						'k' => 'token password secret stored encrypted',
						'a' => __( 'Only in MasterKit Kasa, encrypted in the signing service. You type them on the Kasa page; they never reach this site, and MasterKasa doesn\'t store, display or log them.', 'masterkasa' ),
					),
					array(
						'q'     => __( 'Can MasterKasa sign without my knowledge?', 'masterkasa' ),
						'k'     => 'consent sign without knowledge',
						'a'     => __( 'The connected token is your consent. It signs only the receipts, shifts and forms you start in MasterKasa or that are created automatically by your settings. You can stop signing any time: freeze the key or disconnect it.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q'     => __( 'I reissued the token or changed the key password', 'masterkasa' ),
						'k'     => 'reissue token password changed invalid',
						'a'     => __( 'The old token stops working and MasterKasa flags the key as having an invalid DepositSign token. Replace the token — registers keep working without reconnecting.', 'masterkasa' ),
						'steps' => array(
							__( 'Signing keys → «Replace token» next to the key.', 'masterkasa' ),
							__( 'Enter the new token and password on the Kasa page.', 'masterkasa' ),
						),
						'tip'   => __( 'Operations already in flight finish with the old token; new ones are signed with the new token.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q'     => __( 'Freeze or disconnect a key?', 'masterkasa' ),
						'k'     => 'freeze pause disconnect remove',
						'a'     => __( 'Freezing is a pause: no new signatures, receipts already issued are still delivered, and one click unfreezes it. Disconnecting closes open shifts on this key\'s registers and removes the key from MasterKit Kasa.', 'masterkasa' ),
						'tip'   => __( 'To revoke access for good, reissue the token in your DepositSign account after disconnecting.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
					array(
						'q'     => __( 'My certificate is about to expire', 'masterkasa' ),
						'k'     => 'certificate expire new key',
						'a'     => __( 'The Signing keys tab shows how many days are left. A new certificate is a new key: connect it and register it with the tax service.', 'masterkasa' ),
						'steps' => array(
							__( 'Get a new certificate in DepositSign and create a token for it.', 'masterkasa' ),
							__( 'Connect it on the Signing keys tab.', 'masterkasa' ),
							__( 'File the KEP notice if MasterKasa suggests it.', 'masterkasa' ),
							__( 'Assign the new key as the register\'s signer (5-PRRO) in the register wizard.', 'masterkasa' ),
						),
						'tip'   => __( 'An expired key can\'t sign: receipts wait in the queue until you connect a new one.', 'masterkasa' ),
						'links' => array( array( __( 'Open Signing keys', 'masterkasa' ), 'keys' ) ),
					),
				),
			),
			'receipts' => array(
				'title' => __( 'Receipts', 'masterkasa' ),
				'items' => array(
					array(
						'q'     => __( 'What happens on the receipt for an order in a foreign currency?', 'masterkasa' ),
						'k'     => 'currency dollar euro nbu rate conversion usd eur hryvnia',
						'a'     => __( 'A fiscal receipt is always in hryvnia. With “Orders in another currency” on (Settings → Receipt options), MasterKasa converts the amounts at the official NBU rate for the settlement date — the day the receipt is issued, Kyiv time. Off — such an order is skipped with «Not in hryvnias».', 'masterkasa' ),
						'steps' => array(
							__( 'The rate is taken from bank.gov.ua once per currency and date and stored; later receipts on the same day use the stored one.', 'masterkasa' ),
							__( 'Prices are converted per unit and rounded to the kopiyka; the receipt total is the sum of the converted lines.', 'masterkasa' ),
							__( 'A refund is converted at the rate of the sale receipt, so the return receipt matches the sale.', 'masterkasa' ),
							__( 'The receipt card shows the order amount in its currency and the rate.', 'masterkasa' ),
						),
						'tip'   => __( 'If the NBU has no rate for that date (a future date, a rare currency, the service is down), no receipt is created — «No NBU rate». In automatic mode MasterKasa tries again by itself; by hand, press «Fiscalize» on the order later.', 'masterkasa' ),
						'links' => array( array( __( 'Open settings', 'masterkasa' ), 'settings' ), array( __( 'Open the receipt log', 'masterkasa' ), 'receipts' ) ),
					),
					array(
						'q'     => __( 'Can I cancel a fiscal receipt?', 'masterkasa' ),
						'k'     => 'cancel void storno refund return',
						'a'     => __( 'No — fiscal receipts are final. Refund the order in WooCommerce with item quantities and MasterKasa issues a return receipt.', 'masterkasa' ),
						'links' => array( array( __( 'Open the receipt log', 'masterkasa' ), 'receipts' ) ),
					),
					array(
						'q' => __( 'What if the tax service is down?', 'masterkasa' ),
						'k' => 'offline down tax service queue',
						'a' => __( 'Receipts wait in the queue and go out automatically. Nothing is lost and nothing is issued twice.', 'masterkasa' ),
					),
				),
			),
			'site'     => array(
				'title' => __( 'WordPress and the server', 'masterkasa' ),
				'items' => array(
					array(
						'q'     => __( 'Receipts wait for a long time: WP-Cron and the system cron', 'masterkasa' ),
						'k'     => 'cron wp-cron disable_wp_cron action scheduler background slow',
						'a'     => __( 'MasterKasa sends receipts, polls the tax service and checks keys in Action Scheduler tasks, which WP-Cron runs when someone visits the site. On a quiet site or with DISABLE_WP_CRON, set up a system cron that calls wp-cron.php every minute.', 'masterkasa' ),
						'steps' => array( __( 'In the hosting control panel, add a cron job: wget -q -O - https://your-site/wp-cron.php every minute.', 'masterkasa' ) ),
						'tip'   => __( 'Tools → Site Health warns when MasterKasa tasks are overdue.', 'masterkasa' ),
					),
					array(
						'q'     => __( 'What is MASTERKASA_KEY?', 'masterkasa' ),
						'k'     => 'masterkasa_key encryption wp-config auth_key',
						'a'     => __( 'The key that encrypts the Kasa access keys stored on this site. Without it MasterKasa derives the key from AUTH_KEY and SECURE_AUTH_KEY, and changing them makes the stored keys unreadable — the site then has to be connected again.', 'masterkasa' ),
						'steps' => array( __( 'Add define( \'MASTERKASA_KEY\', \'<random string of 32+ characters>\' ); to wp-config.php, preferably before connecting.', 'masterkasa' ) ),
						'tip'   => __( 'Tools → Site Health shows whether the constant is set.', 'masterkasa' ),
					),
					array(
						'q'     => __( 'How much does it cost?', 'masterkasa' ),
						'k'     => 'price cost pricing offer',
						'a'     => __( 'MasterKit Kasa charges for fiscal operations under its public offer. The test register is always free.', 'masterkasa' ),
						'offer' => true,
					),
				),
			),
		);
	}

	/**
	 * Whether the item matches the search (question, words, answer, steps).
	 *
	 * @param array<string,mixed> $item Item.
	 * @param string              $q    Query.
	 * @return bool
	 */
	public static function matches( array $item, $q ) {
		$q = mb_strtolower( trim( $q ) );
		if ( '' === $q ) {
			return true;
		}
		$hay = mb_strtolower( $item['q'] . ' ' . $item['k'] . ' ' . $item['a'] . ' ' . implode( ' ', isset( $item['steps'] ) ? $item['steps'] : array() ) );
		return false !== mb_strpos( $hay, $q );
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- help search, read only.
		$q = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		echo '<h2>' . esc_html__( 'Help center', 'masterkasa' ) . '</h2><p>' . esc_html__( 'Short answers to the questions merchants ask most. Everything happens inside MasterKasa — no need to open the tax cabinet or the DepositSign API.', 'masterkasa' ) . '</p>';
		echo '<form method="get" class="masterkasa-help-search masterkasa-inline"><input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="help"><label class="screen-reader-text" for="masterkasa-help-q">' . esc_html__( 'Search help…', 'masterkasa' ) . '</label><input type="search" id="masterkasa-help-q" class="regular-text" name="q" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search help…', 'masterkasa' ) . '"> ';
		submit_button( __( 'Search', 'masterkasa' ), 'secondary', '', false );
		echo '</form>';
		$sections = self::sections();
		if ( '' === $q ) {
			echo '<h3>' . esc_html__( 'Quick start', 'masterkasa' ) . '</h3><div class="masterkasa-help-cards">';
			foreach ( array(
				'start' => array( __( 'First receipt', 'masterkasa' ), __( 'Print a free test receipt in one click.', 'masterkasa' ) ),
				'keys'  => array( __( 'Connect your key', 'masterkasa' ), __( 'The DepositSign token is entered on the Kasa page and is your consent.', 'masterkasa' ) ),
				'site'  => array( __( 'Site and server', 'masterkasa' ), __( 'Cron, the encryption key and what it costs.', 'masterkasa' ) ),
			) as $id => $card ) {
				echo '<a href="#masterkasa-help-' . esc_attr( $id ) . '" class="masterkasa-help-card masterkasa-box"><strong>' . esc_html( $card[0] ) . '</strong><br><span class="description">' . esc_html( $card[1] ) . '</span></a>';
			}
			echo '</div>';
		}
		$found = 0;
		foreach ( $sections as $id => $sec ) {
			$items = array_filter(
				$sec['items'],
				static function ( $i ) use ( $q ) {
					return self::matches( $i, $q );
				}
			);
			if ( ! $items ) {
				continue;
			}
			echo '<h3 id="masterkasa-help-' . esc_attr( $id ) . '">' . esc_html( $sec['title'] ) . '</h3>';
			foreach ( $items as $i ) {
				++$found;
				echo '<details class="masterkasa-help-item masterkasa-box"' . ( '' !== $q ? ' open' : '' ) . '><summary><strong>' . esc_html( $i['q'] ) . '</strong></summary><p>' . esc_html( $i['a'] ) . '</p>';
				if ( ! empty( $i['steps'] ) ) {
					echo '<ol>';
					foreach ( $i['steps'] as $s ) {
						echo '<li>' . esc_html( $s ) . '</li>';
					}
					echo '</ol>';
				}
				if ( ! empty( $i['tip'] ) ) {
					echo '<div class="notice notice-info inline"><p>' . esc_html( $i['tip'] ) . '</p></div>';
				}
				foreach ( isset( $i['links'] ) ? $i['links'] : array() as $l ) {
					echo '<a class="button" href="' . esc_url( Page::url( $l[1] ) ) . '">' . esc_html( $l[0] ) . '</a> ';
				}
				if ( ! empty( $i['offer'] ) ) {
					echo '<a class="button" href="' . esc_url( Page::OFFER_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Public offer of MasterKasa', 'masterkasa' ) . '</a>';
				}
				echo '</details>';
			}
		}
		if ( ! $found ) {
			echo '<p>' . esc_html__( 'Nothing matches your search.', 'masterkasa' ) . ' <a href="' . esc_url( Page::url( 'help' ) ) . '">' . esc_html__( 'Clear search', 'masterkasa' ) . '</a></p>';
		}
		echo '<h2>' . esc_html__( 'Site check', 'masterkasa' ) . '</h2>';
		echo '<p>' . esc_html__( 'Tools → Site Health checks the connection to Kasa, background tasks, the encryption key, the site address and key expiry dates.', 'masterkasa' ) . '</p>';
		if ( current_user_can( 'view_site_health_checks' ) ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'site-health.php' ) ) . '">' . esc_html__( 'Open Site Health', 'masterkasa' ) . '</a></p>';
		}
		echo '<h2>' . esc_html__( 'Still need help?', 'masterkasa' ) . '</h2>';
		echo '<p>' . esc_html__( 'Write to us — a real person answers.', 'masterkasa' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( 'mailto:' . Page::SUPPORT_EMAIL ) . '">' . esc_html__( 'Email us', 'masterkasa' ) . '</a> <code>' . esc_html( Page::SUPPORT_EMAIL ) . '</code></p>';
	}
}

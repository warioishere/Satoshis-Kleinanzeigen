<?php

namespace SK\Core\Dashboard;

use SK\Core\Dashboard\Modules\VendorChat;
use SK\Core\Wallet\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One mail about unread chat messages.
 *
 * Sent ten minutes after a message, and only if it is still unread by then —
 * two people who are chatting right now get none. Until the recipient has
 * opened the conversation there is no second one, however many messages follow.
 */
final class ChatMail {

	const HOOK  = 'sk_chat_mail';
	const DELAY = 10 * MINUTE_IN_SECONDS;

	/** On top of at most one an hour. */
	const MAX_PER_DAY = 6;

	/** User meta: [ chat_id => last message id a mail was sent for ]. */
	const META = '_sk_chat_mailed';

	public function __construct() {
		add_action( self::HOOK, [ __CLASS__, 'send' ], 10, 2 );
	}

	/**
	 * Called for every stored message.
	 */
	public static function queue( int $chat_id, int $sender_id ): void {
		// The fee conversation comes with mails of its own.
		if ( get_post_meta( $chat_id, '_dvc_commission_chat', true ) ) {
			return;
		}

		foreach ( [ '_dvc_participant_1', '_dvc_participant_2' ] as $key ) {
			$recipient = (int) get_post_meta( $chat_id, $key, true );

			if ( ! $recipient || $recipient === $sender_id || ! Settings::has_mailbox( $recipient ) ) {
				continue;
			}

			$args = [ $chat_id, $recipient ];

			if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
				wp_schedule_single_event( time() + self::DELAY, self::HOOK, $args );
			}
		}
	}

	public static function send( $chat_id, $recipient ): void {
		$chat_id   = (int) $chat_id;
		$recipient = (int) $recipient;
		$user      = get_userdata( $recipient );
		$unread    = ChatMessages::unread_counts( [ $chat_id ], $recipient )[ $chat_id ] ?? 0;

		if ( ! $user || ! $unread || 'publish' !== get_post_status( $chat_id ) ) {
			return;
		}

		$other = (int) get_post_meta( $chat_id, '_dvc_participant_1', true );
		$other = $other === $recipient ? (int) get_post_meta( $chat_id, '_dvc_participant_2', true ) : $other;

		// Blocked in the ten minutes since.
		if ( VendorChat::is_blocked_between( $recipient, $other ) ) {
			return;
		}

		$mailed = get_user_meta( $recipient, self::META, true );
		$mailed = is_array( $mailed ) ? $mailed : [];
		$read   = ChatMessages::read_markers( $recipient )[ $chat_id ] ?? 0;

		// Already told, and the chat has not been opened since.
		if ( ( $mailed[ $chat_id ] ?? 0 ) > $read ) {
			return;
		}

		// New chats cost a stranger nothing, so the cap is per recipient. What
		// is held back is asked again in an hour, if still unread by then.
		if ( ! sk_rate_limit( 'chat-mail-hour:' . $recipient, 1, HOUR_IN_SECONDS )
			|| ! sk_rate_limit( 'chat-mail:' . $recipient, self::MAX_PER_DAY, DAY_IN_SECONDS ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::HOOK, [ $chat_id, $recipient ] );
			return;
		}

		global $wpdb;

		$mailed[ $chat_id ] = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT MAX(id) FROM ' . ChatMessages::table() . ' WHERE chat_id = %d',
			$chat_id
		) );

		update_user_meta( $recipient, self::META, $mailed );

		$total = max( $unread, ChatMessages::unread_total( $recipient ) );

		// No names and no titles: others choose them, and they would travel
		// in a mail that comes from us.
		wp_mail(
			$user->user_email,
			__( 'Neue Nachricht auf Satoshis Kleinanzeigen', 'sk-core' ),
			implode( "\n", [
				__( 'Hallo,', 'sk-core' ),
				'',
				sprintf(
					/* translators: %d: number of messages */
					_n( 'du hast %d ungelesene Nachricht auf Satoshis Kleinanzeigen:', 'du hast %d ungelesene Nachrichten auf Satoshis Kleinanzeigen:', $total, 'sk-core' ),
					$total
				),
				'',
				add_query_arg( 'chat_id', $chat_id, sk_get_navigation_url( 'vendor-chat' ) ),
				'',
				__( 'Viele Grüße', 'sk-core' ),
				get_bloginfo( 'name' ),
			] ),
			[ 'Content-Type: text/plain; charset=UTF-8' ]
		);
	}
}

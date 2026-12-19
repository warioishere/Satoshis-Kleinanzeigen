<?php

namespace SK\Modules\Payments\Commission;

use SK\Core\Dashboard\ChatMessages;
use SK\Core\Dashboard\PageCache;
use SK\Core\Vendor\Suspension;

defined( 'ABSPATH' ) || exit;

/**
 * Reminders for unpaid sales fees, then the lock.
 *
 * A fee is due seven days after the sale. From then on one reminder a week, by
 * mail and chat; a week after the last one the account is locked (see Lockout)
 * and its listings go offline. With the default of three reminders that is day
 * 7, 14, 21 and 28. Paying lifts everything at once.
 */
class Enforcement {

    const META_COUNT = 'sk_commission_reminders_sent';
    const META_LAST  = 'sk_commission_last_reminder';

    public static function is_enabled(): bool {
        return Generator::is_enabled() && sk_get_option( 'sk_commission_enforcement', 'sk_lightning', 'off' ) === 'on';
    }

    private static function max_reminders(): int {
        return max( 1, (int) sk_get_option( 'sk_commission_reminders', 'sk_lightning', '3' ) );
    }

    /**
     * Called from cron.
     */
    public static function process(): void {
        if ( ! self::is_enabled() ) {
            return;
        }

        foreach ( Generator::vendors_due() as $vendor_id ) {
            self::process_vendor( $vendor_id );
        }

        // A reported or refunded sale stops counting without any payment.
        $suspended = get_users( [
            'meta_key'     => Suspension::META_SOURCES,
            'meta_compare' => 'EXISTS',
            'fields'       => 'ID',
        ] );

        foreach ( $suspended as $vendor_id ) {
            self::review( (int) $vendor_id );
        }
    }

    /**
     * What to do next for a vendor with fees that are due.
     *
     * @param int $sent     Reminders already sent.
     * @param int $last     Timestamp of the last one, 0 for none.
     * @param int $max      Reminders before the lock.
     * @param int $now
     * @return string 'wait', 'remind' or 'lock'.
     */
    public static function next_step( int $sent, int $last, int $max, int $now ): string {
        // An hour of slack: cron never runs on the second, and without it
        // every reminder would slip by a run.
        if ( $last && $now - $last < 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS ) {
            return 'wait';
        }

        return $sent >= $max ? 'lock' : 'remind';
    }

    private static function process_vendor( int $vendor_id ): void {
        if ( user_can( $vendor_id, 'manage_options' ) || Suspension::is_suspended_by( $vendor_id, Suspension::SOURCE_COMMISSION ) ) {
            return;
        }

        $due = Generator::unpaid( $vendor_id, true );

        if ( ! $due['count'] ) {
            return;
        }

        $sent = (int) get_user_meta( $vendor_id, self::META_COUNT, true );
        $last = sk_to_utc_timestamp( (string) get_user_meta( $vendor_id, self::META_LAST, true ) );
        $step = self::next_step( $sent, $last, self::max_reminders(), time() );

        if ( 'lock' === $step ) {
            self::suspend_vendor( $vendor_id, $due );
        } elseif ( 'remind' === $step ) {
            // Counted first: a mail server that hangs must not make the next
            // run send the same reminder again.
            update_user_meta( $vendor_id, self::META_COUNT, $sent + 1 );
            update_user_meta( $vendor_id, self::META_LAST, current_time( 'mysql' ) );

            self::remind( $vendor_id, $due, $sent + 1 >= self::max_reminders() );
        }
    }

    private static function remind( int $vendor_id, array $due, bool $is_final ): void {
        $sats = number_format_i18n( $due['sats'] );

        $lines = [
            sprintf(
                /* translators: 1: number of fees, 2: sats */
                _n( 'für %1$d Verkauf ist noch eine Verkaufsgebühr von %2$s Sats offen.', 'für %1$d Verkäufe sind noch Verkaufsgebühren von zusammen %2$s Sats offen.', $due['count'], 'sk-core' ),
                $due['count'],
                $sats
            ),
        ];

        if ( $is_final ) {
            $lines[] = __( 'Das ist die letzte Erinnerung. Bezahlst du nicht innerhalb von 7 Tagen, wird dein Konto gesperrt: Deine Inserate gehen offline und nach dem Anmelden erreichst du nur noch die Bezahlseite. Sobald du bezahlt hast, ist alles wieder frei.', 'sk-core' );
        }

        $lines[] = __( 'Bezahlen kannst du im Dashboard unter Käufe/Verkäufe → Gebühren:', 'sk-core' );

        self::notify(
            $vendor_id,
            $is_final
                ? __( 'Letzte Erinnerung: offene Verkaufsgebühr', 'sk-core' )
                : __( 'Erinnerung: offene Verkaufsgebühr', 'sk-core' ),
            $lines,
            self::fees_url()
        );
    }

    private static function suspend_vendor( int $vendor_id, array $due ): void {
        Suspension::suspend(
            $vendor_id,
            Suspension::SOURCE_COMMISSION,
            sprintf( '%d unpaid fee(s), %d sats', $due['count'], $due['sats'] )
        );

        // Cached dashboard pages are served before the lock gets to run.
        PageCache::bump_user( $vendor_id );

        self::notify(
            $vendor_id,
            __( 'Dein Konto ist gesperrt: offene Verkaufsgebühr', 'sk-core' ),
            [
                sprintf(
                    /* translators: %s: sats */
                    __( 'trotz Erinnerung sind noch %s Sats Verkaufsgebühr offen. Dein Konto ist deshalb gesperrt und deine Inserate sind offline.', 'sk-core' ),
                    number_format_i18n( $due['sats'] )
                ),
                __( 'Melde dich wie gewohnt an. Du kommst direkt auf die Bezahlseite, und nach der Zahlung ist dein Konto sofort wieder frei:', 'sk-core' ),
            ],
            self::fees_url()
        );

        $user = get_userdata( $vendor_id );

        wp_mail(
            get_option( 'admin_email' ),
            sprintf( '[SK] Konto gesperrt: %s', $user ? $user->user_login : $vendor_id ),
            sprintf(
                "Offen: %d Gebühr(en) über %d Sats.\nDie Sperre hebt sich mit der Zahlung auf.\n%s",
                $due['count'],
                $due['sats'],
                admin_url( 'user-edit.php?user_id=' . $vendor_id )
            )
        );
    }

    /**
     * Forget reminders and lift the lock once nothing is due any more.
     *
     * Runs after every payment and waiver, so the vendor is not kept waiting
     * for the next cron run.
     */
    public static function review( int $vendor_id ): void {
        if ( ! $vendor_id || Generator::unpaid( $vendor_id, true )['count'] ) {
            return;
        }

        delete_user_meta( $vendor_id, self::META_COUNT );
        delete_user_meta( $vendor_id, self::META_LAST );

        if ( ! Suspension::is_suspended_by( $vendor_id, Suspension::SOURCE_COMMISSION ) ) {
            return;
        }

        // Lifts only this source: a vendor also suspended by anti-fraud stays
        // offline.
        Suspension::unsuspend( $vendor_id, Suspension::SOURCE_COMMISSION );
        PageCache::bump_user( $vendor_id );

        self::notify(
            $vendor_id,
            __( 'Dein Konto ist wieder frei', 'sk-core' ),
            [
                Suspension::is_suspended( $vendor_id )
                    ? __( 'deine Verkaufsgebühren sind beglichen. Deine Inserate bleiben aus einem anderen Grund offline — bitte melde dich bei uns.', 'sk-core' )
                    : __( 'deine Verkaufsgebühren sind beglichen. Dein Konto ist wieder frei und deine Inserate sind wieder online.', 'sk-core' ),
            ],
            sk_get_navigation_url()
        );
    }

    public static function fees_url(): string {
        return add_query_arg( 'tab', 'commissions', sk_get_navigation_url( 'lightning-transactions' ) );
    }

    /**
     * Mail and chat. Accounts with a generated address only get the chat.
     */
    private static function notify( int $vendor_id, string $subject, array $lines, string $url ): void {
        $user = get_userdata( $vendor_id );

        if ( ! $user ) {
            return;
        }

        $chat_id = self::fee_chat( $vendor_id );

        if ( $chat_id ) {
            ChatMessages::append( $chat_id, self::admin_id(), ucfirst( implode( "\n\n", $lines ) ) . "\n" . $url );
        }

        // Placeholder addresses are dropped by Emails\Manager.
        wp_mail(
            $user->user_email,
            $subject,
            sprintf( __( 'Hallo %s,', 'sk-core' ), $user->display_name ) . "\n\n"
                . implode( "\n\n", $lines ) . "\n" . $url . "\n\n"
                . __( 'Viele Grüße', 'sk-core' ) . "\n" . get_bloginfo( 'name' ),
            [ 'Content-Type: text/plain; charset=UTF-8' ]
        );
    }

    /**
     * The conversation between the site and this vendor, created on demand.
     */
    private static function fee_chat( int $vendor_id ): int {
        $admin_id = self::admin_id();

        $chats = get_posts( [
            'post_type'      => 'vendor_chat',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                [ 'key' => '_dvc_commission_chat', 'value' => '1' ],
                [ 'key' => '_dvc_participant_2', 'value' => $vendor_id ],
            ],
        ] );

        if ( $chats ) {
            return (int) $chats[0];
        }

        $chat_id = wp_insert_post( [
            'post_type'   => 'vendor_chat',
            'post_status' => 'publish',
            'post_title'  => 'Verkaufsgebühren',
            'post_author' => $admin_id,
        ] );

        if ( ! $chat_id || is_wp_error( $chat_id ) ) {
            return 0;
        }

        update_post_meta( $chat_id, '_dvc_participant_1', $admin_id );
        update_post_meta( $chat_id, '_dvc_participant_2', $vendor_id );
        update_post_meta( $chat_id, '_dvc_commission_chat', '1' );
        update_post_meta( $chat_id, '_dvc_archived_by', [] );

        return (int) $chat_id;
    }

    private static function admin_id(): int {
        $admin = get_user_by( 'email', get_option( 'admin_email' ) );

        return $admin ? (int) $admin->ID : 1;
    }
}

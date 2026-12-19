<?php

namespace SK\Core\Vendor;

use SK\Core\Emails\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * An account's e-mail address changes only through a link sent to it.
 *
 * Whoever receives mail for an account can reset its password, so a typo used
 * to hand the account to a stranger. Until the link is opened, the old address
 * stays in place.
 */
final class Mailbox {

    const META  = '_sk_pending_email';
    const PARAM = 'sk_confirm_email';
    const TTL   = 2 * DAY_IN_SECONDS;

    public function __construct() {
        add_action( 'init', [ __CLASS__, 'handle_link' ], 20 );
    }

    /**
     * Ask for a new address to be confirmed.
     *
     * @return true|\WP_Error True says nothing about whether the address is
     *                        already in use here: that is nobody's business.
     */
    public static function request( int $user_id, string $email ) {
        $email = sanitize_email( $email );

        if ( ! is_email( $email ) || Manager::is_placeholder_email( $email ) ) {
            return new \WP_Error( 'email_invalid', __( 'Diese E-Mail-Adresse ist ungültig.', 'sk-core' ) );
        }

        if ( ! sk_rate_limit( 'mailbox:' . $user_id, 5, HOUR_IN_SECONDS ) ) {
            return new \WP_Error( 'email_rate', __( 'Zu viele Versuche. Bitte warte eine Stunde.', 'sk-core' ) );
        }

        $token = bin2hex( random_bytes( 20 ) );

        update_user_meta( $user_id, self::META, [
            'email'   => $email,
            'hash'    => hash( 'sha256', $token ),
            'expires' => time() + self::TTL,
        ] );

        if ( ! email_exists( $email ) ) {
            wp_mail(
                $email,
                __( 'Bestätige deine E-Mail-Adresse', 'sk-core' ),
                implode( "\n\n", [
                    __( 'Hallo,', 'sk-core' ),
                    __( 'diese Adresse wurde bei Satoshis Kleinanzeigen für ein Konto eingetragen. Bestätige sie mit diesem Link, er gilt zwei Tage:', 'sk-core' ),
                    add_query_arg( self::PARAM, $user_id . '.' . $token, home_url( '/' ) ),
                    __( 'Warst du das nicht, ignoriere diese Mail einfach. Dann passiert nichts.', 'sk-core' ),
                    __( 'Viele Grüße', 'sk-core' ) . "\n" . get_bloginfo( 'name' ),
                ] ),
                [ 'Content-Type: text/plain; charset=UTF-8' ]
            );
        }

        return true;
    }

    /** The address waiting for confirmation, '' if there is none. */
    public static function pending( int $user_id ): string {
        $pending = get_user_meta( $user_id, self::META, true );

        return is_array( $pending ) && $pending['expires'] > time() ? (string) $pending['email'] : '';
    }

    public static function handle_link(): void {
        if ( empty( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) ) {
            return;
        }

        nocache_headers();

        $ok = self::confirm( sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) );

        wp_die(
            esc_html( $ok
                ? __( 'Deine E-Mail-Adresse ist bestätigt.', 'sk-core' )
                : __( 'Dieser Link ist abgelaufen oder wurde schon benutzt. Trag die Adresse in deiner Shop Info nochmal ein.', 'sk-core' ) ),
            esc_html__( 'E-Mail-Adresse', 'sk-core' ),
            [
                'response'  => $ok ? 200 : 410,
                'link_url'  => esc_url( home_url( '/dashboard/' ) ),
                'link_text' => esc_html__( 'Zum Dashboard', 'sk-core' ),
            ]
        );
    }

    /**
     * @param string $link "<user id>.<token>" from the mail.
     */
    public static function confirm( string $link ): bool {
        if ( ! preg_match( '/^(\d+)\.([0-9a-f]{40})$/', $link, $m ) ) {
            return false;
        }

        $user_id = (int) $m[1];
        $pending = get_user_meta( $user_id, self::META, true );

        if ( ! is_array( $pending )
            || $pending['expires'] < time()
            || ! hash_equals( $pending['hash'], hash( 'sha256', $m[2] ) )
            || email_exists( $pending['email'] ) ) {
            return false;
        }

        delete_user_meta( $user_id, self::META );

        if ( is_wp_error( wp_update_user( [ 'ID' => $user_id, 'user_email' => $pending['email'] ] ) ) ) {
            return false;
        }

        $settings = get_user_meta( $user_id, 'sk_profile_settings', true );
        $settings = is_array( $settings ) ? $settings : [];

        $settings['setting_email'] = $pending['email'];
        update_user_meta( $user_id, 'sk_profile_settings', $settings );

        return true;
    }
}

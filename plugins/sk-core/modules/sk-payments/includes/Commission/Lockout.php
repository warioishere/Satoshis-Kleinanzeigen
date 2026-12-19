<?php

namespace SK\Modules\Payments\Commission;

use SK\Core\Vendor\Suspension;

defined( 'ABSPATH' ) || exit;

/**
 * The lock for accounts with overdue fees.
 *
 * Signing in keeps working with every method — Lightning, Nostr, Bitcoin
 * address, recovery code — but leads nowhere except to the payment page. One
 * gate behind all logins instead of a check in each of them, and the vendor has
 * proven who they are before they get to see an amount.
 */
final class Lockout {

    public function __construct() {
        // 1: after Checkout::handle_post(), before any page renders.
        add_action( 'template_redirect', [ __CLASS__, 'gate_page' ], 1 );
        add_action( 'admin_init', [ __CLASS__, 'gate_admin' ], 1 );
        add_filter( 'rest_pre_dispatch', [ __CLASS__, 'gate_rest' ], 10, 3 );
    }

    public static function is_locked( int $user_id ): bool {
        return $user_id
            && Enforcement::is_enabled()
            && Suspension::is_suspended_by( $user_id, Suspension::SOURCE_COMMISSION )
            && ! user_can( $user_id, 'manage_options' );
    }

    public static function gate_page(): void {
        $user_id = get_current_user_id();

        // What the lock is based on, and how to reach us, stays readable.
        if ( ! self::is_locked( $user_id ) || is_page( [ 'nutzungsbedingungen', 'impressum-datenschutz', 'faq' ] ) ) {
            return;
        }

        // Reported sales do not count; nothing left to pay means no lock.
        $open = Generator::unpaid( $user_id );

        if ( ! $open['count'] ) {
            Enforcement::review( $user_id );
            return;
        }

        nocache_headers();
        defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );

        // Whatever address this is, it exists and is not an error.
        global $wp_query;
        $wp_query->is_404 = false;
        status_header( 200 );

        require SK_PAYMENTS_TEMPLATES . '/locked.php';
        exit;
    }

    public static function gate_admin(): void {
        if ( ! self::is_locked( get_current_user_id() ) ) {
            return;
        }

        if ( wp_doing_ajax() ) {
            wp_send_json_error( [ 'message' => self::message() ], 403 );
        }

        wp_safe_redirect( home_url( '/' ) );
        exit;
    }

    public static function gate_rest( $result, $server, $request ) {
        // Every route, not only ours: core and WooCommerce can write too.
        if ( ! self::is_locked( get_current_user_id() ) ) {
            return $result;
        }

        return new \WP_Error( 'sk_locked', self::message(), [ 'status' => 403 ] );
    }

    private static function message(): string {
        return __( 'Dein Konto ist wegen offener Verkaufsgebühren gesperrt.', 'sk-core' );
    }
}

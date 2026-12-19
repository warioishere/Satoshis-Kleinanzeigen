<?php

namespace SK\Modules\Payments\Commission;

use SK\Core\FreePack;

defined( 'ABSPATH' ) || exit;

/**
 * The sales fee: one row per confirmed sale.
 *
 * The row is written the moment the payment is confirmed, so the rate is the
 * one that applied at the sale and the vendor sees the fee right away. It
 * becomes due a week later (see Enforcement) and is paid through Checkout.
 */
class Generator {

    /** When the fee was switched on; listings from before are left alone. */
    const OPTION_SINCE = 'sk_commission_since';

    /** Days between the sale and the fee being due. */
    const DUE_DAYS = 7;

    const OPEN_STATES = [ 'pending', 'invoiced' ];

    public function __construct() {
        // 5: before the sale mail goes out, which names the fee.
        add_action( 'sk_payment_confirmed', [ __CLASS__, 'create_for_payment' ], 5, 1 );

        add_action( 'sk_commission_check', [ Enforcement::class, 'process' ] );
        if ( ! wp_next_scheduled( 'sk_commission_check' ) ) {
            wp_schedule_event( time(), 'six_hours', 'sk_commission_check' );
        }

        // Merging two accounts deletes one of them; its fees move along.
        add_action( 'deleted_user', [ __CLASS__, 'reassign' ], 10, 2 );

        add_action( 'admin_menu', [ $this, 'add_admin_page' ], 21 );
        add_action( 'admin_post_sk_commission_waive', [ __CLASS__, 'handle_waive' ] );
        add_action( 'sk_after_saving_settings', [ Enforcement::class, 'lift_if_off' ] );

        self::track_since();
    }

    private static function track_since(): void {
        $since = get_option( self::OPTION_SINCE );

        if ( self::is_enabled() && ! $since ) {
            update_option( self::OPTION_SINCE, current_time( 'mysql' ) );
        } elseif ( ! self::is_enabled() && $since ) {
            delete_option( self::OPTION_SINCE );
        }
    }

    public static function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'sk_commissions';
    }

    public static function is_enabled(): bool {
        return sk_get_option( 'sk_commission_enabled', 'sk_lightning', 'off' ) === 'on';
    }

    /** Percentage for this vendor: lower with a paid package. */
    public static function get_rate( int $vendor_id = 0 ): float {
        $rate = $vendor_id && FreePack::has_paid_pack( $vendor_id )
            ? self::number( 'sk_commission_rate_abo', 2.5 )
            : self::number( 'sk_commission_rate', 5 );

        return min( 20.0, $rate );
    }

    public static function get_cap(): int {
        return (int) self::number( 'sk_commission_max', 250000 );
    }

    /** A setting left empty or saved as nonsense means the default, not 0. */
    private static function number( string $name, float $default ): float {
        $value = str_replace( ',', '.', trim( (string) sk_get_option( $name, 'sk_lightning', $default ) ) );

        return is_numeric( $value ) && $value >= 0 ? (float) $value : $default;
    }

    /**
     * Fee in sats for a sale.
     *
     * @param int $cap Upper limit per sale, 0 for none.
     */
    public static function calculate( int $sats, float $rate, int $cap ): int {
        if ( $sats <= 0 || $rate <= 0 ) {
            return 0;
        }

        $fee = (int) max( 1, round( $sats * $rate / 100 ) );

        return $cap > 0 ? min( $fee, $cap ) : $fee;
    }

    public static function create_for_payment( $payment_hash ): void {
        if ( ! self::is_enabled() ) {
            return;
        }

        global $wpdb;

        $payment = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sk_lightning_payments WHERE payment_hash = %s",
            (string) $payment_hash
        ) );

        // The escrow charges its own service fee.
        if ( ! $payment || 'escrow' === $payment->context ) {
            return;
        }

        $vendor_id = (int) $payment->vendor_id;
        $rate      = self::get_rate( $vendor_id );
        $fee       = self::calculate( (int) $payment->amount_sats, $rate, self::get_cap() );

        if ( $fee < 1 ) {
            return;
        }

        // payment_hash is unique, a second confirmation changes nothing.
        $stored = $wpdb->query( $wpdb->prepare(
            'INSERT IGNORE INTO ' . self::table() . "
             ( payment_id, payment_hash, vendor_id, original_amount_sats, commission_rate, commission_sats, status, created_at )
             VALUES ( %d, %s, %d, %d, %f, %d, 'pending', %s )",
            $payment->id,
            $payment->payment_hash,
            $vendor_id,
            $payment->amount_sats,
            $rate,
            $fee,
            current_time( 'mysql' )
        ) );

        if ( false === $stored ) {
            error_log( '[SK Payments] no fee booked for payment ' . $payment->id . ': ' . $wpdb->last_error );
        }
    }

    /**
     * The fee booked for a sale, 0 if there is none.
     */
    public static function fee_for( string $payment_hash ): int {
        if ( ! self::is_enabled() ) {
            return 0;
        }

        global $wpdb;

        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT commission_sats FROM ' . self::table() . ' WHERE payment_hash = %s',
            $payment_hash
        ) );
    }

    /**
     * Open fees of a vendor.
     *
     * A sale the buyer has reported, or one that was refunded, is not counted:
     * while a problem is open the fee waits.
     *
     * @param bool $due_only Only fees past the seven days.
     * @return array{ids:int[],sats:int,count:int}
     */
    public static function unpaid( int $vendor_id, bool $due_only = false ): array {
        global $wpdb;

        $before = $due_only ? time() - self::DUE_DAYS * DAY_IN_SECONDS : time() + DAY_IN_SECONDS;

        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT c.id, c.commission_sats FROM ' . self::table() . " c
             LEFT JOIN {$wpdb->prefix}sk_lightning_payments p ON p.payment_hash = c.payment_hash
             WHERE c.vendor_id = %d AND c.status IN ( 'pending', 'invoiced' ) AND c.created_at <= %s
             AND ( p.status IS NULL OR p.status NOT IN ( 'disputed', 'refunded' ) )
             ORDER BY c.id",
            $vendor_id,
            wp_date( 'Y-m-d H:i:s', $before )
        ) );

        return [
            'ids'   => array_map( 'intval', wp_list_pluck( $rows, 'id' ) ),
            'sats'  => (int) array_sum( wp_list_pluck( $rows, 'commission_sats' ) ),
            'count' => count( $rows ),
        ];
    }

    /**
     * Vendors with at least one fee that is due.
     *
     * @return int[]
     */
    public static function vendors_due(): array {
        global $wpdb;

        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT DISTINCT vendor_id FROM ' . self::table() . "
             WHERE status IN ( 'pending', 'invoiced' ) AND created_at <= %s",
            wp_date( 'Y-m-d H:i:s', time() - self::DUE_DAYS * DAY_IN_SECONDS )
        ) );

        return array_map( 'intval', $ids );
    }

    /**
     * Close fees, whoever they belong to by now.
     *
     * @param int[]  $ids
     * @param string $status 'paid' or 'waived'.
     * @return int Rows that were still open.
     */
    public static function close( array $ids, string $status ): int {
        $ids = array_filter( array_map( 'intval', $ids ) );

        if ( ! $ids ) {
            return 0;
        }

        global $wpdb;

        $in      = implode( ',', $ids );
        $vendors = $wpdb->get_col( 'SELECT DISTINCT vendor_id FROM ' . self::table() . " WHERE id IN ( {$in} )" );

        $closed = (int) $wpdb->query( $wpdb->prepare(
            'UPDATE ' . self::table() . " SET status = %s, paid_at = %s
             WHERE status IN ( 'pending', 'invoiced' ) AND id IN ( {$in} )",
            $status,
            current_time( 'mysql' )
        ) );

        foreach ( $vendors as $vendor_id ) {
            // The reminders were about this fee; another one starts afresh.
            Enforcement::restart( (int) $vendor_id );
            Enforcement::review( (int) $vendor_id );
        }

        return $closed;
    }

    /**
     * An account was deleted: its sales and fees go to the one it was merged
     * into, or the fees are written off.
     */
    public static function reassign( $user_id, $reassign = null ): void {
        global $wpdb;

        $user_id = (int) $user_id;

        if ( ! $reassign ) {
            $wpdb->query( $wpdb->prepare(
                'UPDATE ' . self::table() . " SET status = 'waived' WHERE vendor_id = %d AND status IN ( 'pending', 'invoiced' )",
                $user_id
            ) );
            return;
        }

        $wpdb->update( self::table(), [ 'vendor_id' => (int) $reassign ], [ 'vendor_id' => $user_id ] );

        foreach ( [ 'vendor_id', 'buyer_id' ] as $column ) {
            $wpdb->update( $wpdb->prefix . 'sk_lightning_payments', [ $column => (int) $reassign ], [ $column => $user_id ] );
        }
    }

    public function add_admin_page() {
        if ( ! self::is_enabled() ) {
            return;
        }

        add_submenu_page(
            'sk',
            'Verkaufsgebühren',
            'Verkaufsgebühren',
            'manage_options',
            'sk-commissions',
            [ $this, 'render_admin_page' ]
        );
    }

    public function render_admin_page() {
        require SK_PAYMENTS_TEMPLATES . '/admin-commissions.php';
    }

    public static function handle_waive(): void {
        $id = absint( $_POST['commission_id'] ?? 0 );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        check_admin_referer( 'sk_commission_waive_' . $id );

        self::close( [ $id ], 'waived' );

        wp_safe_redirect( admin_url( 'admin.php?page=sk-commissions' ) );
        exit;
    }

    /**
     * Create the commissions table.
     */
    public static function create_table() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $table   = self::table();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            payment_id BIGINT UNSIGNED NOT NULL,
            payment_hash VARCHAR(64) NOT NULL,
            vendor_id BIGINT UNSIGNED NOT NULL,
            original_amount_sats BIGINT UNSIGNED NOT NULL,
            commission_rate DECIMAL(5,2) NOT NULL,
            commission_sats BIGINT UNSIGNED NOT NULL,
            invoice_payment_request TEXT NULL,
            invoice_payment_hash VARCHAR(64) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            paid_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY payment_hash (payment_hash),
            KEY vendor_id (vendor_id),
            KEY status (status)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Get commission stats for admin dashboard.
     */
    public static function get_stats(): array {
        global $wpdb;

        $stats = [ 'total' => 0, 'paid' => 0, 'open' => 0, 'waived' => 0, 'paid_sats' => 0, 'unpaid_sats' => 0 ];

        $rows = $wpdb->get_results( 'SELECT status, COUNT(*) AS n, SUM(commission_sats) AS sats FROM ' . self::table() . ' GROUP BY status' );

        foreach ( (array) $rows as $row ) {
            $stats['total'] += (int) $row->n;

            if ( in_array( $row->status, self::OPEN_STATES, true ) ) {
                $stats['open']        += (int) $row->n;
                $stats['unpaid_sats'] += (int) $row->sats;
            } elseif ( 'paid' === $row->status ) {
                $stats['paid']      = (int) $row->n;
                $stats['paid_sats'] = (int) $row->sats;
            } elseif ( 'waived' === $row->status ) {
                $stats['waived'] = (int) $row->n;
            }
        }

        return $stats;
    }
}

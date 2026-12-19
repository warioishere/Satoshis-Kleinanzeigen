<?php

namespace SK\Modules\Payments;

use SK\Modules\Payments\REST\LightningController;

defined( 'ABSPATH' ) || exit;

/**
 * Looks for settled payments without a browser being open.
 *
 * Settlement used to be noticed only while the buyer or the vendor had the
 * payment window on screen. Whoever paid and closed the tab left a row that
 * turned "expired" — no mail, no reputation, no fee for a sale that did happen.
 *
 * Fresh rows are asked on every run, older ones once an hour. A row expires
 * only after its wallet said "unpaid"; silence is not an answer.
 *
 * The wallets belong to the vendors, so one of them may answer slowly, wrongly
 * or never. None of that may cost the others their check.
 */
final class Sweep {

    const HOOK = 'sk_payments_sweep';

    /** An invoice can stay payable for a day. */
    const LIGHTNING_HOURS = 25;
    const ONCHAIN_HOURS   = 48;

    /** When to give up on a wallet that never answers. */
    const UNKNOWN_HOURS = 72;

    /** Stop well before the next run starts. */
    const BUDGET_SECONDS = 120;

    /** Rows of one vendor per run. */
    const MAX_PER_VENDOR = 20;

    public function __construct() {
        add_filter( 'cron_schedules', [ __CLASS__, 'add_interval' ] );
        add_action( self::HOOK, [ __CLASS__, 'run' ] );

        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time(), 'sk_five_minutes', self::HOOK );
        }
    }

    public static function add_interval( $schedules ) {
        $schedules['sk_five_minutes'] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => __( 'Alle 5 Minuten', 'sk-core' ),
        ];

        return $schedules;
    }

    /**
     * @param int $vendor_id Check all open rows of this vendor only.
     */
    public static function run( $vendor_id = 0 ): void {
        global $wpdb;

        $table     = $wpdb->prefix . 'sk_lightning_payments';
        $start     = time();
        $vendor_id = (int) $vendor_id;

        // Escrow rows have their own cron and their own deadlines. Random
        // order: with any fixed one, whoever sits at the front could keep the
        // rest from ever being reached.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status = 'pending' AND context != 'escrow'
             AND ( vendor_id = %d OR ( %d = 0 AND ( created_at > %s OR MOD( id, 12 ) = %d ) ) )
             ORDER BY RAND() LIMIT 500",
            $vendor_id,
            $vendor_id,
            wp_date( 'Y-m-d H:i:s', $start - HOUR_IN_SECONDS ),
            (int) floor( $start / ( 5 * MINUTE_IN_SECONDS ) ) % 12
        ) );

        $controller = new LightningController();
        $done       = [];

        foreach ( $rows as $row ) {
            if ( time() - $start > self::BUDGET_SECONDS ) {
                return;
            }

            $vendor = (int) $row->vendor_id;
            $busy   = 'sk_sweep_busy_' . $vendor;

            if ( ( $done[ $vendor ] ?? 0 ) >= self::MAX_PER_VENDOR || get_transient( $busy ) ) {
                continue;
            }

            $done[ $vendor ] = ( $done[ $vendor ] ?? 0 ) + 1;

            // Outlives a process that hangs or dies on this vendor's wallet:
            // the next runs leave it alone for an hour.
            set_transient( $busy, 1, HOUR_IN_SECONDS );
            $asked = microtime( true );

            try {
                self::check( $controller, $row, $start );
            } catch ( \Throwable $e ) {
                error_log( '[SK Payments] sweep, row ' . $row->id . ': ' . $e->getMessage() );
            }

            // Too slow to be asked about its other rows this time.
            if ( microtime( true ) - $asked > 12 ) {
                $done[ $vendor ] = self::MAX_PER_VENDOR;
            }

            delete_transient( $busy );
        }
    }

    private static function check( LightningController $controller, object $row, int $now ): void {
        global $wpdb;

        $onchain = 'onchain' === $row->context;
        $data    = $onchain
            ? $controller->poll_onchain( $row )->get_data()
            : $controller->poll_payment( $row )->get_data();

        if ( 'pending' !== ( $data['status'] ?? '' ) || ! empty( $data['in_mempool'] ) ) {
            return;
        }

        $hours = $onchain ? self::ONCHAIN_HOURS : self::LIGHTNING_HOURS;
        $hours = ! empty( $data['unknown'] ) ? self::UNKNOWN_HOURS : $hours;

        if ( sk_to_utc_timestamp( $row->created_at ) < $now - $hours * HOUR_IN_SECONDS ) {
            $wpdb->update( $wpdb->prefix . 'sk_lightning_payments', [ 'status' => 'expired' ], [ 'id' => $row->id, 'status' => 'pending' ] );
        }
    }
}

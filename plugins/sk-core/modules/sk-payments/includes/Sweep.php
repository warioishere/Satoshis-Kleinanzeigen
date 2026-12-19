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
 * Fresh rows are asked on every run, older ones once an hour. A row only
 * expires after it has been asked one last time.
 */
final class Sweep {

    const HOOK = 'sk_payments_sweep';

    /** An invoice can stay payable for a day. */
    const LIGHTNING_HOURS = 25;
    const ONCHAIN_HOURS   = 48;

    /** Stop well before the next run starts. */
    const BUDGET_SECONDS = 120;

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

    public static function run(): void {
        global $wpdb;

        $table = $wpdb->prefix . 'sk_lightning_payments';
        $start = time();

        // Escrow rows have their own cron and their own deadlines.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status = 'pending' AND context != 'escrow'
             AND ( created_at > %s OR MOD( id, 12 ) = %d )
             ORDER BY id DESC LIMIT 200",
            wp_date( 'Y-m-d H:i:s', $start - HOUR_IN_SECONDS ),
            (int) floor( $start / ( 5 * MINUTE_IN_SECONDS ) ) % 12
        ) );

        if ( ! $rows ) {
            return;
        }

        // The REST file is only required when the REST API boots.
        require_once SK_PAYMENTS_INCLUDES . '/REST/LightningController.php';
        $controller = new LightningController();

        foreach ( $rows as $row ) {
            if ( time() - $start > self::BUDGET_SECONDS ) {
                return;
            }

            $onchain = 'onchain' === $row->context;
            $data    = $onchain
                ? $controller->poll_onchain( $row )->get_data()
                : $controller->poll_payment( $row )->get_data();

            if ( 'pending' !== ( $data['status'] ?? '' ) || ! empty( $data['in_mempool'] ) ) {
                continue;
            }

            $hours = $onchain ? self::ONCHAIN_HOURS : self::LIGHTNING_HOURS;

            if ( sk_to_utc_timestamp( $row->created_at ) < $start - $hours * HOUR_IN_SECONDS ) {
                $wpdb->update( $table, [ 'status' => 'expired' ], [ 'id' => $row->id, 'status' => 'pending' ] );
            }
        }
    }
}

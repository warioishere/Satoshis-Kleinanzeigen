<?php
/**
 * Admin template: sales fees
 */
defined( 'ABSPATH' ) || exit;

use SK\Core\Vendor\Suspension;
use SK\Modules\Payments\Commission\Generator;

global $wpdb;

$stats    = Generator::get_stats();
$page_url = admin_url( 'admin.php?page=sk-commissions' );
$filter   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
$filters  = [ '' => 'Alle', 'pending' => 'Offen', 'paid' => 'Bezahlt', 'waived' => 'Erlassen' ];

$rows = $wpdb->get_results( $wpdb->prepare(
    'SELECT c.*, p.product_id, p.context, p.status AS payment_status
     FROM ' . Generator::table() . " c
     LEFT JOIN {$wpdb->prefix}sk_lightning_payments p ON p.payment_hash = c.payment_hash
     WHERE ( %s = '' OR c.status = %s )
     ORDER BY c.created_at DESC LIMIT 100",
    $filter,
    $filter
) );

$fee_labels     = [ 'pending' => 'Offen', 'invoiced' => 'Offen', 'paid' => 'Bezahlt', 'waived' => 'Erlassen' ];
$payment_labels = [ 'confirmed' => 'Bezahlt', 'delivered' => 'Erhalten', 'disputed' => 'Problem — Gebühr ruht', 'refunded' => 'Erstattet — Gebühr ruht' ];
$cards          = [
    'Gesamt'        => $stats['total'],
    'Bezahlt'       => $stats['paid'],
    'Offen'         => $stats['open'],
    'Erlassen'      => $stats['waived'],
    'Sats erhalten' => $stats['paid_sats'],
    'Sats offen'    => $stats['unpaid_sats'],
];
?>
<div class="wrap">
    <h1>Verkaufsgebühren (<?php echo esc_html( Generator::get_rate() ); ?> %)</h1>

    <div class="card" style="max-width:100%;margin-bottom:20px;display:flex;gap:30px;flex-wrap:wrap;">
        <?php foreach ( $cards as $label => $value ) : ?>
            <div>
                <div style="font-size:24px;font-weight:bold;"><?php echo esc_html( number_format_i18n( $value ) ); ?></div>
                <div><?php echo esc_html( $label ); ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <p>
        <?php foreach ( $filters as $key => $label ) : ?>
            <a href="<?php echo esc_url( $key ? add_query_arg( 'status', $key, $page_url ) : $page_url ); ?>" class="button <?php echo $filter === $key ? 'button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></a>
        <?php endforeach; ?>
    </p>

    <?php if ( ! $rows ) : ?>
        <p>Keine Gebühren gefunden.</p>
    <?php else : ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th>Datum</th>
                    <th>Anbieter</th>
                    <th>Inserat</th>
                    <th>Verkauf (Sats)</th>
                    <th>Satz</th>
                    <th>Gebühr (Sats)</th>
                    <th>Verkauf</th>
                    <th>Gebühr</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ( $rows as $row ) :
                $user   = get_userdata( $row->vendor_id );
                $locked = Suspension::is_suspended_by( (int) $row->vendor_id, Suspension::SOURCE_COMMISSION );
                ?>
                <tr>
                    <td><?php echo esc_html( mysql2date( 'd.m.Y H:i', $row->created_at ) ); ?></td>
                    <td>
                        <a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . (int) $row->vendor_id ) ); ?>"><?php echo esc_html( $user ? $user->display_name : '#' . $row->vendor_id ); ?></a>
                        <?php echo $locked ? '<strong>(gesperrt)</strong>' : ''; ?>
                    </td>
                    <td><?php echo esc_html( $row->product_id ? get_the_title( $row->product_id ) : '—' ); ?></td>
                    <td><?php echo esc_html( number_format_i18n( $row->original_amount_sats ) ); ?></td>
                    <td><?php echo esc_html( (float) $row->commission_rate ); ?> %</td>
                    <td><strong><?php echo esc_html( number_format_i18n( $row->commission_sats ) ); ?></strong></td>
                    <td><?php echo esc_html( $payment_labels[ $row->payment_status ] ?? ( $row->payment_status ?? '—' ) ); ?></td>
                    <td><?php echo esc_html( $fee_labels[ $row->status ] ?? $row->status ); ?></td>
                    <td>
                        <?php if ( in_array( $row->status, Generator::OPEN_STATES, true ) ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Diese Gebühr erlassen?');">
                                <input type="hidden" name="action" value="sk_commission_waive">
                                <input type="hidden" name="commission_id" value="<?php echo (int) $row->id; ?>">
                                <?php wp_nonce_field( 'sk_commission_waive_' . (int) $row->id ); ?>
                                <button type="submit" class="button button-small">Erlassen</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

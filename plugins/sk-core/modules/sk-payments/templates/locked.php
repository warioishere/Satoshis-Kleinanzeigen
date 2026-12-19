<?php
/**
 * The only page a locked account gets to see.
 *
 * @var array $open Open fees: ids, sats, count.
 */

defined( 'ABSPATH' ) || exit;

use SK\Modules\Payments\Commission\Checkout;

get_header();
?>
<div class="content-container site-container">
    <main id="primary" class="site-main skp-locked">
        <h1><?php esc_html_e( 'Dein Konto ist gesperrt', 'sk-core' ); ?></h1>
        <p>
            <?php
            printf(
                /* translators: 1: number of sales, 2: sats */
                esc_html( _n( 'Für %1$d Verkauf ist noch eine Verkaufsgebühr von %2$s Sats offen.', 'Für %1$d Verkäufe sind noch Verkaufsgebühren von zusammen %2$s Sats offen.', $open['count'], 'sk-core' ) ),
                (int) $open['count'],
                esc_html( number_format_i18n( $open['sats'] ) )
            );
            ?>
        </p>
        <p><?php esc_html_e( 'Sobald die Zahlung bestätigt ist, ist dein Konto wieder frei und deine Inserate sind wieder online. Mit Lightning dauert das nur Sekunden.', 'sk-core' ); ?></p>
        <?php if ( isset( $_GET['sk_fee_error'] ) ) : ?>
            <p class="sk-alert sk-alert-danger"><?php esc_html_e( 'Die Rechnung konnte gerade nicht erstellt werden. Bitte versuche es in einer Minute nochmal.', 'sk-core' ); ?></p>
        <?php endif; ?>
        <?php Checkout::render_button( $open['sats'] ); ?>
        <p>
            <?php
            printf(
                /* translators: %s: mail link */
                esc_html__( 'War ein Verkauf rückgängig gemacht oder stimmt etwas nicht? Schreib uns an %s.', 'sk-core' ),
                '<a href="mailto:info@satoshiskleinanzeigen.space">info@satoshiskleinanzeigen.space</a>'
            );
            ?>
        </p>
        <p class="skp-locked__links">
            <a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Schon bezahlt? Seite neu laden', 'sk-core' ); ?></a>
            · <a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Abmelden', 'sk-core' ); ?></a>
        </p>
    </main>
</div>
<?php
get_footer();

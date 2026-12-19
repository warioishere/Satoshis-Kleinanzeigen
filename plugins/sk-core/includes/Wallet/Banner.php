<?php

namespace SK\Core\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard banner for sellers who cannot be paid through the site yet, or
 * whom no mail reaches.
 *
 * Stays until both are in place, so it has no close button.
 */
final class Banner {

    public function __construct() {
        add_action( 'sk_dashboard_content_inside_before', [ __CLASS__, 'render' ], 4 );
    }

    public static function render(): void {
        $user_id = get_current_user_id();

        if ( ! $user_id || ! Settings::enabled() || ! sk_module_active( 'sk_payments' ) || ! sk_is_user_seller( $user_id ) ) {
            return;
        }

        // The onboarding asks for it itself.
        if ( get_user_meta( $user_id, 'uob_show_onboarding', true ) === 'yes' ) {
            return;
        }

        // On the settings page the fields themselves are right there.
        global $wp;
        if ( 'store' === ( $wp->query_vars['settings'] ?? '' ) ) {
            return;
        }

        $wallet  = Settings::can_receive( $user_id );
        $mailbox = Settings::has_mailbox( $user_id );

        if ( $wallet && $mailbox ) {
            return;
        }

        $url = sk_get_navigation_url( 'settings/store' );
        ?>
        <div class="sk-alert sk-alert-warning sk-wallet-banner">
            <div class="sk-wallet-banner__text">
                <?php if ( ! $wallet ) : ?>
                    <strong><i class="fas fa-wallet"></i> <?php esc_html_e( 'Hinterlege eine Wallet, damit Käufer bei dir bezahlen können', 'sk-core' ); ?></strong>
                    <p>
                        <?php
                        Settings::get_lightning_address( $user_id ) !== ''
                            ? esc_html_e( 'Deine hinterlegte Lightning-Adresse kann uns nicht bestätigen, ob eine Rechnung bezahlt wurde. Deshalb haben deine Inserate keinen Kaufknopf.', 'sk-core' )
                            : esc_html_e( 'Ohne Wallet haben deine Inserate keinen Kaufknopf.', 'sk-core' );
                        ?>
                    </p>
                    <p><?php echo wp_kses( self::wallet_hint(), [ 'strong' => [] ] ); ?></p>
                <?php endif; ?>
                <?php if ( \SK\Modules\Payments\Commission\Generator::is_enabled() ) : ?>
                    <p><?php esc_html_e( 'Neue Inserate kannst du erst danach veröffentlichen. Deine bestehenden bleiben online.', 'sk-core' ); ?></p>
                <?php endif; ?>
                <?php if ( ! $mailbox && \SK\Core\Vendor\Mailbox::pending( $user_id ) !== '' ) : ?>
                    <strong><i class="fas fa-envelope"></i> <?php esc_html_e( 'Bestätige deine E-Mail-Adresse', 'sk-core' ); ?></strong>
                    <p>
                        <?php
                        /* translators: %s: e-mail address */
                        printf( esc_html__( 'Wir haben einen Link an %s geschickt. Nichts bekommen? Schau im Spam-Ordner nach oder trag die Adresse nochmal ein.', 'sk-core' ), esc_html( \SK\Core\Vendor\Mailbox::pending( $user_id ) ) );
                        ?>
                    </p>
                <?php elseif ( ! $mailbox ) : ?>
                    <strong><i class="fas fa-envelope"></i> <?php esc_html_e( 'Hinterlege eine E-Mail-Adresse', 'sk-core' ); ?></strong>
                    <p><?php esc_html_e( 'Sonst erfährst du nichts von Bestellungen und Nachrichten. Sie wird nur öffentlich angezeigt, wenn du das einstellst.', 'sk-core' ); ?></p>
                <?php endif; ?>
            </div>
            <a class="sk-btn sk-btn-btc sk-btn-sm" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Jetzt hinterlegen', 'sk-core' ); ?></a>
        </div>
        <?php
    }

    /**
     * Which wallets work — measured, not taken from their websites.
     */
    public static function wallet_hint(): string {
        return __( '<strong>Getestet und geeignet:</strong> Alby, Blink, Coinos, Stacker.News und ein eigener BTCPay-Server, oder jede Wallet mit NWC oder LNDHub. <strong>Nicht geeignet</strong> sind die Adressen von Wallet of Satoshi, ZBD, Fountain und LNbits.', 'sk-core' );
    }
}

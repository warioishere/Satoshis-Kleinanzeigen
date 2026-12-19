<?php

namespace SK\Modules\Payments\Commission;

use SK\Core\BuyNow;
use SK\Core\Emails\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Paying open fees through BTCPay.
 *
 * Same path as boosts and sponsor top-ups: a WooCommerce order for a hidden
 * carrier product. One order covers everything that is open, and each click
 * leads to an invoice that is still valid.
 */
final class Checkout {

    const OPTION_PRODUCT = 'sk_commission_product_id';
    const ORDER_VENDOR   = '_sk_fee_vendor_id';
    const ORDER_IDS      = '_sk_fee_ids';

    const FIELD = 'sk_pay_fees';
    const NONCE = 'sk_pay_fees_nonce';

    public function __construct() {
        // 0: ahead of the lock, which would otherwise swallow the request.
        add_action( 'template_redirect', [ __CLASS__, 'handle_post' ], 0 );

        // Depending on the gateway one or the other fires.
        add_action( 'woocommerce_payment_complete', [ __CLASS__, 'on_paid' ], 20 );
        add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'on_paid' ], 20 );
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'on_paid' ], 20 );
    }

    public static function render_button( int $sats ): void {
        ?>
        <form method="post" action="<?php echo esc_url( home_url( '/' ) ); ?>" class="skp-fee-pay">
            <?php wp_nonce_field( self::FIELD, self::NONCE ); ?>
            <button type="submit" name="<?php echo esc_attr( self::FIELD ); ?>" value="1" class="sk-btn sk-btn-btc">
                <i class="fas fa-bolt"></i>
                <?php
                /* translators: %s: amount in sats */
                printf( esc_html__( '%s Sats jetzt bezahlen', 'sk-core' ), esc_html( number_format_i18n( $sats ) ) );
                ?>
            </button>
        </form>
        <?php
    }

    public static function handle_post(): void {
        if ( empty( $_POST[ self::FIELD ] ) || ! is_user_logged_in() ) {
            return;
        }

        $back = sk_get_navigation_url( 'lightning-transactions' );
        $back = add_query_arg( 'tab', 'commissions', $back );

        if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ?? '' ) ), self::FIELD ) ) {
            wp_safe_redirect( $back );
            exit;
        }

        $url = self::invoice_url( get_current_user_id() );

        if ( is_wp_error( $url ) ) {
            wp_safe_redirect( add_query_arg( 'sk_fee_error', '1', $back ) );
            exit;
        }

        // Leads to our own BTCPay server, the address comes from its settings.
        wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    /**
     * @return string|\WP_Error
     */
    private static function invoice_url( int $vendor_id ) {
        $open = Generator::unpaid( $vendor_id );

        if ( ! $open['ids'] ) {
            return new \WP_Error( 'sk_fee_none', __( 'Es ist nichts offen.', 'sk-core' ) );
        }

        if ( ! sk_rate_limit( 'fee-pay:' . $vendor_id, 5 ) ) {
            return new \WP_Error( 'sk_fee_rate', __( 'Zu viele Versuche. Bitte kurz warten.', 'sk-core' ) );
        }

        $order = self::order_for( $vendor_id, $open );

        if ( is_wp_error( $order ) ) {
            return $order;
        }

        $payment = BuyNow::pay_order( $order );

        return is_wp_error( $payment )
            ? $payment
            : $payment['btcpayUrl'] . '/i/' . rawurlencode( $payment['invoiceId'] );
    }

    /**
     * The unpaid order for exactly these fees, or a new one.
     *
     * Reused, so that clicking twice does not leave two payable invoices.
     *
     * @return \WC_Order|\WP_Error
     */
    private static function order_for( int $vendor_id, array $open ) {
        $ids = implode( ',', $open['ids'] );

        $pending = wc_get_orders( [
            'limit'      => 10,
            'status'     => [ 'pending', 'failed' ],
            'meta_key'   => self::ORDER_VENDOR,
            'meta_value' => $vendor_id,
        ] );

        foreach ( $pending as $order ) {
            if ( $order->get_meta( self::ORDER_IDS ) === $ids && (int) $order->get_total() === $open['sats'] ) {
                return $order;
            }
        }

        $product = wc_get_product( self::product_id() );

        if ( ! $product ) {
            return new \WP_Error( 'sk_fee_product', __( 'Trägerprodukt fehlt.', 'sk-core' ) );
        }

        try {
            $order = wc_create_order( [ 'customer_id' => $vendor_id ] );
            $order->add_product( $product, 1 );

            // The carrier product costs nothing, the amount sits on the item.
            foreach ( $order->get_items() as $item ) {
                $item->set_subtotal( $open['sats'] );
                $item->set_total( $open['sats'] );
                $item->save();
            }

            $user = get_userdata( $vendor_id );
            if ( $user && ! Manager::is_placeholder_email( $user->user_email ) ) {
                $order->set_billing_email( $user->user_email );
            }

            $order->set_payment_method( 'btcpaygf_default' );
            $order->update_meta_data( self::ORDER_VENDOR, $vendor_id );
            $order->update_meta_data( self::ORDER_IDS, $ids );
            $order->calculate_totals();
            $order->set_status( 'pending' );
            $order->save();

            return $order;
        } catch ( \Throwable $e ) {
            return new \WP_Error( 'sk_fee_order', $e->getMessage() );
        }
    }

    public static function on_paid( $order_id ): void {
        $order = wc_get_order( $order_id );

        if ( ! $order instanceof \WC_Order ) {
            return;
        }

        $vendor_id = (int) $order->get_meta( self::ORDER_VENDOR );

        if ( ! $vendor_id ) {
            return;
        }

        // Closing is bound to the open state, a second hook closes nothing.
        $closed = Generator::close( $vendor_id, explode( ',', (string) $order->get_meta( self::ORDER_IDS ) ), 'paid' );

        if ( $closed ) {
            $order->add_order_note( sprintf( '%d Verkaufsgebühr(en) beglichen.', $closed ) );
        }
    }

    /**
     * Hidden carrier product, created on demand.
     *
     * "private": publishing would announce it in the feed and on Telegram.
     */
    private static function product_id(): int {
        $id = (int) get_option( self::OPTION_PRODUCT );

        if ( $id > 0 && wc_get_product( $id ) ) {
            return $id;
        }

        $product = new \WC_Product_Simple();
        $product->set_name( __( 'Verkaufsgebühr', 'sk-core' ) );
        $product->set_status( 'private' );
        $product->set_catalog_visibility( 'hidden' );
        $product->set_virtual( true );
        $product->set_price( 0 );
        $product->set_regular_price( 0 );
        $id = (int) $product->save();

        // Created by a vendor's click, but it must not count as their listing.
        wp_update_post( [ 'ID' => $id, 'post_author' => 1 ] );
        update_option( self::OPTION_PRODUCT, $id );

        return $id;
    }
}

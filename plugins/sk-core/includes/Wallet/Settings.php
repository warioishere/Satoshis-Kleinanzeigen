<?php

namespace SK\Core\Wallet;

use SK\Core\Secret;

defined( 'ABSPATH' ) || exit;

/**
 * A user's wallet connections: onchain address or xpub, NWC, LNDHub,
 * Lightning address. Saved from the store settings form, validated and
 * testable here, and handed out as clients to whatever needs to mint or
 * check an invoice — instant purchase, zaps, the LNURL-pay endpoint.
 */
class Settings {

    /**
     * Site-wide switch (SK Admin → Einstellungen → Allgemein). Off hides the
     * form block, answers the LNURL endpoint with an error and makes every
     * has_…, get_…_client() and address getter below report "nothing
     * connected" — the getters included, because a caller that asks for the
     * address directly can mint an invoice with it, which is exactly what the
     * switch is there to stop.
     * Stored data is kept, so switching back on restores everything.
     */
    public static function enabled(): bool {
        return sk_get_option( 'wallet_connections', 'sk_general', 'on' ) === 'on';
    }

    public function __construct() {
        // Fields are rendered directly in the store-form.php template (no hook needed).
        add_action( 'sk_store_profile_saved', [ $this, 'save_field' ], 15, 3 );

        // AJAX test handlers.
        add_action( 'wp_ajax_skp_test_btcaddr', [ $this, 'ajax_test_btcaddr' ] );
        add_action( 'wp_ajax_skp_test_xpub', [ $this, 'ajax_test_xpub' ] );
        add_action( 'wp_ajax_skp_test_nwc', [ $this, 'ajax_test_nwc' ] );
        add_action( 'wp_ajax_skp_test_lndhub', [ $this, 'ajax_test_lndhub' ] );
        add_action( 'wp_ajax_skp_test_lnaddr', [ $this, 'ajax_test_lnaddr' ] );

        // Explanation modal for a rejected address, plus the message from the
        // last save attempt.
        add_action( 'wp_footer', [ $this, 'render_reject_modal' ] );

        // An address found on Nostr is adopted off the request: the check
        // behind it makes two outbound calls and must not sit in a login.
        add_action( 'sk_adopt_lnaddr', [ __CLASS__, 'adopt_discovered_address' ], 10, 2 );
    }

    /**
     * These endpoints exist so a vendor can check their own wallet settings.
     * Three of them reach out to a host the caller supplies, so they are for
     * sellers only and bounded — otherwise any account can use the site as an
     * unmetered request proxy.
     */
    private function guard_test_endpoint(): void {
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => 'Nicht eingeloggt.' ] );
        }

        $user_id = get_current_user_id();

        if ( ! function_exists( 'sk_is_user_seller' ) || ! sk_is_user_seller( $user_id ) ) {
            wp_send_json_error( [ 'message' => 'Nur für Anbieter.' ] );
        }

        if ( ! sk_rate_limit( 'wallet-test:' . $user_id, 10 ) ) {
            wp_send_json_error( [ 'message' => 'Zu viele Tests, bitte kurz warten.' ] );
        }
    }

    public function ajax_test_btcaddr() {
        check_ajax_referer( 'skp_test_connection', 'nonce' );
        $this->guard_test_endpoint();

        $value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
        if ( empty( $value ) ) {
            wp_send_json_error( [ 'message' => 'Keine Adresse angegeben.' ] );
        }

        if ( ! self::is_valid_btc_address( $value ) ) {
            wp_send_json_error( [ 'message' => 'Ungültiges Bitcoin-Adressformat.' ] );
        }

        wp_send_json_success( [ 'message' => 'Adresse gültig (' . self::get_btc_address_type( $value ) . ')' ] );
    }

    public function ajax_test_xpub() {
        check_ajax_referer( 'skp_test_connection', 'nonce' );
        $this->guard_test_endpoint();

        $value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
        if ( empty( $value ) ) {
            wp_send_json_error( [ 'message' => 'Kein xpub angegeben.' ] );
        }

        if ( ! self::is_valid_xpub( $value ) ) {
            wp_send_json_error( [ 'message' => 'Ungültiges xpub/ypub/zpub-Format.' ] );
        }

        // Try to derive a test address (index 0).
        $address = Onchain\XpubDerivation::derive_address( $value, 0 );
        if ( is_wp_error( $address ) ) {
            wp_send_json_error( [ 'message' => $address->get_error_message() ] );
        }

        wp_send_json_success( [ 'message' => 'xpub gültig — erste Adresse: ' . substr( $address, 0, 12 ) . '...' ] );
    }

    public function ajax_test_nwc() {
        check_ajax_referer( 'skp_test_connection', 'nonce' );
        $this->guard_test_endpoint();

        // sanitize_text_field() would drop the %XX of a URL-encoded relay.
        $value = trim( wp_strip_all_tags( (string) wp_unslash( $_POST['value'] ?? '' ) ) );
        if ( empty( $value ) ) {
            wp_send_json_error( [ 'message' => 'Kein NWC-String angegeben.' ] );
        }

        $client = NWC\Client::from_connection_string( $value );
        if ( is_wp_error( $client ) ) {
            wp_send_json_error( [ 'message' => $client->get_error_message() ] );
        }

        $info = $client->get_info();
        if ( is_wp_error( $info ) ) {
            wp_send_json_error( [ 'message' => 'Verbindung fehlgeschlagen: ' . $info->get_error_message() ] );
        }

        wp_send_json_success( [ 'message' => 'NWC-Verbindung erfolgreich' ] );
    }

    public function ajax_test_lndhub() {
        check_ajax_referer( 'skp_test_connection', 'nonce' );
        $this->guard_test_endpoint();

        $value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
        if ( empty( $value ) ) {
            wp_send_json_error( [ 'message' => 'Kein LNDHub-String angegeben.' ] );
        }

        $client = LNDHub\Client::from_connection_string( $value );
        if ( is_wp_error( $client ) ) {
            wp_send_json_error( [ 'message' => $client->get_error_message() ] );
        }

        $info = $client->get_info();
        if ( is_wp_error( $info ) ) {
            wp_send_json_error( [ 'message' => 'Authentifizierung fehlgeschlagen: ' . $info->get_error_message() ] );
        }

        wp_send_json_success( [ 'message' => 'LNDHub-Verbindung erfolgreich' ] );
    }

    /**
     * Output the explanation modal — only on the page with the shop data.
     */
    public function render_reject_modal(): void {
        if ( ! function_exists( 'sk_is_seller_dashboard' ) || ! sk_is_seller_dashboard() ) {
            return;
        }

        global $wp;

        if ( ( $wp->query_vars['settings'] ?? '' ) !== 'store' ) {
            return;
        }

        $user_id = get_current_user_id();
        $message = get_transient( 'skp_lnaddr_msg_' . $user_id );

        if ( $message ) {
            delete_transient( 'skp_lnaddr_msg_' . $user_id );
            printf(
                '<script>window.skpLnaddrRejected = %s;</script>',
                wp_json_encode( $message )
            );
        }

        include SK_CORE_DIR . '/templates/settings/lnaddr-reject-modal.php';
    }

    /**
     * Can this address prove a payment?
     *
     * LUD-21: the response to an invoice request carries a verify URL that
     * can later be queried to check whether the invoice was settled. Without
     * it, SK never learns whether payment happened — and without that, no
     * commission can be enforced. The buyer submitting a preimage proves the
     * same thing, but requires their cooperation and is therefore not
     * suitable as a basis.
     *
     * The probe uses the vendor's minimum amount, not a fixed value: many
     * wallets reject amounts that are too small, and a rejection would
     * otherwise look like a lack of support.
     *
     * @return true|\WP_Error true if provable; WP_Error with reason otherwise.
     */
    public static function check_lud21( string $address ) {
        $meta = LNURL\Resolver::resolve( $address );

        if ( is_wp_error( $meta ) ) {
            return new \WP_Error( 'lnaddr_unreachable', $meta->get_error_message() );
        }

        if ( empty( $meta['callback'] ) ) {
            return new \WP_Error( 'lnaddr_unreachable', __( 'Die Adresse antwortet nicht wie eine Lightning-Adresse.', 'sk-core' ) );
        }

        $amount = isset( $meta['minSendable'] ) ? (int) $meta['minSendable'] : 1000;
        $probe  = LNURL\Resolver::request_invoice( $meta['callback'], max( 1000, $amount ) );

        if ( is_wp_error( $probe ) ) {
            return new \WP_Error( 'lnaddr_unreachable', $probe->get_error_message() );
        }

        if ( empty( $probe['verify'] ) ) {
            return new \WP_Error( 'lnaddr_no_lud21', self::lud21_hint() );
        }

        return true;
    }

    /**
     * Take a Lightning address found in a vendor's Nostr profile into their
     * shop settings, so it shows in the field and counts everywhere else.
     *
     * The vendor did not type it here, so a mere find has to pass exactly what
     * the form demands: reachable, and able to prove that a payment happened
     * (LUD-21). Without that proof a sale through it could never be settled —
     * the form refuses such an address, and a back door would be worse than
     * none. An address of ours is skipped: it only works with a connected
     * wallet. Anything the vendor entered themselves is never overwritten.
     *
     * With $replace the profile is the source — a change the vendor made in a
     * Nostr client — and then it replaces what stands here either way, with
     * `lightning_lud21` recording whether a sale can run through it.
     *
     * Makes two outbound requests, so it belongs on cron, never in a render.
     *
     * @return bool True when the address was stored.
     */
    public static function adopt_discovered_address( int $vendor_id, string $address, bool $replace = false ): bool {
        $address = trim( $address );

        if ( ! self::enabled() || $vendor_id <= 0 || $address === '' ) {
            return false;
        }

        if ( ! self::is_valid_lightning_address( $address ) || self::is_local_address( $address ) ) {
            return false;
        }

        if ( ! self::field_is_free( $vendor_id, $address, $replace ) ) {
            return false;
        }

        $provable = true === self::check_lud21( $address );

        /*
         * A find is only taken over when it can carry a sale. A change the
         * vendor made on Nostr is taken over either way — it is their address,
         * and the profile is the source — but it is recorded whether a payment
         * through it can be proven, so the purchase path can tell.
         */
        if ( ! $provable && ! $replace ) {
            return false;
        }

        // Read again: the check went out to the network and the vendor may
        // have saved their settings in the meantime.
        if ( ! self::field_is_free( $vendor_id, $address, $replace ) ) {
            return false;
        }

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        $settings = is_array( $settings ) ? $settings : [];

        $settings['lightning_address'] = $address;
        $settings['lightning_lud21']   = $provable;

        update_user_meta( $vendor_id, 'sk_profile_settings', $settings );

        return true;
    }

    /**
     * May a discovered address be written into the field?
     *
     * Only when nothing is there, or only one of ours, which is no address of
     * the vendor's own. An address already equal to the candidate needs no
     * write either.
     */
    private static function field_is_free( int $vendor_id, string $candidate, bool $replace = false ): bool {
        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        $current  = is_array( $settings ) ? (string) ( $settings['lightning_address'] ?? '' ) : '';

        if ( strcasecmp( $current, $candidate ) === 0 ) {
            return false;
        }

        return $replace || $current === '' || self::is_local_address( $current );
    }

    /**
     * What the merchant can do instead.
     */
    private static function lud21_hint(): string {
        return __( 'Diese Wallet kann nicht bestätigen, ob eine Rechnung bezahlt wurde (LUD-21 fehlt). Ohne diesen Nachweis lässt sich der Verkauf nicht abrechnen. Wallets, die es können: Alby, Blink, Coinos, BTCPay Server. Nicht möglich ist es unter anderem mit Wallet of Satoshi.', 'sk-core' );
    }

    public function ajax_test_lnaddr() {
        check_ajax_referer( 'skp_test_connection', 'nonce' );
        $this->guard_test_endpoint();

        $value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
        if ( empty( $value ) ) {
            wp_send_json_error( [ 'message' => 'Keine Adresse angegeben.' ] );
        }

        if ( ! self::is_valid_lightning_address( $value ) && ! self::is_valid_lnurl( $value ) ) {
            wp_send_json_error( [ 'message' => 'Ungültiges Format. Erwartet: user@domain.com oder lnurl1...' ] );
        }

        $result = LNURL\Resolver::resolve( $value );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        $lud21 = self::check_lud21( $value );

        if ( is_wp_error( $lud21 ) ) {
            wp_send_json_error( [ 'message' => $lud21->get_error_message() ] );
        }

        $msg = 'Adresse gültig und nachweisbar';
        if ( ! empty( $result['callback'] ) ) {
            $min = isset( $result['minSendable'] ) ? (int) ceil( $result['minSendable'] / 1000 ) : 0;
            $max = isset( $result['maxSendable'] ) ? (int) floor( $result['maxSendable'] / 1000 ) : 0;
            $msg .= " — {$min}–{$max} Sats";
        }

        wp_send_json_success( [ 'message' => $msg ] );
    }

    public function save_field( int $store_id, array $sk_settings = [], array $prev_settings = [] ) {
        $settings = get_user_meta( $store_id, 'sk_profile_settings', true );
        if ( ! is_array( $settings ) ) {
            $settings = [];
        }

        $this->save_btc_address( $store_id, $settings );
        $this->save_xpub( $store_id, $settings );
        $this->save_nwc( $store_id, $settings );
        $this->save_lndhub( $store_id, $settings );

        if ( ! isset( $_POST['lightning_address'] ) ) {
            return;
        }

        $raw = sanitize_text_field( wp_unslash( $_POST['lightning_address'] ) );

        if ( empty( $raw ) ) {
            $settings['lightning_address'] = '';
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        if ( ! self::is_valid_lightning_address( $raw ) && ! self::is_valid_lnurl( $raw ) ) {
            $settings['lightning_address'] = $prev_settings['lightning_address'] ?? '';
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        // Unchanged and already proven: the form sends it along with every
        // save, and a provider that is down for a minute must not cost the
        // vendor their buy button.
        if ( strcasecmp( $raw, (string) ( $prev_settings['lightning_address'] ?? '' ) ) === 0 && ! empty( $settings['lightning_lud21'] ) ) {
            $settings['lightning_address'] = $raw;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        /*
         * Without LUD-21, the address is not adopted.
         *
         * Saving it and merely flagging it would mean: the merchant offers
         * Lightning, and only at the point of sale does it turn out the
         * payment can't be proven. The rejection belongs at the point where
         * it can still be changed.
         */
        $lud21 = self::check_lud21( $raw );

        if ( is_wp_error( $lud21 ) ) {
            // The old address stays, and so does what is known about it.
            $settings['lightning_address'] = $prev_settings['lightning_address'] ?? '';

            update_user_meta( $store_id, 'sk_profile_settings', $settings );

            if ( function_exists( 'sk_add_notice' ) ) {
                sk_add_notice( $lud21->get_error_message(), 'error' );
            }

            set_transient( 'skp_lnaddr_msg_' . $store_id, $lud21->get_error_message(), 120 );

            return;
        }

        $settings['lightning_address'] = $raw;
        $settings['lightning_lud21']   = true;

        update_user_meta( $store_id, 'sk_profile_settings', $settings );
    }

    private function save_nwc( int $store_id, array &$settings ) {
        if ( ! empty( $_POST['nwc_remove'] ) && $_POST['nwc_remove'] === '1' ) {
            self::keep_previous( $store_id, 'nwc' );
            delete_user_meta( $store_id, 'sk_nwc_connection' );
            $settings['lightning_nwc']     = false;
            $settings['lightning_nwc_pay'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        $nwc_raw = trim( wp_strip_all_tags( (string) wp_unslash( $_POST['nwc_connection'] ?? '' ) ) );
        if ( empty( $nwc_raw ) ) {
            return;
        }

        $client = NWC\Client::from_connection_string( $nwc_raw );
        if ( is_wp_error( $client ) ) {
            $settings['lightning_nwc'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        $info = $client->get_info();
        $nwc_works = ! is_wp_error( $info );

        $encrypted = Secret::encrypt( $nwc_raw );
        if ( $encrypted === '' ) {
            // Never overwrite a working connection with an empty value.
            return;
        }

        self::keep_previous( $store_id, 'nwc' );
        update_user_meta( $store_id, 'sk_nwc_connection', $encrypted );
        $settings['lightning_nwc'] = $nwc_works;
        // A connection for zaps only may pay but not create or look up
        // invoices; it must not put a buy button on the listings.
        $settings['lightning_nwc_receive'] = $nwc_works
            && ! array_diff( [ 'make_invoice', 'lookup_invoice' ], (array) ( $info['methods'] ?? [] ) );
        // A connection granted only make_invoice and lookup_invoice can
        // receive but not send. Asked once here, where the wallet is being
        // contacted anyway, instead of on every page that offers a zap.
        $settings['lightning_nwc_pay'] = $nwc_works
            && is_array( $info )
            && in_array( 'pay_invoice', (array) ( $info['methods'] ?? [] ), true );
        update_user_meta( $store_id, 'sk_profile_settings', $settings );
    }

    public static function get_nwc_client( int $vendor_id ) {
        if ( ! self::enabled() ) {
            return null;
        }
        // Upgrades legacy CBC ciphertext to GCM on first read.
        $connection_string = Secret::from_user_meta( $vendor_id, 'sk_nwc_connection' );
        if ( empty( $connection_string ) ) {
            return null;
        }

        $client = NWC\Client::from_connection_string( $connection_string );
        return is_wp_error( $client ) ? null : $client;
    }

    /**
     * May this connection send payments?
     *
     * Recorded when the connection is saved. Connections stored before that
     * check existed carry no flag; those are treated as able to pay, and a
     * refusal by the wallet is caught where the payment is made.
     */
    public static function nwc_can_pay( int $vendor_id ): bool {
        if ( ! self::has_nwc( $vendor_id ) ) {
            return false;
        }

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );

        return ! is_array( $settings ) || ! array_key_exists( 'lightning_nwc_pay', $settings )
            ? true
            : (bool) $settings['lightning_nwc_pay'];
    }

    public static function has_nwc( int $vendor_id ): bool {
        if ( ! self::enabled() ) {
            return false;
        }
        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        return is_array( $settings ) && ! empty( $settings['lightning_nwc'] );
    }

    private function save_lndhub( int $store_id, array &$settings ) {
        if ( ! empty( $_POST['lndhub_remove'] ) && $_POST['lndhub_remove'] === '1' ) {
            self::keep_previous( $store_id, 'lndhub' );
            delete_user_meta( $store_id, 'sk_lndhub_connection' );
            $settings['lightning_lndhub'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        $raw = sanitize_text_field( wp_unslash( $_POST['lndhub_connection'] ?? '' ) );
        if ( empty( $raw ) ) {
            return;
        }

        $client = LNDHub\Client::from_connection_string( $raw );
        if ( is_wp_error( $client ) ) {
            $settings['lightning_lndhub'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        $info = $client->get_info();
        $works = ! is_wp_error( $info );

        $encrypted = Secret::encrypt( $raw );
        if ( $encrypted === '' ) {
            // Never overwrite a working connection with an empty value.
            return;
        }

        self::keep_previous( $store_id, 'lndhub' );
        update_user_meta( $store_id, 'sk_lndhub_connection', $encrypted );
        $settings['lightning_lndhub'] = $works;
        update_user_meta( $store_id, 'sk_profile_settings', $settings );
    }

    public static function get_lndhub_client( int $vendor_id ) {
        if ( ! self::enabled() ) {
            return null;
        }
        // Upgrades legacy CBC ciphertext to GCM on first read.
        $connection_string = Secret::from_user_meta( $vendor_id, 'sk_lndhub_connection' );
        if ( empty( $connection_string ) ) {
            return null;
        }

        $client = LNDHub\Client::from_connection_string( $connection_string );
        return is_wp_error( $client ) ? null : $client;
    }

    public static function has_lndhub( int $vendor_id ): bool {
        if ( ! self::enabled() ) {
            return false;
        }
        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        return is_array( $settings ) && ! empty( $settings['lightning_lndhub'] );
    }

    /** How long a replaced connection is still asked about its invoices. */
    const PREVIOUS_TTL = 26 * HOUR_IN_SECONDS;

    /**
     * Set a connection aside before it is replaced or removed.
     *
     * Invoices it issued can be paid for another day, and only it knows
     * whether they were.
     */
    private static function keep_previous( int $vendor_id, string $kind ): void {
        $stored = (string) get_user_meta( $vendor_id, "sk_{$kind}_connection", true );

        if ( $stored !== '' ) {
            update_user_meta( $vendor_id, "sk_{$kind}_previous", $stored );
            update_user_meta( $vendor_id, "sk_{$kind}_previous_at", time() );
        }
    }

    /**
     * Every connection that may know an open invoice of this vendor.
     *
     * @return array<int, array{0:string, 1:object}> [ kind, client ]
     */
    public static function settling_clients( int $vendor_id ): array {
        $clients = [
            [ 'nwc', self::get_nwc_client( $vendor_id ) ],
            [ 'lndhub', self::get_lndhub_client( $vendor_id ) ],
        ];

        foreach ( [ 'nwc' => NWC\Client::class, 'lndhub' => LNDHub\Client::class ] as $kind => $class ) {
            $since = (int) get_user_meta( $vendor_id, "sk_{$kind}_previous_at", true );

            if ( ! $since ) {
                continue;
            }

            if ( $since < time() - self::PREVIOUS_TTL ) {
                delete_user_meta( $vendor_id, "sk_{$kind}_previous" );
                delete_user_meta( $vendor_id, "sk_{$kind}_previous_at" );
                continue;
            }

            $client    = $class::from_connection_string( Secret::from_user_meta( $vendor_id, "sk_{$kind}_previous" ) );
            $clients[] = [ $kind, is_wp_error( $client ) ? null : $client ];
        }

        return array_values( array_filter( $clients, static fn( $entry ) => (bool) $entry[1] ) );
    }

    // ── Onchain: Save + Validate ──

    private function save_btc_address( int $store_id, array &$settings ) {
        if ( ! isset( $_POST['btc_address'] ) ) {
            return;
        }

        $raw = sanitize_text_field( wp_unslash( $_POST['btc_address'] ) );

        if ( empty( $raw ) ) {
            $settings['btc_address'] = '';
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        if ( ! self::is_valid_btc_address( $raw ) ) {
            return;
        }

        $settings['btc_address'] = $raw;
        update_user_meta( $store_id, 'sk_profile_settings', $settings );
    }

    private function save_xpub( int $store_id, array &$settings ) {
        if ( ! empty( $_POST['xpub_remove'] ) && $_POST['xpub_remove'] === '1' ) {
            delete_user_meta( $store_id, 'sk_xpub' );
            delete_user_meta( $store_id, 'sk_xpub_index' );
            $settings['btc_xpub_verified'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        $raw = sanitize_text_field( wp_unslash( $_POST['btc_xpub'] ?? '' ) );
        if ( empty( $raw ) ) {
            return;
        }

        if ( ! self::is_valid_xpub( $raw ) ) {
            $settings['btc_xpub_verified'] = false;
            update_user_meta( $store_id, 'sk_profile_settings', $settings );
            return;
        }

        // Test derivation.
        $test = Onchain\XpubDerivation::derive_address( $raw, 0 );
        $valid = ! is_wp_error( $test );

        $encrypted = Secret::encrypt( $raw );
        if ( $encrypted === '' ) {
            // Never overwrite a stored xpub with an empty value.
            return;
        }

        update_user_meta( $store_id, 'sk_xpub', $encrypted );

        if ( ! get_user_meta( $store_id, 'sk_xpub_index', true ) ) {
            update_user_meta( $store_id, 'sk_xpub_index', 0 );
        }

        $settings['btc_xpub_verified'] = $valid;
        update_user_meta( $store_id, 'sk_profile_settings', $settings );
    }

    /**
     * Checksum-verified — a mistyped payout address would otherwise be saved
     * and paid out to nowhere.
     */
    public static function is_valid_btc_address( string $value ): bool {
        return \SK\Core\BitcoinAddress::is_valid( $value );
    }

    public static function get_btc_address_type( string $value ): string {
        return \SK\Core\BitcoinAddress::type( $value );
    }

    /**
     * Mainnet account keys only, checksum-verified. The derivation falls
     * through to P2PKH for anything that is not zpub or ypub, so a testnet
     * tpub would silently produce addresses nobody can spend from — and a
     * mistyped key produces a whole chain of them.
     */
    public static function is_valid_xpub( string $value ): bool {
        return \SK\Core\BitcoinAddress::is_valid_xpub( $value );
    }

    public static function get_btc_address( int $vendor_id ): string {
        if ( ! self::enabled() ) {
            return '';
        }

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        return ( is_array( $settings ) && ! empty( $settings['btc_address'] ) )
            ? $settings['btc_address']
            : '';
    }

    public static function has_xpub( int $vendor_id ): bool {
        if ( ! self::enabled() ) {
            return false;
        }

        return ! empty( get_user_meta( $vendor_id, 'sk_xpub', true ) );
    }

    /**
     * Get the next onchain address for a vendor.
     * Derives the next address from the xpub and increments the index.
     * Empty without a usable xpub, see has_onchain().
     */
    public static function get_next_onchain_address( int $vendor_id ): string {
        if ( self::has_xpub( $vendor_id ) ) {
            // Upgrades legacy CBC ciphertext to GCM on first read.
            $xpub = Secret::from_user_meta( $vendor_id, 'sk_xpub' );

            // Atomic index increment to prevent race condition.
            global $wpdb;
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->usermeta} SET meta_value = meta_value + 1
                 WHERE user_id = %d AND meta_key = 'sk_xpub_index'",
                $vendor_id
            ) );

            // If the row is missing, there is nothing to increment — so create
            // it here, otherwise the index would end up as -1.
            if ( ! $updated ) {
                update_user_meta( $vendor_id, 'sk_xpub_index', 1 );
            }

            /*
             * The counter is incremented via SQL so two concurrent purchases
             * don't get the same slot. But that bypasses the object cache:
             * get_user_meta kept returning the old value afterward — 4 on
             * this installation, while the table already held 6. Every buyer
             * therefore got the same address, even though the whole point of
             * the xpub is to hand out a fresh one for each payment.
             */
            wp_cache_delete( $vendor_id, 'user_meta' );

            // Read the value AFTER increment — subtract 1 to get the index we just claimed.
            $index = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->usermeta}
                 WHERE user_id = %d AND meta_key = 'sk_xpub_index'",
                $vendor_id
            ) ) - 1;

            if ( $index < 0 ) {
                $index = 0;
            }

            $address = Onchain\XpubDerivation::derive_address( $xpub, $index );
            if ( ! is_wp_error( $address ) ) {
                return $address;
            }
        }

        return '';
    }

    /**
     * Check if vendor accepts any onchain payment.
     */
    public static function has_onchain( int $vendor_id ): bool {
        if ( ! self::enabled() ) {
            return false;
        }

        // An xpub only. On one fixed address any other income of that size
        // would mark an order as paid, and two buyers could not be told apart.
        return self::has_xpub( $vendor_id );
    }

    /**
     * Check if vendor accepts any Lightning payment.
     */
    public static function has_lightning( int $vendor_id ): bool {
        if ( ! self::enabled() ) {
            return false;
        }

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );

        // Connections saved before the flag existed carry none; the invoice
        // is checked again when it is created.
        if ( self::has_lndhub( $vendor_id )
            || ( self::has_nwc( $vendor_id ) && (bool) ( $settings['lightning_nwc_receive'] ?? true ) ) ) {
            return true;
        }

        // An address on our own host is minted by us, so it is already covered
        // by the two connections above. On its own it means nothing.
        $address = self::get_lightning_address( $vendor_id );

        if ( $address === '' || self::is_local_address( $address ) ) {
            return false;
        }

        /*
         * And it has to be able to prove that a payment happened. The form
         * only ever stored provable addresses, but a profile change on Nostr
         * is mirrored whatever it says — without this check a buyer could pay
         * into an address whose payment we can never confirm, and the sale
         * would hang. Zaps are unaffected: they need no proof.
         */
        return self::address_is_provable( $vendor_id );
    }

    /**
     * Is there any way to pay this vendor where we can tell that it happened?
     */
    public static function can_receive( int $vendor_id ): bool {
        return self::has_lightning( $vendor_id ) || self::has_onchain( $vendor_id );
    }

    /**
     * Does mail reach this account, or is the address one we generated?
     */
    public static function has_mailbox( int $user_id ): bool {
        $user = get_userdata( $user_id );

        return $user && ! \SK\Core\Emails\Manager::is_placeholder_email( (string) $user->user_email );
    }

    /**
     * Check a wallet and connect it — one value, whatever kind it is.
     *
     * For the onboarding, where a single field takes a Lightning address, an
     * NWC string or an LNDHub URL. Unlike the settings form it stores nothing
     * that did not pass the check.
     *
     * @return true|\WP_Error
     */
    public static function connect( int $user_id, string $value ) {
        $value = trim( $value );
        $kind  = self::wallet_kind( $value );

        if ( $kind === 'nwc' || $kind === 'lndhub' ) {
            $client = $kind === 'nwc'
                ? NWC\Client::from_connection_string( $value )
                : LNDHub\Client::from_connection_string( $value );

            $info = is_wp_error( $client ) ? $client : $client->get_info();

            if ( is_wp_error( $info ) ) {
                return $info;
            }

            $methods = is_array( $info ) ? (array) ( $info['methods'] ?? [] ) : [];

            // Without both, a sale could not be invoiced or never be proven.
            if ( $kind === 'nwc' && array_diff( [ 'make_invoice', 'lookup_invoice' ], $methods ) ) {
                return new \WP_Error( 'nwc_methods', __( 'Diese Verbindung darf keine Rechnungen erstellen und nachsehen. Erlaube in deiner Wallet make_invoice und lookup_invoice.', 'sk-core' ) );
            }

            $encrypted = Secret::encrypt( $value );

            if ( $encrypted === '' ) {
                return new \WP_Error( 'wallet_store', __( 'Die Verbindung konnte nicht gespeichert werden.', 'sk-core' ) );
            }

            self::keep_previous( $user_id, $kind );
            update_user_meta( $user_id, 'sk_' . $kind . '_connection', $encrypted );

            $changes = [ 'lightning_' . $kind => true ];

            if ( $kind === 'nwc' ) {
                $changes['lightning_nwc_pay']     = in_array( 'pay_invoice', $methods, true );
                $changes['lightning_nwc_receive'] = true;
            }
        } elseif ( $kind === 'address' ) {
            $provable = self::is_local_address( $value )
                ? new \WP_Error( 'lnaddr_local', __( 'Das ist deine Adresse hier auf dem Marktplatz. Wir brauchen die Adresse deiner eigenen Wallet.', 'sk-core' ) )
                : self::check_lud21( $value );

            if ( is_wp_error( $provable ) ) {
                return $provable;
            }

            $changes = [ 'lightning_address' => $value, 'lightning_lud21' => true ];
        } else {
            return new \WP_Error( 'wallet_format', __( 'Das erkennen wir nicht. Erwartet wird eine Lightning-Adresse (name@wallet.com), eine NWC-Verbindung (nostr+walletconnect://…) oder eine LNDHub-URL (lndhub://…).', 'sk-core' ) );
        }

        // Read after the network round trip, not before it.
        $settings = get_user_meta( $user_id, 'sk_profile_settings', true );

        update_user_meta( $user_id, 'sk_profile_settings', array_merge( is_array( $settings ) ? $settings : [], $changes ) );

        return true;
    }

    /**
     * @return string 'nwc', 'lndhub', 'address' or '' for anything else.
     */
    public static function wallet_kind( string $value ): string {
        if ( preg_match( '#^nostr\+walletconnect://#i', $value ) ) {
            return 'nwc';
        }

        if ( preg_match( '#^lndhub://#i', $value ) ) {
            return 'lndhub';
        }

        return self::is_valid_lightning_address( $value ) || self::is_valid_lnurl( $value ) ? 'address' : '';
    }

    /**
     * Can a payment to the stored address be proven (LUD-21)?
     *
     * Recorded when the address is saved or mirrored. Addresses stored before
     * the flag existed are checked once in the background, see
     * verify_stored_address().
     */
    public static function address_is_provable( int $vendor_id ): bool {
        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );

        return is_array( $settings ) && ! empty( $settings['lightning_lud21'] );
    }

    /**
     * Check a stored address once and record the result.
     *
     * For addresses that were saved before the flag existed. Makes two
     * outbound requests, so it belongs on cron.
     *
     * @return bool The flag as it now stands.
     */
    public static function verify_stored_address( int $vendor_id ): bool {
        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        $settings = is_array( $settings ) ? $settings : [];
        $address  = (string) ( $settings['lightning_address'] ?? '' );

        if ( $address === '' || self::is_local_address( $address ) ) {
            return false;
        }

        $provable = true === self::check_lud21( $address );

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        $settings = is_array( $settings ) ? $settings : [];

        // Only for the address that was actually checked.
        if ( (string) ( $settings['lightning_address'] ?? '' ) !== $address ) {
            return false;
        }

        $settings['lightning_lud21'] = $provable;
        update_user_meta( $vendor_id, 'sk_profile_settings', $settings );

        return $provable;
    }

    /**
     * Is this an address served by our own LNURL endpoint?
     *
     * Every vendor gets one (v/<id>@<host>), and it mints through the wallet
     * they connected. Without a connection it can never deliver an invoice, so
     * it must not count as a way to receive — a vendor would get a zap button
     * and a Lightning purchase that always fail.
     */
    public static function is_local_address( string $address ): bool {
        $at = strrpos( $address, '@' );

        if ( $at === false ) {
            return false;
        }

        return strcasecmp( substr( $address, $at + 1 ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === 0;
    }

    // ── Lightning: Validate ──

    public static function is_valid_lightning_address( string $value ): bool {
        return (bool) preg_match( '/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $value );
    }

    public static function is_valid_lnurl( string $value ): bool {
        return stripos( $value, 'lnurl1' ) === 0 && strlen( $value ) > 20;
    }

    public static function get_lightning_address( int $vendor_id ): string {
        if ( ! self::enabled() ) {
            return '';
        }

        $settings = get_user_meta( $vendor_id, 'sk_profile_settings', true );
        return ( is_array( $settings ) && ! empty( $settings['lightning_address'] ) )
            ? $settings['lightning_address']
            : '';
    }

}

<?php

namespace SK\Core\Wallet\NWC;

use swentel\nostr\Encryption\Nip04;

defined( 'ABSPATH' ) || exit;

class Client {

    private string $wallet_pubkey;
    private string $relay_url;
    private string $secret;

    public static function from_connection_string( string $connection_string ) {
        $connection_string = trim( $connection_string );

        $without_scheme = preg_replace( '#^nostr\+walletconnect://#i', '', $connection_string );
        if ( ! $without_scheme || $without_scheme === $connection_string ) {
            return new \WP_Error( 'nwc_invalid', 'Ungültiges NWC-Format. Muss mit nostr+walletconnect:// beginnen.' );
        }

        $parts = explode( '?', $without_scheme, 2 );
        if ( count( $parts ) !== 2 ) {
            return new \WP_Error( 'nwc_invalid', 'NWC-String hat keine Parameter.' );
        }

        $wallet_pubkey = $parts[0];
        parse_str( $parts[1], $params );

        $relay_url = $params['relay'] ?? '';
        $secret    = $params['secret'] ?? '';

        if ( empty( $wallet_pubkey ) || strlen( $wallet_pubkey ) !== 64 ) {
            return new \WP_Error( 'nwc_invalid', 'Ungültiger Wallet-Pubkey im NWC-String.' );
        }

        if ( empty( $relay_url ) ) {
            return new \WP_Error( 'nwc_invalid', 'Kein Relay im NWC-String.' );
        }

        // The server dials this address: never an internal one.
        if ( ! is_string( $relay_url ) || ! \SK\Core\Nostr\Relays::is_public_url( $relay_url ) ) {
            return new \WP_Error( 'nwc_invalid', 'Das Relay im NWC-String ist nicht erreichbar oder nicht erlaubt (wss:// nötig).' );
        }

        if ( empty( $secret ) || strlen( $secret ) !== 64 ) {
            return new \WP_Error( 'nwc_invalid', 'Ungültiger Secret-Key im NWC-String.' );
        }

        $client = new self();
        $client->wallet_pubkey = $wallet_pubkey;
        $client->relay_url     = $relay_url;
        $client->secret        = $secret;

        return $client;
    }

    /**
     * @param string $description_hash Hex sha256 of the LNURL metadata. LUD-06
     *                                 requires it, strict wallets reject an
     *                                 LNURL invoice that only carries a memo.
     */
    public function make_invoice( int $amount_sats, string $description = '', string $description_hash = '' ): mixed {
        $params = [
            'amount' => $amount_sats * 1000,
        ];
        if ( $description_hash ) {
            $params['description_hash'] = $description_hash;
        } elseif ( $description ) {
            $params['description'] = $description;
        }

        $response = $this->send_request( 'make_invoice', $params );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        if ( ! empty( $response['error'] ) ) {
            $msg = $response['error']['message'] ?? 'Unbekannter NWC-Fehler';
            return new \WP_Error( 'nwc_error', $msg );
        }

        $result = $response['result'] ?? [];

        if ( empty( $result['invoice'] ) ) {
            return new \WP_Error( 'nwc_no_invoice', 'Keine Invoice in NWC-Response.' );
        }

        return [
            'pr'           => $result['invoice'],
            'payment_hash' => $result['payment_hash'] ?? '',
            'expires_at'   => $result['expires_at'] ?? null,
        ];
    }

    public function lookup_invoice( string $payment_hash ): mixed {
        $response = $this->send_request( 'lookup_invoice', [
            'payment_hash' => $payment_hash,
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        if ( ! empty( $response['error'] ) ) {
            $msg = $response['error']['message'] ?? 'Unbekannter NWC-Fehler';
            return new \WP_Error( 'nwc_error', $msg );
        }

        $result  = $response['result'] ?? [];
        // "state" is optional in NIP-47; older wallets only send settled_at.
        $settled = ( $result['state'] ?? '' ) === 'settled'
                   || ( $result['settled'] ?? false ) === true
                   || ( ! isset( $result['state'] ) && ! empty( $result['settled_at'] ) );

        // NWC reports amounts in millisats.
        $amount_msats = isset( $result['amount'] ) ? (int) $result['amount'] : 0;

        return [
            'settled'      => $settled,
            'preimage'     => $result['preimage'] ?? null,
            'payment_hash' => $result['payment_hash'] ?? $payment_hash,
            'amount_sats'  => intdiv( $amount_msats, 1000 ),
        ];
    }

    public function get_info(): mixed {
        $response = $this->send_request( 'get_info', [] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        if ( ! empty( $response['error'] ) || ! is_array( $response['result'] ?? null ) ) {
            return new \WP_Error( 'nwc_error', $response['error']['message'] ?? 'Die Wallet hat die Verbindung abgelehnt.' );
        }

        return $response['result'];
    }

    /**
     * Pay a bolt11 invoice from the connected wallet (NIP-47 pay_invoice).
     *
     * The connection string is the spending credential; whoever calls this
     * has to have checked the amount against what the user agreed to. A
     * payment may take a while to route, so the wait is longer than for the
     * read-only requests.
     *
     * @return array{preimage:string}|\WP_Error
     */
    public function pay_invoice( string $bolt11 ): mixed {
        $response = $this->send_request( 'pay_invoice', [ 'invoice' => $bolt11 ], 40 );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        if ( ! empty( $response['error'] ) ) {
            return new \WP_Error( 'nwc_error', $response['error']['message'] ?? 'Unbekannter NWC-Fehler' );
        }

        $preimage = strtolower( (string) ( $response['result']['preimage'] ?? '' ) );

        if ( ! preg_match( '/^[0-9a-f]{64}$/', $preimage ) ) {
            return new \WP_Error( 'nwc_no_preimage', 'Keine Zahlungsbestätigung vom Wallet.' );
        }

        return [ 'preimage' => $preimage ];
    }

    private function send_request( string $method, array $params, int $timeout = 10 ) {
        // Nostr libs loaded via sk-core/lib/autoload.php (centralized).
        if ( ! class_exists( '\swentel\nostr\Event\Event' ) ) {
            return new \WP_Error( 'nwc_no_library', 'Nostr PHP Library nicht gefunden. sk-core/lib/ fehlt.' );
        }

        try {
            $payload = wp_json_encode( [
                'method' => $method,
                'params' => (object) $params,
            ] );

            $encrypted = Nip04::encrypt( $payload, $this->secret, $this->wallet_pubkey );

            $event = \SK\Core\Nostr\Events::sign( 23194, $encrypted, [ [ 'p', $this->wallet_pubkey ] ], $this->secret );

            // The wallet's relay, through the shared breaker. A refusal is
            // logged; the answer (or its absence) decides below.
            $sent = \SK\Core\Nostr\Relays::publish( $event, [ $this->relay_url ], $this->secret );

            if ( empty( $sent['accepted'] ) ) {
                error_log( '[SK NWC] request not accepted by ' . $this->relay_url . ': ' . wp_json_encode( $sent['rejected'] ) );
            }

            $response = $this->wait_for_response( (string) $event['id'], $timeout );

            return $response;
        } catch ( \Exception $e ) {
            return new \WP_Error( 'nwc_exception', 'NWC-Fehler: ' . $e->getMessage() );
        }
    }

    private function wait_for_response( string $request_event_id, int $timeout = 10 ) {
        $filter = [
            'kinds'   => [ 23195 ],
            '#e'      => [ $request_event_id ],
            'authors' => [ $this->wallet_pubkey ],
            'limit'   => 1,
        ];

        // The wallet's relay, through the shared breaker; the answer must be
        // signed by the wallet itself.
        $result = \SK\Core\Nostr\Relays::fetch( $this->relay_url, [ $filter ], [ 'timeout' => $timeout, 'max' => 1, 'live' => true ] );

        foreach ( $result['events'] as $response_event ) {
            if ( empty( $response_event['content'] ) || strtolower( (string) ( $response_event['pubkey'] ?? '' ) ) !== strtolower( $this->wallet_pubkey ) ) {
                continue;
            }

            try {
                $decrypted = Nip04::decrypt( $response_event['content'], $this->secret, $this->wallet_pubkey );

                return json_decode( $decrypted, true );
            } catch ( \Exception $e ) {
                return new \WP_Error( 'nwc_ws_error', 'WebSocket-Fehler: ' . $e->getMessage() );
            }
        }

        return new \WP_Error( 'nwc_timeout', 'Keine Antwort vom Wallet-Service (Timeout).' );
    }
}

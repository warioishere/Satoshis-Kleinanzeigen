<?php

namespace SK\Modules\Payments\Admin;

defined( 'ABSPATH' ) || exit;

class AdminSettings {

    public function __construct() {
        add_filter( 'sk_settings_sections', [ $this, 'add_settings_section' ] );
        add_filter( 'sk_settings_fields', [ $this, 'add_settings_fields' ] );
    }

    public function add_settings_section( $sections ) {
        $sections[] = [
            'id'                   => 'sk_lightning',
            'title'                => __( 'SK Payments', 'sk-core' ),
            'icon_url'             => '',
            'description'          => __( 'Non-custodial Lightning-Zahlungen', 'sk-core' ),
            'settings_title'       => __( 'SK Payments Settings', 'sk-core' ),
            'settings_description' => __( 'Einstellungen für Lightning-Zahlungen und Verkaufsgebühr.', 'sk-core' ),
        ];

        return $sections;
    }

    public function add_settings_fields( $settings_fields ) {
        $settings_fields['sk_lightning'] = [
            'sk_payments_enabled' => [
                'name'    => 'sk_payments_enabled',
                'label'   => __( 'Lightning Payments aktivieren', 'sk-core' ),
                'type'    => 'switcher',
                'default' => 'on',
                'desc'    => __( 'Ermöglicht Vendors, Lightning-Zahlungen zu empfangen (NWC, LNDHub, Lightning-Adresse).', 'sk-core' ),
            ],
            'sk_lightning_chat_integration' => [
                'name'    => 'sk_lightning_chat_integration',
                'label'   => __( 'Chat-Integration', 'sk-core' ),
                'type'    => 'switcher',
                'default' => 'on',
                'desc'    => __( 'Lightning-Kaufanfragen und Invoices im VendorChat. Wenn deaktiviert, erscheint der Lightning-Button direkt auf der Produktseite.', 'sk-core' ),
            ],
            'sk_commission_enabled' => [
                'name'    => 'sk_commission_enabled',
                'label'   => __( 'Verkaufsgebühr aktivieren', 'sk-core' ),
                'type'    => 'switcher',
                'default' => 'off',
                'desc'    => __( 'Jeder ab jetzt bestätigte Verkauf erzeugt eine Gebühr. Neue Inserate brauchen dann eine nachweisfähige Wallet und eine echte E-Mail-Adresse; bestehende Inserate bleiben online.', 'sk-core' ),
            ],
            'sk_commission_rate' => [
                'name'    => 'sk_commission_rate',
                'label'   => __( 'Gebühr (%)', 'sk-core' ),
                'type'    => 'number',
                'min'     => '0',
                'max'     => '20',
                'step'    => '0.1',
                'default' => '5',
                'desc'    => __( 'Prozentsatz auf jeden bestätigten Verkauf.', 'sk-core' ),
            ],
            'sk_commission_rate_abo' => [
                'name'    => 'sk_commission_rate_abo',
                'label'   => __( 'Gebühr mit Abo (%)', 'sk-core' ),
                'type'    => 'number',
                'min'     => '0',
                'max'     => '20',
                'step'    => '0.1',
                'default' => '2.5',
                'desc'    => __( 'Prozentsatz für Anbieter mit laufendem bezahltem Paket.', 'sk-core' ),
            ],
            'sk_commission_max' => [
                'name'    => 'sk_commission_max',
                'label'   => __( 'Höchstbetrag pro Verkauf (Sats)', 'sk-core' ),
                'type'    => 'number',
                'default' => '250000',
                'desc'    => __( 'Mehr wird pro Verkauf nie berechnet. 0 = keine Obergrenze.', 'sk-core' ),
            ],
            'sk_commission_enforcement' => [
                'name'    => 'sk_commission_enforcement',
                'label'   => __( 'Erinnern und sperren', 'sk-core' ),
                'type'    => 'switcher',
                'default' => 'off',
                'desc'    => __( 'Erinnerungen per Mail und Chat, danach Sperre bis zur Zahlung. Ausgeschaltet entstehen Gebühren, aber niemand wird erinnert oder gesperrt.', 'sk-core' ),
            ],
            'sk_commission_reminders' => [
                'name'    => 'sk_commission_reminders',
                'label'   => __( 'Erinnerungen vor Sperre', 'sk-core' ),
                'type'    => 'number',
                'default' => '3',
                'desc'    => __( 'Die erste kommt 7 Tage nach dem Verkauf, dann wöchentlich. Eine Woche nach der letzten folgt die Sperre.', 'sk-core' ),
            ],
        ];

        return $settings_fields;
    }
}

<?php

namespace SK\Core\Vendor;

defined( 'ABSPATH' ) || exit;

/**
 * Closes the generic WordPress and WooCommerce write APIs to sellers.
 *
 * The seller role carries edit_shop_orders, publish_products and the like,
 * because the dashboard needs them. Through wc/v3 the same capabilities let a
 * seller mark their own order as paid, and through wp/v2 or XML-RPC publish a
 * listing past every rule the dashboard enforces. Nothing of ours uses those
 * APIs: the dashboard has its own endpoints, with their own checks.
 */
class RestGuard {

    public function __construct() {
        add_filter( 'woocommerce_rest_check_permissions', [ $this, 'wc_permission' ], 99 );
        add_filter( 'rest_pre_dispatch', [ $this, 'block_core_writes' ], 5, 3 );
        add_filter( 'xmlrpc_enabled', '__return_false' );
    }

    public function wc_permission( $permission ) {
        return $permission && current_user_can( 'manage_woocommerce' );
    }

    public function block_core_writes( $result, $server, $request ) {
        if ( null !== $result
            || in_array( $request->get_method(), [ 'GET', 'HEAD', 'OPTIONS' ], true )
            || 0 !== stripos( $request->get_route(), '/wp/v2/' )
            || current_user_can( 'edit_others_posts' ) ) {
            return $result;
        }

        return new \WP_Error( 'sk_rest_forbidden', __( 'Nicht erlaubt.', 'sk-core' ), [ 'status' => rest_authorization_required_code() ] );
    }
}

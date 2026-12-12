<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Provider_Registry;

use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * POST /hubgo/v1/webhooks/{provider}/secret — replace a provider's webhook secret.
 *
 * Every URL handed out before stops working at once, which is the point: it is
 * what a shop manager does after the URL leaked.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Webhook_Secret extends Abstract_Route {

    protected $route = '/webhooks/(?P<provider>[a-z0-9_\-]+)/secret';
    protected $methods = 'POST';


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $provider = Shipment_Provider_Registry::get( (string) $request->get_param('provider') );

        if ( ! $provider || ! $provider->supports('webhook') ) {
            return $this->error_response( __( 'Unknown provider.', 'hubgo' ), 404 );
        }

        $provider->rotate_webhook_secret();

        return $this->success_response( array(
            'webhook' => $provider->get_admin_payload(),
            'message' => __( 'New webhook address generated. Update it on the platform: the previous one no longer works.', 'hubgo' ),
        ) );
    }
}

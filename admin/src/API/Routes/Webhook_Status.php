<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Provider_Registry;

use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * GET /hubgo/v1/webhooks/{provider}/status — the admin webhook panel payload.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Webhook_Status extends Abstract_Route {

    protected $route = '/webhooks/(?P<provider>[a-z0-9_\-]+)/status';
    protected $methods = 'GET';


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $provider = Shipment_Provider_Registry::get( (string) $request->get_param('provider') );

        if ( ! $provider ) {
            return $this->error_response( __( 'Unknown provider.', 'hubgo' ), 404 );
        }

        return $this->success_response( array( 'webhook' => $provider->get_admin_payload() ) );
    }
}

<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Provider_Registry;

use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * POST /hubgo/v1/webhooks/{provider}/register — create the webhook through the platform API.
 *
 * Only offered for providers that declare `remote_registration`; the others
 * answer with the reason and the shop manager follows the manual steps.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Webhook_Register extends Abstract_Route {

    protected $route = '/webhooks/(?P<provider>[a-z0-9_\-]+)/register';
    protected $methods = 'POST';


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $provider = Shipment_Provider_Registry::get( (string) $request->get_param('provider') );

        if ( ! $provider || ! $provider->supports('webhook') ) {
            return $this->error_response( __( 'Unknown provider.', 'hubgo' ), 404 );
        }

        $result = $provider->register_webhook();

        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result->get_error_message(), 400, array( 'webhook' => $provider->get_admin_payload() ) );
        }

        return $this->success_response( array(
            'webhook' => $provider->get_admin_payload(),
            'message' => __( 'Webhook registered on the platform.', 'hubgo' ),
        ) );
    }
}

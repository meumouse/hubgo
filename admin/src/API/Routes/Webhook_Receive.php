<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event_Processor;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Log;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Provider_Registry;

use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * POST /hubgo/v1/webhooks/{provider} — receive a carrier webhook.
 *
 * Public by necessity: the caller is Melhor Envio or Frenet, not a logged-in
 * user. What stands in for the capability check is the provider's own
 * authentication — HubGo's secret in the URL or a header, or the platform's
 * signature — verified before a byte of the payload is read. A provider that is
 * switched off answers 404, so an install that never enabled a carrier exposes
 * nothing.
 *
 * The route answers as soon as the events are queued: the platforms give a
 * webhook a few seconds before they count it as failed and retry.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Webhook_Receive extends Abstract_Route {

    protected $route = '/webhooks/(?P<provider>[a-z0-9_\-]+)';
    protected $methods = 'POST';


    /**
     * Authentication happens in handle(), per provider.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Request.
     * @return bool
     */
    public function permission( WP_REST_Request $request ) {
        return true;
    }


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $provider = Shipment_Provider_Registry::get( (string) $request->get_param('provider') );

        if ( ! $provider || ! $provider->supports('webhook') || ! $provider->is_active() ) {
            return $this->error_response( __( 'Webhook not found.', 'hubgo' ), 404 );
        }

        $verified = $provider->verify_webhook( $request );

        if ( is_wp_error( $verified ) ) {
            Shipment_Log::error( $provider->get_slug(), sprintf(
                /* translators: %s: reason the webhook was rejected. */
                __( 'Webhook rejected: %s', 'hubgo' ),
                $verified->get_error_message()
            ) );

            return $this->error_response( $verified->get_error_message(), 401 );
        }

        Shipment_Log::webhook_received( $provider->get_slug() );

        $events = $provider->parse_webhook( $request );
        $events = is_array( $events ) ? $events : array();

        return $this->success_response( array(
            'received' => count( $events ),
            'queued'   => Shipment_Event_Processor::queue( $events, 'webhook' ),
        ) );
    }
}

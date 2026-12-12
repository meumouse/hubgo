<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Provider_Registry;
use MeuMouse\Hubgo\Core\Shipments\Tracking_Poller;

use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * POST /hubgo/v1/shipments/poll — run one poll page now.
 *
 * The "Check now" button of the webhook panel. Ignores the spacing between two
 * checks of the same order, so a shop manager testing the integration sees the
 * answer straight away, but still processes a single page: a store with a long
 * backlog leaves the rest to the hourly pass.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Shipments_Poll extends Abstract_Route {

    protected $route = '/shipments/poll';
    protected $methods = 'POST';


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $params = $request->get_json_params();
        $params = is_array( $params ) ? $params : $request->get_params();
        $slug = sanitize_key( (string) ( $params['provider'] ?? '' ) );
        $provider = '' !== $slug ? Shipment_Provider_Registry::get( $slug ) : null;

        if ( '' !== $slug && ( ! $provider || ! $provider->supports('polling') ) ) {
            return $this->error_response( __( 'This provider cannot be checked on demand.', 'hubgo' ), 400 );
        }

        if ( $provider && ! $provider->is_active() ) {
            return $this->error_response( __( 'Turn on delivery confirmation for this integration and save before checking.', 'hubgo' ), 400 );
        }

        $summary = ( new Tracking_Poller() )->run( $slug, true );

        return $this->success_response( array(
            'summary' => $summary,
            'webhook' => $provider ? $provider->get_admin_payload() : array(),
            'message' => sprintf(
                /* translators: 1: orders checked, 2: orders delivered. */
                __( '%1$d order(s) checked, %2$d delivered.', 'hubgo' ),
                (int) $summary['orders'],
                (int) $summary['delivered']
            ),
        ) );
    }
}

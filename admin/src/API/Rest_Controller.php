<?php

namespace MeuMouse\Hubgo\API;

use MeuMouse\Hubgo\API\Routes\Settings_Bootstrap;
use MeuMouse\Hubgo\API\Routes\Settings_Save;
use MeuMouse\Hubgo\API\Routes\Settings_Reset;
use MeuMouse\Hubgo\API\Routes\Integrations_Bootstrap;
use MeuMouse\Hubgo\API\Routes\Plugin_Install;
use MeuMouse\Hubgo\API\Routes\Migration_Run;
use MeuMouse\Hubgo\API\Routes\License_Bootstrap;
use MeuMouse\Hubgo\API\Routes\License_Activate;
use MeuMouse\Hubgo\API\Routes\License_Deactivate;
use MeuMouse\Hubgo\API\Routes\License_Sync;
use MeuMouse\Hubgo\API\Routes\Update_Check;
use MeuMouse\Hubgo\API\Routes\Shipping_Calculate;
use MeuMouse\Hubgo\API\Routes\Address_Autocomplete;
use MeuMouse\Hubgo\API\Routes\Address_Resolve;
use MeuMouse\Hubgo\API\Routes\Providers;
use MeuMouse\Hubgo\API\Routes\Tracking_Get;
use MeuMouse\Hubgo\API\Routes\Tracking_Create;
use MeuMouse\Hubgo\API\Routes\Tracking_Delete;
use MeuMouse\Hubgo\API\Routes\Webhook_Receive;
use MeuMouse\Hubgo\API\Routes\Webhook_Status;
use MeuMouse\Hubgo\API\Routes\Webhook_Secret;
use MeuMouse\Hubgo\API\Routes\Webhook_Register;
use MeuMouse\Hubgo\API\Routes\Shipments_Poll;
use MeuMouse\Hubgo\API\Routes\Correios_Receipt_Pdf;

use MeuMouse\Hubgo\Core\License;

defined('ABSPATH') || exit;

/**
 * Instantiates every hubgo/v1 REST route.
 *
 * @since 3.0.0
 * @package MeuMouse\Hubgo\API
 * @author MeuMouse.com
 */
class Rest_Controller {

    /**
     * Constructor: register all routes.
     *
     * @since 3.0.0
     * @version 3.4.0
     */
    public function __construct() {
        $routes = array(
            Settings_Bootstrap::class,
            Settings_Save::class,
            Settings_Reset::class,
            Integrations_Bootstrap::class,
            Plugin_Install::class,
            Migration_Run::class,
            Update_Check::class,
            Shipping_Calculate::class,
            Address_Autocomplete::class,
            Address_Resolve::class,
            Providers::class,
            Tracking_Get::class,
            Tracking_Create::class,
            Tracking_Delete::class,
            Webhook_Receive::class,
            Webhook_Status::class,
            Webhook_Secret::class,
            Webhook_Register::class,
            Shipments_Poll::class,
            Correios_Receipt_Pdf::class,
        );

        // The license endpoints only exist while enforcement is on
        // (License::ENABLED); the route classes themselves stay in place.
        if ( License::is_enabled() ) {
            array_push( $routes,
                License_Bootstrap::class,
                License_Activate::class,
                License_Deactivate::class,
                License_Sync::class
            );
        }

        $routes = apply_filters( 'Hubgo/API/Routes', $routes );

        foreach ( $routes as $route_class ) {
            if ( class_exists( $route_class ) ) {
                new $route_class();
            }
        }
    }
}

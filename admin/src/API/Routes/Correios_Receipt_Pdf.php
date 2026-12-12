<?php

namespace MeuMouse\Hubgo\API\Routes;

use MeuMouse\Hubgo\API\Abstract_Route;
use MeuMouse\Hubgo\Integrations\Correios;
use MeuMouse\Hubgo\Integrations\Correios_Receipt;
use MeuMouse\Hubgo\Integrations\Correios_Shipments;
use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;

use WC_Order;
use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * GET /hubgo/v1/correios/receipt/{order_id} — the Correios delivery receipt PDF.
 *
 * Fetched on demand and streamed straight to the browser: the PDF is the
 * Correios' document, kept on their side, and the order holds only its
 * summary. Opened from the order screen with the REST nonce in the link.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\API\Routes
 */
class Correios_Receipt_Pdf extends Abstract_Route {

    protected $route = '/correios/receipt/(?P<order_id>\d+)';
    protected $methods = 'GET';


    /**
     * Same capability as editing the order.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Request.
     * @return bool
     */
    public function permission( WP_REST_Request $request ) {
        return current_user_can('edit_shop_orders') || parent::permission( $request );
    }


    /**
     * @inheritDoc
     */
    public function handle( WP_REST_Request $request ) {
        $order = wc_get_order( absint( $request->get_param('order_id') ) );

        if ( ! $order instanceof WC_Order || ! Correios::is_enabled() ) {
            return $this->error_response( __( 'Order not found.', 'hubgo' ), 404 );
        }

        $code = self::get_code( $order, (string) $request->get_param('code') );

        if ( '' === $code ) {
            return $this->error_response( __( 'This order has no Correios object to fetch a receipt for.', 'hubgo' ), 404 );
        }

        $pdf = Correios_Receipt::get_pdf( $code );

        if ( is_wp_error( $pdf ) ) {
            return $this->error_response( $pdf->get_error_message(), 502 );
        }

        nocache_headers();
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="ar-' . sanitize_file_name( $code ) . '.pdf"' );
        header( 'Content-Length: ' . strlen( $pdf ) );

        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
        exit;
    }


    /**
     * Object code the receipt is about.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @param string $requested Code asked for, if any.
     * @return string
     */
    private static function get_code( WC_Order $order, $requested ) {
        $requested = Shipment_Event::normalize_code( $requested );
        $codes = array();
        $stored = Correios_Receipt::get_stored( $order );
        $delivery = Delivery_Service::get_delivery( $order );

        if ( ! empty( $stored['code'] ) ) {
            $codes[] = (string) $stored['code'];
        }

        if ( ! empty( $delivery['event']['tracking_code'] ) ) {
            $codes[] = Shipment_Event::normalize_code( $delivery['event']['tracking_code'] );
        }

        $codes = array_merge( $codes, Correios::get_plugin_codes( $order ) );
        $codes = array_values( array_filter( $codes, function( $code ) {
            return (bool) preg_match( Correios_Shipments::CODE_PATTERN, $code );
        } ) );

        if ( '' !== $requested ) {
            return in_array( $requested, $codes, true ) ? $requested : '';
        }

        return $codes[0] ?? '';
    }
}

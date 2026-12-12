<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Shipments\Abstract_Shipment_Provider;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Tracking_Manager;

use WC_Order;
use WP_Error;
use WP_REST_Request;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Frenet as a source of shipment progress.
 *
 * Three channels, all optional:
 *
 * - **Webhook.** Frenet's "Atualização de Tracking" notification. Frenet's
 *   support registers the address for the account (the per-shipment
 *   `TrackingNotificationUrl` needs a partner token a store does not have), so
 *   it cannot be registered from HubGo. The address carries HubGo's secret,
 *   which Frenet also accepts as a static header.
 * - **Polling.** `POST /tracking/trackinginfo` with the store token the Frenet
 *   plugin already holds. Frenet's own hourly sync skips HubGo's "Order
 *   shipped" status, so without this those orders would never learn about the
 *   delivery.
 * - **Frenet's own status.** When the Frenet plugin moves an order to "Frenet
 *   delivered", HubGo records the delivery without a second status change
 *   ({@see Frenet::record_frenet_delivery()}).
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Frenet_Shipments extends Abstract_Shipment_Provider {

    /**
     * Provider slug.
     *
     * @since 3.4.0
     * @var string
     */
    const SLUG = 'frenet';

    /**
     * Frenet EventType => normalized status.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const EVENT_TYPES = array(
        '0'  => Shipment_Event::STATUS_POSTED,
        '1'  => Shipment_Event::STATUS_IN_TRANSIT,
        '2'  => Shipment_Event::STATUS_IN_TRANSIT,
        '3'  => Shipment_Event::STATUS_RETURNING,
        '4'  => Shipment_Event::STATUS_PROBLEM,
        '5'  => Shipment_Event::STATUS_OUT_FOR_DELIVERY,
        '9'  => Shipment_Event::STATUS_DELIVERED,
        '18' => Shipment_Event::STATUS_AWAITING_PICKUP,
    );


    /**
     * @inheritDoc
     */
    public function get_slug() {
        return self::SLUG;
    }


    /**
     * @inheritDoc
     */
    public function get_label() {
        return 'Frenet';
    }


    /**
     * @inheritDoc
     */
    public function is_active() {
        return Frenet::is_available() && Frenet::is_enabled() && Frenet::confirms_delivery();
    }


    /**
     * Polling needs the Frenet plugin's API helper and a store token.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    protected function get_features() {
        $features = array( 'webhook' );

        if ( '' !== self::get_token() ) {
            $features[] = 'polling';
        }

        return $features;
    }


    /**
     * Read Frenet's tracking notification.
     *
     * Only the newest event is used: Frenet sends the whole history again on
     * every change, and the older entries were already processed.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Incoming request.
     * @return array<int,Shipment_Event>
     */
    public function parse_webhook( WP_REST_Request $request ) {
        $body = json_decode( (string) $request->get_body(), true );

        if ( ! is_array( $body ) ) {
            return array();
        }

        $code = (string) ( $body['TrackingNumber'] ?? $body['trackingNumber'] ?? '' );
        $events = $body['TrackingEvents'] ?? $body['trackingEvents'] ?? array();
        $latest = self::latest_event( is_array( $events ) ? $events : array() );

        if ( '' === $code || null === $latest ) {
            return array();
        }

        $event = self::build_event( $latest, $code, (string) ( $body['ShipmentId'] ?? $body['shipmentId'] ?? '' ), $body );

        return $event ? array( $event ) : array();
    }


    /**
     * @inheritDoc
     */
    public function get_webhook_instructions() {
        return array(
            __( 'Ask Frenet support (suporte@frenet.com.br) to turn on the "Atualização de Tracking" webhook for your account, pointing to the webhook address above.', 'hubgo' ),
            __( 'If Frenet asks for a header instead, give them the secret above in the X-Hubgo-Token header and the address without the "key" part.', 'hubgo' ),
            __( 'Until the webhook is on, HubGo asks Frenet about the open orders every hour with the token of the Frenet shipping method.', 'hubgo' ),
        );
    }


    /**
     * Codes of an order Frenet can be asked about.
     *
     * Frenet's tracking API needs the service code next to the number; it is
     * the one the labels service stored, else the one of the quoted rate.
     * Orders the gateway is already syncing are skipped, so the same parcel is
     * not asked about twice an hour.
     *
     * @since 3.4.0
     * @param WC_Order $order Order being polled.
     * @return array
     */
    public function get_poll_targets( WC_Order $order ) {
        // The gateway syncs the orders in its own shipping statuses every hour;
        // its "Frenet delivered" status reaches HubGo through the listener.
        if ( self::frenet_statuses_active() && $order->has_status( array( 'frenet-transit', 'frenet-pickup' ) ) ) {
            return array();
        }

        $service = self::get_service_code( $order );

        if ( '' === $service ) {
            return array();
        }

        $codes = array();
        $frenet_code = trim( (string) $order->get_meta( '_frenet_tracking_code' ) );

        if ( '' !== $frenet_code ) {
            $codes[ Shipment_Event::normalize_code( $frenet_code ) ] = $frenet_code;
        }

        foreach ( ( new Tracking_Manager() )->get_stored_items( $order->get_id() ) as $item ) {
            if ( empty( $item['tracking_number'] ) || ! empty( $item['delivered_at'] ) ) {
                continue;
            }

            if ( Frenet::PROVIDER_NAME === ( $item['provider'] ?? '' ) ) {
                $codes[ Shipment_Event::normalize_code( $item['tracking_number'] ) ] = (string) $item['tracking_number'];
            }
        }

        $targets = array();

        foreach ( $codes as $code ) {
            $targets[] = array(
                'code'    => $code,
                'service' => $service,
            );
        }

        return $targets;
    }


    /**
     * Ask Frenet about each code of the batch.
     *
     * The API answers one code per request; a batch of a few keeps one poll
     * page inside a sensible time budget.
     *
     * @since 3.4.0
     * @param array $targets Poll targets.
     * @return array<int,Shipment_Event>|WP_Error
     */
    public function poll( array $targets ) {
        $events = array();
        $last_error = null;

        foreach ( $targets as $target ) {
            $data = self::request_tracking( (string) $target['service'], (string) $target['code'] );

            if ( is_wp_error( $data ) ) {
                $last_error = $data;
                continue;
            }

            $latest = self::latest_event( (array) ( $data['TrackingEvents'] ?? $data['trackingEvents'] ?? array() ) );
            $event = null !== $latest ? self::build_event( $latest, (string) $target['code'], '', $data ) : null;

            if ( $event ) {
                $events[] = $event->with_order_id( (int) $target['order_id'] );
            }
        }

        return empty( $events ) && $last_error ? $last_error : $events;
    }


    /**
     * @inheritDoc
     */
    public function get_poll_batch_size() {
        return 5;
    }


    /**
     * Call Frenet's tracking API.
     *
     * Goes through the Frenet plugin's own client when it is loaded, which logs
     * and reads the token the way the plugin does; falls back to a direct call
     * on older releases of it.
     *
     * @since 3.4.0
     * @param string $service Frenet service code.
     * @param string $code Tracking number.
     * @return array|WP_Error
     */
    private static function request_tracking( $service, $code ) {
        if ( class_exists('WC_Frenet_Labels_Api') && method_exists( 'WC_Frenet_Labels_Api', 'tracking' ) ) {
            $data = \WC_Frenet_Labels_Api::tracking( $service, $code );

            return is_array( $data ) || is_wp_error( $data ) ? $data : new WP_Error( 'hubgo_frenet_tracking', __( 'Frenet returned an empty tracking answer.', 'hubgo' ) );
        }

        $response = wp_remote_post( 'https://api.frenet.com.br/tracking/trackinginfo', array(
            'timeout' => 10,
            'headers' => array(
                'token'        => self::get_token(),
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ),
            'body'    => wp_json_encode( array(
                'ShippingServiceCode' => $service,
                'TrackingNumber'      => $code,
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
            return new WP_Error( 'hubgo_frenet_tracking', sprintf(
                /* translators: %d: HTTP status code. */
                __( 'Frenet tracking answered with HTTP %d.', 'hubgo' ),
                $status
            ) );
        }

        return $data;
    }


    /**
     * Newest entry of a Frenet event list.
     *
     * @since 3.4.0
     * @param array $events Frenet events, in any order.
     * @return array|null
     */
    private static function latest_event( array $events ) {
        $latest = null;
        $latest_time = -1;

        foreach ( $events as $index => $event ) {
            if ( ! is_array( $event ) ) {
                continue;
            }

            $date = Shipment_Event::normalize_date( $event['EventDateTime'] ?? $event['eventDateTime'] ?? '' );
            $time = '' !== $date ? strtotime( $date ) : 0;

            // Equal times keep the later entry: Frenet lists oldest first.
            if ( $time >= $latest_time ) {
                $latest = $event;
                $latest_time = $time;
            }
        }

        return $latest;
    }


    /**
     * Build an event from one Frenet tracking entry.
     *
     * @since 3.4.0
     * @param array $entry Frenet event.
     * @param string $code Tracking number.
     * @param string $shipment_id Frenet shipment ID, when known.
     * @param array $raw Whole payload.
     * @return Shipment_Event|null Null for entries that say nothing about the parcel.
     */
    private static function build_event( array $entry, $code, $shipment_id, $raw ) {
        $type = trim( (string) ( $entry['EventType'] ?? $entry['eventType'] ?? '' ) );
        $description = (string) ( $entry['EventDescription'] ?? $entry['eventDescription'] ?? '' );
        $status = self::status_for( $type, $description );

        if ( '' === $status ) {
            return null;
        }

        return new Shipment_Event( array(
            'provider'      => self::SLUG,
            'status'        => $status,
            'tracking_code' => $code,
            'external_id'   => $shipment_id,
            'occurred_at'   => (string) ( $entry['EventDateTime'] ?? $entry['eventDateTime'] ?? '' ),
            'description'   => $description,
            'location'      => (string) ( $entry['EventLocation'] ?? $entry['eventLocation'] ?? '' ),
            'carrier_code'  => $type,
            'raw'           => $raw,
        ) );
    }


    /**
     * Normalized status of a Frenet event.
     *
     * The EventType decides when Frenet sends one. Without it the Correios
     * wording is read, the way the Frenet plugin does: "não entregue" is a
     * failed attempt rather than a delivery, and a parcel going back to the
     * sender is returning even when the sentence says "entregue ao remetente".
     *
     * @since 3.4.0
     * @param string $type Frenet EventType.
     * @param string $description Event description.
     * @return string Normalized status, or '' for label events before posting.
     */
    public static function status_for( $type, $description ) {
        $text = function_exists('mb_strtolower') ? mb_strtolower( $description ) : strtolower( $description );

        if ( '3' === $type || preg_match( '/ao remetente|devolvid|devolu[çc][ãa]o/u', $text ) ) {
            return Shipment_Event::STATUS_RETURNING;
        }

        if ( preg_match( '/etiqueta (emitida|expirada|cancelada)|aguardando postagem|prazo para postagem/u', $text ) ) {
            return '';
        }

        if ( preg_match( '/n[ãa]o\s+(foi\s+)?entregue|tentativa de entrega/u', $text ) ) {
            return Shipment_Event::STATUS_PROBLEM;
        }

        if ( isset( self::EVENT_TYPES[ $type ] ) ) {
            return self::EVENT_TYPES[ $type ];
        }

        if ( false !== strpos( $text, 'entregue' ) && ! preg_match( '/n[ãa]o\s+(foi\s+)?entregue/u', $text ) && false === strpos( $text, 'ponto de postagem' ) ) {
            return Shipment_Event::STATUS_DELIVERED;
        }

        if ( preg_match( '/saiu para entrega/u', $text ) ) {
            return Shipment_Event::STATUS_OUT_FOR_DELIVERY;
        }

        if ( preg_match( '/aguardando retirada|dispon[íi]vel para retirada/u', $text ) ) {
            return Shipment_Event::STATUS_AWAITING_PICKUP;
        }

        return Shipment_Event::STATUS_IN_TRANSIT;
    }


    /**
     * Find the order a Frenet shipment ID belongs to.
     *
     * @since 3.4.0
     * @param string $shipment_id Frenet shipment ID.
     * @return int Order ID, or 0.
     */
    public static function find_order_by_shipment( $shipment_id ) {
        $shipment_id = sanitize_text_field( (string) $shipment_id );

        if ( '' === $shipment_id || ! function_exists('wc_get_orders') ) {
            return 0;
        }

        $ids = wc_get_orders( array(
            'limit'      => 1,
            'return'     => 'ids',
            'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one lookup per webhook.
                array(
                    'key'   => '_frenet_shipment_id',
                    'value' => $shipment_id,
                ),
            ),
        ) );

        return ! empty( $ids ) ? absint( $ids[0] ) : 0;
    }


    /**
     * Frenet service code of an order.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @return string
     */
    public static function get_service_code( WC_Order $order ) {
        $service = trim( (string) $order->get_meta( '_frenet_service_code' ) );

        if ( '' === $service && class_exists('WC_Frenet_Tracking') && method_exists( 'WC_Frenet_Tracking', 'service_from_rate' ) ) {
            $service = trim( (string) \WC_Frenet_Tracking::service_from_rate( $order ) );
        }

        if ( '' === $service ) {
            foreach ( $order->get_items('shipping') as $item ) {
                $meta = (string) $item->get_meta( Frenet::SERVICE_META_KEY );

                if ( '' !== $meta ) {
                    $service = 0 === strpos( $meta, 'FRENET_' ) ? substr( $meta, 7 ) : $meta;
                    break;
                }
            }
        }

        return $service;
    }


    /**
     * Store token of the Frenet plugin.
     *
     * @since 3.4.0
     * @return string
     */
    public static function get_token() {
        if ( class_exists('WC_Frenet_Labels_Settings') && method_exists( 'WC_Frenet_Labels_Settings', 'store_token' ) ) {
            return trim( (string) \WC_Frenet_Labels_Settings::store_token() );
        }

        $settings = get_option( 'woocommerce_frenet_settings', array() );

        return is_array( $settings ) ? trim( (string) ( $settings['token'] ?? '' ) ) : '';
    }


    /**
     * Whether the Frenet plugin moves orders through its own shipping statuses.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function frenet_statuses_active() {
        return class_exists('WC_Frenet_Order_Statuses') && method_exists( 'WC_Frenet_Order_Statuses', 'active' ) && \WC_Frenet_Order_Statuses::active();
    }
}

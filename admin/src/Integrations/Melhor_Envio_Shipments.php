<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Shipments\Abstract_Shipment_Provider;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;

use WC_Order;
use WP_Error;
use WP_REST_Request;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Melhor Envio as a source of shipment progress.
 *
 * The Melhor Envio plugin runs in one of two modes and each needs its own path:
 *
 * - **Integrador** (3.x). Melhor Envio's backend writes the shipment straight
 *   into the order through the WooCommerce REST API and the plugin announces it
 *   with `melhor_envio_shipment_event`. Nothing to receive or poll: the
 *   integration listens to that hook ({@see Melhor_Envio::handle_shipment_event()}).
 * - **Legacy** (token). The plugin buys labels with a personal token and keeps
 *   the label UUID in `melhorenvio_status_v2`. Progress is learnt two ways:
 *   polling `POST /me/shipment/tracking` with that same token, and the webhook.
 *
 * About the webhook: Melhor Envio attaches webhooks to an OAuth *application*,
 * configured by hand in its panel — its API has no endpoint to create one — and
 * fires them only for labels generated through that application. Requests are
 * signed (`X-ME-Signature`, HMAC-SHA256 of the raw body with the application's
 * client secret, base64), so the store pastes that secret into HubGo instead of
 * HubGo issuing one.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Melhor_Envio_Shipments extends Abstract_Shipment_Provider {

    /**
     * Provider slug.
     *
     * @since 3.4.0
     * @var string
     */
    const SLUG = 'melhor_envio';

    /**
     * Order meta (post meta, legacy mode) holding the label data.
     *
     * @since 3.4.0
     * @var string
     */
    const LABEL_META = 'melhorenvio_status_v2';

    /**
     * Signature header.
     *
     * @since 3.4.0
     * @var string
     */
    const SIGNATURE_HEADER = 'X-ME-Signature';

    /**
     * Tracking endpoints per environment.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const TRACKING_ENDPOINTS = array(
        'production' => 'https://api.melhorenvio.com/v2/me/shipment/tracking',
        'sandbox'    => 'https://sandbox.melhorenvio.com.br/api/v2/me/shipment/tracking',
    );

    /**
     * Webhook event => normalized status. Events missing here (created, pending,
     * released, generated) describe the label purchase, not the parcel.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const WEBHOOK_STATUSES = array(
        'order.posted'      => Shipment_Event::STATUS_POSTED,
        'order.received'    => Shipment_Event::STATUS_AWAITING_PICKUP,
        'order.delivered'   => Shipment_Event::STATUS_DELIVERED,
        'order.undelivered' => Shipment_Event::STATUS_PROBLEM,
        'order.paused'      => Shipment_Event::STATUS_PROBLEM,
        'order.suspended'   => Shipment_Event::STATUS_PROBLEM,
        'order.cancelled'   => Shipment_Event::STATUS_CANCELLED,
    );

    /**
     * Label status (tracking API, integrador meta) => normalized status.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const LABEL_STATUSES = array(
        'posted'      => Shipment_Event::STATUS_POSTED,
        'received'    => Shipment_Event::STATUS_AWAITING_PICKUP,
        'delivered'   => Shipment_Event::STATUS_DELIVERED,
        'undelivered' => Shipment_Event::STATUS_PROBLEM,
        'paused'      => Shipment_Event::STATUS_PROBLEM,
        'suspended'   => Shipment_Event::STATUS_PROBLEM,
        'problem'     => Shipment_Event::STATUS_PROBLEM,
        'canceled'    => Shipment_Event::STATUS_CANCELLED,
        'cancelled'   => Shipment_Event::STATUS_CANCELLED,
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
        return 'Melhor Envio';
    }


    /**
     * @inheritDoc
     */
    public function is_active() {
        return Melhor_Envio::is_available() && Melhor_Envio::is_enabled() && Melhor_Envio::confirms_delivery();
    }


    /**
     * The webhook is always offered; polling only in legacy mode with a token,
     * the one setup where HubGo can authenticate against the tracking API.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    protected function get_features() {
        $features = array( 'webhook' );

        if ( ! self::is_integrador_mode() && '' !== self::get_token() ) {
            $features[] = 'polling';
        }

        return $features;
    }


    /**
     * Requests are signed by Melhor Envio; no HubGo secret in the URL.
     *
     * @since 3.4.0
     * @return bool
     */
    protected function uses_url_secret() {
        return false;
    }


    /**
     * Check the `X-ME-Signature` HMAC.
     *
     * The documentation shows the signature base64-encoded; a hex digest is
     * accepted too, so a change of encoding on their side does not silently
     * reject every delivery.
     *
     * @since 3.4.0
     * @param WP_REST_Request $request Incoming request.
     * @return true|WP_Error
     */
    public function verify_webhook( WP_REST_Request $request ) {
        $secret = (string) Settings::get_setting( 'melhor_envio_client_secret', '' );

        if ( '' === $secret ) {
            return new WP_Error( 'hubgo_me_secret_missing', __( 'The Melhor Envio application client secret is not saved in HubGo.', 'hubgo' ), array( 'status' => 401 ) );
        }

        $given = trim( (string) $request->get_header( self::SIGNATURE_HEADER ) );
        $raw = hash_hmac( 'sha256', (string) $request->get_body(), $secret, true );

        if ( '' === $given || ( ! hash_equals( base64_encode( $raw ), $given ) && ! hash_equals( bin2hex( $raw ), strtolower( $given ) ) ) ) {
            return new WP_Error( 'hubgo_me_bad_signature', __( 'The Melhor Envio signature does not match. Check the client secret saved in HubGo.', 'hubgo' ), array( 'status' => 401 ) );
        }

        return true;
    }


    /**
     * @inheritDoc
     */
    public function parse_webhook( WP_REST_Request $request ) {
        $body = json_decode( (string) $request->get_body(), true );

        if ( ! is_array( $body ) || empty( $body['event'] ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
            return array();
        }

        $event = strtolower( (string) $body['event'] );

        if ( ! isset( self::WEBHOOK_STATUSES[ $event ] ) ) {
            return array();
        }

        $data = $body['data'];
        $status = self::WEBHOOK_STATUSES[ $event ];

        return array( $this->build_event( $data, $status, $event ) );
    }


    /**
     * @inheritDoc
     */
    public function get_webhook_instructions() {
        return array(
            __( 'In Melhor Envio, open Integrações > Área Dev. > Seus aplicativos and pick the application your store generates labels with.', 'hubgo' ),
            __( 'Click "Novo webhook", paste the webhook address above and save.', 'hubgo' ),
            __( 'Copy the application Client Secret into the "Application client secret" field below and save the HubGo settings.', 'hubgo' ),
            __( 'Melhor Envio only calls the webhook for labels generated through that same application. Labels bought on the website or by another application are confirmed by the hourly check instead.', 'hubgo' ),
        );
    }


    /**
     * Labels of an order the tracking API can be asked about.
     *
     * @since 3.4.0
     * @param WC_Order $order Order being polled.
     * @return array
     */
    public function get_poll_targets( WC_Order $order ) {
        $label = self::get_label_data( $order->get_id() );

        if ( empty( $label['order_id'] ) ) {
            return array();
        }

        return array(
            array(
                'code'        => self::get_order_code( $order, $label ),
                'external_id' => (string) $label['order_id'],
            ),
        );
    }


    /**
     * @inheritDoc
     */
    public function get_poll_batch_size() {
        return 20;
    }


    /**
     * Ask `POST /me/shipment/tracking` about a batch of labels.
     *
     * @since 3.4.0
     * @param array $targets Poll targets.
     * @return array<int,Shipment_Event>|WP_Error
     */
    public function poll( array $targets ) {
        $token = self::get_token();
        $by_label = array();

        foreach ( $targets as $target ) {
            if ( ! empty( $target['external_id'] ) ) {
                $by_label[ (string) $target['external_id'] ] = $target;
            }
        }

        if ( '' === $token || empty( $by_label ) ) {
            return array();
        }

        $response = wp_remote_post( self::TRACKING_ENDPOINTS[ self::get_environment() ], array(
            'timeout' => 20,
            'headers' => array(
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                // Melhor Envio asks integrations to identify themselves.
                'User-Agent'    => 'HubGo/' . ( defined('HUBGO_VERSION') ? HUBGO_VERSION : '3' ) . ' (' . home_url() . ')',
            ),
            'body'    => wp_json_encode( array( 'orders' => array_keys( $by_label ) ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
            return new WP_Error( 'hubgo_me_tracking_failed', sprintf(
                /* translators: %d: HTTP status code. */
                __( 'Melhor Envio tracking answered with HTTP %d.', 'hubgo' ),
                $code
            ) );
        }

        $events = array();

        foreach ( $body as $label_id => $label ) {
            if ( ! is_array( $label ) || ! isset( $by_label[ (string) $label_id ] ) ) {
                continue;
            }

            $status = strtolower( (string) ( $label['status'] ?? '' ) );

            if ( ! empty( $label['delivered_at'] ) ) {
                $status = 'delivered';
            }

            if ( ! isset( self::LABEL_STATUSES[ $status ] ) ) {
                continue;
            }

            $label['id'] = (string) $label_id;
            $event = $this->build_event( $label, self::LABEL_STATUSES[ $status ], $status );

            if ( '' === $event->get_tracking_code() && ! empty( $by_label[ $label_id ]['code'] ) ) {
                $data = $event->to_array();
                $data['tracking_code'] = $by_label[ $label_id ]['code'];
                $event = new Shipment_Event( $data );
            }

            $events[] = $event->with_order_id( (int) $by_label[ $label_id ]['order_id'] );
        }

        return $events;
    }


    /**
     * Build an event from a label payload (webhook `data` or tracking API entry).
     *
     * @since 3.4.0
     * @param array $data Label payload.
     * @param string $status Normalized status.
     * @param string $carrier_code Melhor Envio event or status name.
     * @return Shipment_Event
     */
    private function build_event( $data, $status, $carrier_code ) {
        $code = '';

        foreach ( array( 'tracking', 'self_tracking', 'melhorenvio_tracking' ) as $key ) {
            if ( ! empty( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
                $code = (string) $data[ $key ];
                break;
            }
        }

        $dates = array(
            Shipment_Event::STATUS_DELIVERED => 'delivered_at',
            Shipment_Event::STATUS_POSTED    => 'posted_at',
            Shipment_Event::STATUS_CANCELLED => 'canceled_at',
        );

        $date_key = $dates[ $status ] ?? '';
        $occurred_at = '' !== $date_key && ! empty( $data[ $date_key ] ) ? $data[ $date_key ] : '';

        return new Shipment_Event( array(
            'provider'      => self::SLUG,
            'status'        => $status,
            'tracking_code' => $code,
            'external_id'   => (string) ( $data['id'] ?? '' ),
            'occurred_at'   => $occurred_at,
            'carrier_code'  => $carrier_code,
            'description'   => isset( $data['protocol'] ) ? sprintf(
                /* translators: %s: Melhor Envio label protocol. */
                __( 'Melhor Envio label %s.', 'hubgo' ),
                sanitize_text_field( (string) $data['protocol'] )
            ) : '',
            'raw'           => $data,
        ) );
    }


    /**
     * Event from the plugin's own `melhor_envio_shipment_event` hook (integrador mode).
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @param string $event `posted`, `problem` or `delivered`.
     * @param array $data Shipment data the plugin built.
     * @return Shipment_Event|null
     */
    public static function event_from_plugin_hook( $order, $event, $data ) {
        $event = strtolower( (string) $event );

        if ( ! $order instanceof WC_Order || ! isset( self::LABEL_STATUSES[ $event ] ) ) {
            return null;
        }

        $data = is_array( $data ) ? $data : array();
        $status = self::LABEL_STATUSES[ $event ];

        return new Shipment_Event( array(
            'provider'      => self::SLUG,
            'status'        => $status,
            'order_id'      => $order->get_id(),
            'tracking_code' => (string) ( $data['tracking_code'] ?? '' ),
            'occurred_at'   => Shipment_Event::STATUS_DELIVERED === $status ? (string) ( $data['delivered_at'] ?? '' ) : (string) ( $data['posted_at'] ?? '' ),
            'carrier_code'  => $event,
            'raw'           => $data,
        ) );
    }


    /**
     * Find the order a label UUID belongs to (legacy mode).
     *
     * The label data is plain post meta written by the plugin with
     * `add_post_meta()`, serialized, so the UUID is matched inside it with a
     * LIKE. UUIDs are unique enough that a substring match cannot hit the wrong
     * order.
     *
     * @since 3.4.0
     * @param string $label_id Melhor Envio label UUID.
     * @return int Order ID, or 0.
     */
    public static function find_order_by_label( $label_id ) {
        global $wpdb;

        $label_id = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $label_id );

        if ( strlen( $label_id ) < 16 ) {
            return 0;
        }

        $order_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value LIKE %s ORDER BY post_id DESC LIMIT 1",
            self::LABEL_META,
            self::LABEL_META . '_sandbox',
            '%' . $wpdb->esc_like( $label_id ) . '%'
        ) );

        return absint( $order_id );
    }


    /**
     * Label data of an order in the active environment (legacy mode).
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @return array
     */
    public static function get_label_data( $order_id ) {
        $key = self::LABEL_META . ( 'sandbox' === self::get_environment() ? '_sandbox' : '' );
        $data = get_post_meta( $order_id, $key, true );

        return is_array( $data ) ? $data : array();
    }


    /**
     * Tracking code of an order, whichever mode wrote it.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @param array $label Legacy label data.
     * @return string
     */
    private static function get_order_code( $order, $label ) {
        if ( ! empty( $label['tracking'] ) && is_scalar( $label['tracking'] ) ) {
            return (string) $label['tracking'];
        }

        return Melhor_Envio::get_order_tracking_code( $order );
    }


    /**
     * Whether the plugin runs in Melhor Envio's integrador mode.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function is_integrador_mode() {
        return 'integrador' === get_option( 'melhor_envio_ui_mode', 'legacy' );
    }


    /**
     * Environment the legacy token belongs to.
     *
     * @since 3.4.0
     * @return string `production` or `sandbox`.
     */
    public static function get_environment() {
        return 'sandbox' === get_option( 'wpmelhorenvio_token_environment', 'production' ) ? 'sandbox' : 'production';
    }


    /**
     * Legacy token of the active environment.
     *
     * Read from the plugin's own options, never copied into HubGo's: the token
     * stays where the store manages it, so rotating it there is enough.
     *
     * @since 3.4.0
     * @return string
     */
    public static function get_token() {
        $option = 'sandbox' === self::get_environment() ? 'wpmelhorenvio_token_sandbox' : 'wpmelhorenvio_token';

        return trim( (string) get_option( $option, '' ) );
    }
}

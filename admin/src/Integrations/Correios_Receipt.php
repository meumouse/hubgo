<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Log;

use WC_Order;
use WP_Error;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Correios electronic delivery receipt ("AR Eletrônico", API 392).
 *
 * For parcels posted with "Aviso de Recebimento", the Correios keep who signed
 * for the delivery. After a Correios delivery is confirmed, HubGo asks for the
 * latest receipt event and keeps the receiver's name, a masked document and
 * the receipt date on the order; the receipt PDF is fetched only when a shop
 * manager opens it ({@see \MeuMouse\Hubgo\API\Routes\Correios_Receipt_Pdf}).
 *
 * The API publishes no authentication scheme. The card token is sent along,
 * which is what the other CWS APIs expect; a refusal is logged on the
 * Correios panel and never retried in a loop.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Correios_Receipt {

    /**
     * API base.
     *
     * @since 3.4.0
     * @var string
     */
    const BASE_URL = 'https://apps.correios.com.br/areletronico-rs/v1/ars/';

    /**
     * Action Scheduler hook of the deferred lookup.
     *
     * @since 3.4.0
     * @var string
     */
    const FETCH_HOOK = 'hubgo_correios_fetch_receipt';

    /**
     * Order meta holding the receipt summary.
     *
     * @since 3.4.0
     * @var string
     */
    const META_KEY = '_hubgo_correios_receipt';

    /**
     * Whether hooks were added.
     *
     * @since 3.4.0
     * @var bool
     */
    private static $booted = false;


    /**
     * Hook the lookup.
     *
     * @since 3.4.0
     * @return void
     */
    public static function boot() {
        if ( self::$booted ) {
            return;
        }

        self::$booted = true;

        add_action( self::FETCH_HOOK, array( __CLASS__, 'fetch_for_order' ), 10, 2 );

        if ( self::is_enabled() ) {
            add_action( 'Hubgo/Delivery/Delivered', array( __CLASS__, 'schedule_fetch' ), 10, 2 );
        }
    }


    /**
     * Whether receipts should be fetched.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function is_enabled() {
        return Correios::is_enabled() && 'yes' === Settings::get_setting( 'correios_fetch_receipt', 'no' );
    }


    /**
     * Queue the lookup after a Correios delivery.
     *
     * Deferred by a few minutes: the receipt is registered by the delivery
     * office after the delivery event itself.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @param array $event Delivery event.
     * @return void
     */
    public static function schedule_fetch( $order_id, $event ) {
        $event = is_array( $event ) ? $event : array();
        $code = Shipment_Event::normalize_code( $event['tracking_code'] ?? '' );

        if ( Correios_Shipments::SLUG !== ( $event['provider'] ?? '' ) || ! preg_match( Correios_Shipments::CODE_PATTERN, $code ) || ! function_exists('as_schedule_single_action') ) {
            return;
        }

        as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::FETCH_HOOK, array( absint( $order_id ), $code ), 'hubgo' );
    }


    /**
     * Fetch and store the receipt of one object.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @param string $code Object code.
     * @return array|WP_Error Stored summary.
     */
    public static function fetch_for_order( $order_id, $code ) {
        $order = wc_get_order( absint( $order_id ) );

        if ( ! $order instanceof WC_Order ) {
            return new WP_Error( 'hubgo_ar_order', __( 'Order not found.', 'hubgo' ) );
        }

        $receipt = self::get_latest_event( $code );

        if ( is_wp_error( $receipt ) ) {
            Shipment_Log::error( Correios_Shipments::SLUG, sprintf(
                /* translators: 1: object code, 2: error message. */
                __( 'Delivery receipt of %1$s unavailable: %2$s', 'hubgo' ),
                $code,
                $receipt->get_error_message()
            ) );

            return $receipt;
        }

        self::store( $order, $receipt );

        return $receipt;
    }


    /**
     * Latest receipt event of an object, summarized.
     *
     * @since 3.4.0
     * @param string $code Object code.
     * @return array{code:string,receiver:string,document:string,received_at:string,description:string}|WP_Error
     */
    public static function get_latest_event( $code ) {
        $code = Shipment_Event::normalize_code( $code );
        $data = self::request( 'ultimoevento', array( 'objetos' => array( $code ) ) );

        if ( is_wp_error( $data ) ) {
            return $data;
        }

        $receipt = self::first_receipt( $data );
        $events = isset( $receipt['eventos'] ) && is_array( $receipt['eventos'] ) ? $receipt['eventos'] : array();

        if ( empty( $events ) ) {
            $message = ! empty( $receipt['mensagem'] ) ? sanitize_text_field( (string) $receipt['mensagem'] ) : __( 'the Correios have no receipt for this object. It may have been posted without "Aviso de Recebimento".', 'hubgo' );

            return new WP_Error( 'hubgo_ar_empty', $message );
        }

        $chosen = end( $events );

        foreach ( $events as $event ) {
            if ( is_array( $event ) && 'BDE' === strtoupper( (string) ( $event['tipoEvento'] ?? '' ) ) && '1' === ltrim( (string) ( $event['statusEvento'] ?? '' ), '0' ) ) {
                $chosen = $event;
                break;
            }
        }

        $chosen = is_array( $chosen ) ? $chosen : array();
        $date = (string) ( $chosen['dataRecebimento'] ?? '' );

        return array(
            'code'        => $code,
            'receiver'    => sanitize_text_field( (string) ( $chosen['nomeRecebedor'] ?? '' ) ),
            'document'    => self::mask_document( (string) ( $chosen['documento'] ?? '' ) ),
            'received_at' => Shipment_Event::normalize_date( '' !== $date ? $date : (string) ( $chosen['dataEvento'] ?? '' ) ),
            'description' => sanitize_text_field( (string) ( $chosen['descricaoEvento'] ?? '' ) ),
        );
    }


    /**
     * Receipt form (PDF) of an object.
     *
     * @since 3.4.0
     * @param string $code Object code.
     * @return string|WP_Error Raw PDF bytes.
     */
    public static function get_pdf( $code ) {
        $data = self::request( 'formularios', array( 'objetos' => array( Shipment_Event::normalize_code( $code ) ) ) );

        if ( is_wp_error( $data ) ) {
            return $data;
        }

        $form = self::first_receipt( $data );
        $pdf = ! empty( $form['pdfBase64'] ) ? base64_decode( (string) $form['pdfBase64'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- PDF payload.

        if ( false === $pdf || 0 !== strpos( $pdf, '%PDF' ) ) {
            return new WP_Error( 'hubgo_ar_pdf', ! empty( $form['mensagem'] ) ? sanitize_text_field( (string) $form['mensagem'] ) : __( 'The Correios returned no receipt form for this object.', 'hubgo' ) );
        }

        return $pdf;
    }


    /**
     * Keep the receipt on the order and complete the delivery record.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @param array $receipt Receipt summary.
     * @return void
     */
    public static function store( WC_Order $order, array $receipt ) {
        $receipt['fetched_at'] = current_time('mysql');

        $order->update_meta_data( self::META_KEY, $receipt );

        // The delivery event usually names nobody: the receipt is what does.
        $event = $order->get_meta( Delivery_Service::META_EVENT, true );

        if ( is_array( $event ) && empty( $event['receiver']['name'] ) && '' !== $receipt['receiver'] ) {
            $event['receiver'] = array_filter( array(
                'name'     => $receipt['receiver'],
                'document' => $receipt['document'],
            ) );

            $order->update_meta_data( Delivery_Service::META_EVENT, $event );
        }

        if ( '' !== $receipt['receiver'] ) {
            $order->add_order_note( sprintf(
                /* translators: 1: receiver name, 2: receipt date. */
                __( 'Correios delivery receipt: received by %1$s on %2$s.', 'hubgo' ),
                $receipt['receiver'],
                '' !== $receipt['received_at'] ? wc_format_datetime( wc_string_to_datetime( $receipt['received_at'] ) ) : '—'
            ) );
        }

        $order->save();
    }


    /**
     * Stored receipt summary of an order.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @return array
     */
    public static function get_stored( WC_Order $order ) {
        $receipt = $order->get_meta( self::META_KEY, true );

        return is_array( $receipt ) ? $receipt : array();
    }


    /**
     * Keep only the last three characters of a document.
     *
     * The receipt is proof of delivery, not an identity record: the full
     * number is not needed on the order and is not kept there.
     *
     * @since 3.4.0
     * @param string $document Document number.
     * @return string
     */
    public static function mask_document( $document ) {
        $document = preg_replace( '/[^A-Za-z0-9]/', '', (string) $document );

        if ( strlen( $document ) <= 3 ) {
            return '' === $document ? '' : str_repeat( '*', strlen( $document ) );
        }

        return str_repeat( '*', strlen( $document ) - 3 ) . substr( $document, -3 );
    }


    /**
     * First receipt of an answer: the API returns a list (200) or one object (201).
     *
     * @since 3.4.0
     * @param array $data Decoded answer.
     * @return array
     */
    private static function first_receipt( $data ) {
        if ( isset( $data[0] ) && is_array( $data[0] ) ) {
            return $data[0];
        }

        return is_array( $data ) ? $data : array();
    }


    /**
     * Call the AR Eletrônico API.
     *
     * @since 3.4.0
     * @param string $endpoint `ultimoevento`, `eventos`, `primeiroevento` or `formularios`.
     * @param array $body Request body.
     * @return array|WP_Error
     */
    private static function request( $endpoint, array $body ) {
        $api = new Correios_Api();
        $headers = array(
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        );

        if ( $api->has_credentials() ) {
            $token = $api->get_token();

            if ( ! is_wp_error( $token ) ) {
                $headers['Authorization'] = 'Bearer ' . $token;
            }
        }

        $response = wp_remote_post( self::BASE_URL . $endpoint, array(
            'timeout' => 20,
            'headers' => $headers,
            'body'    => wp_json_encode( $body ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
            return new WP_Error( 'hubgo_ar_http', sprintf(
                /* translators: %d: HTTP status code. */
                __( 'the AR Eletrônico API answered with HTTP %d.', 'hubgo' ),
                $status
            ), array( 'status' => $status ) );
        }

        return $data;
    }
}

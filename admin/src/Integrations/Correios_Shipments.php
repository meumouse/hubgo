<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Core\Shipments\Abstract_Shipment_Provider;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Tracking_Manager;

use WC_Order;
use WP_Error;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Correios as a source of shipment progress, through SRO Rastro.
 *
 * Polling only. The Correios catalog lists a webhook API, but it is granted
 * per contract and has no public documentation to build against; SRO Rastro
 * answers up to fifty objects per request, so an hourly pass costs a handful
 * of calls even on a busy store.
 *
 * SRO events are a code plus a type: `BDE`/`BDI`/`BDR` (final delivery
 * events) with type `01` mean "delivered to the addressee"; the same codes
 * with other types are failed attempts, refusals or returns. The delivered
 * pairs can be extended with `Hubgo/Correios/Delivered_Events`.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Correios_Shipments extends Abstract_Shipment_Provider {

    /**
     * Provider slug.
     *
     * @since 3.4.0
     * @var string
     */
    const SLUG = 'correios';

    /**
     * Correios S10 object code (two letters, nine digits, two letters).
     *
     * @since 3.4.0
     * @var string
     */
    const CODE_PATTERN = '/^[A-Z]{2}\d{9}[A-Z]{2}$/';

    /**
     * Event code => status for events that mean the same whatever their type.
     *
     * @since 3.4.0
     * @var array<string,string>
     */
    const EVENT_CODES = array(
        'PO'  => Shipment_Event::STATUS_POSTED,
        'PAR' => Shipment_Event::STATUS_IN_TRANSIT,
        'RO'  => Shipment_Event::STATUS_IN_TRANSIT,
        'DO'  => Shipment_Event::STATUS_IN_TRANSIT,
        'TRI' => Shipment_Event::STATUS_IN_TRANSIT,
        'OEC' => Shipment_Event::STATUS_OUT_FOR_DELIVERY,
        'LDI' => Shipment_Event::STATUS_AWAITING_PICKUP,
        'LDE' => Shipment_Event::STATUS_AWAITING_PICKUP,
        'FC'  => Shipment_Event::STATUS_PROBLEM,
        'BLQ' => Shipment_Event::STATUS_PROBLEM,
        'CMR' => Shipment_Event::STATUS_PROBLEM,
        'EST' => Shipment_Event::STATUS_PROBLEM,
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
        return 'Correios';
    }


    /**
     * @inheritDoc
     */
    public function is_active() {
        return Correios::is_enabled() && Correios::confirms_delivery();
    }


    /**
     * Polling, once credentials exist.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    protected function get_features() {
        return ( new Correios_Api() )->has_credentials() ? array( 'polling' ) : array();
    }


    /**
     * Correios object codes of an order.
     *
     * Codes HubGo holds are taken when their provider is Correios, or when no
     * other platform claims them and they have the Correios shape; codes the
     * Correios plugins keep are taken as they are. A code already delivered is
     * never asked about again.
     *
     * @since 3.4.0
     * @param WC_Order $order Order being polled.
     * @return array
     */
    public function get_poll_targets( WC_Order $order ) {
        $codes = array();
        $delivered = array();

        foreach ( ( new Tracking_Manager() )->get_stored_items( $order->get_id() ) as $item ) {
            if ( empty( $item['tracking_number'] ) ) {
                continue;
            }

            $code = Shipment_Event::normalize_code( $item['tracking_number'] );

            if ( ! empty( $item['delivered_at'] ) ) {
                $delivered[ $code ] = true;
                continue;
            }

            $provider = strtolower( (string) ( $item['provider'] ?? '' ) );

            if ( 'correios' === $provider || ( ! in_array( $provider, array( 'frenet', 'melhor envio' ), true ) && preg_match( self::CODE_PATTERN, $code ) ) ) {
                $codes[ $code ] = true;
            }
        }

        foreach ( Correios::get_plugin_codes( $order ) as $code ) {
            $codes[ Shipment_Event::normalize_code( $code ) ] = true;
        }

        $targets = array();

        foreach ( array_keys( $codes ) as $code ) {
            if ( ! isset( $delivered[ $code ] ) && preg_match( self::CODE_PATTERN, $code ) ) {
                $targets[] = array( 'code' => $code );
            }
        }

        return $targets;
    }


    /**
     * @inheritDoc
     */
    public function get_poll_batch_size() {
        return Correios_Api::MAX_CODES;
    }


    /**
     * Ask SRO Rastro about a batch of objects.
     *
     * @since 3.4.0
     * @param array $targets Poll targets.
     * @return array<int,Shipment_Event>|WP_Error
     */
    public function poll( array $targets ) {
        $by_code = array();

        foreach ( $targets as $target ) {
            $by_code[ strtoupper( (string) $target['code'] ) ][] = (int) $target['order_id'];
        }

        $objects = ( new Correios_Api() )->get_objects( array_keys( $by_code ) );

        if ( is_wp_error( $objects ) ) {
            return $objects;
        }

        $events = array();

        foreach ( $objects as $code => $object ) {
            if ( ! isset( $by_code[ $code ] ) || empty( $object['eventos'] ) || ! is_array( $object['eventos'] ) ) {
                continue;
            }

            $event = self::build_event( $code, (array) reset( $object['eventos'] ) );

            if ( ! $event ) {
                continue;
            }

            foreach ( array_unique( $by_code[ $code ] ) as $order_id ) {
                $events[] = $event->with_order_id( $order_id );
            }
        }

        return $events;
    }


    /**
     * Build an event from one SRO event.
     *
     * @since 3.4.0
     * @param string $code Object code.
     * @param array $entry SRO event (`codigo`, `tipo`, `dtHrCriado`, `descricao`, `unidade`).
     * @return Shipment_Event|null
     */
    public static function build_event( $code, array $entry ) {
        $event_code = strtoupper( trim( (string) ( $entry['codigo'] ?? '' ) ) );
        $type = trim( (string) ( $entry['tipo'] ?? '' ) );

        if ( '' === $event_code ) {
            return null;
        }

        $address = isset( $entry['unidade']['endereco'] ) && is_array( $entry['unidade']['endereco'] ) ? $entry['unidade']['endereco'] : array();
        $location = trim( implode( '/', array_filter( array( (string) ( $address['cidade'] ?? '' ), (string) ( $address['uf'] ?? '' ) ) ) ) );
        $description = trim( (string) ( $entry['descricao'] ?? '' ) . ( ! empty( $entry['detalhe'] ) ? ' — ' . $entry['detalhe'] : '' ) );

        return new Shipment_Event( array(
            'provider'      => self::SLUG,
            'status'        => self::status_for( $event_code, $type, (string) ( $entry['descricao'] ?? '' ) ),
            'tracking_code' => $code,
            'occurred_at'   => (string) ( $entry['dtHrCriado'] ?? '' ),
            'description'   => $description,
            'location'      => $location,
            'carrier_code'  => $event_code . '-' . self::pad_type( $type ),
            'raw'           => $entry,
        ) );
    }


    /**
     * Normalized status of an SRO event.
     *
     * @since 3.4.0
     * @param string $event_code SRO event code (BDE, OEC, …).
     * @param string $type SRO event type ("01", "1", …).
     * @param string $description Event description.
     * @return string
     */
    public static function status_for( $event_code, $type, $description = '' ) {
        $event_code = strtoupper( trim( (string) $event_code ) );
        $type = self::pad_type( $type );

        if ( self::is_delivered( $event_code, $type ) ) {
            return Shipment_Event::STATUS_DELIVERED;
        }

        $text = function_exists('mb_strtolower') ? mb_strtolower( (string) $description ) : strtolower( (string) $description );

        if ( preg_match( '/remetente|devolvid|devolu[çc][ãa]o/u', $text ) ) {
            return Shipment_Event::STATUS_RETURNING;
        }

        if ( in_array( $event_code, array( 'BDE', 'BDI', 'BDR' ), true ) ) {
            // Every other type of a final event: refused, absent addressee,
            // wrong address, held for inspection — none of them a delivery.
            return Shipment_Event::STATUS_PROBLEM;
        }

        if ( isset( self::EVENT_CODES[ $event_code ] ) ) {
            return self::EVENT_CODES[ $event_code ];
        }

        return Shipment_Event::STATUS_IN_TRANSIT;
    }


    /**
     * Whether an SRO code/type pair means "delivered to the addressee".
     *
     * @since 3.4.0
     * @param string $event_code SRO event code.
     * @param string $type Two-digit type.
     * @return bool
     */
    public static function is_delivered( $event_code, $type ) {
        /**
         * Filter the SRO event code/type pairs that confirm a delivery.
         *
         * @since 3.4.0
         * @param array<string,array<int,string>> $pairs Event code => two-digit types.
         */
        $pairs = (array) apply_filters( 'Hubgo/Correios/Delivered_Events', array(
            'BDE' => array( '01' ),
            'BDI' => array( '01' ),
            'BDR' => array( '01' ),
        ) );

        return isset( $pairs[ $event_code ] ) && in_array( self::pad_type( $type ), array_map( array( __CLASS__, 'pad_type' ), (array) $pairs[ $event_code ] ), true );
    }


    /**
     * SRO types come as "1" or "01"; compare them as two digits.
     *
     * @since 3.4.0
     * @param string|int $type Type.
     * @return string
     */
    public static function pad_type( $type ) {
        $type = trim( (string) $type );

        return ctype_digit( $type ) ? str_pad( $type, 2, '0', STR_PAD_LEFT ) : $type;
    }
}

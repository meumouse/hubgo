<?php

namespace MeuMouse\Hubgo\Core\Shipments;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * One carrier event, in the shape every HubGo consumer reads.
 *
 * Melhor Envio, Frenet and the Correios answer in three vocabularies — an
 * `order.delivered` webhook, an `EventType` 9, a `BDE` event of `tipo` 01 — and
 * reach HubGo through three channels: a hook of the carrier's own plugin, a
 * webhook, a poll. Each provider translates what it received into this object
 * once, at the edge, so {@see \MeuMouse\Hubgo\Core\Delivery_Service} and every
 * listener downstream reason about one status list and never about a carrier.
 *
 * The object is a value: it is built, read and serialized (it travels through
 * Action Scheduler as an array), never mutated after construction.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
class Shipment_Event {

    /**
     * Normalized statuses.
     *
     * @since 3.4.0
     * @var string
     */
    const STATUS_POSTED           = 'posted';
    const STATUS_IN_TRANSIT       = 'in_transit';
    const STATUS_OUT_FOR_DELIVERY = 'out_for_delivery';
    const STATUS_AWAITING_PICKUP  = 'awaiting_pickup';
    const STATUS_DELIVERED        = 'delivered';
    const STATUS_RETURNING        = 'returning';
    const STATUS_PROBLEM          = 'problem';
    const STATUS_CANCELLED        = 'cancelled';
    const STATUS_UNKNOWN          = 'unknown';

    /**
     * Provider slug that produced the event (`melhor_envio`, `frenet`, `correios`, `manual`).
     *
     * @since 3.4.0
     * @var string
     */
    protected $provider = '';

    /**
     * Normalized status, one of the STATUS_* constants.
     *
     * @since 3.4.0
     * @var string
     */
    protected $status = self::STATUS_UNKNOWN;

    /**
     * Tracking code the event is about, normalized by {@see self::normalize_code()}.
     *
     * @since 3.4.0
     * @var string
     */
    protected $tracking_code = '';

    /**
     * Identifier of the shipment on the provider side (Melhor Envio label UUID,
     * Frenet ShipmentId), used to find the order when no code travels with it.
     *
     * @since 3.4.0
     * @var string
     */
    protected $external_id = '';

    /**
     * WooCommerce order ID, when the channel already knows it.
     *
     * @since 3.4.0
     * @var int
     */
    protected $order_id = 0;

    /**
     * When the event happened, `Y-m-d H:i:s` in the site timezone.
     *
     * @since 3.4.0
     * @var string
     */
    protected $occurred_at = '';

    /**
     * Carrier wording of the event ("Objeto entregue ao destinatário").
     *
     * @since 3.4.0
     * @var string
     */
    protected $description = '';

    /**
     * Where the event happened, as the carrier spelled it.
     *
     * @since 3.4.0
     * @var string
     */
    protected $location = '';

    /**
     * Carrier's own event code (`BDE/01`, `9`, `order.delivered`).
     *
     * @since 3.4.0
     * @var string
     */
    protected $carrier_code = '';

    /**
     * Who received the parcel, when the channel says so (AR Eletrônico).
     *
     * @since 3.4.0
     * @var array{name?:string,document?:string}
     */
    protected $receiver = array();

    /**
     * Provider payload, kept for listeners that need a field HubGo does not map.
     *
     * @since 3.4.0
     * @var array
     */
    protected $raw = array();


    /**
     * Constructor.
     *
     * @since 3.4.0
     * @param array $data Event fields, keyed as {@see self::to_array()} returns them.
     */
    public function __construct( array $data = array() ) {
        $this->provider      = sanitize_key( (string) ( $data['provider'] ?? '' ) );
        $this->status        = self::sanitize_status( $data['status'] ?? '' );
        $this->tracking_code = self::normalize_code( $data['tracking_code'] ?? '' );
        $this->external_id   = sanitize_text_field( (string) ( $data['external_id'] ?? '' ) );
        $this->order_id      = absint( $data['order_id'] ?? 0 );
        $this->occurred_at   = self::normalize_date( $data['occurred_at'] ?? '' );
        $this->description   = sanitize_text_field( (string) ( $data['description'] ?? '' ) );
        $this->location      = sanitize_text_field( (string) ( $data['location'] ?? '' ) );
        $this->carrier_code  = sanitize_text_field( (string) ( $data['carrier_code'] ?? '' ) );
        $this->receiver      = self::sanitize_receiver( $data['receiver'] ?? array() );
        $this->raw           = is_array( $data['raw'] ?? null ) ? $data['raw'] : array();
    }


    /**
     * Build an event from its array form.
     *
     * @since 3.4.0
     * @param array $data Event fields.
     * @return self
     */
    public static function from_array( $data ) {
        return new self( is_array( $data ) ? $data : array() );
    }


    /**
     * Every normalized status.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    public static function get_statuses() {
        return array(
            self::STATUS_POSTED,
            self::STATUS_IN_TRANSIT,
            self::STATUS_OUT_FOR_DELIVERY,
            self::STATUS_AWAITING_PICKUP,
            self::STATUS_DELIVERED,
            self::STATUS_RETURNING,
            self::STATUS_PROBLEM,
            self::STATUS_CANCELLED,
            self::STATUS_UNKNOWN,
        );
    }


    /**
     * Readable label of a normalized status.
     *
     * @since 3.4.0
     * @param string $status Normalized status.
     * @return string
     */
    public static function get_status_label( $status ) {
        $labels = array(
            self::STATUS_POSTED           => __( 'Posted', 'hubgo' ),
            self::STATUS_IN_TRANSIT       => __( 'In transit', 'hubgo' ),
            self::STATUS_OUT_FOR_DELIVERY => __( 'Out for delivery', 'hubgo' ),
            self::STATUS_AWAITING_PICKUP  => __( 'Awaiting pickup', 'hubgo' ),
            self::STATUS_DELIVERED        => __( 'Delivered', 'hubgo' ),
            self::STATUS_RETURNING        => __( 'Returning to sender', 'hubgo' ),
            self::STATUS_PROBLEM          => __( 'Delivery problem', 'hubgo' ),
            self::STATUS_CANCELLED        => __( 'Cancelled', 'hubgo' ),
            self::STATUS_UNKNOWN          => __( 'Other event', 'hubgo' ),
        );

        return $labels[ $status ] ?? '';
    }


    /**
     * Reduce a status to one of the known values.
     *
     * @since 3.4.0
     * @param mixed $status Raw status.
     * @return string
     */
    public static function sanitize_status( $status ) {
        $status = sanitize_key( (string) $status );

        return in_array( $status, self::get_statuses(), true ) ? $status : self::STATUS_UNKNOWN;
    }


    /**
     * Normalize a tracking code for comparison and lookup.
     *
     * Carriers, plugins and shop managers disagree on case and spacing
     * ("ab 123456789 br", "AB123456789BR"), and the order lookup is a string
     * equality on an indexed meta value, so every code is reduced to the same
     * form on the way in and on the way out.
     *
     * @since 3.4.0
     * @param mixed $code Raw tracking code.
     * @return string
     */
    public static function normalize_code( $code ) {
        if ( ! is_scalar( $code ) ) {
            return '';
        }

        return strtoupper( (string) preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $code ) );
    }


    /**
     * Normalize a date to `Y-m-d H:i:s` in the site timezone.
     *
     * Accepts an ISO 8601 string (Melhor Envio), the Brazilian `d/m/Y H:i[:s]`
     * form (Frenet, Correios AR) or a Unix timestamp. Anything unreadable becomes
     * an empty string rather than a wrong date.
     *
     * @since 3.4.0
     * @param mixed $date Raw date.
     * @return string
     */
    public static function normalize_date( $date ) {
        if ( is_numeric( $date ) && (int) $date > 0 ) {
            return wp_date( 'Y-m-d H:i:s', (int) $date );
        }

        $date = trim( (string) $date );

        if ( '' === $date ) {
            return '';
        }

        $timezone = wp_timezone();

        if ( preg_match( '#^(\d{2})/(\d{2})/(\d{4})(?:\s+(\d{2}):(\d{2})(?::(\d{2}))?)?$#', $date, $parts ) ) {
            $parsed = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                sprintf( '%s-%s-%s %s:%s:%s', $parts[3], $parts[2], $parts[1], $parts[4] ?? '00', $parts[5] ?? '00', $parts[6] ?? '00' ),
                $timezone
            );
        } else {
            try {
                $parsed = new \DateTimeImmutable( $date, $timezone );
            } catch ( \Exception $e ) {
                $parsed = false;
            }
        }

        if ( ! $parsed ) {
            return '';
        }

        return $parsed->setTimezone( $timezone )->format('Y-m-d H:i:s');
    }


    /**
     * Keep only the receiver fields HubGo stores.
     *
     * @since 3.4.0
     * @param mixed $receiver Raw receiver data.
     * @return array
     */
    private static function sanitize_receiver( $receiver ) {
        if ( ! is_array( $receiver ) ) {
            return array();
        }

        $clean = array();

        foreach ( array( 'name', 'document' ) as $key ) {
            if ( isset( $receiver[ $key ] ) && '' !== trim( (string) $receiver[ $key ] ) ) {
                $clean[ $key ] = sanitize_text_field( (string) $receiver[ $key ] );
            }
        }

        return $clean;
    }


    /**
     * Provider slug.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_provider() {
        return $this->provider;
    }


    /**
     * Normalized status.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_status() {
        return $this->status;
    }


    /**
     * Whether the event reports the parcel as delivered.
     *
     * @since 3.4.0
     * @return bool
     */
    public function is_delivered() {
        return self::STATUS_DELIVERED === $this->status;
    }


    /**
     * Tracking code.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_tracking_code() {
        return $this->tracking_code;
    }


    /**
     * Provider-side shipment identifier.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_external_id() {
        return $this->external_id;
    }


    /**
     * Order ID, when known.
     *
     * @since 3.4.0
     * @return int
     */
    public function get_order_id() {
        return $this->order_id;
    }


    /**
     * Copy of the event bound to an order.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @return self
     */
    public function with_order_id( $order_id ) {
        $data = $this->to_array();
        $data['order_id'] = absint( $order_id );

        return new self( $data );
    }


    /**
     * When the event happened (`Y-m-d H:i:s`, site timezone), or an empty string.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_occurred_at() {
        return $this->occurred_at;
    }


    /**
     * Carrier description.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_description() {
        return $this->description;
    }


    /**
     * Location.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_location() {
        return $this->location;
    }


    /**
     * Carrier event code.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_carrier_code() {
        return $this->carrier_code;
    }


    /**
     * Receiver data.
     *
     * @since 3.4.0
     * @return array
     */
    public function get_receiver() {
        return $this->receiver;
    }


    /**
     * Provider payload.
     *
     * @since 3.4.0
     * @return array
     */
    public function get_raw() {
        return $this->raw;
    }


    /**
     * Identity of the event, used to drop a webhook delivered twice.
     *
     * Carriers retry on a slow answer, so the same event routinely arrives more
     * than once; the raw payload is left out because a retry may differ in a
     * timestamp field that says nothing about the shipment.
     *
     * @since 3.4.0
     * @return string
     */
    public function get_fingerprint() {
        return md5( implode( '|', array(
            $this->provider,
            $this->status,
            $this->tracking_code,
            $this->external_id,
            $this->carrier_code,
            $this->occurred_at,
        ) ) );
    }


    /**
     * Array form, safe to store in order meta and to pass to Action Scheduler.
     *
     * @since 3.4.0
     * @param bool $with_raw Whether to include the provider payload.
     * @return array
     */
    public function to_array( $with_raw = true ) {
        $data = array(
            'provider'      => $this->provider,
            'status'        => $this->status,
            'tracking_code' => $this->tracking_code,
            'external_id'   => $this->external_id,
            'order_id'      => $this->order_id,
            'occurred_at'   => $this->occurred_at,
            'description'   => $this->description,
            'location'      => $this->location,
            'carrier_code'  => $this->carrier_code,
            'receiver'      => $this->receiver,
        );

        if ( $with_raw ) {
            $data['raw'] = $this->raw;
        }

        return $data;
    }
}

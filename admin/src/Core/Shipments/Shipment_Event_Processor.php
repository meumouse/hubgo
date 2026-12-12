<?php

namespace MeuMouse\Hubgo\Core\Shipments;

use MeuMouse\Hubgo\Core\Delivery_Service;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Hands carrier events to the delivery service, once each.
 *
 * A webhook has seconds to be answered — Melhor Envio gives up after 6, Frenet
 * after 10 — and applying a delivery can mean an order save, a status change
 * and an e-mail. So a webhook only *queues* its events here
 * ({@see self::queue()}) and is answered straight away; Action Scheduler runs
 * them a moment later. A poll already runs in the background and processes them
 * in place ({@see self::process()}).
 *
 * Both paths drop an event already seen in the last week: carriers retry a
 * webhook they think failed, and a poll reports the latest event again until
 * the next one happens.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
class Shipment_Event_Processor {

    /**
     * Action Scheduler hook processing one queued event.
     *
     * @since 3.4.0
     * @var string
     */
    const ASYNC_HOOK = 'hubgo_process_shipment_event';

    /**
     * Action Scheduler group.
     *
     * @since 3.4.0
     * @var string
     */
    const GROUP = 'hubgo';

    /**
     * Transient prefix of the seen-events memory.
     *
     * @since 3.4.0
     * @var string
     */
    const SEEN_PREFIX = 'hubgo_shp_';


    /**
     * Constructor.
     *
     * @since 3.4.0
     */
    public function __construct() {
        add_action( self::ASYNC_HOOK, array( $this, 'process_queued' ), 10, 2 );
    }


    /**
     * Queue events for background processing.
     *
     * Falls back to processing them in place when Action Scheduler is missing,
     * which only happens on a WooCommerce too old to run HubGo anyway.
     *
     * @since 3.4.0
     * @param array<int,Shipment_Event> $events Events.
     * @param string $channel Channel the events came through.
     * @return int Events queued (duplicates excluded).
     */
    public static function queue( array $events, $channel = 'webhook' ) {
        $queued = 0;

        foreach ( $events as $event ) {
            if ( ! $event instanceof Shipment_Event || ! self::claim( $event ) ) {
                continue;
            }

            if ( function_exists( 'as_enqueue_async_action' ) ) {
                as_enqueue_async_action( self::ASYNC_HOOK, array( $event->to_array(), sanitize_key( $channel ) ), self::GROUP );
            } else {
                self::apply( $event, $channel );
            }

            $queued++;
        }

        return $queued;
    }


    /**
     * Process events in place.
     *
     * @since 3.4.0
     * @param array<int,Shipment_Event> $events Events.
     * @param string $channel Channel the events came through.
     * @return array<int,string> Delivery_Service result per processed event.
     */
    public static function process( array $events, $channel = 'poll' ) {
        $results = array();

        foreach ( $events as $event ) {
            if ( ! $event instanceof Shipment_Event || ! self::claim( $event ) ) {
                continue;
            }

            $results[] = self::apply( $event, $channel );
        }

        return $results;
    }


    /**
     * Action Scheduler callback.
     *
     * @since 3.4.0
     * @param array $event Event array.
     * @param string $channel Channel.
     * @return void
     */
    public function process_queued( $event, $channel = 'webhook' ) {
        self::apply( Shipment_Event::from_array( $event ), $channel );
    }


    /**
     * Apply one event and log the outcome.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Event.
     * @param string $channel Channel.
     * @return string Delivery_Service result.
     */
    private static function apply( Shipment_Event $event, $channel ) {
        $result = Delivery_Service::handle_event( $event );
        $order = Delivery_Service::resolve_order( $event );

        Shipment_Log::event( $order ? $event->with_order_id( $order->get_id() ) : $event, $channel, $result );

        // An event that matched nothing is released, so a later retry — the code
        // saved on the order a minute after the label was posted — still counts.
        if ( Delivery_Service::RESULT_ORDER_NOT_FOUND === $result ) {
            delete_transient( self::SEEN_PREFIX . $event->get_fingerprint() );
        }

        return $result;
    }


    /**
     * Mark an event as seen, refusing one seen in the last week.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Event.
     * @return bool Whether the event is new.
     */
    private static function claim( Shipment_Event $event ) {
        $key = self::SEEN_PREFIX . $event->get_fingerprint();

        if ( false !== get_transient( $key ) ) {
            return false;
        }

        set_transient( $key, 1, WEEK_IN_SECONDS );

        return true;
    }
}

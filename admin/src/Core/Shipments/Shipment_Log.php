<?php

namespace MeuMouse\Hubgo\Core\Shipments;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * What each provider last received, polled and failed at.
 *
 * Two audiences. The shop manager gets a short per-provider summary on the
 * Integrations screen — "last webhook received at…", the last ten events and
 * the last error — which is what answers "is my webhook working?" without a
 * server log. The developer gets every entry in the WooCommerce logger under
 * the `hubgo-shipments` source.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
class Shipment_Log {

    /**
     * Option holding the per-provider summary.
     *
     * @since 3.4.0
     * @var string
     */
    const OPTION = 'hubgo_shipments_log';

    /**
     * Events kept per provider.
     *
     * @since 3.4.0
     * @var int
     */
    const MAX_EVENTS = 10;

    /**
     * WooCommerce logger source.
     *
     * @since 3.4.0
     * @var string
     */
    const SOURCE = 'hubgo-shipments';


    /**
     * Summary of one provider.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @return array{last_webhook_at:string,last_poll_at:string,last_error:string,last_error_at:string,events:array}
     */
    public static function get( $provider ) {
        $log = get_option( self::OPTION, array() );
        $entry = is_array( $log ) && isset( $log[ $provider ] ) && is_array( $log[ $provider ] ) ? $log[ $provider ] : array();

        return wp_parse_args( $entry, array(
            'last_webhook_at' => '',
            'last_poll_at'    => '',
            'last_error'      => '',
            'last_error_at'   => '',
            'events'          => array(),
        ) );
    }


    /**
     * Record that a webhook was received.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @return void
     */
    public static function webhook_received( $provider ) {
        self::update( $provider, array( 'last_webhook_at' => current_time('mysql') ) );
    }


    /**
     * Record that a poll ran.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @return void
     */
    public static function polled( $provider ) {
        self::update( $provider, array( 'last_poll_at' => current_time('mysql') ) );
    }


    /**
     * Record an event and what HubGo did with it.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Event.
     * @param string $channel `webhook`, `poll` or `listener`.
     * @param string $result Delivery_Service result.
     * @return void
     */
    public static function event( Shipment_Event $event, $channel, $result ) {
        $entry = self::get( $event->get_provider() );
        $events = is_array( $entry['events'] ) ? $entry['events'] : array();

        array_unshift( $events, array(
            'time'     => current_time('mysql'),
            'channel'  => sanitize_key( $channel ),
            'code'     => $event->get_tracking_code(),
            'order_id' => $event->get_order_id(),
            'status'   => $event->get_status(),
            'result'   => sanitize_key( $result ),
        ) );

        self::update( $event->get_provider(), array( 'events' => array_slice( $events, 0, self::MAX_EVENTS ) ) );

        self::write( 'info', sprintf(
            '[%s/%s] %s %s -> %s (order %d)',
            $event->get_provider(),
            $channel,
            $event->get_tracking_code() ?: $event->get_external_id(),
            $event->get_status(),
            $result,
            $event->get_order_id()
        ) );
    }


    /**
     * Record an error.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @param string $message Error message.
     * @return void
     */
    public static function error( $provider, $message ) {
        $message = sanitize_text_field( (string) $message );

        self::update( $provider, array(
            'last_error'    => $message,
            'last_error_at' => current_time('mysql'),
        ) );

        self::write( 'warning', sprintf( '[%s] %s', $provider, $message ) );
    }


    /**
     * Merge fields into a provider summary.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @param array $fields Fields to merge.
     * @return void
     */
    private static function update( $provider, $fields ) {
        $provider = sanitize_key( (string) $provider );

        if ( '' === $provider ) {
            return;
        }

        $log = get_option( self::OPTION, array() );
        $log = is_array( $log ) ? $log : array();
        $log[ $provider ] = array_merge( self::get( $provider ), $fields );

        update_option( self::OPTION, $log, false );
    }


    /**
     * Write to the WooCommerce logger.
     *
     * @since 3.4.0
     * @param string $level Log level.
     * @param string $message Message.
     * @return void
     */
    public static function write( $level, $message ) {
        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
        }
    }
}

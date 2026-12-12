<?php

namespace MeuMouse\Hubgo\Core\Shipments;

use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Order_Status;
use MeuMouse\Hubgo\Core\Tracking_Manager;

use WC_Order;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Asks the carriers about shipments nobody told HubGo about.
 *
 * The fallback channel, and for the Correios the only one: no webhook is
 * documented for them, so delivery is learnt by asking. An hourly pass takes a
 * page of open orders, lets every active provider say which of their parcels it
 * can look up, and asks in batches.
 *
 * Three things keep the pass cheap on a large store:
 *
 * - **Spacing.** An order is checked at most every few hours
 *   (`_hubgo_shipments_checked_at`), so one page per hour walks the backlog
 *   instead of re-asking about the same parcels.
 * - **A horizon.** Orders older than the horizon are left alone — a parcel that
 *   has not arrived in two months is a support case, not something polling fixes.
 * - **Delivered orders are out.** The query excludes them, so the set only
 *   shrinks as parcels arrive.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
class Tracking_Poller {

    /**
     * Cron hook of the hourly pass.
     *
     * @since 3.4.0
     * @var string
     */
    const CRON_HOOK = 'hubgo_poll_shipments';

    /**
     * Order meta: Unix time of the last check.
     *
     * @since 3.4.0
     * @var string
     */
    const CHECKED_META = '_hubgo_shipments_checked_at';

    /**
     * Orders checked per pass.
     *
     * @since 3.4.0
     * @var int
     */
    const BATCH_SIZE = 30;


    /**
     * Constructor.
     *
     * @since 3.4.0
     */
    public function __construct() {
        add_action( self::CRON_HOOK, array( $this, 'run' ) );

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            // Half an hour out: an update should not spend its first request
            // calling carrier APIs.
            wp_schedule_event( time() + 30 * MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK );
        }
    }


    /**
     * Drop the scheduled pass (plugin deactivation).
     *
     * @since 3.4.0
     * @return void
     */
    public static function unschedule() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }


    /**
     * Run one pass.
     *
     * @since 3.4.0
     * @param string $only_provider Restrict the pass to one provider slug.
     * @param bool $force Ignore the spacing between checks (manual "check now").
     * @return array{orders:int,events:int,delivered:int}
     */
    public function run( $only_provider = '', $force = false ) {
        $summary = array( 'orders' => 0, 'events' => 0, 'delivered' => 0 );
        $providers = Shipment_Provider_Registry::get_active('polling');

        if ( is_string( $only_provider ) && '' !== $only_provider ) {
            $providers = array_intersect_key( $providers, array( $only_provider => true ) );
        }

        if ( empty( $providers ) || ! function_exists( 'wc_get_orders' ) ) {
            return $summary;
        }

        $orders = $this->get_candidate_orders( (bool) $force );
        $targets = array();
        $tracking = new Tracking_Manager();

        foreach ( $orders as $order ) {
            if ( ! $order instanceof WC_Order ) {
                continue;
            }

            // Stamped before asking: a carrier that times out must not keep the
            // same order at the head of every page.
            $order->update_meta_data( self::CHECKED_META, time() );
            $order->save_meta_data();
            $summary['orders']++;

            foreach ( $providers as $slug => $provider ) {
                foreach ( $provider->get_poll_targets( $order ) as $target ) {
                    if ( ! empty( $target['code'] ) || ! empty( $target['external_id'] ) ) {
                        $target['order_id'] = $order->get_id();
                        $targets[ $slug ][] = $target;
                    }
                }
            }
        }

        foreach ( $targets as $slug => $provider_targets ) {
            $provider = $providers[ $slug ];
            $size = max( 1, (int) $provider->get_poll_batch_size() );

            foreach ( array_chunk( $provider_targets, $size ) as $batch ) {
                $events = $provider->poll( $batch );

                if ( is_wp_error( $events ) ) {
                    Shipment_Log::error( $slug, $events->get_error_message() );
                    continue;
                }

                $results = Shipment_Event_Processor::process( is_array( $events ) ? $events : array(), 'poll' );
                $summary['events'] += count( $results );
                $summary['delivered'] += count( array_keys( $results, Delivery_Service::RESULT_DELIVERED, true ) );

                foreach ( $batch as $target ) {
                    if ( ! empty( $target['code'] ) ) {
                        $tracking->touch_checked( $target['order_id'], array( $target['code'] ) );
                    }
                }
            }

            Shipment_Log::polled( $slug );
        }

        return $summary;
    }


    /**
     * Next page of orders worth asking about.
     *
     * @since 3.4.0
     * @param bool $force Ignore the spacing between checks.
     * @return array<int,WC_Order>
     */
    private function get_candidate_orders( $force ) {
        $meta_query = array(
            'relation' => 'AND',
            array(
                'key'     => Delivery_Service::META_DELIVERED_AT,
                'compare' => 'NOT EXISTS',
            ),
        );

        if ( ! $force ) {
            $meta_query[] = array(
                'relation' => 'OR',
                array(
                    'key'     => self::CHECKED_META,
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => self::CHECKED_META,
                    'value'   => time() - self::get_interval(),
                    'compare' => '<',
                    'type'    => 'NUMERIC',
                ),
            );
        }

        $args = array(
            'limit'        => self::BATCH_SIZE,
            'type'         => 'shop_order',
            'status'       => self::get_statuses(),
            'return'       => 'objects',
            'orderby'      => 'date',
            'order'        => 'ASC',
            'date_created' => '>' . ( time() - self::get_horizon_days() * DAY_IN_SECONDS ),
            'meta_query'   => $meta_query,
        );

        /**
         * Filters the query that picks the orders a poll asks about.
         *
         * @since 3.4.0
         * @param array $args Arguments passed to wc_get_orders().
         */
        $orders = wc_get_orders( apply_filters( 'Hubgo/Shipments/Poll_Query', $args ) );

        return is_array( $orders ) ? $orders : array();
    }


    /**
     * Order statuses whose parcels are still on their way (without `wc-`).
     *
     * Includes the in-transit statuses the carrier plugins register, so an order
     * one of them moved forward keeps being followed.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    public static function get_statuses() {
        /**
         * Filters the order statuses the poll looks at.
         *
         * @since 3.4.0
         * @param array<int,string> $statuses Statuses without the `wc-` prefix.
         */
        return (array) apply_filters( 'Hubgo/Shipments/Poll_Statuses', array(
            'processing',
            'on-hold',
            Order_Status::LEGACY_STATUS,
            'frenet-transit',
            'frenet-pickup',
            'in-transit',
            'out-for-delivery',
            'waiting-pickup',
        ) );
    }


    /**
     * Seconds between two checks of the same order.
     *
     * @since 3.4.0
     * @return int
     */
    public static function get_interval() {
        /**
         * Filters the spacing between two checks of the same order.
         *
         * @since 3.4.0
         * @param int $seconds Seconds.
         */
        return max( HOUR_IN_SECONDS, (int) apply_filters( 'Hubgo/Shipments/Poll_Interval', 3 * HOUR_IN_SECONDS ) );
    }


    /**
     * How old an order may be and still be polled, in days.
     *
     * @since 3.4.0
     * @return int
     */
    public static function get_horizon_days() {
        /**
         * Filters how many days after it was placed an order is still polled.
         *
         * @since 3.4.0
         * @param int $days Days.
         */
        return max( 1, (int) apply_filters( 'Hubgo/Shipments/Poll_Horizon_Days', 60 ) );
    }
}

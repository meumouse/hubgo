<?php

namespace MeuMouse\Hubgo\Core;

use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;

use WC_Abstract_Order;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Finds the order a tracking code belongs to.
 *
 * A carrier event names a parcel, never an order, so every webhook and every
 * poll starts with "which order is this code on?". HubGo keeps its codes in one
 * serialized array per order (`_hubgo_tracking_items`), which no database can
 * search, so each code is also written as a row of its own under
 * `_hubgo_tracking_code` — one meta row per code, normalized by
 * {@see Shipment_Event::normalize_code()} — and the lookup becomes an indexed
 * equality that behaves the same under HPOS and the legacy post storage.
 *
 * The index is rewritten from the item list every time the list is saved, so it
 * can never drift from it. Orders saved before 3.4.0 have no index rows yet; a
 * background pass walks them once, a page at a time.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core
 * @author MeuMouse.com
 */
class Tracking_Code_Index {

    /**
     * Order meta holding one normalized tracking code per row.
     *
     * @since 3.4.0
     * @var string
     */
    const META_KEY = '_hubgo_tracking_code';

    /**
     * Cron hook of the one-time backfill.
     *
     * @since 3.4.0
     * @var string
     */
    const BACKFILL_HOOK = 'hubgo_backfill_tracking_code_index';

    /**
     * Option holding the backfill state (`page`, `done`).
     *
     * @since 3.4.0
     * @var string
     */
    const BACKFILL_OPTION = 'hubgo_tracking_code_index_backfill';

    /**
     * Orders indexed per backfill run.
     *
     * @since 3.4.0
     * @var int
     */
    const BATCH_SIZE = 50;


    /**
     * Constructor.
     *
     * @since 3.4.0
     */
    public function __construct() {
        add_action( self::BACKFILL_HOOK, array( $this, 'run_backfill' ) );

        $this->maybe_schedule_backfill();
    }


    /**
     * Schedule the backfill until it reports done.
     *
     * @since 3.4.0
     * @return void
     */
    private function maybe_schedule_backfill() {
        $state = get_option( self::BACKFILL_OPTION, array() );

        if ( ! empty( $state['done'] ) || wp_next_scheduled( self::BACKFILL_HOOK ) ) {
            return;
        }

        // A few minutes out: an update should not spend its first request
        // walking the order table.
        wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::BACKFILL_HOOK );
    }


    /**
     * Drop the scheduled backfill (plugin deactivation).
     *
     * @since 3.4.0
     * @return void
     */
    public static function unschedule() {
        wp_clear_scheduled_hook( self::BACKFILL_HOOK );
    }


    /**
     * Index one page of orders saved before the index existed.
     *
     * Pages by order ID over every order carrying HubGo items rather than asking
     * for "orders without index rows": an order whose list holds no code would
     * never gain a row and would be returned forever.
     *
     * @since 3.4.0
     * @return int Orders indexed in this run.
     */
    public function run_backfill() {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return 0;
        }

        $state = wp_parse_args( get_option( self::BACKFILL_OPTION, array() ), array(
            'page' => 1,
            'done' => false,
        ) );

        if ( $state['done'] ) {
            return 0;
        }

        $orders = wc_get_orders( array(
            'limit'      => self::BATCH_SIZE,
            'paged'      => max( 1, (int) $state['page'] ),
            'type'       => 'shop_order',
            'return'     => 'objects',
            'orderby'    => 'ID',
            'order'      => 'ASC',
            'meta_query' => array(
                array(
                    'key'     => Tracking_Manager::META_KEY,
                    'compare' => 'EXISTS',
                ),
            ),
        ) );

        $orders = is_array( $orders ) ? $orders : array();
        $indexed = 0;

        foreach ( $orders as $order ) {
            if ( ! $order instanceof WC_Abstract_Order ) {
                continue;
            }

            $items = $order->get_meta( Tracking_Manager::META_KEY, true );

            if ( self::sync( $order, is_array( $items ) ? $items : array() ) ) {
                $order->save();
                $indexed++;
            }
        }

        if ( count( $orders ) < self::BATCH_SIZE ) {
            $state['done'] = true;
        } else {
            $state['page'] = (int) $state['page'] + 1;
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BACKFILL_HOOK );
        }

        update_option( self::BACKFILL_OPTION, $state, false );

        return $indexed;
    }


    /**
     * Rewrite an order's index rows from its tracking item list.
     *
     * Only stages the change; the caller saves the order. Returns whether
     * anything changed, so a caller that would otherwise save for nothing can
     * skip the write.
     *
     * @since 3.4.0
     * @param WC_Abstract_Order $order Order to index.
     * @param array $items Tracking items stored on the order.
     * @return bool Whether the index rows changed.
     */
    public static function sync( $order, $items ) {
        if ( ! $order instanceof WC_Abstract_Order ) {
            return false;
        }

        $codes = array();

        foreach ( (array) $items as $item ) {
            if ( is_array( $item ) && ! empty( $item['tracking_number'] ) ) {
                $code = Shipment_Event::normalize_code( $item['tracking_number'] );

                if ( '' !== $code ) {
                    $codes[ $code ] = true;
                }
            }
        }

        $codes = array_keys( $codes );
        $current = array();

        foreach ( $order->get_meta( self::META_KEY, false ) as $meta ) {
            $current[] = (string) $meta->value;
        }

        sort( $codes );
        sort( $current );

        if ( $codes === $current ) {
            return false;
        }

        $order->delete_meta_data( self::META_KEY );

        foreach ( $codes as $code ) {
            $order->add_meta_data( self::META_KEY, $code, false );
        }

        return true;
    }


    /**
     * Find the most recent order carrying a tracking code.
     *
     * HubGo's own index is asked first. When it knows nothing — a code that only
     * exists in another plugin's storage — the integrations that own that storage
     * answer through `Hubgo/Tracking/Find_Order_By_Code`.
     *
     * @since 3.4.0
     * @param string $code Tracking code, in any case or spacing.
     * @return int Order ID, or 0 when no order carries the code.
     */
    public static function find_order_id( $code ) {
        $code = Shipment_Event::normalize_code( $code );

        if ( '' === $code || ! function_exists( 'wc_get_orders' ) ) {
            return 0;
        }

        $ids = wc_get_orders( array(
            'limit'      => 1,
            'type'       => 'shop_order',
            'return'     => 'ids',
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => array(
                array(
                    'key'   => self::META_KEY,
                    'value' => $code,
                ),
            ),
        ) );

        $order_id = is_array( $ids ) && ! empty( $ids ) ? absint( reset( $ids ) ) : 0;

        /**
         * Filters the order a tracking code resolves to.
         *
         * Runs with 0 when HubGo's own index has no match, which is the cue for an
         * integration to search the storage of the plugin it bridges.
         *
         * @since 3.4.0
         * @param int $order_id Order ID found by HubGo, or 0.
         * @param string $code Normalized tracking code.
         */
        return absint( apply_filters( 'Hubgo/Tracking/Find_Order_By_Code', $order_id, $code ) );
    }
}

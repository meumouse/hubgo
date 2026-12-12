<?php

namespace MeuMouse\Hubgo\Core;

use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;

use WC_Abstract_Order;
use WC_Order;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Turns carrier events into order state: the one place an order becomes "delivered".
 *
 * Every channel — a carrier plugin's own hook, a webhook, a poll, a shop manager
 * picking the status by hand — ends here, so the rules below hold whichever way
 * the news arrived:
 *
 * - **Once.** The order is stamped (`_hubgo_delivered_at`) before anything is
 *   announced, and a stamped order is never delivered again. Carriers retry
 *   webhooks and a poll can see the same event twice; the customer must still
 *   hear about the delivery a single time.
 * - **Every parcel.** With the default policy an order shipped in several parcels
 *   is delivered when the last of them arrives. Each code's progress is kept on
 *   its own tracking item ({@see Tracking_Manager::record_event()}).
 * - **Never backwards.** Cancelled, refunded, failed and unpaid orders are left
 *   alone, and so is an order already completed: completion is a later state.
 * - **One owner per status.** When the carrier plugin already moved the order to
 *   a delivered status of its own (Frenet's `frenet-delivered`, Correios
 *   Automático's `delivered`), that status is respected: HubGo records the
 *   delivery and fires its hook, but changes nothing a second time, which would
 *   mean a second e-mail to the customer.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core
 * @author MeuMouse.com
 */
class Delivery_Service {

    /**
     * Order meta: when the delivery happened (`Y-m-d H:i:s`, site timezone).
     *
     * @since 3.4.0
     * @var string
     */
    const META_DELIVERED_AT = '_hubgo_delivered_at';

    /**
     * Order meta: provider slug that reported the delivery.
     *
     * @since 3.4.0
     * @var string
     */
    const META_SOURCE = '_hubgo_delivered_source';

    /**
     * Order meta: the delivery event, without the raw provider payload.
     *
     * @since 3.4.0
     * @var string
     */
    const META_EVENT = '_hubgo_delivered_event';

    /**
     * Provider slug of a delivery recorded by hand.
     *
     * @since 3.4.0
     * @var string
     */
    const MANUAL_PROVIDER = 'manual';

    /**
     * Results of {@see self::handle_event()} and {@see self::mark_delivered()}.
     *
     * @since 3.4.0
     * @var string
     */
    const RESULT_ORDER_NOT_FOUND   = 'order_not_found';
    const RESULT_RECORDED          = 'recorded';
    const RESULT_DELIVERED         = 'delivered';
    const RESULT_PARTIAL           = 'partial';
    const RESULT_ALREADY_DELIVERED = 'already_delivered';
    const RESULT_SKIPPED_STATUS    = 'skipped_status';

    /**
     * Whether the manual-status listener was wired this request.
     *
     * The class is booted once by the plugin, but a guard costs nothing and keeps
     * a second instance from announcing a hand-picked delivery twice.
     *
     * @since 3.4.0
     * @var bool
     */
    protected static $listener_registered = false;


    /**
     * Constructor.
     *
     * @since 3.4.0
     */
    public function __construct() {
        if ( self::$listener_registered ) {
            return;
        }

        self::$listener_registered = true;

        add_action( 'woocommerce_order_status_' . Order_Status::DELIVERED_SLUG, array( $this, 'record_manual_delivery' ), 10, 2 );
    }


    /**
     * Apply a carrier event to the order it belongs to.
     *
     * Records the progress on the matching tracking item, announces the event and,
     * when the parcel was delivered, hands over to {@see self::mark_delivered()}.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Normalized carrier event.
     * @return string One of the RESULT_* constants.
     */
    public static function handle_event( Shipment_Event $event ) {
        $order = self::resolve_order( $event );

        if ( ! $order ) {
            return self::RESULT_ORDER_NOT_FOUND;
        }

        $event = $event->with_order_id( $order->get_id() );

        ( new Tracking_Manager() )->record_event( $order->get_id(), $event );

        /**
         * Fired for every carrier event HubGo matched to an order, delivered or not.
         *
         * @since 3.4.0
         * @param int $order_id Order ID.
         * @param array $event Event, as Shipment_Event::to_array() returns it.
         */
        do_action( 'Hubgo/Shipments/Event_Received', $order->get_id(), $event->to_array() );

        if ( ! $event->is_delivered() ) {
            return self::RESULT_RECORDED;
        }

        // The item write above saved a fresh copy of the order; read it back so
        // the delivery is decided on what is actually stored.
        $order = wc_get_order( $order->get_id() );

        return $order ? self::mark_delivered( $order, $event ) : self::RESULT_ORDER_NOT_FOUND;
    }


    /**
     * Find the order an event is about.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Carrier event.
     * @return WC_Order|null
     */
    public static function resolve_order( Shipment_Event $event ) {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return null;
        }

        $order_id = $event->get_order_id();

        if ( ! $order_id && '' !== $event->get_tracking_code() ) {
            $order_id = Tracking_Code_Index::find_order_id( $event->get_tracking_code() );
        }

        /**
         * Filters the order a carrier event resolves to.
         *
         * The hook a provider uses when its event names the shipment by its own
         * identifier (a Melhor Envio label UUID, a Frenet ShipmentId) instead of by
         * a tracking code.
         *
         * @since 3.4.0
         * @param int $order_id Order ID resolved so far, or 0.
         * @param Shipment_Event $event Carrier event.
         */
        $order_id = absint( apply_filters( 'Hubgo/Delivery/Resolve_Order', $order_id, $event ) );
        $order = $order_id ? wc_get_order( $order_id ) : false;

        return $order instanceof WC_Order ? $order : null;
    }


    /**
     * Mark an order as delivered.
     *
     * @since 3.4.0
     * @param WC_Order $order Order delivered.
     * @param Shipment_Event $event Delivery event.
     * @return string One of the RESULT_* constants.
     */
    public static function mark_delivered( WC_Order $order, Shipment_Event $event ) {
        if ( self::is_delivered( $order ) ) {
            return self::RESULT_ALREADY_DELIVERED;
        }

        if ( $order->has_status( self::get_skipped_statuses() ) ) {
            return self::RESULT_SKIPPED_STATUS;
        }

        if ( ! self::policy_satisfied( $order, $event ) ) {
            return self::RESULT_PARTIAL;
        }

        $target = self::get_target_status( $order, $event );

        self::stamp( $order, $event );

        $note = self::build_note( $event );

        if ( '' !== $target && ! $order->has_status( $target ) ) {
            // update_status() saves the order, the stamp included.
            $order->update_status( $target, $note );
            $applied = $target;
        } else {
            $order->add_order_note( $note );
            $order->save();
            $applied = $order->has_status( Order_Status::DELIVERED_SLUG ) ? Order_Status::DELIVERED_SLUG : '';
        }

        self::announce( $order, $event, $applied );

        return self::RESULT_DELIVERED;
    }


    /**
     * Record a delivery a shop manager set by hand.
     *
     * Moving an order to "Order delivered" from the order screen or the bulk
     * action is a delivery too: the order gets the same stamp, and the same hook
     * fires, as when a carrier reports it. An order HubGo itself just moved there
     * is already stamped and is skipped.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @param WC_Order|null $order Order object, when WooCommerce passes it.
     * @return void
     */
    public function record_manual_delivery( $order_id, $order = null ) {
        $order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order || self::is_delivered( $order ) ) {
            return;
        }

        $event = new Shipment_Event( array(
            'provider'    => self::MANUAL_PROVIDER,
            'status'      => Shipment_Event::STATUS_DELIVERED,
            'order_id'    => $order->get_id(),
            'occurred_at' => current_time('mysql'),
        ) );

        self::stamp( $order, $event );
        $order->save();

        self::announce( $order, $event, Order_Status::DELIVERED_SLUG );
    }


    /**
     * Whether an order was already recorded as delivered.
     *
     * @since 3.4.0
     * @param WC_Abstract_Order $order Order.
     * @return bool
     */
    public static function is_delivered( $order ) {
        return $order instanceof WC_Abstract_Order && '' !== (string) $order->get_meta( self::META_DELIVERED_AT, true );
    }


    /**
     * Delivery stored on an order.
     *
     * @since 3.4.0
     * @param WC_Abstract_Order $order Order.
     * @return array{delivered_at:string,source:string,event:array} Empty values when not delivered.
     */
    public static function get_delivery( $order ) {
        if ( ! $order instanceof WC_Abstract_Order ) {
            return array( 'delivered_at' => '', 'source' => '', 'event' => array() );
        }

        $event = $order->get_meta( self::META_EVENT, true );

        return array(
            'delivered_at' => (string) $order->get_meta( self::META_DELIVERED_AT, true ),
            'source'       => (string) $order->get_meta( self::META_SOURCE, true ),
            'event'        => is_array( $event ) ? $event : array(),
        );
    }


    /**
     * Order statuses a delivery never touches (without `wc-`).
     *
     * `pending` is here because an unpaid order that a carrier reports as
     * delivered is a mismatch the shop manager has to look at, not something to
     * paper over by moving the order forward.
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    public static function get_skipped_statuses() {
        /**
         * Filters the order statuses a carrier delivery never changes.
         *
         * @since 3.4.0
         * @param array<int,string> $statuses Statuses without the `wc-` prefix.
         */
        return (array) apply_filters( 'Hubgo/Delivery/Skipped_Statuses', array( 'cancelled', 'refunded', 'failed', 'pending', 'checkout-draft', 'trash' ) );
    }


    /**
     * Delivered statuses owned by other plugins (without `wc-`).
     *
     * @since 3.4.0
     * @return array<int,string>
     */
    public static function get_foreign_delivered_statuses() {
        /**
         * Filters the delivered statuses HubGo respects instead of replacing.
         *
         * @since 3.4.0
         * @param array<int,string> $statuses Statuses without the `wc-` prefix.
         */
        return (array) apply_filters( 'Hubgo/Delivery/Foreign_Statuses', array( 'frenet-delivered', 'delivered' ) );
    }


    /**
     * Status the order moves to, or an empty string to leave it alone.
     *
     * @since 3.4.0
     * @param WC_Order $order Order delivered.
     * @param Shipment_Event $event Delivery event.
     * @return string Status without `wc-`.
     */
    public static function get_target_status( WC_Order $order, Shipment_Event $event ) {
        $choice = (string) Settings::get_setting( 'delivered_order_status', Settings::get_default_value( 'delivered_order_status', Order_Status::DELIVERED_SLUG ) );

        switch ( $choice ) {
            case 'completed':
                $status = 'completed';
                break;
            case 'none':
                $status = '';
                break;
            default:
                $status = Order_Status::DELIVERED_SLUG;
        }

        // Completion is a later state, and a delivered status owned by the
        // carrier's plugin already said what HubGo would say — with its own e-mail.
        if ( $order->has_status( array_merge( array( 'completed' ), self::get_foreign_delivered_statuses() ) ) ) {
            $status = '';
        }

        /**
         * Filters the status an order moves to when it is delivered.
         *
         * Return an empty string to record the delivery without changing the
         * status — what an integration does when the carrier's own plugin is the
         * one that owns the delivered status.
         *
         * @since 3.4.0
         * @param string $status Status without `wc-`, or an empty string.
         * @param WC_Order $order Order delivered.
         * @param Shipment_Event $event Delivery event.
         */
        return sanitize_key( (string) apply_filters( 'Hubgo/Delivery/Target_Status', $status, $order, $event ) );
    }


    /**
     * Whether the delivery policy lets the order count as delivered.
     *
     * With the default policy (`all`) an order whose tracking list carries several
     * codes waits for every one of them. An event whose code is not on the list —
     * a code that lives only in another plugin — speaks for the whole order.
     *
     * @since 3.4.0
     * @param WC_Order $order Order delivered.
     * @param Shipment_Event $event Delivery event.
     * @return bool
     */
    private static function policy_satisfied( WC_Order $order, Shipment_Event $event ) {
        $policy = (string) Settings::get_setting( 'delivered_order_policy', Settings::get_default_value( 'delivered_order_policy', 'all' ) );

        if ( 'any' === $policy ) {
            return true;
        }

        $items = ( new Tracking_Manager() )->get_stored_items( $order->get_id() );
        $codes = array();
        $pending = 0;

        foreach ( $items as $item ) {
            $code = Shipment_Event::normalize_code( $item['tracking_number'] ?? '' );

            if ( '' === $code || isset( $codes[ $code ] ) ) {
                continue;
            }

            $codes[ $code ] = true;

            if ( $code !== $event->get_tracking_code() && empty( $item['delivered_at'] ) ) {
                $pending++;
            }
        }

        if ( '' === $event->get_tracking_code() || ! isset( $codes[ $event->get_tracking_code() ] ) ) {
            return true;
        }

        $satisfied = 0 === $pending;

        /**
         * Filters whether an order counts as delivered under the "every parcel" policy.
         *
         * @since 3.4.0
         * @param bool $satisfied Whether every other code on the order was delivered.
         * @param WC_Order $order Order.
         * @param Shipment_Event $event Delivery event.
         */
        return (bool) apply_filters( 'Hubgo/Delivery/Policy_Satisfied', $satisfied, $order, $event );
    }


    /**
     * Stage the delivery stamp on the order (the caller saves).
     *
     * @since 3.4.0
     * @param WC_Order $order Order delivered.
     * @param Shipment_Event $event Delivery event.
     * @return void
     */
    private static function stamp( WC_Order $order, Shipment_Event $event ) {
        $delivered_at = '' !== $event->get_occurred_at() ? $event->get_occurred_at() : current_time('mysql');

        $order->update_meta_data( self::META_DELIVERED_AT, $delivered_at );
        $order->update_meta_data( self::META_SOURCE, $event->get_provider() );
        $order->update_meta_data( self::META_EVENT, $event->to_array( false ) );
    }


    /**
     * Order note describing the delivery.
     *
     * @since 3.4.0
     * @param Shipment_Event $event Delivery event.
     * @return string
     */
    private static function build_note( Shipment_Event $event ) {
        $source = self::get_provider_label( $event->get_provider() );
        $note = '' !== $event->get_tracking_code()
            /* translators: 1: carrier or platform name, 2: tracking code. */
            ? sprintf( __( 'Delivery confirmed by %1$s for tracking code %2$s.', 'hubgo' ), $source, $event->get_tracking_code() )
            /* translators: %s: carrier or platform name. */
            : sprintf( __( 'Delivery confirmed by %s.', 'hubgo' ), $source );

        if ( '' !== $event->get_description() ) {
            $note .= ' ' . $event->get_description();
        }

        return $note;
    }


    /**
     * Display name of a provider slug.
     *
     * @since 3.4.0
     * @param string $provider Provider slug.
     * @return string
     */
    public static function get_provider_label( $provider ) {
        $labels = array(
            'melhor_envio'   => 'Melhor Envio',
            'frenet'         => 'Frenet',
            'correios'       => 'Correios',
            self::MANUAL_PROVIDER => __( 'the shop manager', 'hubgo' ),
        );

        /**
         * Filters the display names of the delivery providers.
         *
         * @since 3.4.0
         * @param array<string,string> $labels Provider slug => name.
         */
        $labels = (array) apply_filters( 'Hubgo/Delivery/Provider_Labels', $labels );

        return isset( $labels[ $provider ] ) ? (string) $labels[ $provider ] : (string) $provider;
    }


    /**
     * Fire the delivered hook.
     *
     * @since 3.4.0
     * @param WC_Order $order Order delivered.
     * @param Shipment_Event $event Delivery event.
     * @param string $applied_status Status HubGo left the order in, or an empty string when it changed none.
     * @return void
     */
    private static function announce( WC_Order $order, Shipment_Event $event, $applied_status ) {
        /**
         * Fired once per order, when it is delivered.
         *
         * `$applied_status` is the status HubGo moved the order to — its own
         * delivered status, or `completed` when the settings ask for it — and
         * empty when HubGo changed none because the order already sat in a status
         * that belongs to someone else (completed, or a carrier plugin's own
         * delivered status). Anything but HubGo's delivered status is the cue a
         * notification uses to stay quiet instead of repeating one the customer
         * already received: WooCommerce e-mails a completed order on its own.
         *
         * @since 3.4.0
         * @param int $order_id Order ID.
         * @param array $event Delivery event, as Shipment_Event::to_array() returns it.
         * @param string $applied_status Status without `wc-`, or an empty string.
         */
        do_action( 'Hubgo/Delivery/Delivered', $order->get_id(), $event->to_array(), $applied_status );
    }
}

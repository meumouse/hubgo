<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Menu;
use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Providers_Registry;
use MeuMouse\Hubgo\Core\Tracking_Manager;
use MeuMouse\Hubgo\Core\Update_Checker;

defined('ABSPATH') || exit;

/**
 * Flexify Dashboard compatibility.
 *
 * Flexify Dashboard replaces WooCommerce's order screen with its own Vue one,
 * which reads the order from the REST API. Markup printed on `add_meta_boxes`
 * never reaches it, so {@see \MeuMouse\Hubgo\Admin\Order_Tracking_Meta_Box} is
 * simply absent there and a store with the dashboard active has no way to add
 * or remove a tracking code from an order. This class declares the same surface
 * as a node of its order screen instead: a `core/panel` the dashboard draws
 * from data, calling HubGo's own `hubgo/v1/tracking` routes.
 *
 * The orders list needs nothing — the dashboard fires `manage_*_columns`,
 * `manage_*_custom_column` and the bulk action filters of the native list, so
 * the tracking column and "Order shipped" already show up.
 *
 * Unlike every other class in this directory this one registers no catalog
 * card. There is nothing to configure (the panel mirrors the metabox, down to
 * the `enable_order_tracking_admin_ui` toggle that hides both) and nothing to
 * install from HubGo, so a card would only offer a switch whose sole effect is
 * to take the tracking box off the order screen again.
 *
 * @since 3.3.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Flexify_Dashboard {

    /**
     * Lowest node contract this class speaks.
     *
     * Flexify Dashboard publishes it as `FLEXIFY_DASHBOARD_API` and raises it
     * only on an incompatible change, so a newer dashboard still draws these
     * nodes.
     *
     * @since 3.3.0
     * @var int
     */
    const REQUIRED_API = 1;

    /**
     * Action the dashboard runs once per request to collect the nodes.
     *
     * @since 3.3.0
     * @var string
     */
    const REGISTER_ACTION = 'flexify-dashboard/screens/register';

    /**
     * Screen the tracking panel is declared on.
     *
     * @since 3.3.0
     * @var string
     */
    const ORDER_SCREEN = 'woocommerce/order';

    /**
     * Node ID of the tracking panel.
     *
     * The dashboard keys each user's card layout by this ID, so it must never
     * change once released: renaming it resets the position of the panel for
     * everyone who had moved or hidden it.
     *
     * @since 3.3.0
     * @var string
     */
    const NODE_ID = 'hubgo-tracking';


    /**
     * Constructor.
     *
     * @since 3.3.0
     * @return void
     */
    public function __construct() {
        if ( ! self::is_available() ) {
            return;
        }

        // Keeps the "Check for updates" item of the dashboard's plugin card
        // reaching MDS instead of answering from the SDK's 12h cache.
        add_action( 'flexify-dashboard/plugins/check_update', array( $this, 'forget_cached_update_check' ) );

        add_filter( 'flexify-dashboard/style-layering/exclude', array( $this, 'exclude_own_styles' ) );

        if ( 'yes' !== Settings::get_setting( 'enable_order_tracking_admin_ui', Settings::get_default_value( 'enable_order_tracking_admin_ui', 'yes' ) ) ) {
            return;
        }

        add_action( self::REGISTER_ACTION, array( $this, 'register_nodes' ) );
    }


    /**
     * Whether a Flexify Dashboard that understands these nodes is loaded.
     *
     * @since 3.3.0
     * @return bool
     */
    public static function is_available() {
        return defined( 'FLEXIFY_DASHBOARD_API' ) && (int) FLEXIFY_DASHBOARD_API >= self::REQUIRED_API;
    }


    /**
     * Declare HubGo's nodes on the dashboard's screens.
     *
     * @since 3.3.0
     * @param \MeuMouse\Flexify_Dashboard\Screens\Registry $screens Node registry.
     * @return void
     */
    public function register_nodes( $screens ) {
        if ( ! is_object( $screens ) || ! method_exists( $screens, 'add_node' ) ) {
            return;
        }

        // A dashboard that dropped the screen would reject the node with a
        // _doing_it_wrong() notice; ask first and stay quiet instead.
        if ( method_exists( $screens, 'has_screen' ) && ! $screens->has_screen( self::ORDER_SCREEN ) ) {
            return;
        }

        $screens->add_node( self::ORDER_SCREEN, array(
            'id'         => self::NODE_ID,
            'component'  => 'core/panel',
            'region'     => 'side',
            // Between the dashboard's own "Shipping" (40) and "Payment" (50)
            // panels: the tracking code belongs with the shipment.
            'priority'   => 45,
            'label'      => __( 'Tracking', 'hubgo' ),
            'capability' => Menu::get_capability(),
            'per_object' => array( $this, 'panel_for_order' ),
        ) );
    }


    /**
     * The tracking panel of one order.
     *
     * @since 3.3.0
     * @param \WC_Order|\WC_Order_Refund $order Order the screen is showing.
     * @return array<string,mixed>|null Props of the `core/panel` node, or null to drop it.
     */
    public function panel_for_order( $order ) {
        $order_id = is_object( $order ) && method_exists( $order, 'get_id' ) ? absint( $order->get_id() ) : 0;

        if ( ! $order_id ) {
            // Null is what takes the node off this object: an empty props array
            // would leave the dashboard drawing an empty "Tracking" card.
            return null;
        }

        $tracking = new Tracking_Manager();
        $items = array();

        foreach ( $tracking->get_items_for_display( $order_id ) as $item ) {
            $entry = $this->panel_item( $order_id, $item );

            if ( $entry ) {
                $items[] = $entry;
            }
        }

        $blocks = array();

        if ( $items ) {
            $blocks[] = array( 'type' => 'items', 'items' => $items );
        }

        $blocks[] = array( 'type' => 'form', 'form' => $this->panel_form( $order_id ) );

        return array(
            'empty'  => __( 'No tracking code on this order yet.', 'hubgo' ),
            'blocks' => $blocks,
        );
    }


    /**
     * One stored shipment as an entry of the panel's list.
     *
     * @since 3.3.0
     * @param int   $order_id Order ID.
     * @param array $item Tracking item, as {@see Tracking_Manager::get_items_for_display()} returns it.
     * @return array<string,mixed>|null Null for an item the panel cannot identify.
     */
    protected function panel_item( $order_id, $item ) {
        if ( ! is_array( $item ) || empty( $item['tracking_id'] ) ) {
            return null;
        }

        $tracking_id = (string) $item['tracking_id'];
        $read_only = ! empty( $item['read_only'] );

        $entry = array(
            'id'          => $tracking_id,
            'title'       => isset( $item['provider_label'] ) ? (string) $item['provider_label'] : '',
            'description' => isset( $item['tracking_number'] ) ? (string) $item['tracking_number'] : '',
            'url'         => isset( $item['tracking_link'] ) ? (string) $item['tracking_link'] : '',
            // Two data values, not two sentences: the ship date, and where a
            // bridged shipment came from.
            'meta'        => implode( ' · ', array_filter( array(
                isset( $item['date_label'] ) ? (string) $item['date_label'] : '',
                $read_only ? (string) ( $item['source_label'] ?? __( 'Read only', 'hubgo' ) ) : '',
            ) ) ),
        );

        if ( $read_only ) {
            // Injected by an integration from another plugin's data: there is
            // nothing in HubGo's own meta to remove, so offering the action
            // would only produce a "tracking not found" error.
            return $entry;
        }

        $entry['actions'] = array(
            array(
                'id'      => 'remove',
                'label'   => __( 'Remove', 'hubgo' ),
                'icon'    => 'trash',
                'variant' => 'danger',
                'confirm' => __( 'Remove this tracking code from the order?', 'hubgo' ),
                'request' => array(
                    'namespace' => 'hubgo/v1',
                    // The order travels in the query string rather than in a
                    // body: a DELETE body is only read when the client sends a
                    // JSON content type, and the route declares `order_id`
                    // required.
                    'route'     => 'tracking/' . rawurlencode( $tracking_id ) . '?order_id=' . $order_id,
                    'method'    => 'DELETE',
                ),
            ),
        );

        return $entry;
    }


    /**
     * The "add tracking code" form of the panel.
     *
     * Same fields as the metabox, in the same order: picking a known carrier
     * hides the two free-text ones, because the carrier's own URL format builds
     * the link.
     *
     * @since 3.3.0
     * @param int $order_id Order ID.
     * @return array<string,mixed>
     */
    protected function panel_form( $order_id ) {
        return array(
            'label'  => __( 'Add tracking code', 'hubgo' ),
            'fields' => array(
                array(
                    'id'      => 'provider',
                    'type'    => 'select',
                    'label'   => __( 'Carrier', 'hubgo' ),
                    'options' => $this->provider_options(),
                ),
                array(
                    'id'         => 'custom_provider',
                    'type'       => 'text',
                    'label'      => __( 'Carrier name', 'hubgo' ),
                    'depends_on' => array( 'provider' => '' ),
                ),
                array(
                    'id'    => 'tracking_number',
                    'type'  => 'text',
                    'label' => __( 'Tracking code', 'hubgo' ),
                ),
                array(
                    'id'          => 'custom_url',
                    'type'        => 'url',
                    'label'       => __( 'Tracking link', 'hubgo' ),
                    'placeholder' => 'https://',
                    'depends_on'  => array( 'provider' => '' ),
                ),
                array(
                    'id'      => 'ship_date',
                    'type'    => 'date',
                    'label'   => __( 'Shipping date', 'hubgo' ),
                    // The store's today, as the metabox offers it.
                    'default' => current_time( 'Y-m-d' ),
                ),
            ),
            'submit' => array(
                'id'      => 'save',
                'label'   => __( 'Save tracking', 'hubgo' ),
                'icon'    => 'plus',
                'variant' => 'primary',
                'request' => array(
                    'namespace' => 'hubgo/v1',
                    'route'     => 'tracking',
                    'method'    => 'POST',
                    // The form's values are merged into this body, by field ID.
                    'body'      => array( 'order_id' => $order_id ),
                ),
            ),
        );
    }


    /**
     * Carriers offered by the form: the custom one first, then every provider
     * that knows how to build a tracking URL.
     *
     * The dashboard's select takes a flat list, so the registry's country
     * groups are flattened in their declared order and a name that appears in
     * two of them is kept once — the name is what the API stores.
     *
     * @since 3.3.0
     * @return array<int,array<string,string>> List of `value`/`label` pairs.
     */
    protected function provider_options() {
        $options = array(
            array( 'value' => '', 'label' => __( 'Custom carrier', 'hubgo' ) ),
        );

        $seen = array();

        foreach ( Providers_Registry::get_providers() as $providers ) {
            foreach ( (array) $providers as $provider => $format ) {
                $provider = (string) $provider;

                if ( empty( $format ) || isset( $seen[ $provider ] ) ) {
                    continue;
                }

                $seen[ $provider ] = true;

                $options[] = array( 'value' => $provider, 'label' => $provider );
            }
        }

        return $options;
    }


    /**
     * Drop the cached update answer before the dashboard asks WordPress again.
     *
     * HubGo updates from its own server through the MDS SDK, which holds the
     * answer for 12h: without this the dashboard's "Check for updates" would
     * report whatever the last check found.
     *
     * @since 3.3.0
     * @param string $plugin_file Basename of the plugin being checked.
     * @return void
     */
    public function forget_cached_update_check( $plugin_file ) {
        if ( HUBGO_BASENAME === $plugin_file ) {
            Update_Checker::forget_cached_check();
        }
    }


    /**
     * Keep HubGo's own stylesheets out of the dashboard's lowest cascade layer.
     *
     * The dashboard moves every `<link rel=stylesheet>` of an admin page into
     * the `wordpress-base` layer, below the one its own per-tag typography
     * lives in, so that plugin CSS cannot outweigh the panel. HubGo's admin
     * bundle is scoped to `.hubgo-app` and ships no preflight, so it can never
     * reach the panel's markup — layering it only means the dashboard's `h1`,
     * `p` and `small` sizes win inside HubGo's own screens.
     *
     * @since 3.3.0
     * @param array $patterns Fragments of a stylesheet URL to leave alone.
     * @return array
     */
    public function exclude_own_styles( $patterns ) {
        $patterns = is_array( $patterns ) ? $patterns : array();

        // The path, not the whole URL: the page may be served over a scheme or
        // a host the enqueued URL does not carry.
        $path = (string) wp_parse_url( HUBGO_URL, PHP_URL_PATH );

        if ( '' !== $path ) {
            $patterns[] = trailingslashit( $path );
        }

        return $patterns;
    }
}

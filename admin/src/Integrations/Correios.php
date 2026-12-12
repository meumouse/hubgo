<?php

namespace MeuMouse\Hubgo\Integrations;

use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Order_Status;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event_Processor;
use MeuMouse\Hubgo\Core\Tracking_Manager;

use Throwable;
use WC_Order;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Correios integration: delivery confirmation through SRO Rastro.
 *
 * Works with or without a Correios plugin. When one of the best-known ones is
 * active it is used as far as its public surface allows, never patched:
 *
 * - **Correios for WooCommerce** (Claudio Sanches): codes in
 *   `_correios_tracking_code` (comma list) and the CWS credentials.
 * - **Virtuaria Correios**: the code in `_virt_correios_trakking_code`, the
 *   `virtuaria_correios_trakking_updated` action and the credentials, unless
 *   it runs in its credential-less "easy mode".
 * - **Correios Automático** (Infixs): codes in its own tables, read through
 *   its tracking service; the `…_after_add_tracking_code` and
 *   `…_after_add_tracking_event` actions; the credentials, and its own
 *   "Delivered" status, which HubGo then uses instead of its own.
 *
 * Codes are imported into HubGo silently ({@see Tracking_Manager::import_items()}):
 * the Correios plugins already e-mail the customer about them. Deliveries
 * confirmed here can also fetch the electronic receipt ({@see Correios_Receipt}).
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Integrations
 * @author MeuMouse.com
 */
class Correios extends Integrations_Base {

    /**
     * Card slug.
     *
     * @since 3.4.0
     * @var string
     */
    const CARD_SLUG = 'correios';

    /**
     * Toggle of the integration.
     *
     * @since 3.4.0
     * @var string
     */
    const SETTING_KEY = 'enable_correios_integration';

    /**
     * Provider name HubGo items carry.
     *
     * @since 3.4.0
     * @var string
     */
    const PROVIDER_NAME = 'Correios';

    /**
     * Source identifier of imported items.
     *
     * @since 3.4.0
     * @var string
     */
    const SOURCE_ID = 'correios';

    /**
     * Orders being imported right now, keyed by order ID.
     *
     * @since 3.4.0
     * @var array<int,bool>
     */
    private static $importing = array();


    /**
     * Constructor.
     *
     * @since 3.4.0
     */
    public function __construct() {
        $this->register_integration_card( 35 );

        add_filter( 'Hubgo/Shipments/Providers', array( $this, 'register_shipment_provider' ) );

        // Its scheduled lookups must find a handler even after the toggle
        // is switched off; it decides on its own whether to queue new ones.
        Correios_Receipt::boot();

        if ( ! self::is_enabled() ) {
            return;
        }

        add_filter( 'Hubgo/Admin/Order_Tracking/Delivery_Links', array( $this, 'add_receipt_link' ), 10, 2 );

        if ( self::syncs_tracking() ) {
            add_action( 'woocommerce_update_order', array( $this, 'import_order_codes' ), 20 );
            add_action( 'virtuaria_correios_trakking_updated', array( $this, 'import_order_codes' ), 10, 1 );
            add_action( 'infixs_correios_automatico_after_add_tracking_code', array( $this, 'import_infixs_code' ), 10, 2 );
        }

        if ( self::confirms_delivery() ) {
            add_action( 'infixs_correios_automatico_after_add_tracking_event', array( $this, 'handle_infixs_event' ), 10, 4 );
            add_filter( 'Hubgo/Delivery/Target_Status', array( $this, 'use_infixs_delivered_status' ), 10, 3 );
        }
    }


    /**
     * Register the card on the Integrations screen.
     *
     * @since 3.4.0
     * @param array $integrations Current catalog.
     * @return array
     */
    public function add_integration_item( $integrations ) {
        $integrations[ self::CARD_SLUG ] = array(
            'title'       => __( 'Correios', 'hubgo' ),
            'description' => __( 'Confirm deliveries with the Correios tracking API, using the credentials of your Correios plugin or your own.', 'hubgo' ),
            'icon'        => $this->get_icon(),
            'category'    => 'shipping',
            'setting_key' => self::SETTING_KEY,
            'is_plugin'   => false,
            'doc_url'     => 'https://www.correios.com.br/atendimento/developers',
            'settings'    => array(
                self::field_toggle(
                    'correios_mark_as_delivered',
                    __( 'Confirm the delivery', 'hubgo' ),
                    __( 'Every hour, asks the Correios about the open orders and moves the delivered ones to the delivered status chosen in the HubGo settings.', 'hubgo' )
                ),
                self::field_toggle(
                    'correios_fetch_receipt',
                    __( 'Fetch the delivery receipt', 'hubgo' ),
                    __( 'For parcels posted with "Aviso de Recebimento", saves who received the delivery and links the receipt PDF on the order screen.', 'hubgo' )
                ),
                self::field_toggle(
                    'correios_sync_tracking',
                    __( 'Import tracking', 'hubgo' ),
                    __( 'Copies the codes your Correios plugin saves into the HubGo tracking list, without sending the customer a second e-mail.', 'hubgo' )
                ),
                self::field_text(
                    'correios_api_username',
                    __( 'Correios API user', 'hubgo' ),
                    __( 'Only needed when no Correios plugin holds the credentials. The user of "Meu Correios" with access to the API.', 'hubgo' )
                ),
                self::field_password(
                    'correios_api_access_code',
                    __( 'Access code', 'hubgo' ),
                    __( 'Generated in CWS (cws.correios.com.br) for the user above.', 'hubgo' )
                ),
                self::field_text(
                    'correios_api_posting_card',
                    __( 'Posting card', 'hubgo' ),
                    __( 'Number of the contract posting card ("cartão de postagem").', 'hubgo' )
                ),
                self::field_select(
                    'correios_api_environment',
                    __( 'Environment', 'hubgo' ),
                    __( 'Use staging only with credentials issued for the Correios test environment.', 'hubgo' ),
                    array(
                        array( 'value' => 'production', 'label' => __( 'Production', 'hubgo' ) ),
                        array( 'value' => 'staging', 'label' => __( 'Staging', 'hubgo' ) ),
                    )
                ),
            ),
            'modal'       => array(
                'title'       => __( 'Correios', 'hubgo' ),
                'description' => __( 'How HubGo learns that a Correios parcel was delivered.', 'hubgo' ),
                'size'        => 'medium',
                'blocks'      => array(
                    self::modal_notice_block( self::describe_setup(), ( new Correios_Api() )->has_credentials() ? 'info' : 'warning' ),
                    self::modal_webhook_block( new Correios_Shipments(), array(
                        'title'       => __( 'Delivery confirmation', 'hubgo' ),
                        'description' => __( 'The Correios do not offer a public webhook, so HubGo asks the tracking API every hour, up to fifty parcels per request.', 'hubgo' ),
                    ) ),
                ),
            ),
        );

        return $integrations;
    }


    /**
     * Card icon: the Correios logo, or a generic parcel until the file exists.
     *
     * @since 3.4.0
     * @return string Inline SVG or an icon name the SPA resolves.
     */
    private function get_icon() {
        $svg = self::get_brand_svg( 'correios-logo.svg', __( 'Correios', 'hubgo' ) );

        return '' !== $svg ? $svg : 'package';
    }


    /**
     * One sentence on the plugins found and the credentials in use.
     *
     * @since 3.4.0
     * @return string
     */
    private static function describe_setup() {
        $plugins = array();

        if ( self::claudio_active() ) {
            $plugins[] = 'Correios for WooCommerce';
        }

        if ( self::virtuaria_active() ) {
            $plugins[] = 'Virtuaria Correios';
        }

        if ( self::infixs_active() ) {
            $plugins[] = 'Correios Automático';
        }

        $found = empty( $plugins )
            ? __( 'No Correios plugin was found; HubGo tracks the codes saved on its own tracking list.', 'hubgo' )
            : sprintf(
                /* translators: %s: list of Correios plugins. */
                __( 'Codes are read from %s and from the HubGo tracking list.', 'hubgo' ),
                implode( ', ', $plugins )
            );

        $api = new Correios_Api();

        if ( ! $api->has_credentials() ) {
            return $found . ' ' . __( 'No Correios API credentials were found yet: fill them in below.', 'hubgo' );
        }

        $source = $api->describe();

        return $found . ' ' . sprintf(
            /* translators: 1: where the credentials come from, 2: environment. */
            __( 'API credentials in use: %1$s (%2$s).', 'hubgo' ),
            $source['label'],
            'staging' === $source['environment'] ? __( 'staging', 'hubgo' ) : __( 'production', 'hubgo' )
        );
    }


    /**
     * Link the receipt PDF on the order screen.
     *
     * @since 3.4.0
     * @param array $links Links (`url`, `label`).
     * @param WC_Order $order Order.
     * @return array
     */
    public function add_receipt_link( $links, $order ) {
        if ( ! $order instanceof WC_Order ) {
            return $links;
        }

        $receipt = Correios_Receipt::get_stored( $order );
        $delivery = Delivery_Service::get_delivery( $order );

        if ( empty( $receipt ) && ! ( Correios_Receipt::is_enabled() && Correios_Shipments::SLUG === $delivery['source'] ) ) {
            return $links;
        }

        $links = is_array( $links ) ? $links : array();
        $links[] = array(
            'url'   => add_query_arg( '_wpnonce', wp_create_nonce('wp_rest'), rest_url( 'hubgo/v1/correios/receipt/' . $order->get_id() ) ),
            'label' => __( 'Correios delivery receipt (PDF)', 'hubgo' ),
        );

        return $links;
    }


    /**
     * Add the Correios shipment provider.
     *
     * @since 3.4.0
     * @param array $providers Providers.
     * @return array
     */
    public function register_shipment_provider( $providers ) {
        $providers = is_array( $providers ) ? $providers : array();
        $providers[] = new Correios_Shipments();

        return $providers;
    }


    /**
     * Import the codes the Correios plugins keep on an order.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @return void
     */
    public function import_order_codes( $order_id ) {
        $order_id = absint( $order_id );

        if ( ! $order_id || isset( self::$importing[ $order_id ] ) ) {
            return;
        }

        $order = wc_get_order( $order_id );

        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $codes = self::get_meta_codes( $order );

        if ( ! empty( $codes ) ) {
            self::import_codes( $order_id, $codes );
        }
    }


    /**
     * Import a code Correios Automático just added.
     *
     * @since 3.4.0
     * @param string $code Object code.
     * @param int $order_id Order ID.
     * @return void
     */
    public function import_infixs_code( $code, $order_id ) {
        if ( is_string( $code ) && '' !== trim( $code ) ) {
            self::import_codes( absint( $order_id ), array( $code ) );
        }
    }


    /**
     * Save codes as HubGo items without notifying anyone.
     *
     * @since 3.4.0
     * @param int $order_id Order ID.
     * @param array<int,string> $codes Object codes.
     * @return int Items added.
     */
    private static function import_codes( $order_id, $codes ) {
        if ( ! $order_id || isset( self::$importing[ $order_id ] ) ) {
            return 0;
        }

        $items = array();

        foreach ( $codes as $code ) {
            $code = Shipment_Event::normalize_code( $code );

            if ( '' !== $code ) {
                $items[] = array(
                    'tracking_number'    => $code,
                    'provider'           => self::PROVIDER_NAME,
                    'ship_date'          => current_time('Y-m-d'),
                    'source_tracking_id' => self::SOURCE_ID . '_' . $code,
                );
            }
        }

        self::$importing[ $order_id ] = true;

        $added = ( new Tracking_Manager() )->import_items( $order_id, $items, self::SOURCE_ID );

        unset( self::$importing[ $order_id ] );

        return $added;
    }


    /**
     * Forward the newest event Correios Automático stored for a code.
     *
     * The plugin stores the events of a sync oldest first and fires once per
     * event; only the newest one of the batch is forwarded, so a first sync of
     * a long history queues one job instead of twenty.
     *
     * @since 3.4.0
     * @param mixed $created_event Event model stored.
     * @param array $event Event as the Correios answered it.
     * @param mixed $tracking Tracking code model (`code`, `order_id`).
     * @param array $object Object with every event, newest first.
     * @return void
     */
    public function handle_infixs_event( $created_event, $event, $tracking, $object = array() ) {
        if ( ! is_array( $event ) || ! is_object( $tracking ) ) {
            return;
        }

        $newest = is_array( $object ) && ! empty( $object['eventos'] ) && is_array( $object['eventos'] ) ? reset( $object['eventos'] ) : null;

        if ( is_array( $newest ) && ( $newest['dtHrCriado'] ?? '' ) !== ( $event['dtHrCriado'] ?? '' ) ) {
            return;
        }

        $shipment = Correios_Shipments::build_event( (string) ( $tracking->code ?? '' ), $event );

        if ( $shipment ) {
            Shipment_Event_Processor::queue( array( $shipment->with_order_id( (int) ( $tracking->order_id ?? 0 ) ) ), 'listener' );
        }
    }


    /**
     * Use Correios Automático's "Delivered" status when the store turned it on.
     *
     * A store that enabled it already shows that status to its team and its
     * customers (and may e-mail it); moving orders to HubGo's own one instead
     * would leave two "delivered" statuses side by side.
     *
     * @since 3.4.0
     * @param string $status Target status.
     * @param WC_Order $order Order.
     * @param Shipment_Event $event Carrier event.
     * @return string
     */
    public function use_infixs_delivered_status( $status, $order, $event ) {
        if ( Order_Status::DELIVERED_SLUG !== $status || ! self::infixs_delivered_status_active() ) {
            return $status;
        }

        return 'delivered';
    }


    /**
     * Codes the Correios plugins keep in order meta.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @return array<int,string>
     */
    private static function get_meta_codes( WC_Order $order ) {
        $codes = array();

        if ( self::claudio_active() ) {
            $codes = array_merge( $codes, explode( ',', (string) $order->get_meta( '_correios_tracking_code' ) ) );
        }

        if ( self::virtuaria_active() ) {
            $codes[] = (string) $order->get_meta( '_virt_correios_trakking_code' );
        }

        return array_values( array_filter( array_map( 'trim', $codes ) ) );
    }


    /**
     * Every code a Correios plugin holds for an order.
     *
     * @since 3.4.0
     * @param WC_Order $order Order.
     * @return array<int,string>
     */
    public static function get_plugin_codes( WC_Order $order ) {
        $codes = self::get_meta_codes( $order );

        if ( self::infixs_active() ) {
            try {
                $trackings = \Infixs\CorreiosAutomatico\Container::trackingService()->getTrackings( $order->get_id() );

                foreach ( $trackings ? $trackings : array() as $tracking ) {
                    if ( is_object( $tracking ) && ! empty( $tracking->code ) ) {
                        $codes[] = (string) $tracking->code;
                    }
                }
            } catch ( Throwable $e ) {
                // A change inside the plugin must not take the poll down.
                unset( $e );
            }
        }

        return array_values( array_unique( $codes ) );
    }


    /**
     * Whether the integration is switched on.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function is_enabled() {
        return 'yes' === Settings::get_setting( self::SETTING_KEY, 'no' );
    }


    /**
     * Whether plugin codes are imported into HubGo.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function syncs_tracking() {
        return 'yes' === Settings::get_setting( 'correios_sync_tracking', 'yes' );
    }


    /**
     * Whether Correios deliveries confirm the order's delivery.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function confirms_delivery() {
        return 'yes' === Settings::get_setting( 'correios_mark_as_delivered', 'no' );
    }


    /**
     * Whether "Correios for WooCommerce" (Claudio Sanches) is active.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function claudio_active() {
        return class_exists('WC_Correios');
    }


    /**
     * Whether "Virtuaria Correios" is active.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function virtuaria_active() {
        return class_exists('Virtuaria_Correios');
    }


    /**
     * Whether "Correios Automático" (Infixs) is active.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function infixs_active() {
        return defined('INFIXS_CORREIOS_AUTOMATICO_PLUGIN_VERSION') && class_exists('Infixs\CorreiosAutomatico\Container');
    }


    /**
     * Whether Correios Automático registered its "Delivered" status.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function infixs_delivered_status_active() {
        return self::infixs_active() && function_exists('wc_get_order_statuses') && array_key_exists( 'wc-delivered', wc_get_order_statuses() );
    }
}

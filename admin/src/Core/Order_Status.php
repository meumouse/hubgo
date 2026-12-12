<?php

namespace MeuMouse\Hubgo\Core;

use MeuMouse\Hubgo\Admin\Settings;
use Automattic\WooCommerce\Caches\OrderCountCache;

defined('ABSPATH') || exit;

/**
 * Class Order_Status
 *
 * Registers the custom WooCommerce order statuses "shipped-order" and
 * "delivered-order".
 *
 * Both are always registered, whatever the settings say: an order already
 * sitting in one of them must keep showing up in the orders list after the
 * feature behind it is switched off. The toggles only decide whether the bulk
 * actions are offered.
 *
 * @since 2.1.0
 * @version 3.4.0
 * @package MeuMouse\Hubgo\Core
 * @author MeuMouse.com
 */
class Order_Status {

    /**
     * Status slug.
     *
     * @since 2.1.0
     * @var string
     */
    const STATUS = 'wc-shipped-order';

    /**
     * Legacy status slug stored before the HPOS registration fix.
     *
     * @since 2.2.0
     * @var string
     */
    const LEGACY_STATUS = 'shipped-order';

    /**
     * Option key used to avoid running the legacy migration more than once.
     *
     * @since 2.2.0
     * @var string
     */
    const MIGRATION_OPTION = 'hubgo_shipped_order_status_migrated';

    /**
     * Delivered status slug.
     *
     * Kept under WordPress' 20 character limit for a post status, `wc-` included.
     *
     * @since 3.4.0
     * @var string
     */
    const DELIVERED_STATUS = 'wc-delivered-order';

    /**
     * Delivered status as `WC_Order::get_status()` answers it, without `wc-`.
     *
     * @since 3.4.0
     * @var string
     */
    const DELIVERED_SLUG = 'delivered-order';

    /**
     * Bulk action that moves orders to the delivered status.
     *
     * @since 3.4.0
     * @var string
     */
    const DELIVERED_BULK_ACTION = 'mark_delivered-order';

    /**
     * Constructor.
     *
     * @since 2.1.0
     * @version 3.4.0
     */
    public function __construct() {
        if ( did_action( 'init' ) ) {
            $this->register_status();
        } else {
            add_action( 'init', array( $this, 'register_status' ) );
        }

        add_filter( 'woocommerce_register_shop_order_post_statuses', array( $this, 'register_hpos_status' ) );
        add_filter( 'wc_order_statuses', array( $this, 'add_status_to_list' ) );

        if ( self::delivered_status_enabled() ) {
            add_filter( 'woocommerce_shop_order_list_table_default_statuses', array( $this, 'add_delivered_to_default_list_table' ) );
            add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_delivered_bulk_action' ) );
            add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_delivered_bulk_action' ) );
            add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_delivered_bulk_action' ), 10, 3 );
            add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_delivered_bulk_action' ), 10, 3 );
            add_action( 'admin_notices', array( $this, 'render_delivered_bulk_action_notice' ) );
        }

        if ( 'yes' !== Settings::get_setting( 'enable_order_shipped_status', Settings::get_default_value( 'enable_order_shipped_status', 'yes' ) ) ) {
            return;
        }

        add_filter( 'woocommerce_shop_order_list_table_default_statuses', array( $this, 'add_status_to_default_list_table' ) );
        add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_action' ) );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_bulk_action' ) );
        add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk_action' ), 10, 3 );
        add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_action' ), 10, 3 );
        add_action( 'admin_init', array( $this, 'maybe_migrate_legacy_statuses' ) );
        add_action( 'admin_notices', array( $this, 'render_bulk_action_notice' ) );
    }


    /**
     * Register custom status.
     *
     * @since 2.1.0
     * @version 3.4.0
     * @return void
     */
    public function register_status() {
        register_post_status( self::STATUS, array(
            'label'                     => __( 'Order shipped', 'hubgo' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_status_list' => true,
            'show_in_admin_all_list'    => true,
            'label_count'               => _n_noop(
                'Order shipped (%s)',
                'Orders shipped (%s)',
                'hubgo'
            ),
        ) );

        register_post_status( self::DELIVERED_STATUS, self::get_delivered_status_args() );
    }


    /**
     * Registration arguments of the delivered status.
     *
     * @since 3.4.0
     * @return array
     */
    private static function get_delivered_status_args() {
        return array(
            'label'                     => __( 'Order delivered', 'hubgo' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_status_list' => true,
            'show_in_admin_all_list'    => true,
            'label_count'               => _n_noop(
                'Order delivered (%s)',
                'Orders delivered (%s)',
                'hubgo'
            ),
        );
    }


    /**
     * Whether HubGo's own delivered status is the one deliveries move orders to.
     *
     * The bulk action and the default list entry follow the same choice: offering
     * a status the store decided not to use would only invite a second, competing
     * way of marking an order as delivered.
     *
     * @since 3.4.0
     * @return bool
     */
    public static function delivered_status_enabled() {
        return self::DELIVERED_SLUG === Settings::get_setting( 'delivered_order_status', Settings::get_default_value( 'delivered_order_status', self::DELIVERED_SLUG ) );
    }


    /**
     * Register status in WooCommerce order-status map (HPOS compatible).
     *
     * @since 2.1.2
     * @version 3.4.0
     * @param array $statuses Registered WooCommerce order statuses.
     * @return array
     */
    public function register_hpos_status( $statuses ) {
        $statuses[ self::DELIVERED_STATUS ] = self::get_delivered_status_args();

        $statuses[ self::STATUS ] = array(
            'label'                     => __( 'Order shipped', 'hubgo' ),
            'public'                    => true,
            'exclude_from_search'       => false,
            'show_in_admin_status_list' => true,
            'show_in_admin_all_list'    => true,
            'label_count'               => _n_noop(
                'Order shipped (%s)',
                'Orders shipped (%s)',
                'hubgo'
            ),
        );

        return $statuses;
    }


    /**
     * Add status to WooCommerce dropdown.
     *
     * @since 2.1.0
     * @version 3.4.0
     * @param array $statuses Order statuses.
     * @return array
     */
    public function add_status_to_list( $statuses ) {
        $new_statuses = array();
        $inserted     = false;

        foreach ( $statuses as $key => $label ) {
            $new_statuses[ $key ] = $label;

            if ( 'wc-processing' === $key ) {
                $new_statuses[ self::STATUS ] = __( 'Order shipped', 'hubgo' );
                $new_statuses[ self::DELIVERED_STATUS ] = __( 'Order delivered', 'hubgo' );
                $inserted = true;
            }
        }

        if ( ! $inserted ) {
            $new_statuses[ self::STATUS ] = __( 'Order shipped', 'hubgo' );
            $new_statuses[ self::DELIVERED_STATUS ] = __( 'Order delivered', 'hubgo' );
        }

        return $new_statuses;
    }


    /**
     * Ensure the delivered status is included in the default HPOS admin list.
     *
     * @since 3.4.0
     * @param array $statuses Default statuses for the orders list.
     * @return array
     */
    public function add_delivered_to_default_list_table( $statuses ) {
        if ( ! in_array( self::DELIVERED_STATUS, $statuses, true ) ) {
            $statuses[] = self::DELIVERED_STATUS;
        }

        return $statuses;
    }


    /**
     * Ensure the shipped status is included in the default HPOS admin list.
     *
     * @since 2.2.0
     *
     * @param array $statuses Default statuses for the orders list.
     * @return array
     */
    public function add_status_to_default_list_table( $statuses ) {
        if ( ! in_array( self::STATUS, $statuses, true ) ) {
            $statuses[] = self::STATUS;
        }

        return $statuses;
    }


    /**
     * Migrate legacy shipped statuses saved without the wc- prefix.
     *
     * @since 2.2.0
     * @return void
     */
    public function maybe_migrate_legacy_statuses() {
        if ( get_option( self::MIGRATION_OPTION ) ) {
            return;
        }

        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->posts}
                SET post_status = %s
                WHERE post_type = %s
                AND post_status = %s",
                self::STATUS,
                'shop_order',
                self::LEGACY_STATUS
            )
        );

        $this->maybe_update_orders_table_status( $wpdb->prefix . 'wc_orders' );
        $this->maybe_update_stats_table_status( $wpdb->prefix . 'wc_order_stats' );

        update_option( self::MIGRATION_OPTION, time(), false );

        if ( class_exists( OrderCountCache::class ) ) {
            $order_count_cache = new OrderCountCache();
            $order_count_cache->flush('shop_order');
        }
    }


    /**
     * Update legacy shipped statuses inside the HPOS orders table when available.
     *
     * @since 2.2.0
     * @param string $table_name Full table name.
     * @return void
     */
    private function maybe_update_orders_table_status( $table_name ) {
        global $wpdb;

        if ( ! $this->table_exists( $table_name ) ) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table_name}
                SET status = %s
                WHERE type = %s
                AND status = %s",
                self::STATUS,
                'shop_order',
                self::LEGACY_STATUS
            )
        );
    }


    /**
     * Update legacy shipped statuses inside the WooCommerce order stats table.
     *
     * @since 2.2.0
     * @param string $table_name Full table name.
     * @return void
     */
    private function maybe_update_stats_table_status( $table_name ) {
        global $wpdb;

        if ( ! $this->table_exists( $table_name ) ) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table_name}
                SET status = %s
                WHERE status = %s",
                self::STATUS,
                self::LEGACY_STATUS
            )
        );
    }


    /**
     * Check whether a database table exists.
     *
     * @since 2.2.0
     * @param string $table_name Full table name.
     * @return bool
     */
    private function table_exists( $table_name ) {
        global $wpdb;

        $found_table = $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name )
        );

        return $table_name === $found_table;
    }


    /**
     * Add custom bulk action for orders list.
     *
     * @since 2.1.1
     * @param array $actions Bulk actions.
     * @return array
     */
    public function add_bulk_action( $actions ) {
        $new_actions = array();

        foreach ( $actions as $action_key => $action_label ) {
            $new_actions[ $action_key ] = $action_label;

            if ( 'mark_processing' === $action_key ) {
                $new_actions['mark_shipped-order'] = __( 'Change status to Order shipped', 'hubgo' );
            }
        }

        if ( ! isset( $new_actions['mark_shipped-order'] ) ) {
            $new_actions['mark_shipped-order'] = __( 'Change status to Order shipped', 'hubgo' );
        }

        return $new_actions;
    }


    /**
     * Handle custom bulk action.
     *
     * @since 2.1.1
     * @param string $redirect_to Redirect URL.
     * @param string $action Action slug.
     * @param array  $order_ids Selected order IDs.
     * @return string
     */
    public function handle_bulk_action( $redirect_to, $action, $order_ids ) {
        if ( 'mark_shipped-order' !== $action ) {
            return $redirect_to;
        }

        $updated = 0;

        foreach ( $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );

            if ( ! $order ) {
                continue;
            }

            $order->update_status( 'shipped-order', __( 'Status changed in bulk to Order shipped.', 'hubgo' ), true );
            $updated++;
        }

        return add_query_arg( 'hubgo_mark_shipped_order', $updated, $redirect_to );
    }


    /**
     * Render admin notice for bulk action.
     *
     * @since 2.1.1
     * @return void
     */
    public function render_bulk_action_notice() {
        if ( ! isset( $_REQUEST['hubgo_mark_shipped_order'] ) ) {
            return;
        }

        $count = absint( wp_unslash( $_REQUEST['hubgo_mark_shipped_order'] ) );

        if ( $count < 1 ) {
            return;
        }
        ?>
        <div class="updated notice is-dismissible">
            <p>
                <?php
                echo esc_html( sprintf(
                    /* translators: %s: number of orders updated. */
                    _n( '%s order changed to "Order shipped".', '%s orders changed to "Order shipped".', $count, 'hubgo' ),
                    number_format_i18n( $count )
                ) );
                ?>
            </p>
        </div>
        <?php
    }


    /**
     * Add the delivered bulk action to the orders list.
     *
     * @since 3.4.0
     * @param array $actions Bulk actions.
     * @return array
     */
    public function add_delivered_bulk_action( $actions ) {
        $new_actions = array();

        foreach ( $actions as $action_key => $action_label ) {
            $new_actions[ $action_key ] = $action_label;

            if ( 'mark_shipped-order' === $action_key || ( 'mark_processing' === $action_key && ! isset( $actions['mark_shipped-order'] ) ) ) {
                $new_actions[ self::DELIVERED_BULK_ACTION ] = __( 'Change status to Order delivered', 'hubgo' );
            }
        }

        if ( ! isset( $new_actions[ self::DELIVERED_BULK_ACTION ] ) ) {
            $new_actions[ self::DELIVERED_BULK_ACTION ] = __( 'Change status to Order delivered', 'hubgo' );
        }

        return $new_actions;
    }


    /**
     * Handle the delivered bulk action.
     *
     * Goes through the plain status change: {@see Delivery_Service} listens to it
     * and records the delivery as a manual one, so the order carries the same
     * stamp, and fires the same hook, as one delivered by a carrier.
     *
     * @since 3.4.0
     * @param string $redirect_to Redirect URL.
     * @param string $action Action slug.
     * @param array $order_ids Selected order IDs.
     * @return string
     */
    public function handle_delivered_bulk_action( $redirect_to, $action, $order_ids ) {
        if ( self::DELIVERED_BULK_ACTION !== $action ) {
            return $redirect_to;
        }

        $updated = 0;

        foreach ( (array) $order_ids as $order_id ) {
            $order = wc_get_order( $order_id );

            if ( ! $order ) {
                continue;
            }

            $order->update_status( self::DELIVERED_SLUG, __( 'Status changed in bulk to Order delivered.', 'hubgo' ), true );
            $updated++;
        }

        return add_query_arg( 'hubgo_mark_delivered_order', $updated, $redirect_to );
    }


    /**
     * Render the admin notice of the delivered bulk action.
     *
     * @since 3.4.0
     * @return void
     */
    public function render_delivered_bulk_action_notice() {
        if ( ! isset( $_REQUEST['hubgo_mark_delivered_order'] ) ) {
            return;
        }

        $count = absint( wp_unslash( $_REQUEST['hubgo_mark_delivered_order'] ) );

        if ( $count < 1 ) {
            return;
        }
        ?>
        <div class="updated notice is-dismissible">
            <p>
                <?php
                echo esc_html( sprintf(
                    /* translators: %s: number of orders updated. */
                    _n( '%s order changed to "Order delivered".', '%s orders changed to "Order delivered".', $count, 'hubgo' ),
                    number_format_i18n( $count )
                ) );
                ?>
            </p>
        </div>
        <?php
    }
}

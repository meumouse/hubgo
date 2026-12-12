<?php

namespace MeuMouse\Hubgo\Core\Shipments;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * The providers HubGo reads shipment progress from.
 *
 * Integrations add theirs through `Hubgo/Shipments/Providers`; nothing in Core
 * registers one, for the same reason nothing in Core registers an address
 * provider: a store that switched every carrier off must never receive, poll or
 * expose anything.
 *
 * @since 3.4.0
 * @package MeuMouse\Hubgo\Core\Shipments
 * @author MeuMouse.com
 */
class Shipment_Provider_Registry {

    /**
     * Providers built this request, keyed by slug.
     *
     * @since 3.4.0
     * @var array<string,Abstract_Shipment_Provider>|null
     */
    private static $providers = null;


    /**
     * Every registered provider.
     *
     * @since 3.4.0
     * @return array<string,Abstract_Shipment_Provider>
     */
    public static function get_providers() {
        if ( null !== self::$providers ) {
            return self::$providers;
        }

        /**
         * Filters the shipment providers.
         *
         * Each entry is an Abstract_Shipment_Provider instance or the name of a
         * class extending it.
         *
         * @since 3.4.0
         * @param array $providers Providers.
         */
        $registered = apply_filters( 'Hubgo/Shipments/Providers', array() );
        $providers = array();

        foreach ( (array) $registered as $provider ) {
            if ( is_string( $provider ) && class_exists( $provider ) ) {
                $provider = new $provider();
            }

            if ( $provider instanceof Abstract_Shipment_Provider ) {
                $providers[ $provider->get_slug() ] = $provider;
            }
        }

        // Only cache once `init` has run: the integrations register on it, and a
        // lookup that happens earlier must not freeze an empty list.
        if ( did_action('init') ) {
            self::$providers = $providers;
        }

        return $providers;
    }


    /**
     * One provider by slug.
     *
     * @since 3.4.0
     * @param string $slug Provider slug.
     * @return Abstract_Shipment_Provider|null
     */
    public static function get( $slug ) {
        $providers = self::get_providers();
        $slug = sanitize_key( (string) $slug );

        return isset( $providers[ $slug ] ) ? $providers[ $slug ] : null;
    }


    /**
     * Active providers that implement a channel.
     *
     * @since 3.4.0
     * @param string $feature Channel name.
     * @return array<string,Abstract_Shipment_Provider>
     */
    public static function get_active( $feature = '' ) {
        return array_filter( self::get_providers(), function( $provider ) use ( $feature ) {
            return $provider->is_active() && ( '' === $feature || $provider->supports( $feature ) );
        } );
    }


    /**
     * Forget the cached list (tests, settings changes within one request).
     *
     * @since 3.4.0
     * @return void
     */
    public static function reset() {
        self::$providers = null;
    }
}

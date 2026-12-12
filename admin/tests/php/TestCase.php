<?php

namespace MeuMouse\Hubgo\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase as PHPUnit_TestCase;
use WC_Abstract_Order;

/**
 * Base test case: Brain Monkey plus an in-memory WordPress.
 *
 * Every test starts from the same world:
 *
 * - the store runs on `America/Sao_Paulo` (UTC-3), a timezone behind UTC, which
 *   is where the "day before" date bugs of 3.3.0 showed up;
 * - "now" is Thursday 2026-12-10 10:00 in that timezone ({@see self::NOW});
 * - options, transients and orders live in arrays on the test case, so a test
 *   seeds them directly and asserts on what the code wrote.
 *
 * `apply_filters()` returns its first argument and `do_action()` is recorded,
 * as Brain Monkey does out of the box; use `Filters\expectApplied()` and
 * `Actions\expectDone()` to change or assert on them.
 *
 * @since 3.4.0
 */
abstract class TestCase extends PHPUnit_TestCase {

    /**
     * Store timezone used by every test.
     *
     * @var string
     */
    const TIMEZONE = 'America/Sao_Paulo';

    /**
     * Current local time of every test (a Thursday).
     *
     * @var string
     */
    const NOW = '2026-12-10 10:00:00';

    /**
     * Options table.
     *
     * @var array<string,mixed>
     */
    protected $options = array();

    /**
     * Transients.
     *
     * @var array<string,mixed>
     */
    protected $transients = array();

    /**
     * Orders by ID.
     *
     * @var array<int,WC_Abstract_Order>
     */
    protected $orders = array();


    /**
     * {@inheritDoc}
     */
    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();

        $this->options = array();
        $this->transients = array();
        $this->orders = array();

        $this->stub_formatting();
        $this->stub_dates();
        $this->stub_storage();
        $this->stub_woocommerce();
    }


    /**
     * {@inheritDoc}
     */
    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }


    /**
     * Register an order so `wc_get_order()` and `wc_get_orders()` find it.
     *
     * @param WC_Abstract_Order $order Order.
     * @return WC_Abstract_Order
     */
    protected function add_order( WC_Abstract_Order $order ) {
        $this->orders[ $order->get_id() ] = $order;

        return $order;
    }


    /**
     * Save HubGo settings, merged over the defaults as the plugin reads them.
     *
     * @param array $settings Setting key => value.
     * @return void
     */
    protected function set_settings( array $settings ) {
        $current = $this->options['hubgo_settings'] ?? array();

        $this->options['hubgo_settings'] = array_merge( is_array( $current ) ? $current : array(), $settings );
    }


    /**
     * Current time as an immutable date in the store timezone.
     *
     * @return DateTimeImmutable
     */
    protected function now() {
        return new DateTimeImmutable( self::NOW, new DateTimeZone( self::TIMEZONE ) );
    }


    /**
     * Sanitizers and other pure helpers, with WordPress' behaviour.
     *
     * @return void
     */
    private function stub_formatting() {
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();

        Functions\when( 'sanitize_key' )->alias( function ( $key ) {
            return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
        } );

        Functions\when( 'sanitize_text_field' )->alias( function ( $text ) {
            $text = strip_tags( (string) $text );
            $text = preg_replace( '/[\r\n\t ]+/', ' ', $text );

            return trim( $text );
        } );

        Functions\when( 'wp_strip_all_tags' )->alias( function ( $text ) {
            $text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );

            return trim( strip_tags( $text ) );
        } );

        Functions\when( 'absint' )->alias( function ( $value ) {
            return abs( (int) $value );
        } );

        Functions\when( 'wp_parse_args' )->alias( function ( $args, $defaults = array() ) {
            return array_merge( (array) $defaults, (array) $args );
        } );

        Functions\when( 'number_format_i18n' )->alias( function ( $number, $decimals = 0 ) {
            return number_format( (float) $number, $decimals, ',', '.' );
        } );

        Functions\when( 'wp_generate_password' )->alias( function ( $length = 12 ) {
            return substr( str_repeat( bin2hex( random_bytes( 32 ) ), 2 ), 0, $length );
        } );
    }


    /**
     * Date functions bound to the fixed clock and store timezone.
     *
     * @return void
     */
    private function stub_dates() {
        $timezone = new DateTimeZone( self::TIMEZONE );

        Functions\when( 'wp_timezone' )->justReturn( $timezone );

        Functions\when( 'wp_date' )->alias( function ( $format, $timestamp = null, $tz = null ) use ( $timezone ) {
            $timestamp = null === $timestamp ? $this->now()->getTimestamp() : (int) $timestamp;
            $date = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $tz instanceof DateTimeZone ? $tz : $timezone );

            return $date->format( $format );
        } );

        Functions\when( 'current_datetime' )->alias( function () {
            return $this->now();
        } );

        Functions\when( 'current_time' )->alias( function ( $type, $gmt = false ) {
            $now = $gmt ? $this->now()->setTimezone( new DateTimeZone( 'UTC' ) ) : $this->now();

            if ( 'timestamp' === $type || 'U' === $type ) {
                return $now->getTimestamp();
            }

            return $now->format( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
        } );
    }


    /**
     * Options, transients and post meta, kept in memory.
     *
     * @return void
     */
    private function stub_storage() {
        Functions\when( 'get_option' )->alias( function ( $name, $default = false ) {
            return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
        } );

        Functions\when( 'update_option' )->alias( function ( $name, $value ) {
            $this->options[ $name ] = $value;

            return true;
        } );

        Functions\when( 'get_transient' )->alias( function ( $key ) {
            return array_key_exists( $key, $this->transients ) ? $this->transients[ $key ] : false;
        } );

        Functions\when( 'set_transient' )->alias( function ( $key, $value ) {
            $this->transients[ $key ] = $value;

            return true;
        } );

        Functions\when( 'delete_transient' )->alias( function ( $key ) {
            unset( $this->transients[ $key ] );

            return true;
        } );

        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'update_post_meta' )->justReturn( true );
    }


    /**
     * `wc_get_order()` and a `wc_get_orders()` that understands the queries HubGo runs.
     *
     * @return void
     */
    private function stub_woocommerce() {
        Functions\when( 'wc_get_order' )->alias( function ( $order_id ) {
            return $this->orders[ (int) $order_id ] ?? false;
        } );

        Functions\when( 'wc_get_orders' )->alias( function ( $args ) {
            $matches = array();

            foreach ( $this->orders as $order ) {
                $keep = true;

                foreach ( (array) ( $args['meta_query'] ?? array() ) as $clause ) {
                    $values = array_map( function ( $row ) {
                        return $row->value;
                    }, $order->get_meta( $clause['key'], false ) );

                    if ( 'EXISTS' === ( $clause['compare'] ?? '' ) ) {
                        $keep = $keep && ! empty( $values );
                    } elseif ( isset( $clause['value'] ) ) {
                        $keep = $keep && in_array( $clause['value'], $values, true );
                    }
                }

                if ( $keep ) {
                    $matches[] = $order;
                }
            }

            if ( 'DESC' === ( $args['order'] ?? '' ) ) {
                $matches = array_reverse( $matches );
            }

            if ( ! empty( $args['limit'] ) && $args['limit'] > 0 ) {
                $matches = array_slice( $matches, 0, (int) $args['limit'] );
            }

            if ( 'ids' === ( $args['return'] ?? 'objects' ) ) {
                return array_map( function ( $order ) {
                    return $order->get_id();
                }, $matches );
            }

            return $matches;
        } );
    }
}

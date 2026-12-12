<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core\Shipments;

use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Tests\TestCase;

/**
 * @covers \MeuMouse\Hubgo\Core\Shipments\Shipment_Event
 */
class Shipment_EventTest extends TestCase {

    /**
     * @dataProvider provide_codes
     */
    public function test_normalize_code_reduces_every_spelling_to_one_form( $raw, $expected ) {
        $this->assertSame( $expected, Shipment_Event::normalize_code( $raw ) );
    }

    public function provide_codes() {
        return array(
            'already normalized'  => array( 'AB123456789BR', 'AB123456789BR' ),
            'lowercase spaced'    => array( ' ab 123456789 br ', 'AB123456789BR' ),
            'punctuation dropped' => array( 'AB.123.456.789/BR', 'AB123456789BR' ),
            'dashes kept'         => array( 'jad-1234-5678', 'JAD-1234-5678' ),
            'numeric code'        => array( 12345678, '12345678' ),
            'array is not a code' => array( array( 'AB123' ), '' ),
            'null is not a code'  => array( null, '' ),
        );
    }

    public function test_unknown_status_falls_back_to_unknown() {
        $this->assertSame( Shipment_Event::STATUS_DELIVERED, Shipment_Event::sanitize_status( 'Delivered' ) );
        $this->assertSame( Shipment_Event::STATUS_UNKNOWN, Shipment_Event::sanitize_status( 'entregue' ) );
        $this->assertSame( Shipment_Event::STATUS_UNKNOWN, Shipment_Event::sanitize_status( '' ) );
    }

    public function test_every_status_has_a_label() {
        foreach ( Shipment_Event::get_statuses() as $status ) {
            $this->assertNotSame( '', Shipment_Event::get_status_label( $status ), $status );
        }

        $this->assertSame( '', Shipment_Event::get_status_label( 'nope' ) );
    }

    /**
     * @dataProvider provide_dates
     */
    public function test_normalize_date_reads_every_carrier_format_in_the_store_timezone( $raw, $expected ) {
        $this->assertSame( $expected, Shipment_Event::normalize_date( $raw ) );
    }

    public function provide_dates() {
        return array(
            // Melhor Envio sends ISO 8601 in UTC: 13:30Z is 10:30 in São Paulo.
            'ISO 8601 UTC'           => array( '2026-12-09T13:30:00Z', '2026-12-09 10:30:00' ),
            'ISO 8601 with offset'   => array( '2026-12-09T10:30:00-03:00', '2026-12-09 10:30:00' ),
            // Correios/Frenet send local wall-clock time without a zone.
            'local Y-m-d H:i:s'      => array( '2026-12-09 08:15:00', '2026-12-09 08:15:00' ),
            'Brazilian with seconds' => array( '09/12/2026 08:15:42', '2026-12-09 08:15:42' ),
            'Brazilian no seconds'   => array( '09/12/2026 08:15', '2026-12-09 08:15:00' ),
            'Brazilian date only'    => array( '09/12/2026', '2026-12-09 00:00:00' ),
            'unix timestamp'         => array( 1765283700, '2025-12-09 09:35:00' ),
            'empty'                  => array( '', '' ),
            'garbage'                => array( 'ontem à tarde', '' ),
        );
    }

    public function test_constructor_sanitizes_every_field() {
        $event = new Shipment_Event( array(
            'provider'      => 'Melhor Envio!',
            'status'        => 'DELIVERED',
            'tracking_code' => 'ab 123456789 br',
            'external_id'   => ' <b>uuid-1</b> ',
            'order_id'      => '-42',
            'occurred_at'   => '09/12/2026 14:00',
            'description'   => "Objeto entregue\n ao destinatário",
            'receiver'      => array( 'name' => 'Maria', 'document' => '   ', 'extra' => 'dropped' ),
            'raw'           => 'not an array',
        ) );

        $this->assertSame( 'melhorenvio', $event->get_provider() );
        $this->assertTrue( $event->is_delivered() );
        $this->assertSame( 'AB123456789BR', $event->get_tracking_code() );
        $this->assertSame( 'uuid-1', $event->get_external_id() );
        $this->assertSame( 42, $event->get_order_id() );
        $this->assertSame( '2026-12-09 14:00:00', $event->get_occurred_at() );
        $this->assertSame( 'Objeto entregue ao destinatário', $event->get_description() );
        $this->assertSame( array( 'name' => 'Maria' ), $event->get_receiver() );
        $this->assertSame( array(), $event->get_raw() );
    }

    public function test_array_form_round_trips_through_action_scheduler() {
        $event = new Shipment_Event( array(
            'provider'      => 'correios',
            'status'        => 'in_transit',
            'tracking_code' => 'AB123456789BR',
            'occurred_at'   => '2026-12-09 08:00:00',
            'raw'           => array( 'codigo' => 'RO' ),
        ) );

        $copy = Shipment_Event::from_array( $event->to_array() );

        $this->assertSame( $event->to_array(), $copy->to_array() );
        $this->assertSame( $event->get_fingerprint(), $copy->get_fingerprint() );
        $this->assertArrayNotHasKey( 'raw', $event->to_array( false ) );
        $this->assertSame( Shipment_Event::STATUS_UNKNOWN, Shipment_Event::from_array( 'junk' )->get_status() );
    }

    public function test_fingerprint_ignores_the_raw_payload_but_not_the_status() {
        $base = array(
            'provider'      => 'frenet',
            'status'        => 'delivered',
            'tracking_code' => 'AB123456789BR',
            'occurred_at'   => '2026-12-09 08:00:00',
        );

        $first = new Shipment_Event( $base + array( 'raw' => array( 'sent_at' => 1 ) ) );
        $retry = new Shipment_Event( $base + array( 'raw' => array( 'sent_at' => 2 ) ) );
        $other = new Shipment_Event( array_merge( $base, array( 'status' => 'in_transit' ) ) );

        $this->assertSame( $first->get_fingerprint(), $retry->get_fingerprint() );
        $this->assertNotSame( $first->get_fingerprint(), $other->get_fingerprint() );
    }

    public function test_with_order_id_returns_a_new_event() {
        $event = new Shipment_Event( array( 'status' => 'delivered' ) );
        $bound = $event->with_order_id( 99 );

        $this->assertSame( 0, $event->get_order_id() );
        $this->assertSame( 99, $bound->get_order_id() );
        $this->assertTrue( $bound->is_delivered() );
    }
}

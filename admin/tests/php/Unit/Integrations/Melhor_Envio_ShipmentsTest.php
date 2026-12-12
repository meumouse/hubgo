<?php

namespace MeuMouse\Hubgo\Tests\Unit\Integrations;

use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Integrations\Melhor_Envio_Shipments;
use MeuMouse\Hubgo\Tests\TestCase;
use WC_Order;
use WP_Error;
use WP_REST_Request;

/**
 * Melhor Envio webhook signature and payloads.
 *
 * @covers \MeuMouse\Hubgo\Integrations\Melhor_Envio_Shipments
 */
class Melhor_Envio_ShipmentsTest extends TestCase {

    const SECRET = 'client-secret-123';

    private function signed_request( $body, $signature ) {
        $request = new WP_REST_Request();
        $request->set_body( $body );

        if ( null !== $signature ) {
            $request->set_header( Melhor_Envio_Shipments::SIGNATURE_HEADER, $signature );
        }

        return $request;
    }

    public function test_accepts_a_base64_signature() {
        $this->set_settings( array( 'melhor_envio_client_secret' => self::SECRET ) );
        $body = '{"event":"order.delivered","data":{}}';
        $signature = base64_encode( hash_hmac( 'sha256', $body, self::SECRET, true ) );

        $this->assertTrue( ( new Melhor_Envio_Shipments() )->verify_webhook( $this->signed_request( $body, $signature ) ) );
    }

    public function test_accepts_a_hex_signature_in_any_case() {
        $this->set_settings( array( 'melhor_envio_client_secret' => self::SECRET ) );
        $body = '{"event":"order.posted","data":{}}';
        $signature = strtoupper( hash_hmac( 'sha256', $body, self::SECRET ) );

        $this->assertTrue( ( new Melhor_Envio_Shipments() )->verify_webhook( $this->signed_request( $body, $signature ) ) );
    }

    public function test_rejects_a_tampered_body() {
        $this->set_settings( array( 'melhor_envio_client_secret' => self::SECRET ) );
        $signature = base64_encode( hash_hmac( 'sha256', '{"event":"order.posted"}', self::SECRET, true ) );

        $result = ( new Melhor_Envio_Shipments() )->verify_webhook( $this->signed_request( '{"event":"order.delivered"}', $signature ) );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'hubgo_me_bad_signature', $result->get_error_code() );
        $this->assertSame( 401, $result->get_error_data()['status'] );
    }

    public function test_rejects_a_missing_signature() {
        $this->set_settings( array( 'melhor_envio_client_secret' => self::SECRET ) );

        $result = ( new Melhor_Envio_Shipments() )->verify_webhook( $this->signed_request( '{}', null ) );

        $this->assertSame( 'hubgo_me_bad_signature', $result->get_error_code() );
    }

    public function test_rejects_everything_while_no_secret_is_saved() {
        $body = '{}';
        $signature = base64_encode( hash_hmac( 'sha256', $body, '', true ) );

        $result = ( new Melhor_Envio_Shipments() )->verify_webhook( $this->signed_request( $body, $signature ) );

        $this->assertSame( 'hubgo_me_secret_missing', $result->get_error_code() );
    }

    public function test_parse_webhook_builds_a_delivered_event() {
        $request = $this->signed_request( json_encode( array(
            'event' => 'ORDER.DELIVERED',
            'data'  => array(
                'id'           => 'label-uuid',
                'protocol'     => 'ORD-2026',
                'tracking'     => 'me123456789br',
                'delivered_at' => '2026-12-09T18:00:00Z',
                'posted_at'    => '2026-12-05T12:00:00Z',
            ),
        ) ), null );

        $events = ( new Melhor_Envio_Shipments() )->parse_webhook( $request );

        $this->assertCount( 1, $events );
        $this->assertTrue( $events[0]->is_delivered() );
        $this->assertSame( 'ME123456789BR', $events[0]->get_tracking_code() );
        $this->assertSame( 'label-uuid', $events[0]->get_external_id() );
        $this->assertSame( '2026-12-09 15:00:00', $events[0]->get_occurred_at(), 'delivered_at, read in the store timezone' );
        $this->assertSame( 'order.delivered', $events[0]->get_carrier_code() );
        $this->assertSame( 'Melhor Envio label ORD-2026.', $events[0]->get_description() );
    }

    public function test_parse_webhook_falls_back_to_the_self_tracking_code() {
        $request = $this->signed_request( json_encode( array(
            'event' => 'order.posted',
            'data'  => array( 'id' => 'x', 'self_tracking' => 'ME1' ),
        ) ), null );

        $events = ( new Melhor_Envio_Shipments() )->parse_webhook( $request );

        $this->assertSame( Shipment_Event::STATUS_POSTED, $events[0]->get_status() );
        $this->assertSame( 'ME1', $events[0]->get_tracking_code() );
    }

    public function test_parse_webhook_ignores_unknown_events_and_bad_payloads() {
        $provider = new Melhor_Envio_Shipments();

        foreach ( array(
            'not json',
            json_encode( array( 'event' => 'order.created', 'data' => array() ) ),
            json_encode( array( 'event' => 'order.delivered' ) ),
            json_encode( array( 'event' => 'order.delivered', 'data' => 'x' ) ),
        ) as $body ) {
            $this->assertSame( array(), $provider->parse_webhook( $this->signed_request( $body, null ) ), $body );
        }
    }

    public function test_event_from_plugin_hook() {
        $order = new WC_Order( 7 );

        $event = Melhor_Envio_Shipments::event_from_plugin_hook( $order, 'Delivered', array(
            'tracking_code' => 'ME1',
            'delivered_at'  => '2026-12-09 10:00:00',
            'posted_at'     => '2026-12-01 10:00:00',
        ) );

        $this->assertTrue( $event->is_delivered() );
        $this->assertSame( 7, $event->get_order_id() );
        $this->assertSame( '2026-12-09 10:00:00', $event->get_occurred_at() );

        $this->assertNull( Melhor_Envio_Shipments::event_from_plugin_hook( $order, 'created', array() ) );
        $this->assertNull( Melhor_Envio_Shipments::event_from_plugin_hook( 7, 'delivered', array() ) );
    }
}

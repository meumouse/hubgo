<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core\Shipments;

use Brain\Monkey\Functions;
use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event_Processor;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Log;
use MeuMouse\Hubgo\Core\Tracking_Code_Index;
use MeuMouse\Hubgo\Core\Tracking_Manager;
use MeuMouse\Hubgo\Tests\TestCase;
use WC_Order;

/**
 * Duplicate webhooks and the background queue.
 *
 * @covers \MeuMouse\Hubgo\Core\Shipments\Shipment_Event_Processor
 */
class Shipment_Event_ProcessorTest extends TestCase {

    private function event( $code = 'AB123456789BR' ) {
        return new Shipment_Event( array(
            'provider'      => 'correios',
            'status'        => 'delivered',
            'tracking_code' => $code,
            'occurred_at'   => '2026-12-09 14:20:00',
        ) );
    }

    private function order_with_code( $id, $code ) {
        $items = array( array( 'tracking_id' => 't1', 'tracking_number' => $code ) );
        $order = new WC_Order( $id, 'shipped-order', array( Tracking_Manager::META_KEY => $items ) );
        Tracking_Code_Index::sync( $order, $items );

        return $this->add_order( $order );
    }

    public function test_the_same_event_is_processed_once() {
        $this->order_with_code( 1, 'AB123456789BR' );

        $results = Shipment_Event_Processor::process( array( $this->event(), $this->event() ) );

        $this->assertSame( array( Delivery_Service::RESULT_DELIVERED ), $results );

        $log = Shipment_Log::get( 'correios' );
        $this->assertCount( 1, $log['events'] );
        $this->assertSame( 1, $log['events'][0]['order_id'] );
        $this->assertSame( Delivery_Service::RESULT_DELIVERED, $log['events'][0]['result'] );
    }

    public function test_an_unmatched_event_is_released_for_a_later_retry() {
        $first = Shipment_Event_Processor::process( array( $this->event() ) );
        $this->assertSame( array( Delivery_Service::RESULT_ORDER_NOT_FOUND ), $first );

        // The code is saved on the order a minute later and the carrier retries.
        $this->order_with_code( 2, 'AB123456789BR' );

        $this->assertSame( array( Delivery_Service::RESULT_DELIVERED ), Shipment_Event_Processor::process( array( $this->event() ) ) );
    }

    public function test_queue_hands_claimed_events_to_action_scheduler() {
        Functions\expect( 'as_enqueue_async_action' )
            ->once()
            ->with( Shipment_Event_Processor::ASYNC_HOOK, \Mockery::type( 'array' ), Shipment_Event_Processor::GROUP );

        $queued = Shipment_Event_Processor::queue( array( $this->event(), $this->event(), 'not an event' ) );

        $this->assertSame( 1, $queued );
    }
}

<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use MeuMouse\Hubgo\Core\Delivery_Service;
use MeuMouse\Hubgo\Core\Order_Status;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Core\Tracking_Code_Index;
use MeuMouse\Hubgo\Core\Tracking_Manager;
use MeuMouse\Hubgo\Tests\TestCase;
use WC_Order;

/**
 * The one place an order becomes "delivered".
 *
 * @covers \MeuMouse\Hubgo\Core\Delivery_Service
 * @covers \MeuMouse\Hubgo\Core\Tracking_Manager::record_event
 */
class Delivery_ServiceTest extends TestCase {

    const CODE_A = 'AB123456789BR';
    const CODE_B = 'CD987654321BR';

    /**
     * Order shipped with the given tracking codes, indexed as the plugin indexes them.
     *
     * @param int $id Order ID.
     * @param array<int,string> $codes Tracking codes.
     * @param string $status Order status.
     * @return WC_Order
     */
    private function shipped_order( $id, array $codes, $status = 'shipped-order' ) {
        $items = array();

        foreach ( $codes as $index => $code ) {
            $items[] = array( 'tracking_id' => 't' . $index, 'tracking_number' => $code );
        }

        $order = new WC_Order( $id, $status, array( Tracking_Manager::META_KEY => $items ) );
        Tracking_Code_Index::sync( $order, $items );

        return $this->add_order( $order );
    }

    private function delivered( $code, array $extra = array() ) {
        return new Shipment_Event( array_merge( array(
            'provider'      => 'correios',
            'status'        => Shipment_Event::STATUS_DELIVERED,
            'tracking_code' => $code,
            'occurred_at'   => '2026-12-09 14:20:00',
            'description'   => 'Objeto entregue ao destinatário',
        ), $extra ) );
    }

    public function test_a_delivered_parcel_delivers_its_order() {
        $order = $this->shipped_order( 10, array( self::CODE_A ) );

        Actions\expectDone( 'Hubgo/Shipments/Event_Received' )->once();
        Actions\expectDone( 'Hubgo/Delivery/Delivered' )
            ->once()
            ->with( 10, \Mockery::type( 'array' ), Order_Status::DELIVERED_SLUG );

        $result = Delivery_Service::handle_event( $this->delivered( self::CODE_A ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, $result );
        $this->assertSame( Order_Status::DELIVERED_SLUG, $order->get_status() );
        $this->assertSame( '2026-12-09 14:20:00', $order->get_meta( Delivery_Service::META_DELIVERED_AT ) );
        $this->assertSame( 'correios', $order->get_meta( Delivery_Service::META_SOURCE ) );
        $this->assertArrayNotHasKey( 'raw', $order->get_meta( Delivery_Service::META_EVENT ) );
        $this->assertSame(
            'Delivery confirmed by Correios for tracking code AB123456789BR. Objeto entregue ao destinatário',
            $order->notes[0]
        );

        $items = $order->get_meta( Tracking_Manager::META_KEY );
        $this->assertSame( Shipment_Event::STATUS_DELIVERED, $items[0]['shipment_status'] );
        $this->assertSame( '2026-12-09 14:20:00', $items[0]['delivered_at'] );
    }

    public function test_the_order_is_delivered_only_once() {
        $order = $this->shipped_order( 11, array( self::CODE_A ) );

        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->once();

        Delivery_Service::handle_event( $this->delivered( self::CODE_A ) );
        $second = Delivery_Service::handle_event( $this->delivered( self::CODE_A, array( 'occurred_at' => '2026-12-09 15:00:00' ) ) );

        $this->assertSame( Delivery_Service::RESULT_ALREADY_DELIVERED, $second );
        $this->assertCount( 1, $order->status_changes );
    }

    public function test_every_parcel_must_arrive_under_the_default_policy() {
        $order = $this->shipped_order( 12, array( self::CODE_A, self::CODE_B ) );

        $first = Delivery_Service::handle_event( $this->delivered( self::CODE_A ) );

        $this->assertSame( Delivery_Service::RESULT_PARTIAL, $first );
        $this->assertSame( 'shipped-order', $order->get_status() );
        $this->assertFalse( Delivery_Service::is_delivered( $order ) );

        $second = Delivery_Service::handle_event( $this->delivered( self::CODE_B ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, $second );
        $this->assertSame( Order_Status::DELIVERED_SLUG, $order->get_status() );
    }

    public function test_any_parcel_is_enough_under_the_any_policy() {
        $this->set_settings( array( 'delivered_order_policy' => 'any' ) );
        $order = $this->shipped_order( 13, array( self::CODE_A, self::CODE_B ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $this->delivered( self::CODE_B ) ) );
        $this->assertSame( Order_Status::DELIVERED_SLUG, $order->get_status() );
    }

    public function test_a_code_the_order_does_not_list_speaks_for_the_whole_order() {
        $order = $this->shipped_order( 14, array( self::CODE_A, self::CODE_B ) );

        $event = $this->delivered( 'ZZ000000000BR', array( 'order_id' => 14 ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $event ) );
        $this->assertSame( Order_Status::DELIVERED_SLUG, $order->get_status() );
    }

    public function test_the_policy_can_be_overridden_by_filter() {
        $order = $this->shipped_order( 15, array( self::CODE_A, self::CODE_B ) );

        Filters\expectApplied( 'Hubgo/Delivery/Policy_Satisfied' )->once()->andReturn( true );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $this->delivered( self::CODE_A ) ) );
        $this->assertSame( Order_Status::DELIVERED_SLUG, $order->get_status() );
    }

    /**
     * @dataProvider provide_skipped_statuses
     */
    public function test_closed_or_unpaid_orders_are_left_alone( $status ) {
        $order = $this->shipped_order( 16, array( self::CODE_A ), $status );

        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->never();

        $this->assertSame( Delivery_Service::RESULT_SKIPPED_STATUS, Delivery_Service::handle_event( $this->delivered( self::CODE_A ) ) );
        $this->assertSame( $status, $order->get_status() );
        $this->assertFalse( Delivery_Service::is_delivered( $order ) );
    }

    public function provide_skipped_statuses() {
        return array(
            'cancelled' => array( 'cancelled' ),
            'refunded'  => array( 'refunded' ),
            'failed'    => array( 'failed' ),
            'pending'   => array( 'pending' ),
        );
    }

    public function test_the_completed_setting_completes_the_order() {
        $this->set_settings( array( 'delivered_order_status' => 'completed' ) );
        $order = $this->shipped_order( 17, array( self::CODE_A ) );

        // `completed`, not HubGo's delivered status: the "Order delivered" e-mail
        // stays quiet and WooCommerce's own completed e-mail is the only one sent.
        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->once()->with( 17, \Mockery::type( 'array' ), 'completed' );

        Delivery_Service::handle_event( $this->delivered( self::CODE_A ) );

        $this->assertSame( 'completed', $order->get_status() );
    }

    public function test_the_none_setting_records_without_changing_the_status() {
        $this->set_settings( array( 'delivered_order_status' => 'none' ) );
        $order = $this->shipped_order( 18, array( self::CODE_A ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $this->delivered( self::CODE_A ) ) );
        $this->assertSame( 'shipped-order', $order->get_status() );
        $this->assertTrue( Delivery_Service::is_delivered( $order ) );
        $this->assertCount( 1, $order->notes );
    }

    /**
     * @dataProvider provide_later_statuses
     */
    public function test_a_later_or_foreign_delivered_status_is_respected( $status ) {
        $order = $this->shipped_order( 19, array( self::CODE_A ), $status );

        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->once()->with( 19, \Mockery::type( 'array' ), '' );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $this->delivered( self::CODE_A ) ) );
        $this->assertSame( $status, $order->get_status() );
        $this->assertSame( array(), $order->status_changes );
        $this->assertTrue( Delivery_Service::is_delivered( $order ) );
    }

    public function provide_later_statuses() {
        return array(
            'completed'                 => array( 'completed' ),
            'Frenet delivered'          => array( 'frenet-delivered' ),
            'Correios Automático "delivered"' => array( 'delivered' ),
        );
    }

    public function test_a_non_delivery_event_is_only_recorded() {
        $order = $this->shipped_order( 20, array( self::CODE_A ) );

        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->never();

        $result = Delivery_Service::handle_event( new Shipment_Event( array(
            'provider'      => 'correios',
            'status'        => Shipment_Event::STATUS_OUT_FOR_DELIVERY,
            'tracking_code' => 'ab 123456789 br',
            'occurred_at'   => '2026-12-09 08:00:00',
            'description'   => 'Objeto saiu para entrega',
            'location'      => 'Curitiba/PR',
        ) ) );

        $this->assertSame( Delivery_Service::RESULT_RECORDED, $result );
        $this->assertSame( 'shipped-order', $order->get_status() );

        $item = $order->get_meta( Tracking_Manager::META_KEY )[0];
        $this->assertSame( Shipment_Event::STATUS_OUT_FOR_DELIVERY, $item['shipment_status'] );
        $this->assertSame( 'Curitiba/PR', $item['shipment_location'] );
        $this->assertArrayNotHasKey( 'delivered_at', $item );
    }

    public function test_a_repeated_poll_event_does_not_save_the_order_again() {
        $order = $this->shipped_order( 21, array( self::CODE_A ) );
        $event = new Shipment_Event( array(
            'provider'      => 'correios',
            'status'        => Shipment_Event::STATUS_IN_TRANSIT,
            'tracking_code' => self::CODE_A,
            'occurred_at'   => '2026-12-09 08:00:00',
            'description'   => 'Objeto em trânsito',
        ) );

        Delivery_Service::handle_event( $event );
        $saves = $order->saves;
        Delivery_Service::handle_event( $event );

        $this->assertSame( $saves, $order->saves );
    }

    public function test_an_unknown_code_finds_no_order() {
        $this->shipped_order( 22, array( self::CODE_A ) );

        Actions\expectDone( 'Hubgo/Shipments/Event_Received' )->never();

        $this->assertSame( Delivery_Service::RESULT_ORDER_NOT_FOUND, Delivery_Service::handle_event( $this->delivered( 'ZZ000000000BR' ) ) );
    }

    public function test_an_integration_can_resolve_the_order_by_its_own_id() {
        $order = $this->shipped_order( 23, array( self::CODE_A ) );

        Filters\expectApplied( 'Hubgo/Delivery/Resolve_Order' )->once()->andReturn( 23 );

        $event = new Shipment_Event( array( 'provider' => 'frenet', 'status' => 'delivered', 'external_id' => 'ship-1' ) );

        $this->assertSame( Delivery_Service::RESULT_DELIVERED, Delivery_Service::handle_event( $event ) );
        $this->assertSame( 'Delivery confirmed by Frenet.', $order->notes[0] );
    }

    public function test_an_event_without_date_is_stamped_with_the_current_time() {
        $order = $this->shipped_order( 24, array( self::CODE_A ) );

        Delivery_Service::handle_event( $this->delivered( self::CODE_A, array( 'occurred_at' => '' ) ) );

        $this->assertSame( self::NOW, $order->get_meta( Delivery_Service::META_DELIVERED_AT ) );
    }

    public function test_a_manual_delivery_is_stamped_and_announced() {
        $order = $this->add_order( new WC_Order( 25, Order_Status::DELIVERED_SLUG ) );

        Actions\expectDone( 'Hubgo/Delivery/Delivered' )->once()->with( 25, \Mockery::type( 'array' ), Order_Status::DELIVERED_SLUG );

        ( new Delivery_Service() )->record_manual_delivery( 25, $order );

        $this->assertSame( Delivery_Service::MANUAL_PROVIDER, $order->get_meta( Delivery_Service::META_SOURCE ) );
        $this->assertSame( self::NOW, $order->get_meta( Delivery_Service::META_DELIVERED_AT ) );

        // HubGo moving the order there itself must not announce it a second time.
        ( new Delivery_Service() )->record_manual_delivery( 25, $order );
    }

    public function test_get_delivery_reads_back_the_stamp() {
        $order = $this->shipped_order( 26, array( self::CODE_A ) );

        $this->assertSame( array( 'delivered_at' => '', 'source' => '', 'event' => array() ), Delivery_Service::get_delivery( $order ) );

        Delivery_Service::handle_event( $this->delivered( self::CODE_A ) );
        $delivery = Delivery_Service::get_delivery( $order );

        $this->assertSame( '2026-12-09 14:20:00', $delivery['delivered_at'] );
        $this->assertSame( 'correios', $delivery['source'] );
        $this->assertSame( self::CODE_A, $delivery['event']['tracking_code'] );
        $this->assertSame( array( 'delivered_at' => '', 'source' => '', 'event' => array() ), Delivery_Service::get_delivery( null ) );
    }

    public function test_provider_labels() {
        $this->assertSame( 'Melhor Envio', Delivery_Service::get_provider_label( 'melhor_envio' ) );
        $this->assertSame( 'the shop manager', Delivery_Service::get_provider_label( 'manual' ) );
        $this->assertSame( 'acme', Delivery_Service::get_provider_label( 'acme' ) );
    }
}

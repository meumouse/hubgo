<?php

namespace MeuMouse\Hubgo\Tests\Unit\Integrations;

use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Integrations\Frenet;
use MeuMouse\Hubgo\Integrations\Frenet_Shipments;
use MeuMouse\Hubgo\Tests\TestCase;
use WP_REST_Request;

/**
 * Frenet tracking events and order-note codes.
 *
 * @covers \MeuMouse\Hubgo\Integrations\Frenet_Shipments
 * @covers \MeuMouse\Hubgo\Integrations\Frenet::parse_tracking_code
 */
class Frenet_ShipmentsTest extends TestCase {

    /**
     * @dataProvider provide_events
     */
    public function test_status_for( $type, $description, $expected ) {
        $this->assertSame( $expected, Frenet_Shipments::status_for( $type, $description ) );
    }

    public function provide_events() {
        return array(
            'type 9 is delivered'                    => array( '9', 'Objeto entregue ao destinatário', Shipment_Event::STATUS_DELIVERED ),
            'type 0 is posted'                       => array( '0', 'Objeto postado', Shipment_Event::STATUS_POSTED ),
            'type 5 is out for delivery'             => array( '5', 'Saiu para entrega', Shipment_Event::STATUS_OUT_FOR_DELIVERY ),
            'type 18 is awaiting pickup'             => array( '18', 'Aguardando retirada', Shipment_Event::STATUS_AWAITING_PICKUP ),
            'type 3 is returning'                    => array( '3', 'Em devolução', Shipment_Event::STATUS_RETURNING ),
            '"entregue ao remetente" is returning'   => array( '9', 'Objeto entregue ao remetente', Shipment_Event::STATUS_RETURNING ),
            '"não entregue" is a failed attempt'     => array( '', 'Objeto não entregue - destinatário ausente', Shipment_Event::STATUS_PROBLEM ),
            '"não foi entregue" overrides the type'  => array( '9', 'Objeto não foi entregue', Shipment_Event::STATUS_PROBLEM ),
            'label events say nothing'               => array( '', 'Etiqueta emitida', '' ),
            'awaiting posting says nothing'          => array( '', 'Aguardando postagem', '' ),
            'no type, "entregue" wording'            => array( '', 'Objeto entregue ao destinatário', Shipment_Event::STATUS_DELIVERED ),
            'posted at a drop-off is not delivered'  => array( '', 'Objeto entregue no ponto de postagem', Shipment_Event::STATUS_IN_TRANSIT ),
            'no type, out for delivery wording'      => array( '', 'Objeto saiu para entrega ao destinatário', Shipment_Event::STATUS_OUT_FOR_DELIVERY ),
            'no type, pickup wording'                => array( '', 'Disponível para retirada', Shipment_Event::STATUS_AWAITING_PICKUP ),
            'anything else is in transit'            => array( '', 'Objeto em trânsito', Shipment_Event::STATUS_IN_TRANSIT ),
        );
    }

    public function test_parse_webhook_uses_the_newest_event() {
        $request = new WP_REST_Request();
        $request->set_body( json_encode( array(
            'TrackingNumber' => 'AB123456789BR',
            'ShipmentId'     => 'ship-1',
            'TrackingEvents' => array(
                array( 'EventType' => '0', 'EventDescription' => 'Objeto postado', 'EventDateTime' => '07/12/2026 09:00' ),
                array( 'EventType' => '9', 'EventDescription' => 'Objeto entregue ao destinatário', 'EventDateTime' => '09/12/2026 15:30', 'EventLocation' => 'Curitiba/PR' ),
                array( 'EventType' => '5', 'EventDescription' => 'Saiu para entrega', 'EventDateTime' => '09/12/2026 08:00' ),
            ),
        ) ) );

        $events = ( new Frenet_Shipments() )->parse_webhook( $request );

        $this->assertCount( 1, $events );
        $this->assertTrue( $events[0]->is_delivered() );
        $this->assertSame( 'ship-1', $events[0]->get_external_id() );
        $this->assertSame( '2026-12-09 15:30:00', $events[0]->get_occurred_at() );
        $this->assertSame( 'Curitiba/PR', $events[0]->get_location() );
    }

    public function test_parse_webhook_ignores_payloads_without_code_or_events() {
        $provider = new Frenet_Shipments();

        foreach ( array( 'not json', json_encode( array( 'TrackingEvents' => array() ) ), json_encode( array( 'TrackingNumber' => 'X1' ) ) ) as $body ) {
            $request = new WP_REST_Request();
            $request->set_body( $body );

            $this->assertSame( array(), $provider->parse_webhook( $request ) );
        }
    }

    /**
     * @dataProvider provide_notes
     */
    public function test_parse_tracking_code_from_order_notes( $note, $expected ) {
        $this->assertSame( $expected, Frenet::parse_tracking_code( $note ) );
    }

    public function provide_notes() {
        return array(
            'portuguese sentence'         => array( 'Seu código de rastreio é o AE176599145BR', 'AE176599145BR' ),
            'with colon'                  => array( 'Código de rastreamento: 123456789', '123456789' ),
            'with html'                   => array( '<p>Código de rastreio: <strong>AE176599145BR</strong></p>', 'AE176599145BR' ),
            'english sentence'            => array( 'Your tracking code is AE176599145BR.', 'AE176599145BR' ),
            'tracking number label'       => array( 'Tracking number: JD-0001-2345', 'JD-0001-2345' ),
            'no digits, no code'          => array( 'O código de rastreio estará disponível em breve', '' ),
            'unrelated note'              => array( 'Pagamento aprovado', '' ),
            'empty'                       => array( '', '' ),
        );
    }
}

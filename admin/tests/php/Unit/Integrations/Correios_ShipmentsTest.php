<?php

namespace MeuMouse\Hubgo\Tests\Unit\Integrations;

use Brain\Monkey\Filters;
use MeuMouse\Hubgo\Core\Shipments\Shipment_Event;
use MeuMouse\Hubgo\Integrations\Correios_Shipments;
use MeuMouse\Hubgo\Tests\TestCase;

/**
 * SRO Rastro events → normalized statuses.
 *
 * @covers \MeuMouse\Hubgo\Integrations\Correios_Shipments
 */
class Correios_ShipmentsTest extends TestCase {

    /**
     * @dataProvider provide_events
     */
    public function test_status_for_maps_sro_events( $code, $type, $description, $expected ) {
        $this->assertSame( $expected, Correios_Shipments::status_for( $code, $type, $description ) );
    }

    public function provide_events() {
        return array(
            'BDE 01 is delivered'             => array( 'BDE', '01', 'Objeto entregue ao destinatário', Shipment_Event::STATUS_DELIVERED ),
            'BDE type 1 unpadded'             => array( 'BDE', '1', 'Objeto entregue ao destinatário', Shipment_Event::STATUS_DELIVERED ),
            'lowercase code'                  => array( 'bde', '01', '', Shipment_Event::STATUS_DELIVERED ),
            'BDI 01 is delivered'             => array( 'BDI', '01', '', Shipment_Event::STATUS_DELIVERED ),
            'BDR 01 is delivered'             => array( 'BDR', '01', '', Shipment_Event::STATUS_DELIVERED ),
            'BDE other type is a problem'     => array( 'BDE', '20', 'Destinatário ausente', Shipment_Event::STATUS_PROBLEM ),
            'refused delivery is a problem'   => array( 'BDE', '07', 'Destinatário recusou o objeto', Shipment_Event::STATUS_PROBLEM ),
            'returning to sender wins'        => array( 'BDE', '23', 'Objeto devolvido ao remetente', Shipment_Event::STATUS_RETURNING ),
            'devolução wording'               => array( 'RO', '01', 'Objeto em devolução', Shipment_Event::STATUS_RETURNING ),
            'posted'                          => array( 'PO', '01', 'Objeto postado', Shipment_Event::STATUS_POSTED ),
            'out for delivery'                => array( 'OEC', '01', 'Objeto saiu para entrega ao destinatário', Shipment_Event::STATUS_OUT_FOR_DELIVERY ),
            'awaiting pickup'                 => array( 'LDI', '01', 'Objeto aguardando retirada', Shipment_Event::STATUS_AWAITING_PICKUP ),
            'unknown code defaults to transit' => array( 'XYZ', '01', 'Evento novo', Shipment_Event::STATUS_IN_TRANSIT ),
        );
    }

    public function test_delivered_pairs_can_be_extended_by_filter() {
        Filters\expectApplied( 'Hubgo/Correios/Delivered_Events' )->andReturn( array(
            'BDE' => array( '01', '2' ),
        ) );

        $this->assertTrue( Correios_Shipments::is_delivered( 'BDE', '02' ) );
    }

    public function test_pad_type() {
        $this->assertSame( '01', Correios_Shipments::pad_type( 1 ) );
        $this->assertSame( '01', Correios_Shipments::pad_type( ' 01 ' ) );
        $this->assertSame( '12', Correios_Shipments::pad_type( '12' ) );
        $this->assertSame( 'A1', Correios_Shipments::pad_type( 'A1' ) );
    }

    public function test_code_pattern_accepts_only_s10_codes() {
        $this->assertSame( 1, preg_match( Correios_Shipments::CODE_PATTERN, 'AB123456789BR' ) );
        $this->assertSame( 0, preg_match( Correios_Shipments::CODE_PATTERN, 'AB12345678BR' ) );
        $this->assertSame( 0, preg_match( Correios_Shipments::CODE_PATTERN, '123456789012' ) );
    }

    public function test_build_event_from_an_sro_entry() {
        $event = Correios_Shipments::build_event( 'ab123456789br', array(
            'codigo'     => 'BDE',
            'tipo'       => '1',
            'dtHrCriado' => '2026-12-09T14:20:00',
            'descricao'  => 'Objeto entregue ao destinatário',
            'unidade'    => array( 'endereco' => array( 'cidade' => 'São Paulo', 'uf' => 'SP' ) ),
        ) );

        $this->assertInstanceOf( Shipment_Event::class, $event );
        $this->assertSame( 'correios', $event->get_provider() );
        $this->assertTrue( $event->is_delivered() );
        $this->assertSame( 'AB123456789BR', $event->get_tracking_code() );
        $this->assertSame( '2026-12-09 14:20:00', $event->get_occurred_at() );
        $this->assertSame( 'São Paulo/SP', $event->get_location() );
        $this->assertSame( 'BDE-01', $event->get_carrier_code() );
    }

    public function test_build_event_appends_the_detail_and_skips_entries_without_code() {
        $event = Correios_Shipments::build_event( 'AB123456789BR', array(
            'codigo'    => 'RO',
            'tipo'      => '01',
            'descricao' => 'Objeto em trânsito',
            'detalhe'   => 'de Unidade A para Unidade B',
        ) );

        $this->assertSame( 'Objeto em trânsito — de Unidade A para Unidade B', $event->get_description() );
        $this->assertSame( '', $event->get_location() );
        $this->assertNull( Correios_Shipments::build_event( 'AB123456789BR', array( 'descricao' => 'sem código' ) ) );
    }
}

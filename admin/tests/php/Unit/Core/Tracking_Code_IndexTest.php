<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core;

use Brain\Monkey\Filters;
use MeuMouse\Hubgo\Core\Tracking_Code_Index;
use MeuMouse\Hubgo\Tests\TestCase;
use WC_Order;

/**
 * "Which order is this code on?"
 *
 * @covers \MeuMouse\Hubgo\Core\Tracking_Code_Index
 */
class Tracking_Code_IndexTest extends TestCase {

    private function index_values( WC_Order $order ) {
        $values = array_map( function ( $row ) {
            return $row->value;
        }, $order->get_meta( Tracking_Code_Index::META_KEY, false ) );

        sort( $values );

        return $values;
    }

    public function test_sync_indexes_each_normalized_code_once() {
        $order = new WC_Order( 1 );

        $changed = Tracking_Code_Index::sync( $order, array(
            array( 'tracking_number' => 'ab 123456789 br' ),
            array( 'tracking_number' => 'AB123456789BR' ),
            array( 'tracking_number' => 'CD987654321BR' ),
            array( 'tracking_number' => '' ),
            'not an item',
        ) );

        $this->assertTrue( $changed );
        $this->assertSame( array( 'AB123456789BR', 'CD987654321BR' ), $this->index_values( $order ) );
    }

    public function test_sync_reports_no_change_when_the_index_is_current() {
        $order = new WC_Order( 1 );
        $items = array( array( 'tracking_number' => 'AB123456789BR' ) );

        Tracking_Code_Index::sync( $order, $items );

        $this->assertFalse( Tracking_Code_Index::sync( $order, $items ) );
    }

    public function test_sync_drops_removed_codes() {
        $order = new WC_Order( 1 );

        Tracking_Code_Index::sync( $order, array( array( 'tracking_number' => 'AB1' ), array( 'tracking_number' => 'CD2' ) ) );
        Tracking_Code_Index::sync( $order, array( array( 'tracking_number' => 'CD2' ) ) );

        $this->assertSame( array( 'CD2' ), $this->index_values( $order ) );
        $this->assertFalse( Tracking_Code_Index::sync( 'not an order', array() ) );
    }

    public function test_find_order_id_matches_any_spelling() {
        $order = $this->add_order( new WC_Order( 42 ) );
        Tracking_Code_Index::sync( $order, array( array( 'tracking_number' => 'AB123456789BR' ) ) );

        $this->assertSame( 42, Tracking_Code_Index::find_order_id( 'ab 123456789 br' ) );
        $this->assertSame( 0, Tracking_Code_Index::find_order_id( 'ZZ000000000BR' ) );
        $this->assertSame( 0, Tracking_Code_Index::find_order_id( '' ) );
    }

    public function test_find_order_id_can_be_filtered() {
        Filters\expectApplied( 'Hubgo/Tracking/Find_Order_By_Code' )->once()->with( 0, 'XX1' )->andReturn( 7 );

        $this->assertSame( 7, Tracking_Code_Index::find_order_id( 'xx1' ) );
    }
}

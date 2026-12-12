<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core;

use Brain\Monkey\Filters;
use MeuMouse\Hubgo\Core\Delivery_Estimate;
use MeuMouse\Hubgo\Tests\TestCase;
use WC_Shipping_Rate;

/**
 * Delivery forecast shown by the calculator. "Today" is Thursday 2026-12-10.
 *
 * @covers \MeuMouse\Hubgo\Core\Delivery_Estimate
 */
class Delivery_EstimateTest extends TestCase {

    /**
     * @dataProvider provide_days
     */
    public function test_parse_days( $value, $expected ) {
        $this->assertSame( $expected, Delivery_Estimate::parse_days( $value ) );
    }

    public function provide_days() {
        return array(
            'integer'                 => array( 7, 7 ),
            'numeric string'          => array( '7', 7 ),
            'float truncates'         => array( 4.7, 4 ),
            'negative clamps to zero' => array( -2, 0 ),
            'range "3 a 5"'           => array( '3 a 5', 5 ),
            'range "3-5"'             => array( '3-5', 5 ),
            'sentence'                => array( 'Entrega em até 8 dias úteis', 8 ),
            'no digits'               => array( 'em breve', null ),
            'boolean'                 => array( true, null ),
            'null'                    => array( null, null ),
            'array'                   => array( array( 3 ), null ),
        );
    }

    public function test_meta_keys_are_read_in_priority_order() {
        $this->assertSame( 4, Delivery_Estimate::get_days_from_meta( array( 'prazo' => 9, '_delivery_forecast' => '4' ) ) );
        $this->assertSame( 9, Delivery_Estimate::get_days_from_meta( array( 'prazo' => 9, 'delivery_time' => 'sem prazo' ) ) );
        $this->assertNull( Delivery_Estimate::get_days_from_meta( array( 'other' => 3 ) ) );
        $this->assertNull( Delivery_Estimate::get_days_from_meta( 'nope' ) );
    }

    /**
     * @dataProvider provide_forecasts
     */
    public function test_forecast_counts_business_days( $days, $expected_date ) {
        $this->assertSame( $expected_date, Delivery_Estimate::build( $days )['date'] );
    }

    public function provide_forecasts() {
        return array(
            'zero days is today'       => array( 0, '2026-12-10' ),
            'one day is Friday'        => array( 1, '2026-12-11' ),
            'two days skip the weekend' => array( 2, '2026-12-14' ),
            'six days'                 => array( 6, '2026-12-18' ),
        );
    }

    public function test_handling_days_are_added_to_the_carrier_days() {
        $this->set_settings( array( 'shipping_handling_days' => 2 ) );

        $estimate = Delivery_Estimate::build( 3 );

        $this->assertSame( 5, $estimate['days'] );
        $this->assertSame( '2026-12-17', $estimate['date'] );
        $this->assertSame( '5 business days', $estimate['label'] );
    }

    public function test_holidays_are_skipped() {
        Filters\expectApplied( 'Hubgo/Shipping_Calculator/Holidays' )->andReturn( array( '2026-12-11' ) );

        $this->assertSame( '2026-12-14', Delivery_Estimate::build( 1 )['date'] );
    }

    public function test_a_store_that_works_on_saturdays() {
        Filters\expectApplied( 'Hubgo/Shipping_Calculator/Non_Business_Days' )->andReturn( array( 7 ) );

        $this->assertSame( '2026-12-12', Delivery_Estimate::build( 2 )['date'] );
    }

    public function test_the_forecast_is_capped() {
        $this->assertSame( Delivery_Estimate::MAX_DAYS, Delivery_Estimate::build( 5000 )['days'] );
    }

    public function test_the_date_is_midnight_of_the_store_day_not_utc() {
        $estimate = Delivery_Estimate::build( 1 );

        // 2026-12-11 00:00 in São Paulo is 03:00 UTC; reading it back in the
        // store timezone must land on the same day, never the day before.
        $this->assertSame( '2026-12-11 00:00', wp_date( 'Y-m-d H:i', $estimate['timestamp'] ) );
        $this->assertSame( 'Get it by day 11 de December', $estimate['headline'] );
        $this->assertSame( 'day 11 de December', $estimate['date_label'] );
    }

    public function test_labels() {
        $this->assertSame( 'Delivered today', Delivery_Estimate::build( 0 )['label'] );
        $this->assertSame( '1 business day', Delivery_Estimate::build( 1 )['label'] );
    }

    public function test_no_forecast_without_days() {
        $estimate = Delivery_Estimate::build( null );

        $this->assertNull( $estimate['days'] );
        $this->assertSame( '', $estimate['date'] );
        $this->assertSame( '', $estimate['headline'] );
    }

    public function test_for_rate_reads_the_rate_meta() {
        $this->assertSame( '2026-12-15', Delivery_Estimate::for_rate( new WC_Shipping_Rate( array( '_prazo' => '2 a 3' ) ) )['date'] );
        $this->assertNull( Delivery_Estimate::for_rate( 'not a rate' )['days'] );
    }
}

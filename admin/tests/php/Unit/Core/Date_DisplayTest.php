<?php

namespace MeuMouse\Hubgo\Tests\Unit\Core;

use MeuMouse\Hubgo\Core\Date_Display;
use MeuMouse\Hubgo\Tests\TestCase;

/**
 * Stored days shown to shop managers and customers.
 *
 * Regression guard for 3.3.0: on a store behind UTC a plain `Y-m-d` day was
 * read as UTC midnight and printed as the day before.
 *
 * @covers \MeuMouse\Hubgo\Core\Date_Display
 */
class Date_DisplayTest extends TestCase {

    public function test_a_plain_day_never_shifts_to_the_day_before() {
        $this->assertSame( '15/12/2026', Date_Display::day( '2026-12-15', 'd/m/Y' ) );
    }

    public function test_the_site_format_is_used_when_none_is_given() {
        $this->options['date_format'] = 'j \d\e F \d\e Y';

        $this->assertSame( '15 de December de 2026', Date_Display::day( '2026-12-15' ) );
    }

    public function test_a_value_with_a_time_is_an_instant_in_the_store_timezone() {
        // 01:30 UTC on the 16th is still the 15th in São Paulo.
        $this->assertSame( '15/12/2026', Date_Display::day( '2026-12-16T01:30:00Z', 'd/m/Y' ) );
    }

    public function test_values_that_are_not_dates_are_returned_as_they_are() {
        $this->assertSame( 'em breve', Date_Display::day( 'em breve', 'd/m/Y' ) );
        $this->assertSame( '', Date_Display::day( '', 'd/m/Y' ) );
        $this->assertSame( '', Date_Display::day( array( '2026-12-15' ), 'd/m/Y' ) );
    }
}

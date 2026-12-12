<?php

namespace MeuMouse\Hubgo\Tests\Unit\Admin\Settings;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use MeuMouse\Hubgo\Admin\Settings;
use MeuMouse\Hubgo\Admin\Settings\Repository;
use MeuMouse\Hubgo\Tests\TestCase;

/**
 * Settings persistence: stored values over defaults, and per-type sanitization.
 *
 * The field schema is replaced through `Hubgo/Admin/Settings/Field_Definitions`
 * so each test states exactly the fields it saves.
 *
 * @covers \MeuMouse\Hubgo\Admin\Settings\Repository
 * @covers \MeuMouse\Hubgo\Admin\Settings
 */
class RepositoryTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();

        Functions\when( 'sanitize_hex_color' )->alias( function ( $color ) {
            return preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', $color ) ? $color : null;
        } );

        Functions\when( 'sanitize_textarea_field' )->alias( function ( $text ) {
            return trim( strip_tags( (string) $text ) );
        } );
    }

    private function with_fields( array $fields ) {
        Filters\expectApplied( 'Hubgo/Admin/Settings/Field_Definitions' )->andReturn( $fields );
    }

    public function test_stored_values_are_merged_over_the_defaults() {
        $this->options[ Repository::OPTION_NAME ] = array( 'delivered_order_policy' => 'any' );

        $settings = Repository::get_settings();

        $this->assertSame( 'any', $settings['delivered_order_policy'] );
        $this->assertSame( 'delivered-order', $settings['delivered_order_status'] );
        $this->assertSame( 'any', Settings::get_setting( 'delivered_order_policy' ) );
        $this->assertSame( 'fallback', Settings::get_setting( 'missing_key', 'fallback' ) );
    }

    public function test_a_corrupted_option_reads_as_the_defaults() {
        $this->options[ Repository::OPTION_NAME ] = 'garbage';

        $this->assertSame( 'all', Repository::get_settings()['delivered_order_policy'] );
    }

    public function test_an_absent_toggle_is_saved_as_off() {
        $this->with_fields( array(
            'enable_a' => array( 'type' => 'toggle' ),
            'enable_b' => array( 'type' => 'toggle' ),
            'enable_c' => array( 'type' => 'toggle' ),
        ) );

        $saved = Repository::save_settings( array( 'enable_a' => true, 'enable_b' => 'maybe' ) );

        $this->assertSame( 'yes', $saved['enable_a'] );
        $this->assertSame( 'no', $saved['enable_b'] );
        $this->assertSame( 'no', $saved['enable_c'] );
    }

    public function test_fields_left_out_of_the_request_keep_their_value() {
        $this->options[ Repository::OPTION_NAME ] = array( 'text_header_ship' => 'Entrega' );
        $this->with_fields( array( 'text_header_ship' => array( 'type' => 'text' ) ) );

        $this->assertSame( 'Entrega', Repository::save_settings( array() )['text_header_ship'] );
    }

    public function test_unknown_keys_are_never_persisted() {
        $this->with_fields( array( 'text_header_ship' => array( 'type' => 'text' ) ) );

        $saved = Repository::save_settings( array( 'injected' => 'value', 'text_header_ship' => '<b>Frete</b>' ) );

        $this->assertArrayNotHasKey( 'injected', $saved );
        $this->assertSame( 'Frete', $saved['text_header_ship'] );
        $this->assertSame( $saved, $this->options[ Repository::OPTION_NAME ] );
    }

    /**
     * @dataProvider provide_values
     */
    public function test_values_are_sanitized_by_type( array $definition, $input, $expected ) {
        $this->with_fields( array( 'field' => $definition ) );

        $this->assertSame( $expected, Repository::save_settings( array( 'field' => $input ) )['field'] );
    }

    public function provide_values() {
        return array(
            'color'                 => array( array( 'type' => 'color' ), '#008aff', '#008aff' ),
            'empty color is kept'   => array( array( 'type' => 'color' ), '  ', '' ),
            'invalid color'         => array( array( 'type' => 'color' ), 'red;}', '' ),
            'number whole'          => array( array( 'type' => 'number' ), '12.0', '12' ),
            'number decimal'        => array( array( 'type' => 'number' ), '1.5', '1.5' ),
            'number clamped up'     => array( array( 'type' => 'number', 'min' => 0 ), '-4', '0' ),
            'number clamped down'   => array( array( 'type' => 'range', 'max' => 30 ), '99', '30' ),
            'number not numeric'    => array( array( 'type' => 'number' ), '12px', '' ),
            'number not scalar'     => array( array( 'type' => 'number' ), array( 1 ), '' ),
            'dimension rem'         => array( array( 'type' => 'dimension' ), ' 1.25REM ', '1.25rem' ),
            'dimension unitless'    => array( array( 'type' => 'dimension' ), '8', '8' ),
            'dimension bad unit'    => array( array( 'type' => 'dimension' ), '8vh', '' ),
            'dimension unit denied' => array( array( 'type' => 'dimension', 'units' => array( 'px' ) ), '1rem', '' ),
            'dimension clamped'     => array( array( 'type' => 'dimension', 'max' => 2 ), '5rem', '2rem' ),
            'dimension injection'   => array( array( 'type' => 'dimension' ), '1rem;color:red', '' ),
            'textarea'              => array( array( 'type' => 'textarea' ), "<script>x</script>linha 1\nlinha 2", "xlinha 1\nlinha 2" ),
            'select'                => array( array( 'type' => 'select' ), ' completed ', 'completed' ),
        );
    }
}

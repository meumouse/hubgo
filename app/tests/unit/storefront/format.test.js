import { describe, expect, it } from 'vitest';
import { cepDigits, formatCep, interpolate, isCompleteCep, resolvePreferredRate } from '../../../src/storefront/format';

describe( 'formatCep', () => {
    it.each( [
        [ '01310100', '01310-100' ],
        [ '01310', '01310' ],
        [ '013101', '01310-1' ],
        [ '01310-100', '01310-100' ],
        [ 'abc01310100999', '01310-100' ],
        [ '', '' ],
        [ null, '' ],
    ] )( 'masks %j as %j', ( input, expected ) => {
        expect( formatCep( input ) ).toBe( expected );
    } );
} );

describe( 'cepDigits / isCompleteCep', () => {
    it( 'keeps only digits', () => {
        expect( cepDigits( ' 01.310-100 ' ) ).toBe( '01310100' );
    } );

    it( 'requires exactly eight digits', () => {
        expect( isCompleteCep( '01310-100' ) ).toBe( true );
        expect( isCompleteCep( '01310-10' ) ).toBe( false );
        expect( isCompleteCep( '013101000' ) ).toBe( false );
        expect( isCompleteCep( undefined ) ).toBe( false );
    } );
} );

describe( 'interpolate', () => {
    it( 'fills %s in argument order', () => {
        expect( interpolate( 'Free shipping over %s', 'R$ 199,00' ) ).toBe( 'Free shipping over R$ 199,00' );
    } );

    it( 'fills numbered placeholders by position', () => {
        expect( interpolate( 'to %2$s (postcode %1$s)', '01310-100', 'Av. Paulista' ) ).toBe( 'to Av. Paulista (postcode 01310-100)' );
    } );

    it( 'never substitutes a placeholder that came in with a value', () => {
        expect( interpolate( '%s and %s', 'Rua %s', 'B' ) ).toBe( 'Rua %s and B' );
    } );

    it( 'leaves a placeholder without a value untouched', () => {
        expect( interpolate( '%s / %s', 'only one' ) ).toBe( 'only one / %s' );
        expect( interpolate( null ) ).toBe( '' );
    } );
} );

describe( 'resolvePreferredRate', () => {
    const rates = [
        { id: 'flat_rate:1', cost: '25.00' },
        { id: 'correios:sedex', cost: '18.90' },
        { id: 'correios:pac', cost: '12.50' },
    ];

    it( 'keeps the shopper choice while it is on offer', () => {
        expect( resolvePreferredRate( rates, 'flat_rate:1' ).id ).toBe( 'flat_rate:1' );
    } );

    it( 'falls back to the cheapest option, never the first row', () => {
        expect( resolvePreferredRate( rates, 'gone:1' ).id ).toBe( 'correios:pac' );
        expect( resolvePreferredRate( rates, '' ).id ).toBe( 'correios:pac' );
    } );

    it( 'returns null without rates', () => {
        expect( resolvePreferredRate( [], 'x' ) ).toBeNull();
        expect( resolvePreferredRate( null, 'x' ) ).toBeNull();
    } );
} );

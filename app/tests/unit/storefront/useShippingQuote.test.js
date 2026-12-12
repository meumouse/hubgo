import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '../../../src/storefront/api', () => ( {
    storefrontApi: { calculate: vi.fn() },
} ) );

import { storefrontApi } from '../../../src/storefront/api';
import { readCookie, writeCookie } from '../../../src/storefront/cookies';
import { useShippingQuote } from '../../../src/storefront/useShippingQuote';

const COOKIE = 'hubgo_ship_pref';

const RATES = [
    { id: 'correios:sedex', cost: '30' },
    { id: 'correios:pac', cost: '15' },
];

/**
 * Promise whose settlement the test controls.
 *
 * @return {{ promise: Promise, resolve: Function, reject: Function }}
 */
function deferred() {
    let resolve;
    let reject;
    const promise = new Promise( ( res, rej ) => {
        resolve = res;
        reject = rej;
    } );

    return { promise, resolve, reject };
}

function readStored() {
    return JSON.parse( readCookie( COOKIE ) );
}

describe( 'useShippingQuote', () => {
    const config = { product: 3, quantity: 1, features: { preference: true } };

    beforeEach( () => {
        window.hubgo_front_params = {
            rest_url: 'https://shop.test/wp-json/hubgo/v1',
            preference: { name: COOKIE, days: 30, secure: false, enabled: true },
        };
        storefrontApi.calculate.mockReset();
    } );

    it( 'starts from the postcode and preference saved in the cookie', () => {
        writeCookie( COOKIE, JSON.stringify( { r: 'correios:pac', p: '01310-100', t: 1 } ), 30, false );

        const quote = useShippingQuote( config );

        expect( quote.postcode.value ).toBe( '01310100' );
        expect( quote.preferredId.value ).toBe( 'correios:pac' );
    } );

    it( 'ignores a corrupted cookie', () => {
        writeCookie( COOKIE, '{not json', 30, false );

        expect( useShippingQuote( config ).postcode.value ).toBe( '' );
    } );

    it( 'refuses an incomplete postcode without calling the API', async () => {
        const quote = useShippingQuote( config );

        await quote.calculate( '0131' );

        expect( quote.error.value ).toBe( 'Enter a valid postcode' );
        expect( storefrontApi.calculate ).not.toHaveBeenCalled();
    } );

    it( 'quotes the line on the page and adopts the preference the server resolved', async () => {
        document.body.innerHTML = '<form class="cart" data-product_id="3"><input class="qty" name="quantity" value="40"></form>';
        storefrontApi.calculate.mockResolvedValue( {
            rates: RATES,
            free_shipping: { threshold: 199 },
            context: { preferred_id: 'correios:sedex', address: { city: 'São Paulo' } },
        } );
        const events = vi.fn();
        document.addEventListener( 'hubgo:shipping_calculated', events );

        const quote = useShippingQuote( config );
        await quote.calculate( '01310-100' );

        expect( storefrontApi.calculate ).toHaveBeenCalledWith(
            { product: 3, variation_id: 0, qty: 40, postcode: '01310100' },
            expect.any( AbortSignal ),
        );
        expect( quote.rates.value ).toEqual( RATES );
        expect( quote.preferredId.value ).toBe( 'correios:sedex' );
        expect( quote.preferredRate.value.id ).toBe( 'correios:sedex' );
        expect( quote.address.value ).toMatchObject( { city: 'São Paulo', street: '', summary: '' } );
        expect( quote.loading.value ).toBe( false );
        expect( readStored().p ).toBe( '01310100' );
        expect( events ).toHaveBeenCalledTimes( 1 );

        document.removeEventListener( 'hubgo:shipping_calculated', events );
    } );

    it( 'a slow answer for an older postcode never overwrites a newer one', async () => {
        const first = deferred();
        const second = deferred();
        storefrontApi.calculate
            .mockImplementationOnce( ( payload, signal ) => {
                signal.addEventListener( 'abort', () => first.reject( Object.assign( new Error( 'aborted' ), { name: 'AbortError' } ) ) );

                return first.promise;
            } )
            .mockImplementationOnce( () => second.promise );

        const quote = useShippingQuote( config );
        const older = quote.calculate( '01310100' );
        const newer = quote.calculate( '20040002' );

        second.resolve( { rates: [ { id: 'rio', cost: '9' } ], context: {} } );
        await Promise.all( [ older, newer ] );

        expect( quote.postcode.value ).toBe( '20040002' );
        expect( quote.rates.value ).toEqual( [ { id: 'rio', cost: '9' } ] );
        expect( quote.error.value ).toBe( '' );
        expect( quote.loading.value ).toBe( false );
    } );

    it( 'a failed quote clears the rates and the old destination', async () => {
        storefrontApi.calculate
            .mockResolvedValueOnce( { rates: RATES, context: { address: { city: 'São Paulo' } } } )
            .mockRejectedValueOnce( new Error( 'CEP inválido' ) );

        const quote = useShippingQuote( config );
        await quote.calculate( '01310100' );
        await quote.calculate( '99999999' );

        expect( quote.rates.value ).toEqual( [] );
        expect( quote.address.value.city ).toBe( '' );
        expect( quote.error.value ).toBe( 'CEP inválido' );
        expect( quote.hasQuoted.value ).toBe( true );
    } );

    it( 'does not store a preference while the feature is off', () => {
        window.hubgo_front_params.preference.enabled = false;

        const quote = useShippingQuote( config );
        quote.selectMethod( 'correios:pac' );

        expect( quote.preferredId.value ).toBe( '' );
        expect( readCookie( COOKIE ) ).toBeNull();
    } );

    it( 'stores, announces and clears the preferred method', () => {
        const changed = vi.fn();
        document.addEventListener( 'hubgo:shipping_preference_changed', changed );

        const quote = useShippingQuote( config );
        quote.postcode.value = '01310100';
        quote.selectMethod( 'correios:pac' );

        expect( readStored() ).toMatchObject( { r: 'correios:pac', p: '01310100' } );

        quote.clearPreference();

        expect( readStored() ).toMatchObject( { r: '', p: '01310100' } );
        expect( changed ).toHaveBeenCalledTimes( 2 );

        document.removeEventListener( 'hubgo:shipping_preference_changed', changed );
    } );

    it( 'clearing the preference without a postcode deletes the cookie', () => {
        writeCookie( COOKIE, JSON.stringify( { r: 'x', p: '' } ), 30, false );

        useShippingQuote( config ).clearPreference();

        expect( readCookie( COOKIE ) ).toBeNull();
    } );

    it( 'refresh re-quotes only when the line on the page moved', async () => {
        document.body.innerHTML = '<form class="cart" data-product_id="3"><input class="qty" name="quantity" value="1"></form>';
        storefrontApi.calculate.mockResolvedValue( { rates: RATES, context: {} } );

        const quote = useShippingQuote( config );
        await quote.calculate( '01310100' );

        quote.refresh();
        expect( storefrontApi.calculate ).toHaveBeenCalledTimes( 1 );

        document.querySelector( 'input.qty' ).value = '5';
        quote.refresh();

        expect( quote.stale.value ).toBe( true );
        expect( storefrontApi.calculate ).toHaveBeenCalledTimes( 2 );
        expect( storefrontApi.calculate.mock.calls[1][0].qty ).toBe( 5 );
    } );

    it( 'resetPostcode brings the empty state back', async () => {
        storefrontApi.calculate.mockResolvedValue( { rates: RATES, context: {} } );

        const quote = useShippingQuote( config );
        await quote.calculate( '01310100' );
        quote.resetPostcode();

        expect( quote.postcode.value ).toBe( '' );
        expect( quote.rates.value ).toEqual( [] );
        expect( quote.hasQuoted.value ).toBe( false );
    } );
} );

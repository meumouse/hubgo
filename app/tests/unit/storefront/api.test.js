import { beforeEach, describe, expect, it, vi } from 'vitest';
import { storefrontApi } from '../../../src/storefront/api';

/**
 * Build a fetch Response-like object.
 *
 * @param {number} status HTTP status.
 * @param {*} body JSON body, or undefined for a non-JSON body.
 * @return {object}
 */
function reply( status, body ) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: () => ( undefined === body ? Promise.reject( new Error( 'not json' ) ) : Promise.resolve( body ) ),
    };
}

describe( 'storefrontApi', () => {
    let fetchMock;

    beforeEach( () => {
        window.hubgo_front_params = { rest_url: 'https://shop.test/wp-json/hubgo/v1/', nonce: 'n0nce' };
        fetchMock = vi.fn();
        vi.stubGlobal( 'fetch', fetchMock );
    } );

    it( 'posts the quote with the nonce', async () => {
        fetchMock.mockResolvedValue( reply( 200, { rates: [] } ) );

        const payload = await storefrontApi.calculate( { product: 1, qty: 2, postcode: '01310100' } );

        expect( payload ).toEqual( { rates: [] } );

        const [ url, options ] = fetchMock.mock.calls[0];
        expect( url ).toBe( 'https://shop.test/wp-json/hubgo/v1/shipping/calculate' );
        expect( options.method ).toBe( 'POST' );
        expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n0nce' );
        expect( JSON.parse( options.body ) ).toEqual( { product: 1, qty: 2, postcode: '01310100' } );
    } );

    it( 'drops empty query values', async () => {
        fetchMock.mockResolvedValue( reply( 200, { items: [] } ) );

        await storefrontApi.searchAddress( { q: 'Paulista', session: '', page: null } );

        expect( fetchMock.mock.calls[0][0] ).toBe( 'https://shop.test/wp-json/hubgo/v1/address/autocomplete?q=Paulista' );
    } );

    it( 'retries as a guest when WordPress rejects a stale nonce', async () => {
        fetchMock
            .mockResolvedValueOnce( reply( 403, { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' } ) )
            .mockResolvedValueOnce( reply( 200, { rates: [ { id: 'a' } ] } ) );

        const payload = await storefrontApi.calculate( { postcode: '01310100' } );

        expect( payload.rates ).toHaveLength( 1 );
        expect( fetchMock ).toHaveBeenCalledTimes( 2 );
        expect( fetchMock.mock.calls[1][1].headers ).not.toHaveProperty( 'X-WP-Nonce' );
    } );

    it( 'does not retry forever when the guest call is also rejected', async () => {
        fetchMock.mockResolvedValue( reply( 403, { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' } ) );

        await expect( storefrontApi.calculate( {} ) ).rejects.toThrow( 'Could not calculate shipping. Please try again.' );
        expect( fetchMock ).toHaveBeenCalledTimes( 2 );
    } );

    it( 'shows the message of a declared error to the shopper', async () => {
        fetchMock.mockResolvedValue( reply( 200, { status: 'error', message: 'CEP inválido' } ) );

        await expect( storefrontApi.calculate( {} ) ).rejects.toMatchObject( { message: 'CEP inválido', status: 200 } );
    } );

    it( 'hides infrastructure errors behind a generic message', async () => {
        fetchMock.mockResolvedValue( reply( 500, { code: 'internal_server_error', message: 'PHP Fatal error in /var/www…' } ) );

        await expect( storefrontApi.calculate( {} ) ).rejects.toThrow( 'Could not calculate shipping. Please try again.' );
    } );

    it( 'survives a body that is not JSON', async () => {
        fetchMock.mockResolvedValue( reply( 502 ) );

        await expect( storefrontApi.calculate( {} ) ).rejects.toMatchObject( { status: 502, payload: null } );
    } );

    it( 'fails without a REST root instead of calling a relative URL', async () => {
        window.hubgo_front_params = {};

        await expect( storefrontApi.calculate( {} ) ).rejects.toThrow();
        expect( fetchMock ).not.toHaveBeenCalled();
    } );
} );

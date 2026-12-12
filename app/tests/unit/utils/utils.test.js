import { beforeEach, describe, expect, it, vi } from 'vitest';
import { cloneValue, deepEqual } from '../../../src/utils/object';
import { delay, withMinimumDuration } from '../../../src/utils/async';
import { __, sprintf } from '../../../src/utils/i18n';
import { api, getBootstrapConfig } from '../../../src/utils/api';

describe( 'object helpers', () => {
    it( 'clones deeply', () => {
        const source = { a: [ 1, { b: 2 } ], c: { d: 'x' } };
        const copy = cloneValue( source );

        expect( copy ).toEqual( source );
        copy.a[1].b = 3;
        expect( source.a[1].b ).toBe( 2 );
    } );

    it( 'compares structurally, ignoring key order', () => {
        expect( deepEqual( { a: 1, b: [ 1, 2 ] }, { b: [ 1, 2 ], a: 1 } ) ).toBe( true );
        expect( deepEqual( { a: 1 }, { a: 1, b: undefined } ) ).toBe( false );
        expect( deepEqual( [ 1, 2 ], [ 2, 1 ] ) ).toBe( false );
        expect( deepEqual( { a: '1' }, { a: 1 } ) ).toBe( false );
        expect( deepEqual( null, {} ) ).toBe( false );
    } );
} );

describe( 'async helpers', () => {
    it( 'holds a fast promise open for the minimum duration', async () => {
        vi.useFakeTimers();

        let settled = false;
        const pending = withMinimumDuration( Promise.resolve( 'ok' ), 600 ).then( ( value ) => {
            settled = true;

            return value;
        } );

        await vi.advanceTimersByTimeAsync( 599 );
        expect( settled ).toBe( false );

        await vi.advanceTimersByTimeAsync( 1 );
        await expect( pending ).resolves.toBe( 'ok' );

        vi.useRealTimers();
    } );

    it( 'rejects immediately', async () => {
        vi.useFakeTimers();

        await expect( withMinimumDuration( Promise.reject( new Error( 'boom' ) ), 10000 ) ).rejects.toThrow( 'boom' );

        vi.useRealTimers();
    } );

    it( 'delay resolves', async () => {
        await expect( delay( 0 ) ).resolves.toBeUndefined();
    } );
} );

describe( 'i18n', () => {
    it( 'returns the source string without wp.i18n', () => {
        expect( __( 'Save' ) ).toBe( 'Save' );
        expect( sprintf( '%s items', 3 ) ).toBe( '%s items' );
    } );

    it( 'translates through wp.i18n in the hubgo domain', () => {
        window.wp = { i18n: { __: vi.fn( () => 'Salvar' ), sprintf: vi.fn( () => '3 itens' ) } };

        expect( __( 'Save' ) ).toBe( 'Salvar' );
        expect( window.wp.i18n.__ ).toHaveBeenCalledWith( 'Save', 'hubgo' );
        expect( sprintf( '%s items', 3 ) ).toBe( '3 itens' );
    } );
} );

describe( 'admin REST client', () => {
    let fetchMock;

    beforeEach( () => {
        window.hubgoBootstrapConfig = { restUrl: 'https://shop.test/wp-json/hubgo/v1/', nonce: 'abc' };
        fetchMock = vi.fn();
        vi.stubGlobal( 'fetch', fetchMock );
    } );

    it( 'reads the bootstrap config', () => {
        expect( getBootstrapConfig().nonce ).toBe( 'abc' );
    } );

    it( 'sends the nonce and JSON body', async () => {
        fetchMock.mockResolvedValue( { ok: true, status: 200, json: () => Promise.resolve( { saved: true } ) } );

        await expect( api.post( '/settings', { a: 1 } ) ).resolves.toEqual( { saved: true } );

        const [ url, options ] = fetchMock.mock.calls[0];
        expect( url ).toBe( 'https://shop.test/wp-json/hubgo/v1/settings' );
        expect( options ).toMatchObject( { method: 'POST', credentials: 'same-origin', body: '{"a":1}' } );
        expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'abc' );
    } );

    it( 'raises the server message with the status', async () => {
        fetchMock.mockResolvedValue( { ok: false, status: 403, json: () => Promise.resolve( { message: 'Sorry, you are not allowed' } ) } );

        await expect( api.del( 'tracking/1' ) ).rejects.toMatchObject( { message: 'Sorry, you are not allowed', status: 403 } );
    } );

    it( 'falls back to the HTTP status when the body is not JSON', async () => {
        fetchMock.mockResolvedValue( { ok: false, status: 500, json: () => Promise.reject( new Error( 'html' ) ) } );

        await expect( api.get( 'settings' ) ).rejects.toThrow( 'HTTP 500' );
    } );
} );

import { describe, expect, it, vi } from 'vitest';
import { deleteCookie, readCookie, writeCookie } from '../../../src/storefront/cookies';

describe( 'cookies', () => {
    it( 'round-trips an encoded JSON value', () => {
        const value = JSON.stringify( { r: 'correios:pac', p: '01310100', t: 1 } );

        writeCookie( 'hubgo_ship_pref', value, 30, false );

        expect( readCookie( 'hubgo_ship_pref' ) ).toBe( value );
    } );

    it( 'returns null for a missing cookie', () => {
        expect( readCookie( 'nope' ) ).toBeNull();
    } );

    it( 'does not match a cookie whose name only ends the same way', () => {
        document.cookie = 'xhubgo_ship_pref=other; path=/';

        expect( readCookie( 'hubgo_ship_pref' ) ).toBeNull();
    } );

    it( 'escapes regex characters in the name', () => {
        writeCookie( 'a.b', 'dot', 1, false );
        document.cookie = 'aXb=wrong; path=/';

        expect( readCookie( 'a.b' ) ).toBe( 'dot' );
    } );

    it( 'returns null for a value that is not valid URI encoding', () => {
        document.cookie = 'broken=%E0%A4%A; path=/';

        expect( readCookie( 'broken' ) ).toBeNull();
    } );

    it( 'deletes a cookie', () => {
        writeCookie( 'gone', '1', 1, false );
        deleteCookie( 'gone' );

        expect( readCookie( 'gone' ) ).toBeNull();
    } );

    it( 'writes the attributes PHP relies on at checkout', () => {
        const set = vi.spyOn( Document.prototype, 'cookie', 'set' );

        writeCookie( 'hubgo_ship_pref', 'v', 0, true );

        const written = set.mock.calls[0][0];
        expect( written ).toMatch( /^hubgo_ship_pref=v; expires=.+; path=\/; SameSite=Lax; Secure$/ );

        // A lifetime below one day is raised to one day.
        const expires = Date.parse( written.match( /expires=([^;]+)/ )[1] );
        expect( expires - Date.now() ).toBeGreaterThan( 86400000 - 5000 );
    } );
} );

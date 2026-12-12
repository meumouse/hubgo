/**
 * Global test setup: every test starts without the globals WordPress would
 * inject (`wp.i18n`, the bootstrap configs) and with an empty cookie jar.
 *
 * @since 3.4.0
 */
import { afterEach } from 'vitest';

afterEach( () => {
    delete window.wp;
    delete window.hubgoBootstrapConfig;
    delete window.hubgo_front_params;
    delete window.jQuery;

    document.cookie.split( ';' ).forEach( ( cookie ) => {
        const name = cookie.split( '=' )[0].trim();

        if ( name ) {
            document.cookie = `${ name }=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
        }
    } );

    document.body.innerHTML = '';
    document.body.className = '';
} );

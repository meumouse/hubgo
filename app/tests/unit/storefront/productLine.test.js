import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { lineSignature, readProductLine, resolveScope, watchProductLine } from '../../../src/storefront/productLine';

/**
 * Add-to-cart form markup, as WooCommerce prints it.
 *
 * @param {object} options Form options.
 * @return {string}
 */
function form( { product = 0, dataProduct = 0, qty = 1, variation = null } = {} ) {
    return `
        <form class="cart" ${ dataProduct ? `data-product_id="${ dataProduct }"` : '' }>
            <input type="number" class="qty" name="quantity" value="${ qty }">
            ${ null !== variation ? `<input type="hidden" name="variation_id" value="${ variation }">` : '' }
            ${ product ? `<button name="add-to-cart" value="${ product }">Buy</button>` : '' }
        </form>`;
}

describe( 'resolveScope', () => {
    it( 'reads the whole document when the page has no standard form', () => {
        expect( resolveScope( { product: 5 } ) ).toBe( document );
    } );

    it( 'picks the form selling the widget product', () => {
        document.body.innerHTML = form( { product: 1 } ) + form( { dataProduct: 2 } );

        expect( resolveScope( { product: 2 } ) ).toBe( document.querySelectorAll( 'form.cart' )[1] );
    } );

    it( 'uses the only form of a single product page even without an id', () => {
        document.body.className = 'single-product';
        document.body.innerHTML = form();

        expect( resolveScope( { product: 9 } ) ).toBe( document.querySelector( 'form.cart' ) );
    } );

    it( 'never borrows another product form elsewhere', () => {
        document.body.innerHTML = form( { product: 1 } );

        expect( resolveScope( { product: 9 } ) ).toBeNull();
    } );
} );

describe( 'readProductLine', () => {
    it( 'reads quantity and variation from the matching form', () => {
        document.body.innerHTML = form( { dataProduct: 3, qty: 40, variation: 31 } );

        expect( readProductLine( { product: 3 } ) ).toEqual( { product: 3, variation_id: 31, qty: 40 } );
    } );

    it( 'falls back to the configured quantity, never below one', () => {
        document.body.innerHTML = form( { product: 3, qty: 0 } );

        expect( readProductLine( { product: 3, quantity: 4 } ).qty ).toBe( 4 );
        expect( readProductLine( { product: 3, quantity: -2 } ).qty ).toBe( 1 );
    } );

    it( 'quotes the widget product with defaults when the page sells something else', () => {
        document.body.innerHTML = form( { product: 1, qty: 40 } );

        expect( readProductLine( { product: 9, quantity: 2 } ) ).toEqual( { product: 9, variation_id: 0, qty: 2 } );
    } );

    it( 'reads the product from the add-to-cart button when the config has none', () => {
        document.body.innerHTML = form( { product: 77 } );

        expect( readProductLine( {} ).product ).toBe( 77 );
    } );

    it( 'collapses a line into a signature', () => {
        expect( lineSignature( { product: 1, variation_id: 2, qty: 3 } ) ).toBe( '1:2:3' );
    } );
} );

describe( 'watchProductLine', () => {
    beforeEach( () => {
        vi.useFakeTimers();
    } );

    afterEach( () => {
        vi.useRealTimers();
    } );

    it( 'reports a changed quantity once, after the debounce', () => {
        document.body.innerHTML = form( { product: 3, qty: 1 } );
        const onChange = vi.fn();
        const unwatch = watchProductLine( { product: 3 }, onChange );
        const qty = document.querySelector( 'input.qty' );

        qty.value = '4';
        qty.dispatchEvent( new Event( 'input', { bubbles: true } ) );
        qty.value = '40';
        qty.dispatchEvent( new Event( 'input', { bubbles: true } ) );
        qty.dispatchEvent( new Event( 'change', { bubbles: true } ) );

        vi.advanceTimersByTime( 599 );
        expect( onChange ).not.toHaveBeenCalled();

        vi.advanceTimersByTime( 1 );
        expect( onChange ).toHaveBeenCalledTimes( 1 );
        expect( onChange ).toHaveBeenCalledWith( { product: 3, variation_id: 0, qty: 40 } );

        unwatch();
    } );

    it( 'stays quiet when the line did not move, and after unsubscribing', () => {
        document.body.innerHTML = form( { product: 3, qty: 2 } );
        const onChange = vi.fn();
        const unwatch = watchProductLine( { product: 3 }, onChange );
        const qty = document.querySelector( 'input.qty' );

        qty.dispatchEvent( new Event( 'change', { bubbles: true } ) );
        vi.advanceTimersByTime( 1000 );
        expect( onChange ).not.toHaveBeenCalled();

        unwatch();
        qty.value = '9';
        qty.dispatchEvent( new Event( 'change', { bubbles: true } ) );
        vi.advanceTimersByTime( 1000 );
        expect( onChange ).not.toHaveBeenCalled();
    } );
} );

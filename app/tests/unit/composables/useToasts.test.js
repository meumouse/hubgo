import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { mount } from '@vue/test-utils';
import { TOAST_DURATION, useToasts } from '../../../src/composables/useToasts';

/**
 * Mount a component that exposes the toast stack.
 *
 * @return {{ wrapper: object, stack: object }}
 */
function mountStack() {
    let stack;

    const wrapper = mount( defineComponent( {
        setup() {
            stack = useToasts();

            return () => h( 'div' );
        },
    } ) );

    return { wrapper, stack };
}

describe( 'useToasts', () => {
    beforeEach( () => {
        vi.useFakeTimers();
    } );

    afterEach( () => {
        vi.useRealTimers();
    } );

    it( 'pushes a toast and removes it after the duration', () => {
        const { stack } = mountStack();

        stack.toast( 'Saved', 'success' );

        expect( stack.toasts.value ).toEqual( [ { id: 1, title: 'HubGo', message: 'Saved', tone: 'success' } ] );

        vi.advanceTimersByTime( TOAST_DURATION );
        expect( stack.toasts.value ).toEqual( [] );
    } );

    it( 'dismisses one toast without touching the others', () => {
        const { stack } = mountStack();

        stack.toast( 'one' );
        stack.toast( 'two' );
        stack.dismissToast( 1 );

        expect( stack.toasts.value.map( ( toast ) => toast.message ) ).toEqual( [ 'two' ] );
    } );

    it( 'clears pending timers on unmount', () => {
        const { wrapper, stack } = mountStack();

        stack.toast( 'late' );
        wrapper.unmount();

        expect( vi.getTimerCount() ).toBe( 0 );
    } );
} );

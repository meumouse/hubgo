import { describe, expect, it } from 'vitest';
import {
    getRegisteredFieldComponents,
    registerFieldComponent,
    resolveFieldComponent,
} from '../../../src/components/fields/fieldRegistry';
import SelectField from '../../../src/components/fields/SelectField.vue';
import ColorField from '../../../src/components/fields/ColorField.vue';
import ToggleSwitch from '../../../src/components/toggles/ToggleSwitch.vue';

describe( 'fieldRegistry', () => {
    it( 'registers every built-in field type', () => {
        expect( getRegisteredFieldComponents() ).toEqual( expect.arrayContaining( [
            'toggle', 'text', 'textarea', 'select', 'color', 'colorpicker', 'number', 'range', 'dimension', 'password',
        ] ) );
    } );

    it( 'normalizes the names it is asked for', () => {
        expect( resolveFieldComponent( { type: ' Color_Picker ' } ) ).toBe( ColorField );
        expect( resolveFieldComponent( { type: 'color-picker' } ) ).toBe( ColorField );
    } );

    it( 'prefers the explicit component over the type', () => {
        expect( resolveFieldComponent( { component: 'toggle', type: 'select' } ) ).toBe( ToggleSwitch );
        expect( resolveFieldComponent( { component: 'unknown', type: 'select' } ) ).toBe( SelectField );
    } );

    it( 'returns null for unknown or invalid definitions', () => {
        expect( resolveFieldComponent( { type: 'map' } ) ).toBeNull();
        expect( resolveFieldComponent( null ) ).toBeNull();
        expect( resolveFieldComponent( 'select' ) ).toBeNull();
    } );

    it( 'lets third parties register and override through window.HubgoFieldComponents', () => {
        const Custom = { name: 'CustomField' };

        expect( window.HubgoFieldComponents.ready ).toBe( true );

        window.HubgoFieldComponents.register( 'Map Picker', Custom );

        expect( resolveFieldComponent( { type: 'map-picker' } ) ).toBe( Custom );
        expect( window.HubgoFieldComponents.list() ).toContain( 'mappicker' );

        registerFieldComponent( '', Custom );
        registerFieldComponent( 'nothing', null );
        expect( getRegisteredFieldComponents() ).not.toContain( 'nothing' );
    } );
} );

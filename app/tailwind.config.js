/**
 * A palette colour read from the channel token `main.css` declares for it.
 *
 * Every themable colour is a `--hubgo-rgb-*` custom property holding bare RGB
 * channels ("248 250 252"), so the opacity modifier keeps working
 * (`bg-panel/90`) and the dark scheme is a token swap in `main.css` rather than
 * a `dark:` class on every component.
 *
 * @since 3.4.0
 * @param {string} name Token name, without the `--hubgo-rgb-` prefix.
 * @return {string} Colour value with Tailwind's alpha placeholder.
 */
const token = ( name ) => `rgb(var(--hubgo-rgb-${ name }) / <alpha-value>)`;

/**
 * A full 50–950 scale whose every step is a channel token.
 *
 * A family listed here replaces Tailwind's built-in one, so every step is
 * declared even when no component uses it yet: an undeclared step would not
 * generate a class, and would fail silently.
 *
 * @since 3.4.0
 * @param {string} family Palette family, e.g. `slate`.
 * @return {Object} Step → colour value map.
 */
const scale = ( family ) => Object.fromEntries(
    [ 50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950 ].map( ( step ) => [ step, token( `${ family }-${ step }` ) ] )
);

/** @type {import('tailwindcss').Config} */
export default {
    // Scope every utility under the app root so it never leaks into wp-admin.
    // A class (not the mount id) so teleported roots — modals, toasts, select
    // dropdowns rendered into <body> — can opt in by carrying `.hubgo-app` too.
    important: '.hubgo-app',
    // Admin themes such as Flexify Dashboard put `.dark` on <html> and <body>.
    // The palette already follows it through the tokens; the variant is only
    // for the rare place where one step plays two roles (see BaseButton).
    darkMode: 'selector',
    content: [
        './src/**/*.{vue,js}',
        '../admin/src/Views/**/*.php',
    ],
    // Disable preflight: we do not want Tailwind's global reset to touch wp-admin.
    corePlugins: {
        preflight: false,
    },
    theme: {
        extend: {
            colors: {
                // Brand scale anchored on the HubGo primary (#008aff at 700, the
                // shade used for solid fills, active tabs and primary buttons).
                // `DEFAULT` and `0` are fixed: they are fills and the text on fills.
                primary: {
                    DEFAULT: '#008aff',
                    0: '#ffffff',
                    ...scale( 'primary' ),
                },
                // Neutral chrome used by page backgrounds, muted labels and eyebrows.
                shell: Object.fromEntries(
                    [ 50, 100, 200, 300, 400, 500, 600, 700, 800, 900 ].map( ( step ) => [ step, token( `shell-${ step }` ) ] )
                ),
                // Tailwind's own families, re-pointed at tokens so they follow the scheme.
                slate: scale( 'slate' ),
                rose: scale( 'rose' ),
                amber: scale( 'amber' ),
                emerald: scale( 'emerald' ),
                sky: scale( 'sky' ),
                ink: token( 'ink' ),
                // Status fills and the text on them (white, or `dark` on `warning`) read
                // the same in both schemes, so they stay fixed.
                success: '#22c55e',
                danger: '#ef4444',
                warning: '#ffba08',
                info: '#0ea5e9',
                dark: '#232323',
                // The surface a card or a field sits on. Use it, not `white`, for
                // backgrounds: `white` stays white, because it is the text on fills.
                panel: token( 'panel' ),
                muted: token( 'muted' ),
            },
            boxShadow: {
                soft: '0 18px 50px rgba(16, 32, 51, 0.12)',
            },
            borderRadius: {
                '2xl': '1.25rem',
            },
        },
    },
    plugins: [],
};

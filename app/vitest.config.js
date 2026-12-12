/**
 * Vitest configuration of the HubGo app.
 *
 * Kept apart from `vite.config.js` so the release build reads exactly the
 * config it always did; the shared parts (the Vue plugin) are merged in.
 *
 * @since 3.4.0
 */
import { defineConfig, mergeConfig } from 'vitest/config';
import viteConfig from './vite.config.js';

export default mergeConfig( viteConfig, defineConfig( {
    test: {
        environment: 'jsdom',
        include: [ 'tests/**/*.test.js' ],
        setupFiles: [ 'tests/setup.js' ],
        restoreMocks: true,
        unstubGlobals: true,
        // @boxicons/vue is a barrel of ~2000 icon modules. Pre-bundling it once
        // with esbuild keeps a run in seconds instead of transforming every
        // icon file (and warning about each one's missing sourcemap).
        deps: {
            optimizer: {
                web: {
                    enabled: true,
                    include: [ '@boxicons/vue' ],
                },
            },
        },
    },
} ) );

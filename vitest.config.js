import { defineConfig } from 'vitest/config';

// Separate from vite.config.js on purpose: that one exists to be handed to the
// laravel-vite-plugin, whose job is emitting a manifest for Blade's vite
// directive. A test run wants none of that, and vitest prefers this file when
// both are present.
export default defineConfig({
    test: {
        // The modules under test are DOM machinery — events, focus, classes.
        environment: 'jsdom',
        include: ['resources/js/**/*.test.js', 'tests/js/**/*.test.js'],
    },
});

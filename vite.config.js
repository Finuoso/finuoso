import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.scss', 'resources/js/app.js', 'resources/js/guest.js'],
            refresh: true,
        }),
    ],
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        // Vite ≥6 only allows localhost origins by default; without this, browsers on
        // other machines load the CSS but CORS-block every JS module (dead dropdowns etc.)
        cors: true,
        hmr: {
            host: process.env.VITE_HMR_HOST ?? 'localhost',
        },
        watch: {
            // Every parallel git worktree under .claude/worktrees carries its own copied
            // vendor/ tree; without this, Vite watches all of them on top of the main
            // checkout's own and blows past the OS file-watcher limit (ENOSPC), crashing
            // the dev server outright and silently falling back to a stale public/build.
            ignored: ['**/storage/framework/views/**', '**/.claude/worktrees/**'],
        },
    },
});

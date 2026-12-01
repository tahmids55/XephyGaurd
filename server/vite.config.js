import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// No external font/CDN requests: the dashboard must work on an isolated lab LAN.
export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/lms/editor.js',
            'resources/js/lms/live.js'], refresh: true }),
        tailwindcss(),
    ],
    // Monaco (the code exam editor) is one ~3 MB chunk, loaded only by the exam page and cached on the lab PCs.
    build: { chunkSizeWarningLimit: 4000 },
    server: { watch: { ignored: ['**/storage/framework/views/**'] } },
});

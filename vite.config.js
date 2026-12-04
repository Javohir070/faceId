import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

// React va Inertia kam o‘zgaradi: alohida `vendor` bo‘lagi har deploydan keyin brauzer keshida qoladi.
// Aks holda ular app.jsx bo‘lagida turadi va istalgan sahifa o‘zgarsa hammasi qayta yuklanadi.
const VENDOR_PACKAGES = ['react', 'react-dom', 'scheduler', '@inertiajs', 'laravel-precognition', 'es-toolkit'];

function vendorChunk(id) {
    const match = id.match(/node_modules[\\/]((?:@[^\\/]+[\\/])?[^\\/]+)/);

    if (!match) {
        return undefined;
    }

    const name = match[1].replace('\\', '/');

    return VENDOR_PACKAGES.some((pkg) => name === pkg || name.startsWith(`${pkg}/`)) ? 'vendor' : undefined;
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.jsx'],
            refresh: true,
        }),
        react(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks: vendorChunk,
            },
        },
    },
});

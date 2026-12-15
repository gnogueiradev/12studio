import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vitest/config';

// Os testes do que corre no browser (npm test). Uma config a parte da do
// vite.config.ts: sem o laravel, o inertia nem o wayfinder, que so servem o
// build. Os testes vivem em resources/js/test, fora de pages/, para o plugin
// do Inertia nunca os tomar por paginas.
export default defineConfig({
    plugins: [react()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'jsdom',
        include: ['resources/js/test/**/*.test.{ts,tsx}'],
        setupFiles: ['resources/js/test/setup.ts'],
    },
});

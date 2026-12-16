import { defineConfig } from 'vitest/config';

// Front-end unit tests run in jsdom; the PHP side has Pest (#225).
export default defineConfig({
    test: {
        environment: 'jsdom',
        include: ['resources/ts/**/*.test.ts', 'modules/*/resources/ts/**/*.test.ts'],
    },
});

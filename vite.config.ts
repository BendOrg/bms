import { existsSync, readdirSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// Each module's own scripts (#145): every .ts file directly in modules/<Name>/resources/ts/ is an entry of its
// own, loaded only by the pages that ask for it (@push('scripts') @vite('modules/<Name>/resources/ts/<entry>.ts')
// @endpush). Helpers an entry imports go in a subfolder; *.test.ts files are Vitest's.
function moduleEntries(): string[] {
    return readdirSync('modules').flatMap((module) => {
        const dir = `modules/${module}/resources/ts`;
        return existsSync(dir)
            ? readdirSync(dir)
                  .filter((file) => file.endsWith('.ts') && !file.endsWith('.test.ts') && !file.endsWith('.d.ts'))
                  .map((file) => `${dir}/${file}`)
            : [];
    });
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/ts/app.ts', ...moduleEntries()],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

import js from '@eslint/js';
import prettier from 'eslint-config-prettier';
import globals from 'globals';
import { defineConfig } from 'eslint/config';
import tseslint from 'typescript-eslint';

// Lints the front end's TypeScript. Layout is Prettier's job (.prettierrc.json), so the
// style rules are switched off by eslint-config-prettier (#225).
export default defineConfig(
    { ignores: ['public/**', 'vendor/**', 'node_modules/**', 'storage/**', 'For Carsten/**'] },
    {
        files: ['resources/ts/**/*.ts', 'modules/*/resources/ts/**/*.ts', '*.config.ts'],
        extends: [js.configs.recommended, tseslint.configs.recommendedTypeChecked, prettier],
        languageOptions: {
            globals: globals.browser,
            parserOptions: { projectService: true },
        },
    },
);

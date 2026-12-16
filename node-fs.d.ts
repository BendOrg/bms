// The two node:fs functions vite.config.ts uses to find the modules' script entries (#145), typed here so the
// project needs no @types/node for them.
declare module 'node:fs' {
    export function existsSync(path: string): boolean;
    export function readdirSync(path: string): string[];
}

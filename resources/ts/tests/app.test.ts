import { beforeAll, describe, expect, it } from 'vitest';
import type htmxType from 'htmx.org';

// app.ts wires its listeners on load, so the layout's busy bar and alert region are set up first (#213, #333).
const page = `
    <div id="htmx-busy" hidden></div>
    <div id="htmx-problem" role="alert"></div>
`;

let htmx: typeof htmxType;

function problem(): string {
    return document.getElementById('htmx-problem')?.textContent ?? '';
}

function busy(): boolean {
    return !(document.getElementById('htmx-busy') as HTMLElement).hidden;
}

function fire(name: string, detail: object = {}): void {
    document.body.dispatchEvent(new CustomEvent(name, { detail }));
}

beforeAll(async () => {
    document.body.innerHTML = page;
    await import('../app');
    htmx = window.htmx;
});

describe('htmx requests', () => {
    it('gives up on a request after a time, so a hung one can say so', () => {
        expect(htmx.config.timeout).toBeGreaterThan(0);
        expect(htmx.config.timeout).toBeLessThanOrEqual(30000);
    });

    it('shows the busy bar while a request is on its way', () => {
        fire('htmx:beforeRequest');
        expect(busy()).toBe(true);
        fire('htmx:afterRequest', { successful: true });
        expect(busy()).toBe(false);
    });

    it('says so when a request takes too long', () => {
        fire('htmx:timeout');
        expect(problem()).toContain('took too long');
    });

    it('says so when BMS cannot be reached', () => {
        fire('htmx:sendError');
        expect(problem()).toContain('could not be reached');
    });

    it('explains a refused request by its status', () => {
        fire('htmx:responseError', { xhr: { status: 403 } });
        expect(problem()).toContain('You may not do that');
        fire('htmx:responseError', { xhr: { status: 500 } });
        expect(problem()).toContain('Something went wrong');
    });

    it('closes the message when asked, and clears it after a request that worked', () => {
        fire('htmx:timeout');
        document.querySelector<HTMLButtonElement>('#htmx-problem button')?.click();
        expect(problem()).toBe('');
        fire('htmx:sendError');
        fire('htmx:afterRequest', { successful: true });
        expect(problem()).toBe('');
    });
});

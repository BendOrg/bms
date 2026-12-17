import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type htmxType from 'htmx.org';

// app.ts wires its listeners on load, so the layout's busy bar and alert region are set up first (#213, #333).
const page = `
    <div id="htmx-busy" hidden></div>
    <div id="htmx-problem" role="alert"></div>
    <section id="panel"><button type="button">Save</button></section>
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
    document.head.innerHTML = '<meta name="csrf-token" content="made-up-token">';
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

describe('more htmx requests', () => {
    afterEach(() => {
        fire('htmx:afterRequest', { successful: true });
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it("sends the page's CSRF token with every request", () => {
        const detail = { headers: {} as Record<string, string> };
        fire('htmx:configRequest', detail);
        expect(detail.headers['X-CSRF-TOKEN']).toBe('made-up-token');
    });

    it('keeps the busy bar up until the last of several requests is back', () => {
        fire('htmx:beforeRequest');
        fire('htmx:beforeRequest');
        fire('htmx:afterRequest', { successful: true });
        expect(busy()).toBe(true);
        fire('htmx:afterRequest', { successful: true });
        expect(busy()).toBe(false);
        // A stray answer does not leave the count below nought, so the next request still shows the bar.
        fire('htmx:afterRequest', { successful: true });
        fire('htmx:beforeRequest');
        expect(busy()).toBe(true);
    });

    it.each([
        [404, 'no longer there'],
        [409, 'something may have changed'],
        [422, 'something may have changed'],
        [429, 'Too many tries'],
    ])('explains status %i', (status, text) => {
        fire('htmx:responseError', { xhr: { status } });
        expect(problem()).toContain(text);
    });

    it.each([401, 419])('loads the page again when the log-in or the page has expired (%i)', (status) => {
        const reload = vi.fn();
        vi.stubGlobal('location', { ...window.location, reload });
        fire('htmx:responseError', { xhr: { status } });
        expect(reload).toHaveBeenCalledOnce();
        expect(problem()).toBe('');
    });

    it('keeps the message after a request that failed', () => {
        fire('htmx:sendError');
        fire('htmx:afterRequest', { successful: false });
        expect(problem()).toContain('could not be reached');
    });

    it('shows one message at a time', () => {
        fire('htmx:sendError');
        fire('htmx:timeout');
        expect(document.querySelectorAll('#htmx-problem p')).toHaveLength(1);
        expect(problem()).toContain('took too long');
    });

    it('falls back to an alert on a page without the shared message region', () => {
        const region = document.getElementById('htmx-problem')!;
        region.remove();
        const alert = vi.spyOn(window, 'alert').mockImplementation(() => undefined);
        try {
            fire('htmx:timeout');
            expect(alert).toHaveBeenCalledWith(expect.stringContaining('took too long'));
        } finally {
            document.body.prepend(region);
        }
    });
});

describe('focus after a swap', () => {
    it('moves to the problem shown in the new content', () => {
        const panel = document.getElementById('panel')!;
        fire('htmx:beforeSwap', { target: panel });
        panel.innerHTML = '<p role="alert" tabindex="-1">Enter the hours.</p>';
        fire('htmx:afterSettle');
        expect(document.activeElement?.textContent).toBe('Enter the hours.');
    });

    it('moves to the new content when focus was lost with the old', () => {
        const panel = document.getElementById('panel')!;
        (document.activeElement as HTMLElement | null)?.blur();
        fire('htmx:beforeSwap', { target: panel });
        panel.innerHTML = '<p>Saved.</p>';
        fire('htmx:afterSettle');
        expect(document.activeElement).toBe(panel);
    });

    it('leaves focus where it is when it was not lost', () => {
        const panel = document.getElementById('panel')!;
        panel.innerHTML = '<button type="button">Again</button>';
        const button = panel.querySelector('button')!;
        button.focus();
        fire('htmx:beforeSwap', { target: panel });
        fire('htmx:afterSettle');
        expect(document.activeElement).toBe(button);
    });
});

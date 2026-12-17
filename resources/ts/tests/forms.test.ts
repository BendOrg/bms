import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const page = `
    <form id="once" action="/hours" method="post" data-submit-once>
        <button type="submit" name="action" value="save">Save</button>
        <button>Save and add another</button>
        <button type="button">Cancel</button>
    </form>
    <form id="plain" action="/search" method="get"><button>Search</button></form>
`;

function form(id: string): HTMLFormElement {
    return document.getElementById(id) as HTMLFormElement;
}

function buttons(id: string): HTMLButtonElement[] {
    return Array.from(form(id).querySelectorAll('button'));
}

// Sends the form as a click or Enter does, and says whether the browser would go ahead. The test's own
// listener stops jsdom from navigating, after forms.ts has had its say.
function send(id: string): boolean {
    const event = new Event('submit', { bubbles: true, cancelable: true });
    let wentAhead = false;
    document.addEventListener(
        'submit',
        (e) => {
            wentAhead = !e.defaultPrevented;
            e.preventDefault();
        },
        { once: true },
    );
    form(id).dispatchEvent(event);
    return wentAhead;
}

function comeBackFromHistory(): void {
    window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
}

beforeAll(async () => {
    await import('../forms');
});

beforeEach(() => {
    vi.useFakeTimers();
    document.body.innerHTML = page;
});

describe('a form sent once', () => {
    it('goes the first time, keeping the clicked button usable until the form has gone', () => {
        expect(send('once')).toBe(true);
        expect(buttons('once').some((b) => b.disabled)).toBe(false);

        vi.runAllTimers();
        const [save, another, cancel] = buttons('once');
        expect(save?.disabled).toBe(true);
        expect(another?.disabled).toBe(true);
        expect(cancel?.disabled).toBe(false);
    });

    it('ignores a second send while the first is on its way', () => {
        send('once');
        expect(send('once')).toBe(false);
    });

    it('is not marked as sent when another script stopped it', () => {
        form('once').addEventListener('submit', (e) => e.preventDefault(), { once: true });
        send('once');
        vi.runAllTimers();
        expect(buttons('once').some((b) => b.disabled)).toBe(false);
        expect(send('once')).toBe(true);
    });

    it('can be sent again after coming back to the page from the browser history', () => {
        send('once');
        vi.runAllTimers();
        comeBackFromHistory();

        expect(buttons('once').some((b) => b.disabled)).toBe(false);
        expect(send('once')).toBe(true);
    });

    it('stays sent on an ordinary page load', () => {
        send('once');
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false }));
        expect(send('once')).toBe(false);
    });
});

describe('an ordinary form', () => {
    it('may be sent as often as the person likes', () => {
        expect(send('plain')).toBe(true);
        expect(send('plain')).toBe(true);
        vi.runAllTimers();
        expect(buttons('plain')[0]?.disabled).toBe(false);
    });
});

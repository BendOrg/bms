import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

// sections.ts wires its listeners when it is loaded, so the page is set up first and the module loaded once.
const page = `
    <button type="button" data-sections-toggle>Open all</button>
    <details data-section id="garden">
        <summary>Garden</summary>
        <p id="compost">Compost</p>
        <details id="orchard">
            <summary>Orchard</summary>
            <p id="pruning">Pruning</p>
        </details>
        <form action="/hours" method="post"><button>Save</button></form>
        <form action="/hours/2" method="post" hx-post="/hours/2"><button>Save</button></form>
    </details>
    <details data-section>
        <summary>Kitchen</summary>
    </details>
`;

function sections(): HTMLDetailsElement[] {
    return Array.from(document.querySelectorAll<HTMLDetailsElement>('details[data-section]'));
}

function toggleButton(): HTMLButtonElement {
    const button = document.querySelector<HTMLButtonElement>('button[data-sections-toggle]');
    if (!button) {
        throw new Error('The page has no toggle button.');
    }
    return button;
}

beforeAll(async () => {
    Element.prototype.scrollIntoView = vi.fn();
    document.body.innerHTML = page;
    await import('../sections');
});

beforeEach(() => {
    sections().forEach((s) => {
        s.open = false;
    });
    sessionStorage.clear();
});

describe('the Open all toggle', () => {
    it('opens every section, then closes them again', () => {
        toggleButton().click();
        expect(sections().every((s) => s.open)).toBe(true);
        expect(toggleButton().textContent).toBe('Close all');

        toggleButton().click();
        expect(sections().some((s) => s.open)).toBe(false);
        expect(toggleButton().textContent).toBe('Open all');
    });

    it('opens the rest when only some are open', () => {
        sections()[0]!.open = true;
        toggleButton().click();
        expect(sections().every((s) => s.open)).toBe(true);
    });
});

describe('a link to an element inside a section', () => {
    it('opens the section that holds it', () => {
        window.location.hash = '#compost';
        window.dispatchEvent(new HashChangeEvent('hashchange'));
        expect(sections()[0]!.open).toBe(true);
        expect(sections()[1]!.open).toBe(false);
        window.location.hash = '';
    });

    it('opens every fold between the section and the element', () => {
        (document.getElementById('orchard') as HTMLDetailsElement).open = false;
        window.location.hash = '#pruning';
        window.dispatchEvent(new HashChangeEvent('hashchange'));
        expect(sections()[0]!.open).toBe(true);
        expect((document.getElementById('orchard') as HTMLDetailsElement).open).toBe(true);
        window.location.hash = '';
    });
});

describe('sending a form inside a section', () => {
    function send(form: HTMLFormElement): void {
        // Only the capture listener is wanted: stop the event before jsdom tries to navigate.
        form.addEventListener('submit', (event) => event.preventDefault(), { once: true });
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    }

    it('remembers the section and the form to come back to', () => {
        const form = document.querySelector<HTMLFormElement>('form[action="/hours"]')!;
        send(form);

        const spot = JSON.parse(sessionStorage.getItem('bms.return-to-form') ?? 'null') as Record<string, unknown>;
        expect(spot).toMatchObject({ path: '/', section: '#garden', action: '/hours', form: 0 });
        expect(typeof spot['at']).toBe('number');
    });

    it('remembers nothing for an htmx form, which does not reload the page', () => {
        const form = document.querySelector<HTMLFormElement>('form[hx-post]')!;
        send(form);

        expect(sessionStorage.getItem('bms.return-to-form')).toBeNull();
    });
});

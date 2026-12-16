import { beforeEach, describe, expect, it, vi } from 'vitest';

// When the page comes back after a form was sent, sections.ts opens the section (and any fold) around
// that form. This happens as the module loads, so each test loads it afresh.
const page = `
    <details data-section id="garden">
        <summary>Garden</summary>
        <details id="fold">
            <summary>More</summary>
            <form action="/hours" method="post"><button>Save</button></form>
        </details>
    </details>
`;

function spot(overrides: Record<string, unknown> = {}): string {
    return JSON.stringify({ path: '/', section: '#garden', action: '/hours', form: 0, at: Date.now(), ...overrides });
}

async function loadWith(saved: string | null): Promise<void> {
    document.body.innerHTML = page;
    sessionStorage.clear();
    if (saved !== null) {
        sessionStorage.setItem('bms.return-to-form', saved);
    }
    vi.resetModules();
    await import('../sections');
}

function isOpen(id: string): boolean {
    return (document.getElementById(id) as HTMLDetailsElement).open;
}

const scrollIntoView = vi.fn();

beforeEach(() => {
    scrollIntoView.mockClear();
    Element.prototype.scrollIntoView = scrollIntoView;
});

describe('coming back to a sent form', () => {
    it('opens the section and the fold around the form, and forgets the spot', async () => {
        await loadWith(spot());

        expect(isOpen('garden')).toBe(true);
        expect(isOpen('fold')).toBe(true);
        expect(scrollIntoView).toHaveBeenCalled();
        expect(sessionStorage.getItem('bms.return-to-form')).toBeNull();
    });

    it('ignores a spot older than a minute', async () => {
        await loadWith(spot({ at: Date.now() - 61_000 }));

        expect(isOpen('garden')).toBe(false);
    });

    it('ignores a spot saved on another page', async () => {
        await loadWith(spot({ path: '/elsewhere' }));

        expect(isOpen('garden')).toBe(false);
    });

    it('ignores a spot that is not what it should be', async () => {
        await loadWith('{"path": "/", "section": 3}');
        expect(isOpen('garden')).toBe(false);

        await loadWith('not json');
        expect(isOpen('garden')).toBe(false);
    });

    it('falls back to the section when the form is gone', async () => {
        await loadWith(spot({ action: '/hours/9', form: 5 }));

        expect(isOpen('garden')).toBe(true);
        expect(isOpen('fold')).toBe(false);
    });
});

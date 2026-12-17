import { beforeAll, beforeEach, describe, expect, it } from 'vitest';

// menu.ts finds the phone menu's toggle when it is loaded, so the page is set up first and the module loaded once.
const page = `
    <nav>
        <a href="#site-nav" data-nav-toggle aria-controls="site-nav">Menu</a>
        <div id="site-nav">
            <details data-menu id="people">
                <summary>People</summary>
                <div data-menu-panel><a href="/register" id="register">Register</a></div>
            </details>
            <details data-menu id="hours">
                <summary>Work hours</summary>
                <div data-menu-panel><a href="/work-hours">My hours</a></div>
            </details>
        </div>
    </nav>
    <main><p id="elsewhere">Page</p></main>
`;

function menu(id: string): HTMLDetailsElement {
    return document.getElementById(id) as HTMLDetailsElement;
}

function toggle(): HTMLAnchorElement {
    return document.querySelector<HTMLAnchorElement>('[data-nav-toggle]')!;
}

function siteNavOpen(): boolean {
    return document.getElementById('site-nav')!.hasAttribute('data-open');
}

// Opens a fold-out as the browser does: the open attribute, then the toggle event.
function openMenu(id: string): void {
    menu(id).open = true;
    menu(id).dispatchEvent(new Event('toggle'));
}

function press(key: string, target: EventTarget = document.body): void {
    target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
}

function stubWidths(screen: number, panelRight: number): void {
    Object.defineProperty(document.documentElement, 'clientWidth', { value: screen, configurable: true });
    document.querySelectorAll<HTMLElement>('[data-menu-panel]').forEach((panel) => {
        panel.getBoundingClientRect = () => ({ right: panelRight }) as DOMRect;
    });
}

beforeAll(async () => {
    document.body.innerHTML = page;
    await import('../menu');
});

beforeEach(() => {
    stubWidths(1200, 400);
    document.querySelectorAll<HTMLDetailsElement>('details[data-menu]').forEach((d) => (d.open = false));
});

describe('top-menu fold-outs', () => {
    it('keeps only one open at a time', () => {
        openMenu('people');
        openMenu('hours');

        expect(menu('people').open).toBe(false);
        expect(menu('hours').open).toBe(true);
    });

    it('closes on a click elsewhere, but not on a click inside', () => {
        openMenu('people');
        document.getElementById('register')!.addEventListener('click', (e) => e.preventDefault(), { once: true });
        document.getElementById('register')!.click();
        expect(menu('people').open).toBe(true);

        document.getElementById('elsewhere')!.click();
        expect(menu('people').open).toBe(false);
    });

    it('closes on Escape and hands focus back to its label', () => {
        openMenu('hours');
        press('Escape');

        expect(menu('hours').open).toBe(false);
        expect(document.activeElement).toBe(menu('hours').querySelector('summary'));
    });

    it('opens to the left near the right edge of the screen, and to the right elsewhere', () => {
        stubWidths(1200, 1195);
        openMenu('people');
        expect(menu('people').querySelector('[data-menu-panel]')!.hasAttribute('data-align-end')).toBe(true);

        stubWidths(1200, 400);
        openMenu('people');
        expect(menu('people').querySelector('[data-menu-panel]')!.hasAttribute('data-align-end')).toBe(false);
    });
});

describe('the phone menu', () => {
    it('turns the link into a button that says the menu is closed', () => {
        expect(toggle().getAttribute('role')).toBe('button');
        expect(toggle().getAttribute('aria-expanded')).toBe('false');
        expect(siteNavOpen()).toBe(false);
    });

    it('opens and closes the menu on a click, without following the link', () => {
        const click = new MouseEvent('click', { bubbles: true, cancelable: true });
        toggle().dispatchEvent(click);
        expect(click.defaultPrevented).toBe(true);
        expect(toggle().getAttribute('aria-expanded')).toBe('true');
        expect(siteNavOpen()).toBe(true);

        toggle().click();
        expect(toggle().getAttribute('aria-expanded')).toBe('false');
        expect(siteNavOpen()).toBe(false);
    });

    it('opens on Space, as a button does', () => {
        press(' ', toggle());
        expect(siteNavOpen()).toBe(true);
        toggle().click();
    });

    it('closes on Escape and hands focus back to the toggle', () => {
        toggle().click();
        press('Escape');

        expect(siteNavOpen()).toBe(false);
        expect(document.activeElement).toBe(toggle());
    });
});

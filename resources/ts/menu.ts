// Top-menu fold-outs (<details data-menu>): only one open at a time, closed by a
// click elsewhere or by Escape (which hands focus back to the fold-out's label).

function menus(): HTMLDetailsElement[] {
    return Array.from(document.querySelectorAll<HTMLDetailsElement>('nav details[data-menu]'));
}

document.addEventListener(
    'toggle',
    (event) => {
        const opened = event.target;
        if (!(opened instanceof HTMLDetailsElement) || !opened.matches('nav details[data-menu]') || !opened.open) {
            return;
        }
        menus().forEach((menu) => {
            if (menu !== opened) {
                menu.open = false;
            }
        });
        alignPanel(opened);
    },
    true,
);

// A fold-out near the right edge of a wide screen opens to the left, so it stays on the screen.
function alignPanel(menu: HTMLDetailsElement): void {
    const panel = menu.querySelector<HTMLElement>('[data-menu-panel]');
    if (!panel) {
        return;
    }
    delete panel.dataset['alignEnd'];
    if (panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8) {
        panel.dataset['alignEnd'] = '';
    }
}

// The phone menu (#216): without JavaScript the toggle is a link to #site-nav, which then shows by
// :target. Here it becomes a button that opens and closes the menu and says whether it is open.
const toggle = document.querySelector<HTMLAnchorElement>('[data-nav-toggle]');
const siteNav = document.getElementById('site-nav');

function setNavOpen(open: boolean): void {
    if (!toggle || !siteNav) {
        return;
    }
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) {
        siteNav.dataset['open'] = '';
    } else {
        delete siteNav.dataset['open'];
    }
}

if (toggle && siteNav) {
    toggle.setAttribute('role', 'button');
    setNavOpen(false);
    toggle.addEventListener('click', (event) => {
        event.preventDefault();
        setNavOpen(toggle.getAttribute('aria-expanded') !== 'true');
    });
    toggle.addEventListener('keydown', (event) => {
        if (event.key === ' ') {
            event.preventDefault();
            toggle.click();
        }
    });
}

document.addEventListener('click', (event) => {
    const target = event.target;
    menus().forEach((menu) => {
        if (!(target instanceof Node) || !menu.contains(target)) {
            menu.open = false;
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }
    const open = menus().find((menu) => menu.open);
    if (open) {
        open.open = false;
        open.querySelector<HTMLElement>('summary')?.focus();
        return;
    }
    if (toggle?.getAttribute('aria-expanded') === 'true') {
        setNavOpen(false);
        toggle.focus();
    }
});

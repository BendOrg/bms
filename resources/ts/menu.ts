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
    },
    true,
);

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
    }
});

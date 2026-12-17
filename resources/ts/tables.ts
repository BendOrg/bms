// A table's wrapper scrolls sideways when the table is wider than the screen, so the server makes it a stop in the
// tab order, for keyboard users to scroll it (#224). A table that fits needs no stop: this takes it out of the
// tab order, and puts it back when the window narrows or htmx brings a wider one (#332).

export function fitTables(root: ParentNode = document): void {
    root.querySelectorAll<HTMLElement>('[data-table-scroll]').forEach((wrapper) => {
        if (wrapper.scrollWidth > wrapper.clientWidth) {
            wrapper.tabIndex = 0;
        } else {
            wrapper.removeAttribute('tabindex');
        }
    });
}

let pending = false;

function fitSoon(): void {
    if (pending) {
        return;
    }
    pending = true;
    window.requestAnimationFrame(() => {
        pending = false;
        fitTables();
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => fitTables());
} else {
    fitTables();
}
window.addEventListener('resize', fitSoon);
document.addEventListener('htmx:afterSettle', fitSoon);

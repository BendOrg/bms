// Fields that matter for one choice only: [data-shown-when="<field name>"] with data-shown-value="<value>" shows while
// that field of the same form has the value. Hidden, its controls are disabled, so nothing in them is sent.

function fit(part: HTMLElement): void {
    const field = part.closest('form')?.elements.namedItem(part.dataset['shownWhen'] ?? '');
    if (!(field instanceof HTMLSelectElement || field instanceof HTMLInputElement)) {
        return;
    }
    const shown = field.value === part.dataset['shownValue'];
    part.hidden = !shown;
    part.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
        'input, select, textarea',
    ).forEach((control) => {
        control.disabled = !shown;
    });
}

function fitAll(root: ParentNode): void {
    root.querySelectorAll<HTMLElement>('[data-shown-when]').forEach(fit);
}

document.addEventListener('change', (event) => {
    const form = event.target instanceof Element ? event.target.closest('form') : null;
    if (form) {
        fitAll(form);
    }
});

// A page swapped in by htmx needs fitting too, like the page as it first loads.
document.body.addEventListener('htmx:afterSettle', () => fitAll(document));
fitAll(document);

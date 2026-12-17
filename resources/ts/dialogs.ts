// Pop-ups: native <dialog> elements, opened and closed by buttons on the page.
// [data-dialog-open="<id>"] opens <dialog id="<id>">, [data-dialog-close] closes the dialog it sits in,
// and a dialog marked data-open-on-load (a form sent back with errors) opens when the page loads.

function open(dialog: HTMLDialogElement): void {
    // A dialog inside a closed fold would not show.
    for (let fold = dialog.closest('details'); fold; fold = fold.parentElement?.closest('details') ?? null) {
        fold.open = true;
    }
    if (!dialog.open) {
        dialog.showModal();
    }
}

document.addEventListener('click', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) {
        return;
    }
    const opener = target.closest<HTMLElement>('[data-dialog-open]');
    if (opener) {
        const dialog = document.getElementById(opener.dataset['dialogOpen'] ?? '');
        if (dialog instanceof HTMLDialogElement) {
            event.preventDefault();
            open(dialog);
        }
        return;
    }
    if (target.closest('[data-dialog-close]')) {
        target.closest('dialog')?.close();
    }
});

document.querySelectorAll<HTMLDialogElement>('dialog[data-open-on-load]').forEach(open);

// The policy settings page keeps each setting's new-line form hidden. A
// Supersede button behind a line opens it with that line's value filled in and
// the start date limited to after the line's own; "Add the first line" opens it
// empty. Cancel hides it again.
//
// Withdrawing works the same way: the Withdraw button behind a line opens a
// small form that asks for the reason.

function dayAfter(isoDate: string): string {
    const day = new Date(`${isoDate}T00:00:00Z`);
    day.setUTCDate(day.getUTCDate() + 1);
    return day.toISOString().slice(0, 10);
}

function openForm(button: HTMLElement): void {
    const form = document.getElementById(button.dataset.supersede ?? '');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    const value = form.elements.namedItem('value');
    const from = form.elements.namedItem('effective_from');
    const title = form.querySelector<HTMLElement>('[data-new-line-title]');
    const lineFrom = button.dataset.from;

    form.reset();
    if (button.dataset.value !== undefined && (value instanceof HTMLInputElement || value instanceof HTMLSelectElement)) {
        value.value = button.dataset.value;
    }
    if (from instanceof HTMLInputElement) {
        from.min = lineFrom === undefined ? '' : dayAfter(lineFrom);
    }
    if (title) {
        title.textContent = lineFrom === undefined ? 'New line' : `Supersede the line from ${lineFrom}`;
    }

    form.hidden = false;
    form.scrollIntoView({ block: 'nearest' });
    const focusOn = lineFrom === undefined ? value : from;
    if (focusOn instanceof HTMLElement) {
        focusOn.focus();
    }
}

function openWithdraw(button: HTMLElement): void {
    const form = document.getElementById(button.dataset.withdrawOpen ?? '');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    button.hidden = true;
    form.hidden = false;
    const reason = form.elements.namedItem('reason');
    if (reason instanceof HTMLInputElement) {
        reason.focus();
    }
}

function closeWithdraw(form: HTMLFormElement): void {
    form.hidden = true;
    const reason = form.elements.namedItem('reason');
    if (reason instanceof HTMLInputElement) {
        reason.value = '';
    }
    const opener = document.querySelector<HTMLElement>(`[data-withdraw-open="${CSS.escape(form.id)}"]`);
    if (opener) {
        opener.hidden = false;
    }
}

document.addEventListener('click', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) {
        return;
    }
    const opener = target.closest<HTMLElement>('[data-supersede]');
    if (opener) {
        openForm(opener);
        return;
    }
    const form = target.closest('[data-new-line-cancel]')?.closest('form');
    if (form) {
        form.hidden = true;
        return;
    }
    const withdraw = target.closest<HTMLElement>('[data-withdraw-open]');
    if (withdraw) {
        openWithdraw(withdraw);
        return;
    }
    const cancel = target.closest('[data-withdraw-cancel]')?.closest('form');
    if (cancel) {
        closeWithdraw(cancel);
    }
});

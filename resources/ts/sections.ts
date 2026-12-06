// Collapsible category sections (<details data-section>): open the one holding
// the linked element, open everything for printing, and an "Open all" toggle.

function sections(): HTMLDetailsElement[] {
    return Array.from(document.querySelectorAll<HTMLDetailsElement>('details[data-section]'));
}

function openForHash(): void {
    // After a save the server sends us back to /page#the-thing-saved; a form that
    // came back with an error is marked data-return-here instead.
    const id = decodeURIComponent(window.location.hash.slice(1));
    const target = id === '' ? document.querySelector('[data-return-here]') : document.getElementById(id);
    if (!target) {
        return;
    }
    const section = target.closest<HTMLDetailsElement>('details[data-section]');
    if (section) {
        section.open = true;
    }
    target.scrollIntoView({ block: id === '' ? 'center' : 'start' });
}

function updateToggles(): void {
    const allOpen = sections().every((s) => s.open);
    document.querySelectorAll<HTMLButtonElement>('button[data-sections-toggle]').forEach((button) => {
        button.textContent = allOpen ? 'Close all' : 'Open all';
    });
}

document.addEventListener('click', (event) => {
    const target = event.target;
    if (target instanceof Element && target.closest('button[data-sections-toggle]')) {
        const open = !sections().every((s) => s.open);
        sections().forEach((s) => {
            s.open = open;
        });
        updateToggles();
    }
});

document.addEventListener('toggle', updateToggles, true);
window.addEventListener('hashchange', openForHash);
window.addEventListener('beforeprint', () => {
    sections().forEach((s) => {
        s.open = true;
    });
});

openForHash();
updateToggles();

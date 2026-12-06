// Collapsible category sections (<details data-section>): open the one holding
// the linked element, open everything for printing, and an "Open all" toggle.

function sections(): HTMLDetailsElement[] {
    return Array.from(document.querySelectorAll<HTMLDetailsElement>('details[data-section]'));
}

function openForHash(): void {
    const id = decodeURIComponent(window.location.hash.slice(1));
    if (id === '') {
        return;
    }
    const target = document.getElementById(id);
    const section = target?.closest<HTMLDetailsElement>('details[data-section]');
    if (target && section && !section.open) {
        section.open = true;
        target.scrollIntoView();
    }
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

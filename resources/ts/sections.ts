// Collapsible category sections (<details data-section>): open the one holding
// the linked element, and an "Open all" toggle. Printing opens them in print.ts.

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
    // Open the section and every fold between it and the target, such as a team's fold in its box (#417).
    let fold = target.closest<HTMLDetailsElement>('details');
    while (fold) {
        fold.open = true;
        fold = fold.parentElement?.closest<HTMLDetailsElement>('details') ?? null;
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

// After a form inside a section is sent, the page that comes back (the same page, after a save or a
// refused one) opens that section, and any fold around the form, and scrolls to the form.
const RETURN_KEY = 'bms.return-to-form';
const RETURN_WITHIN_MS = 60_000;

interface ReturnSpot {
    path: string;
    section: string;
    action: string;
    form: number;
    at: number;
}

function sectionKey(section: HTMLDetailsElement): string {
    return section.id !== '' ? `#${section.id}` : String(sections().indexOf(section));
}

function findSection(key: string): HTMLDetailsElement | undefined {
    if (key.startsWith('#')) {
        const found = document.getElementById(key.slice(1));
        return found instanceof HTMLDetailsElement && found.matches('[data-section]') ? found : undefined;
    }
    return sections()[Number(key)];
}

document.addEventListener(
    'submit',
    (event) => {
        const form = event.target;
        // htmx forms do not reload the page, so there is nothing to return to.
        if (!(form instanceof HTMLFormElement) || [...form.attributes].some((a) => a.name.startsWith('hx-'))) {
            return;
        }
        const section = form.closest<HTMLDetailsElement>('details[data-section]');
        if (!section) {
            return;
        }
        const spot: ReturnSpot = {
            path: window.location.pathname,
            section: sectionKey(section),
            action: form.getAttribute('action') ?? '',
            form: Array.from(section.querySelectorAll('form')).indexOf(form),
            at: Date.now(),
        };
        sessionStorage.setItem(RETURN_KEY, JSON.stringify(spot));
    },
    true,
);

function readSpot(): ReturnSpot | null {
    const saved = sessionStorage.getItem(RETURN_KEY);
    sessionStorage.removeItem(RETURN_KEY);
    if (saved === null) {
        return null;
    }
    try {
        const spot = JSON.parse(saved) as Partial<ReturnSpot>;
        if (
            typeof spot.path !== 'string' ||
            typeof spot.section !== 'string' ||
            typeof spot.action !== 'string' ||
            typeof spot.form !== 'number' ||
            typeof spot.at !== 'number'
        ) {
            return null;
        }
        return spot as ReturnSpot;
    } catch {
        return null;
    }
}

function returnToForm(): void {
    const spot = readSpot();
    if (spot === null || spot.path !== window.location.pathname || Date.now() - spot.at > RETURN_WITHIN_MS) {
        return;
    }
    const section = findSection(spot.section);
    if (!section) {
        return;
    }
    const forms = Array.from(section.querySelectorAll('form'));
    // The same action first; a form that is gone (its row was withdrawn) falls back to the section itself.
    const form = forms.find((f) => spot.action !== '' && f.getAttribute('action') === spot.action) ?? forms[spot.form];
    const target: Element = form ?? section;
    for (let fold = target.closest('details'); fold; fold = fold.parentElement?.closest('details') ?? null) {
        fold.open = true;
    }
    target.scrollIntoView({ block: 'center' });
}

openForHash();
returnToForm();
updateToggles();

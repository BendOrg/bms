// A part of a form that repeats (#466): [data-repeat] holds its lines ([data-repeat-line="Line"], named
// "Line 1" and so on for screen readers), a <template data-repeat-template> of one more, and a [data-repeat-add] button that adds it. "__LINE__" in the template becomes
// the line's own number, so its names and ids stay apart. Each line's [data-repeat-remove] takes it away, down to
// one; data-repeat-max is the most there may be. What is chosen in a line's <details data-repeat-keep> carries over
// to the next line, opened so that it shows. Without this script the page keeps the lines it came with.

const PLACE = '__LINE__';

function linesOf(repeat: Element): HTMLElement[] {
    return Array.from(repeat.querySelectorAll<HTMLElement>('[data-repeat-line]'));
}

// Number the lines as they stand, and offer only the buttons that do something.
function tidy(repeat: HTMLElement): void {
    const lines = linesOf(repeat);
    lines.forEach((line, i) => {
        line.setAttribute('aria-label', `${line.dataset['repeatLine'] ?? ''} ${i + 1}`.trim());
        line.querySelectorAll<HTMLElement>('[data-repeat-remove]').forEach((button) => {
            button.hidden = lines.length < 2;
        });
    });
    const add = repeat.querySelector<HTMLElement>('[data-repeat-add]');
    if (add) {
        add.hidden = lines.length >= Number(repeat.dataset['repeatMax'] ?? Infinity);
    }
}

// The next number never used on this page: removed lines leave gaps, and the lines may come back numbered with gaps.
function nextNumber(repeat: HTMLElement): number {
    const used = Array.from(repeat.querySelectorAll<HTMLInputElement>('[data-repeat-line] [name]')).map((field) =>
        Number(/\[(\d+)\]/.exec(field.name)?.[1] ?? -1),
    );
    const next = Math.max(-1, Number(repeat.dataset['repeatLast'] ?? -1), ...used) + 1;
    repeat.dataset['repeatLast'] = String(next);
    return next;
}

function keepChoices(from: HTMLElement, to: HTMLElement): void {
    const before = from.querySelectorAll<HTMLSelectElement>('[data-repeat-keep] select');
    const after = Array.from(to.querySelectorAll<HTMLSelectElement>('[data-repeat-keep] select'));
    const field = (select: HTMLSelectElement): string => select.name.replace(/^.*\[/, '');
    before.forEach((select) => {
        const same = after.find((other) => field(other) === field(select));
        if (!same || select.value === '' || !Array.from(same.options).some((option) => option.value === select.value)) {
            return;
        }
        same.value = select.value;
        const fold = same.closest('details');
        if (fold) {
            fold.open = true;
        }
    });
}

function add(repeat: HTMLElement): void {
    const template = repeat.querySelector<HTMLTemplateElement>('template[data-repeat-template]');
    const last = linesOf(repeat).at(-1);
    if (!template || !last) {
        return;
    }
    const copy = document.createElement('template');
    copy.innerHTML = template.innerHTML.replaceAll(PLACE, String(nextNumber(repeat)));
    const line = copy.content.querySelector<HTMLElement>('[data-repeat-line]');
    if (!line) {
        return;
    }
    last.after(line);
    keepChoices(last, line);
    tidy(repeat);
    window.htmx.process(line);
    line.querySelector<HTMLElement>('input, select, textarea')?.focus();
}

function remove(repeat: HTMLElement, line: HTMLElement): void {
    const lines = linesOf(repeat);
    if (lines.length < 2) {
        return;
    }
    const at = lines.indexOf(line);
    line.remove();
    tidy(repeat);
    // Focus goes to the line that took its place, or the one above, so the keyboard keeps its spot.
    const near = lines[at + 1] ?? lines[at - 1];
    near?.querySelector<HTMLElement>('input, select, textarea')?.focus();
}

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) {
        return;
    }
    const repeat = event.target.closest<HTMLElement>('[data-repeat]');
    if (!repeat) {
        return;
    }
    if (event.target.closest('[data-repeat-add]')) {
        add(repeat);
        return;
    }
    const line = event.target.closest('[data-repeat-remove]')?.closest<HTMLElement>('[data-repeat-line]');
    if (line) {
        remove(repeat, line);
    }
});

document.querySelectorAll<HTMLElement>('[data-repeat]').forEach(tidy);

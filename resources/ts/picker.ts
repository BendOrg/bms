// A long <select> becomes one short select per step (#417): <select data-picker="Group|Team|Project"> whose
// options carry data-steps='["Land","Greywater","Reed beds"]'. The real select stays the field the form sends;
// it is hidden, and the steps fill it in. Without this script the page keeps the one long select.
//
// Also: data-picker-extra='[{"value":"new:5","steps":[...]}]' adds choices only the steps offer (a new task under
// each project), data-picker-value names the choice to start from (after a refused save), elements with
// data-reveal-for="<select id>" show only while its value starts with data-reveal-prefix, and elements with
// data-hidden-with-picker="<select id>" are hidden, since the steps take their place.

const PICK = 'Pick one';

interface Choice {
    value: string;
    steps: string[];
}

function isSteps(steps: unknown): steps is string[] {
    return Array.isArray(steps) && steps.length > 0 && steps.every((step) => typeof step === 'string');
}

function choicesOf(select: HTMLSelectElement): Choice[] {
    const choices: Choice[] = [];
    for (const option of Array.from(select.options)) {
        const raw = option.dataset['steps'];
        if (raw === undefined) {
            continue;
        }
        const steps: unknown = JSON.parse(raw);
        if (isSteps(steps)) {
            choices.push({ value: option.value, steps });
        }
    }
    // The extra choices become options of the real select, so it can take their value.
    const extra: unknown = JSON.parse(select.dataset['pickerExtra'] ?? '[]');
    for (const item of Array.isArray(extra) ? (extra as unknown[]) : []) {
        if (typeof item !== 'object' || item === null) {
            continue;
        }
        const { value, steps } = item as { value?: unknown; steps?: unknown };
        if (typeof value === 'string' && isSteps(steps)) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = steps.join(' › ');
            select.append(option);
            choices.push({ value, steps });
        }
    }
    return choices;
}

function startsWith(steps: string[], prefix: string[]): boolean {
    return prefix.every((step, i) => steps[i] === step);
}

function fill(select: HTMLSelectElement, names: string[]): void {
    select.replaceChildren();
    for (const name of ['', ...names]) {
        const option = document.createElement('option');
        option.value = name;
        option.textContent = name === '' ? PICK : name;
        select.append(option);
    }
}

function build(real: HTMLSelectElement): void {
    if (real.dataset['pickerReady'] !== undefined) {
        return;
    }
    const choices = choicesOf(real);
    if (choices.length === 0) {
        return;
    }
    real.dataset['pickerReady'] = '';
    const names = (real.dataset['picker'] ?? '').split('|');
    const depth = Math.max(...choices.map((choice) => choice.steps.length));
    const required = real.required;
    const key = real.id !== '' ? real.id : real.name;
    const label =
        real.id !== '' ? document.querySelector<HTMLLabelElement>(`label[for="${CSS.escape(real.id)}"]`) : null;

    const holder = document.createElement('div');
    holder.className = 'flex flex-col gap-2';
    holder.dataset['pickerFor'] = key;
    const steps: HTMLSelectElement[] = [];
    const rows: HTMLElement[] = [];
    for (let i = 0; i < depth; i++) {
        const row = document.createElement('div');
        row.className = 'flex flex-col gap-1';
        row.dataset['pickerStep'] = String(i);
        const select = document.createElement('select');
        select.className = real.className;
        select.id = `${key}-step-${i}`;
        if (i === 0 && label) {
            // The field's own label names the first step; its other parts (the required mark) stay.
            label.htmlFor = select.id;
            const text = Array.from(label.childNodes).find((node) => node.nodeType === Node.TEXT_NODE);
            if (text && names[0]) {
                text.textContent = `${names[0]} `;
            }
        } else {
            const own = document.createElement('label');
            own.htmlFor = select.id;
            own.textContent = `${names[i] ?? ''} `;
            if (required) {
                // Every step must be picked, so each is marked as the field's own label marks it.
                const mark = document.createElement('span');
                mark.className = 'text-danger';
                mark.setAttribute('aria-hidden', 'true');
                mark.textContent = '*';
                own.append(mark);
            }
            row.append(own);
        }
        row.append(select);
        holder.append(row);
        steps.push(select);
        rows.push(row);
    }
    real.hidden = true;
    real.required = false;
    real.after(holder);

    function reveal(): void {
        document.querySelectorAll<HTMLElement>(`[data-reveal-for="${CSS.escape(key)}"]`).forEach((element) => {
            element.hidden = !real.value.startsWith(element.dataset['revealPrefix'] ?? '');
        });
    }

    function setReal(value: string): void {
        if (real.value !== value) {
            real.value = value;
            real.dispatchEvent(new Event('change', { bubbles: true }));
        }
        reveal();
    }

    // Fill the step after `level` for the path so far and fill in the real select. Every step stays in view, the
    // ones still to come disabled, unless the path already ends (a choice of fewer steps): then they are hidden.
    function update(level: number): void {
        const path = steps.slice(0, level + 1).map((s) => s.value);
        const leaf = choices.find((choice) => choice.steps.length === level + 1 && startsWith(choice.steps, path));
        for (let i = level + 1; i < depth; i++) {
            rows[i]!.hidden = leaf !== undefined;
            steps[i]!.disabled = true;
            steps[i]!.required = false;
            fill(steps[i]!, []);
        }
        if (path[level] === '' || leaf) {
            setReal(leaf ? leaf.value : '');
            return;
        }
        setReal('');
        const next = [
            ...new Set(
                choices
                    .filter((c) => c.steps.length > level + 1 && startsWith(c.steps, path))
                    .map((c) => c.steps[level + 1]!),
            ),
        ];
        const step = steps[level + 1]!;
        fill(step, next);
        rows[level + 1]!.hidden = false;
        step.disabled = false;
        step.required = required;
        if (next.length === 1) {
            step.value = next[0]!;
            update(level + 1);
        }
    }

    // A choice already made (after a refused save) sets every step along its path; read it before the steps start.
    const start = real.dataset['pickerValue'] || real.value;
    const chosen = choices.find((choice) => choice.value !== '' && choice.value === start);
    document.querySelectorAll<HTMLElement>(`[data-hidden-with-picker="${CSS.escape(key)}"]`).forEach((element) => {
        element.hidden = true;
    });
    const first = [...new Set(choices.map((choice) => choice.steps[0]!))];
    fill(steps[0]!, first);
    steps[0]!.required = required;
    steps.forEach((step, i) => step.addEventListener('change', () => update(i)));
    if (chosen) {
        chosen.steps.forEach((name, i) => {
            steps[i]!.value = name;
            update(i);
        });
    } else {
        // Like every other step, a first step with one choice is picked by itself.
        if (first.length === 1) {
            steps[0]!.value = first[0]!;
        }
        update(0);
    }
}

function buildAll(root: ParentNode): void {
    root.querySelectorAll<HTMLSelectElement>('select[data-picker]').forEach(build);
}

buildAll(document);
document.addEventListener('htmx:load', (event) => {
    if (event.target instanceof Element) {
        buildAll(event.target);
    }
});

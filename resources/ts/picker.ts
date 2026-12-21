// A long <select> becomes one short select per step (#417): <select data-picker="Group|Team|Project"> whose
// options carry data-steps='["Land","Greywater","Reed beds"]'. The real select stays the field the form sends;
// it is hidden, and the steps fill it in. Without this script the page keeps the one long select.

const PICK = 'Pick one';

interface Choice {
    value: string;
    steps: string[];
}

function choicesOf(select: HTMLSelectElement): Choice[] {
    const choices: Choice[] = [];
    for (const option of Array.from(select.options)) {
        const raw = option.dataset['steps'];
        if (raw === undefined) {
            continue;
        }
        const steps: unknown = JSON.parse(raw);
        if (Array.isArray(steps) && steps.length > 0 && steps.every((step) => typeof step === 'string')) {
            choices.push({ value: option.value, steps });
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
            own.textContent = names[i] ?? '';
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

    function setReal(value: string): void {
        if (real.value !== value) {
            real.value = value;
            real.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    // Show the steps up to `level` (filled for the path so far), hide the rest, and fill in the real select.
    function update(level: number): void {
        const path = steps.slice(0, level + 1).map((s) => s.value);
        const leaf = choices.find((choice) => choice.steps.length === level + 1 && startsWith(choice.steps, path));
        for (let i = level + 1; i < depth; i++) {
            rows[i]!.hidden = true;
            steps[i]!.disabled = true;
            steps[i]!.required = false;
            steps[i]!.replaceChildren();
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
    const chosen = choices.find((choice) => choice.value !== '' && choice.value === real.value);
    fill(steps[0]!, [...new Set(choices.map((choice) => choice.steps[0]!))]);
    steps[0]!.required = required;
    steps.forEach((step, i) => step.addEventListener('change', () => update(i)));
    update(0);
    if (chosen) {
        chosen.steps.forEach((name, i) => {
            steps[i]!.value = name;
            update(i);
        });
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

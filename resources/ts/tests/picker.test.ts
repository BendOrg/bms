import { beforeAll, describe, expect, it } from 'vitest';

// picker.ts turns a <select data-picker> into one select per step (#417). It runs when it is loaded and on htmx:load.
function field(id: string, selected = ''): string {
    const option = (value: string, steps: string[], label: string): string =>
        `<option value="${value}" data-steps='${JSON.stringify(steps)}'${value === selected ? ' selected' : ''}>${label}</option>`;
    return `
        <form id="form-${id}">
            <label for="${id}">Task <span>*</span></label>
            <select id="${id}" name="task_id" class="rounded-lg" required data-picker="Group|Team|Task">
                <option value="">Pick a task</option>
                <optgroup label="Land">
                    ${option('1', ['Land', 'On the group itself', 'Paths › Weed'], 'Land › Paths › Weed')}
                </optgroup>
                <optgroup label="Land › Greywater">
                    ${option('2', ['Land', 'Greywater', 'Reed beds › Clear'], 'Clear')}
                    ${option('3', ['Land', 'Greywater', 'Reed beds › Plant'], 'Plant')}
                </optgroup>
                <optgroup label="Water">
                    ${option('4', ['Water', 'On the group itself', 'Tanks › Clean'], 'Clean')}
                </optgroup>
                ${option('new', ['Something not on the list'], 'Something not on the list')}
            </select>
        </form>`;
}

function steps(id: string): HTMLSelectElement[] {
    return Array.from(document.querySelectorAll<HTMLSelectElement>(`[data-picker-for="${id}"] select`));
}

function real(id: string): HTMLSelectElement {
    return document.getElementById(id) as HTMLSelectElement;
}

function choose(select: HTMLSelectElement, text: string): void {
    const option = Array.from(select.options).find((o) => o.textContent === text);
    if (!option) {
        throw new Error(`No choice "${text}"`);
    }
    select.value = option.value;
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

beforeAll(async () => {
    document.body.innerHTML = field('fresh') + field('back', '3');
    await import('../picker');
});

describe('a step picker', () => {
    it("hides the real select and shows the first step under the field's label, named for the step", () => {
        expect(real('fresh').hidden).toBe(true);
        expect(real('fresh').required).toBe(false);
        const [first] = steps('fresh');
        expect(Array.from(first!.options).map((o) => o.textContent)).toEqual([
            'Pick one',
            'Land',
            'Water',
            'Something not on the list',
        ]);
        expect(first!.required).toBe(true);
        expect(document.querySelector<HTMLLabelElement>('#form-fresh label')!.htmlFor).toBe(first!.id);
        expect(document.querySelector('#form-fresh label')!.textContent).toContain('Group');
    });

    it('offers only what is under the step before, and fills in the real select at the last step', () => {
        const [group, team, task] = steps('fresh');
        choose(group!, 'Land');
        expect(Array.from(team!.options).map((o) => o.textContent)).toEqual([
            'Pick one',
            'On the group itself',
            'Greywater',
        ]);
        expect(real('fresh').value).toBe('');

        choose(team!, 'Greywater');
        expect(Array.from(task!.options).map((o) => o.textContent)).toEqual([
            'Pick one',
            'Reed beds › Clear',
            'Reed beds › Plant',
        ]);
        choose(task!, 'Reed beds › Plant');
        expect(real('fresh').value).toBe('3');

        // Going back up a step clears what was picked below it.
        choose(group!, 'Land');
        expect(real('fresh').value).toBe('');
    });

    it('picks a step by itself when it has only one choice', () => {
        const [group, team, task] = steps('fresh');
        choose(group!, 'Water');
        expect(team!.value).not.toBe('');
        expect(Array.from(task!.options).map((o) => o.textContent)).toEqual(['Pick one', 'Tanks › Clean']);
    });

    it('takes a choice with one step at once, and hides the steps below it', () => {
        const [group, team, task] = steps('fresh');
        choose(group!, 'Something not on the list');
        expect(real('fresh').value).toBe('new');
        expect(team!.closest('[data-picker-step]')!.hasAttribute('hidden')).toBe(true);
        expect(task!.disabled).toBe(true);
    });

    it("sets every step from the real select's choice, as after a refused save", () => {
        const [group, team, task] = steps('back');
        expect([group!, team!].map((step) => step.selectedOptions[0]!.textContent)).toEqual(['Land', 'Greywater']);
        expect(task!.selectedOptions[0]!.textContent).toBe('Reed beds › Plant');
        expect(real('back').value).toBe('3');
    });

    it('draws the steps for a select htmx brings in', () => {
        const holder = document.createElement('div');
        holder.innerHTML = field('later');
        document.body.append(holder);
        holder.dispatchEvent(new CustomEvent('htmx:load', { bubbles: true }));
        expect(steps('later')).toHaveLength(3);
        expect(real('later').hidden).toBe(true);
    });
});

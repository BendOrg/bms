import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const line = (n: string): string => `
    <div data-repeat-line="Line">
        <input name="lines[${n}][hours]" id="line-${n}-hours">
        <button type="button" data-repeat-remove>Remove</button>
        <details data-repeat-keep><summary>Change assignment</summary>
            <select name="lines[${n}][worker_contact_id]"><option value="">I did</option><option value="7">Made-up Mia</option></select>
        </details>
    </div>`;

const process = vi.fn();
const repeat = (): HTMLElement => document.querySelector<HTMLElement>('[data-repeat]')!;
const names = (): string[] => Array.from(document.querySelectorAll('input')).map((input) => input.name);
const lines = (): HTMLElement[] => Array.from(document.querySelectorAll<HTMLElement>('[data-repeat-line]'));
const click = (selector: string, in_: ParentNode = document): void => in_.querySelector<HTMLElement>(selector)!.click();
const addMore = (): void => click('[data-repeat-add]');

beforeAll(async () => {
    window.htmx = { process } as unknown as typeof window.htmx;
    await import('../repeat');
});

beforeEach(() => {
    process.mockClear();
    document.body.innerHTML = `<form><div data-repeat data-repeat-max="3">${line('0')}
        <template data-repeat-template>${line('__LINE__')}</template>
        <button type="button" data-repeat-add>Add more</button></div></form>`;
});

describe('repeated lines', () => {
    it('adds an empty line under its own number, ready for htmx and for typing', () => {
        document.querySelector('input')!.value = '2';
        addMore();

        expect(names()).toEqual(['lines[0][hours]', 'lines[1][hours]']);
        expect(document.getElementById('line-1-hours')).toBe(document.activeElement);
        expect(lines()[1]!.querySelector('input')!.value).toBe('');
        expect(lines()[1]!.getAttribute('aria-label')).toBe('Line 2');
        expect(process).toHaveBeenCalledWith(lines()[1]);
    });

    it('takes a line away, numbers the rest again and never reuses its number', () => {
        addMore();
        addMore();
        click('[data-repeat-remove]', lines()[2]);
        addMore();

        expect(names()).toEqual(['lines[0][hours]', 'lines[1][hours]', 'lines[3][hours]']);
        click('[data-repeat-remove]', lines()[0]);
        expect(lines().map((l) => l.getAttribute('aria-label'))).toEqual(['Line 1', 'Line 2']);
    });

    it('keeps the last line, and stops at the most allowed', () => {
        addMore();
        expect(lines()[0]!.querySelector<HTMLElement>('[data-repeat-remove]')!.hidden).toBe(false);
        click('[data-repeat-remove]', lines()[1]);
        expect(lines()[0]!.querySelector<HTMLElement>('[data-repeat-remove]')!.hidden).toBe(true);
        click('[data-repeat-remove]', lines()[0]);
        expect(lines()).toHaveLength(1);

        addMore();
        addMore();
        expect(repeat().querySelector<HTMLElement>('[data-repeat-add]')!.hidden).toBe(true);
    });

    it('carries the assignment over to the next line and shows it', () => {
        addMore();
        expect(lines()[1]!.querySelector('details')!.open).toBe(false);

        lines()[1]!.querySelector('select')!.value = '7';
        addMore();
        expect(lines()[2]!.querySelector('select')!.value).toBe('7');
        expect(lines()[2]!.querySelector('details')!.open).toBe(true);
    });
});

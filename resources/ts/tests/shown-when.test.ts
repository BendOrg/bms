import { beforeEach, describe, expect, it, vi } from 'vitest';

function page(role: string): void {
    document.body.innerHTML = `<form>
        <select name="role"><option value="treasurer">Treasurer</option><option value="representative">Representative</option></select>
        <div id="speaks" data-shown-when="role" data-shown-value="representative"><select name="represents_group_id"><option value="4">Land</option></select></div>
    </form>`;
    role_().value = role;
}

const role_ = (): HTMLSelectElement => document.querySelector<HTMLSelectElement>('[name="role"]')!;
const speaks = (): HTMLElement => document.getElementById('speaks')!;
const sent = (): string[] => [...new FormData(document.querySelector('form')!).keys()];

describe('shown-when', () => {
    beforeEach(() => vi.resetModules());

    it('hides a part for another choice and sends nothing of it', async () => {
        page('treasurer');
        await import('../shown-when');

        expect(speaks().hidden).toBe(true);
        expect(sent()).toEqual(['role']);
    });

    it('shows the part once its choice is made, and hides it again after another', async () => {
        page('treasurer');
        await import('../shown-when');

        role_().value = 'representative';
        role_().dispatchEvent(new Event('change', { bubbles: true }));
        expect(speaks().hidden).toBe(false);
        expect(sent()).toEqual(['role', 'represents_group_id']);

        role_().value = 'treasurer';
        role_().dispatchEvent(new Event('change', { bubbles: true }));
        expect(speaks().hidden).toBe(true);
        expect(sent()).toEqual(['role']);
    });

    it('shows the part on a page that comes back with its choice made', async () => {
        page('representative');
        await import('../shown-when');

        expect(speaks().hidden).toBe(false);
    });
});

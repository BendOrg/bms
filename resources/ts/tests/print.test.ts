import { beforeAll, describe, expect, it } from 'vitest';

const page = `
    <main>
        <details data-section id="garden"><summary>Garden</summary><p>Compost</p></details>
        <details id="owner"><summary>Owner</summary><p>Made-up owner</p></details>
        <details id="already" open><summary>Already open</summary></details>
        <details id="kept" data-print-closed><summary>Edit form</summary></details>
    </main>
    <details id="outside"><summary>Outside main</summary></details>
`;

function fold(id: string): HTMLDetailsElement {
    const found = document.getElementById(id);
    if (!(found instanceof HTMLDetailsElement)) {
        throw new Error(`No details #${id}.`);
    }
    return found;
}

beforeAll(async () => {
    document.body.innerHTML = page;
    await import('../print');
});

describe('printing', () => {
    it('opens every fold in the page before printing, except those marked to stay closed', () => {
        window.dispatchEvent(new Event('beforeprint'));
        expect(fold('garden').open).toBe(true);
        expect(fold('owner').open).toBe(true);
        expect(fold('already').open).toBe(true);
        expect(fold('kept').open).toBe(false);
        expect(fold('outside').open).toBe(false);
    });

    it('closes again afterwards only the folds it opened', () => {
        window.dispatchEvent(new Event('afterprint'));
        expect(fold('garden').open).toBe(false);
        expect(fold('owner').open).toBe(false);
        expect(fold('already').open).toBe(true);
    });
});

import { beforeAll, describe, expect, it } from 'vitest';

// dialogs.ts wires its listeners when it is loaded, so the page is set up first and the module loaded once.
const page = `
    <button type="button" data-dialog-open="edit">Edit</button>
    <details id="fold">
        <summary>More</summary>
        <dialog id="edit"><button type="button" data-dialog-close>Cancel</button></dialog>
    </details>
    <dialog id="errors" data-open-on-load><p>Fix the form.</p></dialog>
`;

function dialog(id: string): HTMLDialogElement {
    return document.getElementById(id) as HTMLDialogElement;
}

beforeAll(async () => {
    // jsdom has <dialog> but not its methods: these stand in for the browser's.
    HTMLDialogElement.prototype.showModal = function (this: HTMLDialogElement): void {
        this.open = true;
    };
    HTMLDialogElement.prototype.close = function (this: HTMLDialogElement): void {
        this.open = false;
    };
    document.body.innerHTML = page;
    await import('../dialogs');
});

describe('pop-ups', () => {
    it('opens a dialog marked to open on load (a form sent back with errors)', () => {
        expect(dialog('errors').open).toBe(true);
    });

    it('opens a dialog from its button, and the closed fold around it', () => {
        document.querySelector<HTMLButtonElement>('[data-dialog-open="edit"]')!.click();

        expect(dialog('edit').open).toBe(true);
        expect((document.getElementById('fold') as HTMLDetailsElement).open).toBe(true);
    });

    it('closes the dialog its close button sits in', () => {
        document.querySelector<HTMLButtonElement>('#edit [data-dialog-close]')!.click();

        expect(dialog('edit').open).toBe(false);
    });
});

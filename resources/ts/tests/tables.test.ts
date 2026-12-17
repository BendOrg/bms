import { beforeAll, describe, expect, it } from 'vitest';

const page = `
    <div id="wide" data-table-scroll tabindex="0"><table></table></div>
    <div id="narrow" data-table-scroll tabindex="0"><table></table></div>
`;

// jsdom does no layout: each wrapper is given the widths a browser would measure.
function measure(id: string, scrollWidth: number, clientWidth: number): HTMLElement {
    const wrapper = document.getElementById(id) as HTMLElement;
    Object.defineProperty(wrapper, 'scrollWidth', { configurable: true, value: scrollWidth });
    Object.defineProperty(wrapper, 'clientWidth', { configurable: true, value: clientWidth });
    return wrapper;
}

let fitTables: (root?: ParentNode) => void;

beforeAll(async () => {
    document.body.innerHTML = page;
    ({ fitTables } = await import('../tables'));
});

describe('table wrappers', () => {
    it('keeps a table that scrolls in the tab order and takes out one that fits', () => {
        const wide = measure('wide', 900, 400);
        const narrow = measure('narrow', 400, 400);
        fitTables();
        expect(wide.getAttribute('tabindex')).toBe('0');
        expect(narrow.hasAttribute('tabindex')).toBe(false);
    });

    it('puts a table back in the tab order once it no longer fits', () => {
        const narrow = measure('narrow', 900, 400);
        fitTables();
        expect(narrow.getAttribute('tabindex')).toBe('0');
    });
});

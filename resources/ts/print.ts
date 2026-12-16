// The print button (<x-print-button>), and printing without losing what is folded away (#230):
// every <details> in the page opens before printing, unless it is marked data-print-closed,
// and the ones this opened close again afterwards.

document.addEventListener('click', (event) => {
    const target = event.target;

    if (target instanceof Element && target.closest('[data-print]')) {
        window.print();
    }
});

let openedForPrint: HTMLDetailsElement[] = [];

window.addEventListener('beforeprint', () => {
    openedForPrint = Array.from(document.querySelectorAll<HTMLDetailsElement>('main details:not([open])')).filter(
        (fold) => !fold.matches('[data-print-closed]'),
    );
    openedForPrint.forEach((fold) => {
        fold.open = true;
    });
});

window.addEventListener('afterprint', () => {
    openedForPrint.forEach((fold) => {
        fold.open = false;
    });
    openedForPrint = [];
});

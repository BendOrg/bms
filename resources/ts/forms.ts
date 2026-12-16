// A form marked data-submit-once is sent once: a second click or Enter while the page is on its way
// is ignored, and its buttons show as busy. The server refuses a double too (#203); this saves the
// person the error. Returning to the page from the browser's history makes the form usable again.

const SENDING = 'submitting';

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-submit-once')) {
        return;
    }
    if (form.dataset[SENDING] === 'yes') {
        event.preventDefault();
        return;
    }
    if (event.defaultPrevented) {
        return;
    }
    form.dataset[SENDING] = 'yes';
    // Disabled after the event, so the clicked button's own name and value still go with the form.
    window.setTimeout(() => {
        form.querySelectorAll<HTMLButtonElement>('button[type="submit"], button:not([type])').forEach((button) => {
            button.disabled = true;
        });
    }, 0);
});

window.addEventListener('pageshow', (event) => {
    if (!event.persisted) {
        return;
    }
    document.querySelectorAll<HTMLFormElement>('form[data-submit-once]').forEach((form) => {
        delete form.dataset[SENDING];
        form.querySelectorAll<HTMLButtonElement>('button').forEach((button) => {
            button.disabled = false;
        });
    });
});

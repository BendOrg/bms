import htmx from 'htmx.org';
import './dialogs';
import './menu';
import './print';
import './sections';

declare global {
    interface Window {
        htmx: typeof htmx;
    }
}

window.htmx = htmx;

// Send Laravel's CSRF token with every htmx request.
document.body.addEventListener('htmx:configRequest', (event) => {
    const token = document
        .querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content;

    if (token) {
        (event as CustomEvent).detail.headers['X-CSRF-TOKEN'] = token;
    }
});

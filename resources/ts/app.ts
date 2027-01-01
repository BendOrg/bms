import htmx from 'htmx.org';
import './dialogs';
import './forms';
import './menu';
import './picker';
import './print';
import './repeat';
import './sections';
import './shown-when';
import './tables';
import { tw } from './tw';

declare global {
    interface Window {
        htmx: typeof htmx;
    }
}

// No inline styles and no eval: a Content Security Policy is coming (#213). The busy state is
// drawn by the layout's #htmx-busy bar and by hx-disabled-elt, not by htmx's own indicator styles.
htmx.config.includeIndicatorStyles = false;
htmx.config.allowEval = false;
// A request with no answer after 20 seconds is given up (#333): htmx's default of 0 waits for ever, the busy bar
// never stops and the htmx:timeout message below never shows.
htmx.config.timeout = 20000;

window.htmx = htmx;

// Send Laravel's CSRF token with every htmx request.
document.body.addEventListener('htmx:configRequest', (event) => {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;

    if (token) {
        (event as CustomEvent<{ headers: Record<string, string> }>).detail.headers['X-CSRF-TOKEN'] = token;
    }
});

// One busy bar for every htmx request, shown while at least one is on its way.
let inFlight = 0;

function setBusy(change: number): void {
    inFlight = Math.max(0, inFlight + change);
    const bar = document.getElementById('htmx-busy');
    if (bar) {
        bar.hidden = inFlight === 0;
    }
}

document.body.addEventListener('htmx:beforeRequest', () => setBusy(1));
document.body.addEventListener('htmx:afterRequest', () => setBusy(-1));

// A failed htmx request says so in the layout's shared alert region, instead of doing nothing.
function showProblem(text: string): void {
    const region = document.getElementById('htmx-problem');
    if (!region) {
        window.alert(text);
        return;
    }
    const box = document.createElement('div');
    box.className = tw`flex items-start gap-3 rounded-lg border border-danger bg-surface px-4 py-3 text-sm text-error-ink shadow-lg`;
    const message = document.createElement('p');
    message.className = tw`flex-1`;
    message.textContent = text;
    const close = document.createElement('button');
    close.type = 'button';
    close.className = tw`cursor-pointer font-semibold text-link underline`;
    close.textContent = 'Close';
    close.addEventListener('click', () => region.replaceChildren());
    box.append(message, close);
    region.replaceChildren(box);
}

function clearProblem(): void {
    document.getElementById('htmx-problem')?.replaceChildren();
}

function messageFor(status: number): string {
    if (status === 403) {
        return 'You may not do that. Reload the page: something may have changed since it was opened.';
    }
    if (status === 404) {
        return 'That record is no longer there. Reload the page.';
    }
    if (status === 409 || status === 422) {
        return 'That could not be done: something may have changed since the page was opened. Reload the page and try again.';
    }
    if (status === 429) {
        return 'Too many tries in a short time. Wait a minute and try again.';
    }

    return 'Something went wrong, and the change may not have been saved. Reload the page and try again. If it happens again, tell the Admin Team.';
}

document.body.addEventListener('htmx:responseError', (event) => {
    const status = (event as CustomEvent<{ xhr: XMLHttpRequest }>).detail.xhr.status;
    // The log-in ended or the page's token expired: loading the page again shows the log-in or gets a fresh token.
    if (status === 401 || status === 419) {
        window.location.reload();
        return;
    }
    showProblem(messageFor(status));
});

document.body.addEventListener('htmx:sendError', () => {
    showProblem('BMS could not be reached. Check your connection and try again.');
});

document.body.addEventListener('htmx:timeout', () => {
    showProblem('BMS took too long to answer. Reload the page to see whether the change was saved.');
});

document.body.addEventListener('htmx:afterRequest', (event) => {
    if ((event as CustomEvent<{ successful: boolean }>).detail.successful) {
        clearProblem();
    }
});

// After a panel or row is swapped, focus would be lost with the old element: move it to the problem
// shown in the new one, or else to the new element itself, so keyboard and screen reader users keep their place.
let swappedId: string | null = null;

document.body.addEventListener('htmx:beforeSwap', (event) => {
    const target = (event as CustomEvent<{ target: Element }>).detail.target;
    swappedId = target.id !== '' ? target.id : null;
});

document.body.addEventListener('htmx:afterSettle', () => {
    if (swappedId === null) {
        return;
    }
    const swapped = document.getElementById(swappedId);
    swappedId = null;
    if (!swapped) {
        return;
    }
    const problem = swapped.querySelector<HTMLElement>('[role="alert"]');
    if (problem) {
        problem.focus();
        return;
    }
    const active = document.activeElement;
    if (active === null || active === document.body || !active.isConnected) {
        if (!(swapped instanceof HTMLElement)) {
            return;
        }
        swapped.tabIndex = -1;
        swapped.focus({ preventScroll: true });
    }
});

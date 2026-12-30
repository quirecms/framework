// Forms never lose what was typed without a word. For every form of an admin page that's sent with POST and has a
// field to fill in, extensions' included:
//
// - a link, a shortcut or another form asks first, and closing the tab asks with the browser's own question;
// - after Back and Forward, which can't be asked about, what was typed is put back, from this tab's sessionStorage.
//
// Attributes (see docs/extensions.md, "Text that isn't saved yet"):
//   <form data-unsaved="off">      saves by itself, or only carries a selection: left alone
//   <form data-unsaved="private">  asks, and never keeps what was typed, only that something was
//   <form data-unsaved="rows">     its fields go by position: nothing is put back into another version
//   <form data-unsaved="saves">    sends on what another form held, e.g. after a question
//   <… data-unsaved="keep">        and <meta name="quire-unsaved" content="keep">: nothing was saved on the way here
//   <input data-unsaved-version>   the version of what the form changes, only compared
//   <input data-unsaved-field>     a hidden field that holds what a person chose

const KEY = 'quire-unsaved';
const LIMIT = 256 * 1024;
// What a field holds now is said beside its name when it fits there
const SHORT = 60;
// Milliseconds until the line's words are there: a live region speaks what changes in it
const SAID_AFTER = 50;
const DAY = 24 * 60 * 60 * 1000;
const NOT_TYPED = ['submit', 'button', 'reset', 'image'];

/** The page's forms: { form, key, mark, action, mode, version, origins, labels, secrets, unplaced, sent, forgotten } */
let guards = [];
let page = null;
// Seeing the admin as someone else, nothing goes to the storage: only this, until the page is reloaded
let memory = null;
// The page is being left by a form that was sent, or a link already asked about
let passing = false;
let signingOut = false;
let asking = false;
let restoring = false;
let refused = null;

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const tidy = (text) => (text ?? '').replace(/\s+/g, ' ').trim();
const word = (name) => page.texts[name] ?? name;

// --- Fields -----------------------------------------------------------------------------------------------------

const isSecret = (control) => ['password', 'file'].includes(control.type) || /(^|\s)(\S*-password|one-time-code|cc-\S+)$/i.test(control.getAttribute('autocomplete') ?? '');

/** The form's fields by a name that stays the same from page to page: radio buttons are one field. */
function fieldsOf(form) {
    const fields = new Map();
    const count = {};

    for (const control of form.elements) {
        if (!control.name || !(control instanceof HTMLInputElement || control instanceof HTMLSelectElement || control instanceof HTMLTextAreaElement)
            || NOT_TYPED.includes(control.type) || control.matches(':disabled') || control.readOnly
            || (control.type === 'hidden' && !control.hasAttribute('data-unsaved-field'))) {
            continue;
        }

        if (control.type === 'radio') {
            const key = `radio ${control.name}`;
            fields.get(key)?.controls.push(control) ?? fields.set(key, { key, controls: [control] });
            continue;
        }

        const name = control.type === 'checkbox' ? `check ${control.name} ${control.value}` : `field ${control.name}`;
        count[name] = (count[name] ?? 0) + 1;
        const key = `${name} ${count[name]}`;
        fields.set(key, { key, controls: [control] });
    }

    return fields;
}

function valueOf({ controls: [control, ...others] }) {
    switch (control.type) {
        case 'radio': return [control, ...others].find((radio) => radio.checked)?.value ?? null;
        case 'checkbox': return control.checked;
        case 'select-one':
        case 'select-multiple': return [...control.selectedOptions].map((option) => option.value);
        default: return control.value;
    }
}

/** The value the page was rendered with. */
function renderedOf({ controls: [control, ...others] }) {
    switch (control.type) {
        case 'radio': return [control, ...others].findLast((radio) => radio.defaultChecked)?.value ?? null;
        case 'checkbox': return control.defaultChecked;
        case 'select-multiple': return [...control.options].filter((option) => option.defaultSelected).map((option) => option.value);
        case 'select-one': {
            const options = [...control.options];
            const chosen = options.findLast((option) => option.defaultSelected) ?? (control.size > 1 ? null : options.find((option) => !option.disabled));

            return chosen ? [chosen.value] : [];
        }
        case 'textarea': return control.defaultValue;
        case 'hidden': return control.value;
        case 'file': return '';
        default: {
            // As the browser writes it: 10:00:00 is 10:00 in a time field, and no color is black
            const probe = document.createElement('input');
            probe.type = control.type;
            ['min', 'max', 'step'].forEach((name) => control.hasAttribute(name) && probe.setAttribute(name, control.getAttribute(name)));
            probe.setAttribute('value', control.defaultValue);

            return probe.value;
        }
    }
}

/** Puts a value into a field, and tells its widget with a "change" event. False when the field can't take it. */
function put({ controls }, value, texts = []) {
    const [control] = controls;
    let changed = control;

    if (control.type === 'radio') {
        changed = controls.find((radio) => radio.value === value);

        if (value !== null && !changed) {
            return false;
        }

        controls.forEach((radio) => { radio.checked = radio === changed; });
        changed ??= control;
    } else if (control.type === 'checkbox') {
        control.checked = value;
    } else if (control instanceof HTMLSelectElement) {
        const options = [...control.options];
        const missing = value.filter((one) => !options.some((option) => option.value === one));

        // A list that's searched has only some of its choices on the page
        if (missing.length > 0 && !control.closest('[data-combobox-url-value]')) {
            return false;
        }

        missing.forEach((one) => control.add(new Option(texts[value.indexOf(one)] ?? one, one)));
        [...control.options].forEach((option) => { option.selected = value.includes(option.value); });
    } else {
        control.value = value;
    }

    changed.dispatchEvent(new Event('change', { bubbles: true }));

    return true;
}

function labelOf(guard, { controls: [control] }) {
    const legend = control.closest('fieldset')?.querySelector('legend');
    const label = control.type === 'radio' ? legend : control.labels?.[0]
        ?? (control.id ? document.querySelector(`label[for="${CSS.escape(`${control.id}-type`)}"]`) : null)
        ?? control.closest('.q-field')?.querySelector('label, legend');
    const name = tidy(label?.textContent) || control.getAttribute('aria-label') || control.name;
    // "Order" of which field: the row says
    const row = guard.mode === 'rows' ? tidy(control.closest('li')?.querySelector('legend')?.textContent) : '';

    return row ? `${row}, ${name}` : name;
}

/** The value in words, to read and to copy. */
function wordsOf({ controls }) {
    const [control] = controls;

    if (control.type === 'radio') {
        const chosen = controls.find((radio) => radio.checked);

        return [tidy(chosen?.labels?.[0]?.textContent) || chosen?.value || ''];
    }

    if (control instanceof HTMLSelectElement) {
        return [...control.selectedOptions].map((option) => tidy(option.textContent));
    }

    return [control.type === 'checkbox' ? word(control.checked ? 'yes' : 'no') : control.value];
}

function changedFields(guard) {
    return [...fieldsOf(guard.form).values()].filter((field) => {
        if (!guard.origins.has(field.key)) {
            guard.origins.set(field.key, renderedOf(field));
        }

        return !same(valueOf(field), guard.origins.get(field.key));
    });
}

// Filled in by the page beside what's typed, e.g. the passage a comment is about: kept with it, and nothing on its own
const isContext = ({ controls: [control] }) => control.dataset.unsavedField === 'context';
const typedFields = (guard) => changedFields(guard).filter((field) => !isContext(field));
const isChanged = (guard) => !guard.forgotten && guard.form.isConnected && (guard.always || typedFields(guard).length > 0);
const isSecretOf = (guard, field) => field.controls.some((control) => guard.secrets.has(control) || isSecret(control));

// --- What's kept ------------------------------------------------------------------------------------------------

function read() {
    if (page.seeingAs) {
        return memory ??= { forms: {} };
    }

    memory = null;

    try {
        const store = JSON.parse(sessionStorage.getItem(KEY));

        if (store?.user === page.user) {
            store.forms = Object.fromEntries(Object.entries(store.forms).filter(([, record]) => Date.now() - record.time < DAY));

            return store;
        }
    } catch {
        // No storage, or not ours: as if nothing was kept
    }

    return { user: page.user, forms: {} };
}

function write(store) {
    if (page.seeingAs) {
        memory = store;

        return true;
    }

    try {
        if (Object.keys(store.forms).length === 0) {
            sessionStorage.removeItem(KEY);
        } else {
            sessionStorage.setItem(KEY, JSON.stringify(store));
        }

        return true;
    } catch {
        return false;
    }
}

const drop = (store, guard) => [guard.key, guard.mark].forEach((key) => delete store.forms[key]);

/** Keeps what the form has that isn't saved, and gives the name it's kept under, or null when there's nothing. */
function keep(store, guard) {
    drop(store, guard);

    if (!isChanged(guard) && (guard.forgotten || guard.unplaced.length === 0)) {
        write(store);

        return null;
    }

    const changed = changedFields(guard);
    const kept = changed.filter((field) => !isSecretOf(guard, field)).map((field) => ({
        key: field.key,
        label: labelOf(guard, field),
        value: valueOf(field),
        words: wordsOf(field),
        was: guard.origins.get(field.key),
    }));
    const fields = [...guard.unplaced, ...kept];

    if (guard.mode !== 'private' && !page.seeingAs && fields.length > 0) {
        store.forms[guard.key] = { time: Date.now(), action: guard.action, version: guard.version, more: kept.length < changed.length, fields };

        if (JSON.stringify(store).length <= LIMIT && write(store)) {
            return guard.key;
        }

        delete store.forms[guard.key];
    }

    // Nothing of it, only that there was something, and in how many fields
    store.forms[guard.mark] = { time: Date.now(), action: guard.path, nothing: true, count: guard.unplaced.length + changed.filter((field) => !isContext(field)).length };
    write(store);

    return guard.mark;
}

/** On the way out: what isn't saved is kept, and what is gone on purpose isn't. */
function keepAll() {
    if (!page) {
        return;
    }

    if (signingOut) {
        write({ user: page.user, forms: {} });

        return;
    }

    const store = read();
    guards.filter((guard) => !guard.sent).forEach((guard) => keep(store, guard));
    write(store);
}

// --- The line above a form --------------------------------------------------------------------------------------

function button(text, action, plain = false) {
    const element = document.createElement('button');
    element.type = 'button';
    element.className = plain ? 'q-link-btn' : 'q-btn q-btn--ghost q-btn--sm';
    element.textContent = text;
    element.addEventListener('click', action);

    return element;
}

/** Shows the line: { text, labels: [changed meanwhile], more: [sentences], fields: [not put back], heading, buttons }. */
function say(guard, { text, more = [], labels = [], fields = [], heading = null, buttons = [], warn = false }) {
    if (!guard.line) {
        guard.line = document.createElement('div');
        const first = [...guard.form.elements].find((control) => control.type !== 'hidden');

        // Inside the form, whose place on the page may be a column. One whose fields are elsewhere, e.g. a comment's,
        // is empty: beside the first of them
        if (first && !guard.form.contains(first)) {
            (first.closest('.q-field') ?? first).before(guard.line);
        } else {
            guard.form.prepend(guard.line);
        }
    }

    guard.line.className = `q-notice unsaved-line${warn ? ' q-notice--warning' : ''}`;
    const status = document.createElement('div');
    status.className = 'unsaved-line__status';
    status.setAttribute('role', 'status');
    const parts = [status];
    const paragraph = (words) => {
        const element = document.createElement('p');
        element.textContent = words;

        return element;
    };
    const list = (entries) => {
        const element = document.createElement('ul');
        element.append(...entries.map((entry) => {
            const item = document.createElement('li');
            item.append(...entry);

            return item;
        }));

        return element;
    };

    // The sentence leads into the list of what changed, so others come after it
    const said = labels.length > 0
        ? [paragraph(text), list(labels.map((label) => [label])), ...(more.length > 0 ? [paragraph(more.join(' '))] : [])]
        : [paragraph([text, ...more].join(' '))];

    if (fields.length > 0) {
        if (heading) {
            parts.push(paragraph(heading));
        }

        parts.push(list(fields.map((field) => {
            const label = document.createElement('strong');
            label.textContent = `${field.label}: `;
            const value = document.createElement('span');
            value.className = 'unsaved-line__text';
            value.textContent = field.words.join(', ');

            return [label, value];
        })));
    }

    const actions = document.createElement('p');
    actions.className = 'q-inline';

    if (fields.length > 0) {
        const copied = document.createElement('span');
        copied.setAttribute('role', 'status');
        actions.append(button(word('copy'), async () => {
            copied.textContent = '';
            await navigator.clipboard.writeText(fields.map((field) => `${field.label}: ${field.words.join(', ')}`).join('\n'));
            copied.textContent = word('copied');
        }), copied);
    }

    actions.append(...buttons);
    parts.push(actions);
    guard.line.replaceChildren(...parts);
    // A live region speaks what changes in it, so its words come after it
    setTimeout(() => status.replaceChildren(...said), SAID_AFTER);
}

function discard(guard, line) {
    const typedValues = typedFields(guard).map((field) => [field.key, valueOf(field), wordsOf(field)]);
    // What the page filled in beside it, e.g. the passage of a comment, which may be another by the time of "Undo".
    // It goes first, as the widget of what's typed reads it
    const context = [...fieldsOf(guard.form).values()].filter(isContext).map((field) => [field.key, valueOf(field), wordsOf(field)]);
    const { unplaced } = guard;
    const all = (entries) => {
        const fields = fieldsOf(guard.form);
        entries.forEach(([key, value, words]) => fields.has(key) && !fields.get(key).controls.some((control) => control.type === 'file' && value !== '') && put(fields.get(key), value, words));
    };
    all(typedValues.map(([key]) => [key, guard.origins.get(key)]));
    guard.unplaced = [];
    const { always } = guard;
    guard.always = false;
    const store = read();
    drop(store, guard);
    write(store);

    const undo = button(word('undo'), () => {
        all([...context, ...typedValues]);
        guard.unplaced = unplaced;
        guard.always = always;
        const again = discardButton(guard, line);
        say(guard, { ...line, buttons: [again] });
        again.focus();
    });
    say(guard, { text: word('discarded'), buttons: [undo] });
    undo.focus();
}

/** Cancelled: the form is as it was opened, e.g. a setting's small one, which only closes. */
export function cancelForm(form) {
    const guard = guards.find((one) => one.form === form);

    if (guard) {
        const fields = fieldsOf(form);
        changedFields(guard).forEach(({ key }) => put(fields.get(key), guard.origins.get(key)));
    }
}

const discardButton = (guard, line) => button(word('discard'), () => discard(guard, line));

/** Puts back what was kept of a form, and says so above it. */
function putBack(guard, record) {
    if (record.nothing) {
        // After a full page load the browser may have filled in all of it again
        if (record.count > 0 && typedFields(guard).length >= record.count) {
            return;
        }

        const close = button(word('close'), () => {
            guard.line.remove();
            guard.line = null;
            (guard.form.querySelector('input:not([type=hidden]), select, textarea') ?? document.querySelector('main'))?.focus();
        });
        reveal(guard);
        say(guard, { text: guard.form.dataset.unsavedLost ?? word('lost'), buttons: [close], warn: true });

        return;
    }

    // An empty one is a version too: that of a site before its first change
    const another = record.version !== null && guard.version !== null && record.version !== guard.version;

    if (another && guard.mode === 'rows') {
        guard.unplaced = record.fields;
        show(guard, { text: word('rows'), fields: record.fields, warn: true });

        return;
    }

    const fields = fieldsOf(guard.form);
    const labels = [];
    let placed = 0;

    for (const kept of record.fields) {
        const field = fields.get(kept.key);
        const now = field ? wordsOf(field).join(', ') : '';

        if (field && same(valueOf(field), kept.value)) {
            continue;
        }

        if (!field || !put(field, kept.value, kept.words)) {
            guard.unplaced.push(kept);
            continue;
        }

        placed++;

        // Someone else saved another value there since: theirs is what the form opened with
        if (!same(guard.origins.get(kept.key), kept.was)) {
            labels.push(now !== '' && now.length <= SHORT ? word('now').replace('{label}', () => kept.label).replace('{value}', () => now) : kept.label);
        }
    }

    const gone = guard.unplaced;
    const heading = gone.length === 0 ? null : word(gone.length === 1 ? 'gone' : 'goneMany');
    const more = record.more ? [word('secrets')] : [];
    const stale = another || labels.length > 0;

    if (placed > 0) {
        show(guard, { text: word(labels.length > 1 ? 'staleFields' : (labels.length === 1 ? 'staleField' : (stale ? 'stale' : 'kept'))), more, labels, fields: gone, heading, warn: stale || gone.length > 0 });
    } else if (gone.length > 0) {
        show(guard, { text: heading, more, fields: gone, warn: true });
    }
}

function show(guard, line) {
    reveal(guard);
    say(guard, { ...line, buttons: [discardButton(guard, line)] });
}

/** Opens what the form is folded into, so that it's seen. */
function reveal(guard) {
    for (let fold = guard.form.closest('details'); fold; fold = fold.parentElement.closest('details')) {
        fold.open = true;
    }

    guard.form.closest('[popover]:not(:popover-open)')?.showPopover();
}

/**
 * Brings the first line into view, below the bar at the top: Back and Forward go to where the page was scrolled to,
 * which on a long form is far from it. The focus stays where it is.
 */
function bringIntoView() {
    const line = guards.find((guard) => guard.line)?.line;

    if (!line) {
        return;
    }

    const edge = (selector, side, otherwise) => {
        const bar = document.querySelector(selector);

        return bar && ['sticky', 'fixed'].includes(getComputedStyle(bar).position) ? bar.getBoundingClientRect()[side] : otherwise;
    };
    const top = Math.max(0, edge('.q-topbar', 'bottom', 0));
    const rail = edge('.q-rail', 'top', window.innerHeight);
    // The menu is at the bottom on phones, and beside the page elsewhere
    const bottom = rail > top ? rail : window.innerHeight;
    const box = line.getBoundingClientRect();

    if (box.top < top || box.bottom > bottom) {
        window.scrollBy({ top: box.top - top - 16, behavior: 'instant' });
    }
}

// --- Asking -----------------------------------------------------------------------------------------------------

async function ask(changed) {
    if (asking) {
        return false;
    }

    asking = true;
    const dialog = document.importNode(document.getElementById('quire-unsaved').content.querySelector('dialog'), true);
    dialog.addEventListener('click', (event) => {
        const answer = event.target.closest('[data-answer]')?.dataset.answer;

        if (answer) {
            dialog.close(answer);
        }
    });
    document.body.append(dialog);
    dialog.showModal();
    // Esc closes it without an answer, which stays
    await new Promise((resolve) => { dialog.addEventListener('close', resolve, { once: true }); });
    asking = false;
    dialog.remove();

    if (dialog.returnValue !== 'leave') {
        const [guard] = changed;
        // The box at the top would lie over the form
        const search = document.querySelector('.intent-dialog[open]');
        search?.close();
        // A click outside, or a dialog, closed the small form it's about
        guard.form.closest('[popover]:not(:popover-open)')?.showPopover();

        if (search) {
            (guard.at?.isConnected ? guard.at : typedFields(guard)[0]?.controls[0])?.focus();
        }

        return false;
    }

    changed.forEach((guard) => { guard.forgotten = true; });

    return true;
}

document.addEventListener('turbo:before-visit', async (event) => {
    const { url } = event.detail;
    const changed = passing ? [] : guards.filter(isChanged);

    if (changed.length === 0) {
        return;
    }

    event.preventDefault();
    const [address, place] = url.split('#');

    // A place on this page, e.g. the field an error is about: Turbo would fetch the page again for it
    if (place && address === location.href.split('#')[0]) {
        // Chosen in the box at the top: it makes way
        document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
        location.hash = place;
        document.getElementById(decodeURIComponent(place))?.focus();

        return;
    }

    if (await ask(changed)) {
        window.Turbo.visit(url);
    }
});

// Before Turbo, and before the page's own scripts
window.addEventListener('submit', async (event) => {
    const { target, submitter } = event;

    if (!page || (submitter?.getAttribute('formmethod') ?? target.getAttribute('method')) === 'dialog' || (submitter?.getAttribute('formtarget') ?? target.getAttribute('target') ?? '_self') !== '_self') {
        return;
    }

    const last = target.dataset.unsaved === 'saves' ? read().last : null;
    const changed = guards.filter((guard) => guard.form !== target && ![guard.key, guard.mark].includes(last) && isChanged(guard));

    if (changed.length === 0) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    // Some hidden fields are there only while the form is sent
    const passed = [...target.elements].filter((control) => control.type === 'hidden');

    if (await ask(changed)) {
        const added = passed.filter((control) => !control.isConnected);
        target.append(...added);
        target.requestSubmit(submitter);
        added.forEach((control) => control.remove());
    }
}, true);

window.addEventListener('beforeunload', (event) => {
    if (!passing && guards.some(isChanged)) {
        event.preventDefault();
    }

    passing = false;
});

// --- Sending ----------------------------------------------------------------------------------------------------

/** Kept while it's sent: the next page says whether it was saved. */
function sending(target) {
    passing = true;

    if (!page) {
        return;
    }

    const store = read();
    const guard = guards.find((one) => one.form === target);

    if (guard) {
        store.last = keep(store, guard);
        store.sent = store.last;
        guard.sent = true;
        write(store);
    } else if (target.dataset.unsaved === 'saves' && store.forms[store.last]) {
        store.sent = store.last;
        guards.filter((one) => [one.key, one.mark].includes(store.last)).forEach((one) => { one.sent = true; });
        write(store);
    }
}

/** It wasn't saved: what's typed is still only here. */
function notSent() {
    const store = read();
    store.sent = null;
    write(store);
    guards.forEach((guard) => { guard.sent = false; guard.forgotten = false; });
}

document.addEventListener('turbo:submit-start', (event) => sending(event.target));
window.addEventListener('submit', (event) => {
    // One that Turbo leaves to the browser
    if (!event.defaultPrevented && (event.submitter?.getAttribute('formtarget') ?? event.target.getAttribute('target') ?? '_self') === '_self' && event.target.getAttribute('method') !== 'dialog') {
        sending(event.target);
    }
});

const outside = (url) => {
    const root = document.querySelector('meta[name="turbo-root"]')?.content ?? '/';
    const { origin, pathname } = new URL(url, location.href);

    return origin !== location.origin || !(pathname === root || pathname.startsWith(`${root.replace(/\/$/, '')}/`));
};

document.addEventListener('turbo:before-fetch-response', (event) => {
    if (!page || !(event.target instanceof HTMLFormElement)) {
        return;
    }

    const { response } = event.detail.fetchResponse;

    if (response.status >= 400) {
        const guard = guards.find((one) => one.form === event.target);
        refused = guard ? { key: guard.key, origins: guard.origins } : null;
        notSent();
    } else if (response.redirected && outside(response.url)) {
        // Signed out meanwhile: the way to the sign-in isn't a save
        notSent();
    }
}, true);
document.addEventListener('turbo:submit-end', (event) => {
    if (!event.detail.success) {
        passing = false;

        if (page && !event.detail.fetchResponse) {
            notSent();
        }
    } else if (event.target.closest('turbo-frame')) {
        passing = false;
    }
});

// --- Pages ------------------------------------------------------------------------------------------------------

function guarded(element, main) {
    return main?.contains(element) && element.method === 'post' && !['off', 'saves'].includes(element.dataset.unsaved) && fieldsOf(element).size > 0;
}

function start(first = false) {
    passing = false;
    signingOut = false;
    const template = document.getElementById('quire-unsaved');
    page = template ? { user: template.dataset.user, seeingAs: template.hasAttribute('data-seeing-as'), signOut: template.dataset.signOut, refused: template.hasAttribute('data-refused'), texts: JSON.parse(template.dataset.texts) } : null;

    if (!page) {
        guards = [];

        return;
    }

    const store = read();
    const navigation = first ? performance.getEntriesByType('navigation')[0] : null;
    // The page itself says so (RefusedPageListener): not every browser tells the status it came with
    const wrong = refused !== null || (first && page.refused);

    if (store.sent) {
        // Saved, unless something says it wasn't. When in doubt it's kept: what the page already has is dropped below
        const unsure = wrong || restoring || document.querySelector('meta[name="quire-unsaved"][content="keep"], [data-unsaved="keep"]')
            || (navigation && (navigation.type !== 'navigate' || (document.referrer && outside(document.referrer))));

        if (!unsure) {
            delete store.forms[store.sent];
            store.last = null;
        }

        store.sent = null;
    }

    const main = document.querySelector('main');
    const seen = {};
    guards = [...document.forms].filter((element) => guarded(element, main)).map((element) => {
        const action = new URL(element.getAttribute('action') || location.href, location.href);
        const which = `${action.pathname}${action.search}`;
        seen[action.pathname] = (seen[action.pathname] ?? 0) + 1;
        const name = element.id || seen[action.pathname];
        const fields = fieldsOf(element);
        const guard = {
            form: element,
            // The address of what's kept says which item; that of the mark says nothing of what was searched for
            key: `text ${location.pathname}${location.search} ${which} ${name}`,
            mark: `mark ${location.pathname} ${action.pathname} ${name}`,
            action: which,
            path: action.pathname,
            mode: element.dataset.unsaved ?? '',
            version: element.querySelector('[data-unsaved-version]')?.value ?? null,
            origins: new Map([...fields].map(([key, field]) => [key, renderedOf(field)])),
            // A password shown is a text field: what's secret is decided now
            secrets: new WeakSet([...element.elements].filter(isSecret)),
            unplaced: [],
            line: null,
            // The field last typed in
            at: null,
            always: false,
            sent: false,
            forgotten: false,
        };

        if (guard.mode === 'private') {
            guard.key = guard.mark;
        }

        return guard;
    });

    for (const guard of guards) {
        // A refused form comes back with what was typed as its values: they're still not saved
        if (refused?.key === guard.key) {
            refused.origins.forEach((value, key) => guard.origins.has(key) && guard.origins.set(key, value));
            continue;
        }

        const last = wrong && first && store.last ? store.forms[store.last] : null;

        if (last && last.action === (last.nothing ? guard.path : guard.action)) {
            const record = last;
            [guard.key, guard.mark] = record.nothing ? [guard.key, store.last] : [store.last, guard.mark];
            guard.always = Boolean(record.nothing);
            record.fields?.forEach((field) => guard.origins.has(field.key) && guard.origins.set(field.key, field.was));
            continue;
        }

        const record = store.forms[guard.key] ?? store.forms[guard.mark];

        if (record?.nothing && first) {
            // Not looked at yet, so what's stored stays as it is, also when the page is left before that
            guard.sent = true;
            filledIn().then(() => {
                // A link was faster than the page: its note is for the next time
                if (!guards.includes(guard)) {
                    return;
                }

                guard.sent = false;
                const now = read();
                drop(now, guard);
                write(now);
                fresh();
                putBack(guard, record);
                setTimeout(bringIntoView, SAID_AFTER + 10);
            });
        } else if (record) {
            drop(store, guard);
            fresh();
            putBack(guard, record);
        }
    }

    write(store);
    refused = null;
    restoring = false;
}

/** When the browser has filled in what it remembers of a page it loaded whole: after "load", before "pageshow". */
function filledIn() {
    return new Promise((resolve) => {
        if (document.readyState === 'complete') {
            setTimeout(resolve);
        } else {
            window.addEventListener('pageshow', () => setTimeout(resolve), { once: true });
        }
    });
}

/** Back shows the page as the server has it now, not a copy of it. */
function fresh() {
    window.Turbo?.cache.clear();
    window.Turbo?.cache.exemptPageFromCache();
}

const typed = (event) => {
    const guard = guards.find((one) => one.form === event.target.form);

    if (guard) {
        guard.forgotten = false;
        guard.sent = false;
        guard.at = event.target;

        if (isChanged(guard)) {
            fresh();
        }
    }

    signingOut = false;
};

document.addEventListener('input', typed);
document.addEventListener('change', typed);
document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[href]');
    signingOut = Boolean(page && link && link.pathname === page.signOut && !event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey);
});

document.addEventListener('click', (event) => {
    const cancel = event.target.closest?.('button[popovertargetaction="hide"]');

    if (cancel?.form) {
        cancelForm(cancel.form);
    }
});

// Turbo fetches a link's page ahead when the mouse rests on it: what's put back is compared with the page as it's now
document.addEventListener('turbo:before-prefetch', (event) => {
    const { pathname, search } = new URL(event.target.href, location.href);

    if (page && Object.keys(read().forms).some((key) => key.startsWith(`text ${pathname}${search} `))) {
        event.preventDefault();
    }
});

document.addEventListener('turbo:visit', (event) => {
    refused = null;
    restoring = event.detail.action === 'restore';
});
// After the page went to where it was scrolled to
document.addEventListener('turbo:load', () => {
    requestAnimationFrame(bringIntoView);
    // Its words make it higher
    setTimeout(bringIntoView, SAID_AFTER + 10);
});
document.addEventListener('turbo:before-render', keepAll);
document.addEventListener('turbo:render', () => {
    if (document.documentElement.hasAttribute('data-turbo-preview')) {
        guards = [];
    } else {
        start();
    }
});
window.addEventListener('pagehide', keepAll);
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        passing = false;
        signingOut = false;
        guards.forEach((guard) => { guard.sent = false; });
    }
});

if (document.readyState === 'complete') {
    start(true);
} else {
    document.addEventListener('DOMContentLoaded', () => start(true), { once: true });
}

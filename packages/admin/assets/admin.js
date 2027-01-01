// The admin's JavaScript. Pages work without it; Turbo makes moving between them fast, and Stimulus
// controllers add behaviour to elements (data-controller="…").
// Both are npm packages, which the site downloads (see "extra.quire.importmap" in composer.json).
// Scales of Open Props (sizes, radii, easings) that Quire UI's tokens use; rendered as <link> tags,
// so they apply without JavaScript too.
import 'open-props/sizes.min.css';
import 'open-props/borders.min.css';
import 'open-props/easings.min.css';
import '@hotwired/turbo';
import { Application, Controller } from '@hotwired/stimulus';
import { cancelForm } from './unsaved.js';

const application = Application.start();

// Extensions register controllers on window.QuireAdmin, whether their script runs before or after this
// one. A controller is given as a function that receives Stimulus's Controller class and returns the
// controller's class:
//
//     (window.QuireAdmin ??= { controllers: [] }).controllers.push(
//         ['acme-chart', (Controller) => class extends Controller { connect() { … } }],
//     );
const pending = window.QuireAdmin?.controllers ?? [];
const register = ([name, define]) => application.register(name, define.prototype instanceof Controller ? define : define(Controller));

window.QuireAdmin = {
    application,
    Controller,
    controllers: {
        push: (...entries) => entries.forEach(register),
    },
};

window.QuireAdmin.controllers.push(...pending);

// Menus (details.q-menu) close as menus do: on a click or the focus elsewhere, and on Esc, which gives
// the focus back to their button. Without JavaScript, they close with their button.
const closeMenus = (except = null) => {
    document.querySelectorAll('details.q-menu[open]').forEach((menu) => {
        if (!menu.contains(except)) {
            menu.open = false;
        }
    });
};

document.addEventListener('click', (event) => closeMenus(event.target));
document.addEventListener('focusin', (event) => closeMenus(event.target));
document.addEventListener('keydown', (event) => {
    const menu = event.key === 'Escape' ? document.activeElement?.closest('details.q-menu[open]') ?? document.querySelector('details.q-menu[open]') : null;

    if (menu) {
        event.preventDefault();
        menu.open = false;
        menu.querySelector('summary')?.focus();
    }
});
// Turbo keeps a copy of the page to show on "Back": with its menus closed.
document.addEventListener('turbo:before-cache', () => closeMenus());

// A menu inside something that scrolls (a table's frame) would be cut off by it: its panel is placed
// over the page instead (position: fixed), and so does one that would pass the window's right edge, below its button, or above when there's no room below
// (the bars at the top, and at the bottom on phones, taken away).
const clipped = (element) => {
    for (let parent = element.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
        if (getComputedStyle(parent).overflowX !== 'visible' || getComputedStyle(parent).overflowY !== 'visible') {
            return true;
        }
    }

    return false;
};

const placeMenu = (menu) => {
    const panel = menu.querySelector('.q-menu__panel');

    if (!panel || !menu.open || (panel.style.position !== 'fixed' && !clipped(menu) && panel.getBoundingClientRect().right <= document.documentElement.clientWidth)) {
        return;
    }

    const button = menu.querySelector('summary').getBoundingClientRect();
    const gap = 4;
    panel.style.position = 'fixed';
    panel.style.margin = '0';
    panel.style.right = 'auto';
    panel.style.bottom = 'auto';
    const { width, height } = panel.getBoundingClientRect();
    // The top bar sticks to the top; on phones the menu is a bar fixed at the bottom.
    const edge = (selector, position, side, fallback) => {
        const bar = document.querySelector(selector);

        return bar && getComputedStyle(bar).position === position && bar.getClientRects().length > 0 ? bar.getBoundingClientRect()[side] : fallback;
    };
    const top = Math.max(0, edge('.q-topbar', 'sticky', 'bottom', 0));
    const bottom = Math.min(window.innerHeight, edge('.q-rail', 'fixed', 'top', window.innerHeight));
    const below = button.bottom + gap + height <= bottom || button.top - gap - height < top;
    const left = panel.classList.contains('q-menu__panel--end') ? button.right - width : button.left;
    panel.style.top = `${below ? button.bottom + gap : button.top - gap - height}px`;
    panel.style.left = `${Math.max(gap, Math.min(left, window.innerWidth - width - gap))}px`;
};

document.addEventListener('toggle', (event) => {
    const menu = event.target;

    if (!(menu instanceof HTMLDetailsElement) || !menu.classList.contains('q-menu')) {
        return;
    }

    const panel = menu.querySelector('.q-menu__panel');

    if (menu.open) {
        placeMenu(menu);
    } else if (panel) {
        ['position', 'margin', 'top', 'left', 'right', 'bottom'].forEach((property) => panel.style.removeProperty(property));
    }
}, true);

const placeMenus = () => document.querySelectorAll('details.q-menu[open]').forEach(placeMenu);
window.addEventListener('scroll', placeMenus, { capture: true, passive: true });
window.addEventListener('resize', placeMenus);

// A link can lead into a fold, e.g. to a theme's setting. The browser opens it when it loads the page, but not
// when Turbo does.
let comesBackTo = '';
const openFold = () => {
    const id = window.location.hash.slice(1) || comesBackTo;
    let target = null;
    comesBackTo = '';

    try {
        target = document.getElementById(decodeURIComponent(id));
    } catch {
        // Not an address of ours
    }

    let fold = target?.closest('details:not([open])');

    if (!fold) {
        return;
    }

    // A fold can be in another
    for (; fold; fold = fold.parentElement.closest('details:not([open])')) {
        fold.open = true;
    }

    target.scrollIntoView({ block: 'center' });
};
// A form in a fold comes back to its own value, but fetch() doesn't say that part of the address.
document.addEventListener('turbo:submit-end', (event) => {
    const back = event.target.querySelector('input[name=back]')?.value ?? '';
    comesBackTo = event.detail.success ? back.split('#')[1] ?? '' : '';
});
document.addEventListener('turbo:load', openFold);
window.addEventListener('hashchange', openFold);

// Content lists. Without JavaScript, the selection bar is a menu of actions and an "Apply" button.
// With it, the bar shows when something is selected, says how many items each action applies to, and
// offers every item that matches; keys select (x, ⇧x for a range), move (j, k) and edit (e).
application.register('content-list', class extends Controller {
    static targets = ['all', 'item', 'row', 'edit', 'bar', 'summary', 'extra', 'buttons', 'action', 'menu', 'matching', 'allMatching'];

    // labels: { selected: "{count} selected on this page.", matching: "All {count} that match are selected." }
    static values = { total: Number, labels: Object };

    connect() {
        if (this.hasAllTarget) {
            this.allTarget.hidden = false;
        }

        if (this.hasMenuTarget) {
            this.menuTarget.hidden = true;
            this.barTarget.classList.add('is-enhanced');
        }

        this.cursor = -1;
        this.last = null;
        document.addEventListener('keydown', this.keys);
        this.update();
    }

    disconnect() {
        document.removeEventListener('keydown', this.keys);
    }

    toggleAll() {
        this.itemTargets.forEach((checkbox) => { checkbox.checked = this.allTarget.checked; });
        this.matching = false;
        this.update();
    }

    selectMatching() {
        this.itemTargets.forEach((checkbox) => { checkbox.checked = true; });
        this.matching = true;
        this.update();
    }

    clear() {
        this.itemTargets.forEach((checkbox) => { checkbox.checked = false; });
        this.matching = false;
        this.update();
    }

    update(event) {
        // ⇧ with a click selects the range from the last one chosen.
        if (event?.shiftKey && this.last && event.target !== this.last) {
            const boxes = this.itemTargets;
            const [from, to] = [boxes.indexOf(this.last), boxes.indexOf(event.target)].sort((a, b) => a - b);
            boxes.slice(from, to + 1).forEach((checkbox) => { checkbox.checked = event.target.checked; });
        }

        if (event?.target && this.itemTargets.includes(event.target)) {
            this.last = event.target;
            this.matching = this.matching && event.target.checked;
        }

        const selected = this.itemTargets.filter((checkbox) => checkbox.checked);

        if (this.hasAllTarget) {
            this.allTarget.checked = selected.length > 0 && selected.length === this.itemTargets.length;
            this.allTarget.indeterminate = selected.length > 0 && selected.length < this.itemTargets.length;
        }

        this.rowTargets.forEach((row) => row.classList.toggle('is-selected', row.querySelector('input[type=checkbox]')?.checked ?? false));

        if (!this.hasBarTarget) {
            return;
        }

        const labels = this.labelsValue;
        this.allMatchingTarget.value = this.matching ? '1' : '0';
        this.barTarget.classList.toggle('is-active', selected.length > 0);
        this.extraTarget.hidden = selected.length === 0;
        this.buttonsTarget.hidden = selected.length === 0;

        if (this.hasMatchingTarget) {
            this.matchingTarget.hidden = this.matching || selected.length === 0;
        }

        this.summaryTarget.textContent = selected.length === 0
            ? (labels.none ?? '')
            : (this.matching ? labels.matching : labels.selected).replace('{count}', String(this.matching ? this.totalValue : selected.length));

        // Each action, with how many of the selected items it applies to; none, and it's hidden.
        const rows = selected.map((checkbox) => checkbox.closest('tr'));

        for (const button of this.actionTargets) {
            const count = rows.filter((row) => (row?.dataset.actions ?? '').split(' ').includes(button.value)).length;
            button.hidden = !this.matching && count === 0;
            button.textContent = this.matching || count === selected.length ? button.dataset.label : `${button.dataset.label} (${count})`;
        }
    }

    keys = (event) => {
        if (document.body.dataset.shortcutsSingleValue === 'false' || event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey || event.target.closest('input, textarea, select, [contenteditable]')) {
            return;
        }

        const rows = this.rowTargets;
        const key = event.key.toLowerCase();

        if (rows.length === 0 || !['j', 'k', 'x', 'e'].includes(key)) {
            return;
        }

        event.preventDefault();

        if (key === 'j' || key === 'k') {
            this.cursor = Math.max(0, Math.min(rows.length - 1, this.cursor + (key === 'j' ? 1 : -1)));
            rows.forEach((row, index) => row.classList.toggle('is-current', index === this.cursor));
            rows[this.cursor].querySelector('.content-list__title')?.focus();

            return;
        }

        const row = rows[Math.max(0, this.cursor)];

        if (key === 'e') {
            row.querySelector('.content-list__title')?.click();

            return;
        }

        const checkbox = row.querySelector('input[type=checkbox]');
        checkbox.checked = !checkbox.checked;
        this.update({ target: checkbox, shiftKey: event.shiftKey });
    };
});

// Choosing a list's filter loads the list anew: its menu opens again, on the value just chosen, so several are
// chosen in one go. With one value at a time (no box to tick), the focus goes back to the menu's button. After a
// search it goes back to the field, except on touch screens, where the keyboard would cover what was found.
let filterChosen = null;
let filterUsed = null;
document.addEventListener('submit', ({ target }) => {
    filterUsed = target.matches('main form') && target.querySelector('input[type="search"][name="q"]') && !matchMedia('(pointer: coarse)').matches ? { search: true } : null;
}, true); // Before Turbo, which stops the event there
document.addEventListener('click', (event) => {
    // With a key held, the link opens elsewhere
    const here = !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
    const option = event.target.closest?.('.content-filter .facet__option');
    filterChosen = option && here
        ? { filter: option.closest('.content-filter').dataset.filter, value: option.dataset.value }
        : null;
    const view = event.target.closest?.('.content-filter .content-filter__view');
    filterUsed = view && here ? { menu: [...document.querySelectorAll('.content-filter')].indexOf(view.closest('.content-filter')) } : null;
});
document.addEventListener('turbo:load', () => {
    const used = filterUsed;
    filterUsed = null;
    const field = used?.search && document.querySelector('main form input[type="search"][name="q"]');

    if (field) {
        field.focus({ preventScroll: true });
        field.setSelectionRange(field.value.length, field.value.length);
    } else if (used?.menu >= 0) {
        document.querySelectorAll('.content-filter')[used.menu]?.querySelector('summary').focus({ preventScroll: true });
    }
});
document.addEventListener('turbo:load', () => {
    const chosen = filterChosen;
    filterChosen = null;
    const menu = chosen && [...document.querySelectorAll('.content-filter')].find((filter) => filter.dataset.filter === chosen.filter);

    if (!menu) {
        return;
    }

    menu.open = true;
    const option = [...menu.querySelectorAll('.facet__option')].find((link) => link.dataset.value === chosen.value);
    (option ?? menu.querySelector('summary')).focus({ preventScroll: true });
});

// The next page of a content list, as you come near its end: its rows are appended (a Turbo Stream).
// Without JavaScript, or until then, the link goes to the next page.
application.register('infinite-scroll', class extends Controller {
    static values = { url: String, loading: String, failed: String };

    connect() {
        this.element.closest('.content-list__footer')?.classList.add('is-infinite');
        this.observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                this.load();
            }
        }, { rootMargin: '400px' });
        this.observer.observe(this.element);
        this.element.addEventListener('click', this.click);
    }

    disconnect() {
        this.observer?.disconnect();
        this.element.removeEventListener('click', this.click);
    }

    click = (event) => {
        event.preventDefault();
        this.load();
    };

    async load() {
        if (this.loading) {
            return;
        }

        this.loading = true;
        const label = this.element.textContent;
        this.element.setAttribute('aria-busy', 'true');
        this.element.textContent = this.loadingValue || label;

        try {
            const response = await fetch(this.urlValue, { headers: { Accept: 'text/vnd.turbo-stream.html' } });

            // Signed out meanwhile, it's the sign-in page: no rows either
            if (!response.ok || !(response.headers.get('Content-Type') ?? '').includes('turbo-stream')) {
                throw new Error(`The next page answered ${response.status}.`);
            }

            this.keepFocus();
            window.Turbo.renderStreamMessage(await response.text());
        } catch {
            this.element.textContent = this.failedValue || label;
            this.element.removeAttribute('aria-busy');
            document.getElementById('content-added')?.replaceChildren(this.element.textContent);
            this.loading = false;
        }
    }

    // The rows replace this button too: a focus on it goes to the first of them.
    keepFocus() {
        const rows = document.getElementById('content-rows');
        const last = rows?.lastElementChild;

        if (!last || document.activeElement !== this.element) {
            return;
        }

        new MutationObserver((changes, observer) => {
            observer.disconnect();
            let row = last.nextElementSibling;

            while (row && !row.querySelector('.content-list__title')) {
                row = row.nextElementSibling;
            }

            row?.querySelector('.content-list__title').focus({ preventScroll: true });
        }).observe(rows, { childList: true });
    }
});

// The Markdown editor: CodeMirror, loaded when a page has one, written as a manuscript: the text set
// as it reads, with changes to what's live shown in it, and "/" for headings, images and links. A
// toolbar shows while it's being written. Without JavaScript, or until it loads, the textarea is the
// editor.
application.register('markdown-editor', class extends Controller {
    static targets = ['source'];

    // The toolbar's labels come translated from the page: { toolbar, bold, italic, … }. original: the
    // live text, which changes are shown against; placeholder: what an empty manuscript says.
    static values = { label: String, labels: Object, placeholder: String, original: String };

    static buttons = [['heading', 'H'], ['bold', 'B'], ['italic', 'I'], ['link', '🔗'], ['image', '▣'], ['list', '•'], ['quote', '❝'], ['code', '<>']];

    async connect() {
        const { createEditor, commands, activeFormats } = await import('./editor.js');

        if (!this.element.isConnected) {
            return;
        }

        this.view = createEditor(this.sourceTarget, this.labelValue || this.sourceTarget.labels?.[0]?.textContent?.trim() || '', {
            placeholder: this.placeholderValue,
            original: this.hasOriginalValue ? this.originalValue : null,
            labels: this.labelsValue,
            onUpdate: (update) => {
                if (update.selectionSet || update.docChanged) {
                    this.pressed(activeFormats(update.state));
                }

                this.dispatch('update', { detail: { view: this.view, update } });
            },
        });
        this.toolbar = document.createElement('div');
        this.toolbar.className = 'markdown-toolbar';
        this.toolbar.setAttribute('role', 'toolbar');
        this.toolbar.setAttribute('aria-label', this.labelsValue.toolbar ?? 'Formatting');

        for (const [command, text] of this.constructor.buttons) {
            const label = this.labelsValue[command] ?? command;
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = text;
            button.title = label;
            button.setAttribute('aria-label', label);
            // Pressing a button mustn't take the focus (and the phone's keyboard) from the text.
            button.addEventListener('pointerdown', (event) => event.preventDefault());
            button.addEventListener('click', () => commands[command](this.view, this.labelsValue));

            // Formats show whether the text at the cursor has them; pressing one again takes it off.
            if (['bold', 'italic', 'code'].includes(command)) {
                button.dataset.format = command;
                button.setAttribute('aria-pressed', 'false');
            }

            this.toolbar.append(button);
        }

        this.element.prepend(this.toolbar);
        // On phones the toolbar sits on the keyboard: how much of the window the keyboard covers.
        window.visualViewport?.addEventListener('resize', this.keyboard);
        window.visualViewport?.addEventListener('scroll', this.keyboard);
        this.dispatch('ready', { detail: { view: this.view } });
    }

    pressed(formats) {
        this.toolbar?.querySelectorAll('[data-format]').forEach((button) => button.setAttribute('aria-pressed', String(formats.has(button.dataset.format))));
    }

    keyboard = () => {
        const viewport = window.visualViewport;
        const covered = Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop);
        document.documentElement.style.setProperty('--q-keyboard', `${covered}px`);
    };

    disconnect() {
        // Turbo keeps a copy of the page: leave it as it was without the editor.
        window.visualViewport?.removeEventListener('resize', this.keyboard);
        window.visualViewport?.removeEventListener('scroll', this.keyboard);
        document.documentElement.style.removeProperty('--q-keyboard');
        this.toolbar?.remove();
        this.view?.destroy();
        this.view?.dom.remove();

        if (this.hasSourceTarget) {
            this.sourceTarget.hidden = false;
        }
    }
});

// The manuscript's margin: notes (what the checks found, comments) beside their lines, and commenting
// on selected text. Without JavaScript, the notes are a list under the text.
application.register('manuscript', class extends Controller {
    static targets = ['notes', 'commenter', 'commentText', 'quote', 'line', 'passageGone'];

    connect() {
        this.element.addEventListener('markdown-editor:ready', this.ready);
        this.element.addEventListener('markdown-editor:update', this.updated);
        window.addEventListener('resize', this.place);
    }

    disconnect() {
        this.element.removeEventListener('markdown-editor:ready', this.ready);
        this.element.removeEventListener('markdown-editor:update', this.updated);
        window.removeEventListener('resize', this.place);
    }

    ready = (event) => {
        this.view = event.detail.view;
        this.element.classList.toggle('has-margin', this.hasNotesTarget);
        this.element.querySelectorAll('[data-action="manuscript#go"]').forEach((button) => { button.hidden = false; });
        this.place();
        this.showComment();
    };

    updated = (event) => {
        const { update } = event.detail;

        if (update.geometryChanged || update.docChanged || update.viewportChanged) {
            this.place();
        }

        if (update.selectionSet || update.focusChanged) {
            this.offerComment();
        }
    };

    // Each note at the top of its line, below the one before it when they'd overlap.
    place = () => {
        if (!this.view || !this.hasNotesTarget) {
            return;
        }

        // On narrow screens the notes are a list under the text: nothing to place.
        if (getComputedStyle(this.notesTarget.firstElementChild ?? this.notesTarget).position !== 'absolute') {
            this.notesTarget.style.minHeight = '';
            [...this.notesTarget.children].forEach((note) => { note.style.top = ''; });

            return;
        }

        const offset = this.view.dom.getBoundingClientRect().top - this.element.getBoundingClientRect().top;
        let next = 0;

        for (const note of this.notesTarget.children) {
            const line = Number(note.dataset.line || 0);
            const top = line > 0 && line <= this.view.state.doc.lines ? offset + this.view.lineBlockAt(this.view.state.doc.line(line).from).top : next;
            const at = Math.max(top, next);
            note.style.top = `${at}px`;
            next = at + note.offsetHeight + 8;
        }

        this.notesTarget.style.minHeight = `${next}px`;
    };

    go(event) {
        const line = Number(event.currentTarget.dataset.line);

        if (this.view && line > 0 && line <= this.view.state.doc.lines) {
            const { from } = this.view.state.doc.line(line);
            this.view.dispatch({ selection: { anchor: from }, scrollIntoView: true });
            this.view.focus();
        }
    }

    // Text selected on one line can be commented on, at the selection.
    offerComment() {
        // One that's written stays with the passage it's about
        if (!this.hasCommenterTarget || !this.view || this.commentTextTarget.value.trim() !== '') {
            return;
        }

        const range = this.view.state.selection.main;
        const doc = this.view.state.doc;
        const quote = doc.sliceString(range.from, range.to).trim();
        const line = doc.lineAt(range.from);

        if (quote === '' || range.to > line.to || quote.length > 500) {
            if (!this.commenterTarget.contains(document.activeElement)) {
                this.commenterTarget.hidden = true;
            }

            return;
        }

        this.quoteTarget.value = quote;
        this.lineTarget.value = String(line.number);
        this.sayPassage(true);
        this.openCommenter(range.to);
    }

    // A comment that was put back (unsaved.js), perhaps before the editor was ready: at the passage it's about
    showComment() {
        if (!this.hasCommenterTarget) {
            return;
        }

        if (this.commentTextTarget.value.trim() === '') {
            this.sayPassage(true);

            return;
        }

        const quote = this.quoteTarget.value;
        let at = 0;

        if (this.view && quote !== '') {
            const { doc } = this.view.state;
            const number = Math.min(Math.max(Number(this.lineTarget.value), 1), doc.lines);
            const line = this.lineWith(quote, number);
            this.sayPassage(line !== null);

            if (line) {
                // Lines added above it moved it
                this.lineTarget.value = String(line.number);
                at = line.from + line.text.indexOf(quote) + quote.length;
            } else {
                at = doc.line(number).to;
            }
        }

        const wasHidden = this.commenterTarget.hidden;
        this.openCommenter(at);

        if (this.view && (wasHidden || this.waiting)) {
            this.commenterTarget.scrollIntoView({ block: 'center', behavior: 'instant' });
        }

        this.waiting = !this.view;
    }

    // The line that has these words: the one they were on, or the only other one, as lines added above move them. With
    // several others nobody can tell which it would be: null, as when none has them.
    lineWith(quote, number) {
        const { doc } = this.view.state;

        if (doc.line(number).text.includes(quote)) {
            return doc.line(number);
        }

        const parts = doc.toString().split(quote);

        return parts.length === 2 ? doc.lineAt(parts[0].length) : null;
    }

    // Says so when the passage of the comment isn't in the text any more, with its words.
    sayPassage(there) {
        const { text } = this.passageGoneTarget.dataset;
        this.passageGoneTarget.hidden = there;
        this.passageGoneTarget.textContent = there ? '' : text.replace('{quote}', () => this.quoteTarget.value);
    }

    openCommenter(at) {
        const quote = this.quoteTarget.value;
        this.commentTextTarget.placeholder = this.commentTextTarget.placeholder.replace(/“.*”/, `“${quote.length > 40 ? `${quote.slice(0, 40)}…` : quote}”`);
        // A line out of sight has no characters to measure, only its block
        const bottom = this.view ? this.view.coordsAtPos(at)?.bottom ?? this.view.documentTop + this.view.lineBlockAt(at).bottom : null;
        const box = this.element.getBoundingClientRect();
        this.commenterTarget.hidden = false;
        this.commenterTarget.style.top = bottom === null ? '0px' : `${bottom - box.top + 6}px`;
    }
});

// The editor: checks and where the item will appear, as it's written; autosave of changes
// to published items; focus mode; a new item's slug, made from its title.
application.register('content-editor', class extends Controller {
    static targets = ['form', 'id', 'pendingVersion', 'status', 'checks', 'badge', 'placement', 'focusButton', 'stepButton', 'slug', 'address', 'fromTitle', 'changeAddress', 'headline', 'short', 'meaning', 'stateWords', 'publishButton', 'publishable', 'nothingNew'];

    // autosave: changes to a published item are saved as the editor types (as a pending revision).
    // slugFromTitle: a new item's slug follows its title (as the server makes it) until one is written.
    static values = { checkUrl: String, placementUrl: String, autosave: Boolean, saved: String, unsaved: String, conflict: String, liveChanged: String, toCheck: String, slugFromTitle: Boolean };

    get form() {
        return this.hasFormTarget ? this.formTarget : this.element;
    }

    connect() {
        // The content checks and where it will appear, for what's in the form.
        this.refresh = this.debounce(() => this.check(), 1000);
        this.form.addEventListener('input', this.refresh);
        this.form.addEventListener('change', this.refresh);

        if (this.autosaveValue) {
            this.scheduleSave = this.debounce(() => this.save(), 2000);
            this.form.addEventListener('input', this.scheduleSave);
            this.form.addEventListener('change', this.scheduleSave);
            // A button saves anyway: no autosave races it.
            this.form.addEventListener('submit', this.stopSaving);
        }

        if (this.hasFocusButtonTarget) {
            this.focusButtonTarget.closest('[data-needs-script]')?.removeAttribute('hidden');
            this.focusButtonTarget.hidden = false;
            this.setFocus(this.stored('quire-admin-focus') === '1');
        }

        // On phones, writing and the rest are two steps (see admin.css); without JavaScript, one page.
        this.element.classList.toggle('has-steps', this.hasStepButtonTarget);

        // Written by hand already (e.g. the form came back with an error): it stays.
        if (this.hasSlugTarget && this.slugTarget.value !== '') {
            this.slugFromTitleValue = false;
        }
    }

    // "change" beside the address: to the slug, where it's changed, on the same page. (A link to "#slug"
    // without JavaScript.) On phones, the slug is in the second step.
    editSlug(event) {
        if (!this.hasSlugTarget) {
            return;
        }

        event.preventDefault();

        if (this.slugTarget.offsetParent === null && this.element.classList.contains('has-steps') && !this.element.classList.contains('is-details')) {
            this.step();
        }

        this.slugTarget.closest('details').open = true;
        this.slugTarget.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        this.slugTarget.focus({ preventScroll: true });
        this.slugTarget.select();
    }

    // Once someone writes the slug, it's theirs: the title doesn't change it any more.
    slugWritten() {
        this.slugFromTitleValue = false;
        this.fromTitleTargets.forEach((part) => { part.hidden = true; });
        this.changeAddressTargets.forEach((part) => { part.hidden = false; });
    }

    // From writing to what else there is to say and do (details, checks, publishing), and back.
    step() {
        const details = this.element.classList.toggle('is-details');
        const button = this.stepButtonTarget;
        button.textContent = details ? button.dataset.back : button.dataset.next;
        window.scrollTo(0, 0);
    }

    disconnect() {
        this.form.removeEventListener('input', this.refresh);
        this.form.removeEventListener('change', this.refresh);

        if (this.scheduleSave) {
            this.form.removeEventListener('input', this.scheduleSave);
            this.form.removeEventListener('change', this.scheduleSave);
            this.form.removeEventListener('submit', this.stopSaving);
        }
    }

    // Focus mode: the manuscript alone, without versions, notes on the side and details.
    focus() {
        const on = this.focusButtonTarget.getAttribute('aria-pressed') !== 'true';
        this.setFocus(on);
        this.focusButtonTarget.closest('[popover]')?.hidePopover();

        try {
            localStorage.setItem('quire-admin-focus', on ? '1' : '0');
        } catch {
            // A preference of this browser only; without storage, it's forgotten.
        }
    }

    setFocus(on) {
        this.element.classList.toggle('is-focused', on);
        this.focusButtonTarget.setAttribute('aria-pressed', String(on));
    }

    stored(key) {
        try {
            return localStorage.getItem(key);
        } catch {
            return null;
        }
    }

    // The form's values without the files chosen in it: only an explicit save sends those.
    withoutFiles() {
        const form = new FormData(this.form);

        for (const [name, value] of [...form.entries()]) {
            if (value instanceof File) {
                form.delete(name);
            }
        }

        return form;
    }

    async check() {
        const form = this.withoutFiles();
        form.delete('intent');
        const [checks, placement] = await Promise.all([
            this.hasChecksTarget ? fetch(this.checkUrlValue, { method: 'POST', body: form, headers: { Accept: 'text/html' } }) : null,
            this.hasPlacementTarget && this.placementUrlValue ? fetch(this.placementUrlValue, { method: 'POST', body: form, headers: { Accept: 'text/html' } }) : null,
        ]);

        if (checks?.ok) {
            this.checksTarget.innerHTML = await checks.text();
            const summary = this.checksTarget.querySelector('[data-findings]');
            const count = Number(summary?.dataset.findings ?? 0);

            if (this.hasBadgeTarget) {
                this.badgeTarget.hidden = count === 0;
                this.badgeTarget.className = `q-tag q-tag--${summary?.dataset.level ?? 'warn'} editor-bar__badge`;
                this.badgeTarget.textContent = (this.toCheckValue || '{count} to check').replace('{count}', String(count));
            }
        }

        if (placement?.ok) {
            this.placementTarget.innerHTML = await placement.text();
            const { url, slug } = this.placementTarget.querySelector('.placement')?.dataset ?? {};

            if (url) {
                // Under the title, and on the fold of where it will appear
                this.addressTargets.forEach((address) => { address.textContent = url; });
            }

            // With a title (or a slug of one's own), there's an address to change
            const titled = this.form.querySelector('[name="title"]')?.value.trim() !== '' || !this.slugFromTitleValue;
            this.changeAddressTargets.forEach((part) => { part.hidden = !titled; });

            if (this.slugFromTitleValue && this.hasSlugTarget && slug !== undefined && document.activeElement !== this.slugTarget) {
                // Nothing to make it from yet: empty, as the server would make it on saving.
                this.slugTarget.value = this.form.querySelector('[name="title"]')?.value.trim() ? slug : '';
            }
        }
    }

    // The bar's words and the publish button for a state the server rendered (changes, published): the
    // same words a reload would show.
    showState(name) {
        const words = this.stateWordsTargets.find((template) => template.dataset.state === name)?.content;

        if (!words) {
            return;
        }

        for (const [part, target] of [['headline', 'headlineTarget'], ['short', 'shortTarget'], ['meaning', 'meaningTarget']]) {
            const text = words.querySelector(`[data-part="${part}"]`)?.textContent;

            if (text !== undefined && this[`has${part[0].toUpperCase()}${part.slice(1)}Target`]) {
                this[target].textContent = text;
            }
        }

        const something = name === 'changes';

        if (this.hasPublishButtonTarget) {
            if (something) {
                this.publishButtonTarget.removeAttribute('aria-disabled');
            } else {
                this.publishButtonTarget.setAttribute('aria-disabled', 'true');
            }
        }

        if (this.hasPublishableTarget) {
            this.publishableTarget.hidden = !something;
        }

        if (this.hasNothingNewTarget) {
            this.nothingNewTarget.hidden = something;
        }
    }

    // Preview saves nothing and opens a new tab: this page goes on as it was.
    stopSaving = (event) => {
        if (event.submitter?.formTarget === '_blank') {
            return;
        }

        this.stopped = true;
    };

    async save() {
        if (this.stopped || this.saving) {
            return;
        }

        this.saving = true;
        const form = this.withoutFiles();
        form.set('intent', 'autosave');

        try {
            const response = await fetch(this.form.action, { method: 'POST', body: form, headers: { Accept: 'application/json' } });

            if (response.ok && response.headers.get('Content-Type')?.includes('json')) {
                const saved = await response.json();
                this.pendingVersionTarget.value = saved.pending_version;

                if (this.hasStatusTarget) {
                    // Published since the changes started: kept, and said in the live region
                    this.statusTarget.textContent = (saved.live_changed && this.liveChangedValue ? this.liveChangedValue : this.savedValue).replace('{time}', saved.saved_at);
                }

                // Typed and taken back is what visitors see already: nothing to publish
                this.showState(saved.nothing_new ? 'published' : 'changes');
            } else if (this.hasStatusTarget) {
                this.statusTarget.textContent = response.status === 409 ? this.conflictValue : this.unsavedValue.replace('{problem}', `HTTP ${response.status}`);
            }
        } catch (error) {
            if (this.hasStatusTarget) {
                this.statusTarget.textContent = this.unsavedValue.replace('{problem}', error.message);
            }
        } finally {
            this.saving = false;
        }
    }

    debounce(callback, wait) {
        let timer;

        return () => {
            clearTimeout(timer);
            timer = setTimeout(callback, wait);
        };
    }
});

// The editor's side column of a type whose items come in kinds: a change of kind shows that kind's groups and
// moves the others into "Fields of other kinds", where their values stay and are still sent. A shown kind's
// empty optional fields wait behind "Add details", one button each. Without JavaScript every group is
// reachable: the other kinds' in a closed fold.
application.register('field-kinds', class extends Controller {
    static targets = ['heading', 'status', 'kind', 'shown', 'other', 'others', 'othersSummary', 'add'];

    // Texts come translated from the page, with {kind}, {count}, {field} and {groups} to fill in.
    static values = { details: String, plain: String, showing: String, showingNone: String, add: String, addField: String, others: String };

    connect() {
        // A field someone typed in counts as filled or empty as it is now, not as the page had it
        this.touch = (event) => event.target.closest?.('.q-field')?.setAttribute('data-touched', '');
        this.element.addEventListener('input', this.touch);
        this.element.addEventListener('change', this.touch);
        this.fold(this.shownTarget);
        this.summarize();
    }

    disconnect() {
        this.element.removeEventListener('input', this.touch);
        this.element.removeEventListener('change', this.touch);
    }

    change(event) {
        const control = event.target;
        const name = this.kindTarget.dataset.field;

        if (!(control instanceof HTMLSelectElement || control instanceof HTMLInputElement) || control.name !== `fields[${name}]`) {
            return;
        }

        const value = control.value;
        // The value, as the server names the kind on the page it renders. If enum options get translated
        // labels, switch the heading and the status line to the label here and on the server together.
        const kind = value;

        for (const group of this.element.querySelectorAll(`fieldset[data-only-when-field="${CSS.escape(name)}"]`)) {
            const applies = value !== '' && JSON.parse(group.dataset.onlyWhen ?? '[]').includes(value);
            const shown = this.shownTarget.contains(group);

            if (applies && !shown) {
                this.place(group, this.shownTarget);
                this.fold(group);
            } else if (!applies && shown) {
                // The whole group, in the fold of other kinds
                group.querySelectorAll('.q-field[hidden]').forEach((field) => { field.hidden = false; });
                this.place(group, this.otherTarget);
            }

            group.querySelectorAll('[data-required]').forEach((field) => {
                document.getElementById(field.dataset.required)?.toggleAttribute('required', applies);
            });
        }

        this.headingTarget.textContent = kind === '' ? this.plainValue : this.detailsValue.replace('{kind}', kind);

        // A group named as the heading is now (e.g. "Paper details") is named for screen readers only, as the
        // server does it
        const heading = this.headingTarget.textContent.trim().toLocaleLowerCase();
        this.element.querySelectorAll('fieldset.q-fieldset[data-position] > legend').forEach((legend) => {
            legend.classList.toggle('q-sr', legend.textContent.trim().toLocaleLowerCase() === heading);
        });

        this.statusTarget.textContent = kind === '' ? this.showingNoneValue : this.showingValue.replace('{kind}', kind);
        this.summarize();
    }

    // Puts a group back in its place among the others of where it goes
    place(group, where) {
        const position = Number(group.dataset.position);
        const next = [...where.children].find((other) => Number(other.dataset.position) > position);
        where.insertBefore(group, next ?? null);
    }

    // Folds the empty optional fields of the shown groups with a condition, then lists them under "Add details"
    fold(within) {
        const groups = within.matches?.('fieldset[data-only-when-field]') ? [within] : within.querySelectorAll('fieldset[data-only-when-field]');

        for (const group of groups) {
            group.querySelectorAll('.q-field[data-optional]:not([data-added])').forEach((field) => {
                field.hidden = !this.filled(field);
            });
        }

        this.offer();
    }

    offer() {
        const folded = [...this.shownTarget.querySelectorAll('.q-field[data-optional][hidden]')];
        this.addTarget.replaceChildren();
        this.addTarget.hidden = folded.length === 0;

        if (folded.length === 0) {
            return;
        }

        const intro = document.createElement('p');
        intro.className = 'editor-add-details__intro q-meta';
        intro.textContent = this.addValue.replace('{count}', String(folded.length));
        this.addTarget.append(intro);

        for (const field of folded) {
            const label = field.querySelector('label')?.textContent.trim() ?? '';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'q-btn q-btn--ghost q-btn--sm';
            button.innerHTML = '<span aria-hidden="true">+ </span>';
            button.append(label);
            button.setAttribute('aria-label', this.addFieldValue.replace('{field}', label));
            button.addEventListener('click', () => {
                field.hidden = false;
                field.setAttribute('data-added', '');
                this.offer();
                field.querySelector('input:not([type="hidden"]), select, textarea')?.focus();
            });
            this.addTarget.append(button);
        }
    }

    // The fold of other kinds shows only while some of their fields have values; it says which
    summarize() {
        const filled = [...this.otherTarget.querySelectorAll(':scope > fieldset')]
            .map((group) => [JSON.parse(group.dataset.onlyWhen ?? '[]').join(' / ') || (group.querySelector('legend')?.textContent.trim() ?? ''), [...group.querySelectorAll('.q-field')].filter((field) => this.filled(field)).length])
            .filter(([, count]) => count > 0);

        this.othersTarget.hidden = filled.length === 0;
        this.othersSummaryTarget.textContent = this.othersValue.replace('{groups}', filled.map(([label, count]) => `${label} (${count})`).join(', '));
    }

    filled(field) {
        if (!field.hasAttribute('data-touched')) {
            return field.hasAttribute('data-filled');
        }

        return [...field.querySelectorAll('input:not([type="hidden"]):not([type="button"]), select, textarea')].some((control) => {
            if (control.type === 'checkbox' || control.type === 'radio') {
                return control.checked;
            }

            return control instanceof HTMLSelectElement && control.multiple ? control.selectedOptions.length > 0 : control.value.trim() !== '';
        });
    }
});

// A relation's list gets a search box: matching items are added to the list to choose from.
// A select typed into (WAI-ARIA 1.2 combobox with a listbox): what's chosen shows as chips, and the select,
// hidden, stays what the form sends, so without a script the select itself is the control. Results come
// from the select's own options, and from a search (url) that asks the reader's view permission per item.
application.register('combobox', class extends Controller {
    static targets = ['select'];

    // Labels come translated from the page (see CoreWidgets::comboboxLabels()); max: the most a list takes
    static values = { url: String, labels: Object, max: Number };

    connect() {
        const select = this.selectTarget;
        const id = select.id;
        this.box = document.createElement('div');
        this.box.className = 'combobox__box';
        this.chips = document.createElement('ul');
        this.chips.className = 'combobox__chips';
        this.chips.setAttribute('role', 'list');
        this.input = document.createElement('input');
        this.input.type = 'text';
        this.input.id = `${id}-type`;
        this.input.className = 'combobox__input';
        this.input.autocomplete = 'off';
        this.input.setAttribute('role', 'combobox');
        this.input.setAttribute('aria-autocomplete', 'list');
        this.input.setAttribute('aria-expanded', 'false');
        this.input.setAttribute('aria-controls', `${id}-list`);
        for (const attribute of ['aria-describedby', 'aria-invalid', 'aria-required']) {
            if (select.hasAttribute(attribute)) {
                this.input.setAttribute(attribute, select.getAttribute(attribute));
            }
        }
        this.list = document.createElement('ul');
        this.list.id = `${id}-list`;
        this.list.className = 'combobox__list';
        this.list.setAttribute('role', 'listbox');
        // Never a stop for Tab: it leaves the field
        this.list.tabIndex = -1;
        this.list.hidden = true;
        this.status = document.createElement('p');
        this.status.className = 'q-sr';
        this.status.setAttribute('role', 'status');
        this.box.append(this.chips, this.input);
        select.before(this.box, this.list, this.status);
        // The label names the field typed into; the select stays only for the form
        this.labels = [...(select.labels ?? [])];
        this.labels.forEach((label) => { label.htmlFor = this.input.id; });
        if (this.labels[0]) {
            this.labels[0].id ||= `${id}-label`;
            this.list.setAttribute('aria-labelledby', this.labels[0].id);
        }
        select.hidden = true;
        select.tabIndex = -1;

        this.active = -1;
        this.shown = [];
        this.onInput = () => {
            clearTimeout(this.timer);
            this.filter();
            if (this.hasUrlValue && this.input.value.trim() !== '') {
                this.timer = setTimeout(() => this.find(), 200);
            }
        };
        this.onKey = (event) => this.key(event);
        this.onBlur = () => setTimeout(() => this.close(), 0);
        this.input.addEventListener('input', this.onInput);
        this.input.addEventListener('keydown', this.onKey);
        this.input.addEventListener('blur', this.onBlur);
        // A click on a result chooses it without the input losing the focus first
        this.list.addEventListener('mousedown', (event) => event.preventDefault());
        this.list.addEventListener('click', (event) => {
            const option = event.target.closest('[role="option"]');
            if (option && option.getAttribute('aria-disabled') !== 'true') {
                this.choose(this.shown[Number(option.dataset.index)]);
            }
        });
        this.chips.addEventListener('click', (event) => {
            const button = event.target.closest('button[data-value]');
            if (button) {
                this.remove(button.dataset.value);
                this.input.focus();
            }
        });
        // Also chosen by others, e.g. put back after leaving the page (see unsaved.js)
        this.onChange = () => this.render();
        select.addEventListener('change', this.onChange);
        this.render();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.labels?.forEach((label) => { label.htmlFor = this.selectTarget.id; });
        this.selectTarget.removeEventListener('change', this.onChange);
        this.box?.remove();
        this.list?.remove();
        this.status?.remove();
        this.selectTarget.hidden = false;
        this.selectTarget.removeAttribute('tabindex');
    }

    get multiple() {
        return this.selectTarget.multiple;
    }

    // The options chosen now, not the empty one
    get chosen() {
        return [...this.selectTarget.selectedOptions].filter((option) => option.value !== '');
    }

    // A list at its limit takes no more until one is removed; a single choice is replaced
    get full() {
        return this.multiple && this.hasMaxValue && this.maxValue > 0 && this.chosen.length >= this.maxValue;
    }

    label(text, values = {}) {
        return Object.entries(values).reduce((said, [name, value]) => said.replace(`{${name}}`, value), this.labelsValue[text] ?? text);
    }

    say(text) {
        // A live region speaks a change: emptied first, so the same words twice are said twice
        this.status.textContent = '';
        requestAnimationFrame(() => { this.status.textContent = text; });
    }

    render() {
        this.chips.replaceChildren(...this.chosen.map((option) => {
            const chip = document.createElement('li');
            chip.className = 'combobox__chip';
            const text = document.createElement('span');
            text.textContent = option.textContent.trim();
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'combobox__remove';
            button.dataset.value = option.value;
            button.setAttribute('aria-label', this.label('remove', { value: option.textContent.trim() }));
            button.textContent = '×';
            chip.append(text, button);
            return chip;
        }));
        this.input.placeholder = this.full ? this.label('full', { max: String(this.maxValue) }) : this.label(this.multiple ? 'add' : (this.chosen.length > 0 ? 'replace' : 'choose'));
    }

    filter() {
        const terms = this.input.value.trim().toLowerCase();

        if (terms === '' || this.full) {
            if (this.full && terms !== '') {
                this.say(this.label('full', { max: String(this.maxValue) }));
            }
            this.close();
            return;
        }

        this.shown = [...this.selectTarget.options]
            .filter((option) => option.value !== '' && !option.selected && option.textContent.toLowerCase().includes(terms))
            .slice(0, 50);
        this.active = this.shown.length > 0 ? 0 : -1;
        this.open();
        this.say(this.shown.length === 0 ? this.label('none') : this.label('found', { count: String(this.shown.length) }));
    }

    async find() {
        const terms = this.input.value.trim();
        const response = await fetch(`${this.urlValue}${this.urlValue.includes('?') ? '&' : '?'}q=${encodeURIComponent(terms)}`, { headers: { Accept: 'application/json' } });

        if (!response.ok || this.input.value.trim() !== terms) {
            return;
        }

        const present = new Set([...this.selectTarget.options].map((option) => option.value));

        for (const result of await response.json()) {
            if (!present.has(result.id)) {
                const option = new Option(result.label, result.id);
                option.dataset.title = result.title ?? '';
                this.selectTarget.add(option);
            }
        }

        this.filter();
    }

    open() {
        this.list.replaceChildren(...(this.shown.length === 0 ? [this.none()] : this.shown.map((option, index) => {
            const item = document.createElement('li');
            item.id = `${this.list.id}-${index}`;
            item.className = 'combobox__option';
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(index === this.active));
            item.dataset.index = String(index);
            item.textContent = option.textContent.trim();
            return item;
        })));
        this.list.hidden = false;
        this.input.setAttribute('aria-expanded', 'true');
        this.mark();
    }

    none() {
        const item = document.createElement('li');
        item.className = 'combobox__none';
        item.setAttribute('role', 'option');
        item.setAttribute('aria-disabled', 'true');
        item.textContent = this.label('none');
        return item;
    }

    close() {
        this.list.hidden = true;
        this.input.setAttribute('aria-expanded', 'false');
        this.input.removeAttribute('aria-activedescendant');
        this.active = -1;
    }

    mark() {
        [...this.list.querySelectorAll('[role="option"]')].forEach((item, index) => item.setAttribute('aria-selected', String(index === this.active)));
        const current = this.active >= 0 ? this.list.querySelector(`#${CSS.escape(`${this.list.id}-${this.active}`)}`) : null;
        if (current) {
            this.input.setAttribute('aria-activedescendant', current.id);
            current.scrollIntoView({ block: 'nearest' });
        } else {
            this.input.removeAttribute('aria-activedescendant');
        }
    }

    key(event) {
        const open = !this.list.hidden;

        switch (event.key) {
            case 'ArrowDown':
            case 'ArrowUp':
                event.preventDefault();
                if (!open) {
                    this.filter();
                    return;
                }
                if (this.shown.length > 0) {
                    const step = event.key === 'ArrowDown' ? 1 : -1;
                    this.active = (this.active + step + this.shown.length) % this.shown.length;
                    this.mark();
                }
                return;
            case 'Enter':
                // Enter chooses; it never sends the form from here
                event.preventDefault();
                if (open && this.active >= 0) {
                    this.choose(this.shown[this.active]);
                }
                return;
            case 'Escape':
                if (open) {
                    event.preventDefault();
                    this.close();
                } else if (this.input.value !== '') {
                    event.preventDefault();
                    this.input.value = '';
                }
                return;
            case 'Backspace':
                if (this.input.value === '' && this.chosen.length > 0) {
                    event.preventDefault();
                    this.remove(this.chosen.at(-1).value);
                }
                return;
            case 'Tab':
                this.close();
                return;
            default:
        }
    }

    choose(option) {
        if (!option) {
            return;
        }

        if (this.multiple) {
            option.selected = true;
        } else {
            this.selectTarget.value = option.value;
        }

        this.selectTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.input.value = '';
        this.close();
        this.render();
        this.say(this.label('added', { value: option.textContent.trim() }));
    }

    remove(value) {
        const option = [...this.selectTarget.options].find((candidate) => candidate.value === value);

        if (!option) {
            return;
        }

        option.selected = false;
        if (!this.multiple) {
            this.selectTarget.value = '';
        }

        this.selectTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.render();
        this.say(this.label('removed', { value: option.textContent.trim() }));
    }
});

// The menu editor (Site › Navigation menu). Without JavaScript every change is a form: each row's Move menu and
// Remove, and Undo. With it, Alt and an arrow key on a row send the same move as its Move menu, and say so when
// the row can't go there; Ctrl+Z is Undo (see the shortcuts, which press the page's [data-undo] button); the
// Move menu closes on Esc and when the focus or a click goes elsewhere; a row's grip drags it among the rows
// beside it, sent as the same moves in one change; and the page or list chosen shows its title as the name the
// entry gets while none is written.
application.register('menu-editor', class extends Controller {
    static targets = ['row', 'status', 'keys', 'title'];

    static arrows = { ArrowUp: 'up', ArrowDown: 'down', ArrowRight: 'in', ArrowLeft: 'out' };

    connect() {
        this.keysTargets.forEach((keys) => keys.removeAttribute('hidden'));
        this.element.querySelectorAll('.menu-row__grip').forEach((grip) => grip.removeAttribute('hidden'));
        this.outside = (event) => this.element.querySelectorAll('.menu-row__move[open]').forEach((move) => move.contains(event.target) || move.removeAttribute('open'));
        document.addEventListener('click', this.outside);
    }

    disconnect() {
        document.removeEventListener('click', this.outside);
        this.drop?.(false);
    }

    key(event) {
        const direction = this.constructor.arrows[event.key];

        if (!direction || !event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.defaultPrevented) {
            return;
        }

        event.preventDefault();
        const row = event.currentTarget;
        const button = row.querySelector(`.menu-row__moves button[value="${direction}"]`);

        if (button) {
            button.form.requestSubmit(button);
        } else {
            // What the form would answer, worked out with the page
            this.say(JSON.parse(row.dataset.refused || '{}')[direction] ?? '');
        }
    }

    say(text) {
        if (!this.hasStatusTarget) {
            return;
        }

        // Emptied first, so the same words said twice are heard twice
        this.statusTarget.textContent = '';
        setTimeout(() => (this.statusTarget.textContent = text), 50);
    }

    closeMove(event) {
        const move = event.currentTarget;

        if (event.key === 'Escape' && move.open) {
            event.preventDefault();
            event.stopPropagation();
            move.removeAttribute('open');
            move.querySelector('summary').focus();
        }
    }

    leaveMove(event) {
        const move = event.currentTarget;

        // Only when the focus went somewhere: a click on a button that takes no focus (Safari) leaves it nowhere
        if (event.relatedTarget && !move.contains(event.relatedTarget)) {
            move.removeAttribute('open');
        }
    }

    name() {
        if (!this.hasTitleTarget) {
            return;
        }

        const goes = this.element.querySelector('input[name="goes"]:checked')?.value;
        const select = { content: '#menu-content', list: '#menu-list' }[goes];
        const option = select ? this.element.querySelector(select)?.selectedOptions[0] : null;

        this.titleTarget.placeholder = option?.value ? (option.dataset.title || option.text) : '';
    }

    grab(event) {
        if (event.button !== 0 || this.drop) {
            return;
        }

        event.preventDefault();
        const row = event.currentTarget.closest('.menu-row');
        const item = row.parentElement;
        const list = item.parentElement;
        const from = [...list.children].indexOf(item);
        const middle = (other) => {
            const box = other.querySelector(':scope > .menu-row').getBoundingClientRect();

            return box.top + box.height / 2;
        };
        // The rows beside it move, never the row itself: a moved element loses the pointer
        const move = (moved) => {
            const before = item.previousElementSibling;
            const after = item.nextElementSibling;

            if (before && moved.clientY < middle(before)) {
                list.insertBefore(before, after);
            } else if (after && moved.clientY > middle(after)) {
                list.insertBefore(after, item);
            }
        };
        const up = () => this.drop(true);
        const stop = () => this.drop(false);
        const cancel = (key) => key.key === 'Escape' && this.drop(false);

        row.classList.add('menu-row--dragged');
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', stop);
        document.addEventListener('keydown', cancel);

        this.drop = (send) => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', stop);
            document.removeEventListener('keydown', cancel);
            row.classList.remove('menu-row--dragged');
            this.drop = null;
            const to = [...list.children].indexOf(item);

            if (!send || to === from) {
                list.insertBefore(item, list.children[from + (to < from ? 1 : 0)] ?? null);

                return;
            }

            const form = row.querySelector('.menu-row__moves');
            const directions = document.createElement('input');
            directions.type = 'hidden';
            directions.name = 'direction';
            directions.value = Array(Math.abs(to - from)).fill(to < from ? 'up' : 'down').join(',');
            form.append(directions);
            form.requestSubmit();
            // Its data is taken as it's submitted: gone after, so a later Move button sends only its own
            directions.remove();
        };
    }
});

// Moves the focus to an element when it appears, e.g. the list of a form's errors.
application.register('focus', class extends Controller {
    connect() {
        this.element.focus();
    }
});

// A text of one line, such as a title, in a <textarea>: it wraps and grows to show whole, and never takes a
// line break (the server makes one a space too). Without JavaScript, browsers with field-sizing still grow it.
application.register('wrapping-line', class extends Controller {
    connect() {
        if (CSS.supports('field-sizing', 'content')) {
            return;
        }

        // Its height depends on its width (a turned phone, a resized window) and its font
        this.observer = new ResizeObserver(() => {
            if (this.element.clientWidth !== this.width) {
                this.fit();
            }
        });
        this.observer.observe(this.element);
        document.fonts.ready.then(() => this.fit());
    }

    disconnect() {
        this.observer?.disconnect();
    }

    keydown(event) {
        // Enter while an input method composes chooses its suggestion
        if (event.key === 'Enter' && !event.isComposing && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
        }
    }

    input() {
        const { value, selectionStart } = this.element;

        // Pasted or dropped: one line, with the caret where it was
        if (/[\r\n]/.test(value)) {
            const line = (text) => text.replace(/\s*[\r\n]+\s*/g, ' ');
            const caret = line(value.slice(0, selectionStart)).length;
            this.element.value = line(value);
            this.element.setSelectionRange(caret, caret);
        }

        if (this.observer) {
            this.fit();
        }
    }

    fit() {
        this.width = this.element.clientWidth;
        // From nothing: from "auto", Firefox measures more than the text takes, a little more each time
        this.element.style.height = '0';
        this.element.style.height = `${this.element.scrollHeight}px`;
    }
});

// Narrows a role's abilities to those matching what's typed, by label or name. Without JavaScript, all show.
application.register('ability-filter', class extends Controller {
    static targets = ['tools', 'input', 'item', 'section'];

    connect() {
        this.toolsTarget.hidden = false;
    }

    filter() {
        const words = this.inputTarget.value.toLowerCase().split(/\s+/).filter(Boolean);

        for (const item of this.itemTargets) {
            item.hidden = !words.every((word) => (item.dataset.text ?? '').includes(word));
        }

        for (const section of this.sectionTargets) {
            const items = section.querySelectorAll('[data-ability-filter-target~="item"]');
            section.hidden = items.length > 0 && [...items].every((item) => item.hidden);
        }
    }
});

// Copies a command to the clipboard. Without JavaScript, or a clipboard, the button stays hidden.
application.register('copy', class extends Controller {
    static targets = ['source', 'button', 'status'];
    static values = { copied: String };

    connect() {
        this.buttonTarget.hidden = !navigator.clipboard;
    }

    async copy() {
        await navigator.clipboard.writeText(this.sourceTarget.textContent);
        this.statusTarget.textContent = this.copiedValue;
        setTimeout(() => { this.statusTarget.textContent = ''; }, 3000);
    }
});

// Inviting people: how many invitations the button sends, and what the role chosen may do.
application.register('invite-form', class extends Controller {
    static targets = ['emails', 'role', 'sentence', 'send'];
    static values = { labels: Object };

    connect() {
        this.count();
    }

    count() {
        const emails = this.emailsTarget.value.split(/[\s,;]+/).filter((email) => email.includes('@'));
        const labels = this.labelsValue;
        this.sendTarget.textContent = emails.length === 0 ? labels.none : emails.length === 1 ? labels.one : labels.other.replace('%count%', emails.length);
    }

    describe() {
        this.sentenceTarget.textContent = this.roleTarget.selectedOptions[0]?.dataset.sentence ?? '';
    }
});

// The preferences sheet: each change is saved as it's made and shows at once; the switches change what the
// server writes, so the page loads again for those. The language waits for its button: a select changes with
// each arrow key, and the page would change its language under the person choosing one.
application.register('preferences', class extends Controller {
    static targets = ['form', 'language', 'apply', 'keys'];

    connect() {
        this.keysTarget.hidden = false;
        this.saved = this.languageTarget.value;
    }

    async save(event) {
        if (event.target === this.languageTarget) {
            this.applyTarget.hidden = this.languageTarget.value === this.saved;

            return;
        }

        const form = this.formTarget;
        const root = document.documentElement;
        const value = (name) => form.querySelector(`[name="${name}"]:checked`)?.value;
        const attribute = (name, on) => (on ? root.setAttribute(name, on) : root.removeAttribute(name));

        attribute('data-theme', value('theme') === 'system' ? null : value('theme'));
        attribute('data-contrast', value('contrast') === 'high' ? 'high' : null);
        attribute('data-text', value('text') === 'md' ? null : value('text'));
        attribute('data-density', value('density') === 'compact' ? 'compact' : null);
        attribute('data-motion', value('motion') === 'reduce' ? 'reduce' : null);

        const body = new FormData(form);
        body.delete('language');
        const response = await fetch(form.action, { method: 'POST', body, headers: { 'X-Quire-Request': 'fetch' } });

        if (!response.ok) {
            form.requestSubmit();
        } else if (event.target.closest('[data-reload]')) {
            window.Turbo ? window.Turbo.visit(window.location.href, { action: 'replace' }) : window.location.reload();
        }
    }
});

// Keyboard shortcuts, like those of mail and code hosts: "g" then a letter goes somewhere, "j"/"k" move
// through a list, "x" selects, Ctrl/⌘+S saves and Ctrl/⌘+Shift+P publishes, "?" shows them all.
application.register('shortcuts', class extends Controller {
    static targets = ['preferences', 'keys'];
    static values = { urls: Object, single: { type: Boolean, default: true } };

    preferences(event) {
        if (!this.hasPreferencesTarget) {
            return;
        }

        event?.preventDefault();
        this.element.querySelectorAll('details.q-menu[open]').forEach((menu) => menu.removeAttribute('open'));
        this.preferencesTarget.showModal();
    }

    keys() {
        if (this.hasPreferencesTarget && this.preferencesTarget.open) {
            this.preferencesTarget.close();
        }

        if (this.hasKeysTarget && !this.keysTarget.open) {
            this.keysTarget.showModal();
        }
    }

    key(event) {
        const command = event.ctrlKey || event.metaKey;
        const key = event.key.toLowerCase();

        if (command && !event.altKey && (key === 's' || (key === 'p' && event.shiftKey))) {
            const button = key === 's'
                ? document.querySelector('button[name=intent][value=save]')
                : document.querySelector('.editor-bar__publish');

            if (button) {
                event.preventDefault();
                button.click();
            }

            return;
        }

        const typing = event.target.closest?.('input, textarea, select, [contenteditable], .cm-editor');
        const undo = document.querySelector('form[data-undo] button');

        // Ctrl/⌘+Z outside a field: the undo of what was just changed, on this page only
        if (command && !event.altKey && !event.shiftKey && key === 'z' && !typing && undo && !event.defaultPrevented) {
            event.preventDefault();
            undo.click();

            return;
        }

        if (!this.singleValue || command || event.altKey || typing || event.defaultPrevented) {
            return;
        }

        if (this.pending === 'g') {
            this.pending = null;
            const url = { h: this.urlsValue.home, c: this.urlsValue.content, p: this.urlsValue.people }[key];

            if (url) {
                event.preventDefault();
                window.Turbo ? window.Turbo.visit(url) : (window.location.href = url);
            }

            return;
        }

        switch (event.key) {
            case 'g':
                this.pending = 'g';
                clearTimeout(this.timer);
                this.timer = setTimeout(() => (this.pending = null), 1500);
                break;
            case '?':
                event.preventDefault();
                this.keys();
                break;
            case 'n':
                if (this.urlsValue.new) {
                    event.preventDefault();
                    window.Turbo ? window.Turbo.visit(this.urlsValue.new) : (window.location.href = this.urlsValue.new);
                }
                break;
            case 'j':
            case 'k':
                this.move(event, event.key === 'j' ? 1 : -1);
                break;
            case 'x':
                this.select(event);
                break;
        }
    }

    // The rows of the list on the page: each one's first link.
    rows() {
        return [...document.querySelectorAll('main tbody tr')].filter((row) => row.querySelector('a'));
    }

    move(event, step) {
        const rows = this.rows();

        if (rows.length === 0) {
            return;
        }

        event.preventDefault();
        const current = rows.findIndex((row) => row.contains(document.activeElement));
        const next = rows[Math.min(rows.length - 1, Math.max(0, current === -1 ? 0 : current + step))];
        next.querySelector('a').focus();
        next.scrollIntoView({ block: 'nearest' });
    }

    select(event) {
        const row = this.rows().find((candidate) => candidate.contains(document.activeElement));
        const box = row?.querySelector('input[type=checkbox]');

        if (box) {
            event.preventDefault();
            box.click();
        }
    }
});

// A link that opens the bar with words in it, e.g. "Find a setting"; without JavaScript it's the bar's page.
document.addEventListener('click', (event) => {
    const link = event.target.closest?.('[data-find-words]');

    if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.button === 0) {
        event.preventDefault();
        window.dispatchEvent(new CustomEvent('quire:find', { detail: { words: link.dataset.findWords } }));
    }
});

// After a change from the bar or its undo, the focus is on the changed value, when it's on the page. Its ID comes
// with the notice, not from the address: Turbo follows the redirect with fetch, which drops the fragment.
document.addEventListener('turbo:load', () => {
    const id = document.querySelector('form[data-undo]')?.dataset.undoValue;
    const value = id ? document.getElementById(id) : null;

    if (value) {
        value.closest('details:not([open])')?.setAttribute('open', '');
        value.focus();
    }
});

// The intent bar: Ctrl/⌘+K, or the search box at the top, opens it; what's typed is understood as it's
// typed, as what to do (a plan, done with Enter) and what it names (opened with the arrows and Enter).
application.register('intent', class extends Controller {
    static targets = ['dialog', 'input', 'body'];
    static values = { url: String };

    shortcut(event) {
        if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            this.open();
        }
    }

    // From a click on the search box at the top, or typing in it; not on its focus, which the dialog
    // gives back to it when it closes (Esc, a click outside): that would open it again at once.
    open(event) {
        if (this.dialogTarget.open) {
            return;
        }

        const trigger = event?.target instanceof HTMLInputElement ? event.target : null;
        this.dialogTarget.showModal();

        if (trigger) {
            this.inputTarget.value = trigger.value;
            trigger.value = '';
        }

        this.inputTarget.focus();
        this.inputTarget.select();
        this.search();
    }

    // From a button elsewhere on the page, e.g. "Find a setting": the bar, with the words it starts from.
    openWith(event) {
        this.open();
        this.inputTarget.value = event.detail.words;
        this.search();
    }

    // A click on the backdrop closes the dialog, as Esc does.
    outside(event) {
        const box = this.dialogTarget.getBoundingClientRect();
        const inside = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;

        if (event.target === this.dialogTarget && !inside) {
            this.dialogTarget.close();
        }
    }

    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.fetch(), 140);
    }

    async fetch() {
        this.asked = (this.asked ?? 0) + 1;
        const asked = this.asked;
        const url = `${this.urlValue}?q=${encodeURIComponent(this.inputTarget.value.trim())}`;
        const response = await fetch(url, { headers: { 'X-Quire-Request': 'fetch' } });

        // Only the answer to what's typed now.
        if (response.ok && asked === this.asked) {
            this.bodyTarget.innerHTML = await response.text();
        }
    }

    // The places to go: the plan's buttons, then what was found.
    choices() {
        return [...this.bodyTarget.querySelectorAll('.intent-actions button, .intent-actions a, .intent-found__item')];
    }

    key(event) {
        const choices = this.choices();

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const index = choices.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? Math.min(choices.length - 1, index + 1) : index - 1;
            (next < 0 ? this.inputTarget : choices[next])?.focus();
        } else if (event.key === 'Enter' && event.target === this.inputTarget) {
            event.preventDefault();
            clearTimeout(this.timer);
            // What's on screen may be for an earlier text: understand the latest first. A value to choose among others
            // is chosen with the arrows, never by a guess.
            this.fetch().then(() => {
                const first = this.choices()[0];

                if (first && !first.matches('button.intent-option')) {
                    first.click();
                }
            });
        }
    }

    // "set time zone to ": the words of a setting the person picked, to go on typing its value.
    fill(event) {
        const words = event.target.closest('[data-intent-fill]')?.dataset.intentFill;

        if (words === undefined || event.ctrlKey || event.metaKey || event.shiftKey || event.button > 0) {
            return;
        }

        event.preventDefault();
        this.inputTarget.value = words;
        this.inputTarget.focus();
        this.search();
    }
});

// Giving out a protected permission, taking it back, or inviting people: the link's page, in a dialog. Its form is a
// turbo-frame, so a wrong password keeps the dialog open. Without JavaScript it's a page.
// What was typed in a dialog's form that keeps it (data-protected-keep), by its page: closed or left by accident,
// it's there again the next time, until it's sent or the page is loaded anew
const typedInDialogs = new Map();

function putBackTyped(root, address) {
    for (const [name, value] of Object.entries(typedInDialogs.get(address) ?? {})) {
        const field = root.querySelector(`[data-protected-keep] [name="${CSS.escape(name)}"]`);

        if (field) {
            field.value = value;
            field.dispatchEvent(new Event(field instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
        }
    }
}

// Sent from the dialog after the confirmation ended, they come back to the form as a page: what was typed moves
// there, where leaving it is asked about like any form's
document.addEventListener('turbo:load', () => {
    const form = document.querySelector('main [data-protected-keep]');

    if (form && typedInDialogs.has(location.href)) {
        // After the page's controllers and the unsaved check have seen the form as it came
        setTimeout(() => {
            putBackTyped(document.querySelector('main'), location.href);
            typedInDialogs.delete(location.href);
        });
    }
});

application.register('protected', class extends Controller {
    open(event) {
        // A new tab or window stays one
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.button > 0) {
            return;
        }

        event.preventDefault();
        const address = this.element.href;
        const dialog = document.createElement('dialog');
        dialog.className = 'protected-dialog';
        dialog.setAttribute('aria-labelledby', 'protected-title');
        const frame = document.createElement('turbo-frame');
        frame.id = 'protected';
        dialog.append(frame);
        // Shown once it's there, so that it opens with its heading and the focus on its first control
        frame.addEventListener('turbo:frame-load', () => {
            if (!dialog.open) {
                putBackTyped(dialog, address);
                dialog.showModal();
            }
        });
        const keep = ({ target }) => {
            if (target.name && target.closest('[data-protected-keep]')) {
                typedInDialogs.set(address, { ...typedInDialogs.get(address), [target.name]: target.value });
            }
        };
        dialog.addEventListener('input', keep);
        dialog.addEventListener('change', keep);
        dialog.addEventListener('turbo:submit-end', ({ detail }) => {
            // Asked to confirm it's them first, nothing was sent yet
            if (detail.success && !detail.fetchResponse?.response.headers.has('Quire-Confirm')) {
                typedInDialogs.delete(address);
            }
        });
        dialog.addEventListener('click', (click) => {
            if (click.target.closest('[data-protected-cancel]')) {
                click.preventDefault();
                dialog.close();
            }
        });
        dialog.addEventListener('close', () => {
            dialog.remove();
            this.element.focus();
        });
        document.body.append(dialog);
        frame.src = address;
    }
});

// Asked before a setting keeps less than now: the answer to the form is a page that says what's deleted, shown in a
// dialog over this one, whichever form it was. Without JavaScript it's a page.
let submitter = null;
document.addEventListener('turbo:submit-start', (event) => { submitter = event.detail.formSubmission.submitter; });
document.addEventListener('turbo:before-fetch-response', async (event) => {
    const answer = event.detail.fetchResponse;

    if ('lowering' !== answer.response.headers.get('Quire-Dialog')) {
        return;
    }

    event.preventDefault();
    const form = event.target;
    const popover = form.closest('[popover]');
    const opener = popover ? document.querySelector(`button[popovertarget="${CSS.escape(popover.id)}"]`) : submitter;
    const question = new DOMParser().parseFromString(await answer.responseHTML, 'text/html').querySelector('[data-dialog]');
    // The dialog it was asked from, e.g. the intent bar's, or an earlier question's
    form.closest('dialog')?.close();
    popover?.hidePopover();
    const dialog = document.createElement('dialog');
    dialog.className = 'protected-dialog';
    dialog.setAttribute('aria-labelledby', 'protected-title');
    dialog.setAttribute('aria-describedby', 'protected-text');
    dialog.append(question);
    dialog.addEventListener('click', (click) => {
        if (click.target.closest('[data-protected-cancel]')) {
            click.preventDefault();
            dialog.close();
        }
    });
    dialog.addEventListener('close', () => {
        dialog.remove();

        // Its small form is closed by now, so nothing of it stays typed where nobody sees it
        if (popover) {
            cancelForm(form);
        }

        opener?.focus();
    });
    document.body.append(dialog);
    dialog.showModal();
});

// Who the typed username or email belongs to, shown before it's given. The form carries who was shown, and
// the server gives it to nobody else; without JavaScript, it shows them first and asks again.
application.register('protected-person', class extends Controller {
    static targets = ['field', 'id', 'name', 'username'];
    static values = { url: String };

    disconnect() {
        clearTimeout(this.wait);
        this.request?.abort();
    }

    changed() {
        this.disconnect();
        this.show(null);

        if ('' !== this.fieldTarget.value.trim()) {
            this.wait = setTimeout(() => this.find(), 300);
        }
    }

    async find() {
        this.request = new AbortController();
        const typed = this.fieldTarget.value;

        try {
            const body = new URLSearchParams({ _token: this.fieldTarget.form.elements._token.value, person: typed.trim() });
            const response = await fetch(this.urlValue, { method: 'POST', body, headers: { Accept: 'application/json' }, signal: this.request.signal });
            const { person } = response.ok ? await response.json() : { person: null };

            // An answer for what's no longer typed would show one person for another's name
            if (typed === this.fieldTarget.value) {
                this.show(person);
            }
        } catch {
            // Typed on, closed or offline: sending the form shows them
        }
    }

    show(person) {
        this.idTarget.value = person?.id ?? '';
        this.nameTarget.textContent = person?.name ?? '';
        this.usernameTarget.textContent = person ? `· ${person.username}` : '';
    }
});

// Done, or not theirs to do any more: the answer is a page without the frame, so it's shown as one.
document.addEventListener('turbo:frame-missing', (event) => {
    if ('protected' === event.target.id) {
        event.preventDefault();
        event.detail.visit(event.detail.response);
    }
});
document.addEventListener('turbo:before-cache', () => document.querySelectorAll('.protected-dialog').forEach((dialog) => dialog.remove()));

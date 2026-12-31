// The media library's and the file field's JavaScript in the admin. Their pages work without it: files are
// sent by a form, alt text is saved with a button, and an older file is chosen by its name.
//
// With it: files are dropped or pasted, and uploaded one by one with their progress; alt text is saved as it's
// typed, and before anything leaves the page; the grid gets small versions of images; and the file field
// searches the library.
const media = (window.QuireAdmin ??= { controllers: [] }).controllers;

const fill = (text, values) => Object.entries(values).reduce((said, [name, value]) => said.replaceAll(`{${name}}`, () => value), text ?? '');

// A live region speaks a change: emptied first, so the same words twice are said twice
const say = (region, text) => {
    region.textContent = '';
    requestAnimationFrame(() => { region.textContent = text; });
};

// A JSON answer's content; null for anything else, e.g. the sign-in page a request was sent on to
const answerOf = async (response) => (response.headers.get('Content-Type')?.includes('json') ? response.json() : null);

// The small version of an image, for the grid: Quire's server never decodes images, so the browser makes it.
// Null when none is needed (the image is small), or none can be made.
const smallVersion = async (blob, side, bytes) => {
    if (!blob.type.startsWith('image/')) {
        return null;
    }

    let image = null;

    try {
        image = await createImageBitmap(blob);
        const scale = side / Math.max(image.width, image.height);

        if (scale >= 1) {
            return null;
        }

        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(image.width * scale));
        canvas.height = Math.max(1, Math.round(image.height * scale));
        const context = canvas.getContext('2d');
        context.imageSmoothingQuality = 'high';
        context.drawImage(image, 0, 0, canvas.width, canvas.height);

        // A browser that can't write WebP answers with a PNG, which keeps transparency too but may be too large
        for (const [type, quality] of [['image/webp', 0.8], ['image/webp', 0.5], ['image/jpeg', 0.7]]) {
            if (type === 'image/jpeg') {
                context.globalCompositeOperation = 'destination-over';
                context.fillStyle = '#fff';
                context.fillRect(0, 0, canvas.width, canvas.height);
            }

            const small = await new Promise((resolve) => { canvas.toBlob(resolve, type, quality); });

            if (small && small.size <= bytes) {
                return small;
            }
        }
    } catch {
        // Not an image this browser reads: the server says whether it's one at all
    } finally {
        image?.close();
    }

    return null;
};

// Uploads go on while other pages of the admin are opened, so they belong to none of them: a page of the
// library shows the queue as it is.
const queue = {
    entries: [],
    running: false,
    // The page of the library that's open now
    view: null,
    // Where the newest uploaded file is shown
    url: null,
    // How it ended, for the page that's opened then; null once it was said
    said: null,

    get refused() {
        return this.entries.some((entry) => entry.refused);
    },

    add(files, form) {
        if (!this.running && this.entries.every((entry) => entry.done)) {
            Object.assign(this, { entries: [], url: null, said: null });
        }

        this.entries.push(...files.map((file) => ({ file, name: file.name, loaded: 0, said: '', done: false, refused: false })));
        this.view?.draw();

        if (!this.running) {
            this.run(form);
        }
    },

    async run({ action, token, labels, limit, side, bytes }) {
        this.running = true;

        for (let at = 0; at < this.entries.length; at++) {
            const entry = this.entries[at];
            this.view?.speak(fill(labels.uploading, { n: at + 1, total: this.entries.length, file: entry.name }));

            if (entry.file.size > limit * 1048576) {
                this.end(entry, labels.large, true);
                continue;
            }

            const body = new FormData();
            body.append('_token', token);
            body.append('files[]', entry.file, entry.name);
            const small = await smallVersion(entry.file, side, bytes);

            if (small) {
                body.append('thumbnail', small, 'thumbnail');
            }

            const { status, answer } = await this.send(action, body, entry);
            const ok = status === 200 && answer?.url;
            this.end(entry, answer?.message ?? (status === 413 ? labels.large : ([200, 401, 403].includes(status) ? labels.expired : labels.failed)), !ok);

            if (ok) {
                this.url = answer.url;
            } else if (status === 429 || (!answer && [200, 401, 403].includes(status))) {
                // The next ones would be refused as well
                this.entries.slice(at + 1).forEach((rest) => this.end(rest, labels.skipped, true));
                break;
            }
        }

        this.running = false;
        const done = this.entries.filter((entry) => !entry.refused).length;
        this.said = [fill(labels.finished, { done, total: this.entries.length }), ...this.entries.filter((entry) => entry.refused).map((entry) => `${entry.name}: ${entry.said}`)].join(' ');
        this.view?.finish();
    },

    // fetch() doesn't tell how much of a file is sent
    send(action, body, entry) {
        return new Promise((resolve) => {
            const request = new XMLHttpRequest();
            request.open('POST', action);
            request.setRequestHeader('Accept', 'application/json');
            request.upload.addEventListener('progress', (event) => {
                entry.loaded = event.lengthComputable ? event.loaded / event.total : 0;
                this.view?.update(entry);
            });
            request.addEventListener('loadend', () => {
                let answer = null;

                try {
                    answer = JSON.parse(request.responseText);
                } catch {
                    // A page, or nothing
                }

                resolve({ status: request.status, answer });
            });
            request.send(body);
        });
    },

    end(entry, said, refused) {
        Object.assign(entry, { said, refused, done: true, loaded: 1, file: null });
        this.view?.update(entry);
    },
};

window.addEventListener('beforeunload', (event) => {
    if (queue.running) {
        event.preventDefault();
    }
});

media.push(['media-upload', (Controller) => class extends Controller {
    static targets = ['label', 'input', 'button', 'help', 'progress', 'list', 'status'];

    static values = { limit: Number, side: Number, bytes: Number, labels: Object };

    connect() {
        // A copy kept for "Back" would show an alt text or a trash as it was, and take the focus from what was chosen
        window.Turbo?.cache.exemptPageFromCache();
        this.buttonTarget.hidden = true;
        this.element.classList.add('is-enhanced');
        document.querySelector('[data-media-upload-open]').hidden = false;
        this.helpTarget.textContent = this.labelsValue.help;
        this.hint = document.createElement('p');
        this.hint.className = 'q-help';
        this.hint.textContent = this.labelsValue.drop;
        this.progressTarget.before(this.hint);
        this.started = false;
        queue.view = this;
        window.addEventListener('dragover', this.over);
        window.addEventListener('dragleave', this.out);
        window.addEventListener('drop', this.drop);
        window.addEventListener('paste', this.paste);
        this.draw();

        if (queue.said && !queue.running) {
            this.speak(queue.said);
            queue.said = null;
        }
    }

    disconnect() {
        if (queue.view === this) {
            queue.view = null;
        }

        // Seen here to its end: the next page starts without the list, unless it says why a file was refused
        if (!queue.running && !queue.said && !queue.refused) {
            queue.entries = [];
        }

        window.removeEventListener('dragover', this.over);
        window.removeEventListener('dragleave', this.out);
        window.removeEventListener('drop', this.drop);
        window.removeEventListener('paste', this.paste);
        this.hint.remove();
        this.buttonTarget.hidden = false;
        this.element.classList.remove('is-enhanced');
    }

    chosen() {
        this.take([...this.inputTarget.files]);
        this.inputTarget.value = '';
    }

    send(event) {
        event.preventDefault();
        this.chosen();
    }

    take(files) {
        if (files.length === 0) {
            return;
        }

        this.started = true;
        queue.add(files, {
            action: this.element.action,
            token: this.element.elements._token.value,
            labels: this.labelsValue,
            limit: this.limitValue,
            side: this.sideValue,
            bytes: this.bytesValue,
        });
    }

    // Anywhere on the page: beside the form, the browser would open the file and leave the page
    over = (event) => {
        if (event.dataTransfer?.types.includes('Files')) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            this.element.classList.add('media-upload--over');
        }
    };

    out = (event) => {
        if (!event.relatedTarget) {
            this.element.classList.remove('media-upload--over');
        }
    };

    drop = (event) => {
        this.element.classList.remove('media-upload--over');

        if (event.dataTransfer?.types.includes('Files')) {
            event.preventDefault();
            this.take([...event.dataTransfer.files]);
        }
    };

    // Text pasted into a field may come with a picture of it, which nobody asked to upload
    paste = (event) => {
        const files = [...event.clipboardData?.files ?? []];

        if (files.length > 0 && !event.target.closest?.('input, textarea, [contenteditable]')) {
            event.preventDefault();
            this.take(files);
        }
    };

    draw() {
        this.progressTarget.hidden = queue.entries.length === 0;
        const list = document.createElement('ul');

        for (const entry of queue.entries) {
            const line = document.createElement('li');
            const name = document.createElement('span');
            name.textContent = entry.name;
            const bar = document.createElement('progress');
            bar.max = 1;
            bar.setAttribute('aria-label', fill(this.labelsValue.progress, { file: entry.name }));
            const said = document.createElement('p');
            said.className = 'media-progress__said';
            line.append(name, bar, said);
            entry.line = line;
            list.append(line);
            this.update(entry);
        }

        this.listTarget.replaceChildren(list);
        this.progressTarget.querySelector('.q-inline')?.remove();

        if (queue.entries.length > 0 && !queue.running && queue.entries.every((entry) => entry.done)) {
            this.offer();
        }
    }

    update({ line, loaded, said, done, refused }) {
        if (!line) {
            return;
        }

        line.classList.toggle('media-progress__refused', refused);
        const bar = line.querySelector('progress');
        bar.value = loaded;
        bar.hidden = done;
        line.querySelector('.media-progress__said').textContent = done ? said : (loaded > 0 ? `${Math.round(loaded * 100)} %` : this.labelsValue.waiting);
    }

    speak(text) {
        say(this.statusTarget, text);
    }

    // All sent. Whoever waited here goes to the new file, unless the list says why another was refused; whoever
    // went on to something else isn't taken from it.
    finish() {
        const waited = this.started && !document.activeElement?.closest('.media-panel, .media-search');

        if (queue.url && !queue.refused && waited && window.Turbo) {
            const url = queue.url;
            queue.url = null;
            window.Turbo.visit(url);

            return;
        }

        this.speak(queue.said);
        queue.said = null;
        this.draw();

        if (waited) {
            this.progressTarget.scrollIntoView({ block: 'nearest' });
        }
    }

    offer() {
        const line = document.createElement('p');
        line.className = 'q-inline';

        if (queue.url) {
            const link = document.createElement('a');
            link.className = 'q-btn q-btn--ghost q-btn--sm';
            link.href = queue.url;
            link.textContent = this.labelsValue.show;
            link.addEventListener('click', () => { queue.url = null; });
            line.append(link);
        }

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'q-btn q-btn--ghost q-btn--sm';
        close.textContent = this.labelsValue.clear;
        close.addEventListener('click', () => {
            queue.entries = [];
            this.draw();
            this.inputTarget.focus();
        });
        line.append(close);
        this.progressTarget.append(line);
    }
}]);

// The describe form with text that isn't saved yet, if any: whatever leaves the page waits for it.
let unsaved = null;

media.push(['media-describe', (Controller) => class extends Controller {
    static targets = ['alt', 'name', 'clear', 'said'];

    static values = { labels: Object };

    connect() {
        this.saving = Promise.resolve(true);
        // The text that couldn't be saved, and the one whose loss was warned of
        this.failed = null;
        this.warned = null;
        this.told = 0;
    }

    disconnect() {
        clearTimeout(this.timer);

        // Gone another way, e.g. with the browser's Back: nobody is left to tell, but the text is sent
        if (unsaved === this) {
            unsaved = null;

            if (this.changed) {
                this.request(true).catch(() => {});
            }
        }
    }

    // What differs from the server's: defaultValue is what the page came with, or what was saved since
    get fields() {
        return [...this.altTargets, this.nameTarget].filter((field) => field.value !== field.defaultValue && !(field === this.nameTarget && field.value.trim() === ''));
    }

    get changed() {
        return this.fields.length > 0;
    }

    get typedNow() {
        return JSON.stringify([...this.altTargets, this.nameTarget].map((field) => field.value));
    }

    typed(event) {
        unsaved = this.changed ? this : null;
        clearTimeout(this.timer);

        // Emptied to write another, or half a name: those wait until the field is left
        if (this.altTargets.includes(event.target) && event.target.value.trim() !== '') {
            this.timer = setTimeout(() => this.save(), 1200);
        }
    }

    left() {
        unsaved = this.changed ? this : null;
        this.save();
    }

    // The form's button saves in place too: what can't be saved stays on the page
    async keep(event) {
        event.preventDefault();
        const said = this.told;

        // Nothing was left to save
        if (await this.save() && this.told === said) {
            this.tell(this.labelsValue.saved, false);
        }
    }

    // One after the other, so an older text never lands on a newer one. True once everything is saved.
    save() {
        clearTimeout(this.timer);
        this.saving = this.saving.then(() => (this.changed ? this.send() : true));

        return this.saving;
    }

    async send() {
        // The page was left meanwhile, which sent it
        if (!this.element.isConnected) {
            return false;
        }

        const typed = this.typedNow;
        const fields = this.fields;
        const values = fields.map((field) => field.value);
        let wrong = this.labelsValue.failed;

        try {
            const response = await this.request();
            const answer = await answerOf(response);

            if (response.ok && answer) {
                this.saved(fields, values, answer);

                return !this.changed;
            }

            wrong = answer?.message ?? (response.ok || response.status === 403 ? this.labelsValue.expired : this.labelsValue.failed);

            if (answer?.clear) {
                this.clearTarget.hidden = false;
            }
        } catch {
            // Offline
        }

        this.failed = typed;
        this.wrong = wrong;
        this.tell(wrong, true);

        return false;
    }

    request(leaving = false) {
        const form = new FormData(this.element);
        const changed = this.fields.map((field) => field.name);

        for (const field of [...this.altTargets, this.nameTarget]) {
            if (!changed.includes(field.name)) {
                form.delete(field.name);
            }

            // For the form without a script: here, what changed is known since the last save
            form.delete(field.name.replace(/^(alt|name)/, '$1_was'));
        }

        form.set('do', 'describe');

        return fetch(this.element.action, { method: 'POST', body: form, headers: { Accept: 'application/json' }, keepalive: leaving });
    }

    saved(fields, values, { name, message, card }) {
        this.failed = null;
        fields.forEach((field, index) => {
            const typedOn = field.value !== values[index];
            field.defaultValue = values[index];

            if (field === this.nameTarget && !typedOn) {
                // As it's kept: with the ending of what the file is
                field.defaultValue = name;
                field.value = name;
            }
        });
        const box = this.clearTarget.querySelector('input');

        // The box goes, and would take the focus with it
        if (document.activeElement === box) {
            (fields.find((field) => this.altTargets.includes(field)) ?? this.altTargets[0]).focus();
        }

        box.checked = false;
        this.clearTarget.hidden = true;
        document.getElementById('media-file').textContent = name;
        const shown = document.querySelector('.media-card[aria-current="true"]');

        if (shown) {
            shown.innerHTML = card;
        }

        unsaved = this.changed ? this : null;
        this.tell(message, false);
    }

    tell(text, wrong) {
        this.told++;
        this.saidTarget.classList.toggle('media-describe__said--wrong', wrong);
        say(this.saidTarget, text);
    }

    // Before the page is left: true when it may be. What can't be saved is said, and stays; choosing the same
    // again leaves without it.
    async settle() {
        let saved = await this.save();

        // Typed on while it was saved: once more
        while (!saved && this.failed === null && this.element.isConnected) {
            saved = await this.save();
        }

        if (saved || this.warned === this.typedNow) {
            unsaved = null;

            return true;
        }

        // Left another way meanwhile
        if (!this.element.isConnected) {
            return false;
        }

        this.warned = this.typedNow;
        this.tell(`${this.wrong} ${this.labelsValue.leave}`, true);
        this.saidTarget.scrollIntoView({ block: 'center' });

        return false;
    }
}]);

// Links: Turbo asks before it visits
document.addEventListener('turbo:before-visit', async (event) => {
    if (!unsaved) {
        return;
    }

    event.preventDefault();
    const { url } = event.detail;

    if (await unsaved.settle()) {
        window.Turbo.visit(url);
    }
});

// Turbo fetches a link's page ahead when the mouse rests on it: beside a text that's being written, that page
// would show the text as it was
document.addEventListener('turbo:before-prefetch', (event) => {
    if (document.querySelector('.media-describe')) {
        event.preventDefault();
    }
});

// Forms, e.g. the search or a deletion: before Turbo sees them
window.addEventListener('submit', async (event) => {
    const form = event.target;

    if (!unsaved || form === unsaved.element) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    if (await unsaved.settle()) {
        form.requestSubmit(event.submitter);
    }
}, true);

// Closing the tab, or a page that isn't the admin's: the text is sent on the way out, and the browser asks
// when it couldn't be saved before
window.addEventListener('beforeunload', (event) => {
    if (unsaved && unsaved.failed === unsaved.typedNow) {
        event.preventDefault();
    }
});
window.addEventListener('pagehide', () => {
    if (unsaved?.changed) {
        unsaved.request(true).catch(() => {});
    }
});

// After a form of the library, the focus goes to the file that's shown now: a redirect's "#media-file" is
// lost on the way through fetch().
let moved = false;
document.addEventListener('turbo:submit-end', (event) => {
    moved = event.detail.success && /\/media\/(undo|[0-9a-f-]{36}(\/replace)?)$/.test(new URL(event.target.action, window.location.href).pathname);
});
document.addEventListener('turbo:load', () => {
    const target = moved ? document.getElementById('media-file') ?? document.getElementById('media-empty') : null;
    moved = false;
    target?.focus();
});

// Images without a small version, e.g. from items: whoever manages the library makes a few with each look at
// the grid. One that failed isn't tried again until the admin is loaded anew.
const tried = new Set();

media.push(['media-thumbnails', (Controller) => class extends Controller {
    static targets = ['image'];

    static values = { side: Number, bytes: Number, token: String };

    static A_FEW = 4;

    connect() {
        if (!navigator.connection?.saveData) {
            this.stop = new AbortController();
            this.make(this.stop.signal);
        }
    }

    disconnect() {
        this.stop?.abort();
    }

    async make(signal) {
        for (const card of this.imageTargets.filter(({ dataset }) => !tried.has(dataset.to)).slice(0, this.constructor.A_FEW)) {
            try {
                const image = await fetch(card.dataset.file, { signal });
                const small = image.ok ? await smallVersion(await image.blob(), this.sideValue, this.bytesValue) : null;
                tried.add(card.dataset.to);

                if (!small || signal.aborted) {
                    continue;
                }

                const body = new FormData();
                body.append('_token', this.tokenValue);
                body.append('thumbnail', small, 'thumbnail');
                const response = await fetch(card.dataset.to, { method: 'POST', body, headers: { Accept: 'application/json' }, signal });
                const { picture } = (response.ok ? await answerOf(response) : null) ?? {};

                if (picture) {
                    const shown = Object.assign(document.createElement('img'), { src: picture, alt: '', decoding: 'async' });
                    card.querySelector('.media-card__picture')?.replaceChildren(shown);
                }
            } catch {
                // Left the page, or offline
                return;
            }
        }
    }
}]);

// The file field's list of the library: the field for an older file's name searches instead. What's chosen
// stays in the list, whatever is searched for.
media.push(['media-picker', (Controller) => class extends Controller {
    static targets = ['choices', 'label', 'search', 'help', 'found'];

    static values = { url: String, name: String, labels: Object };

    connect() {
        const search = this.searchTarget;
        this.was = { name: search.name, label: this.labelTarget.textContent, help: this.helpTarget.textContent };
        // Not part of the form any more: it finds files, and names none
        search.removeAttribute('name');
        search.type = 'search';
        this.labelTarget.textContent = this.labelsValue.search;
        this.helpTarget.textContent = this.labelsValue.help;
        this.choicesTarget.before(search.closest('.media-field__named'));

        if (search.value.trim() !== '') {
            this.find();
        }
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.searchTarget.name = this.was.name;
        this.searchTarget.type = 'text';
        this.labelTarget.textContent = this.was.label;
        this.helpTarget.textContent = this.was.help;
    }

    typed(event) {
        // Nothing of the item changed, so the editor has nothing to save or check
        event.stopPropagation();
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.find(), 250);
    }

    key(event) {
        if (event.key === 'Enter') {
            // It searches; it never sends the item's form
            event.preventDefault();
            clearTimeout(this.timer);
            this.find();
        }
    }

    async find() {
        this.request?.abort();
        this.request = new AbortController();
        const { signal } = this.request;

        try {
            const response = await fetch(`${this.urlValue}&q=${encodeURIComponent(this.searchTarget.value.trim())}`, { headers: { Accept: 'text/html' }, signal });
            const found = response.ok ? new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-found]') : null;

            if (!found) {
                say(this.foundTarget, this.labelsValue.failed);

                return;
            }

            this.show([...found.children]);
            say(this.foundTarget, found.dataset.found);
        } catch (error) {
            if (error.name !== 'AbortError') {
                say(this.foundTarget, this.labelsValue.failed);
            }
        }
    }

    show(found) {
        const [none, ...before] = this.choicesTarget.querySelectorAll('.media-field__choice');
        const chosen = before.find((choice) => choice.querySelector('input').checked);
        const id = chosen?.querySelector('input').value;
        const others = found.filter((choice) => choice.querySelector('input').value !== id);
        others.forEach((choice) => { choice.querySelector('input').name = this.nameValue; });
        before.filter((choice) => choice !== chosen).forEach((choice) => choice.remove());
        (chosen ?? none).after(...others);
    }
}]);

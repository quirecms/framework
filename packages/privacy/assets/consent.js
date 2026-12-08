// Quire's consent loader (quire/privacy). A static file from the site itself, so the site's
// Content-Security-Policy needs no nonce for it and pages stay cacheable. It reads what the page
// declares (#quire-consent-config), shows the banner to visitors who haven't chosen, keeps their
// choice in a first-party cookie, and starts a service's script only once it's allowed.
//
// A service's script is a JavaScript module of the site's. It may export:
//   start({config, consent}): run, e.g. load the vendor's script (its host is in the policy)
//   stop(): stop what it can (the loader also removes the service's first-party cookies)
//
// Embeds that trusted shortcodes print from such a service wait in a placeholder ([data-consent-embed],
// quire/privacy's EmbedGuard): "Load it" puts back that one, this time; "Always allow" keeps a "yes" for
// the service. Withdrawing holds them again.
//
// Themes and extensions can use window.quire.consent: allows(serviceOrCategory), set({id: bool}),
// services(), open(), and the "quire:consent" event on document (detail: {allowed, withdrawn}).

const element = document.getElementById('quire-consent-config');
const config = read(element);

if (config) {
    start(config);
}

function read(script) {
    try {
        const data = JSON.parse(script?.textContent ?? '');

        return data && data.v === 1 && Array.isArray(data.services) ? data : null;
    } catch {
        return null;
    }
}

function start(config) {
    const banner = document.querySelector('[data-consent-banner]');
    const dialog = document.querySelector('[data-consent-dialog]');
    const status = document.querySelector('[data-consent-status]');
    const services = config.services;
    const byId = new Map(services.map((service) => [service.id, service]));
    // Global Privacy Control or Do Not Track: nothing runs, no banner; the dialog says why.
    const signal = config.signals === true && (navigator.globalPrivacyControl === true || navigator.doNotTrack === '1' || window.doNotTrack === '1');
    const started = new Set();
    const modules = new Map();
    let choice = signal ? null : stored();
    let returnFocus = null;
    // A choice made with the mouse moves focus without scrolling: the page stays where the visitor was.
    // With the keyboard, the page follows focus, which is how it's seen.
    let byPointer = false;

    const api = {
        allows(id) {
            if (byId.has(id)) {
                return allowed(id);
            }

            return services.some((service) => service.category === id && allowed(service.id));
        },
        set(changes) {
            const next = current();

            for (const [key, value] of Object.entries(changes ?? {})) {
                for (const service of services) {
                    if (service.id === key || service.category === key) {
                        next[service.id] = value === true;
                    }
                }
            }

            save(next);
        },
        services() {
            return services.map((service) => ({id: service.id, label: service.label, category: service.category, allowed: allowed(service.id)}));
        },
        open() {
            openDialog(document.activeElement);
        },
    };

    window.quire = window.quire ?? {};
    window.quire.consent = api;

    for (const opener of document.querySelectorAll('.quire-consent__opener[data-consent-open]')) {
        opener.hidden = false;
    }

    // Embeds held until consent (a trusted shortcode's video, map…): their buttons work from now on.
    const loaded = [];

    for (const actions of document.querySelectorAll('[data-consent-embed] [data-consent-embed-actions]')) {
        actions.hidden = false;

        for (const allow of actions.querySelectorAll('[data-consent-embed-allow]')) {
            allow.hidden = signal;
        }
    }

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target.closest('[data-consent-embed-load], [data-consent-embed-allow]') : null;
        const box = target?.closest('[data-consent-embed]');

        if (!target || !box) {
            return;
        }

        if (target.hasAttribute('data-consent-embed-allow') && box.dataset.consentEmbed) {
            // Kept as the visitor's choice, and logged; every embed of the service loads.
            api.set({[box.dataset.consentEmbed]: true});
        } else {
            // This one, this time: the click is the visitor's own action, and nothing is kept.
            reveal(box, true);
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target.closest('[data-consent-accept], [data-consent-reject], [data-consent-save], [data-consent-open]') : null;

        if (!target || signal && !target.hasAttribute('data-consent-open')) {
            return;
        }

        const inBanner = banner?.contains(target) ?? false;
        // A click from Enter or Space has no pointer, so no count of clicks.
        byPointer = event.detail > 0;

        if (target.hasAttribute('data-consent-open')) {
            openDialog(target);
        } else if (target.hasAttribute('data-consent-accept')) {
            save(everything(true, inBanner));
        } else if (target.hasAttribute('data-consent-reject')) {
            save(everything(false, inBanner));
        } else {
            save(fromDialog());
        }

        if (!target.hasAttribute('data-consent-open')) {
            if (dialog?.open) {
                dialog.close();
            }

            hideBanner(inBanner);
        }
    });

    dialog?.addEventListener('change', (event) => {
        const box = event.target;

        if (!(box instanceof HTMLInputElement)) {
            return;
        }

        const category = box.dataset.consentCategory;

        if (category) {
            for (const service of dialog.querySelectorAll(`[data-consent-of="${category}"]`)) {
                service.checked = box.checked;
            }
        }

        syncCategories();
    });

    // Escape closes it: the keyboard's, whatever opened it.
    dialog?.addEventListener('cancel', () => {
        byPointer = false;
    });

    dialog?.addEventListener('close', () => {
        // Back to what opened it, unless that went with the banner: then the opener, or the page.
        const visible = returnFocus !== null && returnFocus.isConnected && returnFocus.getClientRects().length > 0;
        (visible ? returnFocus : document.querySelector('.quire-consent__opener:not([hidden])') ?? document.querySelector('main'))?.focus?.({preventScroll: byPointer});
        returnFocus = null;
        byPointer = false;
    });

    apply(null);

    if (!signal && (choice === null || unasked().length > 0)) {
        showBanner();
    }

    // A "yes" holds for the service as it was (its revision: category, hosts, cookies).
    function allowed(id, from = choice) {
        return !signal && from !== null && byId.has(id) && from.s[id] === byId.get(id).revision;
    }

    // Services the visitor hasn't answered for as they are now: added since, or changed since a "yes".
    // They're asked about by name; other answers are kept.
    function unasked() {
        return choice === null ? services : services.filter((service) => !(service.id in choice.s) || choice.s[service.id] !== false && choice.s[service.id] !== service.revision);
    }

    // The visitor's answers that still hold, as true and false; unanswered services are left out.
    function current() {
        const answers = {};

        if (choice !== null) {
            for (const service of services) {
                if (choice.s[service.id] === false) {
                    answers[service.id] = false;
                } else if (allowed(service.id)) {
                    answers[service.id] = true;
                }
            }
        }

        return answers;
    }

    function everything(value, onlyNew) {
        const next = current();

        for (const service of onlyNew && choice !== null ? unasked() : services) {
            next[service.id] = value;
        }

        return next;
    }

    function fromDialog() {
        const next = current();

        for (const box of dialog?.querySelectorAll('[data-consent-service]') ?? []) {
            next[box.dataset.consentService] = box.checked;
        }

        return next;
    }

    function stored() {
        const name = `${config.cookie.name}=`;
        const raw = document.cookie.split('; ').find((cookie) => cookie.startsWith(name));

        if (!raw) {
            return null;
        }

        try {
            const data = JSON.parse(atob(raw.slice(name.length).replace(/-/g, '+').replace(/_/g, '/')));

            if (data.v !== 1 || typeof data.id !== 'string' || !Number.isInteger(data.t) || typeof data.s !== 'object' || data.s === null) {
                return null;
            }

            const s = {};

            for (const [id, value] of Object.entries(data.s)) {
                if (value === false || typeof value === 'string' && /^[0-9a-f]{1,64}$/.test(value)) {
                    s[id] = value;
                }
            }

            const expires = new Date(data.t * 1000);
            expires.setMonth(expires.getMonth() + (Object.values(s).some((value) => typeof value === 'string') ? config.months.choice : config.months.again));

            return expires > new Date() ? {v: 1, id: data.id, t: data.t, r: data.r, s} : null;
        } catch {
            return null;
        }
    }

    // next: true or false by service ID. Kept as the service's revision for a "yes", false for a "no".
    function save(next) {
        const before = choice;
        const s = {};

        for (const [id, yes] of Object.entries(next)) {
            if (byId.has(id)) {
                s[id] = yes === true ? byId.get(id).revision : false;
            }
        }

        const months = Object.values(s).some((value) => typeof value === 'string') ? config.months.choice : config.months.again;
        choice = {v: 1, id: before?.id ?? randomId(), t: Math.floor(Date.now() / 1000), r: config.revision, s};
        const value = btoa(JSON.stringify(choice)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        document.cookie = `${config.cookie.name}=${value}; Path=/; Max-Age=${months * 31 * 86400}; SameSite=Lax${config.cookie.secure ? '; Secure' : ''}`;
        record(choice);
        const withdrawn = apply(before);

        // What was saved, in the words of the footer's state ("Saved: Analytics off.")
        announce(withdrawn.length > 0
            ? withdrawn.map((service) => config.messages.off.replace('{label}', service.label)).join(' ')
            : config.messages.saved.replace('{state}', stateText(true)));
    }

    // The site keeps each choice as proof (its random ID, the answers, never the visitor's account).
    function record(made) {
        if (!config.log) {
            return;
        }

        // Nothing of the page: no address, no referrer (on a reset page, the address is the token)
        fetch(config.log, {method: 'POST', keepalive: true, credentials: 'same-origin', referrerPolicy: 'no-referrer', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({id: made.id, s: made.s})})
            .catch(() => {});
    }

    // Starts what's allowed and stops what isn't; returns the services withdrawn just now.
    function apply(before) {
        const now = [];
        const withdrawn = [];

        for (const service of services) {
            const yes = allowed(service.id);

            if (yes && !started.has(service.id)) {
                started.add(service.id);
                now.push(service.id);
                run(service);
            } else if (!yes && (started.has(service.id) || allowed(service.id, before))) {
                started.delete(service.id);
                withdrawn.push(service);
                modules.get(service.id)?.stop?.();
                removeCookies(service);
            }
        }

        embeds(withdrawn.map((service) => service.id));
        showState();
        document.dispatchEvent(new CustomEvent('quire:consent', {detail: {allowed: now, withdrawn: withdrawn.map((service) => service.id)}}));

        return withdrawn;
    }

    // The visitor's choice beside "Cookie settings", from the very choice that decides what loads (the
    // same `allowed`), never re-read from the cookie. Empty and hidden before a choice;
    // under a privacy signal (Global Privacy Control), everything is off, and it says so. A state, not
    // news: no live region.
    function showState() {
        const states = document.querySelectorAll('[data-consent-state]');
        const text = stateText();

        for (const state of states) {
            write(state, text);
            state.hidden = text === '';
        }
    }

    // The footer's state ("Analytics off · Marketing on"), or, in a sentence, what was saved ("analytics off,
    // marketing on"): each category's own words there, which agree in each language.
    function stateText(inSentence = false) {
        const categories = [...new Set(services.map((service) => service.category))];

        return choice === null && !signal ? '' : categories.map((category) => {
            const label = config.categories?.[category] ?? category;
            // Choices are per service (the dialog has a switch for each), so a category can be mixed: "on"
            // only when all its services are allowed, "off" when none is, and "some on" between
            const answers = services.filter((service) => service.category === category).map((service) => allowed(service.id));
            const state = answers.every(Boolean) ? 'on' : (answers.some(Boolean) ? 'some' : 'off');

            if (inSentence && config.saved?.[category]?.[state]) {
                return config.saved[category][state];
            }

            const message = {on: config.messages.stateOn, some: config.messages.stateSome, off: config.messages.stateOff}[state];

            return message.replace('{category}', label);
        }).join(inSentence ? ', ' : (config.messages.stateSeparator ?? ' · '));
    }

    // Puts back the embeds of services the visitor allows, and holds again those of services withdrawn.
    function embeds(withdrawn) {
        for (const entry of [...loaded]) {
            if (withdrawn.includes(entry.service)) {
                const first = entry.nodes.find((node) => node.isConnected);
                first?.before(entry.box);

                for (const node of entry.nodes) {
                    node.remove();
                }

                loaded.splice(loaded.indexOf(entry), 1);
            }
        }

        for (const box of document.querySelectorAll('[data-consent-embed]')) {
            if (box.dataset.consentEmbed && allowed(box.dataset.consentEmbed)) {
                reveal(box, false);
            }
        }
    }

    // The embed in place of its placeholder. In test mode nothing loads; the placeholder says so.
    function reveal(box, focus) {
        const data = box.querySelector('script[data-consent-embed-content]');
        let html;

        try {
            html = JSON.parse(data?.textContent ?? 'null');
        } catch {
            html = null;
        }

        if (config.test || typeof html !== 'string') {
            return;
        }

        // Read by the browser's own parser, inert until it's in the page; scripts made that way never
        // run, so each is made again, as the page's own would be (the policy still decides).
        // This is HTML on purpose, and safe: the data is written by the server from a trusted
        // shortcode's output, after quire/privacy's guard, never from what visitors send or editors
        // write (content is sanitised). Parsing it here, not on the server, is what keeps it from
        // escaping the placeholder. Static analysis flags it; don't "fix" it.
        const parsed = document.createElement('template');
        parsed.innerHTML = html;

        for (const old of parsed.content.querySelectorAll('script')) {
            const script = document.createElement('script');

            for (const attribute of old.attributes) {
                script.setAttribute(attribute.name, attribute.value);
            }

            script.async = false;
            script.textContent = old.textContent;
            old.replaceWith(script);
        }

        const content = document.importNode(parsed.content, true);
        const nodes = [...content.childNodes];
        box.replaceWith(content);
        loaded.push({service: box.dataset.consentEmbed, box, nodes});

        if (focus) {
            nodes.find((node) => node instanceof HTMLElement)?.focus?.();
        }
    }

    async function run(service) {
        // In test mode visitors are asked as usual, and nothing is sent.
        if (config.test || !service.script) {
            return;
        }

        try {
            const module = await import(service.script);
            modules.set(service.id, module);
            module.start?.({config: service.config, consent: api});
        } catch (error) {
            console.error(`Quire: the service "${service.id}" didn't start.`, error);
        }
    }

    // The service's own cookies on the site's domain, where the browser lets a page remove them.
    function removeCookies(service) {
        const names = document.cookie.split('; ').map((cookie) => cookie.split('=')[0]).filter((name) => service.cookies.some((pattern) => pattern.endsWith('*') ? name.startsWith(pattern.slice(0, -1)) : name === pattern));
        const parts = location.hostname.split('.');
        const domains = [''];

        for (let i = 0; i < parts.length - 1; i++) {
            domains.push(`; Domain=.${parts.slice(i).join('.')}`);
        }

        for (const name of names) {
            for (const domain of domains) {
                document.cookie = `${name}=; Path=/; Max-Age=0${domain}`;
            }
        }
    }

    function showBanner() {
        if (!banner) {
            return;
        }

        const added = choice === null ? [] : unasked();
        const note = banner.querySelector('[data-consent-new]');

        if (note && added.length > 0) {
            note.querySelector('[data-consent-new-names]').textContent = added.map((service) => service.label).join(', ');
            note.hidden = false;
        }

        banner.hidden = false;
        document.documentElement.classList.add('quire-consent-shown');
        // The page keeps room for the banner, so it covers nothing at the end of the page.
        new ResizeObserver(() => document.documentElement.style.setProperty('--quire-consent-height', `${banner.offsetHeight}px`)).observe(banner);
    }

    function hideBanner(fromBanner) {
        if (!banner || banner.hidden) {
            return;
        }

        banner.hidden = true;
        document.documentElement.classList.remove('quire-consent-shown');
        document.documentElement.style.removeProperty('--quire-consent-height');

        if (fromBanner) {
            const opener = document.querySelector('.quire-consent__opener:not([hidden])');
            const main = document.querySelector('main');
            (opener ?? main)?.focus?.({preventScroll: byPointer});
        }
    }

    function openDialog(opener) {
        if (!dialog) {
            return;
        }

        returnFocus = opener instanceof HTMLElement ? opener : null;

        for (const box of dialog.querySelectorAll('[data-consent-service]')) {
            box.checked = allowed(box.dataset.consentService);
            box.disabled = signal;
        }

        for (const box of dialog.querySelectorAll('[data-consent-category]')) {
            box.disabled = signal;
        }

        for (const button of dialog.querySelectorAll('[data-consent-accept], [data-consent-reject], [data-consent-save]')) {
            button.hidden = signal;
        }

        const id = dialog.querySelector('[data-consent-id]');

        if (id) {
            id.hidden = choice === null;
            id.querySelector('code').textContent = choice?.id ?? '';
        }

        const note = dialog.querySelector('[data-consent-signal]');

        if (note) {
            note.hidden = !signal;
        }

        syncCategories();
        dialog.showModal();
    }

    function syncCategories() {
        for (const box of dialog?.querySelectorAll('[data-consent-category]') ?? []) {
            const members = [...dialog.querySelectorAll(`[data-consent-of="${box.dataset.consentCategory}"]`)];
            const on = members.filter((member) => member.checked).length;
            box.checked = members.length > 0 && on === members.length;
            box.indeterminate = on > 0 && on < members.length;
        }
    }

    function announce(message) {
        if (status) {
            status.textContent = '';
            // A change the screen reader notices even when the same text comes twice.
            requestAnimationFrame(() => {
                write(status, message);
            });
        }
    }

    // A text the page's language has no translation of is the fallback's (English), marked as
    // quire_trans marks it: read as English, its punctuation kept in place on a right-to-left page.
    function write(element, text) {
        if (!config.lang || text === '') {
            element.textContent = text;

            return;
        }

        const bdi = document.createElement('bdi');
        bdi.lang = config.lang;
        bdi.textContent = text;
        element.replaceChildren(bdi);
    }
}

function randomId() {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);

    return [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

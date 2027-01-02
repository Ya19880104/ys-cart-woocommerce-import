// The admin page in a small fake browser: the real template (PHP tags resolved to their Chinese text) and the real
// admin.js in a vm, with a fake server that keeps jobs in memory. Tests press the same buttons a store does.
// Only what the page uses is built. No site, network, PHP or browser.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.resolve(__dirname, '../..');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8').replace(/\r\n/g, '\n');

/* ── template → HTML ── */
function templateHtml(source = read('templates/admin/app.php'), giftState = 'mark') {
    let html = source.slice(source.indexOf('?>') + 2);
    // Only one of the three birthday gift notes is printed.
    html = html.replace(/<\?php if \(\$ys_cwci_gift_state === 'mark'\) : \?>([\s\S]*?)<\?php elseif \(\$ys_cwci_gift_state === 'gift_off'\) : \?>([\s\S]*?)<\?php else : \?>([\s\S]*?)<\?php endif; \?>/,
        (all, mark, off, on) => ({ mark, gift_off: off, gift_on: on })[giftState]);
    html = html.replace(/<\?php \$ys_cwci_help\('([^']+)', __\('([^']+)'[^)]*\)\); \?>/g,
        '<button type="button" class="ys-cwci-help" data-ys-cwci-help aria-expanded="false" aria-controls="$1" aria-label="$2的說明">?</button>');
    html = html.replace(/<\?php echo esc_(?:html|attr)__\('([^']*)', 'ys-cart-woocommerce-import'\); \?>/g, '$1');
    return html.replace(/<\?php[\s\S]*?\?>/g, '');
}

/* ── a small DOM ── */
const VOID = ['input', 'br', 'hr', 'img'];
const decode = (text) => text.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&');
const encode = (text) => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function parseSelector(text) {
    return text.split(',').map((one) => one.trim().split(/\s+/).map((part) => {
        const tests = [];
        const left = part.replace(/\[([\w-]+)(?:="([^"]*)")?\]|\.([\w-]+)|#([\w-]+)|:checked|^[a-z][\w-]*/g, (token, attr, value, cls, id) => {
            if (attr) { tests.push((el) => el.hasAttribute(attr) && (value === undefined || el.getAttribute(attr) === value)); }
            else if (cls) { tests.push((el) => el.classList.contains(cls)); }
            else if (id) { tests.push((el) => el.id === id); }
            else if (token === ':checked') { tests.push((el) => el.checked === true); }
            else { tests.push((el) => el.tag === token); }
            return '';
        });
        if (left) { throw new Error(`selector not supported: ${text}`); }
        return (el) => tests.every((test) => test(el));
    }));
}
function matchChain(el, chain) {
    if (!chain[chain.length - 1](el)) { return false; }
    let node = el.parent;
    for (let i = chain.length - 2; i >= 0; i--) {
        while (node && !chain[i](node)) { node = node.parent; }
        if (!node) { return false; }
        node = node.parent;
    }
    return true;
}

class Element {
    constructor(doc, tag, attrs = {}) {
        this.doc = doc; this.tag = tag; this.attrs = { ...attrs }; this.children = []; this.parent = null; this.handlers = {};
        this.checked = 'checked' in attrs;
        this.typed = null; this.files = [];
        const el = this;
        this.classList = {
            list: () => String(el.attrs.class || '').split(/\s+/).filter(Boolean),
            contains(name) { return this.list().includes(name); },
            toggle(name, on = !this.contains(name)) { el.attrs.class = this.list().filter((one) => one !== name).concat(on ? [name] : []).join(' '); return on; },
            add(name) { this.toggle(name, true); }, remove(name) { this.toggle(name, false); },
        };
    }
    get id() { return this.attrs.id || ''; }
    get name() { return this.attrs.name || ''; }
    get className() { return this.attrs.class || ''; }
    set className(value) { this.attrs.class = String(value); }
    get tagName() { return this.tag.toUpperCase(); }
    hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name); }
    getAttribute(name) { return this.hasAttribute(name) ? this.attrs[name] : null; }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    flag(name, on) { if (on) { this.attrs[name] = ''; } else { delete this.attrs[name]; } }
    get hidden() { return this.hasAttribute('hidden'); } set hidden(on) { this.flag('hidden', on); }
    get disabled() { return this.hasAttribute('disabled'); } set disabled(on) { this.flag('disabled', on); }
    get open() { return this.hasAttribute('open'); } set open(on) { this.flag('open', on); }
    get value() {
        if (this.tag === 'select') {
            const options = this.querySelectorAll('option');
            const picked = options.find((one) => one.getAttribute('value') === this.typed) || options.find((one) => one.hasAttribute('selected')) || options[0];
            return picked ? picked.getAttribute('value') : '';
        }
        if (this.typed !== null) { return this.typed; }
        return this.tag === 'textarea' ? this.textContent : (this.attrs.value || '');
    }
    set value(text) { this.typed = String(text); if (this.attrs.type === 'file') { this.files = []; } }
    get textContent() { return this.children.map((one) => (typeof one === 'string' ? one : one.textContent)).join(''); }
    set textContent(text) { this.children = text === '' ? [] : [String(text)]; }
    get innerHTML() { return this.children.map((one) => (typeof one === 'string' ? encode(one) : one.outerHTML)).join(''); }
    set innerHTML(html) { this.children = []; parseInto(this, String(html)); }
    get outerHTML() {
        const attrs = Object.entries(this.attrs).map(([name, value]) => (value === '' ? ` ${name}` : ` ${name}="${encode(value)}"`)).join('');
        return VOID.includes(this.tag) ? `<${this.tag}${attrs}>` : `<${this.tag}${attrs}>${this.innerHTML}</${this.tag}>`;
    }
    appendChild(node) { node.parent = this; this.children.push(node); return node; }
    remove() { if (this.parent) { this.parent.children = this.parent.children.filter((one) => one !== this); this.parent = null; } }
    contains(node) { for (let el = node; el; el = el.parent) { if (el === this) { return true; } } return false; }
    descendants() { return this.children.flatMap((one) => (typeof one === 'string' ? [] : [one, ...one.descendants()])); }
    querySelectorAll(selector) {
        const chains = parseSelector(selector);
        return this.descendants().filter((el) => chains.some((chain) => matchChain(el, chain)));
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    matches(selector) { return parseSelector(selector).some((chain) => matchChain(this, chain)); }
    closest(selector) { let el = this; while (el && !el.matches(selector)) { el = el.parent; } return el; }
    addEventListener(type, handler) { (this.handlers[type] ||= []).push(handler); }
    dispatch(type, props = {}) {
        const event = { type, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...props };
        for (let el = this; el; el = el.parent) { (el.handlers[type] || []).forEach((handler) => handler(event)); }
        return event;
    }
    focus() { this.doc.activeElement = this; }
    scrollIntoView() {}
    get offsetParent() { return this.shown ? this.parent : null; }
    /* What a person can see: nothing above it is hidden, and it is not inside a closed <details> (its summary is). */
    get shown() {
        for (let el = this; el; el = el.parent) {
            if (el.hidden) { return false; }
            const box = el.parent;
            if (box && box.tag === 'details' && !box.open && el.tag !== 'summary') { return false; }
        }
        return true;
    }
    /* The text a person can read here: hidden parts are left out. */
    get seenText() { return this.children.map((one) => (typeof one === 'string' ? one : (one.shown ? one.seenText : ''))).join(''); }
    reset() {
        this.querySelectorAll('input, textarea, select').forEach((field) => { field.typed = null; field.files = []; field.checked = field.hasAttribute('checked'); });
    }
}

function parseInto(parent, html) {
    const stack = [parent];
    const token = /<!--[\s\S]*?-->|<(\/?)([a-zA-Z][\w-]*)((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*\/?>|[^<]+|</g;
    for (const part of html.matchAll(token)) {
        const top = stack[stack.length - 1];
        if (part[0].startsWith('<!--')) { continue; }
        if (!part[2]) { top.children.push(decode(part[0])); continue; }
        const tag = part[2].toLowerCase();
        if (part[1]) {
            const at = stack.map((el) => el.tag).lastIndexOf(tag);
            if (at < 1) { throw new Error(`unexpected closing tag </${tag}>`); }
            if (at !== stack.length - 1) { throw new Error(`<${stack[stack.length - 1].tag}> is not closed before </${tag}>`); }
            stack.length = at;
            continue;
        }
        const attrs = {};
        for (const pair of part[3].matchAll(/([^\s=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s]+)))?/g)) {
            attrs[pair[1]] = decode(pair[2] ?? pair[3] ?? pair[4] ?? '');
        }
        const el = top.appendChild(new Element(parent.doc, tag, attrs));
        if (!VOID.includes(tag)) { stack.push(el); }
    }
    if (stack.length !== 1) { throw new Error(`<${stack[stack.length - 1].tag}> is never closed`); }
}

class FakeFormData {
    constructor(form) {
        this.rows = [];
        if (!form) { return; }
        form.querySelectorAll('input, textarea, select').forEach((field) => {
            if (!field.name || field.disabled) { return; }
            const type = field.attrs.type || '';
            if (['checkbox', 'radio'].includes(type)) { if (field.checked) { this.rows.push([field.name, field.value || 'on']); } return; }
            if (type === 'file') { this.rows.push([field.name, field.files[0] || { name: '' }]); return; }
            this.rows.push([field.name, field.value]);
        });
    }
    get(name) { const row = this.rows.find((one) => one[0] === name); return row ? row[1] : null; }
    append(name, value) { this.rows.push([name, value]); }
    set(name, value) { this.rows = this.rows.filter((one) => one[0] !== name); this.append(name, value); }
}

/* Where WordPress sends a REST address. "Plain" permalinks carry the route in ?rest_route=, the others in the path; anything
   after a second "?" belongs to the value before it, so the route is not found. */
function restAddress(url) {
    const at = new URL(url);
    const full = at.searchParams.has('rest_route') ? at.searchParams.get('rest_route') : at.pathname.replace('/wp-json', '');
    const space = '/ys-cart-wc-import/v1';
    return { route: full.startsWith(`${space}/`) ? full.slice(space.length) : full, nonce: at.searchParams.get('_wpnonce') };
}

/* ── the fake server ── */
class Server {
    constructor(options = {}) {
        this.jobs = [];
        this.calls = [];
        this.counts = { customers: 12, products: 7, orders: 60, coupons: 2, subscriptions: 3, ...(options.counts || {}) };
        this.statuses = options.statuses || [
            { status: 'completed', count: 40, mapped_to: 'completed' },
            { status: 'pending', count: 15, mapped_to: 'pending' },
            { status: 'arrived', count: 5, mapped_to: '' },
        ];
        this.capabilities = options.capabilities || { can_direct_transfer: true, can_import: true, can_export: true };
        this.storage = options.storage || { diagnosis: { placement: 'outside' }, ttl_hours: 24, legacy: { files: 0, sql_files: 0, unmanaged: 0 } };
        this.onRun = options.onRun || (() => null);       // (job, times) → throw, or { receipt, patch }
        this.uploads = options.uploads || {};              // file name → manifest entities, or an error
        this.backup = options.backup || (() => ({ status: 200, body: COMPLETE_BACKUP }));
        this.otherSource = options.otherSource || false;   // the site holds data of another old site
        this.reports = options.reports || {};
        this.errorLog = options.errorLog || (() => ({ rows: [] }));
        this.restore = options.restore || (() => ({ restored: { tables: 5, rows: 99, warnings: [] } }));
        this.sent = (pattern) => this.calls.filter((call) => pattern.test(call.path));
    }
    job(fields) {
        const job = { id: this.jobs.length + 1, status: 'pending', processed_count: 0, success_count: 0, error_count: 0, total_count: 0, package_ref: '', cursor_json: '{}', updated_at: '2026-12-26 10:00:00', runs: 0, ...fields };
        this.jobs.push(job);
        return job;
    }
    find(id) { return this.jobs.find((job) => job.id === Number(id)); }
    async api(request) {
        const route = String(request.path).replace('/ys-cart-wc-import/v1', '');
        this.calls.push({ path: route, method: request.method || 'GET', data: request.data ? JSON.parse(JSON.stringify(request.data)) : null });
        let match;
        if (route === '/capabilities') { return { ...this.capabilities }; }
        if (route === '/storage/status' || route === '/storage/recheck') { return this.storage; }
        if (route === '/storage/legacy-purge') { this.storage = { ...this.storage, legacy: { files: 0, sql_files: 0, unmanaged: 0 } }; return this.storage; }
        if (route === '/backups/errors') { return this.errorLog(); }
        if (route === '/jobs') { return this.jobs.slice().reverse().map((job) => ({ ...job })); }
        if (route === '/export-jobs' || route === '/import-jobs') {
            const type = route === '/export-jobs' ? 'export' : 'import';
            // the site remembers the answer: an import job made with it, not cancelled and not a check only, for the same source
            const agreed = this.jobs.some((job) => { const was = JSON.parse(job.options_json || '{}'); return job.type === 'import' && job.status !== 'cancelled' && was.dry_run !== true && was.allow_other_source === true && was.source_fingerprint === request.data.options.source_fingerprint; });
            if (type === 'import' && this.otherSource && !agreed && request.data.options.allow_other_source !== true) {
                // what wp.apiFetch rejects with: the decoded error body, not an Error
                throw { code: 'ys_cwci_source_fingerprint_conflict', message: 'source_fingerprint_conflict：這個站已經有別的來源站的匯入紀錄；要另外匯入，建立匯入工作時帶 allow_other_source。', data: { status: 409 } };
            }
            return { ...this.job({ type, entity: request.data.entity, options_json: JSON.stringify(request.data.options), total_count: type === 'import' ? this.counts[request.data.entity] : 0 }) };
        }
        if (route === '/packages/order-statuses') { return { statuses: this.statuses, ys_statuses: ['pending', 'completed', 'cancelled'] }; }
        if ((match = /^\/jobs\/(\d+)\/run-next$/.exec(route))) { return this.run(this.find(match[1])); }
        if ((match = /^\/jobs\/(\d+)\/cancel$/.exec(route))) { this.find(match[1]).status = 'cancelled'; return {}; }
        if ((match = /^\/jobs\/(\d+)\/errors-csv$/.exec(route))) { return { filename: `report-${match[1]}.csv`, csv: 'a,b\r\n', rows: 1 }; }
        if ((match = /^\/jobs\/(\d+)\/errors\?page=(\d+)$/.exec(route))) { return this.reports[match[1]] || { rows: [], total: 0, page: 1, pages: 1 }; }
        if ((match = /^\/jobs\/(\d+)$/.exec(route))) { return { ...this.find(match[1]) }; }
        throw Object.assign(new Error(`no such route ${route}`), { code: 'rest_no_route' });
    }
    /* Two batches per job: half, then the rest. */
    run(job) {
        job.runs++;
        job.updated_at = `2026-12-26 10:00:${String(job.runs).padStart(2, '0')}`;
        const special = this.onRun(job, job.runs);
        if (special) { Object.assign(job, special.patch || {}); return special.receipt || { done: false, status: job.status }; }
        const total = this.counts[job.entity];
        if (job.runs === 1 && total > 1) { job.status = 'running'; job.processed_count = Math.floor(total / 2); return { done: false, status: 'running' }; }
        Object.assign(job, { status: 'completed', processed_count: total, success_count: total });
        if (job.type === 'export') { job.package_ref = `ref-${job.entity}-${job.id}`; job.package_available = true; }
        return { done: true, status: 'completed' };
    }
    async fetch(url, options = {}) {
        const { route, nonce } = restAddress(url);
        this.calls.push({ path: route, nonce, method: options.method || 'GET', data: options.body || null });
        const answer = (status, body) => ({
            status, ok: status === 200, headers: { get: (name) => (/disposition/i.test(name) ? 'attachment; filename="backup-1.sql"' : null) },
            text: async () => (typeof body === 'string' ? body : JSON.stringify(body)), json: async () => (typeof body === 'string' ? JSON.parse(body) : body), blob: async () => new Blob([body]),
        });
        if (route === '/backups/download') { const reply = this.backup(); return answer(reply.status, reply.body); }
        if (route === '/packages/upload') {
            const file = options.body.get('package');
            const entry = this.uploads[file.name];
            if (entry instanceof Error) { throw entry; }
            if (!entry || entry.code) { return answer(400, entry || { code: 'ys_cwci_invalid_manifest', message: 'x' }); }
            return answer(200, { package_ref: `up-${file.name}`, manifest: { entities: entry, created_at: '2026-12-26T02:00:00+00:00', source: { site_url: 'https://old.test', site_url_hash: 'hash-old' } } });
        }
        if (route === '/backups/restore') { return answer(200, this.restore()); }
        throw new Error(`no such address ${route}`);
    }
}
const COMPLETE_BACKUP = `-- YS CART WC import SQL backup\nSELECT 1;\n-- YS CART WC import SQL backup complete\n-- ys-cwci-sig: v2 ${'a'.repeat(64)}\n`;

/* ── the page ── */
async function openPage({ server = new Server(), storage = new Map(), giftState = 'mark', template, script, restUrl = 'https://site.invalid/wp-json/ys-cart-wc-import/v1' } = {}) {
    const document = { activeElement: null };
    const body = new Element(document, 'body');
    body.doc = document;
    parseInto(body, templateHtml(template, giftState));
    const saved = [];
    Object.assign(document, {
        body, hidden: false,
        getElementById: (id) => body.querySelectorAll(`#${id}`)[0] || null,
        createElement: (tag) => { const el = new Element(document, tag); el.click = () => saved.push(el.download); return el; },
        addEventListener() {},
    });
    let waiting = 0;
    const track = (work) => { waiting++; return work.finally(() => { waiting--; }); };
    const window = {
        wp: { apiFetch: Object.assign((request) => track(server.api(request)), { use() {}, createNonceMiddleware: () => null }) },
        ysCwciAdmin: {
            nonce: 'n', apiPath: '/ys-cart-wc-import/v1', restUrl, siteFingerprint: 'hash-here',
            capabilities: server.capabilities, sourceStatuses: { 'completed': '已完成', 'pending': '待付款', 'arrived': '已到店' },
            shopStatuses: { completed: '已完成', pending: '待付款', cancelled: '已取消' },
        },
        localStorage: { getItem: (key) => (storage.has(key) ? storage.get(key) : null), setItem: (key, value) => storage.set(key, String(value)), removeItem: (key) => storage.delete(key) },
        URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
        setTimeout: () => 0, setInterval: () => 0,
    };
    let timers = 0;
    const context = {
        window, document, FormData: FakeFormData, Blob, console,
        fetch: (url, options) => track(server.fetch(url, options)),
        setTimeout: (work, ms) => { if (ms >= 60000) { return 0; } timers++; setImmediate(() => { timers--; work(); }); return 0; },
    };
    vm.createContext(context);
    vm.runInContext(script || read('assets/js/admin.js'), context);

    const root = document.getElementById('ys-cwci-app');
    const settle = async () => {
        for (let quiet = 0, turns = 0; quiet < 6; turns++) {
            if (turns > 20000) { throw new Error('the page never settles'); }
            await new Promise((resolve) => setImmediate(resolve));
            quiet = waiting || timers ? 0 : quiet + 1;
        }
    };
    const all = (selector) => root.querySelectorAll(selector).filter((el) => el.shown);
    const page = {
        root, document, server, storage, saved, settle, all,
        see: (selector) => all(selector)[0] || null,
        text: (selector) => all(selector).map((el) => el.seenText.replace(/\s+/g, ' ').trim()).filter(Boolean).join(' | '),
        async press(target) {
            const el = typeof target === 'string' ? all(target)[0] : target;
            if (!el || !el.shown) { throw new Error(`nothing to press: ${target}`); }
            if (el.disabled) { throw new Error(`disabled: ${target}`); }
            el.focus();
            const type = el.getAttribute('type');
            if (type === 'checkbox') { el.checked = !el.checked; }
            if (type === 'radio') {
                const group = el.closest('form') || root;
                group.querySelectorAll(`input[name="${el.name}"]`).forEach((one) => { one.checked = one === el; });
            }
            const event = el.dispatch('click');
            if (['checkbox', 'radio'].includes(type)) { el.dispatch('change'); }
            if (el.tag === 'summary') { el.parent.open = !el.parent.open; }
            if (el.tag === 'button' && type === 'submit' && !event.defaultPrevented && el.closest('form')) { el.closest('form').dispatch('submit'); }
            await settle();
            return event;
        },
        async type(selector, text) {
            const el = all(selector)[0];
            if (!el) { throw new Error(`nothing to type into: ${selector}`); }
            el.value = text;
            el.dispatch('input');
            el.dispatch('change');
            await settle();
        },
        async choose(selector, names) {
            const el = all(selector)[0];
            if (!el) { throw new Error(`no file field: ${selector}`); }
            el.files = names.map((name) => ({ name }));
            el.dispatch('change');
            await settle();
        },
        async key(name, extra = {}) { const event = document.activeElement.dispatch('keydown', { key: name, ...extra }); await settle(); return event; },
        act: (name) => `[data-ys-cwci-act="${name}"]`,
        main: (name) => `[data-ys-cwci-main="${name}"]`,
        step: () => root.querySelector('.ys-cwci-step.is-current').getAttribute('data-ys-cwci-step'),
        purpose: (name) => page.press(`input[value="${name}"]`),
        entity: (name) => page.press(`input[name="entities"][value="${name}"]`),
        primaries: () => all('.ysca-btn--primary'),
    };
    await settle();
    return page;
}

module.exports = { ROOT, read, templateHtml, Server, openPage, restAddress, COMPLETE_BACKUP };

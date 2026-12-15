import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { parse, compileScript } from '@vue/compiler-sfc';
import { transformSync } from 'esbuild';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://lager.test/' });
for (const key of ['window', 'document', 'history', 'Document', 'HTMLElement', 'SVGElement', 'Element', 'Node', 'CustomEvent']) globalThis[key] = dom.window[key];
Object.defineProperty(globalThis, 'navigator', { configurable: true, value: dom.window.navigator });
const require = createRequire(import.meta.url);
const Vue = require('vue');
const VueRouter = require('vue-router');
const stub = { render: () => null };

function sourceModule(filename, dependencies) {
    if (filename.pathname.endsWith('.json')) return JSON.parse(readFileSync(filename, 'utf8'));
    const source = readFileSync(filename, 'utf8');
    const script = filename.pathname.endsWith('.vue')
        ? compileScript(parse(source, { filename: filename.pathname }).descriptor, { id: filename.pathname, inlineTemplate: true }).content : source;
    const module = { exports: {} };
    const load = (name) => {
        if (Object.hasOwn(dependencies, name)) return dependencies[name];
        if (!name.startsWith('@/') && !name.startsWith('.')) return require(name);
        const target = name.startsWith('@/') ? new URL(`../../resources/js/${name.slice(2)}`, import.meta.url) : new URL(name, filename);
        if (!/\.(vue|js|json)$/.test(target.pathname)) target.pathname += '.js';
        const result = sourceModule(target, dependencies);
        return target.pathname.endsWith('.vue') ? result.default : result;
    };
    new Function('require', 'module', 'exports', transformSync(script, { format: 'cjs' }).code)(load, module, module.exports);
    return module.exports;
}

const actor = (id = 1) => ({ id, location_id: 0, permissions: Object.fromEntries(
    ['products', 'branches', 'users', 'roles'].flatMap((page) => ['view', 'export'].map((action) => [`${page}.${action}`, true])),
) });
const activeProduct = { id: 1, name: 'Ակտիվ ապրանք', active: true };
const inactiveProduct = { id: 2, name: 'Ապաակտիվ ապրանք', active: false };
function list(params = {}) {
    const activity = params.activity || 'active';
    const data = activity === 'all' ? [activeProduct, inactiveProduct] : [activity === 'inactive' ? inactiveProduct : activeProduct];
    return { data: { data, columns: { name: 'Անուն', active: 'Կարգավիճակ' }, pagination: {
        total: 100, per_page: params.per_page || 15, current_page: params.page || 1, last_page: 4,
    } } };
}
function recordingApi() {
    const calls = [];
    return { calls, api: { async get(endpoint, options = {}) {
        calls.push({ endpoint, params: { ...options.params }, responseType: options.responseType });
        return endpoint.endsWith('/export') ? { data: new Blob(['export']) } : list(options.params);
    } } };
}
function deferred() { let resolve; const promise = new Promise((complete) => { resolve = complete; }); return { promise, resolve }; }
async function settle() { await new Promise((resolve) => setImmediate(resolve)); await Vue.nextTick(); }
function change(input, value) {
    input.value = value;
    input.dispatchEvent(new dom.window.Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
}
function activityField(view) { return view.root.querySelector('#product-activity-filter'); }
function listCalls(calls) { return calls.filter((call) => !call.endpoint.endsWith('/export')); }
function latestList(calls) { return listCalls(calls).at(-1); }

async function mountCatalog(api, initialPath = '/products', user = actor()) {
    const definition = sourceModule(new URL('../../resources/js/views/CatalogTable.vue', import.meta.url), {
        '@/services/api': api, '@/router': { currentUser: () => user }, '@/components/AppIcon.vue': stub,
        '@/components/BarcodeScanner.vue': stub, '@/components/DestructiveConfirmDialog.vue': stub,
    }).default;
    const router = VueRouter.createRouter({ history: VueRouter.createMemoryHistory(), routes:
        ['products', 'branches', 'users', 'roles', 'categories'].map((name) => ({ path: `/${name}`, component: stub })),
    });
    await router.push(initialPath);
    const root = document.createElement('div'); document.body.append(root);
    const app = Vue.createApp(definition);
    app.use(router).component('AppIcon', stub).directive('searchable-select', {});
    app.mount(root);
    return { root, router, unmount() { app.unmount(); root.remove(); } };
}

async function setSearchAndBarcode(view) {
    change(view.root.querySelector('.table-toolbar input'), 'Սրվակ');
    await new Promise((resolve) => setTimeout(resolve, 275)); await settle();
    change(view.root.querySelector('.barcode-search-toolbar input'), '482000123');
    view.root.querySelector('.barcode-search-toolbar').dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
    await settle();
}

test('products default to active and the labeled activity control loads inactive and all products', async () => {
    const { api, calls } = recordingApi();
    const user = actor();
    user.permissions['products.edit'] = true;
    user.permissions['products.delete'] = true;
    const view = await mountCatalog(api, '/products', user);
    try {
        await settle();
        const field = activityField(view);
        assert.ok(field, 'Products expose an activity filter');
        assert.match(field.labels[0].textContent, /Կարգավիճակ/);
        assert.equal(field.value, 'active');
        assert.deepEqual([...field.options].map((option) => option.value), ['active', 'inactive', 'all']);
        assert.equal(latestList(calls).params.activity, 'active');
        assert.match(view.root.querySelector('tbody').textContent, /Ակտիվ ապրանք/);
        assert.doesNotMatch(view.root.querySelector('tbody').textContent, /Ապաակտիվ ապրանք/);
        assert.deepEqual([...view.root.querySelectorAll('tbody button')].map((button) => button.title), [
            'Ապրանքի հետագիծ', 'Տպել պիտակ', 'Խմբագրել', 'Ապաակտիվացնել',
        ], 'Active products retain their permitted trace, label, edit and deactivate actions');

        change(field, 'inactive'); await settle();
        assert.equal(latestList(calls).params.activity, 'inactive');
        assert.match(view.root.querySelector('tbody').textContent, /Ապաակտիվ ապրանք/);
        assert.deepEqual([...view.root.querySelectorAll('tbody button')].map((button) => button.title), ['Խմբագրել', 'Ջնջել ընդմիշտ'],
            'Inactive products remain editable for reactivation and offer their explicit permanent deletion action');

        change(field, 'all'); await settle();
        assert.equal(latestList(calls).params.activity, 'all');
        assert.equal(view.root.querySelectorAll('tbody tr').length, 2);
    } finally { view.unmount(); }
});

test('changing product activity resets the page while search, barcode, page size and realtime retain the chosen scope', async () => {
    const { api, calls } = recordingApi();
    const view = await mountCatalog(api);
    try {
        await settle(); await setSearchAndBarcode(view);
        view.root.querySelector('.page-size-trigger').click(); await settle();
        [...view.root.querySelectorAll('.page-size-menu button')].find((button) => button.textContent.trim() === '25 տող').click();
        await settle();
        [...view.root.querySelectorAll('.pagination-pages button')].find((button) => button.textContent.trim() === '3').click();
        await settle();
        assert.equal(latestList(calls).params.page, 3);

        change(activityField(view), 'inactive'); await settle();
        const scope = { activity: 'inactive', search: 'Սրվակ', barcode: '482000123', per_page: 25 };
        assert.deepEqual(latestList(calls).params, { ...scope, page: 1 });
        assert.equal(view.root.querySelector('.table-toolbar input').value, scope.search);
        assert.equal(view.root.querySelector('.barcode-search-toolbar input').value, scope.barcode);

        view.root.querySelector('[aria-label="Հաջորդ էջ"]').click(); await settle();
        assert.deepEqual(latestList(calls).params, { ...scope, page: 2 });
        const beforeRefresh = listCalls(calls).length;
        for (let index = 0; index < 3; index++) window.dispatchEvent(new dom.window.Event('lager:data-changed'));
        await settle();
        assert.equal(listCalls(calls).length, beforeRefresh + 1, 'A realtime burst performs one current-scope refresh');
        assert.deepEqual(latestList(calls).params, { ...scope, page: 2 });
        assert.equal(activityField(view).value, 'inactive');
    } finally { view.unmount(); }
});

test('actual product CSV and Excel downloads include the selected activity, search and barcode', async () => {
    const { api, calls } = recordingApi();
    const oldCreate = URL.createObjectURL; const oldRevoke = URL.revokeObjectURL;
    const oldClick = dom.window.HTMLAnchorElement.prototype.click;
    const downloads = [];
    URL.createObjectURL = () => 'blob:product-export'; URL.revokeObjectURL = () => {};
    dom.window.HTMLAnchorElement.prototype.click = function () { downloads.push(this.download); };
    const view = await mountCatalog(api);
    try {
        await settle(); await setSearchAndBarcode(view);
        for (const activity of ['inactive', 'all']) {
            change(activityField(view), activity); await settle();
            for (const [index, format] of ['csv', 'xlsx'].entries()) {
                view.root.querySelectorAll('.export-actions button')[index].click(); await settle();
                const request = calls.at(-1);
                assert.equal(request.endpoint, 'pages/products/export');
                assert.equal(request.responseType, 'blob');
                assert.deepEqual(request.params, { activity, search: 'Սրվակ', barcode: '482000123', threshold: undefined, format });
                assert.equal(downloads.at(-1), `diagen-products.${format}`);
            }
        }
        assert.equal(downloads.length, 4);
    } finally {
        view.unmount(); URL.createObjectURL = oldCreate; URL.revokeObjectURL = oldRevoke;
        dom.window.HTMLAnchorElement.prototype.click = oldClick;
    }
});

test('product activity resets for a new user or route and does not appear in other catalog modules', async () => {
    const { api, calls } = recordingApi();
    const view = await mountCatalog(api);
    try {
        await settle(); change(activityField(view), 'all'); await settle();
        window.dispatchEvent(new dom.window.CustomEvent('lager:user', { detail: structuredClone(actor()) }));
        await settle();
        assert.equal(activityField(view).value, 'all', 'An equivalent user refresh retains the filter');

        window.dispatchEvent(new dom.window.CustomEvent('lager:user', { detail: actor(2) })); await settle();
        assert.equal(activityField(view).value, 'active');
        assert.equal(latestList(calls).params.activity, 'active');
        assert.equal(latestList(calls).params.page, 1);
        change(activityField(view), 'inactive'); await settle();

        for (const module of ['branches', 'users', 'roles']) {
            await view.router.push(`/${module}`); await settle();
            assert.equal(activityField(view), null, `${module} has no product activity control`);
            assert.equal(latestList(calls).endpoint, `pages/${module}`);
            assert.equal(latestList(calls).params.activity, undefined, `${module} requests have no product activity scope`);
        }
        await view.router.push('/products'); await settle();
        assert.equal(activityField(view).value, 'active');
        assert.equal(latestList(calls).params.activity, 'active');
    } finally { view.unmount(); }
});

test('a slower previous product activity response cannot replace the latest selected results', async () => {
    const inactive = deferred(); const all = deferred();
    const view = await mountCatalog({ get(endpoint, { params }) {
        if (params.activity === 'inactive') return inactive.promise;
        if (params.activity === 'all') return all.promise;
        return Promise.resolve(list(params));
    } });
    try {
        await settle(); change(activityField(view), 'inactive'); await settle();
        change(activityField(view), 'all'); await settle();
        all.resolve(list({ activity: 'all' })); await settle();
        inactive.resolve(list({ activity: 'inactive' })); await settle();
        assert.equal(activityField(view).value, 'all');
        assert.equal(view.root.querySelectorAll('tbody tr').length, 2);
        assert.match(view.root.querySelector('tbody').textContent, /Ակտիվ ապրանք/);
    } finally { view.unmount(); }
});

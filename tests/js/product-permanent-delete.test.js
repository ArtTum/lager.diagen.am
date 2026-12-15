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

const actor = (id = 1, overrides = {}) => ({ id, location_id: 0, permissions: {
    ...Object.fromEntries(['products', 'branches', 'users', 'roles'].flatMap((page) => ['view', 'edit', 'delete'].map((action) => [`${page}.${action}`, true]))),
    ...overrides,
} });
const activeProduct = { id: 1, name: 'Ակտիվ ապրանք', active: true };
const inactiveProduct = { id: 42, name: 'Ապաակտիվ ապրանք', active: false };
function list(params = {}, extra = {}) {
    const data = params.activity === 'inactive' ? [inactiveProduct]
        : params.activity === 'all' ? [activeProduct, inactiveProduct] : [activeProduct];
    return { data: { data, columns: { name: 'Անուն', active: 'Կարգավիճակ' }, pagination: {
        total: 75, per_page: params.per_page || 15, current_page: params.page || 1, last_page: 3,
    }, ...extra } };
}
function deferred() { let resolve; let reject; const promise = new Promise((complete, fail) => { resolve = complete; reject = fail; }); return { promise, resolve, reject }; }
async function settle() { await new Promise((resolve) => setImmediate(resolve)); await Vue.nextTick(); }
function change(input, value) {
    input.value = value;
    input.dispatchEvent(new dom.window.Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
}
const deleteButton = (view) => view.root.querySelector('tbody [title="Ջնջել ընդմիշտ"]');
const dialog = () => document.querySelector('.destructive-confirm-card');
const confirmButton = () => document.querySelector('.destructive-confirm-submit');

async function mountCatalog(api, user = actor()) {
    const definition = sourceModule(new URL('../../resources/js/views/CatalogTable.vue', import.meta.url), {
        '@/services/api': api, '@/router': { currentUser: () => user }, '@/components/AppIcon.vue': stub,
        '@/components/BarcodeScanner.vue': stub, '@/components/ExportActions.vue': stub,
    }).default;
    const router = VueRouter.createRouter({ history: VueRouter.createMemoryHistory(), routes:
        ['products', 'branches', 'users', 'roles', 'categories'].map((name) => ({ path: `/${name}`, component: stub })),
    });
    await router.push('/products');
    const root = document.createElement('div'); document.body.append(root);
    const app = Vue.createApp(definition);
    app.use(router).component('AppIcon', stub).directive('searchable-select', {});
    app.mount(root);
    return { root, router, unmount() { app.unmount(); root.remove(); } };
}
async function chooseInactive(view) { change(view.root.querySelector('#product-activity-filter'), 'inactive'); await settle(); }
async function openDelete(view) { deleteButton(view).click(); await settle(); }
async function searchBarcodeAndPageSize(view, size = 25) {
    change(view.root.querySelector('.table-toolbar input'), 'Սրվակ');
    await new Promise((resolve) => setTimeout(resolve, 275)); await settle();
    change(view.root.querySelector('.barcode-search-toolbar input'), '482000123');
    view.root.querySelector('.barcode-search-toolbar').dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    view.root.querySelector('.page-size-trigger').click(); await settle();
    [...view.root.querySelectorAll('.page-size-menu button')].find((button) => button.textContent.trim() === `${size} տող`).click();
    await settle();
}
async function goToPage(view, page) {
    [...view.root.querySelectorAll('.pagination-pages button')].find((button) => button.textContent.trim() === String(page)).click();
    await settle();
}

test('permanent deletion is offered only for inactive products with delete permission', async () => {
    const view = await mountCatalog({ async get(endpoint, { params }) { return list(params); } });
    try {
        await settle();
        assert.equal(deleteButton(view), null, 'Active products retain deactivation instead of permanent deletion');
        assert.ok(view.root.querySelector('tbody [title="Ապաակտիվացնել"]'));
        await chooseInactive(view);
        assert.ok(deleteButton(view));
        assert.equal(deleteButton(view).getAttribute('aria-label'), 'Ջնջել ընդմիշտ');
        assert.equal(view.root.querySelector('tbody [title="Ապաակտիվացնել"]'), null);
        assert.ok(view.root.querySelector('tbody [title="Խմբագրել"]'), 'Reactivation remains available through editing');

        window.dispatchEvent(new dom.window.CustomEvent('lager:user', { detail: actor(1, { 'products.delete': false }) }));
        await settle(); await chooseInactive(view);
        assert.equal(deleteButton(view), null, 'Viewing and editing do not grant permanent deletion');

        for (const page of ['branches', 'users', 'roles']) {
            await view.router.push(`/${page}`); await settle();
            assert.equal(deleteButton(view), null, `${page} never offers permanent product deletion`);
        }
    } finally { view.unmount(); }
});

test('the permanent deletion confirmation describes its consequences and cancel sends no request', async () => {
    const deletions = [];
    const view = await mountCatalog({
        async get(endpoint, { params }) { return list(params); },
        async delete(...args) { deletions.push(args); },
    });
    try {
        await settle(); await chooseInactive(view); await openDelete(view);
        assert.equal(dialog().getAttribute('role'), 'alertdialog');
        assert.equal(dialog().querySelector('h2').textContent, 'Վերջնական ջնջե՞լ ապրանքը');
        assert.equal(dialog().querySelector('.destructive-confirm-entity').textContent, inactiveProduct.name);
        const warning = dialog().querySelector('.destructive-confirm-description').textContent;
        assert.match(warning, /հնարավոր չէ հետարկել/);
        assert.match(warning, /մնացորդ|պաշար/i);
        assert.match(warning, /պատմությ|կապակցված|կապված/);
        assert.equal(confirmButton().textContent, 'Ջնջել ընդմիշտ');
        dialog().querySelector('.secondary-button').click(); await settle();
        assert.equal(dialog(), null);
        assert.deepEqual(deletions, []);
        assert.ok(deleteButton(view));
    } finally { view.unmount(); }
});

test('confirming permanent deletion sends the explicit confirmation and refreshes the current product scope', async () => {
    const calls = []; const deletions = []; let removed = false;
    const view = await mountCatalog({
        async get(endpoint, { params }) {
            calls.push({ endpoint, params: { ...params } });
            return list(params, removed && params.activity === 'inactive' ? { data: [{ id: 43, name: 'Հաջորդ ապրանք', active: false }] } : {});
        },
        async delete(...args) { deletions.push(args); removed = true; return { data: { deleted: true } }; },
    });
    try {
        await settle(); await chooseInactive(view); await searchBarcodeAndPageSize(view); await goToPage(view, 2);
        await openDelete(view); confirmButton().click(); await settle(); await settle();
        assert.deepEqual(deletions, [['catalog/products/42/permanent', { data: { confirm: true } }]]);
        assert.equal(dialog(), null);
        assert.match(view.root.querySelector('.notice-success').textContent, /ջնջ/);
        assert.deepEqual(calls.at(-1), { endpoint: 'pages/products', params: {
            activity: 'inactive', search: 'Սրվակ', barcode: '482000123', page: 2, per_page: 25,
        } });
        assert.equal(view.root.querySelector('#product-activity-filter').value, 'inactive');
        assert.match(view.root.querySelector('tbody').textContent, /Հաջորդ ապրանք/);
        assert.doesNotMatch(view.root.querySelector('tbody').textContent, /Ապաակտիվ ապրանք/);
    } finally { view.unmount(); }
});

test('removing the last product on a page returns to the new last page with its filters intact', async () => {
    const calls = []; let removed = false;
    const view = await mountCatalog({
        async get(endpoint, { params }) {
            calls.push({ ...params });
            return list(params, { data: removed && params.page > 2 ? [] : [inactiveProduct], pagination: {
                current_page: params.page, per_page: params.per_page, total: removed ? 10 : 11, last_page: removed ? 2 : 3,
            } });
        },
        async delete() { removed = true; return { data: { deleted: true } }; },
    });
    try {
        await settle(); await chooseInactive(view); await searchBarcodeAndPageSize(view, 5); await goToPage(view, 3);
        const beforeDelete = calls.length;
        await openDelete(view); confirmButton().click(); await settle(); await settle();
        assert.equal(dialog(), null);
        const scope = { activity: 'inactive', search: 'Սրվակ', barcode: '482000123', per_page: 5 };
        assert.deepEqual(calls.slice(beforeDelete), [{ ...scope, page: 3 }, { ...scope, page: 2 }]);
        assert.equal(view.root.querySelector('[aria-current="page"]').textContent, '2');
    } finally { view.unmount(); }
});

test('busy permanent deletion cannot submit twice and a blocked deletion stays open with its API error for retry', async () => {
    const pending = deferred(); const deletions = []; let reads = 0;
    const view = await mountCatalog({
        async get(endpoint, { params }) { reads += 1; return list(params); },
        delete(...args) { deletions.push(args); return deletions.length === 1 ? pending.promise : Promise.resolve({ data: { deleted: true } }); },
    });
    try {
        await settle(); await chooseInactive(view); await openDelete(view);
        const beforeDelete = reads;
        confirmButton().click(); await settle();
        assert.equal(confirmButton().disabled, true);
        confirmButton().dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true })); await settle();
        assert.equal(deletions.length, 1);
        pending.reject({ response: { status: 422, data: { errors: { product: ['Ապրանքն ունի կապված պատմություն և չի կարող ջնջվել։'] } } } });
        await settle();
        assert.ok(dialog());
        assert.equal(dialog().querySelector('[role="alert"]').textContent, 'Ապրանքն ունի կապված պատմություն և չի կարող ջնջվել։');
        assert.equal(confirmButton().disabled, false);
        assert.equal(reads, beforeDelete, 'A rejected deletion does not refresh or remove the visible product');
        confirmButton().click(); await settle();
        assert.equal(deletions.length, 2);
        assert.equal(dialog(), null);
        assert.equal(reads, beforeDelete + 1);
    } finally { view.unmount(); }
});

test('account, permission and route changes dismiss permanent deletion and reject retained confirmation controls', async () => {
    for (const changeContext of ['account', 'permission', 'route']) {
        const deletions = [];
        const view = await mountCatalog({
            async get(endpoint, { params }) { return list(params); },
            async delete(...args) { deletions.push(args); },
        });
        try {
            await settle(); await chooseInactive(view); await openDelete(view);
            const retainedConfirm = confirmButton();
            if (changeContext === 'route') await view.router.push('/branches');
            else window.dispatchEvent(new dom.window.CustomEvent('lager:user', { detail:
                changeContext === 'account' ? actor(2) : actor(1, { 'products.delete': false }),
            }));
            await settle();
            assert.equal(dialog(), null, `${changeContext} closes the confirmation`);
            retainedConfirm.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true })); await settle();
            assert.deepEqual(deletions, [], `${changeContext} cannot submit its retained confirmation`);
        } finally { view.unmount(); }
    }
});

for (const oldOutcome of ['success', 'failure']) {
    test(`a previous account's permanent deletion ${oldOutcome} cannot alter a new account's pending confirmation`, async () => {
        const oldDelete = deferred(); const newDelete = deferred(); const calls = [];
        let account = 1; let deleteCount = 0;
        const view = await mountCatalog({
            async get(endpoint, { params }) {
                calls.push({ account, ...params });
                return list(params, params.activity === 'inactive' ? { data: [{ ...inactiveProduct, id: account === 1 ? 42 : 43, name: `Account ${account} product` }] } : {});
            },
            delete() { return ++deleteCount === 1 ? oldDelete.promise : newDelete.promise; },
        });
        try {
            await settle(); await chooseInactive(view); await openDelete(view); confirmButton().click(); await settle();
            account = 2;
            window.dispatchEvent(new dom.window.CustomEvent('lager:user', { detail: actor(2) })); await settle();
            assert.equal(dialog(), null);
            await chooseInactive(view); await openDelete(view); confirmButton().click(); await settle();
            const beforeCompletion = calls.length;
            if (oldOutcome === 'success') oldDelete.resolve({ data: { deleted: true } });
            else oldDelete.reject({ response: { data: { message: 'Old account deletion failed' } } });
            await settle();
            assert.equal(dialog().querySelector('.destructive-confirm-entity').textContent, 'Account 2 product');
            assert.equal(confirmButton().disabled, true);
            assert.equal(dialog().querySelector('[role="alert"]'), null);
            assert.equal(view.root.querySelector('.notice-success'), null);
            assert.equal(calls.length, beforeCompletion, 'An old completion cannot refresh the new account list');
            newDelete.resolve({ data: { deleted: true } }); await settle();
            assert.equal(dialog(), null);
        } finally { view.unmount(); }
    });
}

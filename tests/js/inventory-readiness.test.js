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

async function mountInventory(api) {
    const definition = sourceModule(new URL('../../resources/js/views/inventory/Index.vue', import.meta.url), {
        '@/services/api': api,
        '@/router': { currentUser: () => ({ id: 7, location_id: 0, permissions: { 'inventory.view': true, 'inventory.create': true } }) },
        ...Object.fromEntries(['Pagination', 'ExportActions', 'ListFilterBar', 'StatusBadge', 'WorkflowStatusGuide'].map((name) => [`@/components/${name}.vue`, stub])),
    }).default;
    const router = VueRouter.createRouter({ history: VueRouter.createMemoryHistory(), routes: [
        { path: '/inventory', component: stub, meta: { title: 'Գույքագրում' } },
    ] });
    await router.push('/inventory');
    const root = document.createElement('div'); document.body.append(root);
    const app = Vue.createApp(definition);
    app.use(router).component('AppIcon', stub).component('DatePicker', stub).directive('searchable-select', {});
    app.mount(root);
    return { root, unmount() { app.unmount(); root.remove(); } };
}

function deferred() { let resolve; let reject; const promise = new Promise((complete, fail) => { resolve = complete; reject = fail; }); return { promise, resolve, reject }; }
async function settle() { await new Promise((resolve) => setImmediate(resolve)); await Vue.nextTick(); }
const inventoryList = (locations) => ({ data: { data: [], locations, pagination: { total: 0, current_page: 1, per_page: 15, last_page: 1 } } });

test('starting inventory waits for the initial location list without reporting a missing warehouse', async () => {
    const initial = deferred();
    const calls = [];
    const view = await mountInventory({
        get(endpoint) { calls.push(endpoint); return initial.promise; },
        post() { assert.fail('Opening the form must not create an inventory session'); },
    });
    try {
        await settle();
        const startButton = view.root.querySelector('.page-heading button');
        assert.equal(startButton.disabled, true, 'The action stays disabled while locations are unknown');
        startButton.click();
        startButton.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
        await settle();
        assert.equal(view.root.querySelector('.modal-backdrop'), null);
        assert.equal(view.root.querySelector('[role="alert"]'), null, 'An early click must not claim there are no active warehouses');

        initial.resolve(inventoryList([
            { id: 0, name: 'Կենտրոնական պահեստ' }, { id: 1, name: 'Պահեստ 1' },
            { id: 2, name: 'Պահեստ 2' }, { id: 3, name: 'Պահեստ 3' },
        ]));
        await settle();
        assert.equal(startButton.disabled, false);
        startButton.click(); await settle();
        const locations = view.root.querySelector('form.modal-card select');
        assert.ok(locations, 'The loaded start form opens normally');
        assert.equal(locations.options.length, 4);
        assert.equal(locations.value, '0', 'The central warehouse remains a valid first location');
        assert.equal(view.root.querySelector('[role="alert"]'), null);
        assert.deepEqual(calls, ['inventory']);
    } finally { view.unmount(); }
});

test('a failed initial inventory load keeps its actual error and the start action unavailable', async () => {
    const initial = deferred();
    const view = await mountInventory({ get() { return initial.promise; } });
    try {
        await settle();
        initial.reject({ response: { data: { message: 'Գույքագրումը ժամանակավորապես անհասանելի է։' } } });
        await settle();
        const startButton = view.root.querySelector('.page-heading button');
        assert.equal(startButton.disabled, true);
        startButton.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
        await settle();
        assert.equal(view.root.querySelector('[role="alert"]').textContent, 'Գույքագրումը ժամանակավորապես անհասանելի է։');
        assert.equal(view.root.querySelector('.modal-backdrop'), null);
    } finally { view.unmount(); }
});

test('only eligible drafts show delete and the confirmed draft is removed from the list', async () => {
    const writes = [];
    const empty = { id: 6, inventory_no: 'DRAFT-6', status: 'open', lines_count: 119, counted_lines_count: 0, can_discard: true };
    const counted = { ...empty, id: 7, inventory_no: 'COUNTED-7', status: 'counted', counted_lines_count: 119, can_discard: false };
    const view = await mountInventory({
        async get() {
            const response = inventoryList([]);
            response.data.data = writes.length ? [counted] : [empty, counted];
            response.data.pagination.total = response.data.data.length;
            return response;
        },
        async delete(endpoint, options) { writes.push([endpoint, options]); },
    });
    try {
        await settle();
        const buttons = [...view.root.querySelectorAll('tbody button')].filter((button) => button.textContent.trim() === 'Ջնջել');
        assert.equal(buttons.length, 1);
        assert.match(buttons[0].closest('tr').textContent, /DRAFT-6/);
        buttons[0].click(); await settle();
        let dialog = document.body.querySelector('[role="alertdialog"]');
        assert.match(dialog.textContent, /DRAFT-6/);
        dialog.querySelector('.secondary-button').click(); await settle();
        assert.equal(writes.length, 0);
        buttons[0].click(); await settle();
        dialog = document.body.querySelector('[role="alertdialog"]');
        dialog.querySelector('.destructive-confirm-submit').click(); await settle();
        assert.deepEqual(writes, [['inventory/6', { data: { confirm: true } }]]);
        assert.doesNotMatch(view.root.querySelector('tbody').textContent, /DRAFT-6/);
        assert.match(view.root.querySelector('tbody').textContent, /COUNTED-7/);
        assert.match(view.root.querySelector('.notice-success').textContent, /Գույքագրումը ջնջվեց/);
    } finally { view.unmount(); }
});

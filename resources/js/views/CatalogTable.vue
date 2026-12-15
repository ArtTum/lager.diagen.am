<script setup>
import { useLiveRefresh } from '@/composables/useLiveRefresh';
import Pagination from '@/components/Pagination.vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref, toRaw, watch } from 'vue';
import { useRoute } from 'vue-router';
import api from '@/services/api';
import { currentUser } from '@/router';
import { userContextChanged } from '@/router/access';
import { canCreateRecord } from '@/permissions';
import ExportActions from '@/components/ExportActions.vue';
import BarcodeScanner from '@/components/BarcodeScanner.vue';
import DestructiveConfirmDialog from '@/components/DestructiveConfirmDialog.vue';
import { formatDisplayDate, isDateValue } from '@/dateUtils';
import StatusBadge from '@/components/StatusBadge.vue';

const route = useRoute();
const result = ref(null);
const options = ref({});
const busy = ref(false);
const saving = ref(false);
const modal = ref(false);
const traceOpen = ref(false);
const destructiveConfirm = ref(null);
const destructiveBusy = ref(false);
const destructiveError = ref('');
const traceBusy = ref(false);
const traceData = ref(null);
const tracePages = reactive({ lots: 1, movements: 1, requests: 1 });
const error = ref('');
const notice = ref('');
const search = ref('');
const barcodeSearch = ref('');
const productActivity = ref('active');
const selected = ref(null);
const me = ref(currentUser());
const fieldsByPage = {
    branches: [
        ['name', 'Անվանում', 'text', true], ['code', 'Կոդ', 'text', true], ['address', 'Հասցե', 'text'],
        ['manager', 'Պատասխանատու', 'text'], ['phone', 'Հեռախոս', 'tel'], ['active', 'Ակտիվ մասնաճյուղ', 'checkbox'],
    ],
    products: [
        ['name', 'Ապրանքի անվանում', 'text', true], ['category_id', 'Ապրանքի տեսակ', 'categories'],
        ['subcategory', 'Ենթատեսակ', 'text'], ['manufacturer', 'Արտադրող', 'text'], ['unit', 'Չափման միավոր', 'text', true],
        ['package', 'Փաթեթավորում', 'text'], ['min_qty', 'Նվազագույն մնացորդ (MIN)', 'number', true],
        ['max_qty', 'Առավելագույն մնացորդ (MAX)', 'number'], ['storage_conditions', 'Պահման պայմաններ', 'text'], ['refrigerated', 'Սառնարանային պահպանում', 'checkbox'],
        ['lot_control', 'LOT վերահսկում', 'checkbox'], ['expiry_control', 'Ժամկետի վերահսկում', 'checkbox'], ['active', 'Ակտիվ ապրանք', 'checkbox'],
    ],
    users: [
        ['name', 'Անուն', 'text', true], ['email', 'Էլ. փոստ', 'email', true], ['role_id', 'Դեր', 'roles', true],
        ['branch_id', 'Մասնաճյուղ', 'branches'], ['password', 'Գաղտնաբառ', 'password', true], ['active', 'Ակտիվ օգտահաշիվ', 'checkbox'],
    ],
};
const fieldMaxLengths = {
    branches: { name: 160, code: 40 },
    products: { name: 190, unit: 50 },
    users: { name: 160 },
};
const emptyByPage = {
    branches: { name: '', code: '', address: '', manager: '', phone: '', active: true },
    products: { name: '', category_id: '', subcategory: '', manufacturer: '', unit: 'հատ', package: '', min_qty: 0, max_qty: '', storage_conditions: '', refrigerated: false, lot_control: true, expiry_control: true, active: true },
    users: { name: '', email: '', role_id: '', branch_id: '', password: '', active: true },
    roles: { title: '', permissions: [] },
};
const form = reactive({});
const page = computed(() => route.path.slice(1));
const title = computed(() => route.meta.title || 'Կառավարում');
const createLabel = computed(() => ({ products: 'Ավելացնել ապրանք', branches: 'Ավելացնել մասնաճյուղ', users: 'Ավելացնել օգտատեր', roles: 'Ավելացնել դեր' })[page.value] || 'Ավելացնել գրառում');
const editLabel = computed(() => ({ products: 'Խմբագրել ապրանքը', branches: 'Խմբագրել մասնաճյուղը', users: 'Խմբագրել օգտատիրոջը', roles: 'Խմբագրել դերը' })[page.value] || 'Խմբագրել գրառումը');
const modulePermission = (action) => Boolean(me.value?.permissions?.[`${page.value}.${action}`]);
const canCreate = computed(() => canCreateRecord(page.value, me.value?.permissions));
const fields = computed(() => (fieldsByPage[page.value] || [])
    .map(([key, label, type, required]) => [key, label, type, key === 'password' ? !selected.value : required]));
const rows = computed(() => result.value?.data || []);
const productFilters = computed(() => page.value === 'products' ? { activity: productActivity.value } : {});
const isPermanentDelete = computed(() => destructiveConfirm.value?.kind === 'permanent-product');
const permissionsByModule = computed(() => (options.value.permissions || []).reduce((groups, item) => {
    (groups[item.module] ||= []).push(item);
    return groups;
}, {}));
const permissionModuleLabels = {
    audit: 'Գործողությունների պատմություն', branches: 'Մասնաճյուղեր', dashboard: 'Գլխավոր վահանակ',
    expiry: 'Ժամկետների վերահսկում', inventory: 'Գույքագրում', movements: 'Պահեստի շարժ',
    notifications: 'Ծանուցումներ', products: 'Ապրանքներ', purchases: 'Գնումների պատվերներ', receipts: 'Մուտքեր',
    reports: 'Հաշվետվություններ', requests: 'Պահանջագրեր', returns: 'Վերադարձներ', roles: 'Դերեր և իրավունքներ',
    stock: 'Պաշարներ', suppliers: 'Մատակարարներ', transfers: 'Տեղափոխումներ', users: 'Օգտատերեր',
};
const permissionModuleIcons = {
    audit: 'history', branches: 'branches', dashboard: 'dashboard', expiry: 'clock', inventory: 'clipboard',
    movements: 'movements', notifications: 'bell', products: 'box', purchases: 'clipboard', receipts: 'arrowDown',
    requests: 'plusFile', returns: 'returns', roles: 'shield', stock: 'boxes', suppliers: 'users', transfers: 'transfers', users: 'users',
};
const permissionModuleTitle = (moduleName) => permissionModuleLabels[moduleName] || moduleName;
const permissionModuleIcon = (moduleName) => permissionModuleIcons[moduleName] || 'shield';
const selectedPermissionCount = (items) => items.filter((item) => form.permissions.includes(item.code)).length;
function togglePermissionGroup(items, enabled) {
    const moduleCodes = new Set(items.map((item) => item.code));
    const otherPermissions = form.permissions.filter((code) => !moduleCodes.has(code));
    form.permissions = enabled ? [...new Set([...otherPermissions, ...moduleCodes])] : otherPermissions;
}
let timer;
let noticeTimer;
let listRequestVersion = 0;
let formRequestVersion = 0;
let traceRequestVersion = 0;
let mutationSessionVersion = 0;

async function load(pageNo = 1, pageSize = result.value?.pagination.per_page || 15) {
    if (!modulePermission('view')) return;
    const version = ++listRequestVersion;
    busy.value = true; error.value = '';
    try {
        const response = await api.get(`pages/${page.value}`, { params: {
            page: pageNo,
            per_page: pageSize,
            search: search.value || undefined,
            barcode: page.value === 'products' ? (barcodeSearch.value.trim() || undefined) : undefined,
            ...productFilters.value,
        } });
        if (version === listRequestVersion) result.value = response.data;
    } catch (e) { if (version === listRequestVersion) error.value = e.response?.data?.message || 'Ցանկը չհաջողվեց բեռնել։'; }
    finally { if (version === listRequestVersion) busy.value = false; }
}

watch(search, () => { clearTimeout(timer); timer = setTimeout(() => load(1), 250); }, { flush: 'sync' });
function resetContext() {
    mutationSessionVersion += 1; listRequestVersion += 1;
    saving.value = false; destructiveBusy.value = false; busy.value = false;
    closeForm(); closeTrace();
    destructiveConfirm.value = null; destructiveError.value = '';
    result.value = null; search.value = ''; barcodeSearch.value = ''; productActivity.value = 'active'; error.value = ''; notice.value = '';
    clearTimeout(timer); clearTimeout(noticeTimer);
}
watch(page, () => { resetContext(); load(1); });
const updateUser = (event) => {
    const changed = userContextChanged(me.value, event.detail);
    me.value = event.detail;
    if (!changed) return;
    resetContext(); load(1);
};
onMounted(() => { load(); window.addEventListener('lager:user', updateUser); });
onBeforeUnmount(() => { resetContext(); window.removeEventListener('lager:user', updateUser); });

function closeForm() {
    formRequestVersion += 1; modal.value = false; selected.value = null; options.value = {};
    for (const key of Object.keys(form)) delete form[key];
}
function closeTrace() {
    traceRequestVersion += 1; traceOpen.value = false; traceBusy.value = false; traceData.value = null;
}

function applyScannedBarcode(value) {
    barcodeSearch.value = value;
    load(1);
}

function clearBarcodeSearch() {
    barcodeSearch.value = '';
    load(1);
}

function changeProductActivity() {
    clearTimeout(timer);
    load(1);
}

async function loadOptions(targetPage) {
    if (targetPage === 'branches') return {};
    const response = await api.get(`catalog/${targetPage}/options`);
    return response.data.data;
}

function askDeactivate(row) {
    if (saving.value || destructiveBusy.value || !modulePermission('view') || !modulePermission('delete') || !row.active) return;
    destructiveConfirm.value = { kind: 'record', id: row.id, entity: row.name || row.title || 'Գրառում' };
    destructiveError.value = '';
}

function askPermanentDelete(row) {
    if (page.value !== 'products' || saving.value || destructiveBusy.value || !modulePermission('view') || !modulePermission('delete') || row.active) return;
    destructiveConfirm.value = { kind: 'permanent-product', id: row.id, entity: row.name || 'Ապրանք' };
    destructiveError.value = '';
}

async function confirmDestructiveAction() {
    if (!destructiveConfirm.value || destructiveBusy.value || saving.value || !modulePermission('view') || !modulePermission('delete')) return;
    const pending = destructiveConfirm.value;
    const session = mutationSessionVersion;
    const targetPage = page.value;
    const permanently = pending.kind === 'permanent-product';
    destructiveBusy.value = true;
    destructiveError.value = '';
    try {
        if (permanently) await api.delete(`catalog/products/${pending.id}/permanent`, { data: { confirm: true } });
        else await api.delete(`catalog/${targetPage}/${pending.id}`);
        if (session !== mutationSessionVersion) return;
        clearTimeout(noticeTimer);
        notice.value = permanently ? 'Ապրանքը վերջնական ջնջվեց։' : 'Գրառումն ապաակտիվացվեց։';
        destructiveConfirm.value = null;
        await load(result.value?.pagination.current_page || 1);
        if (permanently && session === mutationSessionVersion && !busy.value && result.value?.pagination) {
            const pagination = result.value.pagination;
            const lastPage = Math.max(1, pagination.last_page);
            if (pagination.current_page > lastPage) await load(lastPage, pagination.per_page);
        }
    } catch (e) {
        if (session === mutationSessionVersion) destructiveError.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || (permanently ? 'Ապրանքը չհաջողվեց վերջնական ջնջել։' : 'Գրառումը չհաջողվեց ապաակտիվացնել։');
    } finally { if (session === mutationSessionVersion) destructiveBusy.value = false; }
}

async function openCreate() {
    if (saving.value || destructiveBusy.value || !modulePermission('view') || !canCreate.value) return;
    closeForm();
    const version = formRequestVersion;
    const targetPage = page.value;
    selected.value = null; error.value = ''; Object.assign(form, structuredClone(emptyByPage[page.value]));
    try { const loadedOptions = await loadOptions(targetPage); if (version === formRequestVersion) { options.value = loadedOptions; modal.value = true; } } catch (e) { if (version === formRequestVersion) error.value = e.response?.data?.message || 'Ձևի տվյալները չհաջողվեց բեռնել։'; }
}

async function openEdit(row) {
    if (saving.value || destructiveBusy.value || !modulePermission('view') || !modulePermission('edit')) return;
    closeForm();
    const version = formRequestVersion;
    const targetPage = page.value;
    error.value = '';
    try {
        const loadedOptions = await loadOptions(targetPage);
        if (version !== formRequestVersion) return;
        const response = await api.get(`catalog/${targetPage}/${row.id}`);
        if (version !== formRequestVersion) return;
        options.value = loadedOptions;
        selected.value = row.id;
        const data = response.data.data;
        if (page.value === 'roles') Object.assign(form, { title: data.title, permissions: data.permissions || [] });
        else {
            const defaults = emptyByPage[targetPage];
            for (const key of Object.keys(defaults)) {
                form[key] = key === 'password' || !Object.hasOwn(data, key) ? defaults[key] : data[key];
            }
        }
        modal.value = true;
    } catch (e) { if (version === formRequestVersion) error.value = e.response?.data?.message || 'Գրառումը չհաջողվեց բացել։'; }
}

async function save() {
    if (!modal.value || saving.value || destructiveBusy.value || !modulePermission('view') || (selected.value ? !modulePermission('edit') : !canCreate.value)) return;
    const session = mutationSessionVersion;
    const version = formRequestVersion;
    const targetPage = page.value;
    const recordId = selected.value;
    const payload = structuredClone(toRaw(form));
    saving.value = true; error.value = '';
    try {
        if (targetPage === 'roles') {
            if (recordId) await api.put(`roles/${recordId}/permissions`, { permissions: payload.permissions });
            else await api.post('roles', payload);
        } else if (recordId) await api.put(`catalog/${targetPage}/${recordId}`, payload);
        else await api.post(`catalog/${targetPage}`, payload);
        if (session !== mutationSessionVersion || version !== formRequestVersion) return;
        modal.value = false; notice.value = 'Տվյալները պահպանվեցին։';
        clearTimeout(noticeTimer); noticeTimer = setTimeout(() => { notice.value = ''; }, 3000);
        await load(result.value?.pagination.current_page || 1);
    } catch (e) { if (session === mutationSessionVersion && version === formRequestVersion) error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Գրառումը չպահպանվեց։'; }
    finally { if (session === mutationSessionVersion) saving.value = false; }
}

async function openTrace(row) {
    if (page.value !== 'products' || !modulePermission('view')) return;
    closeTrace();
    traceOpen.value = true;
    traceData.value = null;
    tracePages.lots = 1;
    tracePages.movements = 1;
    tracePages.requests = 1;
    error.value = '';
    await loadTrace(row.id);
}

async function loadTrace(productId) {
    if (!traceOpen.value || page.value !== 'products' || !modulePermission('view')) return;
    const version = ++traceRequestVersion;
    traceBusy.value = true;
    error.value = '';
    try {
        const response = await api.get(`products/${productId}/history`, { params: {
            lots_page: tracePages.lots,
            movements_page: tracePages.movements,
            requests_page: tracePages.requests,
        } });
        if (version === traceRequestVersion) traceData.value = response.data.data;
    } catch (e) {
        if (version === traceRequestVersion) error.value = e.response?.data?.message || 'Ապրանքի հետագիծը չհաջողվեց բեռնել։';
    } finally { if (version === traceRequestVersion) traceBusy.value = false; }
}

function changeTracePage(list, pageNumber) {
    if (!traceOpen.value || traceBusy.value || !traceData.value?.product?.id || !modulePermission('view')) return;
    tracePages[list] = pageNumber;
    loadTrace(traceData.value.product.id);
}

function openLabel(row) {
    if (page.value !== 'products' || !modulePermission('view')) return;
    window.open(`/products/${row.id}/label`, '_blank', 'noopener');
}

function selectOptions(type) {
    const items = type === 'categories' ? options.value.categories : type === 'suppliers' ? options.value.suppliers : type === 'branches' ? options.value.branches : options.value.roles;
    return items || [];
}
function cell(row, key) {
    const value = row[key];
    if (value === null || value === undefined || value === '') return '—';
    if (/(?:_at|_on|_date)$/.test(key) || key === 'date' || isDateValue(value)) return formatDisplayDate(value);
    if (/(?:_at|_on|_date)$/.test(key) || key === 'date') return formatDisplayDate(value);
    return String(value);
}
useLiveRefresh(() => load(result.value?.pagination.current_page || 1), { isBusy: () => busy.value || saving.value || destructiveBusy.value });
useLiveRefresh(() => traceOpen.value && traceData.value ? loadTrace(traceData.value.product.id) : undefined, { isBusy: traceBusy });
</script>

<template>
    <div class="page-heading"><div><p class="eyebrow">ՀԱՄԱԿԱՐԳԻ ԿԱՌԱՎԱՐՈՒՄ</p><h1>{{ title }}</h1><p class="muted">Պահպանեք տվյալները միասնական ցանկում՝ պահպանելով գործողությունների պատմությունը։</p></div><div class="page-heading-actions"><RouterLink v-if="page === 'products' && modulePermission('view')" class="secondary-button" to="/categories"><AppIcon name="boxes" />Ապրանքի տեսակներ</RouterLink><button v-if="canCreate" class="primary-button" :disabled="saving || destructiveBusy" @click="openCreate"><AppIcon name="add" />{{ createLabel }}</button></div></div>
    <div v-if="error && !modal" class="alert-error" role="alert">{{ error }}</div><div v-if="notice" class="notice-success" role="status">{{ notice }}</div>
    <section class="table-card">
        <form v-if="page === 'products'" class="barcode-search-toolbar" @submit.prevent="load(1)">
            <label class="search-input"><span class="search-icon"><AppIcon name="barcode" /></span><input v-model.trim="barcodeSearch" class="form-control" autocomplete="off" placeholder="Որոնել պիտակի կոդով"></label>
            <button class="secondary-button" type="submit" :disabled="busy"><AppIcon name="search" />Գտնել ապրանքը</button>
            <BarcodeScanner @detected="applyScannedBarcode" />
            <button v-if="barcodeSearch" class="text-button" type="button" @click="clearBarcodeSearch"><AppIcon name="xmark" />Մաքրել կոդը</button>
        </form>
        <div class="table-toolbar"><label class="search-input"><span class="search-icon"><AppIcon name="search" /></span><input v-model="search" class="form-control" placeholder="Որոնել ցանկում…"></label><label v-if="page === 'products'" class="product-activity-filter" for="product-activity-filter"><span>Կարգավիճակ</span><select id="product-activity-filter" v-model="productActivity" class="form-control" @change="changeProductActivity"><option value="active">Ակտիվ</option><option value="inactive">Անջատված</option><option value="all">Բոլորը</option></select></label><div class="list-count">Ընդամենը՝ <b>{{ result?.pagination.total ?? '…' }}</b></div><ExportActions :page="page" :search="search" :barcode="page === 'products' ? barcodeSearch : ''" :filters="productFilters" :disabled="busy" /></div>
        <div class="table-scroll"><table class="data-table"><thead><tr><th v-for="(label,key) in result?.columns || {}" :key="key">{{ label }}</th><th>Գործողություններ</th></tr></thead><tbody>
            <tr v-for="row in rows" :key="row.id"><td v-for="(label,key) in result?.columns || {}" :key="key"><StatusBadge v-if="key === 'active'" workflow="activity" :status="Number(row[key]) ? 'active' : 'inactive'" :show-description="false" /><strong v-else-if="key === 'name' || key === 'title' || key.endsWith('_no')">{{ cell(row,key) }}</strong><span v-else>{{ cell(row,key) }}</span></td><td><div class="table-actions"><button v-if="page === 'products' && modulePermission('view') && row.active" class="icon-button" title="Ապրանքի հետագիծ" @click="openTrace(row)"><AppIcon name="history" /></button><button v-if="page === 'products' && modulePermission('view') && row.active" class="icon-button" title="Տպել պիտակ" @click="openLabel(row)"><AppIcon name="print" /></button><button v-if="modulePermission('edit')" class="icon-button" title="Խմբագրել" :disabled="saving || destructiveBusy" @click="openEdit(row)"><AppIcon name="edit" /></button><button v-if="modulePermission('delete') && row.active" class="icon-button danger" title="Ապաակտիվացնել" :disabled="saving || destructiveBusy" @click="askDeactivate(row)"><AppIcon name="trash" /></button><button v-if="page === 'products' && modulePermission('view') && modulePermission('delete') && !row.active" class="icon-button danger" title="Ջնջել ընդմիշտ" aria-label="Ջնջել ընդմիշտ" :disabled="saving || destructiveBusy" @click="askPermanentDelete(row)"><AppIcon name="trash" /></button></div></td></tr>
            <tr v-if="!busy && result && !rows.length"><td :colspan="Object.keys(result.columns).length+1" class="table-empty">{{ search ? 'Որոնմանը համապատասխան գրառում չկա։' : 'Գրառումներ դեռ չկան։' }}</td></tr>
            <tr v-if="busy && !result"><td colspan="8" class="table-empty">Բեռնվում է…</td></tr>
        </tbody></table></div><Pagination v-if="result" :pagination="result.pagination" :busy="busy" @page-change="load" @per-page-change="load(1, $event)" />
    </section>

<div v-if="modal" class="modal-backdrop" @keydown.esc="closeForm"><form class="modal-card catalog-modal" :class="{ 'role-catalog-modal': page === 'roles' }" @submit.prevent="save"><div class="modal-header"><div><p class="eyebrow">{{ page === 'roles' ? 'ՀԱՍԱՆԵԼԻՈՒԹՅԱՆ ԿԱՌԱՎԱՐՈՒՄ' : 'ՏՎՅԱԼՆԵՐԻ ՔԱՐՏ' }}</p><h2>{{ selected ? editLabel : createLabel }}</h2><p class="muted">{{ page === 'roles' ? 'Կարգավորեք դերի հասանելիությունն ու թույլատրելի գործողությունները։' : 'Փոփոխությունները կգրանցվեն գործողությունների պատմությունում։' }}</p></div><button class="icon-button close-button" type="button" aria-label="Փակել" @click="closeForm"><AppIcon name="xmark" /></button></div>
        <div v-if="page === 'roles'" class="role-permission-list"><label class="form-field">Դերի անվանում *<input v-model.trim="form.title" class="form-control" maxlength="120" required :disabled="!!selected"></label><div class="permission-overview"><span class="permission-overview-icon"><AppIcon name="shield" /></span><div class="permission-overview-copy"><strong>Դերի հասանելիության կարգավորում</strong><small>Ընտրեք՝ որ բաժիններն ու գործողություններն են հասանելի այս դերին։</small></div><span class="permission-total"><b>{{ form.permissions.length }}</b> ընտրված</span></div><section v-for="(items,moduleName) in permissionsByModule" :key="moduleName" class="permission-group" :aria-labelledby="`permission-group-${moduleName}`"><header class="permission-group-head"><span class="permission-module-icon"><AppIcon :name="permissionModuleIcon(moduleName)" /></span><div class="permission-module-title"><h3 :id="`permission-group-${moduleName}`">{{ permissionModuleTitle(moduleName) }}</h3><small>{{ selectedPermissionCount(items) }} / {{ items.length }} իրավունք ընտրված</small></div><div class="permission-group-tools"><button type="button" :disabled="!!selected && !modulePermission('edit') || selectedPermissionCount(items) === items.length" @click="togglePermissionGroup(items, true)">Ընտրել բոլորը</button><button type="button" :disabled="!!selected && !modulePermission('edit') || selectedPermissionCount(items) === 0" @click="togglePermissionGroup(items, false)">Մաքրել</button></div></header><div class="permission-options"><label v-for="item in items" :key="item.code" class="permission-option" :class="{ 'is-selected': form.permissions.includes(item.code) }"><input v-model="form.permissions" type="checkbox" :value="item.code" :disabled="!!selected && !modulePermission('edit')"><span class="permission-option-check"><AppIcon name="success" /></span><span class="permission-option-title">{{ item.title }}</span></label></div></section></div>
        <div v-else class="form-grid"><label v-for="[key,label,type,required] in fields" :key="key" class="form-field" :class="{ 'span-2': ['address','storage_conditions'].includes(key) }"><span v-if="type === 'checkbox'">{{ label }}{{ required ? ' *' : '' }}</span><template v-else>{{ label }}{{ required ? ' *' : '' }}</template>
            <select v-searchable-select v-if="['categories','branches','roles'].includes(type)" v-model="form[key]" class="form-control" :required="!!required"><option value="">{{ key === 'category_id' || key === 'branch_id' ? 'Ընտրովի' : 'Ընտրել' }}</option><option v-for="item in selectOptions(type)" :key="item.id" :value="item.id">{{ type === 'roles' ? (item.title || item.name) : (item.name || item.title) }}</option></select>
            <input v-else-if="type === 'checkbox'" v-model="form[key]" type="checkbox">
            <input v-else v-model="form[key]" class="form-control" :type="type" :required="!!required" :minlength="key === 'password' ? 8 : undefined" :min="type === 'number' ? '0' : undefined" :step="type === 'number' ? '0.001' : undefined" :maxlength="fieldMaxLengths[page]?.[key]">
        </label></div>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p><div class="modal-actions"><button type="button" class="secondary-button" @click="closeForm">Չեղարկել</button><button class="primary-button" :disabled="saving">{{ saving ? 'Պահպանվում է…' : 'Պահպանել' }}</button></div>
</form></div>
    <DestructiveConfirmDialog v-if="destructiveConfirm"
        :title="isPermanentDelete ? 'Վերջնական ջնջե՞լ ապրանքը' : 'Ապաակտիվացնե՞լ գրառումը'"
        :entity="destructiveConfirm.entity"
        :description="isPermanentDelete ? 'Ապրանքը կջնջվի ընդմիշտ․ այս գործողությունը հնարավոր չէ հետարկել։ Մնացորդ կամ կապակցված պահեստային գրառումներ ունեցող ապրանքը չի ջնջվի։' : `«${destructiveConfirm.entity}» գրառումը կանջատվի և այլևս չի երևա ակտիվ ցանկերում։ Պատմությունը չի ջնջվի։`"
        :confirm-label="isPermanentDelete ? 'Ջնջել ընդմիշտ' : 'Ապաակտիվացնել'"
        :busy-label="isPermanentDelete ? 'Ջնջվում է…' : 'Ապաակտիվացվում է…'"
        :busy="destructiveBusy" :error="destructiveError" @cancel="destructiveConfirm = null" @confirm="confirmDestructiveAction" />
<div v-if="traceOpen" class="modal-backdrop" @keydown.esc="closeTrace"><section class="modal-card product-trace-modal"><header class="modal-header"><div><p class="eyebrow">ԱՊՐԱՆՔԻ ՀԵՏԱԳԻԾ</p><h2>{{ traceData?.product?.name || 'Բեռնում է…' }}</h2><p class="muted">LOT-եր, պահեստային շարժեր և մասնաճյուղերի պահանջներ։</p></div><button type="button" class="icon-button close-button" aria-label="Փակել" @click="closeTrace"><AppIcon name="xmark" /></button></header><p v-if="traceBusy" class="table-empty">Հետագիծը բեռնվում է…</p><p v-else-if="error" class="form-error" role="alert">{{ error }}</p><template v-else-if="traceData"><section class="trace-section"><h3>Ընթացիկ LOT մնացորդ <small>ընդհանուր՝ {{ traceData.lots.total }}</small></h3><div class="table-scroll"><table class="data-table"><thead><tr><th>Պահեստ</th><th>LOT</th><th>Ժամկետ</th><th>Մնացորդ</th><th v-if="traceData.show_costs">Գին</th><th v-if="me?.permissions?.['suppliers.view']">Մատակարար</th><th>Տեղ</th></tr></thead><tbody><tr v-for="lot in traceData.lots.data" :key="lot.id"><td>{{ lot.location_name }}</td><td>{{ lot.lot_no }}</td><td>{{ formatDisplayDate(lot.expires_on) }}</td><td>{{ lot.qty }} {{ traceData.product.unit }}</td><td v-if="traceData.show_costs">{{ Number(lot.unit_cost).toLocaleString('hy-AM') }} ֏</td><td v-if="me?.permissions?.['suppliers.view']">{{ lot.supplier_name || '—' }}</td><td>{{ lot.bin_location || '—' }}</td></tr><tr v-if="!traceData.lots.data.length"><td :colspan="5 + Number(traceData.show_costs) + Number(!!me?.permissions?.['suppliers.view'])" class="table-empty">Ընթացիկ LOT չկա։</td></tr></tbody></table></div><div v-if="traceData.lots.last_page > 1" class="pagination"><span>{{ traceData.lots.from }}–{{ traceData.lots.to }} LOT՝ {{ traceData.lots.total }}-ից</span><div class="pagination-controls"><button :disabled="traceData.lots.current_page <= 1 || traceBusy" @click="changeTracePage('lots', traceData.lots.current_page - 1)">Նախորդ</button><span>Էջ {{ traceData.lots.current_page }} / {{ traceData.lots.last_page }}</span><button :disabled="traceData.lots.current_page >= traceData.lots.last_page || traceBusy" @click="changeTracePage('lots', traceData.lots.current_page + 1)">Հաջորդ</button></div></div></section><section class="trace-section"><h3>Շարժերի պատմություն <small>ընդհանուր՝ {{ traceData.movements.total }}</small></h3><div class="table-scroll"><table class="data-table"><thead><tr><th>Ամսաթիվ</th><th>Փաստաթուղթ</th><th>Գործողություն</th><th>LOT</th><th>Ումից</th><th>Ուր</th><th>Քանակ</th><th>Կատարող</th><th>Պատճառ</th></tr></thead><tbody><tr v-for="move in traceData.movements.data" :key="move.id"><td>{{ formatDisplayDate(move.happened_at) }}</td><td>{{ move.reference || move.movement_no }}</td><td>{{ move.type }}</td><td>{{ move.lot_no || '—' }}</td><td>{{ move.from_name }}</td><td>{{ move.to_name }}</td><td>{{ move.qty }}</td><td>{{ move.actor_name || '—' }}</td><td>{{ move.reason || '—' }}</td></tr><tr v-if="!traceData.movements.data.length"><td colspan="9" class="table-empty">Շարժերի պատմություն չկա։</td></tr></tbody></table></div><div v-if="traceData.movements.last_page > 1" class="pagination"><span>{{ traceData.movements.from }}–{{ traceData.movements.to }} շարժ՝ {{ traceData.movements.total }}-ից</span><div class="pagination-controls"><button :disabled="traceData.movements.current_page <= 1 || traceBusy" @click="changeTracePage('movements', traceData.movements.current_page - 1)">Նախորդ</button><span>Էջ {{ traceData.movements.current_page }} / {{ traceData.movements.last_page }}</span><button :disabled="traceData.movements.current_page >= traceData.movements.last_page || traceBusy" @click="changeTracePage('movements', traceData.movements.current_page + 1)">Հաջորդ</button></div></div></section><section class="trace-section"><h3>Մասնաճյուղերի պահանջներ <small>ընդհանուր՝ {{ traceData.requests.total }}</small></h3><div class="table-scroll"><table class="data-table"><thead><tr><th>Պահանջագիր</th><th>Ամսաթիվ</th><th>Մասնաճյուղ</th><th>Կարգավիճակ</th><th>Պահանջված</th><th>Հաստատված</th></tr></thead><tbody><tr v-for="request in traceData.requests.data" :key="`${request.request_no}-${request.created_at}`"><td>{{ request.request_no }}</td><td>{{ formatDisplayDate(request.created_at) }}</td><td>{{ request.branch_name }}</td><td><StatusBadge workflow="requests" :status="request.status" /></td><td>{{ request.requested_qty }}</td><td>{{ request.approved_qty }}</td></tr><tr v-if="!traceData.requests.data.length"><td colspan="6" class="table-empty">Պահանջագրերի պատմություն չկա։</td></tr></tbody></table></div><div v-if="traceData.requests.last_page > 1" class="pagination"><span>{{ traceData.requests.from }}–{{ traceData.requests.to }} պահանջ՝ {{ traceData.requests.total }}-ից</span><div class="pagination-controls"><button :disabled="traceData.requests.current_page <= 1 || traceBusy" @click="changeTracePage('requests', traceData.requests.current_page - 1)">Նախորդ</button><span>Էջ {{ traceData.requests.current_page }} / {{ traceData.requests.last_page }}</span><button :disabled="traceData.requests.current_page >= traceData.requests.last_page || traceBusy" @click="changeTracePage('requests', traceData.requests.current_page + 1)">Հաջորդ</button></div></div></section></template><footer class="modal-actions"><button class="secondary-button" type="button" @click="closeTrace">Փակել</button></footer></section></div></template>

<style scoped>
.product-activity-filter { display: flex; align-items: center; gap: 10px; color: var(--muted); font-size: 12px; font-weight: 600; }
.product-activity-filter .form-control { width: auto; min-width: 140px; font: inherit; }
</style>

<script setup>
import { useLiveRefresh } from '@/composables/useLiveRefresh';
import Pagination from '@/components/Pagination.vue';
import { statusOptions } from '@/workflowStatus';
import StatusBadge from '@/components/StatusBadge.vue';
import WorkflowStatusGuide from '@/components/WorkflowStatusGuide.vue';
import DestructiveConfirmDialog from '@/components/DestructiveConfirmDialog.vue';
import { matchesSearch, searchTerms } from '@/searchText';
import { computed,nextTick,onBeforeUnmount,onMounted,reactive,ref,watch } from 'vue';import {useRoute} from 'vue-router';import api from '@/services/api';import{currentUser}from'@/router';import ExportActions from '@/components/ExportActions.vue';import ListFilterBar from '@/components/ListFilterBar.vue';import { formatDisplayDate, isDateValue, todayIsoDate } from '@/dateUtils';
const route=useRoute(),user=ref(currentUser()),result=ref(null),options=ref({suppliers:[],products:[],orders:[]}),busy=ref(false),saving=ref(false),modal=ref(false),confirmOrder=ref(null),error=ref(''),notice=ref(''),search=ref('');let timer;
const page=computed(()=>route.path.slice(1)),isPurchases=computed(()=>page.value==='purchases'),rows=computed(()=>result.value?.data||[]),form=reactive({supplier_id:'',reference_no:'',ordered_on:todayIsoDate(),expected_on:'',note:'',items:[{product_id:'',qty:'',unit_cost:''}]}),receipt=reactive({purchase_order_id:'',received_on:todayIsoDate(),invoice_no:'',contract_no:'',note:'',items:[]}),filters=reactive({status:'',supplier_id:'',from:'',to:''}),can=p=>Boolean(user.value?.permissions?.[p]);
const filterSelects=computed(()=>[...(isPurchases.value?[{key:'status',label:'Կարգավիճակ',allLabel:'Բոլոր կարգավիճակները',options:statusOptions('purchases')}]:[]),{key:'supplier_id',label:'Մատակարար',allLabel:'Բոլոր մատակարարները',options:(result.value?.filter_options?.suppliers||[]).map(supplier=>({value:supplier.id,label:supplier.name}))}]);
const filterDateLabels=computed(()=>isPurchases.value?['Պատվերի օր՝ սկսած','Պատվերի օր՝ մինչև']:['Ստացման օր՝ սկսած','Ստացման օր՝ մինչև']);
let listRequestVersion=0;
let formRequestVersion=0;
let mutationSessionVersion=0;
let pdfRequestVersion=0;
const pdfOrderId=ref(null);
const openingForm=ref(false);
const orderToDelete = ref(null);
const editingOrder = ref(null);
const approveOnReceipt = ref(false);
const receiptInspection = ref(null);
const closeReceiptButton = ref(null);
const orderItemSearch = ref('');
const orderItemsPanel = ref(null);
const visibleOrderItems = computed(() => {
    const terms = searchTerms(orderItemSearch.value);
    if (!terms.length) return new Set(form.items);

    const matchingIds = new Set(options.value.products
        .filter((product) => matchesSearch(product.name, terms))
        .map((product) => Number(product.id)));
    return new Set(form.items.filter((line) => !line.product_id || matchingIds.has(Number(line.product_id))));
});
const canApproveAndReceive = computed(() => ['purchases.view', 'purchases.approve', 'receipts.view', 'receipts.create'].every(can));
const formTitle = computed(() => {
    if (editingOrder.value) return 'Խմբագրել գնման պատվերը';
    if (isPurchases.value) return 'Նոր գնման պատվեր';
    return approveOnReceipt.value ? 'Հաստատել պատվերը և գրանցել մուտքը' : 'Գրանցել ապրանքի մուտք';
});
const formInstructions = computed(() => {
    if (editingOrder.value) return editingOrder.value.order_no;
    if (isPurchases.value) return 'Պատվերը կհայտնվի հաստատման հերթում։';
    return 'Քանակները լրացված են ըստ պատվերի չստացված մնացորդի։ Անհրաժեշտության դեպքում փոխեք դրանք ըստ փաստացի ստացվածի։';
});
async function load(pageNo=1,pageSize=result.value?.pagination.per_page||15){const version=++listRequestVersion;busy.value=true;error.value='';try{const r=await api.get(`pages/${page.value}`,{params:{...filters,page:pageNo,per_page:pageSize,search:search.value||undefined}});if(version===listRequestVersion)result.value=r.data;}catch(e){if(version===listRequestVersion)error.value=e.response?.data?.message||'Ցանկը չհաջողվեց բեռնել։';}finally{if(version===listRequestVersion)busy.value=false;}}
function resetFilters(){Object.assign(filters,{status:'',supplier_id:'',from:'',to:''});load(1);}
const userScope=value=>JSON.stringify([value?.id,value?.location_id??value?.branch?.id,...['purchases.view','purchases.create','purchases.edit','purchases.approve','purchases.delete','receipts.view','receipts.create'].map(key=>Boolean(value?.permissions?.[key]))]);
const updateUser=(event)=>{const changed=userScope(user.value)!==userScope(event.detail);user.value=event.detail;if(changed){closeForms();mutationSessionVersion+=1;pdfRequestVersion+=1;pdfOrderId.value=null;listRequestVersion+=1;result.value=null;options.value={suppliers:[],products:[],orders:[]};receipt.purchase_order_id='';receipt.items=[];saving.value=false;busy.value=false;error.value='';notice.value='';if(can(`${page.value}.view`))load(1);}};
watch(search,()=>{clearTimeout(timer);timer=setTimeout(()=>load(1),250);});onMounted(()=>{load();window.addEventListener('lager:user',updateUser);});
onBeforeUnmount(()=>{listRequestVersion+=1;mutationSessionVersion+=1;pdfRequestVersion+=1;closeForms();clearTimeout(timer);window.removeEventListener('lager:user',updateUser);});
function closeForms() {
    formRequestVersion += 1;
    openingForm.value = false;
    modal.value = false;
    confirmOrder.value = null;
    orderToDelete.value = null;
    editingOrder.value = null;
    approveOnReceipt.value = false;
    receiptInspection.value = null;
    orderItemSearch.value = '';
}
async function openCreate(orderId=0, approveOrder=false){
    if(saving.value||!can(`${page.value}.view`)||!can(`${page.value}.create`))return;
    closeForms();const kind=page.value,version=formRequestVersion;
    error.value='';
    if (approveOrder && !canApproveAndReceive.value) {
        error.value = 'Միաժամանակ հաստատելու և մուտքագրելու համար պետք են երկու գործողությունների իրավունքները։';
        return;
    }
    openingForm.value=true;
    try{
        const config = approveOrder ? { params: { approval_order_id: orderId } } : undefined;
        const r=await api.get(`purchasing/${kind}/options`, config);
        if(version!==formRequestVersion||kind!==page.value||!can(`${kind}.view`)||!can(`${kind}.create`))return;
        options.value=r.data.data;
        if(kind==='purchases')Object.assign(form,{supplier_id:'',reference_no:'',ordered_on:todayIsoDate(),expected_on:'',note:'',items:[{product_id:'',qty:'',unit_cost:''}]});
        else{
            approveOnReceipt.value = approveOrder;
            Object.assign(receipt,{purchase_order_id:'',received_on:todayIsoDate(),invoice_no:'',contract_no:'',note:'',items:[]});
            if(orderId){
                const selectedOrder=options.value.orders.find(item=>Number(item.id)===orderId);
                if(!selectedOrder?.items?.length){
                    notice.value = approveOrder
                        ? 'Այս պատվերն այլևս հաստատման չի սպասում կամ մուտքագրման ենթակա քանակ չկա։'
                        : 'Այս պատվերը չունի մուտքագրման ենթակա մնացորդ կամ դեռ չի հաստատվել։';
                    return;
                }
                receipt.purchase_order_id=String(selectedOrder.id);
            }
        }
        modal.value=true;
    }catch(e){if(version===formRequestVersion)error.value=e.response?.data?.message||'Ձևի տվյալները չհաջողվեց բեռնել։';}
    finally{if(version===formRequestVersion)openingForm.value=false;}
}
const canRegisterReceipt=row=>row.status==='approved'&&Number(row.has_remaining_items)===1&&can('receipts.view')&&can('receipts.create');

async function openReceiptDetails(row) {
    if (isPurchases.value || saving.value || !can('receipts.view')) return;
    closeForms();
    const version = formRequestVersion;
    receiptInspection.value = { number: row.receipt_no, data: null, error: '' };
    nextTick(() => closeReceiptButton.value?.focus());
    try {
        const response = await api.get(`receipts/${row.id}`);
        if (version === formRequestVersion && !isPurchases.value && can('receipts.view')) {
            receiptInspection.value.data = response.data.data;
        }
    } catch (failure) {
        if (version === formRequestVersion && !isPurchases.value && can('receipts.view')) {
            receiptInspection.value.error = failure.response?.data?.message || 'Մուտքի մանրամասները չհաջողվեց բեռնել։';
        }
    }
}

function canEditOrder(row) {
    return isPurchases.value && can('purchases.view') && can('purchases.edit')
        && (row.status === 'pending' || (row.status === 'approved' && can('purchases.approve')));
}

async function openEdit(row) {
    if (saving.value || !canEditOrder(row)) return;
    closeForms();
    const version = formRequestVersion;
    openingForm.value = true;
    error.value = '';
    try {
        const response = await api.get(`purchases/${row.id}`);
        const { order, suppliers, products } = response.data.data;
        if (version !== formRequestVersion || !canEditOrder(order)) return;
        options.value = { suppliers, products, orders: [] };
        editingOrder.value = order;
        Object.assign(form, {
            supplier_id: order.supplier_id, reference_no: order.reference_no ?? '', ordered_on: order.ordered_on, expected_on: order.expected_on ?? '',
            note: order.note, items: order.items.map((item) => ({ ...item })),
        });
        if (!form.items.length) addItem();
        modal.value = true;
    } catch (failure) {
        if (version === formRequestVersion) error.value = failure.response?.data?.message || 'Պատվերի տվյալները չհաջողվեց բեռնել։';
    } finally {
        if (version === formRequestVersion) openingForm.value = false;
    }
}

function addItem() {
    orderItemSearch.value = '';
    form.items.push({ product_id: '', qty: '', unit_cost: '' });
    nextTick(() => orderItemsPanel.value?.querySelector('.purchase-line:last-child select')?.focus());
}
function removeItem(i){if(form.items.length>1 && !form.items[i].locked)form.items.splice(i,1);}

function revealInvalidOrderField(event) {
    const field = event.target;
    if (field.closest('.purchase-line')?.style.display !== 'none') return;

    event.preventDefault();
    if (!orderItemSearch.value) return;
    orderItemSearch.value = '';
    nextTick(() => {
        if (field.isConnected) field.reportValidity();
    });
}

watch(() => receipt.purchase_order_id, (orderId) => {
    const order = options.value.orders.find((candidate) => Number(candidate.id) === Number(orderId));
    receipt.items = (order?.items ?? []).map((item) => {
        const orderedQty = Number(item.ordered_qty);
        const receivedQty = Number(item.received_qty);
        const remaining = Number((orderedQty - receivedQty).toFixed(3));
        return {
            purchase_order_item_id: item.id,
            name: item.name,
            code: item.code,
            unit: item.unit,
            expiry_control: item.expiry_control,
            ordered_qty: orderedQty,
            received_qty: receivedQty,
            remaining,
            qty: String(remaining),
            expires_on: '',
            bin_location: '',
        };
    });
}, { flush: 'sync' });
watch([() => route.query.order, () => route.query.approve], ([value, approve]) => {
    const id = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : 0;
    if (!isPurchases.value && Number.isSafeInteger(id) && id > 0) openCreate(id, approve === '1');
}, { immediate: true });
async function save(){
    const kind=page.value;
    if (saving.value || !modal.value || !can(`${kind}.view`)) return;
    const edited = editingOrder.value;
    if (edited ? !canEditOrder(edited) : !can(`${kind}.create`)) return;
    const approveOrder = approveOnReceipt.value;
    if (approveOrder && !canApproveAndReceive.value) return;
    const session=mutationSessionVersion;saving.value=true;error.value='';
    try{
        if(kind==='purchases'){
            const items = form.items.map((item) => ({
                ...(item.id ? { id: item.id } : {}),
                product_id: Number(item.product_id), qty: Number(item.qty), unit_cost: Number(item.unit_cost),
            }));
            const body = { ...form, supplier_id: Number(form.supplier_id), items };
            if (edited) await api.put(`purchases/${edited.id}`, { ...body, revision: edited.revision });
            else await api.post('purchases', body);
        }else{
            const items = receipt.items.filter((item) => Number(item.qty) > 0)
                .map(({ purchase_order_item_id, qty, expires_on, bin_location }) => ({
                    purchase_order_item_id, qty: Number(qty), expires_on, bin_location,
                }));
            if (approveOrder && !items.length) {
                error.value = 'Նշեք ստացված քանակը առնվազն մեկ ապրանքի համար։';
                return;
            }
            await api.post('receipts', {
                ...receipt,
                purchase_order_id: Number(receipt.purchase_order_id),
                ...(approveOrder ? { approve_order: true } : {}),
                items,
            });
        }
        if(session!==mutationSessionVersion||kind!==page.value)return;
        closeForms();
        if (edited) notice.value = 'Գնման պատվերի փոփոխությունները պահպանվեցին։';
        else if (approveOrder) notice.value = 'Պատվերը հաստատվեց, և ապրանքի մուտքը գրանցվեց։';
        else notice.value = kind === 'purchases' ? 'Գնման պատվերն ուղարկվեց հաստատման։' : 'Ապրանքի մուտքը գրանցվեց։';
        await load(edited ? result.value?.pagination.current_page || 1 : 1);
        setTimeout(()=>{if(session===mutationSessionVersion)notice.value='';},3200);
    }catch(e){if(session===mutationSessionVersion)error.value=Object.values(e.response?.data?.errors||{})[0]?.[0]||e.response?.data?.message||'Տվյալները չպահպանվեցին։';}
    finally{if(session===mutationSessionVersion)saving.value=false;}
}
function openApproval(row){
    if(saving.value||!isPurchases.value||row.status!=='pending'||!can('purchases.view')||!can('purchases.approve'))return;
    closeForms();confirmOrder.value=row;
}
async function approve(){
    if(!confirmOrder.value||saving.value||!isPurchases.value||!can('purchases.view')||!can('purchases.approve'))return;
    const row=rows.value.find(candidate=>Number(candidate.id)===Number(confirmOrder.value.id));
    if(!row||row.status!=='pending'){error.value='Պատվերն այլևս հաստատման չի սպասում։ Թարմացրեք ցանկը։';return;}
    const session=mutationSessionVersion;saving.value=true;error.value='';
    try{
        await api.post(`purchases/${row.id}/approve`);if(session!==mutationSessionVersion||!isPurchases.value)return;
        closeForms();notice.value='Գնման պատվերը հաստատվեց։';await load(result.value?.pagination.current_page||1);
        setTimeout(()=>{if(session===mutationSessionVersion)notice.value='';},3200);
    }catch(e){if(session===mutationSessionVersion)error.value=e.response?.data?.message||'Պատվերը չհաստատվեց։';}
    finally{if(session===mutationSessionVersion)saving.value=false;}
}

function canDeleteOrder(row) {
    return isPurchases.value && can('purchases.view') && (
        (can('purchases.delete') && row?.can_delete === true)
        || (can('purchases.edit') && row?.can_discard === true)
    );
}

function openDeletion(row) {
    if (saving.value || !canDeleteOrder(row)) return;
    closeForms();
    error.value = '';
    orderToDelete.value = row;
}

async function deletePurchaseOrder() {
    if (!orderToDelete.value || saving.value) return;
    const row = rows.value.find((candidate) => candidate.id === orderToDelete.value.id);
    if (!canDeleteOrder(row)) {
        error.value = 'Պատվերն այլևս հնարավոր չէ ջնջել։';
        return;
    }

    const session = mutationSessionVersion;
    saving.value = true;
    error.value = '';
    try {
        if (can('purchases.delete') && row.can_delete) {
            await api.delete(`purchases/${row.id}`, { data: { confirm: true } });
        } else {
            await api.post(`purchases/${row.id}/discard`, { confirm: true });
        }
        if (session !== mutationSessionVersion || !isPurchases.value) return;
        closeForms();
        notice.value = 'Գնման պատվերը ջնջվեց։';
        const currentPage = result.value?.pagination.current_page || 1;
        await load(rows.value.length === 1 ? Math.max(1, currentPage - 1) : currentPage);
        setTimeout(() => { if (session === mutationSessionVersion) notice.value = ''; }, 3200);
    } catch (failure) {
        if (session === mutationSessionVersion) error.value = failure.response?.data?.message || 'Պատվերը չհաջողվեց ջնջել։';
    } finally {
        if (session === mutationSessionVersion) saving.value = false;
    }
}

async function previewOrderPdf(row) {
    if (pdfOrderId.value !== null || !isPurchases.value || !can('purchases.view')) return;
    const preview = window.open('about:blank', '_blank');
    if (!preview) {
        error.value = 'Թույլատրեք այս կայքի նոր ներդիրները և նորից բացեք PDF-ը։';
        return;
    }

    const version = ++pdfRequestVersion;
    const session = mutationSessionVersion;
    let url = null;
    pdfOrderId.value = row.id;
    error.value = '';
    try {
        preview.opener = null;
        preview.document.title = row.order_no || 'Գնման պատվեր';
        preview.document.body.textContent = 'PDF-ը բեռնվում է…';
        const response = await api.get(`purchases/${row.id}/pdf`, { responseType: 'blob' });
        if (preview.closed || version !== pdfRequestVersion || session !== mutationSessionVersion || !isPurchases.value || !can('purchases.view')) return;
        url = URL.createObjectURL(response.data);
        preview.location.replace(url);

        // Keep the URL usable for the PDF viewer's own save button.
        const releaseUrl = window.setInterval(() => {
            if (!preview.closed) return;
            window.clearInterval(releaseUrl);
            URL.revokeObjectURL(url);
        }, 1000);
    } catch (failure) {
        if (url) {
            URL.revokeObjectURL(url);
            url = null;
        }
        let message = failure.response?.data?.message;
        if (failure.response?.data instanceof Blob) {
            try { message = JSON.parse(await failure.response.data.text()).message; } catch {}
        }
        if (version === pdfRequestVersion && session === mutationSessionVersion && isPurchases.value) {
            error.value = message || 'Պատվերի PDF-ը չհաջողվեց բացել։';
        }
    } finally {
        if (!url && !preview.closed) preview.close();
        if (version === pdfRequestVersion) pdfOrderId.value = null;
    }
}
const displayCell=(key,value)=>value==null||value===''?'—':/(?:_at|_on|_date)$/.test(key)||key==='date'||isDateValue(value)?formatDisplayDate(value):value;
useLiveRefresh(() => load(result.value?.pagination.current_page || 1), { isBusy: () => busy.value || saving.value });
</script>

<template><div class="page-heading"><div><p class="eyebrow">ԳՆՈՒՄ ԵՎ ՄՈՒՏՔԱԳՐՈՒՄ</p><h1>{{route.meta.title}}</h1><p class="muted">{{isPurchases?'Ստեղծեք մատակարարի պատվեր, ապա հաստատեք այն մինչև ապրանքի մուտքագրումը։':'Գրանցեք հաստատված պատվերով ստացված ապրանքների փաստացի քանակները։'}}</p></div><button v-if="can(`${page}.create`)" class="primary-button" :disabled="openingForm || saving" @click="openCreate()"><span><AppIcon name="add" /></span>{{isPurchases?'Նոր գնման պատվեր':'Գրանցել մուտք'}}</button></div>
<div v-if="error&&!modal&&!confirmOrder&&!orderToDelete" class="alert-error" role="alert">{{error}}</div><div v-if="notice" class="notice-success" role="status">{{notice}}</div>
<WorkflowStatusGuide v-if="isPurchases" workflow="purchases" />
<section class="table-card"><div class="table-toolbar"><label class="search-input"><span class="search-icon"><AppIcon name="search" /></span><input v-model="search" class="form-control" :placeholder="isPurchases ? 'Որոնել ըստ պատվերի, ռեկվիզիտի կամ մատակարարի…' : 'Որոնել ըստ համարի, մատակարարի կամ հաշվի…'"></label><div class="list-count">Ընդամենը՝ <b>{{result?.pagination.total??'…'}}</b></div><ExportActions :page="page" :search="search" :filters="filters" :disabled="busy" /></div><ListFilterBar :model-value="filters" @change="filters[$event.key] = $event.value" :selects="filterSelects" :date-range="true" :date-labels="filterDateLabels" @apply="load(1)" @reset="resetFilters" /><div class="table-scroll"><table class="data-table"><thead><tr><th v-for="(label,key) in result?.columns||{}" :key="key">{{label}}</th><th>Գործողություն</th></tr></thead><tbody><tr v-for="row in rows" :key="row.id"><td v-for="(label,key) in result?.columns||{}" :key="key"><StatusBadge v-if="key==='status'&&isPurchases" workflow="purchases" :status="row[key]" /><strong v-else-if="key.endsWith('_no')">{{ row[key] ?? '—' }}</strong><span v-else>{{displayCell(key,row[key])}}</span></td><td v-if="isPurchases"><div class="purchase-order-actions">
    <RouterLink
        v-if="row.status === 'pending' && canApproveAndReceive"
        class="primary-button compact-action purchase-action"
        :to="{ path: '/receipts', query: { order: String(row.id), approve: '1' } }"
    >Հաստատել և մուտքագրել</RouterLink>
    <RouterLink
        v-else-if="canRegisterReceipt(row)"
        class="secondary-button compact-action purchase-action"
        :to="{ path: '/receipts', query: { order: String(row.id) } }"
    >Գրանցել մուտք</RouterLink>
    <span v-else-if="row.status === 'approved' && Number(row.has_remaining_items) === 0" class="muted">
        Մուտքագրման մնացորդ չկա
    </span>
    <button
        v-if="row.status === 'pending' && can('purchases.approve')"
        type="button"
        class="icon-button"
        :aria-label="canApproveAndReceive ? 'Միայն հաստատել' : 'Հաստատել'"
        :title="canApproveAndReceive ? 'Միայն հաստատել' : 'Հաստատել'"
        :disabled="saving"
        @click="openApproval(row)"
    ><AppIcon name="success" /></button>
    <button
        v-if="canEditOrder(row)"
        type="button"
        class="icon-button"
        aria-label="Խմբագրել"
        title="Խմբագրել"
        :disabled="saving"
        @click="openEdit(row)"
    ><AppIcon name="edit" /></button>
    <button
        v-if="can('purchases.view')"
        type="button"
        class="icon-button purchase-pdf-button"
        aria-label="Բացել PDF"
        title="Բացել PDF"
        :aria-busy="pdfOrderId === row.id"
        :disabled="pdfOrderId !== null"
        @click="previewOrderPdf(row)"
    ><AppIcon :name="pdfOrderId === row.id ? 'refresh' : 'print'" /></button>
    <button
        v-if="canDeleteOrder(row)"
        type="button"
        class="icon-button danger"
        aria-label="Ջնջել"
        title="Ջնջել"
        :disabled="saving"
        @click="openDeletion(row)"
    ><AppIcon name="trash" /></button>
</div></td><td v-else><button v-if="can('receipts.view')" type="button" class="secondary-button compact-action" :disabled="saving" @click="openReceiptDetails(row)">Դիտել մուտքը</button></td></tr><tr v-if="!busy&&result&&!rows.length"><td :colspan="Object.keys(result.columns).length+1" class="table-empty">Գրառումներ դեռ չկան։</td></tr><tr v-if="busy&&!result"><td colspan="8" class="table-empty">Բեռնվում է…</td></tr></tbody></table></div><Pagination v-if="result" :pagination="result.pagination" :busy="busy" @page-change="load" @per-page-change="load(1, $event)" /></section>

<div v-if="modal" class="modal-backdrop" @keydown.esc="closeForms"><form class="modal-card purchase-modal" @submit.prevent="save" @invalid.capture="revealInvalidOrderField"><div class="modal-header"><div><p class="eyebrow">{{isPurchases?'ՄԱՏԱԿԱՐԱՐԻ ՊԱՏՎԵՐ':'ԱՊՐԱՆՔԻ ՄՈՒՏՔ'}}</p><h2>{{ formTitle }}</h2><p>{{ formInstructions }}</p></div><button aria-label="Փակել" class="icon-button close-button" type="button" @click="closeForms"><AppIcon name="xmark" /></button></div>
<template v-if="isPurchases">
    <div class="form-grid purchase-order-fields">
        <label class="form-field">
            Մատակարար *
            <select v-searchable-select v-model="form.supplier_id" class="form-control" :disabled="editingOrder?.locked_header" required>
                <option value="">Ընտրել մատակարարին</option>
                <option v-for="supplier in options.suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option>
            </select>
        </label>
        <label class="form-field">Ռեկվիզիտի համար
            <input v-model.trim="form.reference_no" class="form-control" type="text" maxlength="100">
        </label>
        <label class="form-field">
            Պատվերի ամսաթիվ *
            <DatePicker v-model="form.ordered_on" :disabled="editingOrder?.locked_header" :required="true" />
        </label>
        <label class="form-field">Սպասվող մուտք<DatePicker v-model="form.expected_on" :min="form.ordered_on" /></label>
        <label class="form-field span-2">Նշում<input v-model.trim="form.note" class="form-control"></label>
    </div>
    <section ref="orderItemsPanel" class="transfer-lines purchase-items">
        <div class="purchase-lines-header">
            <h3 class="section-label">Պատվերի ապրանքներ</h3>
            <div class="purchase-item-tools">
                <label class="search-input">
                    <span class="search-icon"><AppIcon name="search" /></span>
                    <input v-model="orderItemSearch" class="form-control" type="search" autocomplete="off"
                        aria-label="Որոնել պատվերի ապրանքներում" placeholder="Որոնել ապրանքի անվամբ…"
                        @keydown.enter.prevent @keydown.esc.stop.prevent="orderItemSearch = ''">
                </label>
                <button class="secondary-button add-line purchase-add-line" type="button" @click="addItem">
                    <AppIcon name="add" />Ավելացնել ապրանք
                </button>
            </div>
        </div>
        <div v-if="visibleOrderItems.size" class="purchase-items-grid purchase-column-head" aria-hidden="true">
            <span>Ապրանք</span>
            <span>Քանակ</span>
            <span>Միավորի գին</span>
        </div>
        <p v-if="!visibleOrderItems.size" class="table-empty" role="status">Այս պատվերում համապատասխան ապրանք չկա։</p>
        <div v-for="(line, i) in form.items" v-show="visibleOrderItems.has(line)" :key="line.id ? 'saved-' + line.id : 'new-' + i" class="purchase-line purchase-items-grid">
            <label class="form-field purchase-product-field">
                <span class="purchase-field-label">Ապրանք</span>
                <select v-searchable-select v-model="line.product_id" class="form-control" :disabled="line.locked" required @change="orderItemSearch = ''">
                    <option value="">Ընտրել</option>
                    <option v-for="product in options.products" :key="product.id" :value="product.id">{{ product.code ? product.code + ' · ' : '' }}{{ product.name }}</option>
                </select>
            </label>
            <div class="purchase-quantity-field">
                <label class="form-field">
                    <span class="purchase-field-label">Քանակ</span>
                    <input v-model="line.qty" class="form-control" type="number" :min="line.min_qty ?? 0.001" step="0.001" required
                        :aria-describedby="line.locked && line.received_qty > 0 ? 'purchase-received-' + i : undefined">
                </label>
                <small v-if="line.locked && line.received_qty > 0" :id="'purchase-received-' + i" class="purchase-received">
                    Մուտքագրված՝ {{ line.received_qty }}
                </small>
            </div>
            <label class="form-field">
                <span class="purchase-field-label">Միավորի գին</span>
                <input v-model="line.unit_cost" class="form-control" type="number" min="0" step="0.01" placeholder="0" :disabled="line.locked">
            </label>
            <button v-if="form.items.length > 1 && !line.locked" class="icon-button danger remove-line" type="button" aria-label="Հեռացնել տողը" @click="removeItem(i)">
                <AppIcon name="xmark" />
            </button>
        </div>
    </section>
</template>
<template v-else>
    <div class="form-grid">
        <label class="form-field span-2">{{ approveOnReceipt ? 'Հաստատվող պատվեր' : 'Հաստատված պատվեր' }} *
            <select v-searchable-select v-model="receipt.purchase_order_id" class="form-control" :disabled="approveOnReceipt" required>
                <option value="">Ընտրել պատվերը</option>
                <option v-for="order in options.orders" :key="order.id" :value="order.id">
                    {{ [order.order_no, order.reference_no, order.supplier].filter(Boolean).join(' · ') }}
                </option>
            </select>
        </label>
        <label class="form-field">Ստացման ամսաթիվ *
            <DatePicker v-model="receipt.received_on" :required="true" />
        </label>
        <label class="form-field">Հաշիվ-ապրանքագիր<input v-model.trim="receipt.invoice_no" class="form-control"></label>
        <label class="form-field">Պայմանագիր<input v-model.trim="receipt.contract_no" class="form-control"></label>
        <label class="form-field">Նշում<input v-model.trim="receipt.note" class="form-control"></label>
    </div>
    <div v-if="receipt.items.length" class="receipt-lines">
        <div class="section-label">Փաստացի ստացված ապրանքներ</div>
        <div v-for="line in receipt.items" :key="line.purchase_order_item_id" class="receipt-line">
            <div class="receipt-product">
                <b>{{ line.code ? line.code + ' · ' : '' }}{{ line.name }}</b>
                <small class="cell-subtitle">Պատվեր՝ {{ line.ordered_qty }} · Մուտքագրված՝ {{ line.received_qty }} · Պատվերի մնացորդ՝ {{ line.remaining }} {{ line.unit }}</small>
            </div>
            <label class="form-field">Քանակ
                <input v-model="line.qty" class="form-control" type="number" min="0" :max="line.remaining" step="0.001">
            </label>
            <label class="form-field">Պիտանի է մինչև
                <DatePicker v-model="line.expires_on" :min="receipt.received_on" :required="Number(line.qty) > 0 && line.expiry_control" />
            </label>
            <label class="form-field">Դարակ<input v-model.trim="line.bin_location" class="form-control"></label>
        </div>
    </div>
</template>
<p v-if="error" class="form-error">{{error}}</p><div class="modal-actions"><button type="button" class="secondary-button" @click="closeForms">Չեղարկել</button><button class="primary-button" :disabled="saving">{{ saving ? 'Պահպանվում է…' : (approveOnReceipt ? 'Հաստատել և մուտքագրել' : 'Պահպանել') }}</button></div></form></div>
<div v-if="confirmOrder" class="modal-backdrop" @keydown.esc="closeForms"><section class="modal-card confirm-card"><button type="button" class="icon-button close-button modal-dismiss" aria-label="Փակել" @click="closeForms"><AppIcon name="xmark" /></button><div class="metric-icon blue"><AppIcon name="success" /></div><h2>Հաստատե՞լ գնման պատվերը</h2><p><b>{{confirmOrder.order_no}}</b> · {{confirmOrder.supplier}}</p><p class="muted">Հաստատումից հետո պատվերի հիման վրա կարելի կլինի գրանցել ապրանքի մուտքը։</p><p v-if="error" class="form-error">{{error}}</p><div class="modal-actions"><button type="button" class="secondary-button" @click="closeForms">Չեղարկել</button><button class="primary-button" :disabled="saving" @click="approve">Հաստատել պատվերը</button></div></section></div>
<div v-if="receiptInspection && !isPurchases" class="modal-backdrop" @keydown.esc="closeForms">
    <section class="modal-card purchase-modal receipt-detail-modal" role="dialog" aria-modal="true" aria-labelledby="receipt-detail-title">
        <header class="modal-header">
            <div>
                <h2 id="receipt-detail-title">Մուտքի մանրամասներ</h2>
                <p class="muted">{{ receiptInspection.data?.receipt_no || receiptInspection.number }}</p>
            </div>
            <button ref="closeReceiptButton" type="button" class="icon-button close-button" aria-label="Փակել" @click="closeForms"><AppIcon name="xmark" /></button>
        </header>
        <p v-if="receiptInspection.error" class="form-error" role="alert">{{ receiptInspection.error }}</p>
        <template v-else-if="receiptInspection.data">
            <dl class="receipt-detail-facts">
                <div><dt>Մատակարար</dt><dd>{{ receiptInspection.data.supplier || '—' }}</dd></div>
                <div><dt>Ստացման օր</dt><dd>{{ formatDisplayDate(receiptInspection.data.received_on) }}</dd></div>
                <div v-if="receiptInspection.data.order_no"><dt>Պատվեր</dt><dd>{{ receiptInspection.data.order_no }}</dd></div>
                <div v-if="receiptInspection.data.invoice_no"><dt>Հաշիվ-ապրանքագիր</dt><dd>{{ receiptInspection.data.invoice_no }}</dd></div>
            </dl>
            <p v-if="receiptInspection.data.note" class="receipt-detail-note">{{ receiptInspection.data.note }}</p>
            <div class="table-scroll receipt-detail-table">
                <table class="data-table">
                    <thead><tr><th scope="col">Ապրանք</th><th scope="col">Ստացված քանակ</th><th scope="col">Պիտանի է մինչև</th><th scope="col">Դարակ</th></tr></thead>
                    <tbody>
                        <tr v-for="item in receiptInspection.data.items" :key="item.id">
                            <td><strong>{{ item.name || '—' }}</strong></td>
                            <td>{{ Number(item.qty).toLocaleString('hy-AM', { maximumFractionDigits: 3 }) }} {{ item.unit }}</td>
                            <td>{{ formatDisplayDate(item.expires_on) }}</td>
                            <td>{{ item.bin_location || '—' }}</td>
                        </tr>
                        <tr v-if="!receiptInspection.data.items.length"><td colspan="4" class="table-empty">Այս մուտքում ապրանքային տողեր չկան։</td></tr>
                    </tbody>
                </table>
            </div>
        </template>
        <p v-else class="table-empty" role="status">Մուտքի մանրամասները բեռնվում են…</p>
        <div class="modal-actions"><button type="button" class="secondary-button" @click="closeForms">Փակել</button></div>
    </section>
</div>
<DestructiveConfirmDialog
    v-if="orderToDelete"
    title="Ջնջե՞լ գնման պատվերը"
    :entity="orderToDelete.order_no"
    description="Պատվերն ու դրա ապրանքների տողերը կջնջվեն։ Գործողությունն անհետադարձ է։"
    busy-label="Ջնջվում է…"
    :busy="saving"
    :error="error"
    @cancel="closeForms"
    @confirm="deletePurchaseOrder"
/>
</template>

<style scoped>
.receipt-detail-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 12px 18px;
    margin: 0 0 16px;
    padding: 14px 16px;
    border: 1px solid #e3e9f3;
    border-radius: 12px;
    background: #f7f9fd;
}

.receipt-detail-facts dt {
    color: #536480;
    font-size: 11px;
    font-weight: 700;
}

.receipt-detail-facts dd {
    margin: 4px 0 0;
    color: #263853;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.receipt-detail-note {
    margin: 0 0 16px;
    color: #43516a;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.receipt-detail-table {
    border: 1px solid #e3e9f3;
    border-radius: 12px;
}

.receipt-detail-table .data-table {
    min-width: 480px;
}

.purchase-order-fields {
    gap: 12px 18px;
}

.purchase-order-fields .form-control,
.purchase-order-fields :deep(.date-picker-control) {
    height: 44px;
    min-height: 0;
}

.purchase-items {
    margin-top: 20px;
    padding: 0;
    border-color: #dce4f2;
    background: #fff;
    box-shadow: none;
}

.purchase-lines-header,
.purchase-item-tools {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.purchase-lines-header {
    justify-content: space-between;
    padding: 12px 16px;
    border-bottom: 1px solid #e3e9f3;
    border-radius: 13px 13px 0 0;
    background: #f5f8ff;
}

.purchase-lines-header .section-label {
    margin: 0;
    color: #263853;
    font-size: 14px;
}

.purchase-item-tools .search-input {
    flex: 1 1 210px;
    width: 230px;
    min-width: 0;
}

.purchase-item-tools .form-control,
.purchase-item-tools .purchase-add-line {
    height: 40px;
    min-height: 40px;
    border-radius: 9px;
}

.purchase-item-tools .purchase-add-line {
    background: #e9eeff;
    border-color: #d4deff;
    color: #354bbb;
    font-size: 12px;
    box-shadow: none;
    white-space: nowrap;
}

.purchase-item-tools .purchase-add-line:hover {
    background: #dde6ff;
}

.purchase-items-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(96px, .36fr) minmax(118px, .44fr) 32px;
    gap: 12px;
    padding: 0 16px;
}

.purchase-column-head {
    padding-block: 9px;
    background: #fcfdff;
    color: #536480;
    font-size: 11px;
    font-weight: 700;
}

.purchase-items .purchase-line {
    align-items: start;
    margin: 0;
    padding: 11px 16px;
    border: 0;
    border-top: 1px solid #e8edf5;
    border-radius: 0;
    box-shadow: none;
}

.purchase-items .purchase-line:last-child {
    border-radius: 0 0 13px 13px;
}

.purchase-items .purchase-line .form-control {
    height: 40px;
    min-height: 0;
    font-variant-numeric: tabular-nums;
}

.purchase-items .purchase-line .form-control:disabled {
    color: #52627c;
}

.purchase-items .remove-line {
    align-self: start;
    margin-top: 4px;
}

.purchase-received {
    display: block;
    margin-top: 4px;
    color: #60708b;
    font-size: 10px;
}

@media (min-width: 681px) {
    .purchase-field-label {
        position: absolute;
        width: 1px;
        height: 1px;
        margin: -1px;
        overflow: hidden;
        clip-path: inset(50%);
        white-space: nowrap;
    }
}

@media (max-width: 680px) {
    .purchase-item-tools { width: 100%; }
    .purchase-item-tools .search-input { flex-basis: 160px; }
    .purchase-column-head { display: none; }
    .purchase-items .purchase-line { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 32px; gap: 9px; }
    .purchase-product-field { grid-column: 1 / -1; }
    .purchase-items .remove-line { margin-top: 25px; }
}

.purchase-order-actions {
    gap: 6px;
}

.purchase-order-actions .purchase-action {
    min-height: 32px;
    padding: 5px 9px;
    box-shadow: none;
}

.purchase-order-actions .icon-button {
    display: grid;
    width: 32px;
    height: 32px;
    flex: 0 0 32px;
    place-items: center;
}

@media (pointer: coarse) {
    .purchase-order-actions .purchase-action {
        min-height: 40px;
    }

    .purchase-order-actions .icon-button {
        width: 40px;
        height: 40px;
        flex-basis: 40px;
    }
}
</style>

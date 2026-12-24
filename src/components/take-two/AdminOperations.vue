<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { Textarea } from '../ui/textarea'
import { Alert, AlertDescription } from '../ui/alert'
import { api } from '../../api.js'
import { ORDER_TRANSITIONS, statusLabel } from '../../take-two-state.js'
import { formatPhp, EMAIL_TEMPLATE_LABELS } from '../../take-two-flows.js'

const props = defineProps({
  tab: { type: String, required: true },
  role: { type: String, required: true },
})
const emit = defineEmits(['services-updated'])

const busy = ref(false)
const err = ref('')
const msg = ref('')

const orders = ref([])
const payments = ref([])
const promos = ref([])
const adminServices = ref([])
const subscribers = ref([])
const broadcasts = ref([])
const emails = ref([])
const emailFilter = ref('all')
const emailSearch = ref('')
const silhouettes = ref([])
const settings = ref(null)
const staffAccounts = ref([])
const rejectReasons = reactive({})

const promoForm = reactive({ id: null, code: '', title: '', description: '', type: 'percent', value: 10, maxDiscountPhp: '', minSpendPhp: 0, applicableTo: 'all', usageLimit: '', isActive: true })
const svcForm = reactive({
  id: '', name: '', description: '', detail: '', icon: 'clean',
  requiresIntake: false, requires3dPreview: false, isActive: true,
  options: [{ id: '', name: '', price: 399, startsAt: false }],
})
const bcastForm = reactive({ subject: '', promoCode: '', bodyText: '' })
const silForm = reactive({ id: '', name: '', subtitle: '', category: 'lifestyle', modelUrl: '/models/shoe-soleview-final.glb', upperMat: 'UpperMaterial', midsoleMat: 'MidsoleMaterial', boostMat: '', notes: '', isActive: true })
const silGlb = ref(null)
const staffForm = reactive({ name: '', email: '', password: '' })
const closedDatesText = ref('')

const verifiedReceipts = computed(() => payments.value.filter((p) => p.status === 'verified'))
const isOwner = computed(() => props.role === 'owner')

async function loadTab(t) {
  err.value = ''; msg.value = ''; busy.value = true
  try {
    if (t === 'orders') orders.value = (await api('care/orders.php')).orders
    if (t === 'payments' || t === 'transactions') payments.value = (await api('care/payments.php')).payments
    if (t === 'promos') promos.value = (await api('care/promos.php?all=1')).promos
    if (t === 'services') adminServices.value = (await api('care/services.php?all=1')).services
    if (t === 'broadcasts') {
      const res = await api('care/newsletter.php')
      subscribers.value = res.subscribers; broadcasts.value = res.broadcasts
    }
    if (t === 'emails') {
      const q = new URLSearchParams({ template: emailFilter.value, search: emailSearch.value })
      emails.value = (await api(`care/emails.php?${q}`)).emails
    }
    if (t === 'silhouettes' && isOwner.value) silhouettes.value = (await api('care/silhouettes.php?all=1')).silhouettes
    if (t === 'settings' && isOwner.value) {
      const res = await api('care/settings.php?staff=1')
      settings.value = res.settings
      staffAccounts.value = res.accounts || []
      closedDatesText.value = (res.settings?.closedDates || []).join(', ')
    }
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function moveOrder(order, status) {
  busy.value = true; err.value = ''
  try {
    const res = await api('care/orders.php', { method: 'POST', body: { id: order.id, status } })
    orders.value = orders.value.map((o) => (o.id === order.id ? res.order : o))
    msg.value = `Order ${order.id} updated to ${statusLabel(status)}.`
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function verifyPay(receiptNo) {
  busy.value = true; err.value = ''
  try {
    const res = await api('care/payments.php', { method: 'POST', body: { action: 'verify', receiptNo } })
    payments.value = payments.value.map((p) => (p.receiptNo === receiptNo ? res.payment : p))
    msg.value = `Receipt ${receiptNo} verified.`
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function rejectPay(receiptNo) {
  const reason = (rejectReasons[receiptNo] || '').trim()
  if (!reason) { err.value = 'Enter a rejection reason first.'; return }
  busy.value = true; err.value = ''
  try {
    const res = await api('care/payments.php', { method: 'POST', body: { action: 'reject', receiptNo, reason } })
    payments.value = payments.value.map((p) => (p.receiptNo === receiptNo ? res.payment : p))
    rejectReasons[receiptNo] = ''
    msg.value = `Receipt ${receiptNo} rejected.`
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function savePromo() {
  busy.value = true; err.value = ''
  try {
    await api('care/promos.php', { method: 'POST', body: { ...promoForm, action: 'save' } })
    Object.assign(promoForm, { id: null, code: '', title: '', description: '', type: 'percent', value: 10, maxDiscountPhp: '', minSpendPhp: 0, applicableTo: 'all', usageLimit: '', isActive: true })
    await loadTab('promos')
    msg.value = 'Promo saved.'
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function togglePromo(p) {
  busy.value = true; err.value = ''
  try {
    await api('care/promos.php', { method: 'POST', body: { action: 'toggle', id: p.id, isActive: !p.isActive } })
    await loadTab('promos')
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

function resetSvcForm() {
  Object.assign(svcForm, {
    id: '', name: '', description: '', detail: '', icon: 'clean',
    requiresIntake: false, requires3dPreview: false, isActive: true,
    options: [{ id: '', name: '', price: 399, startsAt: false }],
  })
}

function editService(s) {
  Object.assign(svcForm, {
    id: s.id,
    name: s.name,
    description: s.description || '',
    detail: s.detail || '',
    icon: s.icon || 'clean',
    requiresIntake: !!s.requiresIntake,
    requires3dPreview: !!s.requires3dPreview,
    isActive: s.isActive !== false,
    options: (s.options || []).map((o) => ({ id: o.id || '', name: o.name || '', price: Number(o.price || 0), startsAt: !!o.startsAt })),
  })
}

function addSvcOption() {
  svcForm.options.push({ id: '', name: '', price: 0, startsAt: false })
}

function removeSvcOption(idx) {
  if (svcForm.options.length > 1) svcForm.options.splice(idx, 1)
}

async function saveService() {
  busy.value = true; err.value = ''
  try {
    await api('care/services.php', { method: 'POST', body: { action: 'save', ...svcForm } })
    resetSvcForm()
    await loadTab('services')
    emit('services-updated')
    msg.value = 'Service saved.'
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function toggleService(s) {
  busy.value = true; err.value = ''
  try {
    await api('care/services.php', { method: 'POST', body: { action: 'toggle', id: s.id, isActive: !s.isActive } })
    await loadTab('services')
    emit('services-updated')
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function archiveService(s) {
  busy.value = true; err.value = ''
  try {
    await api('care/services.php', { method: 'POST', body: { action: 'archive', id: s.id } })
    await loadTab('services')
    emit('services-updated')
    msg.value = `Service "${s.name}" archived.`
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function sendBroadcast() {
  busy.value = true; err.value = ''
  try {
    const res = await api('care/newsletter.php', { method: 'POST', body: { action: 'broadcast', ...bcastForm } })
    Object.assign(bcastForm, { subject: '', promoCode: '', bodyText: '' })
    await loadTab('broadcasts')
    msg.value = `Broadcast queued for ${res.recipientCount} subscriber(s).`
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function saveSilhouette() {
  busy.value = true; err.value = ''
  try {
    const meshMap = {}
    if (silForm.upperMat.trim()) meshMap.Upper = silForm.upperMat.trim()
    if (silForm.midsoleMat.trim()) meshMap.Midsole = silForm.midsoleMat.trim()
    if (silForm.boostMat.trim()) meshMap.BoostSole = silForm.boostMat.trim()
    const fd = new FormData()
    fd.append('action', 'save')
    if (silForm.id) fd.append('id', silForm.id)
    fd.append('name', silForm.name)
    fd.append('subtitle', silForm.subtitle)
    fd.append('category', silForm.category)
    fd.append('modelUrl', silForm.modelUrl)
    fd.append('notes', silForm.notes)
    fd.append('isActive', silForm.isActive ? '1' : '0')
    fd.append('meshMap', JSON.stringify(meshMap))
    if (silGlb.value) fd.append('glb', silGlb.value)
    await api('care/silhouettes.php', { method: 'POST', body: fd })
    silGlb.value = null
    await loadTab('silhouettes')
    msg.value = 'Silhouette saved.'
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function saveSettings() {
  if (!settings.value) return
  busy.value = true; err.value = ''
  try {
    const closedDates = closedDatesText.value.split(',').map((s) => s.trim()).filter(Boolean)
    const res = await api('care/settings.php', { method: 'POST', body: { ...settings.value, closedDates, action: 'settings' } })
    settings.value = res.settings
    msg.value = 'Shop settings saved.'
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function createStaff() {
  busy.value = true; err.value = ''
  try {
    await api('care/settings.php', { method: 'POST', body: { action: 'create_staff', ...staffForm } })
    Object.assign(staffForm, { name: '', email: '', password: '' })
    await loadTab('settings')
    msg.value = 'Staff account created.'
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

async function toggleStaff(acc) {
  busy.value = true; err.value = ''
  try {
    await api('care/settings.php', { method: 'POST', body: { action: 'toggle_staff', userId: acc.id, isActive: !acc.isActive } })
    await loadTab('settings')
  } catch (e) { err.value = e.message } finally { busy.value = false }
}

function editSil(s) {
  Object.assign(silForm, {
    id: s.id, name: s.name, subtitle: s.subtitle, category: s.category, modelUrl: s.modelUrl,
    upperMat: s.meshMap?.Upper || '', midsoleMat: s.meshMap?.Midsole || '', boostMat: s.meshMap?.BoostSole || '',
    notes: s.notes || '', isActive: s.isActive,
  })
}

watch(() => props.tab, loadTab, { immediate: true })
</script>

<template>
  <div>
    <Alert v-if="err" variant="destructive" class="tt-error-alert"><AlertDescription>{{ err }}</AlertDescription></Alert>
    <p v-if="msg" class="tt-notice" style="margin-bottom: 16px">{{ msg }}</p>
    <p v-if="busy" role="status" class="tt-muted">Loading…</p>

    <div v-if="tab === 'orders'" class="tt-queue">
      <p v-if="!busy && !orders.length" class="tt-empty">No retail orders yet.</p>
      <article v-for="order in orders" :key="order.id" class="tt-job">
        <div class="tt-job-heading"><strong>{{ order.id }} · Receipt {{ order.receiptNo }}</strong><span class="tt-pill">{{ statusLabel(order.status) }}</span></div>
        <div class="tt-job-content">
          <div>
            <p v-for="(item, i) in order.items" :key="i">{{ item.name }} × {{ item.qty }} — {{ formatPhp(item.unitPricePhp * item.qty) }}</p>
            <p><strong>Total: {{ formatPhp(order.totalPhp) }}</strong><span v-if="order.stockRestored"> · Stock restored</span></p>
          </div>
          <dl><div><dt>Customer</dt><dd>{{ order.customerName }}<br>{{ order.email }}<br>{{ order.phone }}</dd></div></dl>
        </div>
        <div class="tt-job-footer">
          <small>{{ order.createdAt }}</small>
          <div class="tt-actions">
            <Button v-for="next in ORDER_TRANSITIONS[order.status] || []" :key="next" class="tt-button" :class="['cancelled','rejected'].includes(next) ? 'tt-secondary' : ''" :disabled="busy" @click="moveOrder(order, next)">{{ statusLabel(next) }}</Button>
          </div>
        </div>
      </article>
    </div>

    <div v-else-if="tab === 'payments'" class="tt-queue">
      <p v-if="!busy && !payments.length" class="tt-empty">No payment receipts yet.</p>
      <article v-for="pay in payments" :key="pay.receiptNo" class="tt-job">
        <div class="tt-job-heading"><strong>{{ pay.receiptNo }}</strong><span class="tt-pill">{{ statusLabel(pay.status) }}</span></div>
        <div class="tt-job-content">
          <div>
            <p><strong>{{ pay.channelLabel }}</strong> · Ref: {{ pay.referenceRaw }} (Normalized: {{ pay.referenceNormalized }})</p>
            <p>Amount: <strong>{{ formatPhp(pay.totalPhp) }}</strong> · Tickets: {{ pay.ticketIds.join(', ') }}</p>
            <p v-if="pay.rejectionReason"><strong>Rejection reason:</strong> {{ pay.rejectionReason }}</p>
            <a v-if="pay.hasProof" class="tt-text-link" :href="`/api/care/payments.php?proof=${encodeURIComponent(pay.receiptNo)}`" target="_blank" rel="noopener">View proof screenshot ↗</a>
          </div>
          <dl><div><dt>Customer</dt><dd>{{ pay.customerName }}<br>{{ pay.email }}<br>{{ pay.phone }}</dd></div></dl>
        </div>
        <div v-if="pay.status === 'pending_verification'" class="tt-job-footer" style="flex-wrap: wrap">
          <Input v-model="rejectReasons[pay.receiptNo]" placeholder="Reason if rejecting" style="max-width: 300px" />
          <div class="tt-actions">
            <Button class="tt-button" :disabled="busy" @click="verifyPay(pay.receiptNo)">Verify payment</Button>
            <Button variant="outline" class="tt-button tt-secondary" :disabled="busy" @click="rejectPay(pay.receiptNo)">Reject</Button>
          </div>
        </div>
      </article>
    </div>

    <div v-else-if="tab === 'transactions'" class="tt-queue">
      <p v-if="!busy && !verifiedReceipts.length" class="tt-empty">No verified receipts yet.</p>
      <article v-for="pay in verifiedReceipts" :key="pay.receiptNo" class="tt-job">
        <div class="tt-job-heading"><strong>{{ pay.receiptNo }}</strong><span class="tt-pill">{{ formatPhp(pay.totalPhp) }}</span></div>
        <p class="tt-muted">{{ pay.customerName }} · {{ pay.channelLabel }} · Ref: {{ pay.referenceRaw }} · Tickets: {{ pay.ticketIds.join(', ') }}</p>
      </article>
    </div>

    <div v-else-if="tab === 'services'" class="tt-products-admin">
      <form class="tt-panel" @submit.prevent="saveService">
        <h2>{{ svcForm.id ? 'Edit service' : 'Add a service' }}</h2>
        <label>Service name<Input v-model="svcForm.name" required minlength="2" maxlength="120" placeholder="e.g. Suede Revival" /></label>
        <label>Short description<Input v-model="svcForm.description" required minlength="2" maxlength="300" placeholder="Shown on the service card" /></label>
        <label>Details / turnaround note<Textarea v-model="svcForm.detail" rows="2" maxlength="500" /></label>
        <label>Icon style
          <select v-model="svcForm.icon">
            <option value="clean">Cleaning</option>
            <option value="deep">Whitening / Deep</option>
            <option value="repair">Repair / Re-glue</option>
            <option value="recolor">Repaint / 3D</option>
          </select>
        </label>
        <label class="tt-check"><input v-model="svcForm.requiresIntake" type="checkbox"><span>Require 3-angle photo intake before payment</span></label>
        <label class="tt-check"><input v-model="svcForm.requires3dPreview" type="checkbox"><span>Include 3D 3-zone repaint preview</span></label>
        <label class="tt-check"><input v-model="svcForm.isActive" type="checkbox"><span>Show service publicly</span></label>

        <fieldset class="tt-menu-choices">
          <legend>Treatment options &amp; rates</legend>
          <div v-for="(opt, idx) in svcForm.options" :key="idx" style="display: grid; grid-template-columns: 1fr 120px auto; gap: 8px; align-items: end; margin-bottom: 10px">
            <label>Option name<Input v-model="opt.name" required placeholder="e.g. Standard Clean" /></label>
            <label>Price (PHP)<Input v-model="opt.price" type="number" min="0" max="999999" step="0.01" required /></label>
            <Button type="button" variant="outline" class="tt-button tt-secondary" :disabled="svcForm.options.length <= 1" @click="removeSvcOption(idx)">Remove</Button>
            <label class="tt-check" style="grid-column: 1 / -1; margin-block: 0 4px"><input v-model="opt.startsAt" type="checkbox"><span>Show as “From ₱...” starting price</span></label>
          </div>
          <Button type="button" variant="outline" class="tt-button tt-secondary" @click="addSvcOption">+ Add treatment option</Button>
        </fieldset>

        <div class="tt-actions">
          <Button class="tt-button" type="submit" :disabled="busy">{{ svcForm.id ? 'Update service' : 'Add service' }}</Button>
          <Button v-if="svcForm.id" type="button" variant="outline" class="tt-button tt-secondary" @click="resetSvcForm">Cancel edit</Button>
        </div>
      </form>
      <div>
        <p v-if="!busy && !adminServices.length" class="tt-empty">No services yet.</p>
        <article v-for="s in adminServices" :key="s.id" class="tt-product-row" style="align-items: flex-start">
          <div>
            <h3>{{ s.name }}</h3>
            <p>{{ s.description }}</p>
            <p>{{ (s.options || []).map(o => `${o.name}: ${formatPhp(o.price)}`).join(' · ') }}</p>
            <p>{{ s.isActive ? 'Published' : 'Hidden' }}<span v-if="s.requiresIntake"> · Intake gate</span><span v-if="s.requires3dPreview"> · 3D preview</span></p>
          </div>
          <div class="tt-actions" style="gap: 8px; flex-shrink: 0">
            <Button variant="outline" class="tt-button tt-secondary" @click="editService(s)">Edit</Button>
            <Button variant="outline" class="tt-button tt-secondary" @click="toggleService(s)">{{ s.isActive ? 'Hide' : 'Show' }}</Button>
            <Button variant="outline" class="tt-button tt-secondary" @click="archiveService(s)">Archive</Button>
          </div>
        </article>
      </div>
    </div>

    <div v-else-if="tab === 'promos'" class="tt-products-admin">
      <form class="tt-panel" @submit.prevent="savePromo">
        <h2>{{ promoForm.id ? 'Edit promo' : 'Create promo / voucher' }}</h2>
        <label>Code<Input v-model="promoForm.code" required maxlength="24" placeholder="TAKETWO10" /></label>
        <label>Title<Input v-model="promoForm.title" required maxlength="120" /></label>
        <label>Description<Textarea v-model="promoForm.description" rows="2" /></label>
        <label>Type<select v-model="promoForm.type"><option value="percent">Percent off</option><option value="fixed">Fixed PHP off</option><option value="bundle">Bundle</option></select></label>
        <label>Value<Input v-model="promoForm.value" type="number" step="0.01" required /></label>
        <label>Min spend (PHP)<Input v-model="promoForm.minSpendPhp" type="number" step="0.01" /></label>
        <label>Max discount (PHP, optional)<Input v-model="promoForm.maxDiscountPhp" type="number" step="0.01" /></label>
        <label>Applies to<select v-model="promoForm.applicableTo"><option value="all">All</option><option value="services">Services only</option><option value="products">Products only</option></select></label>
        <Button class="tt-button" type="submit" :disabled="busy">Save promo</Button>
      </form>
      <div>
        <article v-for="p in promos" :key="p.id" class="tt-product-row">
          <div>
            <h3>{{ p.code }} — {{ p.title }}</h3>
            <p>{{ p.type }} {{ p.value }} · Used {{ p.usageCount }}<span v-if="p.usageLimit">/{{ p.usageLimit }}</span> · {{ p.isActive ? 'Active' : 'Paused' }}</p>
          </div>
          <Button variant="outline" class="tt-button tt-secondary" @click="togglePromo(p)">{{ p.isActive ? 'Pause' : 'Enable' }}</Button>
        </article>
      </div>
    </div>

    <div v-else-if="tab === 'broadcasts'" class="tt-products-admin">
      <form class="tt-panel" @submit.prevent="sendBroadcast">
        <h2>Send promo broadcast</h2>
        <p class="tt-muted">Active subscribers: {{ subscribers.filter((s) => s.isActive).length }}</p>
        <label>Subject<Input v-model="bcastForm.subject" required /></label>
        <label>Promo code (optional)<Input v-model="bcastForm.promoCode" /></label>
        <label>Message<Textarea v-model="bcastForm.bodyText" required rows="4" /></label>
        <Button class="tt-button" type="submit" :disabled="busy">Queue &amp; send broadcast</Button>
      </form>
      <div>
        <h3 style="margin-bottom: 12px">Recent broadcasts</h3>
        <article v-for="b in broadcasts" :key="b.id" class="tt-product-row">
          <div><strong>{{ b.subject }}</strong><p>{{ b.recipientCount }} recipient(s) · {{ b.sentAt }}</p></div>
        </article>
        <h3 style="margin-block: 24px 12px">Subscribers</h3>
        <article v-for="s in subscribers" :key="s.id" class="tt-product-row">
          <div><strong>{{ s.email }}</strong><p>{{ s.isActive ? 'Active' : 'Unsubscribed' }}</p></div>
        </article>
      </div>
    </div>

    <div v-else-if="tab === 'emails'">
      <div class="tt-queue-tools">
        <label class="tt-search">Search<Input v-model="emailSearch" placeholder="Email, ticket, receipt, or subject" /></label>
        <label>Template
          <select v-model="emailFilter">
            <option value="all">All templates</option>
            <option v-for="(label, key) in EMAIL_TEMPLATE_LABELS" :key="key" :value="key">{{ label }}</option>
          </select>
        </label>
        <Button variant="outline" class="tt-button tt-secondary" @click="loadTab('emails')">Filter</Button>
      </div>
      <p v-if="!busy && !emails.length" class="tt-empty">No email logs match this filter.</p>
      <div class="tt-queue">
        <article v-for="em in emails" :key="em.id" class="tt-job">
          <div class="tt-job-heading"><strong>{{ em.subject }}</strong><span class="tt-pill">{{ em.deliveryStatus }}</span></div>
          <p class="tt-muted">To: {{ em.toEmail }} · {{ EMAIL_TEMPLATE_LABELS[em.templateKey] || em.templateKey }} · {{ em.createdAt }}</p>
          <p style="margin-top: 8px; font-size: 13px">{{ em.bodyText }}</p>
        </article>
      </div>
    </div>

    <div v-else-if="tab === 'silhouettes' && isOwner" class="tt-products-admin">
      <form class="tt-panel" @submit.prevent="saveSilhouette">
        <h2>Manage 3D silhouette (Owner)</h2>
        <p class="tt-muted">Maps strictly Upper, Midsole, and BoostSole. For 2D→3D creation from photos, use the existing main-system pipeline (Tripo / Scan tools).</p>
        <label>Name<Input v-model="silForm.name" required /></label>
        <label>Subtitle<Input v-model="silForm.subtitle" /></label>
        <label>Existing local GLB path<Input v-model="silForm.modelUrl" /></label>
        <label>Or upload binary .glb (max 20 MB)<input type="file" accept=".glb" @change="silGlb = $event.target.files?.[0] || null"></label>
        <label>Upper material name<Input v-model="silForm.upperMat" /></label>
        <label>Midsole material name<Input v-model="silForm.midsoleMat" /></label>
        <label>BoostSole material name<Input v-model="silForm.boostMat" /></label>
        <label>Notes<Textarea v-model="silForm.notes" rows="2" /></label>
        <label class="tt-check"><input v-model="silForm.isActive" type="checkbox"><span>Active in 3D recolor studio</span></label>
        <Button class="tt-button" type="submit" :disabled="busy">Save silhouette</Button>
      </form>
      <div>
        <article v-for="s in silhouettes" :key="s.id" class="tt-product-row">
          <div><h3>{{ s.name }}</h3><p>{{ s.modelUrl }} · {{ s.isActive ? 'Active' : 'Hidden' }}</p></div>
          <Button variant="outline" class="tt-button tt-secondary" @click="editSil(s)">Edit</Button>
        </article>
      </div>
    </div>

    <div v-else-if="tab === 'settings' && isOwner && settings" class="tt-products-admin">
      <form class="tt-panel" @submit.prevent="saveSettings">
        <h2>Shop &amp; Slot Settings (Owner)</h2>
        <label>Shop name<Input v-model="settings.shopName" required /></label>
        <label>Address<Input v-model="settings.address" required /></label>
        <label>Hours label<Input v-model="settings.hoursLabel" /></label>
        <label>Max capacity per 2-hour slot<Input v-model="settings.maxCapacityPerSlot" type="number" min="1" max="20" /></label>
        <label>Closed dates (comma-separated YYYY-MM-DD)<Input v-model="closedDatesText" /></label>
        <Button class="tt-button" type="submit" :disabled="busy">Save settings</Button>
      </form>
      <div class="tt-panel">
        <h2>Staff Accounts (Owner)</h2>
        <form style="display: grid; gap: 12px; margin-bottom: 24px" @submit.prevent="createStaff">
          <label>Name<Input v-model="staffForm.name" required /></label>
          <label>Email<Input v-model="staffForm.email" type="email" required /></label>
          <label>Password (min 8 chars)<Input v-model="staffForm.password" type="password" minlength="8" required /></label>
          <Button class="tt-button" type="submit" :disabled="busy">Add staff account</Button>
        </form>
        <article v-for="acc in staffAccounts" :key="acc.id" class="tt-product-row">
          <div><strong>{{ acc.name }}</strong><p>{{ acc.email }} · {{ acc.role }} · {{ acc.isActive ? 'Active' : 'Disabled' }}</p></div>
          <Button v-if="acc.role === 'staff'" variant="outline" class="tt-button tt-secondary" @click="toggleStaff(acc)">{{ acc.isActive ? 'Disable' : 'Enable' }}</Button>
        </article>
      </div>
    </div>
  </div>
</template>

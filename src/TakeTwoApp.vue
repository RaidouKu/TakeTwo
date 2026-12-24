<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Button } from './components/ui/button'
import { Input } from './components/ui/input'
import { Textarea } from './components/ui/textarea'
import { Alert, AlertDescription } from './components/ui/alert'
import CareShoePreview from './components/CareShoePreview.vue'
import ConfirmModal from './components/ConfirmModal.vue'
import ServiceMenu from './components/ServiceMenu.vue'
import StoreProducts from './components/StoreProducts.vue'
import SlotPicker from './components/take-two/SlotPicker.vue'
import PhotoIntakeForm from './components/take-two/PhotoIntakeForm.vue'
import CheckoutView from './components/take-two/CheckoutView.vue'
import TrackDetails from './components/take-two/TrackDetails.vue'
import NewsletterStrip from './components/take-two/NewsletterStrip.vue'
import AdminOperations from './components/take-two/AdminOperations.vue'
import { api } from './api.js'
import { services as defaultServices, addOns, menuRate, productPrice, PROJECT_TITLE, dateKey, queueSummary, workloadByDate } from './take-two.js'
import { SERVICE_TRANSITIONS, statusLabel } from './take-two-state.js'
import { ALLOWED_ZONES, REPAINT_SWATCHES, ZONE_META, resolveZoneAvailability, sanitizeZoneColors } from './take-two-zones.js'
import './take-two.css'

const route = ref('home')
const routeQuery = ref(new URLSearchParams())
const allowedRoutes = ['home', 'book', 'recolor', 'intake', 'track', 'products', 'checkout', 'admin']

function readRoute() {
  const raw = location.hash.replace(/^#\/?/, '') || 'home'
  const [path, query = ''] = raw.split('?')
  route.value = allowedRoutes.includes(path) ? path : 'not-found'
  routeQuery.value = new URLSearchParams(query)
  if (route.value === 'track' && routeQuery.value.get('ticket')) {
    lookup.value.ticket = routeQuery.value.get('ticket')
    if (routeQuery.value.get('email')) lookup.value.email = routeQuery.value.get('email')
  }
}
function go(page) { location.hash = page }
function focusMain() { document.getElementById('main-content')?.focus() }
const liveServices = ref([...defaultServices])
function findService(id) {
  const target = id === 'deep-cleaning' ? 'cleaning' : id
  return liveServices.value.find(s => s.id === target) || defaultServices.find(s => s.id === target) || liveServices.value[0]
}
function serviceName(id) { return id === 'deep-cleaning' ? 'Deep cleaning' : findService(id)?.name || id }
function formatDate(value) { return value ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium' }).format(new Date(value.length === 10 ? value + 'T12:00:00+08:00' : value)) : '—' }
const isPrivileged = computed(() => ['owner', 'staff'].includes(user.value?.role))
const inAdminView = computed(() => route.value === 'admin' && isPrivileged.value)

// Booking & strict 3-zone recolor state
const form = ref({ serviceId: 'cleaning', serviceOptionId: 'standard-clean', addOnIds: [], customerName: '', email: '', phone: '', shoeDetails: '', pairCount: 1, dropoffDate: '', slotId: '', fulfillmentType: 'dropoff', notes: '' })
const previewRef = ref(null)
const silhouettes = ref([{ id: 'shoe-soleview-final', name: 'Classic Low Silhouette', modelUrl: '/models/shoe-soleview-final.glb', meshMap: { Upper: 'UpperMaterial', Midsole: 'MidsoleMaterial' }, defaultZoneColors: { Upper: '#F4F3F0', Midsole: '#E5E2DC', BoostSole: null } }])
const selectedSilhouetteId = ref('shoe-soleview-final')
const activeSilhouette = computed(() => silhouettes.value.find(s => s.id === selectedSilhouetteId.value) || silhouettes.value[0])
const zoneAvailability = computed(() => resolveZoneAvailability(activeSilhouette.value?.meshMap))
const colors = ref({})
const selectedZone = ref('Upper')
const receipt = ref(null)
const error = ref('')
const copied = ref(false)
const copyError = ref('')

// Cart state (shared between book & products → checkout)
const cart = ref([])
const cartCount = computed(() => cart.value.reduce((s, item) => s + Number(item.qty || item.pairCount || 1), 0))
const payTicketId = computed(() => route.value === 'checkout' ? (routeQuery.value.get('payTicket') || '') : '')

// Active promos shown cleanly on home/products
const activePromos = ref([])

// Tracking state (dual-track)
const lookup = ref({ ticket: '', email: '' })
const trackedResult = ref(null)
const trackError = ref('')
const trackBusy = ref(false)

// Auth & Admin state (Staff + Owner roles)
const user = ref(null)
const sessionReady = ref(false)
const login = ref({ email: '', password: '' })
const staffError = ref('')
const staffBusy = ref(false)
const pendingStatusChange = ref(null)
const staffTab = ref('queue')
const bookings = ref([])
const queueLoaded = ref(false)
const filter = ref('active')
const search = ref('')
const reviewNotes = ref({})

const staffTabs = computed(() => {
  const base = [
    ['queue', 'Queue & Intake'],
    ['orders', 'Retail Orders'],
    ['payments', 'Payments'],
    ['transactions', 'Transactions'],
    ['planning', 'Decision support'],
    ['products', 'Products'],
    ['services', 'Services'],
    ['promos', 'Promos'],
    ['broadcasts', 'Broadcasts'],
    ['emails', 'Email Log'],
  ]
  if (user.value?.role === 'owner') {
    base.push(['silhouettes', 'Silhouettes (Owner)'], ['settings', 'Settings (Owner)'])
  }
  return base
})

const summary = computed(() => queueSummary(bookings.value))
const upcomingWorkload = computed(() => workloadByDate(bookings.value))
const filteredBookings = computed(() => bookings.value.filter(b => (filter.value === 'all' || (filter.value === 'active' ? !['completed', 'cancelled', 'rejected'].includes(b.status) : b.status === filter.value)) && `${b.id} ${b.customerName} ${b.email}`.toLowerCase().includes(search.value.toLowerCase())))

const products = ref([])
const productsLoaded = ref(false)
const productError = ref('')
const productForm = ref({ name: '', description: '', price: '', sku: '', category: 'care', stock: 0, sizeLabel: '', available: false, imagePath: null })
const productImageFile = ref(null)
const productImagePreview = ref('')

const adviceCondition = ref('surface')
const advice = ref(null)
const workload = ref(null)
const adviceBusy = ref(false)
const adviceError = ref('')

const maxDate = computed(() => { const d = new Date(); d.setUTCDate(d.getUTCDate() + 90); return dateKey(d) })
const selectedService = computed(() => findService(form.value.serviceId))
const selectedOption = computed(() => selectedService.value.options.find(o => o.id === form.value.serviceOptionId) || selectedService.value.options[0])

function selectService(id, optionId) {
  const service = findService(id)
  form.value.serviceId = service.id
  form.value.serviceOptionId = optionId || (id === 'deep-cleaning' ? 'deep-clean' : service.options[0].id)
}
function chooseService(id, optionId) {
  selectService(id, optionId)
  receipt.value = null
  error.value = ''
  go(id === 'recolor' ? 'recolor' : 'book')
}

async function addServiceToCart() {
  if (!form.value.dropoffDate || !form.value.slotId) {
    error.value = 'Select a date and available 2-hour window first.'
    return
  }
  error.value = ''
  // Keep SHA-256 fingerprint helper for idempotent request correlation.
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(form.value)))
  const key = Array.from(new Uint8Array(digest)).slice(0, 6).map(v => v.toString(16).padStart(2, '0')).join('')
  cart.value.push({
    key,
    type: 'service',
    serviceId: form.value.serviceId,
    serviceOptionId: form.value.serviceOptionId,
    addOnIds: [...form.value.addOnIds],
    pairCount: Number(form.value.pairCount || 1),
    dropoffDate: form.value.dropoffDate,
    slotId: form.value.slotId,
    fulfillmentType: form.value.fulfillmentType,
    shoeDetails: form.value.shoeDetails || 'Customer footwear',
    notes: form.value.notes || '',
  })
  go('checkout')
}

function addProductToCart(product) {
  const existing = cart.value.find(i => i.type === 'product' && Number(i.productId) === Number(product.id))
  if (existing) existing.qty = Math.min(Number(product.stock || 99), existing.qty + 1)
  else cart.value.push({ type: 'product', productId: product.id, qty: 1 })
  go('checkout')
}
function removeCartItem(idx) { cart.value.splice(idx, 1) }
function updateCartQty(idx, qty) {
  if (qty <= 0) cart.value.splice(idx, 1)
  else cart.value[idx].qty = qty
}
function onCheckoutCompleted(rcp) {
  cart.value = []
  if (rcp?.ticketIds?.[0] && rcp?.email) lookup.value = { ticket: rcp.ticketIds[0], email: rcp.email }
}

function onIntakeSubmitted(booking) {
  receipt.value = booking
  lookup.value = { ticket: booking.id, email: booking.email }
  window.scrollTo({ top: 0, behavior: 'instant' })
}

async function copyTicket(id) {
  try { await navigator.clipboard.writeText(id); copied.value = true; copyError.value = '' }
  catch { copyError.value = 'Copy unavailable. Select and save the ticket number above.' }
}

async function findTicket(resend = false) {
  trackedResult.value = null; trackError.value = ''; trackBusy.value = true
  try { trackedResult.value = await api('care/lookup.php', { method: 'POST', body: { ...lookup.value, resend } }) }
  catch (e) { trackError.value = e.message } finally { trackBusy.value = false }
}

async function loadQueue() {
  staffError.value = ''; staffBusy.value = true
  try { const result = await api('care/queue.php'); bookings.value = result.bookings; queueLoaded.value = true }
  catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
async function signIn() {
  staffBusy.value = true; staffError.value = ''
  try {
    const result = await api('auth/login.php', { method: 'POST', body: login.value })
    login.value.password = ''
    if (!['owner', 'staff'].includes(result.user.role)) {
      await api('auth/logout.php', { method: 'POST' })
      throw new Error('This workspace requires a staff or owner account.')
    }
    user.value = result.user
    await loadQueue()
    await loadProducts()
  } catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
async function signOut() {
  staffError.value = ''
  try { await api('auth/logout.php', { method: 'POST' }); user.value = null; bookings.value = []; queueLoaded.value = false; workload.value = null; await loadProducts() }
  catch (e) { staffError.value = e.message }
}
async function changeStatus(booking, status) {
  staffBusy.value = true; staffError.value = ''
  try {
    const result = await api('care/queue.php', { method: 'POST', body: { id: booking.id, version: booking.version, status } })
    bookings.value = bookings.value.map(b => b.id === booking.id ? { ...b, ...result.booking } : b)
    workload.value = null
  } catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
async function reviewIntake(booking, decision) {
  const notes = (reviewNotes.value[booking.id] || '').trim()
  if (decision === 'needs_revision' && !notes) { staffError.value = 'Enter retake instructions before requesting a revision.'; return }
  staffBusy.value = true; staffError.value = ''
  try {
    const res = await api('care/intake.php', { method: 'POST', body: { action: 'review', ticketId: booking.id, decision, notes } })
    bookings.value = bookings.value.map(b => b.id === booking.id ? { ...b, ...res.booking } : b)
    reviewNotes.value[booking.id] = ''
  } catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
function requestStatus(booking, status) {
  if (['cancelled', 'completed'].includes(status)) pendingStatusChange.value = { booking, status }
  else changeStatus(booking, status)
}
function confirmStatus() {
  const change = pendingStatusChange.value
  pendingStatusChange.value = null
  if (change) changeStatus(change.booking, change.status)
}
async function loadProducts() {
  productsLoaded.value = false; productError.value = ''
  try { products.value = (await api('care/products.php')).products; productsLoaded.value = true }
  catch (e) { products.value = []; productError.value = e.message }
}
function pickProductImage(event) {
  const file = event.target.files?.[0] || null
  productError.value = ''
  if (productImagePreview.value) { URL.revokeObjectURL(productImagePreview.value); productImagePreview.value = '' }
  if (!file) { productImageFile.value = null; return }
  const allowed = ['image/png', 'image/jpeg']
  if (!allowed.includes(file.type) && !/\.(png|jpe?g)$/i.test(file.name)) {
    productError.value = 'Only PNG or JPG product images are allowed.'
    event.target.value = ''
    productImageFile.value = null
    return
  }
  if (file.size > 5 * 1024 * 1024) {
    productError.value = 'Product image must be 5 MB or smaller.'
    event.target.value = ''
    productImageFile.value = null
    return
  }
  productImageFile.value = file
  productImagePreview.value = URL.createObjectURL(file)
}
function resetProductForm() {
  if (productImagePreview.value) { URL.revokeObjectURL(productImagePreview.value); productImagePreview.value = '' }
  productImageFile.value = null
  productForm.value = { name: '', description: '', price: '', sku: '', category: 'care', stock: 0, sizeLabel: '', available: false, imagePath: null }
}
async function saveProduct() {
  staffBusy.value = true; productError.value = ''
  try {
    const fd = new FormData()
    fd.append('action', 'save')
    if (productForm.value.id) fd.append('id', String(productForm.value.id))
    fd.append('name', productForm.value.name || '')
    fd.append('sku', productForm.value.sku || '')
    fd.append('category', productForm.value.category || 'care')
    fd.append('description', productForm.value.description || '')
    fd.append('price', productForm.value.price === null || productForm.value.price === undefined ? '' : String(productForm.value.price))
    fd.append('stock', String(productForm.value.stock ?? 0))
    fd.append('sizeLabel', productForm.value.sizeLabel || '')
    fd.append('available', productForm.value.available ? '1' : '0')
    if (productImageFile.value) fd.append('image', productImageFile.value)
    await api('care/products.php', { method: 'POST', body: fd })
    resetProductForm()
    await loadProducts()
  } catch (e) { productError.value = e.message } finally { staffBusy.value = false }
}
async function archiveProduct(product) {
  staffBusy.value = true; productError.value = ''
  try {
    await api('care/products.php', { method: 'POST', body: { action: 'archive', id: product.id } })
    if (productForm.value.id === product.id) resetProductForm()
    await loadProducts()
  } catch (e) { productError.value = e.message } finally { staffBusy.value = false }
}
async function loadLiveServices() {
  try {
    const res = await api('care/services.php')
    if (res.services?.length) liveServices.value = res.services
  } catch {}
}
async function loadSilhouettesAndPromos() {
  await loadLiveServices()
  try {
    const res = await api('care/silhouettes.php')
    if (res.silhouettes?.length) silhouettes.value = res.silhouettes
  } catch {}
  try {
    activePromos.value = (await api('care/promos.php')).promos || []
  } catch {}
}
async function getAdvice(kind) {
  adviceBusy.value = true; adviceError.value = ''
  try {
    const result = await api('care/advice.php', { method: 'POST', body: { kind, condition: adviceCondition.value } })
    if (kind === 'workload') workload.value = result
    else advice.value = result
  } catch (e) { adviceError.value = e.message } finally { adviceBusy.value = false }
}

watch(adviceCondition, () => { advice.value = null })
watch(route, page => {
  error.value = ''; staffError.value = ''; copied.value = false; copyError.value = ''; adviceError.value = ''
  if (page === 'recolor' || page === 'intake') selectService('recolor', form.value.serviceOptionId)
  if (page === 'products' || page === 'checkout') loadProducts()
  if (page === 'admin' && ['owner', 'staff'].includes(user.value?.role)) { loadQueue(); loadProducts() }
  window.scrollTo({ top: 0, behavior: 'instant' })
})

onMounted(async () => {
  readRoute()
  window.addEventListener('hashchange', readRoute)
  loadSilhouettesAndPromos()
  try {
    const session = await api('auth/session.php')
    if (session.authenticated && ['owner', 'staff'].includes(session.user?.role)) {
      user.value = session.user
      if (route.value === 'admin') { await loadQueue(); await loadProducts() }
    }
  } catch {} finally { sessionReady.value = true }
})
onBeforeUnmount(() => window.removeEventListener('hashchange', readRoute))
</script>

<template>
  <div class="tt-app">
    <a class="tt-skip-link" href="#main-content" @click.prevent="focusMain">Skip to main content</a>
    <div class="tt-location"><span>Good shoes deserve a second take.</span><span>Dasmariñas, Cavite · In-store drop-off & pickup</span></div>
    <header class="tt-header">
      <a class="tt-brand" :href="inAdminView ? '#admin' : '#home'" aria-label="Take Two home"><img class="tt-brand-logo" src="/images/take-two-logo.png" alt="" width="76" height="76" fetchpriority="high"><span>take two<small>{{ inAdminView ? (user.role === 'owner' ? 'Owner admin panel' : 'Staff admin panel') : 'Shoe care & restoration' }}</small></span></a>
      <div v-if="inAdminView" style="flex: 1; display: flex; justify-content: center; align-items: center">
        <span class="tt-pill">Admin panel</span>
      </div>
      <nav v-else aria-label="Main navigation">
        <a href="#home" :aria-current="route === 'home' ? 'page' : undefined">Our services</a>
        <a href="#recolor" :aria-current="route === 'recolor' || route === 'intake' ? 'page' : undefined">3D recolor studio</a>
        <a href="#products" :aria-current="route === 'products' ? 'page' : undefined">Care products</a>
        <a href="#track" :aria-current="route === 'track' ? 'page' : undefined">Track your ticket</a>
        <a v-if="isPrivileged" href="#admin" :aria-current="route === 'admin' ? 'page' : undefined">Admin panel</a>
      </nav>
      <Button v-if="inAdminView" variant="outline" class="tt-button tt-secondary tt-header-book" @click="go('home')">Customer preview <span aria-hidden="true">↗</span></Button>
      <Button v-else-if="isPrivileged" class="tt-button tt-header-book" @click="go('admin')">← Admin panel</Button>
      <Button v-else class="tt-button tt-header-book" @click="cartCount ? go('checkout') : chooseService('cleaning')">{{ cartCount ? `Checkout (${cartCount})` : 'Book a service' }} <span aria-hidden="true">↗</span></Button>
    </header>

    <main id="main-content" :key="route" class="tt-page-motion" tabindex="-1">
      <template v-if="route === 'home'">
        <section class="tt-hero tt-container">
          <div class="tt-hero-copy"><span class="tt-pill"><span class="tt-dot"></span>Your neighborhood shoe-care studio</span><h1>More life.<br>More miles.<br>Another take.</h1><p>From your everyday pair to your all-time favorites. A little care goes a long way.</p><div class="tt-actions"><Button class="tt-button" @click="chooseService('cleaning')">Find your service <span aria-hidden="true">↗</span></Button><a class="tt-text-link" href="#track">Already booked? Track your pair</a></div><div class="tt-hero-note"><span class="tt-note-icon" aria-hidden="true">✓</span><span>No account needed.<br><strong>Just your shoes. We’ll handle the care.</strong></span></div></div>
          <div class="tt-hero-stage"><div class="tt-stage-top"><span>Fresh perspective.</span><span class="tt-pill tt-pill-white">Live 3D preview</span></div><span class="tt-stage-word" aria-hidden="true">RE:NEW</span><CareShoePreview :colors="{ Upper: '#e5e5e5', Midsole: '#d4d4d4' }"/><div class="tt-stage-bottom"><div><strong>A second life, in your colors.</strong><p>Try a new look before the first brushstroke.</p></div><a href="#recolor" aria-label="Open 3D recolor studio">↗</a></div></div>
        </section>
        <div class="tt-service-strip"><span>Clean with care</span><span aria-hidden="true">✳</span><span>Restore your favorites</span><span aria-hidden="true">✳</span><span>Reimagine in 3D</span><span aria-hidden="true">✳</span><span>Ready for another wear</span></div>
        <section v-if="activePromos.length" class="tt-container" style="padding-top: 28px">
          <div class="tt-notice" style="display: flex; flex-wrap: wrap; gap: 16px; justify-content: space-between; align-items: center">
            <div v-for="promo in activePromos.slice(0, 3)" :key="promo.id"><strong>{{ promo.code }}</strong> — {{ promo.title }}</div>
          </div>
        </section>
        <section class="tt-container tt-services"><div class="tt-section-heading"><div><h2>Every pair has a next chapter.</h2><p>Choose the care your shoes need. We’ll take it from there.</p></div><span class="tt-muted">Final quote confirmed by staff</span></div><div class="tt-service-grid"><button v-for="(service, i) in liveServices" :key="service.id" class="tt-service-card" @click="chooseService(service.id)"><span class="tt-service-art" :class="`tt-art-${service.icon}`" aria-hidden="true"><svg viewBox="0 0 100 70" fill="none"><path d="M15 40c9 0 17-3 19-20l14 8 10 12 22 7c7 2 9 10 3 12H20c-9 0-12-14-5-19Z" stroke="currentColor" stroke-width="2.3"/><path d="m39 31 12-4M44 37l13-4M49 43l12-4M14 51c25 8 43-2 73 4" stroke="currentColor" stroke-width="2.3"/><path v-if="i < 2" d="M15 11v12m-6-6h12M77 12v16m-8-8h16" stroke="currentColor" stroke-width="2"/><path v-else-if="i === 2" d="m70 12 14 14m0-14L70 26" stroke="currentColor" stroke-width="3"/><circle v-else cx="78" cy="19" r="10" fill="currentColor" opacity=".4"/></svg></span><span class="tt-service-title">{{ service.name }}<span aria-hidden="true">↗</span></span><span class="tt-service-description">{{ service.description }}</span><span class="tt-service-cta">{{ service.options?.length ? menuRate({ ...service.options[0], startsAt: true }) : 'Ask in store' }} · {{ service.requiresIntake || service.id === 'recolor' ? 'Preview & intake' : 'Book & slot' }}</span></button></div></section>
        <ServiceMenu :services-list="liveServices" @choose="chooseService"/>
        <section class="tt-container tt-advisor"><div><span class="tt-small-icon" aria-hidden="true">✳</span><h2>Not sure where to start?</h2><p>Tell us what your pair needs. Get a service suggestion before booking.</p></div><div class="tt-advisor-controls"><label for="shoe-condition">What best describes your shoes?</label><select id="shoe-condition" v-model="adviceCondition"><option value="surface">Light surface dirt</option><option value="stains">Deep dirt, stains, or odor</option><option value="yellowing">Yellowed or discolored soles</option><option value="damage">Loose soles or damage</option><option value="faded">Faded color or a new look</option></select><Button variant="outline" class="tt-button tt-secondary" :disabled="adviceBusy" @click="getAdvice('service')">{{ adviceBusy ? 'Finding guidance…' : 'Help me choose' }}</Button><div v-if="advice" class="tt-advice-result" role="status"><small>{{ advice.notice }}</small><p>{{ advice.text }}</p><Button class="tt-button" @click="chooseService(advice.serviceId, advice.serviceOptionId)">Book {{ serviceName(advice.serviceId).toLowerCase() }}</Button></div><Alert v-if="adviceError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ adviceError }}</AlertDescription></Alert></div></section>
        <section class="tt-container tt-how"><h2>From worn to worn again.</h2><ol><li><span>1</span><div><h3>Choose care or preview 3D</h3><p>Pick a service and 2-hour window, or upload 3-angle repaint photos.</p></div></li><li><span>2</span><div><h3>Verify cashless proof</h3><p>Standard services lock slots at checkout; repaint unlocks after photo review.</p></div></li><li><span>3</span><div><h3>Track &amp; claim</h3><p>Follow every step with your Ticket ID and email.</p></div></li></ol></section>
      </template>

      <section v-else-if="route === 'recolor'" class="tt-container tt-booking-page">
        <div class="tt-page-intro"><a href="#home" class="tt-back">← All services</a><h1>3-Zone Recolor Studio.</h1><p>Preview selective repainting strictly on Upper, Midsole, and BoostSole. Other parts stay locked.</p></div>
        <div class="tt-booking-grid">
          <div class="tt-booking-main">
            <label v-if="silhouettes.length > 1" style="margin-bottom: 20px">Silhouette
              <select v-model="selectedSilhouetteId"><option v-for="s in silhouettes" :key="s.id" :value="s.id">{{ s.name }}</option></select>
            </label>
            <fieldset class="tt-menu-choices">
              <legend>Choose repaint treatment</legend>
              <label v-for="option in findService('recolor').options" :key="option.id" class="tt-menu-choice">
                <input v-model="form.serviceOptionId" type="radio" name="recolorOpt" :value="option.id">
                <span>{{ option.name }}</span><strong>{{ menuRate(option) }}</strong>
              </label>
            </fieldset>
            <fieldset class="tt-menu-choices">
              <legend>Add-ons <small>(optional)</small></legend>
              <label v-for="addon in addOns" :key="addon.id" class="tt-menu-choice">
                <input v-model="form.addOnIds" type="checkbox" :value="addon.id">
                <span>{{ addon.name }}</span><strong>{{ menuRate(addon) }}</strong>
              </label>
            </fieldset>
            <div class="tt-colors">
              <h2>Allowed repaint zones</h2>
              <div class="tt-actions" style="gap: 8px; margin-bottom: 12px">
                <Button v-for="zone in ALLOWED_ZONES" :key="zone" type="button" class="tt-button" :class="selectedZone !== zone ? 'tt-secondary' : ''" :disabled="!zoneAvailability[zone]" @click="selectedZone = zone">{{ ZONE_META[zone].label }}<span v-if="!zoneAvailability[zone]"> (N/A)</span></Button>
              </div>
              <p class="tt-muted">{{ ZONE_META[selectedZone].description }}</p>
              <div class="tt-swatches">
                <button v-for="swatch in REPAINT_SWATCHES" :key="swatch.id" :style="{ '--swatch': swatch.hex }" :aria-label="`Paint ${selectedZone} ${swatch.name}`" :aria-pressed="colors[selectedZone] === swatch.hex" @click="colors = { ...colors, [selectedZone]: swatch.hex }"></button>
                <label class="tt-custom-color">Custom<input type="color" :value="colors[selectedZone] || '#F4F3F0'" aria-label="Custom zone color" @input="colors = { ...colors, [selectedZone]: $event.target.value }"></label>
              </div>
              <Button type="button" class="tt-button tt-quiet" @click="colors = {}">Reset colors</Button>
            </div>
            <Button class="tt-button" @click="go('intake')">Continue to 3-angle photo intake <span aria-hidden="true">↗</span></Button>
          </div>
          <aside class="tt-design-preview">
            <CareShoePreview ref="previewRef" :model-url="activeSilhouette.modelUrl" :mesh-map="activeSilhouette.meshMap" :default-zone-colors="activeSilhouette.defaultZoneColors" :colors="colors"/>
            <div>
              <strong>Your 3-zone color reference</strong>
              <p>Saved colors travel with your intake photos. ToeCap, Tongue, Laces, HeelPanel, SideAccents, and Outsole stay locked.</p>
              <div class="tt-saved-colors"><span v-for="(color, zone) in sanitizeZoneColors(colors)" :key="zone" :style="{ background: color }" :title="`${zone}: ${color}`"></span></div>
            </div>
          </aside>
        </div>
      </section>

      <section v-else-if="route === 'intake'" class="tt-container tt-booking-page">
        <div v-if="receipt" class="tt-receipt">
          <span class="tt-success-mark">✓</span>
          <p>Intake photos queued · No payment collected yet</p>
          <h1>Ticket {{ receipt.id }}</h1>
          <p>Staff will review your 3-angle photos and email you when payment unlocks.</p>
          <div class="tt-ticket-number">{{ receipt.id }}</div>
          <Button variant="outline" class="tt-button tt-secondary" @click="copyTicket(receipt.id)">{{ copied ? 'Ticket copied' : 'Copy ticket number' }}</Button>
          <p v-if="copyError" class="tt-error">{{ copyError }}</p>
          <Button class="tt-button" style="margin-top: 16px" @click="go(`track?ticket=${encodeURIComponent(receipt.id)}&email=${encodeURIComponent(receipt.email)}`)">Track this ticket</Button>
        </div>
        <template v-else>
          <div class="tt-page-intro"><a href="#recolor" class="tt-back">← Back to 3D Studio</a><h1>Repaint Photo Intake.</h1><p>Upload 3 angles so our team can verify paint readiness before you pay.</p></div>
          <PhotoIntakeForm
            :service-option="selectedOption"
            :add-on-ids="form.addOnIds"
            :add-ons="addOns"
            :silhouette="activeSilhouette"
            :zone-colors="colors"
            :max-date="maxDate"
            :snapshot-getter="() => previewRef?.captureSnapshot?.()"
            @back="go('recolor')"
            @submitted="onIntakeSubmitted"
          />
        </template>
      </section>

      <section v-else-if="route === 'book'" class="tt-container tt-booking-page">
        <div class="tt-page-intro"><a href="#home" class="tt-back">← All services</a><h1>Book a service.</h1><p>Choose your treatment, pick a 2-hour window, and add to cashless checkout.</p></div>
        <div class="tt-booking-grid">
          <div class="tt-booking-main">
            <h2>Select service</h2>
            <div class="tt-service-options">
              <button v-for="service in liveServices" :key="service.id" :aria-pressed="form.serviceId === service.id" class="tt-service-option" @click="selectService(service.id); if (service.requiresIntake || service.id === 'recolor') go('recolor')">
                <span class="tt-radio" aria-hidden="true"></span>
                <span><strong>{{ service.name }}</strong><small>{{ service.detail }}</small></span>
              </button>
            </div>
            <fieldset class="tt-menu-choices"><legend>Choose your treatment</legend><label v-for="option in selectedService.options" :key="option.id" class="tt-menu-choice"><input v-model="form.serviceOptionId" type="radio" name="serviceOption" :value="option.id"><span>{{ option.name }}</span><strong>{{ menuRate(option) }}</strong></label></fieldset>
            <fieldset class="tt-menu-choices"><legend>Add-ons <small>(optional)</small></legend><label v-for="addon in addOns" :key="addon.id" class="tt-menu-choice"><input v-model="form.addOnIds" type="checkbox" :value="addon.id"><span>{{ addon.name }}</span><strong>{{ menuRate(addon) }}</strong></label></fieldset>
            <div class="tt-form-grid">
              <label>Pairs<select v-model="form.pairCount"><option v-for="n in 5" :key="n" :value="n">{{ n }} {{ n === 1 ? 'pair' : 'pairs' }}</option></select></label>
              <label>Shoe description<Input v-model="form.shoeDetails" placeholder="e.g. White leather sneaker" /></label>
            </div>
            <SlotPicker
              :model-date="form.dropoffDate"
              :model-slot="form.slotId"
              :fulfillment-type="form.fulfillmentType"
              :max-date="maxDate"
              @update:model-date="form.dropoffDate = $event"
              @update:model-slot="form.slotId = $event"
              @update:fulfillment-type="form.fulfillmentType = $event"
            />
            <label>Additional notes (optional)<Textarea v-model="form.notes" rows="2" maxlength="1000" /></label>
            <Alert v-if="error" variant="destructive" class="tt-error-alert"><AlertDescription>{{ error }}</AlertDescription></Alert>
            <Button class="tt-button" style="margin-top: 20px" @click="addServiceToCart">Add service &amp; go to checkout <span aria-hidden="true">↗</span></Button>
          </div>
          <aside class="tt-booking-summary">
            <span class="tt-pill">Live slot lock at checkout</span>
            <h2>{{ selectedService.name }}</h2>
            <p>{{ selectedOption.name }} · {{ menuRate(selectedOption) }} per pair</p>
            <dl>
              <div><dt>Location</dt><dd>Take Two<br>Dasmariñas, Cavite</dd></div>
              <div><dt>Checkout</dt><dd>Cashless proof verification (DEMO)</dd></div>
            </dl>
          </aside>
        </div>
      </section>

      <StoreProducts v-else-if="route === 'products'" :products="products" :loaded="productsLoaded" :error="productError" @retry="loadProducts" @add-to-cart="addProductToCart"/>

      <section v-else-if="route === 'checkout'" class="tt-container tt-booking-page">
        <div class="tt-page-intro"><a href="#home" class="tt-back">← Continue browsing</a><h1>Cashless Checkout.</h1><p>Unified checkout splits your receipt (`TT-RCP-*`), service tickets (`TT-SVC-*`), and care product order (`TT-ORD-*`).</p></div>
        <CheckoutView
          :cart="cart"
          :services="liveServices"
          :add-ons="addOns"
          :products="products"
          :pay-ticket-id="payTicketId"
          @remove-item="removeCartItem"
          @update-qty="updateCartQty"
          @completed="onCheckoutCompleted"
          @back="(dest, tid) => go(tid ? `${dest}?ticket=${encodeURIComponent(tid)}&email=${encodeURIComponent(lookup.email)}` : dest)"
        />
      </section>

      <section v-else-if="route === 'track'" class="tt-container tt-track-page">
        <div class="tt-page-intro"><h1>Your pair. Every step.</h1><p>Track service tickets (`TT-SVC-*`), legacy tickets (`TT-*`), or care product orders (`TT-ORD-*`).</p></div>
        <div class="tt-track-grid">
          <form class="tt-panel" @submit.prevent="findTicket(false)">
            <h2>Find your ticket</h2>
            <label>Ticket number<Input name="ticket" v-model="lookup.ticket" spellcheck="false" placeholder="TT-SVC-2026-…" required maxlength="40" autocomplete="off"/></label>
            <label>Booking email<Input name="bookingEmail" v-model="lookup.email" spellcheck="false" type="email" autocomplete="email" required maxlength="254"/></label>
            <Button class="tt-button" type="submit" :disabled="trackBusy">{{ trackBusy ? 'Looking up…' : 'Track ticket' }}</Button>
            <Alert v-if="trackError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ trackError }}</AlertDescription></Alert>
          </form>
          <TrackDetails
            v-if="trackedResult"
            :result="trackedResult"
            :email="lookup.email"
            :busy="trackBusy"
            @refresh="findTicket(false)"
            @resend="findTicket(true)"
            @pay-ticket="tid => go(`checkout?payTicket=${encodeURIComponent(tid)}`)"
          />
          <div v-else class="tt-track-empty"><span aria-hidden="true">↗</span><h2>A little care.<br>A fresh start.</h2><p>Your latest status, receipt, and intake feedback will appear here.</p></div>
        </div>
      </section>

      <section v-else-if="route === 'admin'" class="tt-container tt-admin-page">
        <p v-if="!sessionReady" role="status">Checking staff session…</p>
        <form v-else-if="!user" class="tt-panel tt-login" @submit.prevent="signIn">
          <span class="tt-pill">Take Two staff &amp; owner</span>
          <h1>A little care behind the scenes.</h1>
          <p>Sign in to manage service bookings, intake reviews, payments, orders, and store settings.</p>
          <label>Email<Input v-model="login.email" type="email" autocomplete="username" required/></label>
          <label>Password<Input v-model="login.password" type="password" autocomplete="current-password" required/></label>
          <Alert v-if="staffError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ staffError }}</AlertDescription></Alert>
          <Button class="tt-button" type="submit" :disabled="staffBusy">{{ staffBusy ? 'Signing in…' : 'Sign in' }}</Button>
        </form>
        <template v-else>
          <div class="tt-section-heading">
            <div><span class="tt-pill">{{ user.role === 'owner' ? 'Owner workspace' : 'Staff workspace' }}</span><h1>Good care starts here.</h1><p>Signed in as {{ user.name }} ({{ user.role }}).</p></div>
            <Button variant="outline" class="tt-button tt-secondary" @click="signOut">Sign out</Button>
          </div>
          <div class="tt-admin-tabs" role="group" aria-label="Staff sections" style="flex-wrap: wrap">
            <Button v-for="[tabKey, label] in staffTabs" :key="tabKey" class="tt-button" :class="staffTab !== tabKey ? 'tt-secondary' : ''" :aria-pressed="staffTab === tabKey" @click="staffTab = tabKey">{{ label }}</Button>
          </div>
          <Alert v-if="staffError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ staffError }}</AlertDescription></Alert>

          <template v-if="staffTab === 'queue'">
            <div class="tt-stats"><div v-for="(label, key) in { pending: 'Awaiting confirmation', today: 'Pairs due today', inProgress: 'Received / in progress', ready: 'Ready for pickup' }" :key="key"><strong>{{ queueLoaded ? summary[key] : '—' }}</strong><span>{{ label }}</span></div></div>
            <div class="tt-queue-tools">
              <label class="tt-search">Search tickets<Input v-model="search" placeholder="Ticket, name, or email"/></label>
              <label>Show<select v-model="filter"><option value="active">Active bookings</option><option value="all">All bookings</option><option value="pending_intake_review">Pending intake review</option><option value="pending_payment_verification">Verifying payment</option><option value="pending">Pending</option><option value="in_progress">In progress</option><option value="ready_for_pickup">Ready for pickup</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label>
              <Button variant="outline" class="tt-button tt-secondary" :disabled="staffBusy" @click="loadQueue">Refresh</Button>
            </div>
            <p v-if="!staffBusy && queueLoaded && !filteredBookings.length" class="tt-empty">No bookings match this view.</p>
            <div class="tt-queue">
              <article v-for="booking in filteredBookings" :key="booking.id" class="tt-job">
                <div class="tt-job-heading"><strong>{{ booking.id }}<span v-if="booking.receiptNo"> · {{ booking.receiptNo }}</span></strong><span class="tt-pill">{{ statusLabel(booking.status) }}</span></div>
                <div class="tt-job-content">
                  <div>
                    <h2>{{ serviceName(booking.serviceId) }}</h2>
                    <p>{{ booking.shoeDetails }}</p>
                    <p v-if="booking.intakePhotos?.length" class="tt-muted" style="margin-top: 8px">
                      Intake photos:
                      <a v-for="p in booking.intakePhotos" :key="p.id" class="tt-text-link" style="margin-right: 10px" :href="`/api/care/intake.php?photoId=${p.id}`" target="_blank" rel="noopener">{{ p.angle }} (r{{ p.revision }})</a>
                    </p>
                    <div class="tt-saved-colors"><span v-for="(color, part) in booking.partColors" :key="part" :style="{ background: color }" :title="`${part}: ${color}`"></span></div>
                  </div>
                  <dl>
                    <div><dt>Customer</dt><dd>{{ booking.customerName }}<br>{{ booking.email }}<br>{{ booking.phone }}</dd></div>
                    <div><dt>Slot</dt><dd>{{ formatDate(booking.dropoffDate) }}<span v-if="booking.slotId"> · {{ booking.slotId }}</span> · {{ booking.pairCount }} pair(s)</dd></div>
                  </dl>
                </div>
                <div v-if="booking.status === 'pending_intake_review'" class="tt-job-footer" style="flex-wrap: wrap">
                  <Input v-model="reviewNotes[booking.id]" placeholder="Review or retake notes" style="max-width: 320px" />
                  <div class="tt-actions">
                    <Button class="tt-button" :disabled="staffBusy" @click="reviewIntake(booking, 'approved')">Approve for payment</Button>
                    <Button variant="outline" class="tt-button tt-secondary" :disabled="staffBusy" @click="reviewIntake(booking, 'needs_revision')">Request retake</Button>
                  </div>
                </div>
                <div v-else class="tt-job-footer">
                  <small>Email: {{ booking.emailStatus.replaceAll('_', ' ') }}</small>
                  <div class="tt-actions">
                    <Button v-for="status in (SERVICE_TRANSITIONS[booking.status] || [])" :key="status" class="tt-button" :class="['cancelled','rejected'].includes(status) ? 'tt-secondary' : ''" :disabled="staffBusy" @click="requestStatus(booking, status)">{{ statusLabel(status) }}</Button>
                  </div>
                </div>
              </article>
            </div>
          </template>

          <section v-else-if="staffTab === 'planning'" class="tt-panel tt-planning">
            <span class="tt-small-icon">✳</span>
            <h2>A clearer view of the work ahead.</h2>
            <p>Review service demand and drop-off workload. Guidance supports staff decisions; it never changes bookings automatically.</p>
            <div v-if="upcomingWorkload.length" class="tt-workload-days">
              <h3>Upcoming drop-off requests</h3>
              <dl><div v-for="day in upcomingWorkload" :key="day.date"><dt>{{ formatDate(day.date) }}</dt><dd><strong>{{ day.pairs }} {{ day.pairs === 1 ? 'pair' : 'pairs' }}</strong><span v-for="(count, service) in day.services" :key="service">{{ serviceName(service) }}: {{ count }}</span></dd></div></dl>
            </div>
            <Button class="tt-button" :disabled="adviceBusy || !queueLoaded" @click="getAdvice('workload')">{{ adviceBusy ? 'Reviewing workload…' : 'Generate workload guidance' }}</Button>
            <Alert v-if="adviceError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ adviceError }}</AlertDescription></Alert>
            <div v-if="workload" class="tt-advice-result" role="status"><small>{{ workload.notice }}</small><p>{{ workload.text }}</p></div>
          </section>

          <section v-else-if="staffTab === 'products'" class="tt-products-admin">
            <form class="tt-panel" @submit.prevent="saveProduct">
              <h2>{{ productForm.id ? 'Edit care product' : 'Add a care product' }}</h2>
              <label>Product name<Input v-model="productForm.name" required minlength="2" maxlength="120"/></label>
              <label>SKU (optional)<Input v-model="productForm.sku" maxlength="40"/></label>
              <label>Description<Textarea v-model="productForm.description" required minlength="2" maxlength="1000"/></label>
              <label>Price (PHP)<Input v-model="productForm.price" type="number" min="0" max="999999" step="0.01"/><small>Leave blank to show “Ask for price”.</small></label>
              <label>Stock quantity<Input v-model="productForm.stock" type="number" min="0" /></label>
              <label>Size / label<Input v-model="productForm.sizeLabel" maxlength="80"/></label>
              <label>Product photo <small>(PNG or JPG, max 5 MB)</small>
                <input type="file" accept="image/png,image/jpeg,.png,.jpg" @change="pickProductImage">
              </label>
              <img v-if="productImagePreview || productForm.imagePath" :src="productImagePreview || productForm.imagePath" alt="Product preview" style="width: 120px; height: 120px; object-fit: cover; border-radius: 6px; border: 1px solid var(--tt-line); margin-top: 8px">
              <label class="tt-check"><input v-model="productForm.available" type="checkbox">Show as available in store</label>
              <Alert v-if="productError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ productError }}</AlertDescription></Alert>
              <div class="tt-actions">
                <Button class="tt-button" type="submit" :disabled="staffBusy">Save product</Button>
                <Button v-if="productForm.id" variant="outline" class="tt-button tt-secondary" type="button" @click="resetProductForm">Cancel edit</Button>
              </div>
            </form>
            <div>
              <article v-for="product in products" :key="product.id" class="tt-product-row">
                <div style="display: flex; align-items: center; gap: 14px">
                  <img v-if="product.imagePath" :src="product.imagePath" :alt="product.name" style="width: 56px; height: 56px; object-fit: cover; border-radius: 6px; border: 1px solid var(--tt-line); flex-shrink: 0">
                  <div><h3>{{ product.name }}</h3><p>{{ productPrice(product.price) }} · Stock: {{ product.stock ?? 0 }} · {{ Number(product.available) ? 'Published' : 'Hidden' }}</p></div>
                </div>
                <div class="tt-actions" style="gap: 8px; flex-shrink: 0">
                  <Button variant="outline" class="tt-button tt-secondary" @click="resetProductForm(); productForm = { ...product, available: !!Number(product.available) }">Edit</Button>
                  <Button variant="outline" class="tt-button tt-secondary" :disabled="staffBusy" @click="archiveProduct(product)">Archive</Button>
                </div>
              </article>
            </div>
          </section>

          <AdminOperations v-else :tab="staffTab" :role="user.role" @services-updated="loadLiveServices"/>
        </template>
      </section>

      <section v-else class="tt-container tt-empty"><h1>This page took a wrong turn.</h1><p>Find a service or check your Take Two ticket.</p><a class="tt-text-link" href="#home">Back to Take Two</a></section>
    </main>

    <footer class="tt-footer tt-container">
      <div class="tt-footer-top">
        <a href="#home" class="tt-footer-brand"><img class="tt-footer-logo" src="/images/take-two-logo.png" alt="Take Two shoe cleaning expert, since 2019" width="88" height="88" loading="lazy"><span>Another wear starts with care.</span></a>
        <NewsletterStrip/>
        <a href="#admin">Staff workspace ↗</a>
      </div>
      <div class="tt-footer-bottom"><span>© {{ new Date().getFullYear() }} Take Two. Made for another wear.</span><details><summary>About this capstone</summary><p>{{ PROJECT_TITLE }}</p></details></div>
    </footer>
    <ConfirmModal :show="!!pendingStatusChange" :title="pendingStatusChange?.status === 'completed' ? 'Confirm shoes collected' : 'Cancel this booking?'" :message="pendingStatusChange?.status === 'completed' ? 'Check the customer’s ticket before completing collection. Completed tickets cannot be reopened.' : 'This closes the booking request and releases any held slot.'" :confirm-text="pendingStatusChange?.status === 'completed' ? 'Ticket checked, mark claimed' : 'Cancel booking'" cancel-text="Keep current status" @confirm="confirmStatus" @cancel="pendingStatusChange = null"/>
  </div>
</template>

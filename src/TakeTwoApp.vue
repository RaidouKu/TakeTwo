<script setup>
import { computed, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { Button } from './components/ui/button'
import { Input } from './components/ui/input'
import { Textarea } from './components/ui/textarea'
import { Alert, AlertDescription } from './components/ui/alert'
import CareShoePreview from './components/CareShoePreview.vue'
import ConfirmModal from './components/ConfirmModal.vue'
import ServiceMenu from './components/ServiceMenu.vue'
import StoreProducts from './components/StoreProducts.vue'
import BookingServiceDetails from './components/BookingServiceDetails.vue'
import { PARTS } from './customization.js'
import { api } from './api.js'
import { services, addOns, findService, menuRate, productPrice, PROJECT_TITLE, statusLabels, transitions, dateKey, bookingErrors, queueSummary, workloadByDate } from './take-two.js'
import './take-two.css'

const route = ref('home')
const allowedRoutes = ['home', 'book', 'recolor', 'track', 'products', 'admin']
function readRoute() {
  const hash = location.hash.replace(/^#\/?/, '') || 'home'
  route.value = allowedRoutes.includes(hash) ? hash : 'not-found'
}
function go(page) { location.hash = page }
function focusMain() { document.getElementById('main-content')?.focus() }
function serviceName(id) { return id === 'deep-cleaning' ? 'Deep cleaning' : findService(id)?.name || id }
function formatDate(value) { return new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium' }).format(new Date(value + 'T12:00:00+08:00')) }
const form = ref({ serviceId: 'cleaning', serviceOptionId: 'standard-clean', addOnIds: [], customerName: '', email: '', phone: '', shoeDetails: '', pairCount: 1, dropoffDate: '', notes: '' })
const colors = ref({})
const selectedPart = ref('upper')
const palette = ['#eef3f9', '#243d62', '#4879c4', '#8bb8c5', '#c07161', '#c3a278', '#627c69', '#262b32']
const previewColors = computed(() => Object.values(colors.value))
const step = ref(1)
const errors = ref({})
const error = ref('')
const busy = ref(false)
const receipt = ref(null)
const lookup = ref({ ticket: '', email: '' })
const tracked = ref(null)
const trackError = ref('')
const trackBusy = ref(false)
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
const summary = computed(() => queueSummary(bookings.value))
const upcomingWorkload = computed(() => workloadByDate(bookings.value))
const filteredBookings = computed(() => bookings.value.filter(b => (filter.value === 'all' || (filter.value === 'active' ? !['completed','cancelled'].includes(b.status) : b.status === filter.value)) && `${b.id} ${b.customerName} ${b.email}`.toLowerCase().includes(search.value.toLowerCase())))
const products = ref([])
const productsLoaded = ref(false)
const productError = ref('')
const productForm = ref({ name: '', description: '', price: '', available: true })
const adviceCondition = ref('surface')
const advice = ref(null)
const workload = ref(null)
const adviceBusy = ref(false)
const adviceError = ref('')
const copied = ref(false)
const copyError = ref('')
const maxDate = computed(() => { const d = new Date(); d.setUTCDate(d.getUTCDate()+90); return dateKey(d) })
const request = ref(null)
const consent = ref(false)
const selectedService = computed(() => findService(form.value.serviceId))
const selectedOption = computed(() => selectedService.value.options.find(o => o.id === form.value.serviceOptionId))
const selectedDetails = computed(() => ({ ...selectedOption.value, addOns: addOns.filter(a => form.value.addOnIds.includes(a.id)) }))
const emailMessage = booking => booking.emailStatus === 'sent' ? 'Ticket email accepted by the mail server. Check your inbox or spam folder.' : booking.emailStatus === 'not_configured' ? 'Email delivery is not set up yet. Save this ticket number for tracking and claiming.' : 'Ticket email has not been delivered. Save your ticket number; you can retry from tracking.'

function selectService(id, optionId) {
  const service = findService(id)
  form.value.serviceId = service.id
  form.value.serviceOptionId = optionId || (id === 'deep-cleaning' ? 'deep-clean' : service.options[0].id)
}
function chooseService(id, optionId) { selectService(id, optionId); step.value = 1; receipt.value = null; errors.value = {}; error.value = ''; go(id === 'recolor' ? 'recolor' : 'book') }
function continueBooking() { step.value = 2; go('book') }
function payload() { return { ...form.value, pairCount: Number(form.value.pairCount), partColors: form.value.serviceId === 'recolor' ? { ...colors.value } : {} } }
watch(form, () => { errors.value = {}; error.value = '' }, { deep: true })
function bookingRequest(data) {
  const fingerprint = JSON.stringify(data)
  if (request.value?.fingerprint === fingerprint) return request.value.id
  try { const saved = JSON.parse(sessionStorage.getItem('take-two-booking-request')); if (saved?.fingerprint === fingerprint && saved.id) { request.value = saved; return saved.id } } catch {}
  const id = crypto.randomUUID()
  request.value = { fingerprint, id }
  // Keep only the retry key and an opaque digest in storage, never contact details.
  return id
}
async function submitBooking() {
  errors.value = bookingErrors(form.value)
  if (!consent.value) errors.value.consent = 'Please acknowledge the booking and data-use notice.'
  if (Object.keys(errors.value).length) { await focusError(); return }
  busy.value = true; error.value = ''
  const data = payload()
  try {
    const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(data))))).map(v => v.toString(16).padStart(2,'0')).join('')
    const id = bookingRequest(digest)
    try { sessionStorage.setItem('take-two-booking-request', JSON.stringify(request.value)) } catch {}
    const result = await api('care/book.php', { method: 'POST', body: { ...data, requestId: id } })
    if (!result.booking?.id) throw new Error('Booking confirmation was incomplete. Retry to recover your ticket.')
    receipt.value = result.booking; lookup.value = { ticket: result.booking.id, email: result.booking.email }
    request.value = null
    try { sessionStorage.removeItem('take-two-booking-request') } catch {}
    window.scrollTo({ top: 0, behavior: 'instant' })
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function focusError() { await nextTick(); document.querySelector('[aria-invalid="true"]')?.focus() }
async function findTicket(resend = false) {
  tracked.value = null; trackError.value = ''; trackBusy.value = true
  try { const result = await api('care/lookup.php', { method: 'POST', body: { ...lookup.value, resend } }); tracked.value = result.booking }
  catch (e) { trackError.value = e.message } finally { trackBusy.value = false }
}
async function copyTicket(id) {
  try { await navigator.clipboard.writeText(id); copied.value = true; copyError.value = '' }
  catch { copyError.value = 'Copy unavailable. Select and save the ticket number above.' }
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
    if (result.user.role !== 'owner') { await api('auth/logout.php', { method: 'POST' }); throw new Error('This dashboard requires an owner account.') }
    user.value = result.user; await loadQueue(); await loadProducts()
  } catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
async function signOut() {
  staffError.value = ''
  try { await api('auth/logout.php', { method: 'POST' }); user.value = null; bookings.value = []; queueLoaded.value = false; workload.value = null; await loadProducts() }
  catch (e) { staffError.value = e.message }
}
async function changeStatus(booking, status) {
  staffBusy.value = true; staffError.value = ''
  try { const result = await api('care/queue.php', { method: 'POST', body: { id: booking.id, version: booking.version, status } }); bookings.value = bookings.value.map(b => b.id === booking.id ? result.booking : b); workload.value = null }
  catch (e) { staffError.value = e.message } finally { staffBusy.value = false }
}
function requestStatus(booking, status) {
  if (['cancelled','completed'].includes(status)) pendingStatusChange.value = { booking, status }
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
async function saveProduct() {
  staffBusy.value = true; productError.value = ''
  try { await api('care/products.php', { method: 'POST', body: productForm.value }); productForm.value = { name: '', description: '', price: '', available: true }; await loadProducts() }
  catch (e) { productError.value = e.message } finally { staffBusy.value = false }
}
async function getAdvice(kind) {
  adviceBusy.value = true; adviceError.value = ''
  try { const result = await api('care/advice.php', { method: 'POST', body: { kind, condition: adviceCondition.value } }); if (kind === 'workload') workload.value = result; else advice.value = result }
  catch (e) { adviceError.value = e.message } finally { adviceBusy.value = false }
}
watch(adviceCondition, () => { advice.value = null })
watch(route, page => {
  error.value = ''; staffError.value = ''; copied.value = false; copyError.value = ''; adviceError.value = ''
  if (page === 'recolor') { if (form.value.serviceId !== 'recolor') selectService('recolor'); receipt.value = null }
  if (page === 'products') loadProducts()
  if (page === 'admin' && user.value?.role === 'owner') { loadQueue(); loadProducts() }
  window.scrollTo({ top: 0, behavior: 'instant' })
})
onMounted(async () => {
  readRoute(); window.addEventListener('hashchange', readRoute)
  try { const session = await api('auth/session.php'); if (session.authenticated && session.user?.role === 'owner') { user.value = session.user; if (route.value === 'admin') { await loadQueue(); await loadProducts() } } } catch {} finally { sessionReady.value = true }
})
onBeforeUnmount(() => window.removeEventListener('hashchange', readRoute))
</script>

<template>
  <div class="tt-app">
    <a class="tt-skip-link" href="#main-content" @click.prevent="focusMain">Skip to main content</a>
    <div class="tt-location"><span>Good shoes deserve a second take.</span><span>Dasmariñas, Cavite · In-store drop-off & pickup</span></div>
    <header class="tt-header">
      <a class="tt-brand" href="#home" aria-label="Take Two home"><img class="tt-brand-logo" src="/images/take-two-logo.png" alt="" width="76" height="76" fetchpriority="high"><span>take two<small>Shoe care & restoration</small></span></a>
      <nav aria-label="Main navigation">
        <a href="#home" :aria-current="route === 'home' ? 'page' : undefined">Our services</a>
        <a href="#recolor" :aria-current="route === 'recolor' ? 'page' : undefined">3D recolor studio</a>
        <a href="#products" :aria-current="route === 'products' ? 'page' : undefined">Care products</a>
        <a href="#track" :aria-current="route === 'track' ? 'page' : undefined">Track your ticket</a>
      </nav>
      <Button class="tt-button tt-header-book" @click="chooseService('cleaning')">Book a service <span aria-hidden="true">↗</span></Button>
    </header>

    <main id="main-content" :key="route" class="tt-page-motion" tabindex="-1">
      <template v-if="route === 'home'">
        <section class="tt-hero tt-container">
          <div class="tt-hero-copy"><span class="tt-pill"><span class="tt-dot"></span>Your neighborhood shoe-care studio</span><h1>More life.<br>More miles.<br>Another take.</h1><p>From your everyday pair to your all-time favorites. A little care goes a long way.</p><div class="tt-actions"><Button class="tt-button" @click="chooseService('cleaning')">Find your service <span aria-hidden="true">↗</span></Button><a class="tt-text-link" href="#track">Already booked? Track your pair</a></div><div class="tt-hero-note"><span class="tt-note-icon" aria-hidden="true">✓</span><span>No account needed.<br><strong>Just your shoes. We’ll handle the care.</strong></span></div></div>
          <div class="tt-hero-stage"><div class="tt-stage-top"><span>Fresh perspective.</span><span class="tt-pill tt-pill-white">Live 3D preview</span></div><span class="tt-stage-word" aria-hidden="true">RE:NEW</span><CareShoePreview :colors="{ upper: '#e5e5e5', 'side-accents': '#404040', outsole: '#262626' }"/><div class="tt-stage-bottom"><div><strong>A second life, in your colors.</strong><p>Try a new look before the first brushstroke.</p></div><a href="#recolor" aria-label="Open 3D recolor studio">↗</a></div></div>
        </section>
        <div class="tt-service-strip"><span>Clean with care</span><span aria-hidden="true">✳</span><span>Restore your favorites</span><span aria-hidden="true">✳</span><span>Reimagine in 3D</span><span aria-hidden="true">✳</span><span>Ready for another wear</span></div>
        <section class="tt-container tt-services"><div class="tt-section-heading"><div><h2>Every pair has a next chapter.</h2><p>Choose the care your shoes need. We’ll take it from there.</p></div><span class="tt-muted">Final quote after in-store assessment</span></div><div class="tt-service-grid"><button v-for="(service, i) in services" :key="service.id" class="tt-service-card" @click="chooseService(service.id)"><span class="tt-service-art" :class="`tt-art-${service.icon}`" aria-hidden="true"><svg viewBox="0 0 100 70" fill="none"><path d="M15 40c9 0 17-3 19-20l14 8 10 12 22 7c7 2 9 10 3 12H20c-9 0-12-14-5-19Z" stroke="currentColor" stroke-width="2.3"/><path d="m39 31 12-4M44 37l13-4M49 43l12-4M14 51c25 8 43-2 73 4" stroke="currentColor" stroke-width="2.3"/><path v-if="i < 2" d="M15 11v12m-6-6h12M77 12v16m-8-8h16" stroke="currentColor" stroke-width="2"/><path v-else-if="i === 2" d="m70 12 14 14m0-14L70 26" stroke="currentColor" stroke-width="3"/><circle v-else cx="78" cy="19" r="10" fill="currentColor" opacity=".4"/></svg></span><span class="tt-service-title">{{ service.name }}<span aria-hidden="true">↗</span></span><span class="tt-service-description">{{ service.description }}</span><span class="tt-service-cta">{{ menuRate({ ...service.options[0], startsAt: true }) }} · {{ i === 3 ? 'Preview & book' : 'Explore service' }}</span></button></div></section>
        <ServiceMenu @choose="chooseService"/>
        <section class="tt-container tt-advisor"><div><span class="tt-small-icon" aria-hidden="true">✳</span><h2>Not sure where to start?</h2><p>Tell us what your pair needs. Get a service suggestion before booking.</p></div><div class="tt-advisor-controls"><label for="shoe-condition">What best describes your shoes?</label><select id="shoe-condition" v-model="adviceCondition"><option value="surface">Light surface dirt</option><option value="stains">Deep dirt, stains, or odor</option><option value="yellowing">Yellowed or discolored soles</option><option value="damage">Loose soles or damage</option><option value="faded">Faded color or a new look</option></select><Button variant="outline" class="tt-button tt-secondary" :disabled="adviceBusy" @click="getAdvice('service')">{{ adviceBusy ? 'Finding guidance…' : 'Help me choose' }}</Button><div v-if="advice" class="tt-advice-result" role="status"><small>{{ advice.notice }}</small><p>{{ advice.text }}</p><Button class="tt-button" @click="chooseService(advice.serviceId, advice.serviceOptionId)">Book {{ serviceName(advice.serviceId).toLowerCase() }}</Button></div><Alert v-if="adviceError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ adviceError }}</AlertDescription></Alert></div></section>
        <section class="tt-container tt-how"><h2>From worn to worn again.</h2><ol><li><span>1</span><div><h3>Book your care</h3><p>Choose a service and preferred drop-off date. No account needed.</p></div></li><li><span>2</span><div><h3>Drop off your pair</h3><p>Bring your ticket. We assess your shoes and confirm the quote.</p></div></li><li><span>3</span><div><h3>Pick up, step out</h3><p>Track progress with your ticket. Collect when marked ready.</p></div></li></ol></section>
      </template>

      <section v-else-if="route === 'book' || route === 'recolor'" class="tt-container tt-booking-page">
        <template v-if="receipt"><div class="tt-receipt"><span class="tt-success-mark">✓</span><p>Booking request saved</p><h1>Your pair’s next chapter starts here.</h1><p>Keep this ticket for drop-off, tracking, and claiming.</p><div class="tt-ticket-number">{{ receipt.id }}</div><Button variant="outline" class="tt-button tt-secondary" @click="copyTicket(receipt.id)">{{ copied ? 'Ticket copied' : 'Copy ticket number' }}</Button><p v-if="copyError" class="tt-error">{{ copyError }}</p><p class="tt-notice">{{ emailMessage(receipt) }}</p><dl><div><dt>Service</dt><dd>{{ serviceName(receipt.serviceId) }}</dd></div><div><dt>Preferred drop-off</dt><dd>{{ formatDate(receipt.dropoffDate) }}</dd></div><div><dt>Pairs</dt><dd>{{ receipt.pairCount }}</dd></div><div><dt>Status</dt><dd>{{ statusLabels[receipt.status] }}</dd></div></dl><BookingServiceDetails :details="receipt.serviceDetails"/><p>Schedule, final price, and completion date require staff confirmation.</p><Button class="tt-button" @click="go('track'); tracked = receipt">Track this ticket</Button></div></template>
        <template v-else><div class="tt-page-intro"><a href="#home" class="tt-back">← All services</a><h1>{{ route === 'recolor' ? 'A new take on your pair.' : 'Let’s give your shoes some care.' }}</h1><p>{{ route === 'recolor' ? 'Explore your colors in 3D. Bring your vision when you drop off.' : 'Choose your service, tell us about your pair, and get your ticket.' }}</p></div><ol class="tt-progress" aria-label="Booking progress"><li :aria-current="step === 1 ? 'step' : undefined"><span>1</span>Service & design</li><li :aria-current="step === 2 ? 'step' : undefined"><span>2</span>Drop-off details</li><li><span>3</span>Your ticket</li></ol>
        <div v-if="step === 1 || route === 'recolor'" class="tt-booking-grid"><div class="tt-booking-main"><h2>What can we help with?</h2><div class="tt-service-options"><button v-for="service in services" :key="service.id" :aria-pressed="form.serviceId === service.id" class="tt-service-option" @click="selectService(service.id); if (route === 'recolor' && service.id !== 'recolor') go('book')"><span class="tt-radio" aria-hidden="true"></span><span><strong>{{ service.name }}</strong><small>{{ service.detail }}</small></span></button></div><fieldset class="tt-menu-choices"><legend>Choose your treatment</legend><label v-for="option in selectedService.options" :key="option.id" class="tt-menu-choice"><input v-model="form.serviceOptionId" type="radio" name="serviceOption" :value="option.id"><span>{{ option.name }}</span><strong>{{ menuRate(option) }}</strong></label></fieldset>
          <fieldset class="tt-menu-choices"><legend>Add a little extra <small>(optional)</small></legend><label v-for="addon in addOns" :key="addon.id" class="tt-menu-choice"><input v-model="form.addOnIds" type="checkbox" name="addOns" :value="addon.id"><span>{{ addon.name }}</span><strong>{{ menuRate(addon) }}</strong></label><p class="tt-muted">Staff confirm suitability. Rush requests depend on capacity.</p></fieldset>
          <div v-if="form.serviceId === 'recolor'" class="tt-colors"><h2>Make it your color.</h2><label for="part-select">Shoe part</label><select id="part-select" v-model="selectedPart"><option v-for="part in PARTS" :key="part.id" :value="part.id">{{ part.label }}</option></select><div class="tt-swatches"><button v-for="color in palette" :key="color" :style="{ '--swatch': color }" :aria-label="`Paint ${selectedPart} ${color}`" :aria-pressed="colors[selectedPart] === color" @click="colors = { ...colors, [selectedPart]: color }"></button><label class="tt-custom-color">Custom<input type="color" :value="colors[selectedPart] || '#eef3f9'" aria-label="Custom part color" @input="colors = { ...colors, [selectedPart]: $event.target.value }"></label></div><Button class="tt-button tt-quiet" @click="colors = {}">Reset colors</Button><p class="tt-muted">Sample silhouette only. Your own shoe may look different. Staff confirm which materials and parts can be recolored.</p></div><Button class="tt-button" @click="continueBooking">Continue to drop-off details <span aria-hidden="true">↗</span></Button></div><aside class="tt-design-preview"><CareShoePreview :colors="colors"/><div><strong>{{ form.serviceId === 'recolor' ? 'Your recolor reference' : 'Care for the shoes you own' }}</strong><p>{{ form.serviceId === 'recolor' ? 'Saved colors will travel with your booking.' : 'This is a service appointment. Bring your own pair to the store.' }}</p><div class="tt-saved-colors"><span v-for="(color, part) in colors" :key="part" :style="{ background: color }" :title="`${part}: ${color}`"></span></div></div></aside></div>
        <form v-else class="tt-booking-grid" novalidate @submit.prevent="submitBooking"><div class="tt-booking-main"><h2>Your details. Your drop-off.</h2><p v-if="Object.keys(errors).length" class="tt-error" role="alert">Please check the highlighted fields below.</p><div class="tt-form-grid"><label>Full name<Input name="customerName" v-model="form.customerName" autocomplete="name" maxlength="120" :aria-invalid="!!errors.customerName" :aria-describedby="errors.customerName ? 'err-name' : undefined"/><small v-if="errors.customerName" id="err-name" class="tt-error">{{ errors.customerName }}</small></label><label>Email address<Input name="email" v-model="form.email" spellcheck="false" type="email" autocomplete="email" maxlength="254" :aria-invalid="!!errors.email" :aria-describedby="errors.email ? 'err-email' : undefined"/><small v-if="errors.email" id="err-email" class="tt-error">{{ errors.email }}</small></label><label>Contact number<Input name="phone" v-model="form.phone" type="tel" autocomplete="tel" maxlength="30" :aria-invalid="!!errors.phone" :aria-describedby="errors.phone ? 'err-phone' : undefined"/><small v-if="errors.phone" id="err-phone" class="tt-error">{{ errors.phone }}</small></label><label>Number of pairs<select name="pairCount" v-model="form.pairCount" :aria-invalid="!!errors.pairCount"><option v-for="n in 5" :key="n" :value="n">{{ n }} {{ n === 1 ? 'pair' : 'pairs' }}</option></select></label><label class="tt-full">Describe your shoes<Textarea name="shoeDetails" v-model="form.shoeDetails" rows="3" maxlength="500" placeholder="Color, material, and anything that needs attention" :aria-invalid="!!errors.shoeDetails" :aria-describedby="errors.shoeDetails ? 'err-shoes' : undefined"/><small v-if="errors.shoeDetails" id="err-shoes" class="tt-error">{{ errors.shoeDetails }}</small></label><label>Preferred drop-off date<Input name="dropoffDate" v-model="form.dropoffDate" type="date" :min="dateKey()" :max="maxDate" :aria-invalid="!!errors.dropoffDate" :aria-describedby="errors.dropoffDate ? 'err-date' : undefined"/><small v-if="errors.dropoffDate" id="err-date" class="tt-error">{{ errors.dropoffDate }}</small></label><p class="tt-field-note">This is when you bring your shoes in. Staff confirm availability and completion date separately.</p><label class="tt-full">Additional notes <span class="tt-muted">(optional)</span><Textarea name="notes" v-model="form.notes" rows="2" maxlength="1000" :aria-invalid="!!errors.notes" :aria-describedby="errors.notes ? 'err-notes' : undefined"/><small v-if="errors.notes" id="err-notes" class="tt-error">{{ errors.notes }}</small></label></div><label class="tt-check"><input v-model="consent" name="bookingConsent" type="checkbox" :aria-invalid="!!errors.consent" :aria-describedby="errors.consent ? 'err-consent' : undefined"><span>I understand this is a booking request. Take Two will use my contact details to manage my service and send ticket updates.</span></label><p v-if="errors.consent" id="err-consent" class="tt-error">{{ errors.consent }}</p><Alert v-if="error" variant="destructive" class="tt-error-alert"><AlertDescription>{{ error }}</AlertDescription></Alert><div class="tt-actions"><Button type="button" variant="outline" class="tt-button tt-secondary" :disabled="busy" @click="step = 1">Back</Button><Button type="submit" class="tt-button" :disabled="busy">{{ busy ? 'Saving your booking…' : 'Book service & get ticket' }}</Button></div></div><aside class="tt-booking-summary"><span class="tt-pill">Your service request</span><h2>{{ selectedService.name }}</h2><p>{{ selectedService.detail }}</p><BookingServiceDetails :details="selectedDetails"/><dl><div><dt>Location</dt><dd>Take Two<br>Dasmariñas, Cavite</dd></div><div><dt>Payment & collection</dt><dd>Arrange with staff in store</dd></div></dl><div v-if="previewColors.length" class="tt-saved-colors"><span v-for="color in previewColors" :key="color" :style="{ background: color }"></span></div><p>No account needed. Your ticket and email let you check progress.</p></aside></form></template>
      </section>

      <section v-else-if="route === 'track'" class="tt-container tt-track-page"><div class="tt-page-intro"><h1>Your pair. Every step.</h1><p>Check your service progress with the ticket number from your booking.</p></div><div class="tt-track-grid"><form class="tt-panel" @submit.prevent="findTicket(false)"><h2>Find your ticket</h2><label>Ticket number<Input name="ticket" v-model="lookup.ticket" spellcheck="false" placeholder="TT-2026-…" required maxlength="40" autocomplete="off"/></label><label>Booking email<Input name="bookingEmail" v-model="lookup.email" spellcheck="false" type="email" autocomplete="email" required maxlength="254"/></label><Button class="tt-button" type="submit" :disabled="trackBusy">{{ trackBusy ? 'Looking up your pair…' : 'Track my pair' }}</Button><p class="tt-muted">Use the same email you entered when booking. No account required.</p><Alert v-if="trackError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ trackError }}</AlertDescription></Alert></form><article v-if="tracked" class="tt-panel tt-tracked" aria-live="polite"><div class="tt-ticket-top"><span class="tt-pill">{{ statusLabels[tracked.status] }}</span><strong>{{ tracked.id }}</strong></div><h2>{{ serviceName(tracked.serviceId) }}</h2><p>{{ tracked.shoeDetails }}</p><BookingServiceDetails :details="tracked.serviceDetails"/><ol v-if="tracked.status !== 'cancelled'" class="tt-timeline"><li v-for="(label, state) in Object.fromEntries(Object.entries(statusLabels).filter(([k]) => k !== 'cancelled'))" :key="state" :class="{ 'tt-done': Object.keys(statusLabels).indexOf(state) <= Object.keys(statusLabels).indexOf(tracked.status) }">{{ label }}</li></ol><p v-else class="tt-notice">This booking was cancelled. Contact the store before bringing your shoes.</p><dl><div><dt>Preferred drop-off</dt><dd>{{ formatDate(tracked.dropoffDate) }}</dd></div><div><dt>Store</dt><dd>Take Two, Dasmariñas, Cavite</dd></div><div><dt>Pairs</dt><dd>{{ tracked.pairCount }}</dd></div></dl><p v-if="tracked.status === 'ready'" class="tt-notice">Your shoes are ready. Present this ticket when claiming in store.</p><p>{{ emailMessage(tracked) }}</p><Button variant="outline" class="tt-button tt-secondary" :disabled="trackBusy" @click="findTicket(true)">Resend ticket email</Button></article><div v-else class="tt-track-empty"><span aria-hidden="true">↗</span><h2>A little care.<br>A fresh start.</h2><p>Your latest service status will appear here.</p></div></div></section>

      <StoreProducts v-else-if="route === 'products'" :products="products" :loaded="productsLoaded" :error="productError" @retry="loadProducts"/>

      <section v-else-if="route === 'admin'" class="tt-container tt-admin-page"><p v-if="!sessionReady" role="status">Checking staff session…</p><form v-else-if="!user" class="tt-panel tt-login" @submit.prevent="signIn"><span class="tt-pill">Take Two staff</span><h1>A little care behind the scenes.</h1><p>Sign in to manage service bookings and the product shelf.</p><label>Staff email<Input v-model="login.email" type="email" autocomplete="username" required/></label><label>Password<Input v-model="login.password" type="password" autocomplete="current-password" required/></label><Alert v-if="staffError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ staffError }}</AlertDescription></Alert><Button class="tt-button" type="submit" :disabled="staffBusy">{{ staffBusy ? 'Signing in…' : 'Sign in' }}</Button></form><template v-else><div class="tt-section-heading"><div><span class="tt-pill">Staff workspace</span><h1>Good care starts here.</h1><p>Manage requests, follow every pair, and plan the work ahead.</p></div><Button variant="outline" class="tt-button tt-secondary" @click="signOut">Sign out</Button></div><div class="tt-admin-tabs" role="group" aria-label="Staff sections"><Button v-for="tab in ['queue','planning','products']" :key="tab" class="tt-button" :class="staffTab !== tab ? 'tt-secondary' : ''" :aria-pressed="staffTab === tab" @click="staffTab = tab">{{ { queue: 'Service queue', planning: 'Decision support', products: 'Product shelf' }[tab] }}</Button></div><Alert v-if="staffError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ staffError }}</AlertDescription></Alert>
      <template v-if="staffTab === 'queue'"><div class="tt-stats"><div v-for="(label, key) in { pending: 'Awaiting confirmation', today: 'Pairs due for drop-off today', inProgress: 'Received / in progress', ready: 'Ready for pickup' }" :key="key"><strong>{{ queueLoaded ? summary[key] : '—' }}</strong><span>{{ label }}</span></div></div><div class="tt-queue-tools"><label class="tt-search">Search tickets<Input v-model="search" placeholder="Ticket, name, or email"/></label><label>Show<select v-model="filter"><option value="active">Active bookings</option><option value="all">All bookings</option><option v-for="(label, state) in statusLabels" :key="state" :value="state">{{ label }}</option></select></label><Button variant="outline" class="tt-button tt-secondary" :disabled="staffBusy" @click="loadQueue">Refresh queue</Button></div><p v-if="staffBusy" role="status">Updating service queue…</p><p v-else-if="queueLoaded && !filteredBookings.length" class="tt-empty">No bookings match this view.</p><div class="tt-queue"><article v-for="booking in filteredBookings" :key="booking.id" class="tt-job"><div class="tt-job-heading"><strong>{{ booking.id }}</strong><span class="tt-pill">{{ statusLabels[booking.status] }}</span></div><div class="tt-job-content"><div><h2>{{ serviceName(booking.serviceId) }}</h2><p>{{ booking.shoeDetails }}</p><BookingServiceDetails :details="booking.serviceDetails"/><p v-if="booking.notes"><strong>Notes:</strong> {{ booking.notes }}</p><div class="tt-saved-colors"><span v-for="(color, part) in booking.partColors" :key="part" :style="{ background: color }" :title="`${part}: ${color}`"></span></div><ul v-if="Object.keys(booking.partColors).length" class="tt-color-list"><li v-for="(color, part) in booking.partColors" :key="part">{{ PARTS.find(p => p.id === part)?.label || part }}: {{ color }}</li></ul></div><dl><div><dt>Customer</dt><dd>{{ booking.customerName }}<br>{{ booking.email }}<br>{{ booking.phone }}</dd></div><div><dt>Preferred drop-off</dt><dd>{{ formatDate(booking.dropoffDate) }} · {{ booking.pairCount }} {{ booking.pairCount === 1 ? 'pair' : 'pairs' }}</dd></div></dl></div><div class="tt-job-footer"><small>Email: {{ booking.emailStatus.replaceAll('_', ' ') }}</small><div class="tt-actions"><Button v-for="status in transitions[booking.status] || []" :key="status" class="tt-button" :class="status === 'cancelled' ? 'tt-secondary' : ''" :disabled="staffBusy" @click="requestStatus(booking, status)">{{ { confirmed: 'Confirm drop-off', received: 'Mark shoes received', in_progress: 'Start service', ready: 'Mark ready for pickup', completed: 'Confirm ticket & mark claimed', cancelled: 'Cancel booking' }[status] }}</Button></div></div><p v-if="booking.status === 'ready'" class="tt-muted">Verify the customer’s ticket before marking claimed.</p></article></div></template>
      <section v-else-if="staffTab === 'planning'" class="tt-panel tt-planning"><span class="tt-small-icon">✳</span><h2>A clearer view of the work ahead.</h2><p>Review service demand and drop-off workload. Guidance supports staff decisions; it never changes bookings automatically.</p><div v-if="upcomingWorkload.length" class="tt-workload-days"><h3>Upcoming drop-off requests</h3><dl><div v-for="day in upcomingWorkload" :key="day.date"><dt>{{ formatDate(day.date) }}</dt><dd><strong>{{ day.pairs }} {{ day.pairs === 1 ? 'pair' : 'pairs' }}</strong><span v-for="(count, service) in day.services" :key="service">{{ serviceName(service) }}: {{ count }}</span></dd></div></dl><p class="tt-muted">Includes pending and active requests. Pair counts do not represent confirmed daily treatment capacity.</p></div><p v-else class="tt-notice">No upcoming active drop-offs. Check the queue for older jobs still in progress.</p><Button class="tt-button" :disabled="adviceBusy || !queueLoaded" @click="getAdvice('workload')">{{ adviceBusy ? 'Reviewing workload…' : 'Generate workload guidance' }}</Button><Alert v-if="adviceError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ adviceError }}</AlertDescription></Alert><div v-if="workload" class="tt-advice-result" role="status"><small>{{ workload.notice }}</small><p>{{ workload.text }}</p></div><p class="tt-muted">Only aggregate dates, service types, and pair counts are shared with the AI provider. Forecasting accuracy requires actual staffing and completed-job duration data.</p></section>
      <section v-else class="tt-products-admin"><p class="tt-catalog-note">Client product ranges are saved as hidden drafts. Confirm each price and availability, then check “Show as available in store” to publish. Unavailable products stay off the public shelf.</p><form class="tt-panel" @submit.prevent="saveProduct"><h2>{{ productForm.id ? 'Edit care product' : 'Add a care product' }}</h2><label>Product name<Input v-model="productForm.name" required minlength="2" maxlength="120"/></label><label>Description<Textarea v-model="productForm.description" required minlength="2" maxlength="1000"/></label><label>Price (PHP)<Input v-model="productForm.price" type="number" min="0" max="999999" step="0.01" aria-describedby="product-price-help"/><small id="product-price-help">Leave blank to show “Ask for price”.</small></label><label class="tt-check"><input v-model="productForm.available" type="checkbox">Show as available in store</label><Alert v-if="productError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ productError }}</AlertDescription></Alert><div class="tt-actions"><Button class="tt-button" type="submit" :disabled="staffBusy">{{ staffBusy ? 'Saving product…' : 'Save product' }}</Button><Button v-if="productForm.id" variant="outline" class="tt-button tt-secondary" type="button" :disabled="staffBusy" @click="productForm = { name: '', description: '', price: '', available: true }">Cancel edit</Button></div></form><div><p v-if="!productsLoaded && !productError" role="status">Loading product shelf…</p><p v-else-if="productsLoaded && !products.length">No products added yet.</p><article v-for="product in products" :key="product.id" class="tt-product-row"><div><h3>{{ product.name }}</h3><p>{{ productPrice(product.price) }} · {{ Number(product.available) ? 'Available / published' : 'Unavailable / hidden' }}</p></div><Button variant="outline" class="tt-button tt-secondary" @click="productForm = { ...product, available: !!Number(product.available) }">Edit</Button></article></div></section></template></section>

      <section v-else class="tt-container tt-empty"><h1>This page took a wrong turn.</h1><p>Find a service or check your Take Two ticket.</p><a class="tt-text-link" href="#home">Back to Take Two</a></section>
    </main>
    <footer class="tt-footer tt-container"><div class="tt-footer-top"><a href="#home" class="tt-footer-brand"><img class="tt-footer-logo" src="/images/take-two-logo.png" alt="Take Two shoe cleaning expert, since 2019" width="88" height="88" loading="lazy"><span>Another wear starts with care.</span></a><p>Shoe cleaning, repair & recolor.<br>Dasmariñas, Cavite</p><a href="#admin">Staff workspace ↗</a></div><div class="tt-footer-bottom"><span>© {{ new Date().getFullYear() }} Take Two. Made for another wear.</span><details><summary>About this capstone</summary><p>{{ PROJECT_TITLE }}</p></details></div></footer>
    <ConfirmModal :show="!!pendingStatusChange" :title="pendingStatusChange?.status === 'completed' ? 'Confirm shoes collected' : 'Cancel this booking?'" :message="pendingStatusChange?.status === 'completed' ? 'Check the customer’s ticket before completing collection. Completed tickets cannot be reopened.' : 'This closes the booking request. A cancelled ticket cannot be reopened.'" :confirm-text="pendingStatusChange?.status === 'completed' ? 'Ticket checked, mark claimed' : 'Cancel booking'" cancel-text="Keep current status" @confirm="confirmStatus" @cancel="pendingStatusChange = null"/>
  </div>
</template>

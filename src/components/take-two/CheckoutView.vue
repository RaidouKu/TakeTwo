<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { Alert, AlertDescription } from '../ui/alert'
import { api } from '../../api.js'
import { calculateCartTotals, formatPhp, validateCheckoutClient } from '../../take-two-flows.js'

const props = defineProps({
  cart: { type: Array, default: () => [] },
  services: { type: Array, default: () => [] },
  addOns: { type: Array, default: () => [] },
  products: { type: Array, default: () => [] },
  payTicketId: { type: String, default: '' },
})
const emit = defineEmits(['remove-item', 'update-qty', 'completed', 'back'])

const channels = ref([])
const payTicketBooking = ref(null)
const payTicketError = ref('')
const promoInput = ref('')
const appliedPromo = ref(null)
const promoMsg = ref('')
const promoBusy = ref(false)
const proofFile = ref(null)
const errors = ref({})
const submitError = ref('')
const busy = ref(false)
const receipt = ref(null)
const retryKey = ref(crypto.randomUUID())

const form = reactive({
  customerName: '',
  email: '',
  phone: '',
  channelId: '',
  referenceRaw: '',
})

async function loadChannels() {
  try {
    const res = await api('care/settings.php')
    channels.value = (res.settings?.paymentChannels || []).filter((c) => c.isActive !== false)
    if (!form.channelId && channels.value.length) form.channelId = channels.value[0].id
  } catch (e) {
    submitError.value = e.message
  }
}

async function loadPayTicket() {
  payTicketBooking.value = null
  payTicketError.value = ''
  if (!props.payTicketId) return
  try {
    const res = await api(`care/checkout.php?payTicket=${encodeURIComponent(props.payTicketId)}`)
    payTicketBooking.value = res.booking
    form.customerName = res.booking.customerName || ''
    form.email = res.booking.email || ''
    form.phone = res.booking.phone || ''
  } catch (e) {
    payTicketError.value = e.message
  }
}

const activeChannel = computed(() => channels.value.find((c) => c.id === form.channelId) || null)

const effectiveItems = computed(() => {
  if (props.payTicketId && payTicketBooking.value) {
    return [{ type: 'service', payTicketId: payTicketBooking.value.id }]
  }
  return props.cart
})

const totals = computed(() => {
  if (props.payTicketId && payTicketBooking.value) {
    const sub = Number(payTicketBooking.value.totalPhp || 0)
    const disc = Number(appliedPromo.value?.discountPhp || 0)
    return { servicesSubtotal: sub, productsSubtotal: 0, subtotalPhp: sub, discountPhp: disc, totalPhp: Math.max(0, sub - disc) }
  }
  return calculateCartTotals(props.cart, {
    services: props.services,
    addOns: props.addOns,
    products: props.products,
    discountPhp: appliedPromo.value?.discountPhp || 0,
  })
})

function itemLabel(item) {
  if (item.type === 'service') {
    const svc = props.services.find((s) => s.id === item.serviceId)
    const opt = svc?.options?.find((o) => o.id === item.serviceOptionId)
    return `${svc?.name || item.serviceId} — ${opt?.name || item.serviceOptionId} (${item.pairCount || 1} pair)`
  }
  const prod = props.products.find((p) => Number(p.id) === Number(item.productId))
  return `${prod?.name || 'Product'} × ${item.qty}`
}

function itemPrice(item) {
  if (item.type === 'service') {
    const svc = props.services.find((s) => s.id === item.serviceId)
    const opt = svc?.options?.find((o) => o.id === item.serviceOptionId)
    const extras = (item.addOnIds || []).reduce((s, id) => s + Number(props.addOns.find((a) => a.id === id)?.price || 0), 0)
    return (Number(opt?.price || 0) + extras) * Number(item.pairCount || 1)
  }
  const prod = props.products.find((p) => Number(p.id) === Number(item.productId))
  return Number(prod?.price || 0) * Number(item.qty || 1)
}

async function applyPromo() {
  promoMsg.value = ''
  appliedPromo.value = null
  if (!promoInput.value.trim()) return
  promoBusy.value = true
  try {
    const res = await api('care/promos.php', {
      method: 'POST',
      body: { action: 'evaluate', code: promoInput.value.trim(), cartItems: effectiveItems.value },
    })
    if (res.valid) {
      appliedPromo.value = res
      promoMsg.value = `Applied: ${res.appliedLabel}`
    } else {
      promoMsg.value = res.reason || 'Promo code could not be applied.'
    }
  } catch (e) {
    promoMsg.value = e.message
  } finally {
    promoBusy.value = false
  }
}

async function submitCheckout() {
  errors.value = validateCheckoutClient(form, proofFile.value)
  if (!effectiveItems.value.length) submitError.value = 'Your cart is empty.'
  if (Object.keys(errors.value).length || !effectiveItems.value.length) return

  busy.value = true
  submitError.value = ''
  try {
    const payload = {
      requestId: retryKey.value,
      customerName: form.customerName.trim(),
      email: form.email.trim(),
      phone: form.phone.trim(),
      channelId: form.channelId,
      referenceRaw: form.referenceRaw.trim(),
      promoCode: appliedPromo.value?.code || '',
      ...(props.payTicketId ? { payTicketId: props.payTicketId } : { items: props.cart }),
    }
    const fd = new FormData()
    fd.append('payload', JSON.stringify(payload))
    fd.append('proof', proofFile.value)
    const res = await api('care/checkout.php', { method: 'POST', body: fd })
    receipt.value = res.receipt
    retryKey.value = crypto.randomUUID()
    emit('completed', { ...res.receipt, email: form.email.trim() })
  } catch (e) {
    submitError.value = e.message
  } finally {
    busy.value = false
  }
}

watch(() => props.payTicketId, loadPayTicket, { immediate: true })
onMounted(loadChannels)
</script>

<template>
  <div v-if="receipt" class="tt-receipt">
    <span class="tt-success-mark">✓</span>
    <p>Checkout logged · Pending payment verification</p>
    <h1>Receipt {{ receipt.receiptNo }}</h1>
    <p>Your linked tracking tickets have been generated below.</p>
    <div class="tt-ticket-number">{{ receipt.ticketIds.join(' · ') }}</div>
    <dl>
      <div><dt>Channel</dt><dd>{{ receipt.channelLabel }}</dd></div>
      <div><dt>Reference</dt><dd>{{ receipt.referenceRaw }}</dd></div>
      <div><dt>Subtotal</dt><dd>{{ formatPhp(receipt.subtotalPhp) }}</dd></div>
      <div v-if="receipt.discountPhp > 0"><dt>Discount ({{ receipt.promoCode }})</dt><dd>-{{ formatPhp(receipt.discountPhp) }}</dd></div>
      <div><dt>Total</dt><dd><strong>{{ formatPhp(receipt.totalPhp) }}</strong></dd></div>
    </dl>
    <p class="tt-notice">Save your Ticket ID(s) and email to track progress or resubmit payment proof if requested.</p>
    <Button class="tt-button" @click="emit('back', 'track', receipt.ticketIds[0])">Track my ticket</Button>
  </div>

  <div v-else>
    <Alert v-if="payTicketError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ payTicketError }}</AlertDescription></Alert>
    <div v-else-if="!effectiveItems.length" class="tt-empty">
      <h2>Your cart is empty.</h2>
      <p>Book a service or add priced shoe-care products to proceed to cashless checkout.</p>
      <div class="tt-actions" style="justify-content: center">
        <Button class="tt-button" @click="emit('back', 'book')">Book a service</Button>
        <Button variant="outline" class="tt-button tt-secondary" @click="emit('back', 'products')">Browse products</Button>
      </div>
    </div>

    <form v-else class="tt-booking-grid" novalidate @submit.prevent="submitCheckout">
      <div class="tt-booking-main">
        <h2>Customer &amp; Cashless Payment Details</h2>
        <div v-if="payTicketId && payTicketBooking" class="tt-notice" style="margin-bottom: 20px">
          Paying approved repaint ticket <strong>{{ payTicketBooking.id }}</strong> ({{ payTicketBooking.dropoffDate }} · {{ payTicketBooking.slotId }}).
        </div>

        <div class="tt-form-grid">
          <label>Full name<Input v-model="form.customerName" autocomplete="name" :aria-invalid="!!errors.customerName" /><small v-if="errors.customerName" class="tt-error">{{ errors.customerName }}</small></label>
          <label>Email address<Input v-model="form.email" type="email" autocomplete="email" :aria-invalid="!!errors.email" /><small v-if="errors.email" class="tt-error">{{ errors.email }}</small></label>
          <label class="tt-full">Contact number<Input v-model="form.phone" type="tel" autocomplete="tel" :aria-invalid="!!errors.phone" /><small v-if="errors.phone" class="tt-error">{{ errors.phone }}</small></label>
        </div>

        <fieldset class="tt-menu-choices">
          <legend>Cashless channel (DEMO)</legend>
          <div class="tt-service-options">
            <button
              v-for="ch in channels"
              :key="ch.id"
              type="button"
              class="tt-service-option"
              :aria-pressed="form.channelId === ch.id"
              @click="form.channelId = ch.id"
            >
              <span class="tt-radio" aria-hidden="true"></span>
              <span>
                <strong>{{ ch.label }}</strong>
                <small>{{ ch.accountName }} · {{ ch.accountNumber }}</small>
              </span>
            </button>
          </div>
          <p v-if="activeChannel" class="tt-notice">{{ activeChannel.instructions }}</p>
        </fieldset>

        <div class="tt-form-grid">
          <label>Reference number<Input v-model="form.referenceRaw" placeholder="e.g. GC-2026-1001" :aria-invalid="!!errors.referenceRaw" /><small v-if="errors.referenceRaw" class="tt-error">{{ errors.referenceRaw }}</small></label>
          <label>
            Upload proof screenshot
            <input type="file" accept="image/jpeg,image/png,image/webp" @change="proofFile = $event.target.files?.[0] || null">
            <small v-if="proofFile" class="tt-muted">{{ proofFile.name }}</small>
            <small v-if="errors.proof" class="tt-error">{{ errors.proof }}</small>
          </label>
        </div>

        <Alert v-if="submitError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ submitError }}</AlertDescription></Alert>
        <div class="tt-actions" style="margin-top: 24px">
          <Button type="button" variant="outline" class="tt-button tt-secondary" @click="emit('back', 'products')">Continue browsing</Button>
          <Button type="submit" class="tt-button" :disabled="busy">{{ busy ? 'Submitting checkout…' : `Submit checkout · ${formatPhp(totals.totalPhp)}` }}</Button>
        </div>
      </div>

      <aside class="tt-booking-summary">
        <span class="tt-pill">Order summary</span>
        <dl v-if="payTicketId && payTicketBooking">
          <div><dt>{{ payTicketBooking.id }} (Repaint)</dt><dd>{{ formatPhp(payTicketBooking.totalPhp || 0) }}</dd></div>
        </dl>
        <dl v-else>
          <div v-for="(item, idx) in cart" :key="idx">
            <dt>
              {{ itemLabel(item) }}
              <button type="button" class="tt-text-link" style="display: block; margin-top: 4px" @click="emit('remove-item', idx)">Remove</button>
            </dt>
            <dd>
              {{ formatPhp(itemPrice(item)) }}
              <div v-if="item.type === 'product'" style="margin-top: 4px">
                <button type="button" class="tt-text-link" @click="emit('update-qty', idx, item.qty - 1)">−</button>
                <span style="margin-inline: 8px">{{ item.qty }}</span>
                <button type="button" class="tt-text-link" @click="emit('update-qty', idx, item.qty + 1)">+</button>
              </div>
            </dd>
          </div>
        </dl>

        <div style="display: flex; gap: 8px; margin-bottom: 12px">
          <Input v-model="promoInput" placeholder="Promo code" aria-label="Promo code" />
          <Button type="button" variant="outline" class="tt-button tt-secondary" :disabled="promoBusy" @click="applyPromo">Apply</Button>
        </div>
        <p v-if="promoMsg" class="tt-muted" style="margin-bottom: 12px">{{ promoMsg }}</p>

        <dl>
          <div><dt>Subtotal</dt><dd>{{ formatPhp(totals.subtotalPhp) }}</dd></div>
          <div v-if="totals.discountPhp > 0"><dt>Promo discount</dt><dd>-{{ formatPhp(totals.discountPhp) }}</dd></div>
          <div><dt><strong>Total</strong></dt><dd><strong>{{ formatPhp(totals.totalPhp) }}</strong></dd></div>
        </dl>
      </aside>
    </form>
  </div>
</template>

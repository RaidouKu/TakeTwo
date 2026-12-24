<script setup>
import { reactive, ref } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { Textarea } from '../ui/textarea'
import { Alert, AlertDescription } from '../ui/alert'
import BookingServiceDetails from '../BookingServiceDetails.vue'
import { api } from '../../api.js'
import { statusLabel } from '../../take-two-state.js'
import { formatPhp, REQUIRED_INTAKE_ANGLES, OPTIONAL_INTAKE_ANGLES } from '../../take-two-flows.js'

const props = defineProps({
  result: { type: Object, required: true },
  email: { type: String, required: true },
  busy: Boolean,
})
const emit = defineEmits(['refresh', 'resend', 'pay-ticket'])

const retakeFiles = reactive({ side: null, top: null, midsole: null, detail: null })
const retakeNote = ref('')
const resubRef = ref('')
const resubFile = ref(null)
const actionBusy = ref(false)
const actionMsg = ref('')
const actionErr = ref('')

function formatDate(v) {
  if (!v) return '—'
  return new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium' }).format(new Date(v.length === 10 ? v + 'T12:00:00+08:00' : v))
}

async function submitRetake() {
  const fd = new FormData()
  fd.append('action', 'resubmit')
  fd.append('ticketId', props.result.booking.id)
  fd.append('email', props.email)
  fd.append('notes', retakeNote.value.trim())
  let count = 0
  for (const angle of [...REQUIRED_INTAKE_ANGLES, ...OPTIONAL_INTAKE_ANGLES]) {
    if (retakeFiles[angle.id]) { fd.append(angle.id, retakeFiles[angle.id]); count++ }
  }
  if (!count) { actionErr.value = 'Select at least one updated photo.'; return }
  actionBusy.value = true; actionErr.value = ''; actionMsg.value = ''
  try {
    await api('care/intake.php', { method: 'POST', body: fd })
    actionMsg.value = 'Updated photos uploaded for re-review.'
    emit('refresh')
  } catch (e) { actionErr.value = e.message } finally { actionBusy.value = false }
}

async function resubmitPayment() {
  if (!resubRef.value.trim() || !resubFile.value) { actionErr.value = 'Enter a reference number and upload a clearer screenshot.'; return }
  const fd = new FormData()
  fd.append('action', 'resubmit')
  fd.append('receiptNo', props.result.receipt.receiptNo)
  fd.append('email', props.email)
  fd.append('referenceRaw', resubRef.value.trim())
  fd.append('proof', resubFile.value)
  actionBusy.value = true; actionErr.value = ''; actionMsg.value = ''
  try {
    await api('care/payments.php', { method: 'POST', body: fd })
    actionMsg.value = 'Payment proof resubmitted for verification.'
    emit('refresh')
  } catch (e) { actionErr.value = e.message } finally { actionBusy.value = false }
}
</script>

<template>
  <article class="tt-panel tt-tracked" aria-live="polite">
    <template v-if="result.trackType === 'order'">
      <div class="tt-ticket-top">
        <span class="tt-pill">{{ statusLabel(result.order.status) }}</span>
        <strong>{{ result.order.id }}</strong>
      </div>
      <h2>Retail Care Order</h2>
      <dl>
        <div v-for="(item, idx) in result.order.items" :key="idx">
          <dt>{{ item.name }} × {{ item.qty }}</dt>
          <dd>{{ formatPhp(item.unitPricePhp * item.qty) }}</dd>
        </div>
        <div><dt>Total</dt><dd><strong>{{ formatPhp(result.order.totalPhp) }}</strong></dd></div>
      </dl>
      <ol class="tt-timeline">
        <li v-for="(entry, i) in result.order.history" :key="i" class="tt-done">
          <strong>{{ statusLabel(entry.status) }}</strong> — {{ entry.note }}
        </li>
      </ol>
    </template>

    <template v-else>
      <div class="tt-ticket-top">
        <span class="tt-pill">{{ statusLabel(result.booking.status) }}</span>
        <strong>{{ result.booking.id }}</strong>
      </div>
      <h2>{{ result.booking.serviceId }}</h2>
      <p>{{ result.booking.shoeDetails }}</p>
      <BookingServiceDetails :details="result.booking.serviceDetails" />
      <p v-if="result.booking.reviewNotes" class="tt-notice"><strong>Staff note:</strong> {{ result.booking.reviewNotes }}</p>
      <dl>
        <div><dt>Preferred date</dt><dd>{{ formatDate(result.booking.dropoffDate) }}<span v-if="result.booking.slotId"> · {{ result.booking.slotId }}</span></dd></div>
        <div><dt>Fulfillment</dt><dd>{{ result.booking.fulfillmentType === 'pickup' ? 'Store pickup' : 'Drop-off' }}</dd></div>
        <div><dt>Pairs</dt><dd>{{ result.booking.pairCount }}</dd></div>
      </dl>

      <div v-if="result.booking.status === 'approved_for_payment'" class="tt-notice" style="margin-bottom: 16px">
        <p style="margin-bottom: 10px">Your repaint photos were approved! Proceed to cashless checkout to lock your preferred slot.</p>
        <Button class="tt-button" @click="emit('pay-ticket', result.booking.id)">Proceed to checkout</Button>
      </div>

      <div v-if="result.booking.status === 'needs_revision'" class="tt-panel" style="margin-block: 16px">
        <h3>Upload updated shoe photos</h3>
        <div class="tt-form-grid" style="margin-top: 12px">
          <label v-for="angle in [...REQUIRED_INTAKE_ANGLES, ...OPTIONAL_INTAKE_ANGLES]" :key="angle.id">
            {{ angle.label }}
            <input type="file" accept="image/jpeg,image/png,image/webp" @change="retakeFiles[angle.id] = $event.target.files?.[0] || null">
          </label>
        </div>
        <label>Notes<Textarea v-model="retakeNote" rows="2" /></label>
        <Button class="tt-button" :disabled="actionBusy" @click="submitRetake">{{ actionBusy ? 'Uploading…' : 'Resubmit photos' }}</Button>
      </div>

      <ol v-if="result.booking.history?.length" class="tt-timeline">
        <li v-for="(entry, i) in result.booking.history" :key="i" class="tt-done">
          <strong>{{ statusLabel(entry.status) }}</strong> — {{ entry.note }}
        </li>
      </ol>
      <Button variant="outline" class="tt-button tt-secondary" :disabled="busy" @click="emit('resend')">Resend ticket email</Button>
    </template>

    <div v-if="result.receipt" class="tt-notice" style="margin-top: 20px">
      <strong>Receipt {{ result.receipt.receiptNo }}</strong> · {{ statusLabel(result.receipt.status) }} · {{ result.receipt.channelLabel }} (Ref: {{ result.receipt.referenceRaw }}) · {{ formatPhp(result.receipt.totalPhp) }}
      <p v-if="result.receipt.status === 'rejected'" style="margin-top: 8px"><strong>Rejection reason:</strong> {{ result.receipt.rejectionReason }}</p>
      <div v-if="result.receipt.status === 'rejected'" style="margin-top: 12px; display: grid; gap: 10px">
        <Input v-model="resubRef" placeholder="New or corrected reference #" />
        <input type="file" accept="image/jpeg,image/png,image/webp" @change="resubFile = $event.target.files?.[0] || null">
        <Button class="tt-button" :disabled="actionBusy" @click="resubmitPayment">Resubmit payment proof</Button>
      </div>
    </div>

    <Alert v-if="actionErr" variant="destructive" class="tt-error-alert"><AlertDescription>{{ actionErr }}</AlertDescription></Alert>
    <p v-if="actionMsg" class="tt-notice" style="margin-top: 12px">{{ actionMsg }}</p>
  </article>
</template>

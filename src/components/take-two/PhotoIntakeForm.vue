<script setup>
import { reactive, ref } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { Textarea } from '../ui/textarea'
import { Alert, AlertDescription } from '../ui/alert'
import SlotPicker from './SlotPicker.vue'
import { api } from '../../api.js'
import { REQUIRED_INTAKE_ANGLES, OPTIONAL_INTAKE_ANGLES, validateIntakeClient, formatPhp } from '../../take-two-flows.js'
import { sanitizeZoneColors } from '../../take-two-zones.js'

const props = defineProps({
  serviceOption: { type: Object, required: true },
  addOnIds: { type: Array, default: () => [] },
  addOns: { type: Array, default: () => [] },
  silhouette: { type: Object, default: null },
  zoneColors: { type: Object, default: () => ({}) },
  maxDate: { type: String, required: true },
  snapshotGetter: { type: Function, default: null },
})
const emit = defineEmits(['submitted', 'back'])

const form = reactive({
  customerName: '',
  email: '',
  phone: '',
  shoeDetails: '',
  pairCount: 1,
  fulfillmentType: 'dropoff',
  slotDate: '',
  slotId: '',
  notes: '',
})
const photos = reactive({ side: null, top: null, midsole: null, detail: null })
const errors = ref({})
const submitError = ref('')
const busy = ref(false)
const consent = ref(false)

function pickFile(angleId, event) {
  const file = event.target.files?.[0] || null
  photos[angleId] = file
  errors.value = { ...errors.value, photos: '' }
}

function estimateTotal() {
  const extras = props.addOns.filter((a) => props.addOnIds.includes(a.id)).reduce((s, a) => s + Number(a.price || 0), 0)
  return (Number(props.serviceOption?.price || 0) + extras) * Number(form.pairCount || 1)
}

async function submit() {
  errors.value = validateIntakeClient(form, photos)
  if (!consent.value) errors.value.consent = 'Please confirm you understand no payment is collected until photo review passes.'
  if (Object.keys(errors.value).length) return

  busy.value = true
  submitError.value = ''
  try {
    const fd = new FormData()
    fd.append('action', 'submit')
    fd.append('customerName', form.customerName.trim())
    fd.append('email', form.email.trim())
    fd.append('phone', form.phone.trim())
    fd.append('shoeDetails', form.shoeDetails.trim())
    fd.append('pairCount', String(form.pairCount))
    fd.append('fulfillmentType', form.fulfillmentType)
    fd.append('slotDate', form.slotDate)
    fd.append('slotId', form.slotId)
    fd.append('notes', form.notes.trim())
    fd.append('serviceOptionId', props.serviceOption.id)
    fd.append('addOnIds', JSON.stringify(props.addOnIds))
    fd.append('silhouetteId', props.silhouette?.id || 'shoe-soleview-final')
    fd.append('zoneColors', JSON.stringify(sanitizeZoneColors(props.zoneColors)))
    for (const angle of [...REQUIRED_INTAKE_ANGLES, ...OPTIONAL_INTAKE_ANGLES]) {
      if (photos[angle.id]) fd.append(angle.id, photos[angle.id])
    }
    if (props.snapshotGetter) {
      const blob = await props.snapshotGetter()
      if (blob) fd.append('previewSnapshot', blob, 'preview.webp')
    }
    const res = await api('care/intake.php', { method: 'POST', body: fd })
    emit('submitted', res.booking)
  } catch (e) {
    submitError.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="tt-booking-grid" novalidate @submit.prevent="submit">
    <div class="tt-booking-main">
      <h2>3-Angle Photo Intake (Free Assessment)</h2>
      <p class="tt-muted" style="margin-bottom: 20px">
        Selective Re-paint requires real shoe photos before payment. No funds are collected and no slot is locked until staff mark your pair approved.
      </p>

      <div class="tt-form-grid">
        <label>Full name<Input v-model="form.customerName" autocomplete="name" :aria-invalid="!!errors.customerName" /><small v-if="errors.customerName" class="tt-error">{{ errors.customerName }}</small></label>
        <label>Email address<Input v-model="form.email" type="email" autocomplete="email" :aria-invalid="!!errors.email" /><small v-if="errors.email" class="tt-error">{{ errors.email }}</small></label>
        <label>Contact number<Input v-model="form.phone" type="tel" autocomplete="tel" :aria-invalid="!!errors.phone" /><small v-if="errors.phone" class="tt-error">{{ errors.phone }}</small></label>
        <label>Pairs
          <select v-model="form.pairCount">
            <option v-for="n in 5" :key="n" :value="n">{{ n }} {{ n === 1 ? 'pair' : 'pairs' }}</option>
          </select>
        </label>
        <label class="tt-full">Describe your shoes &amp; material<Textarea v-model="form.shoeDetails" rows="3" maxlength="500" placeholder="Brand/type, leather/knit/foam condition, areas to repaint" :aria-invalid="!!errors.shoeDetails" /><small v-if="errors.shoeDetails" class="tt-error">{{ errors.shoeDetails }}</small></label>
      </div>

      <SlotPicker
        :model-date="form.slotDate"
        :model-slot="form.slotId"
        :fulfillment-type="form.fulfillmentType"
        :max-date="maxDate"
        :allow-full="true"
        @update:model-date="form.slotDate = $event"
        @update:model-slot="form.slotId = $event"
        @update:fulfillment-type="form.fulfillmentType = $event"
      />
      <small v-if="errors.slotDate || errors.slotId" class="tt-error">{{ errors.slotDate || errors.slotId }}</small>

      <fieldset class="tt-menu-choices">
        <legend>Upload shoe photos</legend>
        <div class="tt-form-grid">
          <label v-for="angle in [...REQUIRED_INTAKE_ANGLES, ...OPTIONAL_INTAKE_ANGLES]" :key="angle.id">
            <span>{{ angle.label }}</span>
            <small class="tt-muted">{{ angle.hint }}</small>
            <input type="file" accept="image/jpeg,image/png,image/webp" @change="pickFile(angle.id, $event)">
            <small v-if="photos[angle.id]" class="tt-muted">Selected: {{ photos[angle.id].name }}</small>
          </label>
        </div>
        <small v-if="errors.photos" class="tt-error">{{ errors.photos }}</small>
      </fieldset>

      <label>Additional notes (optional)<Textarea v-model="form.notes" rows="2" maxlength="1000" /></label>
      <label class="tt-check">
        <input v-model="consent" type="checkbox">
        <span>I understand this submits a free photo intake review. Payment opens only after staff approve my pair for repainting.</span>
      </label>
      <small v-if="errors.consent" class="tt-error">{{ errors.consent }}</small>
      <Alert v-if="submitError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ submitError }}</AlertDescription></Alert>

      <div class="tt-actions">
        <Button type="button" variant="outline" class="tt-button tt-secondary" :disabled="busy" @click="emit('back')">Back to 3D Studio</Button>
        <Button type="submit" class="tt-button" :disabled="busy">{{ busy ? 'Uploading photos…' : 'Submit for intake review' }}</Button>
      </div>
    </div>

    <aside class="tt-booking-summary">
      <span class="tt-pill">Intake gate · No payment yet</span>
      <h2>{{ serviceOption.name }}</h2>
      <p>Estimated reference: <strong>{{ formatPhp(estimateTotal()) }}</strong></p>
      <div class="tt-saved-colors">
        <span v-for="(color, zone) in sanitizeZoneColors(zoneColors)" :key="zone" :style="{ background: color }" :title="`${zone}: ${color}`"></span>
      </div>
      <ul v-if="Object.keys(sanitizeZoneColors(zoneColors)).length" class="tt-color-list" style="margin-top: 12px">
        <li v-for="(color, zone) in sanitizeZoneColors(zoneColors)" :key="zone">{{ zone }}: {{ color }}</li>
      </ul>
      <p style="margin-top: 16px">Only <strong>Upper</strong>, <strong>Midsole</strong>, and <strong>BoostSole</strong> zones are accepted for selective repainting.</p>
    </aside>
  </form>
</template>

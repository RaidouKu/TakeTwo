<script setup>
import { ref, watch } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { Alert, AlertDescription } from '../ui/alert'
import { api } from '../../api.js'
import { dateKey } from '../../take-two.js'

const props = defineProps({
  modelDate: { type: String, default: '' },
  modelSlot: { type: String, default: '' },
  fulfillmentType: { type: String, default: 'dropoff' },
  allowFull: { type: Boolean, default: false },
  maxDate: { type: String, required: true },
})
const emit = defineEmits(['update:modelDate', 'update:modelSlot', 'update:fulfillmentType'])

const slots = ref([])
const loading = ref(false)
const slotError = ref('')

async function loadSlots(date) {
  if (!date) { slots.value = []; return }
  loading.value = true
  slotError.value = ''
  try {
    const res = await api(`care/slots.php?date=${encodeURIComponent(date)}`)
    slots.value = res.slots || []
    const current = slots.value.find((s) => s.slotId === props.modelSlot)
    if (current && (current.isClosed || current.isPast || (!props.allowFull && current.isFull))) {
      emit('update:modelSlot', '')
    }
  } catch (e) {
    slotError.value = e.message
    slots.value = []
  } finally {
    loading.value = false
  }
}

watch(() => props.modelDate, loadSlots, { immediate: true })
</script>

<template>
  <fieldset class="tt-menu-choices">
    <legend>Fulfillment &amp; 2-hour window</legend>
    <div class="tt-actions" style="margin-bottom: 16px; gap: 10px">
      <Button
        type="button"
        class="tt-button"
        :class="fulfillmentType !== 'dropoff' ? 'tt-secondary' : ''"
        :aria-pressed="fulfillmentType === 'dropoff'"
        @click="emit('update:fulfillmentType', 'dropoff')"
      >Drop-off at store</Button>
      <Button
        type="button"
        class="tt-button"
        :class="fulfillmentType !== 'pickup' ? 'tt-secondary' : ''"
        :aria-pressed="fulfillmentType === 'pickup'"
        @click="emit('update:fulfillmentType', 'pickup')"
      >Store pickup</Button>
    </div>

    <label>
      {{ allowFull ? 'Preferred date (soft request until approved)' : 'Select date' }}
      <Input
        :model-value="modelDate"
        type="date"
        :min="dateKey()"
        :max="maxDate"
        @update:model-value="emit('update:modelDate', $event)"
      />
    </label>

    <p v-if="loading" class="tt-muted" role="status" style="margin-top: 12px">Checking available 2-hour windows…</p>
    <Alert v-else-if="slotError" variant="destructive" class="tt-error-alert"><AlertDescription>{{ slotError }}</AlertDescription></Alert>
    <div v-else-if="slots.length" class="tt-service-options" style="margin-top: 16px">
      <button
        v-for="slot in slots"
        :key="slot.slotId"
        type="button"
        class="tt-service-option"
        :disabled="slot.isClosed || slot.isPast || (!allowFull && slot.isFull)"
        :aria-pressed="modelSlot === slot.slotId"
        @click="emit('update:modelSlot', slot.slotId)"
      >
        <span class="tt-radio" aria-hidden="true"></span>
        <span>
          <strong>{{ slot.label }}</strong>
          <small v-if="slot.isClosed">Shop closed</small>
          <small v-else-if="slot.isPast">Window passed</small>
          <small v-else-if="slot.isFull && !allowFull">Full ({{ slot.used }}/{{ slot.capacity }})</small>
          <small v-else-if="slot.isFull && allowFull">Full right now · Soft request allowed</small>
          <small v-else>{{ slot.remaining }} of {{ slot.capacity }} slot(s) open</small>
        </span>
      </button>
    </div>
    <p v-else class="tt-muted" style="margin-top: 12px">Pick a date to see live 2-hour window availability.</p>
  </fieldset>
</template>

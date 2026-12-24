<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  ALLOWED_ZONES,
  applyZoneColor,
  attachWheelIsolation,
  captureViewerSnapshot,
  normalizeMaterialFinish,
  resolveZoneAvailability,
} from '../take-two-zones.js'

const props = defineProps({
  colors: { type: Object, default: () => ({}) },
  modelUrl: { type: String, default: '/models/shoe-soleview-final.glb' },
  meshMap: { type: Object, default: () => ({ Upper: 'UpperMaterial', Midsole: 'MidsoleMaterial' }) },
  defaultZoneColors: { type: Object, default: () => ({ Upper: '#F4F3F0', Midsole: '#E5E2DC', BoostSole: null }) },
  cameraOrbit: { type: String, default: '35deg 78deg 100%' },
  interactive: Boolean,
})

const container = ref(null)
const viewer = ref(null)
const ready = ref(false)
const failed = ref(false)
const emit = defineEmits(['ready'])
let detachWheel = () => {}

const activeMeshMap = computed(() => props.meshMap || { Upper: 'UpperMaterial', Midsole: 'MidsoleMaterial' })

function paint() {
  if (!ready.value || !viewer.value?.model) return
  normalizeMaterialFinish(viewer.value.model)
  const avail = resolveZoneAvailability(activeMeshMap.value)
  for (const zone of ALLOWED_ZONES) {
    if (!avail[zone]) continue
    const color = props.colors[zone] || props.defaultZoneColors?.[zone] || (zone === 'Midsole' ? '#E5E2DC' : '#F4F3F0')
    applyZoneColor(viewer.value.model, activeMeshMap.value, zone, color)
  }
}

function loaded() {
  ready.value = true
  failed.value = false
  paint()
  emit('ready', { availability: resolveZoneAvailability(activeMeshMap.value) })
}

async function captureSnapshot() {
  return captureViewerSnapshot(viewer.value)
}

function setOrbit(orbit) {
  if (viewer.value && orbit) viewer.value.cameraOrbit = orbit
}

watch(() => props.colors, paint, { deep: true })
watch(() => props.meshMap, paint, { deep: true })
watch(() => props.modelUrl, () => { ready.value = false; failed.value = false })
watch(() => props.cameraOrbit, setOrbit)

onMounted(() => { detachWheel = attachWheelIsolation(container.value) })
onBeforeUnmount(() => detachWheel())
defineExpose({ captureSnapshot, setOrbit })
</script>
<template>
  <div ref="container" class="tt-shoe-preview">
    <model-viewer
      ref="viewer"
      :src="modelUrl"
      alt="Original sample shoe for Take Two 3-zone recolor preview"
      camera-controls
      touch-action="pan-y"
      shadow-intensity="0.8"
      exposure="1.1"
      :camera-orbit="cameraOrbit"
      field-of-view="28deg"
      interaction-prompt="none"
      @load="loaded"
      @error="failed = true"
    />
    <p v-if="failed" class="tt-model-state" role="alert">Preview could not load. Refresh to try again. You can still book a service.</p>
    <p v-else-if="!ready" class="tt-model-state" role="status">Loading your 3D preview…</p>
    <span v-else class="tt-model-hint">Drag to rotate · Scroll to zoom</span>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { PARTS, setMaterialColor } from '../customization.js'
const props = defineProps({ colors: { type: Object, default: () => ({}) }, interactive: Boolean })
const viewer = ref(null)
const ready = ref(false)
const failed = ref(false)
const emit = defineEmits(['ready'])
function paint() {
  if (!ready.value) return
  for (const part of PARTS) setMaterialColor(viewer.value.model, part.material, props.colors[part.id] || (part.id === 'outsole' ? '#262626' : '#f5f5f5'))
}
function loaded() { ready.value = true; paint(); emit('ready') }
watch(() => props.colors, paint, { deep: true })
</script>
<template>
  <div class="tt-shoe-preview">
    <model-viewer ref="viewer" src="/models/shoe-soleview-final.glb" alt="Original sample shoe for Take Two recolor preview" camera-controls touch-action="pan-y" shadow-intensity="0.8" exposure="1.1" camera-orbit="35deg 78deg 100%" field-of-view="28deg" interaction-prompt="none" @load="loaded" @error="failed = true" />
    <p v-if="failed" class="tt-model-state" role="alert">Preview could not load. Refresh to try again. You can still book a service.</p>
    <p v-else-if="!ready" class="tt-model-state" role="status">Loading your 3D preview…</p>
    <span v-else class="tt-model-hint">Drag to rotate · Scroll to zoom</span>
  </div>
</template>

<script setup>
import { Button } from './ui/button'
defineProps({ modelValue: { type: String, default: 'parts' } })
const emit = defineEmits(['update:modelValue'])
const sections = [{ id: 'parts', label: 'Parts & colors' }, { id: 'size', label: 'Size' }]
</script>
<template>
  <div class="studio-sections" role="group" aria-label="Customization sections">
    <Button
      v-for="section in sections"
      :key="section.id"
      type="button"
      variant="ghost"
      :aria-pressed="modelValue === section.id"
      class="rounded-none border-b-2 transition-colors"
      :class="modelValue === section.id ? 'border-primary bg-muted/60 text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'"
      @click="emit('update:modelValue', section.id)"
    >{{ section.label }}</Button>
  </div>
</template>

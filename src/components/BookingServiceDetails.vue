<script setup>
import { menuRate } from '../take-two.js'
defineProps({ details: { type: Object, default: null } })
</script>

<template>
  <div v-if="details" class="tt-menu-selection">
    <p><strong>{{ details.name }}</strong><span>{{ menuRate(details) }}</span></p>
    <p v-for="addon in details.addOns" :key="addon.id"><span>{{ addon.name }}</span><span>{{ menuRate(addon) }}</span></p>
    <small>Listed menu rates. Staff confirm suitability and final quote for your pairs.</small>
  </div>
</template>

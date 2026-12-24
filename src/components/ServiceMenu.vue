<script setup>
import { computed } from 'vue'
import { Button } from './ui/button'
import { services as defaultServices, addOns, menuRate } from '../take-two.js'
const props = defineProps({ servicesList: { type: Array, default: () => [] } })
const displayedServices = computed(() => props.servicesList?.length ? props.servicesList : defaultServices)
defineEmits(['choose'])
</script>

<template>
  <section class="tt-container tt-menu" aria-labelledby="menu-title">
    <div class="tt-section-heading"><div><span class="tt-eyebrow">The Take Two menu</span><h2 id="menu-title">Good care. Clear starting points.</h2><p>Listed store rates in Philippine pesos. Staff confirm your final quote after assessment.</p></div></div>
    <div class="tt-menu-grid">
      <article v-for="service in displayedServices" :key="service.id" class="tt-menu-group">
        <h3>{{ service.name }}</h3>
        <ul><li v-for="option in service.options" :key="option.id"><span>{{ option.name }}<strong>{{ menuRate(option) }}</strong></span><Button variant="ghost" size="sm" :aria-label="`Book ${option.name}`" @click="$emit('choose', service.id, option.id)">Book <span aria-hidden="true">↗</span></Button></li></ul>
      </article>
    </div>
    <div class="tt-menu-extras"><div><h3>A little extra care</h3><ul><li v-for="addon in addOns" :key="addon.id"><span>{{ addon.name }}</span><strong>{{ menuRate(addon) }}</strong></li></ul><p>Rush requests depend on staff capacity and confirmation.</p></div><div><h3>Care that comes with it</h3><p>Store menu includes deodorizing, steam cleaning, UV treatment, and a shoe eco bag.</p><p>Re-gluing: listed turnaround of 1–2 weeks, free deep cleaning, and a 2-month re-gluing warranty. Staff confirm coverage and schedule at assessment.</p></div></div>
    <p class="tt-muted">Rates are menu references, not an online bill. Staff confirm which treatments and add-ons suit your shoes and how rates apply to your number of pairs.</p>
  </section>
</template>

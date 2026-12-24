<script setup>
import { computed } from 'vue'
import { Button } from './ui/button'
import { Alert, AlertDescription } from './ui/alert'
import { productPrice } from '../take-two.js'
const props = defineProps({ products: { type: Array, required: true }, loaded: Boolean, error: String })
defineEmits(['retry'])
const available = computed(() => props.products.filter(p => Number(p.available)))
</script>

<template>
  <section class="tt-container tt-products-page">
    <div class="tt-page-intro"><span class="tt-eyebrow">Take Two / In-store essentials</span><h1>Keep the care going.</h1><p>Your pair’s next chapter starts at home. Explore Take Two’s product ranges, then check our shelf for current prices and availability.</p></div>
    <div class="tt-collections">
      <article><div class="tt-collection-photo tt-photo-cleaners"><img src="/images/take-two-care-range.png" width="526" height="526" alt="Take Two Shoe Cleaner, Sole Sauce, Premium Cleaner, and Foam Cleaner bottles" loading="lazy"></div><div><span class="tt-eyebrow">01 / Shoe care</span><h2>The everyday care kit.</h2><p>Shoe Cleaner · Sole Sauce · Premium Cleaner · Foam Cleaner</p><small>Ask staff which product suits your shoe material.</small></div></article>
      <article><div class="tt-collection-photo tt-photo-fragrances"><img src="/images/take-two-fragrance-range.png" width="2048" height="2048" alt="Seven fragrance spray bottles from the range shown by Take Two" loading="lazy"></div><div><span class="tt-eyebrow">02 / Fragrance sprays</span><h2>A fresh finishing touch.</h2><p>Zane · Maceo · Prish · Itsei · Aavya · Gianna · Hanan</p><small>Ask staff about scents, sizes, and directions.</small></div></article>
    </div>
    <div class="tt-section-heading"><div><h2>Available in store</h2><p>Prices and availability updated by staff. Buy directly at the store.</p></div><a class="tt-text-link" href="https://www.facebook.com/taketwo.mnl" target="_blank" rel="noopener noreferrer">Ask Take Two <span aria-hidden="true">↗</span></a></div>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ error }} <Button variant="outline" @click="$emit('retry')">Try again</Button></AlertDescription></Alert>
    <p v-else-if="!loaded" role="status">Loading the product shelf…</p>
    <div v-else-if="!available.length" class="tt-empty"><h3>Our shelf is being updated.</h3><p>Ask our team for current prices and stock before visiting.</p><a class="tt-text-link" href="https://www.facebook.com/taketwobas.mnl" target="_blank" rel="noopener noreferrer">Contact the store ↗</a></div>
    <div v-else class="tt-products-grid"><article v-for="product in available" :key="product.id" class="tt-product tt-product-listed"><span class="tt-eyebrow">Take Two / In store</span><h3>{{ product.name }}</h3><p>{{ product.description }}</p><strong>{{ productPrice(product.price) }}</strong><small>Available in store · Confirm stock with staff</small></article></div>
  </section>
</template>

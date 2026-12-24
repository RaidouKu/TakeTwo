<script setup>
import { ref } from 'vue'
import { Button } from '../ui/button'
import { Input } from '../ui/input'
import { api } from '../../api.js'

const email = ref('')
const status = ref('')
const busy = ref(false)

async function subscribe() {
  if (!email.value.trim()) return
  busy.value = true
  status.value = ''
  try {
    const res = await api('care/newsletter.php', {
      method: 'POST',
      body: { action: 'subscribe', email: email.value.trim() },
    })
    status.value = res.duplicate
      ? 'Already subscribed to Take Two updates.'
      : res.reactivated
        ? 'Welcome back — subscription reactivated.'
        : 'Subscribed! Watch for promos and restocks.'
    email.value = ''
  } catch (e) {
    status.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center" @submit.prevent="subscribe">
    <Input v-model="email" type="email" required placeholder="Email for promos & restocks" aria-label="Newsletter email" style="max-width: 240px; min-height: 38px" />
    <Button type="submit" variant="outline" class="tt-button tt-secondary" :disabled="busy" style="min-height: 38px; padding: 8px 14px">{{ busy ? '…' : 'Subscribe' }}</Button>
    <small v-if="status" class="tt-muted" style="width: 100%">{{ status }}</small>
  </form>
</template>

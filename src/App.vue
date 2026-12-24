<script setup>
import { Button } from './components/ui/button'
import { Input } from './components/ui/input'
import { Textarea } from './components/ui/textarea'
import { computed, defineAsyncComponent, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import ConfirmModal from './components/ConfirmModal.vue'
import KickCraftCalendar from './components/KickCraftCalendar.vue'
import StudioSections from './components/StudioSections.vue'
import ShoeThumbnail from './components/ShoeThumbnail.vue'
import { api } from './api.js'
import {checkoutRequestId,forgetCheckoutRequest} from './checkout-request.js'
import {frameLatest} from './color-input.js'
import {publicCatalog,palettePresets} from './seller.js'
import { adminShoeToCatalogCard } from './admin.js'
import {
  CATALOG,
  SHOES,
  buildPartColorway,
  filterCatalog,
  prioritizeLiveCatalog,
  setMaterialColor,
  prepareScanMaterials,
  restoreMaterialColor,
} from './customization.js'

const AdminPanel = defineAsyncComponent(() => import('./components/AdminPanel.vue'))

const SellerAccess = defineAsyncComponent(() => import('./components/SellerAccess.vue'))
const SellerDashboard = defineAsyncComponent(() => import('./components/SellerDashboard.vue'))
const colors = [
  { name: 'Chalk', value: '#f4f6f9' },
  { name: 'Graphite', value: '#222a38' },
  { name: 'Cobalt', value: '#1f5bff' },
  { name: 'Crimson', value: '#c43d2b' },
  { name: 'Moss', value: '#4e6b56' },
  { name: 'Gum Ochre', value: '#c98a3a' },
]

const COLORWAY_PRESETS = [
  { name: 'Studio Cobalt', colors: [colors[0], colors[1], colors[2]] },
  { name: 'Slate Gum', colors: [colors[1], colors[0], colors[5]] },
  { name: 'Chalk Mono', colors: [colors[0], colors[1], colors[0]] },
  { name: 'Trail Moss', colors: [colors[4], colors[0], colors[5]] },
]

const adminShoes = ref([])
const currentUser = ref(null)
const catalogLoaded = ref(false)
const catalogLoading = ref(false)
const catalogError = ref('')

async function loadCatalog() {
  catalogLoading.value = true
  catalogError.value = ''
  try {
    const shoesRes = await api('shoes/list.php')
    if (!Array.isArray(shoesRes?.shoes)) throw new Error('Catalog response is incomplete.')
    adminShoes.value = shoesRes.shoes
    catalogLoaded.value = true
    if (view.value === 'studio' && !shoesRes.shoes.some(shoe => shoe.id === selectedShoeId.value)) goToShop()
  } catch (err) {
    catalogError.value = err.message || 'Could not load the latest shoe catalog.'
  } finally {
    catalogLoading.value = false
  }
}

onMounted(async () => {
  // Listen for browser navigation via URL hash and route changes.
  if (typeof window !== 'undefined') {
    window.addEventListener('hashchange', () => {
      resolveCurrentRoute()
    })
    window.addEventListener('popstate', () => {
      resolveCurrentRoute()
    })
  }

  // Check active session from PHP API
  try {
    const sessionRes = await api('auth/session.php')
    if (sessionRes?.authenticated && sessionRes?.user) {
      currentUser.value = sessionRes.user
      const hash = typeof window !== 'undefined' ? window.location.hash.replace(/^#\/?/, '').trim() : ''
      const saved = typeof localStorage !== 'undefined' ? localStorage.getItem('kickcraft_view') : ''
      if (sessionRes.user.role === 'owner' && (hash === 'admin' || saved === 'admin' || view.value === 'admin')) {
        view.value = 'admin'
        notFoundPath.value = ''
      } else if (sessionRes.user.role !== 'owner' && ['admin', 'login'].includes(view.value)) {
        // Block brute force attempts by non-owners to access admin
        notFoundPath.value = '/admin'
        view.value = 'not-found'
      }
    } else {
      // Unauthenticated session
      // Guests who intentionally visit /admin stay on the owner login screen.
    }
  } catch (_) {
    // Session check fails gracefully when offline or unauthenticated
    // Keep the owner login available when the session check is offline.
  }

  // Load database catalog. Built-in entries remain available if local services are offline.
  await loadCatalog()

  // Pre-load saved guest profile if available
  const savedGuest = loadGuestProfile()
  if (savedGuest) {
    rememberGuestProfile.value = true
    if (savedGuest.name && !customerName.value) {
      customerName.value = savedGuest.name
    }
    if (savedGuest.email && !customerEmail.value) {
      customerEmail.value = savedGuest.email
    }
  }

})

function onShoesChanged() { loadCatalog() }
function sellerAuthenticated(user) {currentUser.value=user;view.value=user.role==='owner'?'admin':'seller'}

const modelViewer = ref(null)
const selectedShoeId = ref(SHOES[0].id)
const selectedShoe = computed(() => {
  const foundInAdmin = adminShoes.value.find(shoe => shoe.id === selectedShoeId.value)
  if (foundInAdmin) {
    return {
      ...foundInAdmin,
      src: foundInAdmin.glbPath,
      image: foundInAdmin.thumbnailPath,
    }
  }
  return SHOES.find(shoe => shoe.id === selectedShoeId.value) || SHOES[0]
})

const sizes = computed(() => selectedShoe.value.sizes || [7,8,9,10,11])

const shoeColors = computed(() => {
  if (selectedShoe.value?.colors && selectedShoe.value.colors.length) {
    return selectedShoe.value.colors
  }
  return colors
})

const productPresets=computed(()=>{const supported=COLORWAY_PRESETS.filter(p=>p.colors.every(c=>shoeColors.value.some(s=>s.value===c.value)));return supported.length?supported:palettePresets(shoeColors.value)})

const selectedParts = computed(() => selectedShoe.value.parts || [])
const selectedPartId = ref(selectedParts.value[0]?.id || 'upper')
const partColors = ref({})
const selectedSize = ref(9)
const heroModelReady = ref(false)
const heroAutoRotate = ref(typeof window !== 'undefined' ? !window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches : true)
const studioAutoRotate = ref(false)
const studioAnglePreset = ref('3/4')
const studioZoomScale = ref(95)
const studioCameraOrbit = ref('35deg 75deg 95%')
const STUDIO_ANGLE_MAP = {
  '3/4': [35, 75],
  side: [90, 82],
  top: [0, 18],
  heel: [180, 78],
}
function updateStudioOrbit() {
  const [theta, phi] = STUDIO_ANGLE_MAP[studioAnglePreset.value] || STUDIO_ANGLE_MAP['3/4']
  studioCameraOrbit.value = `${theta}deg ${phi}deg ${studioZoomScale.value}%`
}
function setStudioAngle(preset) {
  studioAnglePreset.value = preset
  studioAutoRotate.value = false
  updateStudioOrbit()
}
function adjustStudioZoom(delta) {
  studioZoomScale.value = Math.max(65, Math.min(125, studioZoomScale.value + delta))
  updateStudioOrbit()
}
function resetStudioCamera() {
  studioAnglePreset.value = '3/4'
  studioZoomScale.value = 95
  studioAutoRotate.value = false
  updateStudioOrbit()
}
const modelReady = ref(false)
const studioSection = ref('parts')
const modelError = ref('')
const reserved = ref(false)
const customerName = ref('')
const customerEmail = ref('')
const pickupDate = ref('')
const reservationReceipt = ref(null)
const receiptCopied = ref(false)
const isSubmitting = ref(false)
const reservationError = ref('')
const GUIDE_KEY = 'kickcraft_3d_guide_seen'
const show3DGuide = ref(false)

function maybeShow3DGuide() {
  if (typeof localStorage === 'undefined') return
  try {
    show3DGuide.value = localStorage.getItem(GUIDE_KEY) !== 'true'
  } catch (_) {}
}

function dismiss3DGuide() {
  show3DGuide.value = false
  try {
    localStorage.setItem(GUIDE_KEY, 'true')
  } catch (_) {}
}

const GUEST_PROFILE_KEY = 'kickcraft_guest_profile'
const rememberGuestProfile = ref(false)

function loadGuestProfile() {
  if (typeof localStorage === 'undefined') return null
  try {
    const raw = localStorage.getItem(GUEST_PROFILE_KEY)
    if (raw) {
      const parsed = JSON.parse(raw)
      if (parsed && typeof parsed === 'object') {
        return parsed
      }
    }
  } catch (_) {}
  return null
}

function saveGuestProfile(name, email) {
  if (typeof localStorage === 'undefined') return
  try {
    if (rememberGuestProfile.value) {
      localStorage.setItem(
        GUEST_PROFILE_KEY,
        JSON.stringify({ name: name || '', email: email || '' })
      )
    } else {
      localStorage.removeItem(GUEST_PROFILE_KEY)
    }
  } catch (_) {}
}

watch(rememberGuestProfile, (newVal) => {
  if (!newVal && typeof localStorage !== 'undefined') {
    try {
      localStorage.removeItem(GUEST_PROFILE_KEY)
    } catch (_) {}
  }
})

function getPickupDateOffset(days) {
  const d = new Date()
  d.setDate(d.getDate() + days)
  const y = String(d.getFullYear())
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${day}`
}

const minPickupDate = computed(() => getPickupDateOffset(7))
const maxPickupDate = computed(() => getPickupDateOffset(365))

const confirmModal = ref({
  show: false,
  title: '',
  message: '',
  confirmText: 'Confirm',
  cancelText: 'Cancel',
  variant: 'default',
  icon: 'warning',
  onConfirm: null,
})

function handleModalConfirm() {
  if (confirmModal.value.onConfirm) {
    confirmModal.value.onConfirm()
  }
  confirmModal.value.show = false
}

function handleModalCancel() {
  confirmModal.value.show = false
}

// ── Feedback Modal State & Handlers ───────────────────────────
const showFeedbackModal = ref(false)
const feedbackForm = ref({
  name: '',
  email: '',
  category: 'general',
  message: '',
})
const feedbackSubmitting = ref(false)
const feedbackSubmitted = ref(false)
const feedbackError = ref('')

function openFeedbackModal() {
  feedbackError.value = ''
  feedbackSubmitted.value = false
  if (currentUser.value) {
    if (currentUser.value.name) feedbackForm.value.name = currentUser.value.name
    if (currentUser.value.email) feedbackForm.value.email = currentUser.value.email
  } else {
    const guest = loadGuestProfile()
    if (guest) {
      if (guest.name) feedbackForm.value.name = guest.name
      if (guest.email) feedbackForm.value.email = guest.email
    }
  }
  showFeedbackModal.value = true
}

function closeFeedbackModal() {
  showFeedbackModal.value = false
  feedbackSubmitted.value = false
  feedbackError.value = ''
}

async function handleFeedbackSubmit() {
  feedbackError.value = ''
  if (!feedbackForm.value.message.trim()) {
    feedbackError.value = 'Please provide your feedback message.'
    return
  }

  feedbackSubmitting.value = true
  try {
    const existing = JSON.parse(localStorage.getItem('kickcraft_feedback') || '[]')
    existing.unshift({
      id: 'FB-' + Date.now(),
      name: feedbackForm.value.name.trim() || 'Anonymous',
      email: feedbackForm.value.email.trim() || 'Not provided',
      category: feedbackForm.value.category,
      message: feedbackForm.value.message.trim(),
      createdAt: new Date().toISOString(),
    })
    localStorage.setItem('kickcraft_feedback', JSON.stringify(existing))
    feedbackSubmitted.value = true
    feedbackForm.value.message = ''
  } catch (err) {
    feedbackError.value = 'Failed to submit feedback. Please try again.'
  } finally {
    feedbackSubmitting.value = false
  }
}


const selectedPart = computed(() => selectedParts.value.find(part => part.id === selectedPartId.value) || selectedParts.value[0])
const customizedCount = computed(() => Object.keys(partColors.value).length)
const selectedColor = computed(() => partColors.value[selectedPartId.value])

const searchQuery = ref('')
const catalogSource = ref('all')

const dynamicCatalog = computed(() => publicCatalog(adminShoes.value.map(adminShoeToCatalogCard),catalogLoaded.value,CATALOG.filter(card=>card.categories.includes('kickcraft'))))

const filteredCatalog = computed(() => {
  return filterCatalog(dynamicCatalog.value, searchQuery.value, 'all', catalogSource.value)
})
const displayCatalog = computed(() => prioritizeLiveCatalog(filteredCatalog.value))
const liveCatalogCount = computed(() => displayCatalog.value.filter(card => card.status === 'live').length)

function clearFilters() {
  catalogSource.value = 'all'
  searchQuery.value = ''
}

async function handleModelLoad() {
  const loadingShoe = selectedShoeId.value
  const loadingViewer = modelViewer.value
  const model = modelViewer.value?.model
  const missingPart = selectedParts.value.find(part => !model?.getMaterialByName(part.material))

  if (missingPart) {
    modelError.value = 'This shoe model cannot be customized because a required part is missing.'
    return
  }

  try {
    await prepareScanMaterials(loadingViewer, selectedParts.value)
    if (loadingShoe !== selectedShoeId.value || model !== modelViewer.value?.model) return
  } catch (error) {
    if (loadingShoe === selectedShoeId.value) modelError.value = error.message || 'Could not prepare scan textures.'
    return
  }
  modelReady.value = true
  modelError.value = ''

  for (const [partId, color] of Object.entries(partColors.value)) {
    const part = selectedParts.value.find(p => p.id === partId)
    if (part && color?.value) {
      setMaterialColor(model, part.material, color.value)
    }
  }
  highlightSelectedPart()
}

function handleModelError() {
  modelReady.value = false
  modelError.value = 'The 3D shoe could not be loaded. Check the model file, then refresh the page.'
}

function chooseColor(color) {
  if (!modelReady.value) return
  if (!setMaterialColor(modelViewer.value.model, selectedPart.value.material, color.value)) return

  partColors.value = { ...partColors.value, [selectedPartId.value]: color }
}

const customColorInput=frameLatest(chooseCustomColor)
onBeforeUnmount(()=>customColorInput.cancel())

function chooseCustomColor(value) {
  if (typeof value !== 'string' || !/^#[0-9a-fA-F]{6}$/.test(value)) return
  const hex = value.toLowerCase()
  chooseColor(shoeColors.value.find(color => color.value.toLowerCase() === hex) || { name: 'Custom ' + hex.toUpperCase(), value: hex })
}

function highlightSelectedPart(part = selectedPart.value) {
  if (!modelReady.value) return
  for (const candidate of selectedParts.value) {
    const material = modelViewer.value?.model?.getMaterialByName(candidate.material)
    material?.setEmissiveFactor(candidate.id === part?.id ? '#180500' : '#000000')
  }
}

function selectPart(part) {
  customColorInput.flush()
  selectedPartId.value = part.id
  highlightSelectedPart(part)
}

function applyColorway(preset) {
  if (!modelReady.value) return
  const nextColors = buildPartColorway(selectedParts.value, preset.colors)
  const applied = selectedParts.value.every(part =>
    setMaterialColor(modelViewer.value.model, part.material, nextColors[part.id].value)
  )
  if (applied) {
    partColors.value = nextColors
    highlightSelectedPart()
  }
}

function resetDesign() {
  if (!modelReady.value) return
  if (selectedParts.value.every(part => restoreMaterialColor(modelViewer.value.model, part.material))) {
    partColors.value = {}
  }
}

function requestResetDesign() {
  if (customizedCount.value === 0) return
  confirmModal.value = {
    show: true,
    title: 'Reset Custom Design?',
    message: 'This will reset all custom color choices back to the original appearance. Your current combination will be lost.',
    confirmText: 'Restore Original',
    cancelText: 'Keep My Design',
    variant: 'warning',
    icon: 'reset',
    onConfirm: () => {
      if (selectedParts.value.every(part => restoreMaterialColor(modelViewer.value.model, part.material))) {
        partColors.value = {}
      }
    },
  }
}

function openReservation() {
  reserved.value = false
  reservationReceipt.value = null
  receiptCopied.value = false
  reservationError.value = ''
  if (!pickupDate.value) {
    pickupDate.value = minPickupDate.value
  }
  if (currentUser.value) {
    if (currentUser.value.email) {
      customerEmail.value = currentUser.value.email
    }
    if (currentUser.value.name && !customerName.value) {
      customerName.value = currentUser.value.name
    }
  } else {
    const guest = loadGuestProfile()
    if (guest) {
      rememberGuestProfile.value = true
      if (guest.name && !customerName.value) {
        customerName.value = guest.name
      }
      if (guest.email && !customerEmail.value) {
        customerEmail.value = guest.email
      }
    }
  }
  nextTick(() => document.querySelector('#reservation-dialog')?.showModal())
}

function closeReservation() {
  document.querySelector('#reservation-dialog')?.close()
}

async function copyReceiptReference() {
  const receiptId = reservationReceipt.value?.id
  if (!receiptId || typeof navigator === 'undefined' || !navigator.clipboard) return
  try {
    await navigator.clipboard.writeText(receiptId)
    receiptCopied.value = true
  } catch (_) {
    receiptCopied.value = false
  }
}

// ── Guest reservation lookup ──────────────────────────────────
const trackReceiptId = ref('')
const trackEmail = ref('')
const trackedReservation = ref(null)
const trackLoading = ref(false)
const trackError = ref('')
const trackingSteps = [
  { status: 'pending', label: 'Pending', detail: 'Reservation received' },
  { status: 'approved', label: 'Approved', detail: 'Design accepted' },
  { status: 'ready', label: 'Ready', detail: 'Prepared for pickup' },
  { status: 'completed', label: 'Completed', detail: 'Pair collected' },
]
const trackingStepIndex = computed(() => trackingSteps.findIndex(step => step.status === trackedReservation.value?.status))

function goToTrackReservation() {
  closeReservation()
  if (reservationReceipt.value?.id) trackReceiptId.value = reservationReceipt.value.id
  if (reservationReceipt.value?.email || customerEmail.value) {
    trackEmail.value = reservationReceipt.value?.email || customerEmail.value
  }
  trackedReservation.value = null
  trackError.value = ''
  view.value = 'track'
  scrollToTop()
}

async function lookupReservation() {
  trackLoading.value = true
  trackError.value = ''
  trackedReservation.value = null
  try {
    const res = await api('reservations/lookup.php', {
      method: 'POST',
      body: { id: trackReceiptId.value.trim(), email: trackEmail.value.trim() },
    })
    if (!res?.reservation?.id) {
      throw new Error('Could not find reservation')
    }
    trackedReservation.value = res.reservation
  } catch (err) {
    trackError.value = err.message || 'Could not find reservation'
  } finally {
    trackLoading.value = false
  }
}

function requestCancelTrackedReservation() {
  if (!trackedReservation.value || trackedReservation.value.status !== 'pending') return
  confirmModal.value = {
    show: true,
    title: 'Cancel Pickup Reservation?',
    message: `Cancel reservation ${trackedReservation.value.id}? This cannot be undone.`,
    confirmText: 'Cancel Reservation',
    cancelText: 'Keep Reservation',
    variant: 'danger',
    icon: 'trash',
    onConfirm: async () => {
      try {
        const res = await api('reservations/cancel.php', {
          method: 'POST',
          body: {
            id: trackedReservation.value.id,
            email: trackedReservation.value.email || trackEmail.value.trim(),
          },
        })
        trackedReservation.value = { ...trackedReservation.value, ...res.reservation }
        if (typeof BroadcastChannel !== 'undefined') {
          const channel = new BroadcastChannel('kickcraft_reservations_channel')
          channel.postMessage({ type: 'RESERVATION_CANCELLED', id: trackedReservation.value.id })
          channel.close()
        }
      } catch (err) {
        trackError.value = err.message || 'Failed to cancel reservation'
      }
    },
  }
}

function getReservationStatusBadge(status) {
  const statusMap = {
    pending: {
      label: 'Awaiting Approval',
      bgClass: 'bg-[#fcf5eb]',
      textClass: 'text-[#c97d1e]',
      borderClass: 'border-[#c97d1e]',
      dotClass: 'bg-[#c97d1e]',
    },
    approved: {
      label: 'Approved',
      bgClass: 'bg-[#edf4fb]',
      textClass: 'text-[#245fa8]',
      borderClass: 'border-[#245fa8]',
      dotClass: 'bg-[#245fa8]',
    },
    ready: {
      label: 'Ready for Store Pickup',
      bgClass: 'bg-[#eaf5ee]',
      textClass: 'text-[#2a593a]',
      borderClass: 'border-[#2a593a]',
      dotClass: 'bg-[#2a593a]',
    },
    completed: {
      label: 'Completed',
      bgClass: 'bg-[#f1f2f0]',
      textClass: 'text-[#292b2d]',
      borderClass: 'border-[#292b2d]',
      dotClass: 'bg-[#292b2d]',
    },
    cancelled: {
      label: 'Cancelled',
      bgClass: 'bg-[#fdf2ef]',
      textClass: 'text-[#b94d27]',
      borderClass: 'border-[#b94d27]',
      dotClass: 'bg-[#b94d27]',
    },
  }
  return statusMap[status] || {
    label: status || 'Pending',
    bgClass: 'bg-[#f1f2f0]',
    textClass: 'text-[#292b2d]',
    borderClass: 'border-[#292b2d]',
    dotClass: 'bg-[#292b2d]',
  }
}

function getReservationShoeImage(reservation) {
  const shoe = adminShoes.value.find(s => s.id === reservation.shoeId) || SHOES.find(s => s.id === reservation.shoeId)
  return shoe?.thumbnailPath || shoe?.image || '/images/kickcraft-one-card.png'
}

function getReservationShoeName(reservation) {
  if (reservation.shoeName) return reservation.shoeName
  const shoe = adminShoes.value.find(s => s.id === reservation.shoeId) || SHOES.find(s => s.id === reservation.shoeId)
  return shoe?.name || 'KickCraft Shoe'
}

function formatPartName(partKey) {
  const labelMap = {
    upper: 'Upper',
    toecap: 'Toe Cap',
    'toe-cap': 'Toe Cap',
    tongue: 'Tongue',
    laces: 'Laces',
    heelpanel: 'Heel Panel',
    'heel-panel': 'Heel Panel',
    sideaccents: 'Side Accents',
    'side-accents': 'Side Accents',
    midsole: 'Midsole',
    outsole: 'Outsole',
    swoosh: 'Swoosh',
  }
  return labelMap[partKey.toLowerCase()] || partKey.replace(/[-_]/g, ' ').replace(/\b\w/g, l => l.toUpperCase())
}

function normalizeColorInfo(colorVal) {
  if (!colorVal) return { name: 'Default', value: '#f1efe8' }
  if (typeof colorVal === 'string') return { name: colorVal, value: colorVal }
  return {
    name: colorVal.name || colorVal.value || 'Custom',
    value: colorVal.value || '#f1efe8',
  }
}

async function submitReservation() {
  if(isSubmitting.value || reserved.value)return
  const name = customerName.value.trim()
  const email = customerEmail.value.trim()
  const date = pickupDate.value
  if (name.length < 2) {
    reservationError.value = 'Enter your full name (at least 2 characters).'
    return
  }
  if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
    reservationError.value = 'Enter a valid email address.'
    return
  }
  if (!date || !/^\d{4}-\d{2}-\d{2}$/.test(date) || (typeof minPickupDate !== 'undefined' && (date < minPickupDate.value || date > maxPickupDate.value))) {
    reservationError.value = 'Select a pickup date between 1 week and 1 year from today.'
    return
  }

  isSubmitting.value = true
  reservationError.value = ''

  try {
    const body={
      customerName:name,email:email,pickupDate:date,
      shoeId:selectedShoe.value.id,size:selectedSize.value,partColors:{...partColors.value},
    }
    const requestId=await checkoutRequestId(body)
    const res=await api('reservations/create.php',{method:'POST',body:{...body,requestId}})
    if (!res?.reservation?.id) {
      throw new Error('Reservation could not be confirmed. Please try again.')
    }

    saveGuestProfile(name, email)

    reservationReceipt.value = res.reservation
    reserved.value = true
    forgetCheckoutRequest(requestId)

    try {
      const shoesRes = await api('shoes/list.php')
      if (Array.isArray(shoesRes?.shoes)) adminShoes.value = shoesRes.shoes
    } catch (_) {}

    // Broadcast event via BroadcastChannel('kickcraft_reservations_channel')
    if (typeof BroadcastChannel !== 'undefined') {
      try {
        const channel = new BroadcastChannel('kickcraft_reservations_channel')
        channel.postMessage({ type: 'NEW_RESERVATION', reservation: res.reservation })
        channel.close()
      } catch (_) {}
    }
  } catch (err) {
    reservationError.value = err.message || 'Failed to create reservation'
  } finally {
    isSubmitting.value = false
  }
}

// ── View routing & Route Protection ───────────────────────────
function getAttemptedPath() {
  if (typeof window === 'undefined') return '/404'
  let p = window.location.pathname || ''
  p = p.replace(/^\/kickcraft\/?/i, '/')
  const cleanPath = p.replace(/^\/+|\/+$/g, '')
  if (cleanPath && cleanPath !== 'index.html') {
    return '/' + cleanPath
  }
  const hash = window.location.hash.replace(/^#\/?/, '').trim()
  if (hash) {
    return '#' + hash
  }
  return '/404'
}

const notFoundPath = ref(getAttemptedPath())

function redirectMarketplace() {
  clearFilters()
  catalogSource.value = 'seller'
  const pathname = window.location.pathname.replace(/marketplace\/?$/, '')
  window.history.replaceState(window.history.state, '', pathname + window.location.search + '#shop')
  return 'shop'
}

function getInitialView() {
  if (typeof window !== 'undefined') {
    let p = window.location.pathname || ''
    p = p.replace(/^\/kickcraft\/?/i, '/')
    const cleanPath = p.replace(/^\/+|\/+$/g, '')
    const hash = window.location.hash.replace(/^#\/?/, '').trim()

    const target = (cleanPath && cleanPath !== 'index.html') ? cleanPath : hash

    if (target) {
      if (target === 'marketplace') return redirectMarketplace()
      if (['shop', 'studio', 'track', 'seller', 'seller-register'].includes(target)) {
        return target
      }
      if (target === 'admin') {
        return 'login'
      }
      return 'not-found'
    }

    try {
      const saved = localStorage.getItem('kickcraft_view')
      if (saved === 'marketplace') return redirectMarketplace()
      if (saved && ['shop', 'studio', 'admin', 'track', 'seller'].includes(saved)) {
        return saved === 'admin' ? 'login' : saved
      }
    } catch (_) {}
  }
  return 'shop'
}

const view = ref(getInitialView()) // 'shop' | 'studio' | 'login' | 'admin' | 'track' | 'not-found'

function resolveCurrentRoute() {
  if (typeof window === 'undefined') return
  let p = window.location.pathname || ''
  p = p.replace(/^\/kickcraft\/?/i, '/')
  const cleanPath = p.replace(/^\/+|\/+$/g, '')
  const hash = window.location.hash.replace(/^#\/?/, '').trim()
  const target = (cleanPath && cleanPath !== 'index.html') ? cleanPath : hash

  if (target === 'marketplace') {
    view.value = redirectMarketplace()
    notFoundPath.value = ''
    return
  }

  if (!target || target === 'shop') {
    view.value = 'shop'
    notFoundPath.value = ''
    return
  }

  if (['studio', 'track', 'seller', 'seller-register'].includes(target)) {
    view.value = target
    notFoundPath.value = ''
    return
  }

  if (target === 'admin') {
    if (currentUser.value?.role === 'owner') {
      view.value = 'admin'
      notFoundPath.value = ''
    } else if (!currentUser.value) {
      view.value = 'login'
      notFoundPath.value = ''
    } else {
      // Brute force / unauthorized attempt to access admin
      notFoundPath.value = cleanPath ? `/${cleanPath}` : `#${hash}`
      view.value = 'not-found'
    }
    return
  }

  // Any other URL attempted by user
  notFoundPath.value = cleanPath ? `/${cleanPath}` : `#${hash}`
  view.value = 'not-found'
}

watch(view, (newView) => {
  if (typeof window !== 'undefined' && newView) {
    if (newView === 'not-found') {
      try {
        localStorage.removeItem('kickcraft_view')
      } catch (_) {}
      return
    }
    const route = newView === 'login' ? 'admin' : newView
    if (window.location.hash !== `#${route}`) {
      window.location.hash = route
    }
    try {
      localStorage.setItem('kickcraft_view', route)
    } catch (_) {}
    if (newView === 'studio') maybeShow3DGuide()
  }
}, { immediate: true })

function goToAdmin() {
  notFoundPath.value = ''
  view.value = 'admin'
  scrollToTop()
}

async function handleLogout() {
  try {
    await api('auth/logout.php', { method: 'POST' })
  } catch (_) {}
  currentUser.value = null
  loginEmail.value = ''
  loginPassword.value = ''
  try {
    localStorage.removeItem('kickcraft_view')
  } catch (_) {}
  goToShop()
}

function requestLogout() {
  confirmModal.value = {
    show: true,
    title: 'Sign Out of KickCraft?',
    message: 'You will be signed out of KickCraft.',
    confirmText: 'Sign Out',
    cancelText: 'Stay Logged In',
    variant: 'default',
    icon: 'logout',
    onConfirm: () => {
      handleLogout()
    },
  }
}

// ── Auth state ────────────────────────────────────────────────
const loginEmail = ref('')
const loginPassword = ref('')
const showLoginPassword = ref(false)
const loginRemember = ref(false)
const loginFeedback = ref('')
const loginError = ref('')
const isLoggingIn = ref(false)

async function handleLoginSubmit() {
  loginError.value = ''
  loginFeedback.value = ''
  if (!loginEmail.value || !loginPassword.value) {
    loginError.value = 'Please enter both your email and password.'
    return
  }

  isLoggingIn.value = true
  try {
    const res = await api('auth/login.php', {
      method: 'POST',
      body: {
        email: loginEmail.value,
        password: loginPassword.value,
      },
    })
    currentUser.value = res.user
    loginFeedback.value = 'Login successful. Redirecting…'
    setTimeout(() => {
      sellerAuthenticated(res.user)
    }, 400)
  } catch (err) {
    loginError.value = err.message || 'Login failed'
  } finally {
    isLoggingIn.value = false
  }
}

function resetStudioState() {
  customColorInput.cancel()
  partColors.value = {}
  selectedPartId.value = selectedParts.value[0]?.id || 'upper'
  selectedSize.value = sizes.value.includes(9) ? 9 : sizes.value[0]
  studioSection.value = 'parts'
  resetStudioCamera()
  modelReady.value = false
  modelError.value = ''
  reserved.value = false
  reservationReceipt.value = null
  reservationError.value = ''
}

function goToStudio(shoeId) {
  if (catalogLoaded.value && !adminShoes.value.some(shoe=>shoe.id===shoeId)) {catalogError.value='This shoe is no longer available.';return}
  selectedShoeId.value = shoeId
  resetStudioState()
  notFoundPath.value = ''
  view.value = 'studio'
  scrollToTop()
}

function goToShop() {
  catalogSource.value='all'
  selectedShoeId.value = SHOES[0].id
  resetStudioState()
  notFoundPath.value = ''
  view.value = 'shop'
  scrollToTop()
}

function browseSellerDesigns() {
  clearFilters()
  catalogSource.value = 'seller'
  document.getElementById('shop-catalog')?.scrollIntoView({block:'start'})
}

function scrollToTop() {
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
</script>

<template>
  <div class="kc-app min-h-screen text-foreground">

    <!-- ── Header ───────────────────────────────────────────── -->
    <header class="kc-header border-b border-border bg-card">
      <div class="kc-header-inner mx-auto flex min-h-[76px] max-w-[1760px] flex-wrap items-center justify-between gap-3 py-3 sm:flex-nowrap sm:py-0 px-5 lg:px-10">
        <button
          class="flex items-center gap-3 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
          @click="goToShop"
        >
          <span class="grid size-8 place-items-center rounded-md bg-[#1f5bff] text-xs font-black text-white">K</span>
          <span class="font-display text-base font-extrabold tracking-[-0.03em] text-[#141923]">KickCraft</span>
        </button>
        <nav class="flex min-h-8 flex-wrap items-center gap-4 text-[13px] font-semibold sm:gap-7" aria-label="Main navigation">
          <!-- Shop link (hide when in admin to avoid redundant buttons) -->
          <button
            v-if="view !== 'admin'"
            type="button"
            class="flex h-full items-center border-b-2 border-transparent transition-colors duration-150 hover:text-[#1f5bff] focus-visible:outline-2 focus-visible:outline-ring"
            :class="view === 'shop' ? '!border-[#1f5bff] text-[#141923]' : 'text-[#5b6475]'"
            @click="goToShop"
          >
            Shop
          </button>

          <button
            v-if="view !== 'admin'"
            type="button"
            class="flex h-full items-center border-b-2 border-transparent transition-colors duration-150 hover:text-[#1f5bff] focus-visible:outline-2 focus-visible:outline-ring"
            :class="view === 'track' ? '!border-[#1f5bff] text-[#141923]' : 'text-[#5b6475]'"
            @click="goToTrackReservation"
          >
            <span class="sm:hidden">Track</span>
            <span class="hidden sm:inline">Track reservation</span>
          </button>

          <!-- Studio active tab label (if in studio) -->
          <span v-if="view === 'studio'" class="hidden h-full items-center border-b-2 border-[#1f5bff] text-[#141923] sm:flex">
            Design studio
          </span>

          <!-- Admin link is visible only inside an authenticated owner session. -->
          <button
            v-if="currentUser?.role === 'owner'"
            type="button"
            class="flex h-full items-center border-b-2 border-transparent transition-colors duration-150 hover:text-[#1f5bff] focus-visible:outline-2 focus-visible:outline-ring"
            :class="view === 'admin' ? '!border-[#1f5bff] text-[#141923]' : 'text-[#5b6475]'"
            @click="goToAdmin"
          >
            Admin Portal
          </button>

          <a v-if="currentUser?.role !== 'owner'" href="#seller" class="text-[#5b6475] transition-colors hover:text-[#1f5bff]">{{currentUser?.role==='seller'?'Seller Studio':'Sell with us'}}</a>
          <!-- User session / Auth buttons -->
          <template v-if="currentUser">
            <span class="hidden text-xs text-[#5b6475] sm:inline">
              {{ currentUser.email }}
            </span>
            <button
              type="button"
              class="text-xs font-semibold text-[#5b6475] transition-colors hover:text-[#c43d2b]"
              @click="requestLogout"
            >
              Sign out
            </button>
          </template>
        </nav>
      </div>
    </header>

    <div
      v-if="catalogError && ['shop', 'studio', 'track'].includes(view)"
      role="alert"
      class="border-b border-[#e7beb7] bg-[#fdf1ef]"
    >
      <div class="mx-auto flex max-w-[1760px] flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm text-[#9c2f21] lg:px-10">
        <p><strong>Using built-in catalog.</strong> {{ catalogError }}</p>
        <Button variant="outline"
          type="button"
          :disabled="catalogLoading"
          class="border border-[#c43d2b] px-3 py-1.5 text-xs font-bold text-[#9c2f21] hover:bg-[#c43d2b] hover:text-white disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#c43d2b]"
          @click="loadCatalog"
        >
          {{ catalogLoading ? 'Retrying…' : 'Retry connection' }}
        </Button>
      </div>
    </div>

    <Transition name="kc-view" mode="out-in">
    <!-- ══════════════════════════════════════════════════════ -->
    <!-- SHOP VIEW                                              -->
    <!-- ══════════════════════════════════════════════════════ -->
    <main v-if="view === 'shop'" key="shop" class="kc-storefront mx-auto max-w-[1760px] px-5 py-7 lg:px-10 lg:py-9">

      <!-- The product is the hero: a real, interactive local 3D shoe. -->
      <section v-if="view==='shop'" class="kc-shop-intro" aria-labelledby="shop-heading">
        <div class="kc-intro-copy">
          <h1 id="shop-heading" class="font-display text-[#141923]">Your pair. Built in 3D.</h1>
          <p class="mt-4 max-w-md text-[15px] leading-6 text-muted-foreground">Recolor every part of the shoe, choose your US size, and reserve for store pickup. Pay when you collect.</p>
          <div class="mt-6 flex flex-wrap gap-3">
            <Button type="button" size="lg" @click="goToStudio(SHOES[0].id)">Start designing</Button>
            <Button type="button" size="lg" variant="outline" @click="browseSellerDesigns">Browse seller designs</Button>
          </div>
          <p class="mt-3.5 text-xs text-muted-foreground">No account needed to reserve. Pay when you collect.</p>
        </div>
        <div class="kc-intro-preview kc-specimen-stage">
          <span class="kc-specimen-tick tl" aria-hidden="true" />
          <span class="kc-specimen-tick tr" aria-hidden="true" />
          <span class="kc-specimen-tick bl" aria-hidden="true" />
          <span class="kc-specimen-tick br" aria-hidden="true" />
          <model-viewer
            class="hero-model absolute inset-0"
            :src="SHOES[0].src"
            :alt="`Interactive 3D preview of ${SHOES[0].name}`"
            camera-controls
            :auto-rotate="heroAutoRotate ? true : undefined"
            rotation-per-second="16deg"
            touch-action="pan-y"
            shadow-intensity="1.15"
            shadow-softness="0.9"
            exposure="1.05"
            environment-image="neutral"
            camera-orbit="35deg 75deg 88%"
            interaction-prompt="auto"
            @load="heroModelReady = true"
            @error="heroModelReady = true"
          />
          <div v-if="!heroModelReady" class="pointer-events-none absolute inset-0 animate-pulse bg-[#18263b]" role="status" aria-label="Loading 3D shoe preview" />
          <button
            type="button"
            class="absolute right-5 top-5 z-10 rounded-md border border-white/15 bg-[#0b1320]/75 px-3 py-1.5 text-xs font-semibold text-white/90 backdrop-blur-xs transition-colors hover:border-[#1f5bff] hover:bg-[#1f5bff]"
            :aria-pressed="heroAutoRotate"
            @click="heroAutoRotate = !heroAutoRotate"
          >
            {{ heroAutoRotate ? '360° Orbit · On' : '360° Orbit · Off' }}
          </button>
          <p class="pointer-events-none absolute bottom-4 left-5 rounded-md border border-white/10 bg-[#0b1320]/75 px-3 py-1.5 text-xs text-white/80">Drag to rotate · Scroll to zoom</p>
        </div>
      </section>

      <!-- Search & Filters Toolbar -->
      <div id="shop-catalog" class="kc-catalog-toolbar">
        <h2 class="font-display text-[#141923]">Find your next pair</h2>
        <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3 lg:grid-cols-[auto_minmax(16rem,1fr)_auto]">
          <div class="kc-source-tabs col-span-2 flex flex-wrap gap-2 lg:col-span-1" role="group" aria-label="Shoe source">
            <Button variant="outline" v-for="source in [{id:'all',label:'All shoes'},{id:'kickcraft',label:'KickCraft originals'},{id:'seller',label:'Seller designs'}]" :key="source.id" type="button" :aria-pressed="catalogSource===source.id" @click="catalogSource=source.id">{{source.label}}</Button>
          </div>
          <!-- Search input -->
          <div class="relative min-w-0 w-full lg:ml-auto lg:max-w-xl">
            <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-[#5b6475]">
              <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
              </svg>
            </span>
            <Input
              v-model="searchQuery"
              type="text"
              placeholder="Search styles by name or description…"
              class="h-11 w-full border border-border bg-card pl-10 pr-10 text-sm text-[#141923] placeholder-[#828d9e] outline-none transition-colors focus:border-ring focus:ring-1 focus:ring-ring"
              aria-label="Search styles by name or description"
            />
            <Button variant="ghost"
              v-if="searchQuery"
              type="button"
              class="absolute inset-y-0 right-0 flex items-center pr-3 text-[#5b6475] hover:text-[#141923] focus-visible:outline-none"
              aria-label="Clear search"
              @click="searchQuery = ''"
            >
              <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" />
              </svg>
            </Button>
          </div>

          <!-- Results counter -->
          <div class="whitespace-nowrap text-xs font-semibold text-[#5b6475] tabular-nums" role="status" aria-live="polite">
            Showing <span class="font-bold text-[#141923]">{{ filteredCatalog.length }}</span> {{ filteredCatalog.length === 1 ? 'shoe' : 'shoes' }}
          </div>
        </div>


      </div>

      <!-- Catalog loading state -->
      <div v-if="catalogLoading" class="catalog-grid grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" role="status" aria-label="Loading shoe catalog">
        <div v-for="slot in 4" :key="slot" class="animate-pulse rounded-[10px] border border-border bg-card p-3">
          <div class="aspect-[4/3] rounded-md bg-secondary" />
          <div class="space-y-3 pt-4">
            <div class="h-5 w-2/3 rounded bg-[#e8ecf2]" />
            <div class="h-3 w-full rounded bg-[#edf1f6]" />
            <div class="h-3 w-1/2 rounded bg-[#edf1f6]" />
          </div>
        </div>
      </div>

      <!-- Empty state -->
      <div
        v-else-if="filteredCatalog.length === 0"
        class="flex flex-col items-center justify-center rounded-[10px] border border-dashed border-input bg-card px-6 py-16 text-center"
      >
        <div class="mb-4 grid size-12 place-items-center rounded-md border border-border bg-secondary text-[#5b6475]">
          <svg class="size-6" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
          </svg>
        </div>
        <h3 class="font-display text-lg font-bold text-[#141923]">No styles match your search or filter.</h3>
        <p class="mt-1 max-w-sm text-xs text-[#5b6475]">Try another search or choose a different shoe source.</p>
        <Button variant="default"
          type="button"
          class="mt-5"
          @click="clearFilters"
        >
          Clear filters
        </Button>
      </div>

      <!-- Catalog grid -->
      <div v-else class="catalog-grid grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <template v-for="(card, index) in displayCatalog" :key="card.id">
          <div v-if="liveCatalogCount > 0 && index === liveCatalogCount" class="kc-catalog-heading col-span-full mt-5">
            <h2 class="font-display text-2xl font-black tracking-[-0.03em] text-[#141923]">More silhouettes</h2>
            <p class="mt-1 text-sm text-[#5b6475]">Future and temporarily unavailable styles stay visible without blocking today’s choices.</p>
          </div>

          <!-- Live shoe card -->
          <button
            v-if="card.status === 'live'"
            type="button"
            class="kc-catalog-card group flex flex-col text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            @click="goToStudio(card.shoeId)"
            :aria-label="`Customize and reserve ${card.name}`"
          >
            <!-- Thumbnail -->
            <div class="kc-product-stage">
              <ShoeThumbnail :src="card.glbPath || SHOES.find(shoe=>shoe.id===card.shoeId)?.src" :image="card.image" :alt="`${card.name} customizable sneaker`" />
            </div>

            <!-- Card body -->
            <div class="kc-product-details">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <h2 class="font-display flex items-center gap-2 text-lg font-bold leading-snug text-foreground">
                    <span class="inline-block size-2 shrink-0 rounded-full bg-[#c98a3a]" aria-hidden="true" />
                    <span class="truncate">{{ card.name }}</span>
                  </h2>
                  <p v-if="card.storeName" class="mt-1 text-xs font-semibold text-[#5b6475]">{{card.storeName}}</p>
                  <p class="mt-1.5 line-clamp-2 text-sm leading-5 text-muted-foreground">{{ card.subtitle }}</p>
                </div>
                <p class="shrink-0 whitespace-nowrap text-base font-bold text-foreground tabular-nums">{{ card.price }}</p>
              </div>

              <!-- CTA row -->
              <div class="kc-product-action">
                Customize &amp; Reserve
                <svg class="size-4 transition-transform duration-150 group-hover:translate-x-0.5" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
              </div>
            </div>
          </button>

          <!-- Out of Stock or Coming Soon card -->
          <div
            v-else
            class="kc-catalog-card flex flex-col text-left opacity-90"
          >
            <!-- Thumbnail / Placeholder -->
            <div class="kc-product-stage">
              <img
                v-if="card.image"
                :src="card.image"
                :alt="card.name"
                class="h-full w-full object-contain opacity-55 grayscale"
              />
              <div v-else class="text-center text-[#828d9e]">
                <div class="mx-auto grid size-16 place-items-center rounded-md border border-dashed border-input bg-card text-xl font-bold tracking-wider text-[#5b6475]">
                  3D
                </div>
              </div>
              <div
                class="pointer-events-none absolute left-3 top-3 rounded-sm border bg-card px-2.5 py-1 text-xs font-semibold"
                :class="card.status === 'out_of_stock' ? 'border-[#e7beb7] text-[#c43d2b]' : 'border-border text-[#5b6475]'"
              >
                {{ card.status === 'out_of_stock' ? 'Out of Stock' : 'Coming Soon' }}
              </div>
            </div>

            <!-- Card body -->
            <div class="kc-product-details">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <h2 class="font-display text-lg font-bold leading-snug text-foreground">{{ card.name }}</h2>
                  <p class="mt-1.5 line-clamp-2 text-sm leading-5 text-muted-foreground">{{ card.subtitle }}</p>
                </div>
                <p class="shrink-0 whitespace-nowrap text-base font-semibold text-muted-foreground tabular-nums">{{ card.price }}</p>
              </div>

              <!-- Disabled indicator row -->
              <div
                class="kc-product-action select-none"
                :class="card.status === 'out_of_stock' ? 'text-[#c43d2b]' : 'text-[#828d9e]'"
              >
                {{ card.status === 'out_of_stock' ? 'Temporarily Out of Stock' : 'Available Soon' }}
              </div>
            </div>
          </div>
        </template>
      </div>

      <!-- How it works strip -->
      <section v-if="view==='shop'" class="mt-10 grid border-t border-border pt-6 text-foreground sm:grid-cols-3" aria-label="How KickCraft works">
        <div class="p-4"><p class="font-display font-bold">1. Customize</p><p class="mt-1 text-sm text-muted-foreground">Color each editable part of your shoe.</p></div>
        <div class="p-4"><p class="font-display font-bold">2. Inspect</p><p class="mt-1 text-sm text-muted-foreground">Rotate and zoom the 3D model before choosing a size.</p></div>
        <div class="p-4"><p class="font-display font-bold">3. Reserve</p><p class="mt-1 text-sm text-muted-foreground">Place your design reservation for in-store pickup.</p></div>
      </section>
    </main>

    <!-- ══════════════════════════════════════════════════════ -->
    <!-- STUDIO VIEW — viewport-locked, right panel scrollable  -->
    <!-- ══════════════════════════════════════════════════════ -->
    <div
      v-else-if="view === 'studio'"
      key="studio"
      class="kc-studio kc-page px-4 pb-24 pt-5 sm:px-6 lg:px-10 lg:pb-6"
    >
      <!-- Studio Breadcrumb -->
      <nav class="mb-3 flex items-center gap-2 text-xs font-bold text-[#5b6475]" aria-label="Studio Breadcrumb">
        <Button variant="ghost" type="button" class="transition-colors hover:text-[#141923] hover:underline" @click="goToShop">
          ← Back to Catalog
        </Button>
        <span class="hidden text-border lg:inline">/</span>
        <span class="hidden text-[#141923] lg:inline">{{ selectedShoe.name }}</span>
      </nav>

      <!-- Compact title row -->
      <div class="mb-4 flex flex-wrap items-end justify-between gap-3 shrink-0">
        <div>
          <h1 class="font-display text-2xl font-black leading-tight tracking-[-0.03em] text-[#141923] sm:text-3xl">{{ selectedShoe.name }}</h1>
        </div>
      </div>

      <!-- Studio panel: 3D viewer + customization -->
      <section class="studio-workspace">

        <!-- 3D viewer — Prussian Atelier specimen stage -->
        <div class="studio-preview kc-specimen-stage">
          <span class="kc-specimen-tick tl" aria-hidden="true" />
          <span class="kc-specimen-tick tr" aria-hidden="true" />
          <span class="kc-specimen-tick bl" aria-hidden="true" />
          <span class="kc-specimen-tick br" aria-hidden="true" />
          <model-viewer
            class="studio-model"
            ref="modelViewer"
            :src="selectedShoe.src"
            :alt="`Interactive customizable 3D ${selectedShoe.name}`"
            camera-controls
            :auto-rotate="studioAutoRotate ? true : undefined"
            rotation-per-second="18deg"
            :camera-orbit="studioCameraOrbit"
            interpolation-decay="120"
            touch-action="pan-y"
            shadow-intensity="1.15"
            shadow-softness="0.9"
            exposure="1.05"
            environment-image="neutral"
            interaction-prompt="auto"
            style="width:100%;height:100%;position:absolute;inset:0;"
            @load="handleModelLoad"
            @error="handleModelError"
          />

          <div v-if="!modelReady && !modelError" class="pointer-events-none absolute inset-0 animate-pulse bg-[#18263b]" role="status" aria-label="Loading customizable shoe">
            <div class="absolute inset-x-[14%] top-[34%] h-40 rounded-lg border border-white/10 bg-white/5" />
            <div class="absolute bottom-6 left-6 space-y-2">
              <div class="h-3 w-40 rounded bg-white/15" />
              <div class="h-3 w-24 rounded bg-white/10" />
            </div>
          </div>

          <div v-if="modelError" class="absolute inset-0 grid place-items-center bg-[#111c2d] p-8" role="alert">
            <div class="max-w-md rounded-md border border-[#e7beb7] bg-card p-5 text-[#141923]">
              <h2 class="font-display text-lg font-bold">3D model unavailable</h2>
              <p class="mt-2 text-sm leading-6 text-[#5b6475]">{{ modelError }}</p>
            </div>
          </div>

          <aside v-if="modelReady && show3DGuide" class="kc-modal-panel absolute right-5 top-5 z-20 w-64 rounded-lg border border-border bg-card p-4 text-sm text-[#141923] shadow-sm" aria-label="3D controls guide">
            <div class="flex items-start justify-between gap-4">
              <h2 class="font-display font-bold text-[#141923]">Use the 3D studio</h2>
              <Button variant="ghost" type="button" class="text-lg leading-none text-[#5b6475] hover:text-[#141923]" aria-label="Dismiss 3D guide" @click="dismiss3DGuide">×</Button>
            </div>
            <ul class="mt-3 space-y-2 text-xs leading-5 text-[#5b6475]">
              <li><strong class="text-[#141923]">Drag</strong> to rotate the shoe.</li>
              <li><strong class="text-[#141923]">Scroll</strong> to inspect details.</li>
              <li><strong class="text-[#141923]">Choose a part</strong> to highlight it.</li>
            </ul>
            <Button variant="default" type="button" class="mt-4 h-9 w-full text-xs font-bold" @click="dismiss3DGuide">Start designing</Button>
          </aside>

          <!-- Top-left specimen controls -->
          <div class="absolute left-5 top-5 z-10 flex flex-wrap items-center gap-2">
            <div class="pointer-events-none flex items-center gap-2 rounded-md border border-white/15 bg-[#0b1320]/80 px-3 py-1.5 text-xs font-semibold text-white/90">
              <span class="size-2 rounded-full" :class="modelReady ? 'bg-[#34b375]' : 'bg-[#8aa4cc]'" />
              {{ modelReady ? '3D model ready' : 'Preparing model' }}
            </div>
            <button
              type="button"
              :disabled="!modelReady"
              :aria-pressed="studioAutoRotate"
              class="rounded-md border px-3 py-1.5 text-xs font-semibold transition-colors disabled:opacity-40"
              :class="studioAutoRotate ? 'border-[#1f5bff] bg-[#1f5bff] text-white' : 'border-white/15 bg-[#0b1320]/80 text-white/90 hover:border-white/35 hover:bg-[#1a2b44]'"
              @click="studioAutoRotate = !studioAutoRotate"
            >
              Turntable
            </button>
            <button
              type="button"
              :disabled="!modelReady || customizedCount === 0"
              class="rounded-md border border-white/15 bg-[#0b1320]/80 px-3 py-1.5 text-xs font-semibold text-white/90 transition-colors hover:border-white/35 hover:bg-[#1a2b44] disabled:opacity-40"
              @click="requestResetDesign"
            >
              Reset colors
            </button>
          </div>

          <!-- Bottom-left camera presets & bottom-right zoom -->
          <div class="absolute bottom-5 left-5 right-5 z-10 flex flex-wrap items-center justify-between gap-2">
            <div class="inline-flex items-center gap-1 rounded-md border border-white/15 bg-[#0b1320]/80 p-1" role="group" aria-label="Camera angle presets">
              <button
                v-for="preset in [{ id: '3/4', label: '3/4 View' }, { id: 'side', label: 'Side' }, { id: 'top', label: 'Top' }, { id: 'heel', label: 'Heel' }]"
                :key="preset.id"
                type="button"
                :disabled="!modelReady"
                :aria-pressed="studioAnglePreset === preset.id"
                class="rounded px-2.5 py-1 text-xs font-semibold transition-colors disabled:opacity-40"
                :class="studioAnglePreset === preset.id ? 'bg-[#1f5bff] text-white' : 'text-white/80 hover:bg-white/10 hover:text-white'"
                @click="setStudioAngle(preset.id)"
              >
                {{ preset.label }}
              </button>
            </div>
            <div class="inline-flex items-center gap-1 rounded-md border border-white/15 bg-[#0b1320]/80 p-1">
              <button type="button" :disabled="!modelReady" aria-label="Zoom in" class="grid size-7 place-items-center rounded text-sm font-bold text-white/85 hover:bg-white/10 disabled:opacity-40" @click="adjustStudioZoom(-10)">+</button>
              <button type="button" :disabled="!modelReady" aria-label="Zoom out" class="grid size-7 place-items-center rounded text-sm font-bold text-white/85 hover:bg-white/10 disabled:opacity-40" @click="adjustStudioZoom(10)">−</button>
              <button type="button" :disabled="!modelReady" aria-label="Reset camera view" class="rounded px-2 py-1 text-xs font-semibold text-white/85 hover:bg-white/10 disabled:opacity-40" @click="resetStudioCamera">Reset</button>
            </div>
          </div>
        </div>

        <!-- Right panel — customization controls -->
        <div class="studio-inspector">
          <!-- Product header -->
          <div class="studio-product-heading shrink-0 border-b border-border px-5 py-4">
            <div class="flex items-start justify-between gap-4">
              <div>
                <h2 class="font-display text-lg font-bold text-foreground">Customize your pair</h2>
              </div>
              <p class="shrink-0 text-xl font-black text-[#1f5bff] tabular-nums">{{ selectedShoe.formattedPrice || selectedShoe.price }}</p>
            </div>
          </div>

          <!-- Customization controls -->
          <StudioSections v-model="studioSection" />
          <div class="studio-controls">
            <div v-show="studioSection === 'parts'" class="studio-section space-y-5">
            <!-- Colorway presets -->
            <details class="rounded-md border border-border p-3"><summary class="cursor-pointer text-sm font-semibold">Try a colorway <span class="font-normal text-muted-foreground">(optional)</span></summary>
            <fieldset :disabled="!modelReady" class="mt-3">
              <legend class="sr-only">Start with a colorway</legend>
              <div class="grid grid-cols-2 gap-2">
                <Button variant="outline"
                  v-for="preset in productPresets"
                  :key="preset.name"
                  type="button"
                  class="flex min-h-10 items-center justify-between border border-border bg-white px-3 text-left text-xs font-semibold hover:border-input disabled:opacity-50"
                  @click="applyColorway(preset)"
                >
                  {{ preset.name }}
                  <span class="flex" aria-hidden="true">
                    <span v-for="color in preset.colors" :key="color.value" class="size-3 border border-black/15" :style="{ backgroundColor: color.value }" />
                  </span>
                </Button>
              </div>
            </fieldset></details>

            <!-- Part selector -->
            <fieldset :disabled="!modelReady">
              <div class="mb-3 flex items-center justify-between gap-4">
                <legend class="font-display text-base font-bold">Customize part</legend>
                <span class="text-xs font-semibold text-muted-foreground">Editing: {{ selectedPart.label }}</span>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <Button variant="outline"
                  v-for="part in selectedParts"
                  :key="part.id"
                  type="button"
                  class="flex min-h-10 items-center justify-between border px-3 text-left text-sm font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                  :class="selectedPartId === part.id ? 'border-[#1f5bff] bg-[#eff4ff] text-[#111c2d] ring-1 ring-[#1f5bff]' : 'border-border bg-white hover:border-input'"
                  :aria-pressed="selectedPartId === part.id"
                  @mouseenter="highlightSelectedPart(part)"
                  @mouseleave="highlightSelectedPart()"
                  @focus="highlightSelectedPart(part)"
                  @blur="highlightSelectedPart()"
                  @click="selectPart(part)"
                >
                  <span class="truncate">{{ part.label }}</span>
                  <span class="size-3.5 shrink-0 rounded-full border border-black/20" :style="{ backgroundColor: partColors[part.id]?.value || '#ffffff' }" />
                </Button>
              </div>
            </fieldset>

            <!-- Color picker -->
            <fieldset :disabled="!modelReady">
              <div class="mb-3 flex items-center justify-between gap-4">
                <legend class="font-display text-base font-bold">Choose color</legend>
                <span class="text-xs font-semibold text-muted-foreground">{{ selectedColor?.name || 'Neutral' }}</span>
              </div>
              <div class="mb-3 flex items-center justify-between gap-3">
                <label class="flex items-center gap-3 text-sm font-semibold">
                  <input type="color" aria-label="Custom shoe color" :value="selectedColor?.value || '#ffffff'" @input="customColorInput($event.target.value)" @change="customColorInput.flush()" class="h-10 w-14 cursor-pointer rounded border border-border bg-white p-1 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring">
                  Pick any color
                </label>
                <output class="font-mono text-xs font-semibold text-muted-foreground">{{ (selectedColor?.value || '#ffffff').toUpperCase() }}</output>
              </div>
              <div class="grid grid-cols-3 gap-2">
                <Button variant="outline"
                  v-for="color in shoeColors"
                  :key="color.name"
                  type="button"
                  class="flex min-h-11 items-center gap-2 border bg-white px-2.5 text-left text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                  :class="selectedColor?.value === color.value ? 'border-[#1f5bff] bg-[#eff4ff] ring-2 ring-[#1f5bff]/25' : 'border-border hover:border-input'"
                  :aria-pressed="selectedColor?.value === color.value"
                  @click="chooseColor(color)"
                >
                  <span class="size-5 shrink-0 rounded-sm border border-black/15" :style="{ backgroundColor: color.value }" />
                  <span class="truncate">{{ color.name }}</span>
                </Button>
              </div>
            </fieldset>

            </div>
            <!-- Reset / summary row -->
            <div class="flex items-center justify-between border-y border-border py-3 text-sm">
              <span><strong>{{ customizedCount }}</strong> of {{ selectedParts.length }} parts styled</span>
              <Button variant="ghost"
                type="button"
                class="font-semibold text-[#1f5bff] underline underline-offset-4 disabled:cursor-not-allowed disabled:text-muted-foreground/50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                :disabled="!modelReady || customizedCount === 0"
                @click="requestResetDesign"
              >Reset design</Button>
            </div>

            <div v-show="studioSection === 'size'" class="studio-section">
            <!-- Size selector -->
            <fieldset>
              <div class="mb-3 flex items-center justify-between">
                <legend class="font-display text-base font-bold">Select size</legend>
                <span class="text-xs text-muted-foreground">US sizing</span>
              </div>
              <div class="grid grid-cols-5 gap-2">
                <Button variant="outline"
                  v-for="size in sizes"
                  :key="size"
                  type="button"
                  class="h-10 border text-sm font-bold tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                  :class="selectedSize === size ? 'border-[#1f5bff] bg-[#eff4ff] text-[#111c2d] ring-1 ring-[#1f5bff]' : 'border-border bg-white hover:border-input'"
                  :aria-pressed="selectedSize === size"
                  @click="selectedSize = size"
                >{{ size }}</Button>
              </div>
            </fieldset>
          </div>

          </div>
          <!-- Reservation CTA — pinned to bottom of panel -->
          <div class="studio-reserve shrink-0 border-t border-border bg-card px-5 py-4">
            <div class="mb-3 flex items-start justify-between gap-4 text-sm">
              <div>
                <p class="font-display font-bold text-[#141923]">Design summary</p>
                <p class="mt-1 text-xs text-muted-foreground tabular-nums">Pickup reservation · US {{ selectedSize }} · {{ customizedCount }} parts styled</p>
              </div>
              <div class="flex flex-wrap justify-end gap-1" aria-label="Selected part colors">
                <span v-for="part in selectedParts" :key="part.id" class="size-4 rounded-xs border border-black/15" :style="{ backgroundColor: partColors[part.id]?.value || '#ffffff' }" :title="part.label" />
              </div>
            </div>
            <label class="mb-3 flex items-center gap-2 cursor-pointer select-none text-xs text-muted-foreground">
              <input
                v-model="rememberGuestProfile"
                type="checkbox"
                class="size-4 accent-[#1f5bff]"
              />
              <span>Remember my contact details on this device</span>
            </label>
            <Button variant="default"
              type="button"
              class="h-12 w-full bg-[#1f5bff] px-5 font-bold text-white hover:bg-[#1647cc] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
              @click="openReservation"
            >Reserve this design</Button>
          </div>
        </div>
      </section>

      <details class="mt-5 rounded-lg border border-border bg-card p-4 text-sm">
        <summary class="cursor-pointer font-semibold">Shoe details and pickup location</summary>
        <p class="mt-3 text-muted-foreground">{{ selectedShoe.description }}</p>
        <p class="mt-2">{{ selectedParts.length }} editable parts. Original details stay intact.</p>
        <p class="mt-2 font-semibold">{{ selectedShoe.storeName || 'KickCraft Flagship Studio' }}</p>
        <p class="text-muted-foreground">{{ selectedShoe.pickupAddress || 'Contact the pickup desk for directions' }}</p>
        <p class="mt-2 text-muted-foreground">Store pickup. Pay when you collect your pair.</p>
      </details>

      <div class="studio-mobile-reserve fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card p-3 lg:hidden">
        <div class="mx-auto flex max-w-[1760px] items-center gap-3">
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-bold text-[#141923]">{{ selectedShoe.name }} · US {{ selectedSize }}</p>
            <p class="truncate text-xs text-muted-foreground">{{ customizedCount }} parts styled</p>
          </div>
          <Button variant="default"
            type="button"
            class="h-11 shrink-0 bg-[#1f5bff] px-5 text-sm font-bold text-white hover:bg-[#1647cc] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            @click="openReservation"
          >Reserve</Button>
        </div>
      </div>

    </div>

    <!-- ══════════════════════════════════════════════════════ -->
    <!-- OWNER ADMIN PORTAL VIEW                                 -->
    <!-- ══════════════════════════════════════════════════════ -->
    <AdminPanel
      v-else-if="view === 'admin'"
      key="admin"
      :current-user="currentUser"
      @back-to-shop="goToShop"
      @open-studio="goToStudio"
      @shoes-changed="onShoesChanged"
    />

    <div v-else-if="['seller','seller-register'].includes(view)" key="seller">
      <SellerDashboard v-if="currentUser?.role==='seller'" :key="currentUser.id" :user="currentUser" @changed="loadCatalog" @signed-out="currentUser=null" />
      <main v-else-if="currentUser?.role==='owner'" class="mx-auto max-w-2xl p-8"><p>You are signed in as owner. Use Seller applications in the Admin Portal to review studios.</p><Button variant="outline" class="mt-4 border p-3" @click="goToAdmin">Open Admin Portal</Button></main>
      <SellerAccess v-else :key="view" :register="view==='seller-register'" @authenticated="sellerAuthenticated" />
    </div>

    <!-- ══════════════════════════════════════════════════════ -->
    <!-- LOGIN VIEW                                             -->
    <!-- ══════════════════════════════════════════════════════ -->
    <main v-else-if="view === 'login'" key="login" class="mx-auto max-w-md px-5 py-12 lg:py-16">
      <div class="rounded-lg border border-border bg-card p-6 sm:p-8">

        <!-- Back to shop link -->
        <Button variant="ghost"
          type="button"
          class="mb-6 inline-flex items-center gap-1.5 text-xs font-semibold text-muted-foreground transition-colors hover:text-[#141923] focus-visible:outline-2 focus-visible:outline-ring"
          @click="goToShop"
        >
          <svg class="size-3.5" viewBox="0 0 14 14" fill="none" aria-hidden="true">
            <path d="M9 2L4 7l5 5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
          Back to shop
        </Button>

        <!-- Header -->
        <div class="border-b border-border pb-4">
          <div class="flex items-center gap-2">
            <span class="grid size-7 place-items-center rounded-md bg-[#1f5bff] text-xs font-black text-white">K</span>
            <span class="font-display text-base font-extrabold tracking-[-0.03em]">KickCraft</span>
          </div>
          <h1 class="font-display mt-3 text-2xl font-black tracking-[-0.03em] text-[#141923]">
            Owner Portal
          </h1>
          <p class="mt-1 text-xs text-muted-foreground">
            Sign in to manage reservations, shoes, and administrator accounts.
          </p>
        </div>

        <!-- Feedback alerts -->
        <div v-if="loginFeedback" class="mt-4 rounded-md border border-[#3f7652]/30 bg-[#edf5f0] p-3 text-xs text-[#2a593a]">
          {{ loginFeedback }}
        </div>
        <div v-if="loginError" class="mt-4 rounded-md border border-[#e7beb7] bg-[#fdf1ef] p-3 text-xs text-[#9c2f21]">
          {{ loginError }}
        </div>

        <!-- Login form -->
        <form class="mt-5 space-y-4" @submit.prevent="handleLoginSubmit">
          <label class="block">
            <span class="mb-1.5 block text-xs font-bold text-[#141923]">Email address</span>
            <Input
              v-model="loginEmail"
              required
              type="email"
              autocomplete="email"
              placeholder="owner@kickcraft.local"
              class="h-11 w-full border border-input bg-white px-3 text-sm outline-none transition-colors focus:border-ring focus:ring-1 focus:ring-ring"
            />
          </label>

          <label class="block">
            <div class="mb-1.5 flex items-center justify-between">
              <span class="text-xs font-bold text-[#141923]">Password</span>
            </div>
            <div class="relative">
              <Input
                v-model="loginPassword"
                required
                :type="showLoginPassword ? 'text' : 'password'"
                autocomplete="current-password"
                placeholder="••••••••"
                class="h-11 w-full border border-input bg-white px-3 pr-10 text-sm outline-none transition-colors focus:border-ring focus:ring-1 focus:ring-ring"
              />
              <Button variant="ghost"
                type="button"
                class="absolute inset-y-0 right-0 flex items-center px-3 text-muted-foreground hover:text-[#141923] focus-visible:outline-2 focus-visible:outline-ring"
                :aria-label="showLoginPassword ? 'Hide password' : 'Show password'"
                @click="showLoginPassword = !showLoginPassword"
              >
                <svg v-if="!showLoginPassword" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                  <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
                <svg v-else class="size-4 text-[#1f5bff]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18" />
                </svg>
              </Button>
            </div>
          </label>

          <div class="flex items-center justify-between text-xs">
            <label class="flex items-center gap-2 cursor-pointer select-none">
              <input v-model="loginRemember" type="checkbox" class="size-4 accent-[#1f5bff]" />
              <span class="text-muted-foreground">Remember me</span>
            </label>
          </div>

          <Button variant="default"
            type="submit"
            :disabled="isLoggingIn"
            class="h-12 w-full bg-[#111c2d] font-bold text-white transition-colors hover:bg-[#1f5bff] disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-ring"
          >
            {{ isLoggingIn ? 'Signing in…' : 'Sign In to Owner Portal' }}
          </Button>
        </form>

      </div>
    </main>

    <!-- ══════════════════════════════════════════════════════ -->
    <!-- TRACK RESERVATION VIEW                                 -->
    <!-- ══════════════════════════════════════════════════════ -->
    <main v-else-if="view === 'track'" key="track" class="tracking-page mx-auto px-5 py-8 lg:px-8 lg:py-10">
      <Button variant="ghost"
        type="button"
        class="mb-6 text-xs font-bold text-muted-foreground hover:text-[#141923] focus-visible:outline-2 focus-visible:outline-ring"
        @click="goToShop"
      >
        ← Back to shop
      </Button>

      <div class="tracking-workspace" :class="{'has-result':!!trackedReservation}">
        <form class="tracking-form rounded-lg border border-border bg-card p-6" @submit.prevent="lookupReservation">
          <h1 class="font-display text-2xl font-black tracking-tight text-[#141923]">Track reservation</h1>
          <p class="mt-2 text-sm leading-6 text-muted-foreground">Enter receipt reference and reservation email.</p>

          <label class="mt-6 block">
            <span class="mb-1.5 block text-xs font-bold text-[#141923]">Receipt reference</span>
            <Input
              v-model="trackReceiptId"
              required
              autocomplete="off"
              placeholder="KC-2026-1234"
              class="h-11 w-full border border-input px-3 font-mono text-sm uppercase outline-none focus:border-[#1f5bff]"
            />
          </label>
          <label class="mt-4 block">
            <span class="mb-1.5 block text-xs font-bold text-[#141923]">Email address</span>
            <Input
              v-model="trackEmail"
              required
              type="email"
              autocomplete="email"
              placeholder="name@example.com"
              class="h-11 w-full border border-input px-3 text-sm outline-none focus:border-[#1f5bff]"
            />
          </label>
          <p v-if="trackError" role="alert" class="mt-4 rounded-md border border-[#e7beb7] bg-[#fdf1ef] p-3 text-xs text-[#9c2f21]">
            {{ trackError }}
          </p>
          <Button variant="default"
            type="submit"
            :disabled="trackLoading"
            class="mt-5 h-11 w-full bg-[#111c2d] text-sm font-bold text-white hover:bg-[#1f5bff] disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f5bff]"
          >
            {{ trackLoading ? 'Checking…' : 'Check status' }}
          </Button>
        </form>

        <section v-if="trackedReservation" class="tracking-result rounded-lg border border-border bg-card p-6" aria-label="Reservation details">
          <div v-if="trackedReservation">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-border pb-5">
              <div>
                <p class="font-mono text-sm font-black text-[#141923]">{{ trackedReservation.id }}</p>
                <p class="mt-1 text-sm text-muted-foreground">{{ trackedReservation.shoeName }} · US {{ trackedReservation.size }}</p>
              </div>
              <span
                class="rounded-sm border px-2.5 py-1 text-xs font-bold"
                :class="[
                  getReservationStatusBadge(trackedReservation.status).bgClass,
                  getReservationStatusBadge(trackedReservation.status).textClass,
                  getReservationStatusBadge(trackedReservation.status).borderClass,
                ]"
              >
                {{ getReservationStatusBadge(trackedReservation.status).label }}
              </span>
            </div>
            <div v-if="trackedReservation.status === 'cancelled'" class="mt-5 rounded-md border border-[#e7beb7] bg-[#fdf1ef] p-4 text-[#9c2f21]">
              <p class="text-sm font-bold">Reservation cancelled</p>
              <p class="mt-1 text-xs leading-5">{{ trackedReservation.notes || 'This reservation is no longer scheduled for pickup.' }}</p>
            </div>
            <ol v-else class="mt-5 grid gap-px overflow-hidden rounded-md bg-border sm:grid-cols-4" aria-label="Reservation progress">
              <li
                v-for="(step, index) in trackingSteps"
                :key="step.status"
                class="min-h-24 p-4 transition-colors"
                :class="index === trackingStepIndex ? 'bg-[#111c2d] text-white' : index < trackingStepIndex ? 'bg-[#eff4ff] text-[#141923]' : 'bg-[#f4f6f9] text-[#5b6475]'"
                :aria-current="index === trackingStepIndex ? 'step' : undefined"
              >
                <div class="flex items-start gap-3 sm:block">
                  <span class="grid size-6 shrink-0 place-items-center rounded-sm border border-current text-xs font-black">{{ index < trackingStepIndex ? '✓' : index + 1 }}</span>
                  <div class="sm:mt-3">
                    <p class="text-sm font-bold">{{ step.label }}</p>
                    <p class="mt-0.5 text-xs opacity-75">{{ step.detail }}</p>
                  </div>
                </div>
              </li>
            </ol>
            <dl class="grid gap-px bg-border sm:grid-cols-1">
              <div class="bg-card py-4">
                <dt class="text-xs font-bold text-muted-foreground">Pickup schedule &amp; store</dt>
                <dd class="mt-1 text-sm font-semibold text-[#141923] tabular-nums">{{ trackedReservation.pickupDate }}<br>{{trackedReservation.pickupStore}}<br>{{trackedReservation.pickupAddress}}</dd>
              </div>
            </dl>
            <div v-if="Object.keys(trackedReservation.partColors || {}).length" class="border-t border-border py-4">
              <p class="text-xs font-bold text-muted-foreground">Reserved colors</p>
              <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-2">
                <li v-for="(color, partId) in trackedReservation.partColors" :key="partId" class="flex items-center gap-2 text-xs font-semibold text-[#141923]">
                  <span class="size-4 rounded-xs border border-black/15" :style="{ backgroundColor: color.value }" />
                  {{ color.name }}
                </li>
              </ul>
            </div>
            <Button variant="outline"
              v-if="trackedReservation.status === 'pending'"
              type="button"
              class="mt-5 border border-[#c43d2b] px-4 py-2 text-xs font-bold text-[#c43d2b] hover:bg-[#c43d2b] hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#c43d2b]"
              @click="requestCancelTrackedReservation"
            >
              Cancel reservation
            </Button>
          </div>
        </section>
      </div>
      <p class="sr-only" role="status">{{trackLoading?'Checking reservation…':trackedReservation?'Reservation details loaded.':''}}</p>
    </main>

    <!-- ══════════════════════════════════════════════════════ -->
    <!-- 404 NOT FOUND / BRUTE-FORCE PROTECTION VIEW            -->
    <!-- ══════════════════════════════════════════════════════ -->
    <main v-else-if="view === 'not-found'" key="not-found" class="mx-auto max-w-2xl px-5 py-16 lg:py-24">
      <div class="rounded-lg border border-border bg-card p-8 sm:p-12">
        <div class="inline-flex items-center gap-2 rounded-sm border border-[#e7beb7] bg-[#fdf1ef] px-3 py-1 font-mono text-xs font-bold uppercase tracking-widest text-[#c43d2b]">
          <span>404 · Page Not Found</span>
        </div>

        <h1 class="font-display mt-6 text-6xl font-black tracking-tight text-[#141923] sm:text-7xl">
          404
        </h1>

        <h2 class="font-display mt-2 text-xl font-black tracking-tight text-[#141923] sm:text-2xl">
          Silhouette or Route Not Located
        </h2>

        <div class="mt-5 rounded-md border border-border bg-[#f4f6f9] p-4 font-mono text-xs text-muted-foreground">
          <span class="block font-bold text-[#141923]">Attempted Destination:</span>
          <code class="mt-1 block break-all text-sm font-bold text-[#c43d2b]">{{ notFoundPath || '/admin' }}</code>
        </div>

        <p class="mt-5 text-sm leading-relaxed text-muted-foreground">
          The address you requested does not exist or requires authenticated owner privileges. URL manipulation and unauthorized route tampering are restricted.
        </p>

        <div class="mt-8 flex flex-wrap items-center gap-3 border-t border-border pt-6">
          <Button variant="default"
            type="button"
            class="h-11 bg-[#111c2d] px-6 text-xs font-bold text-white hover:bg-[#1f5bff]"
            @click="goToShop"
          >
            ← Return to Catalog
          </Button>
          <Button variant="outline"
            type="button"
            class="h-11 px-5 text-xs font-bold"
            @click="goToStudio('kickcraft-one')"
          >
            Open 3D Studio
          </Button>
        </div>
      </div>
    </main>
    </Transition>

    <!-- ── Footer ───────────────────────────────────────────── -->
    <footer v-if="['shop','track'].includes(view)" class="public-footer border-t border-border bg-card">
      <div class="kc-page flex items-center justify-between gap-4 px-5 py-5 lg:px-10">
        <p class="text-xs text-muted-foreground">© 2026 KickCraft</p>
        <Button variant="ghost" size="sm" type="button" @click="openFeedbackModal">Feedback</Button>
      </div>
    </footer>

    <!-- ── Reservation dialog (shared between views) ─────── -->
    <dialog id="reservation-dialog" aria-labelledby="reservation-title" :class="reserved ? 'max-w-lg' : 'max-w-[760px]'" class="m-auto w-[calc(100%_-_32px)] border border-border bg-card p-0 text-foreground">
      <div v-if="!reserved" class="p-6">
        <ol class="mb-5 grid grid-cols-4 overflow-hidden rounded-md border border-border bg-[#f4f6f9] text-center text-[10px] font-semibold text-muted-foreground" aria-label="Reservation progress">
          <li class="border-r border-border px-1 py-2">1<br>Design</li>
          <li class="border-r border-border px-1 py-2">2<br>Size</li>
          <li class="border-r border-border bg-[#111c2d] px-1 py-2 text-white">3<br>Details</li>
          <li class="px-1 py-2">4<br>Confirm</li>
        </ol>
        <div class="flex items-start justify-between gap-4 border-b border-border pb-4">
          <div>
            <h2 id="reservation-title" class="font-display text-xl font-bold">Reserve {{ selectedShoe.name }}</h2>
            <p class="mt-1 text-sm text-muted-foreground tabular-nums">Size {{ selectedSize }} · {{ customizedCount }} customized parts</p>
          </div>
          <Button variant="outline" class="grid size-9 place-items-center border border-input text-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring" aria-label="Close reservation modal" @click="closeReservation">×</Button>
        </div>
        <div v-if="reservationError" role="alert" class="mt-4 rounded-md border border-[#e7beb7] bg-[#fdf1ef] p-3 text-xs text-[#9c2f21]">
          {{ reservationError }}
        </div>
        <section class="mt-4 rounded-md bg-muted p-3 text-sm" aria-label="Pickup details">
          <p class="font-semibold">{{ selectedShoe.storeName || 'KickCraft Flagship Studio' }}</p>
          <p class="mt-1 text-muted-foreground">{{ selectedShoe.pickupAddress || 'Contact the pickup desk for directions' }}</p>
          <p class="mt-2 font-medium">Store pickup · Pay at pickup</p>
        </section>
        <form class="checkout-form pt-5" @submit.prevent="submitReservation">
          <div class="space-y-4">
          <label class="block">
            <span class="mb-1.5 block text-sm font-bold">Full name</span>
            <Input
              v-model="customerName"
              required
              autocomplete="name"
              placeholder="e.g. Maria Santos"
              class="h-11 w-full border border-input bg-white px-3 outline-none focus:border-ring focus:ring-1 focus:ring-ring"
            />
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-bold">Email address</span>
            <Input
              v-model="customerEmail"
              required
              type="email"
              autocomplete="email"
              placeholder="e.g. maria@example.com"
              class="h-11 w-full border border-input bg-white px-3 outline-none focus:border-ring focus:ring-1 focus:ring-ring"
            />
          </label>
          <label class="flex items-center gap-2 pt-0.5 text-xs cursor-pointer select-none text-muted-foreground">
            <input
              v-model="rememberGuestProfile"
              type="checkbox"
              class="size-4 accent-[#1f5bff]"
            />
            <span>Remember my contact details on this device</span>
          </label>
          </div>
          <div>
            <span class="mb-1.5 block text-sm font-bold">Pickup date</span>
            <KickCraftCalendar
              v-model="pickupDate"
              :min-date="minPickupDate"
              :max-date="maxPickupDate"
            />
          </div>
          <div class="checkout-wide border-t border-border pt-3 flex items-center justify-between text-sm">
            <span class="text-muted-foreground">Estimated Total:</span>
            <span class="font-bold text-[#141923] tabular-nums">{{ selectedShoe.formattedPrice || selectedShoe.price }}</span>
          </div>
          <Button variant="default"
            type="submit"
            :disabled="isSubmitting"
            class="checkout-wide h-12 w-full bg-[#1f5bff] font-bold text-white hover:bg-[#1647cc] disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
          >
            {{ isSubmitting ? 'Submitting reservation…' : 'Confirm pickup reservation' }}
          </Button>
        </form>
      </div>
      <div v-else class="p-6 text-center sm:p-8">
        <ol class="mb-5 grid grid-cols-4 overflow-hidden rounded-md border border-border bg-[#f4f6f9] text-center text-[10px] font-semibold text-muted-foreground" aria-label="Reservation progress">
          <li class="border-r border-border px-1 py-2">1<br>Design</li>
          <li class="border-r border-border px-1 py-2">2<br>Size</li>
          <li class="border-r border-border px-1 py-2">3<br>Details</li>
          <li class="bg-[#2c7a51] px-1 py-2 text-white">4<br>Confirmed</li>
        </ol>
        <div class="kc-pop-in mx-auto grid size-12 place-items-center rounded-md bg-[#2c7a51] text-xl font-black text-white">✓</div>
        <h2 class="font-display mt-5 text-xl font-black">Reservation received</h2>

        <div class="mt-4 rounded-md bg-muted px-4 py-3 text-sm text-muted-foreground">Awaiting store approval. Pay when you collect your pair.</div>

        <div class="mt-4 rounded-md border border-border bg-white p-4 text-left">
          <p class="text-xs font-semibold text-muted-foreground">Receipt reference</p>
          <div class="mt-1 flex flex-wrap items-center justify-between gap-3">
            <code class="font-mono text-2xl font-black tracking-tight text-[#141923] tabular-nums">{{ reservationReceipt?.id || 'KC-2026-XXXX' }}</code>
            <Button variant="outline"
              type="button"
              class="h-9 border border-input px-3 text-xs font-bold text-[#141923] transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
              @click="copyReceiptReference"
            >{{ receiptCopied ? 'Copied' : 'Copy reference' }}</Button>
          </div>
          <p class="mt-2 text-xs leading-5 text-muted-foreground">Keep this reference with {{ reservationReceipt?.email || customerEmail }} to track your pickup.</p>
          <span class="sr-only" aria-live="polite">{{ receiptCopied ? 'Receipt reference copied.' : '' }}</span>
        </div>

        <div class="mt-3 grid grid-cols-[96px_1fr] overflow-hidden rounded-md border border-border bg-[#f4f6f9] text-left">
          <div class="grid min-h-28 place-items-center border-r border-border bg-secondary p-2">
            <img v-if="selectedShoe.image" :src="selectedShoe.image" :alt="`${selectedShoe.name} reservation preview`" class="h-full w-full object-contain" />
            <span v-else class="font-display text-lg font-black text-muted-foreground">3D</span>
          </div>
          <div class="p-4">
            <h3 class="font-display text-lg font-black text-[#141923]">{{ selectedShoe.name }}</h3>
            <p class="mt-1 text-xs text-muted-foreground tabular-nums">US {{ selectedSize }} · {{ customizedCount }} parts styled</p>
            <div class="mt-3 flex flex-wrap gap-1.5" aria-label="Reserved part colors">
              <span
                v-for="part in selectedParts"
                :key="part.id"
                class="size-5 rounded-xs border border-black/15"
                :style="{ backgroundColor: partColors[part.id]?.value || '#ffffff' }"
                :title="`${part.label}: ${partColors[part.id]?.name || 'Original color'}`"
              />
            </div>
          </div>
        </div>

        <div class="mt-3 rounded-md border border-border bg-[#f4f6f9] p-4 text-left text-xs text-[#141923]">
          <div class="flex items-center justify-between border-b border-border py-2">
            <span class="font-semibold text-muted-foreground">Scheduled pickup</span>
            <span class="font-bold text-[#141923] tabular-nums">{{ pickupDate }}</span>
          </div>
          <div class="flex items-start justify-between border-b border-border py-2">
            <span class="font-semibold text-muted-foreground">Store address</span>
            <span class="font-medium text-right text-[#141923]">{{reservationReceipt?.pickupStore}} — {{reservationReceipt?.pickupAddress}}</span>
          </div>
          <div class="flex items-start justify-between pt-2">
            <span class="font-semibold text-muted-foreground">Status</span>
            <span class="font-medium text-right text-[#141923]">
              <span class="font-bold text-[#1f5bff]">Awaiting approval</span>
            </span>
          </div>
        </div>

        <p class="mt-3 text-xs leading-5 text-muted-foreground">
          Bring your receipt reference when collecting the reserved pair.
        </p>

        <div class="mt-6 flex flex-col gap-2.5">
          <Button variant="default"
            type="button"
            class="h-11 w-full bg-[#111c2d] font-bold text-white transition-colors hover:bg-[#1f5bff] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            @click="goToTrackReservation"
          >
            Track this reservation
          </Button>

          <Button variant="outline"
            type="button"
            class="h-11 w-full border border-input font-bold hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            @click="closeReservation"
          >
            Continue Designing
          </Button>
        </div>
      </div>
    </dialog>

    <ConfirmModal
      :show="confirmModal.show"
      :title="confirmModal.title"
      :message="confirmModal.message"
      :confirm-text="confirmModal.confirmText"
      :cancel-text="confirmModal.cancelText"
      :variant="confirmModal.variant"
      :icon="confirmModal.icon"
      @confirm="handleModalConfirm"
      @cancel="handleModalCancel"
    />

    <!-- ── Feedback Modal Dialog ─────────────────────────────── -->
    <div
      v-if="showFeedbackModal"
      class="fixed inset-0 z-50 flex items-center justify-center bg-[#0b1320]/60 p-4 backdrop-blur-[2px]"
      role="dialog"
      aria-modal="true"
      aria-labelledby="feedback-modal-title"
    >
      <div class="kc-modal-panel w-full max-w-md rounded-lg border border-border bg-card p-6 text-[#141923] shadow-sm">
        <div class="flex items-start justify-between gap-4 border-b border-border pb-4">
          <div>
            <h2 id="feedback-modal-title" class="font-display text-xl font-black">Feedback note</h2>
          </div>
          <Button variant="outline"
            type="button"
            class="grid size-9 place-items-center border border-input text-xl font-bold hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
            aria-label="Close feedback modal"
            @click="closeFeedbackModal"
          >
            ×
          </Button>
        </div>

        <div v-if="feedbackSubmitted" class="py-8 text-center space-y-3">
          <div class="kc-pop-in inline-grid size-12 place-items-center rounded-md bg-[#edf5f0] text-xl text-[#2c7a51] border border-[#2c7a51]/40">
            ✓
          </div>
          <h3 class="font-display text-lg font-black text-[#141923]">Feedback saved on this device</h3>
          <p class="text-xs text-muted-foreground leading-relaxed max-w-sm mx-auto">
            This note stays on this device. It has not been sent to the store.
          </p>
          <div class="pt-3">
            <Button variant="default"
              type="button"
              class="h-10 px-6 bg-[#111c2d] text-xs font-bold text-white hover:bg-[#1f5bff] transition-colors"
              @click="closeFeedbackModal"
            >
              Done
            </Button>
          </div>
        </div>

        <form v-else class="space-y-4 pt-4" @submit.prevent="handleFeedbackSubmit">
          <p class="text-sm text-muted-foreground">Save a note on this device. It is not sent to the store.</p>
          <div v-if="feedbackError" class="rounded-md border border-[#e7beb7] bg-[#fdf1ef] p-3 text-xs font-semibold text-[#9c2f21]">
            {{ feedbackError }}
          </div>

          <div class="grid gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-bold text-muted-foreground">Your Name (optional)</span>
              <Input
                v-model="feedbackForm.name"
                placeholder="e.g. Alex"
                class="h-10 w-full border border-input bg-white px-3 text-xs outline-none focus:border-ring focus:ring-1 focus:ring-ring"
              />
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-bold text-muted-foreground">Email (optional)</span>
              <Input
                v-model="feedbackForm.email"
                type="email"
                placeholder="e.g. alex@example.com"
                class="h-10 w-full border border-input bg-white px-3 text-xs outline-none focus:border-ring focus:ring-1 focus:ring-ring"
              />
            </label>
          </div>

          <label class="block">
            <span class="mb-1 block text-xs font-bold text-muted-foreground">Topic / Category</span>
            <select
              v-model="feedbackForm.category"
              class="h-10 w-full border border-input bg-white px-3 text-xs outline-none focus:border-ring focus:ring-1 focus:ring-ring"
            >
              <option value="general">General Feedback</option>
              <option value="colors">Colorway &amp; Material Request</option>
              <option value="silhouette">Shoe Silhouette Suggestion</option>
              <option value="bug">3D Studio Bug Report</option>
              <option value="pickup">Store Pickup Experience</option>
            </select>
          </label>

          <label class="block">
            <span class="mb-1 block text-xs font-bold text-muted-foreground">Feedback Message *</span>
            <Textarea
              v-model="feedbackForm.message"
              required
              rows="4"
              placeholder="Tell us what you loved, what felt clunky, or what colorway options you'd like to see next..."
              class="w-full border border-input bg-white p-3 text-xs outline-none focus:border-ring focus:ring-1 focus:ring-ring"
            ></Textarea>
          </label>

          <div class="flex items-center justify-end gap-3 border-t border-border pt-4">
            <Button variant="outline"
              type="button"
              class="h-10 px-4 border border-input text-xs font-bold hover:bg-muted"
              @click="closeFeedbackModal"
            >
              Cancel
            </Button>
            <Button variant="default"
              type="submit"
              :disabled="feedbackSubmitting"
              class="h-10 px-5 bg-[#111c2d] text-xs font-bold text-white hover:bg-[#1f5bff] transition-colors disabled:opacity-50"
            >
              {{ feedbackSubmitting ? 'Saving…' : 'Save Feedback Note' }}
            </Button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

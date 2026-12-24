/**
 * Pure business-flow helpers for Take Two checkout, promos, payment refs, and validation.
 * Client-side totals are display estimates only; PHP always recomputes from trusted catalog.
 */

export const REQUIRED_INTAKE_ANGLES = Object.freeze([
  { id: 'side', label: 'Side Profile', hint: 'Full side view showing upper & midsole clearly' },
  { id: 'top', label: 'Top / Upper View', hint: 'Overhead daylight shot of toe box & upper panels' },
  { id: 'midsole', label: 'Midsole / Boost Sole', hint: 'Close-up of foam/rubber wall texture & yellowing' },
])

export const OPTIONAL_INTAKE_ANGLES = Object.freeze([
  { id: 'detail', label: 'Defect Close-up (Optional)', hint: 'Cracks, scuffs, or peeling paint areas' },
])

export const EMAIL_TEMPLATE_LABELS = Object.freeze({
  booking_confirmation: 'Booking confirmation',
  repaint_intake_received: 'Repaint intake received',
  repaint_needs_revision: 'Retake requested',
  repaint_approved: 'Repaint approved',
  payment_receipt: 'Payment receipt',
  payment_rejected: 'Payment rejected',
  ticket_issued: 'Ticket issued',
  status_update: 'Status update',
  promo_broadcast: 'Promo broadcast',
})

export function roundMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num)) return 0
  return Math.round((num + Number.EPSILON) * 100) / 100
}

export function formatPhp(value) {
  return new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(roundMoney(value))
}

export function normalizePaymentRef(raw) {
  return String(raw ?? '').toUpperCase().replace(/[^A-Z0-9]/g, '')
}

export function isValidPhPhone(phone) {
  return /^[+0-9()\s-]{7,30}$/.test(String(phone || '').trim())
}

export function isValidEmail(email) {
  const val = String(email || '').trim()
  return val.length >= 3 && val.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)
}

export function evaluatePromoRules({ promo, cartItems = [], servicesMap = new Map(), productsMap = new Map(), now = new Date() }) {
  const invalid = (reason) => ({ valid: false, discountPhp: 0, appliedLabel: '', reason })
  if (!promo || promo.deletedAt || promo.isActive === false) return invalid('Promo code is inactive.')
  const nowMs = now instanceof Date ? now.getTime() : new Date(now).getTime()
  if (promo.startsAt && nowMs < new Date(promo.startsAt).getTime()) return invalid('Promo has not started yet.')
  if (promo.expiresAt && nowMs > new Date(promo.expiresAt).getTime()) return invalid('Promo has expired.')
  if (promo.usageLimit !== null && promo.usageLimit !== undefined && Number(promo.usageCount || 0) >= Number(promo.usageLimit)) {
    return invalid('Promo usage limit has been reached.')
  }

  let servicesTotal = 0
  let productsTotal = 0
  const presentServices = new Set()
  const presentProducts = new Set()

  for (const item of cartItems) {
    if (!item) continue
    if (item.type === 'service') {
      const unit = Number(servicesMap.get(item.serviceOptionId || item.serviceId)?.price ?? servicesMap.get(item.serviceId)?.price ?? 0)
      const addOnsTotal = (Array.isArray(item.addOnPrices) ? item.addOnPrices : []).reduce((s, p) => s + Number(p || 0), 0)
      const pairs = Math.max(1, Number(item.pairCount || 1))
      servicesTotal += (unit + addOnsTotal) * pairs
      if (item.serviceId) presentServices.add(item.serviceId)
      if (item.serviceOptionId) presentServices.add(item.serviceOptionId)
    } else {
      const prod = productsMap.get(item.productId)
      if (!prod || prod.price === null || prod.price === undefined) continue
      const qty = Math.max(1, Math.floor(Number(item.qty || 1)))
      productsTotal += Number(prod.price) * qty
      presentProducts.add(String(prod.id))
      if (prod.sku) presentProducts.add(String(prod.sku))
    }
  }

  const applicableTo = promo.applicableTo || 'all'
  const eligibleSubtotal = roundMoney(
    applicableTo === 'services' ? servicesTotal
      : applicableTo === 'products' ? productsTotal
        : servicesTotal + productsTotal,
  )
  const overallSubtotal = roundMoney(servicesTotal + productsTotal)

  if (eligibleSubtotal <= 0) {
    return invalid(applicableTo === 'products' ? 'Add a shoe-care product to use this code.' : applicableTo === 'services' ? 'Add a service booking to use this code.' : 'Cart is empty.')
  }
  const minSpend = Number(promo.minSpendPhp || 0)
  if (eligibleSubtotal < minSpend && overallSubtotal < minSpend) {
    return invalid(`Minimum spend of ${formatPhp(minSpend)} required.`)
  }
  if (eligibleSubtotal < minSpend && applicableTo !== 'all') {
    return invalid(`Minimum ${applicableTo} spend of ${formatPhp(minSpend)} required.`)
  }

  if (promo.type === 'bundle') {
    const reqServices = Array.isArray(promo.requiredServiceIds) ? promo.requiredServiceIds : []
    const reqProducts = Array.isArray(promo.requiredProductIds) ? promo.requiredProductIds : []
    if (!reqServices.every((id) => presentServices.has(id))) return invalid('Bundle requires a matching service in your cart.')
    if (!reqProducts.every((id) => presentProducts.has(String(id)))) return invalid('Bundle requires a matching care product in your cart.')
  }

  let discount = 0
  const val = Number(promo.value || 0)
  if (promo.type === 'percent') {
    discount = eligibleSubtotal * (val / 100)
    if (promo.maxDiscountPhp !== null && promo.maxDiscountPhp !== undefined) {
      discount = Math.min(discount, Number(promo.maxDiscountPhp))
    }
  } else {
    discount = val
  }
  discount = roundMoney(Math.min(eligibleSubtotal, Math.max(0, discount)))
  const appliedLabel = promo.type === 'percent' ? `${promo.code} (${val}% off)` : `${promo.code} (-${formatPhp(discount)})`
  return { valid: true, discountPhp: discount, appliedLabel, reason: '' }
}

export function calculateCartTotals(cartItems, { services = [], addOns = [], products = [], discountPhp = 0 } = {}) {
  const serviceMap = new Map(services.map((s) => [s.id, s]))
  const addOnMap = new Map(addOns.map((a) => [a.id, a]))
  const productMap = new Map(products.map((p) => [String(p.id), p]))

  let servicesSubtotal = 0
  let productsSubtotal = 0

  for (const item of cartItems || []) {
    if (!item) continue
    if (item.type === 'service') {
      const svc = serviceMap.get(item.serviceId)
      const opt = svc?.options?.find((o) => o.id === item.serviceOptionId)
      const base = Number(opt?.price ?? 0)
      const extras = (item.addOnIds || []).reduce((sum, id) => sum + Number(addOnMap.get(id)?.price ?? 0), 0)
      const pairs = Math.max(1, Math.min(5, Number(item.pairCount || 1)))
      servicesSubtotal += (base + extras) * pairs
    } else if (item.type === 'product') {
      const prod = productMap.get(String(item.productId))
      if (!prod || prod.price === null || prod.price === undefined) continue
      const qty = Math.max(1, Math.floor(Number(item.qty || 1)))
      productsSubtotal += Number(prod.price) * qty
    }
  }

  const subtotalPhp = roundMoney(servicesSubtotal + productsSubtotal)
  const clampedDiscount = roundMoney(Math.min(subtotalPhp, Math.max(0, Number(discountPhp || 0))))
  return {
    servicesSubtotal: roundMoney(servicesSubtotal),
    productsSubtotal: roundMoney(productsSubtotal),
    subtotalPhp,
    discountPhp: clampedDiscount,
    totalPhp: roundMoney(Math.max(0, subtotalPhp - clampedDiscount)),
  }
}

export function validateIntakeClient(form, photosMap) {
  const errors = {}
  if (!form.customerName?.trim() || form.customerName.trim().length < 2) errors.customerName = 'Enter your full name.'
  if (!isValidEmail(form.email)) errors.email = 'Enter a valid email address.'
  if (!isValidPhPhone(form.phone)) errors.phone = 'Enter a valid contact number.'
  if (!form.shoeDetails?.trim() || form.shoeDetails.trim().length < 3) errors.shoeDetails = 'Describe your shoes and material.'
  if (!form.slotDate) errors.slotDate = 'Choose a preferred date.'
  if (!form.slotId) errors.slotId = 'Choose a preferred 2-hour window.'
  for (const angle of REQUIRED_INTAKE_ANGLES) {
    if (!photosMap?.[angle.id]) {
      errors.photos = 'Upload all 3 required shoe photos: Side Profile, Top / Upper View, and Midsole / Boost Sole.'
      break
    }
  }
  return errors
}

export function validateCheckoutClient(form, proofFile) {
  const errors = {}
  if (!form.customerName?.trim() || form.customerName.trim().length < 2) errors.customerName = 'Enter your full name.'
  if (!isValidEmail(form.email)) errors.email = 'Enter a valid email address.'
  if (!isValidPhPhone(form.phone)) errors.phone = 'Enter a valid contact number.'
  if (!form.channelId) errors.channelId = 'Select a cashless payment channel.'
  if (normalizePaymentRef(form.referenceRaw).length < 4) errors.referenceRaw = 'Enter a valid reference number (at least 4 alphanumeric characters).'
  if (!proofFile) errors.proof = 'Upload a payment proof screenshot (JPEG, PNG, or WebP).'
  return errors
}

import test from 'node:test'
import assert from 'node:assert/strict'
import {
  ALLOWED_REPAINT_ZONES,
  canTransitionService,
  canTransitionOrder,
  canTransitionPayment,
} from '../src/take-two-state.js'
import {
  normalizeHex,
  sanitizeZoneColors,
  resolveZoneAvailability,
  applyZoneColor,
} from '../src/take-two-zones.js'
import {
  normalizePaymentRef,
  evaluatePromoRules,
  calculateCartTotals,
  validateIntakeClient,
  validateCheckoutClient,
} from '../src/take-two-flows.js'

test('3-zone lock whitelists strictly Upper, Midsole, and BoostSole', () => {
  assert.deepEqual(ALLOWED_REPAINT_ZONES, ['Upper', 'Midsole', 'BoostSole'])
  assert.equal(normalizeHex('#abc'), '#AABBCC')
  assert.equal(normalizeHex('141414'), '#141414')
  assert.equal(normalizeHex('not-a-color'), null)
  assert.deepEqual(
    sanitizeZoneColors({ Upper: '#fff', Midsole: '#123456', Outsole: '#000000', Laces: '#ff0000', BoostSole: 'zzz' }),
    { Upper: '#FFFFFF', Midsole: '#123456' },
  )
  assert.deepEqual(
    resolveZoneAvailability({ Upper: 'UpperMaterial', Midsole: 'MidsoleMaterial' }),
    { Upper: true, Midsole: true, BoostSole: false },
  )

  const applied = []
  const fakeModel = {
    getMaterialByName: (name) => ({ pbrMetallicRoughness: { setBaseColorFactor: (hex) => applied.push([name, hex]) } }),
  }
  assert.equal(applyZoneColor(fakeModel, { Upper: 'UpperMaterial', Outsole: 'OutsoleMaterial' }, 'Upper', '#112233'), true)
  assert.equal(applyZoneColor(fakeModel, { Upper: 'UpperMaterial', Outsole: 'OutsoleMaterial' }, 'Outsole', '#112233'), false)
  assert.deepEqual(applied, [['UpperMaterial', '#112233']])
})

test('extended state machines guard intake, payment, order, and legacy transitions', () => {
  assert.equal(canTransitionService('pending_intake_review', 'approved_for_payment'), true)
  assert.equal(canTransitionService('pending_intake_review', 'pending'), false)
  assert.equal(canTransitionService('needs_revision', 'pending_intake_review'), true)
  assert.equal(canTransitionService('approved_for_payment', 'pending_payment_verification'), true)
  assert.equal(canTransitionService('pending_payment_verification', 'pending'), true)
  assert.equal(canTransitionService('pending_payment_verification', 'approved_for_payment'), true)
  // Legacy compatibility
  assert.equal(canTransitionService('pending', 'confirmed'), true)
  assert.equal(canTransitionService('confirmed', 'received'), true)
  assert.equal(canTransitionService('in_progress', 'ready'), true)
  assert.equal(canTransitionService('ready', 'completed'), true)
  assert.equal(canTransitionService('completed', 'cancelled'), false)

  assert.equal(canTransitionOrder('pending', 'in_progress'), true)
  assert.equal(canTransitionOrder('pending', 'completed'), false)
  assert.equal(canTransitionOrder('ready_for_pickup', 'completed'), true)

  assert.equal(canTransitionPayment('pending_verification', 'verified'), true)
  assert.equal(canTransitionPayment('verified', 'rejected'), false)
  assert.equal(canTransitionPayment('rejected', 'pending_verification'), true)
})

test('payment ref normalization collapses punctuation, spaces, and case', () => {
  assert.equal(normalizePaymentRef('gcash-1234 5678'), 'GCASH12345678')
  assert.equal(normalizePaymentRef('  Ref #AB-99! '), 'REFAB99')
  assert.equal(normalizePaymentRef(''), '')
})

test('promo calculator enforces caps, min spend, applicableTo, dates, limits, and bundles', () => {
  const now = new Date('2026-12-24T12:00:00+08:00')
  const servicesMap = new Map([['standard-clean', { price: 299 }], ['boost-sole', { price: 999 }]])
  const productsMap = new Map([['1', { id: 1, sku: 'TT-CLN-1', price: 350 }]])

  const percent = { code: 'PCT10', type: 'percent', value: 10, maxDiscountPhp: 100, minSpendPhp: 500, applicableTo: 'all', startsAt: '2026-01-01', expiresAt: '2027-01-01', usageLimit: 10, usageCount: 2, isActive: true }
  assert.equal(evaluatePromoRules({ promo: percent, cartItems: [{ type: 'service', serviceId: 'recolor', serviceOptionId: 'boost-sole', pairCount: 2 }], servicesMap, productsMap, now }).discountPhp, 100)
  assert.equal(evaluatePromoRules({ promo: percent, cartItems: [{ type: 'product', productId: '1', qty: 1 }], servicesMap, productsMap, now }).valid, false)

  const bundle = { code: 'DUO', type: 'bundle', value: 150, applicableTo: 'all', requiredServiceIds: ['cleaning'], requiredProductIds: ['1'], startsAt: '2026-01-01', expiresAt: '2027-01-01', isActive: true }
  assert.equal(evaluatePromoRules({ promo: bundle, cartItems: [{ type: 'service', serviceId: 'cleaning', serviceOptionId: 'standard-clean' }, { type: 'product', productId: '1', qty: 1 }], servicesMap, productsMap, now }).discountPhp, 150)
  assert.equal(evaluatePromoRules({ promo: bundle, cartItems: [{ type: 'service', serviceId: 'cleaning', serviceOptionId: 'standard-clean' }], servicesMap, productsMap, now }).valid, false)

  const expired = { ...percent, expiresAt: '2025-12-31' }
  assert.equal(evaluatePromoRules({ promo: expired, cartItems: [{ type: 'service', serviceId: 'recolor', serviceOptionId: 'boost-sole' }], servicesMap, productsMap, now }).valid, false)
})

test('cart totals ignore untrusted client prices and validate intake/checkout inputs', () => {
  const services = [{ id: 'cleaning', options: [{ id: 'deep-clean', price: 399 }] }]
  const addOns = [{ id: 'rush-service', price: 149 }]
  const products = [{ id: 1, price: 250 }, { id: 2, price: null }]
  const totals = calculateCartTotals([
    { type: 'service', serviceId: 'cleaning', serviceOptionId: 'deep-clean', addOnIds: ['rush-service'], pairCount: 2, price: 1 },
    { type: 'product', productId: 1, qty: 2, price: 0 },
    { type: 'product', productId: 2, qty: 1, price: 99 },
  ], { services, addOns, products, discountPhp: 100 })
  assert.deepEqual(totals, { servicesSubtotal: 1096, productsSubtotal: 500, subtotalPhp: 1596, discountPhp: 100, totalPhp: 1496 })

  assert.ok(validateIntakeClient({ customerName: 'A', email: 'bad', phone: '1', shoeDetails: '', slotDate: '', slotId: '' }, {}).photos)
  assert.deepEqual(validateIntakeClient({ customerName: 'Juan Dela Cruz', email: 'juan@example.com', phone: '09171234567', shoeDetails: 'Canvas low top', slotDate: '2026-12-26', slotId: '10-12' }, { side: {}, top: {}, midsole: {} }), {})
  assert.ok(validateCheckoutClient({ customerName: 'Juan', email: 'juan@example.com', phone: '09171234567', channelId: 'gcash', referenceRaw: '12' }, null).proof)
})

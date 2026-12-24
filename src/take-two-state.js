/**
 * Canonical workflow state machines for Take Two integrated flows.
 * Preserves legacy Take Two ticket statuses (`confirmed`, `received`, `ready`)
 * alongside Take Two 3D intake, payment verification, and retail order lifecycles.
 */

export const ALLOWED_REPAINT_ZONES = Object.freeze(['Upper', 'Midsole', 'BoostSole'])

export const INTAKE_STATUSES = Object.freeze([
  'pending_intake_review',
  'needs_revision',
  'approved_for_payment',
  'pending_payment_verification',
])

export const SERVICE_STATUSES = Object.freeze([
  ...INTAKE_STATUSES,
  'pending',
  'confirmed',
  'received',
  'in_progress',
  'ready',
  'ready_for_pickup',
  'completed',
  'rejected',
  'cancelled',
])

export const ORDER_STATUSES = Object.freeze([
  'pending',
  'in_progress',
  'ready_for_pickup',
  'completed',
  'rejected',
  'cancelled',
])

export const PAYMENT_STATUSES = Object.freeze([
  'pending_verification',
  'verified',
  'rejected',
])

export const SERVICE_TRANSITIONS = Object.freeze({
  pending_intake_review: ['approved_for_payment', 'needs_revision', 'rejected', 'cancelled'],
  needs_revision: ['pending_intake_review', 'cancelled'],
  approved_for_payment: ['pending_payment_verification', 'cancelled'],
  pending_payment_verification: ['pending', 'approved_for_payment', 'rejected', 'cancelled'],
  pending: ['confirmed', 'in_progress', 'rejected', 'cancelled'],
  confirmed: ['received', 'in_progress', 'cancelled'],
  received: ['in_progress', 'cancelled'],
  in_progress: ['ready', 'ready_for_pickup', 'cancelled'],
  ready: ['completed'],
  ready_for_pickup: ['completed', 'cancelled'],
  completed: [],
  rejected: [],
  cancelled: [],
})

export const ORDER_TRANSITIONS = Object.freeze({
  pending: ['in_progress', 'rejected', 'cancelled'],
  in_progress: ['ready_for_pickup', 'cancelled'],
  ready_for_pickup: ['completed', 'cancelled'],
  completed: [],
  rejected: [],
  cancelled: [],
})

export const PAYMENT_TRANSITIONS = Object.freeze({
  pending_verification: ['verified', 'rejected'],
  verified: [],
  rejected: ['pending_verification'],
})

export const FLOW_STATUS_LABELS = Object.freeze({
  pending_intake_review: 'Pending intake review',
  needs_revision: 'Retake requested',
  approved_for_payment: 'Approved for payment',
  pending_payment_verification: 'Verifying payment',
  pending: 'Pending confirmation',
  confirmed: 'Drop-off confirmed',
  received: 'Shoes received',
  in_progress: 'In progress',
  ready: 'Ready for pickup',
  ready_for_pickup: 'Ready for pickup',
  completed: 'Claimed / Completed',
  rejected: 'Rejected',
  cancelled: 'Cancelled',
  pending_verification: 'Pending verification',
  verified: 'Verified',
})

export function canTransitionService(from, to) {
  const allowed = SERVICE_TRANSITIONS[from]
  return Array.isArray(allowed) && allowed.includes(to)
}

export function canTransitionOrder(from, to) {
  const allowed = ORDER_TRANSITIONS[from]
  return Array.isArray(allowed) && allowed.includes(to)
}

export function canTransitionPayment(from, to) {
  const allowed = PAYMENT_TRANSITIONS[from]
  return Array.isArray(allowed) && allowed.includes(to)
}

export function statusLabel(status) {
  return FLOW_STATUS_LABELS[status] || String(status || '').replaceAll('_', ' ')
}

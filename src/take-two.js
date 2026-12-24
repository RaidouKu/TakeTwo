import services from '../public/take-two-services.json' with { type: 'json' }
import addOns from '../public/take-two-addons.json' with { type: 'json' }
export { services, addOns }
export function findService(id) { return services.find(s => s.id === (id === 'deep-cleaning' ? 'cleaning' : id)) }
export function menuRate(option) { return `${option.startsAt ? 'From ' : ''}${new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 }).format(option.price)}` }
export function productPrice(price) { return price === null || price === '' || price === undefined ? 'Ask for price' : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(price) }
export const PROJECT_TITLE = 'Development of a Web-Based Integrated Management System with 3D Shoe Customization and AI-Driven DSS for Take Two in Dasmariñas, Cavite'
export const statusLabels = { pending: 'Pending confirmation', confirmed: 'Drop-off confirmed', received: 'Shoes received', in_progress: 'In progress', ready: 'Ready for pickup', completed: 'Claimed', cancelled: 'Cancelled' }
export const transitions = { pending: ['confirmed', 'cancelled'], confirmed: ['received', 'cancelled'], received: ['in_progress', 'cancelled'], in_progress: ['ready'], ready: ['completed'], completed: [], cancelled: [] }
export function dateKey(date = new Date()) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(date)
}
export function bookingErrors(form, now = new Date()) {
  const errors = {}
  if (!findService(form.serviceId)) errors.serviceId = 'Choose a service.'
  if (form.serviceOptionId !== undefined && !findService(form.serviceId)?.options.some(o => o.id === form.serviceOptionId)) errors.serviceOptionId = 'Choose an option from this service.'
  if (form.addOnIds !== undefined && (!Array.isArray(form.addOnIds) || new Set(form.addOnIds).size !== form.addOnIds.length || form.addOnIds.some(id => !addOns.some(a => a.id === id)))) errors.addOnIds = 'Choose available add-ons only once.'
  if (!form.customerName?.trim() || form.customerName.trim().length < 2 || form.customerName.length > 120) errors.customerName = 'Enter your full name (2–120 characters).'
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email || '') || form.email.length > 254) errors.email = 'Enter a valid email for your ticket.'
  if (!/^[+0-9()\s-]{7,30}$/.test(form.phone || '')) errors.phone = 'Enter a valid contact number.'
  if (!form.shoeDetails?.trim() || form.shoeDetails.trim().length < 3 || form.shoeDetails.length > 500) errors.shoeDetails = 'Describe your shoes and their condition.'
  if (!Number.isInteger(Number(form.pairCount)) || Number(form.pairCount) < 1 || Number(form.pairCount) > 5) errors.pairCount = 'Choose 1–5 pairs.'
  const max = new Date(now); max.setUTCDate(max.getUTCDate() + 90)
  if (!/^\d{4}-\d{2}-\d{2}$/.test(form.dropoffDate || '') || Number.isNaN(Date.parse(form.dropoffDate)) || new Date(form.dropoffDate).toISOString().slice(0,10) !== form.dropoffDate || form.dropoffDate < dateKey(now) || form.dropoffDate > dateKey(max)) errors.dropoffDate = 'Choose a drop-off within the next 90 days.'
  if ((form.notes || '').length > 1000) errors.notes = 'Keep notes within 1,000 characters.'
  return errors
}
export function queueSummary(bookings, today = dateKey()) {
  const active = bookings.filter(b => !['completed', 'cancelled'].includes(b.status))
  return { pending: active.filter(b => b.status === 'pending').length, today: active.filter(b => b.dropoffDate === today).reduce((n,b) => n + Number(b.pairCount),0), inProgress: active.filter(b => ['received','in_progress'].includes(b.status)).length, ready: active.filter(b => b.status === 'ready').length }
}
export function workloadByDate(bookings, today = dateKey()) {
  const dates = new Map()
  for (const booking of bookings) {
    if (['completed','cancelled'].includes(booking.status) || booking.dropoffDate < today) continue
    const day = dates.get(booking.dropoffDate) || { date: booking.dropoffDate, pairs: 0, services: {} }
    day.pairs += Number(booking.pairCount)
    day.services[booking.serviceId] = (day.services[booking.serviceId] || 0) + Number(booking.pairCount)
    dates.set(day.date, day)
  }
  return [...dates.values()].sort((a,b) => a.date.localeCompare(b.date))
}

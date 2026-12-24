/**
 * Strict 3-zone repaint helpers for Take Two (`Upper`, `Midsole`, `BoostSole`).
 * Zero Vue reactivity dependencies so Node tests run headless.
 */

import { ALLOWED_REPAINT_ZONES } from './take-two-state.js'

export const ALLOWED_ZONES = ALLOWED_REPAINT_ZONES

export const ZONE_META = Object.freeze({
  Upper: Object.freeze({
    id: 'Upper',
    label: 'Upper',
    material: 'UpperMaterial',
    description: 'Exterior body panels (leather, mesh, knit, or suede).',
  }),
  Midsole: Object.freeze({
    id: 'Midsole',
    label: 'Midsole',
    material: 'MidsoleMaterial',
    description: 'Main cushioning sidewall between upper and outsole.',
  }),
  BoostSole: Object.freeze({
    id: 'BoostSole',
    label: 'BoostSole',
    material: 'BoostSoleMaterial',
    description: 'Textured expanded-TPU foam sole units only.',
  }),
})

export const LOCKED_DEFAULT_MATERIALS = Object.freeze([
  'ToeCapMaterial',
  'TongueMaterial',
  'LacesMaterial',
  'HeelPanelMaterial',
  'SideAccentsMaterial',
  'OutsoleMaterial',
])

export const REPAINT_SWATCHES = Object.freeze([
  { id: 'chalk', name: 'Chalk White', hex: '#F4F3F0' },
  { id: 'pure-white', name: 'Pure White', hex: '#FFFFFF' },
  { id: 'triple-black', name: 'Obsidian', hex: '#141414' },
  { id: 'cool-gray', name: 'Cement Gray', hex: '#8C8E91' },
  { id: 'sand', name: 'Warm Sand', hex: '#C8B28A' },
  { id: 'sail', name: 'Aged Sail', hex: '#E5DEC9' },
  { id: 'terracotta', name: 'Clay Red', hex: '#B94D27' },
  { id: 'crimson', name: 'Varsity Red', hex: '#A8322D' },
  { id: 'cobalt', name: 'Royal Blue', hex: '#1D4ED8' },
  { id: 'navy', name: 'Midnight Navy', hex: '#1E293B' },
  { id: 'forest', name: 'Forest Green', hex: '#2F6B45' },
  { id: 'olive', name: 'Field Olive', hex: '#556B2F' },
  { id: 'ochre', name: 'Amber Gold', hex: '#C98A18' },
  { id: 'espresso', name: 'Espresso', hex: '#4A3327' },
])

export const CAMERA_PRESETS = Object.freeze([
  { id: 'hero', label: '3/4 View', orbit: '35deg 78deg 105%' },
  { id: 'side', label: 'Side', orbit: '90deg 86deg 105%' },
  { id: 'top', label: 'Top', orbit: '0deg 22deg 115%' },
  { id: 'heel', label: 'Heel', orbit: '180deg 80deg 108%' },
])

export function isAllowedZone(zoneId) {
  return typeof zoneId === 'string' && ALLOWED_ZONES.includes(zoneId)
}

export function normalizeHex(raw) {
  if (typeof raw !== 'string') return null
  const clean = raw.trim().replace(/^#/, '')
  if (/^[0-9a-fA-F]{3}$/.test(clean)) {
    return `#${clean.split('').map((ch) => ch + ch).join('').toUpperCase()}`
  }
  if (/^[0-9a-fA-F]{6}$/.test(clean)) {
    return `#${clean.toUpperCase()}`
  }
  return null
}

export function sanitizeZoneColors(rawColors) {
  const result = {}
  if (!rawColors || typeof rawColors !== 'object') return result
  for (const zone of ALLOWED_ZONES) {
    const hex = normalizeHex(rawColors[zone])
    if (hex) result[zone] = hex
  }
  return result
}

export function resolveZoneAvailability(meshMap) {
  const map = meshMap && typeof meshMap === 'object' ? meshMap : {}
  return {
    Upper: Boolean(typeof map.Upper === 'string' && map.Upper.trim()),
    Midsole: Boolean(typeof map.Midsole === 'string' && map.Midsole.trim()),
    BoostSole: Boolean(typeof map.BoostSole === 'string' && map.BoostSole.trim()),
  }
}

export function applyZoneColor(model, meshMap, zoneId, colorHex) {
  if (!model || typeof model.getMaterialByName !== 'function') return false
  if (!isAllowedZone(zoneId)) return false
  const materialName = meshMap?.[zoneId]
  if (typeof materialName !== 'string' || !materialName.trim()) return false
  const normalized = normalizeHex(colorHex)
  if (!normalized) return false
  const material = model.getMaterialByName(materialName)
  if (!material?.pbrMetallicRoughness?.setBaseColorFactor) return false
  material.pbrMetallicRoughness.setBaseColorFactor(normalized)
  return true
}

export function normalizeMaterialFinish(model) {
  const materials = Array.isArray(model?.materials) ? model.materials : []
  for (const mat of materials) {
    const pbr = mat?.pbrMetallicRoughness
    if (!pbr) continue
    if (typeof pbr.setMetallicFactor === 'function') pbr.setMetallicFactor(0.0)
    if (typeof pbr.roughnessFactor === 'number' && pbr.roughnessFactor < 0.72 && typeof pbr.setRoughnessFactor === 'function') {
      pbr.setRoughnessFactor(0.82)
    }
  }
}

export function resetModelZones(model, meshMap, defaultColors = {}) {
  const avail = resolveZoneAvailability(meshMap)
  const mappedZones = ALLOWED_ZONES.filter((z) => avail[z])
  if (!mappedZones.length) return false
  let okAll = true
  for (const zone of mappedZones) {
    const fallback = normalizeHex(defaultColors?.[zone]) || (zone === 'Midsole' ? '#E5E2DC' : '#F4F3F0')
    if (!applyZoneColor(model, meshMap, zone, fallback)) okAll = false
  }
  return okAll
}

export function attachWheelIsolation(containerEl) {
  if (!containerEl || typeof containerEl.addEventListener !== 'function') return () => {}
  const onWheel = (event) => event.stopPropagation()
  containerEl.addEventListener('wheel', onWheel, { passive: true })
  return () => containerEl.removeEventListener('wheel', onWheel)
}

export async function captureViewerSnapshot(viewerEl, { mimeType = 'image/webp', quality = 0.82 } = {}) {
  if (!viewerEl || typeof viewerEl.toBlob !== 'function') return null
  try {
    const blob = await viewerEl.toBlob({ mimeType, quality, idealAspect: true })
    if (blob) return blob
  } catch {}
  try {
    return await viewerEl.toBlob({ mimeType: 'image/png', idealAspect: true })
  } catch {
    return null
  }
}

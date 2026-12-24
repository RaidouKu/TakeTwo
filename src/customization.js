export const PARTS = [
  { id: 'upper', label: 'Upper', material: 'UpperMaterial' },
  { id: 'toe-cap', label: 'Toe cap', material: 'ToeCapMaterial' },
  { id: 'tongue', label: 'Tongue', material: 'TongueMaterial' },
  { id: 'laces', label: 'Laces', material: 'LacesMaterial' },
  { id: 'heel-panel', label: 'Heel panel', material: 'HeelPanelMaterial' },
  { id: 'side-accents', label: 'Side accents', material: 'SideAccentsMaterial' },
  { id: 'midsole', label: 'Midsole', material: 'MidsoleMaterial' },
  { id: 'outsole', label: 'Outsole', material: 'OutsoleMaterial' },
]

export const AIR_MAX_PARTS = [
  { id: 'upper', label: 'Upper', material: 'UpperMaterial' },
  { id: 'laces', label: 'Laces', material: 'LacesMaterial' },
  { id: 'midsole', label: 'Midsole', material: 'MidsoleMaterial' },
]

export const DUNK_PARTS = [
  { id: 'upper', label: 'Upper', material: 'UpperMaterial' },
  { id: 'laces', label: 'Laces', material: 'LacesMaterial' },
  { id: 'midsole', label: 'Midsole', material: 'MidsoleMaterial' },
]

export const SHOES = [
  {
    id: 'kickcraft-one',
    name: 'KickCraft One',
    summary: 'Original concept · 8 customizable parts',
    description: 'Our original customizable sneaker concept.',
    price: '₱4,890',
    image: '/images/kickcraft-one-card.png',
    src: '/models/shoe-soleview-final.glb',
    parts: PARTS,
  },
  {
    id: 'nike-air-max',
    name: 'Nike Air Max',
    summary: 'Air Max model · 3 customizable parts',
    description: 'A 3D shoe with three simple customization zones.',
    price: '₱4,890',
    image: '/images/nike-air-max-card.png',
    src: '/models/nike-air-max-custom.glb',
    parts: AIR_MAX_PARTS,
  },
  {
    id: 'nike-dunk',
    name: 'Nike Dunk',
    summary: 'Dunk Low model · 3 customizable parts',
    description: 'An iconic silhouette with customizable upper, laces, and midsole.',
    price: '₱4,890',
    image: '/images/nike-dunk-card.png',
    src: '/models/nike-dunk.glb',
    parts: DUNK_PARTS,
  },
]

const scanMaterialTextures = new WeakMap()

export async function prepareScanMaterials(viewer, parts) {
  const model = viewer.model
  for (const part of parts) {
    if (!part.recolorTexturePath) continue
    if (!/^\/images\/uploads\/[a-zA-Z0-9_-]+\.png$/.test(part.recolorTexturePath)) throw new Error('Invalid scan detail texture path.')
    const material = model?.getMaterialByName(part.material)
    if (!material) throw new Error('A scanned shoe part is missing.')
    if (scanMaterialTextures.has(material)) continue
    const pbr = material.pbrMetallicRoughness
    const original = pbr.baseColorTexture.texture
    const factor = [...pbr.baseColorFactor]
    const neutral = await viewer.createTexture(part.recolorTexturePath)
    if (!neutral || viewer.model !== model) throw new Error('Shoe changed while preparing scan textures. Reload the shoe.')
    scanMaterialTextures.set(material, { original, factor, neutral })
  }
}

export function restoreMaterialColor(model, materialName) {
  const material = model?.getMaterialByName(materialName)
  if (!material) return false
  const saved = scanMaterialTextures.get(material)
  if (saved) {
    material.pbrMetallicRoughness.baseColorTexture.setTexture(saved.original)
    material.pbrMetallicRoughness.setBaseColorFactor(saved.factor)
  } else material.pbrMetallicRoughness.setBaseColorFactor('#ffffff')
  return true
}

export function setMaterialColor(model, materialName, color) {
  const material = model?.getMaterialByName(materialName)
  if (!material) return false
  const saved = scanMaterialTextures.get(material)
  if (saved) material.pbrMetallicRoughness.baseColorTexture.setTexture(saved.neutral)
  material.pbrMetallicRoughness.setBaseColorFactor(color)
  return true
}

export function buildPartColorway(parts, palette) {
  if (!Array.isArray(parts) || !Array.isArray(palette) || palette.length === 0) return {}
  return Object.fromEntries(parts.map((part, index) => [part.id, palette[index % palette.length]]))
}

export const CATEGORIES = [
  { id: 'all', label: 'All' },
  { id: 'marketplace', label: 'Seller marketplace' },
  { id: 'kickcraft', label: 'KickCraft Original' },
  { id: 'fashion', label: 'Fashion' },
  { id: 'sneakers', label: 'Sneakers' },
  { id: 'basketball', label: 'Basketball Shoes' },
  { id: 'running', label: 'Running Shoes' },
]

export const CATALOG = [
  {
    id: 'kickcraft-one',
    name: 'KickCraft One',
    subtitle: 'Original concept · 8 customizable parts',
    price: '₱4,890',
    categories: ['kickcraft', 'sneakers'],
    image: '/images/kickcraft-one-card.png',
    shoeId: 'kickcraft-one',
    status: 'live',
  },
  {
    id: 'nike-air-max',
    name: 'Nike Air Max',
    subtitle: 'Air Max model · 3 customizable parts',
    price: '₱4,890',
    categories: ['sneakers', 'running', 'fashion'],
    image: '/images/nike-air-max-card.png',
    shoeId: 'nike-air-max',
    status: 'live',
  },
  {
    id: 'nike-dunk',
    name: 'Nike Dunk',
    subtitle: 'Dunk Low model · 3 customizable parts',
    price: '₱4,890',
    categories: ['sneakers', 'fashion', 'basketball'],
    image: '/images/nike-dunk-card.png',
    shoeId: 'nike-dunk',
    status: 'live',
  },
  {
    id: 'hoop-one',
    name: 'KickCraft Hoop',
    subtitle: 'High-top basketball · ankle support',
    price: '₱5,290',
    categories: ['kickcraft', 'basketball'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
  {
    id: 'hoop-two',
    name: 'KickCraft Court',
    subtitle: 'Low-cut basketball · lightweight grip',
    price: '₱5,190',
    categories: ['kickcraft', 'basketball'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
  {
    id: 'run-one',
    name: 'KickCraft Stride',
    subtitle: 'Road running · responsive cushion',
    price: '₱5,490',
    categories: ['kickcraft', 'running'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
  {
    id: 'run-two',
    name: 'KickCraft Pace',
    subtitle: 'Trail running · rugged outsole',
    price: '₱5,390',
    categories: ['kickcraft', 'running'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
  {
    id: 'fashion-one',
    name: 'KickCraft Luxe',
    subtitle: 'Fashion · premium leather upper',
    price: '₱6,290',
    categories: ['kickcraft', 'fashion'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
  {
    id: 'fashion-two',
    name: 'KickCraft Drift',
    subtitle: 'Fashion · canvas slip-on silhouette',
    price: '₱5,890',
    categories: ['kickcraft', 'fashion'],
    image: null,
    shoeId: null,
    status: 'soon',
  },
]

export function filterCatalog(catalog, query = '', category = 'all', source = 'all') {
  const q = query.trim().toLowerCase()
  return catalog.filter(card => {
    const matchesSource = source === 'all' || (source === 'seller' ? Boolean(card.sellerUserId) : !card.sellerUserId)
    const matchesCategory =
      category === 'all'
        ? true
        : category === 'kickcraft'
          ? card.categories.includes('kickcraft') || card.name.toLowerCase().includes('kickcraft')
          : card.categories.includes(category)

    const matchesSearch =
      !q ||
      card.name.toLowerCase().includes(q) ||
      card.subtitle.toLowerCase().includes(q) ||
      card.categories.some(c => c.toLowerCase().includes(q))

    return matchesSource && matchesCategory && matchesSearch
  })
}

export function prioritizeLiveCatalog(catalog) {
  return [...catalog].sort((a, b) => Number(b.status === 'live') - Number(a.status === 'live'))
}

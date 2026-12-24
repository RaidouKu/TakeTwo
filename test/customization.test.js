import test from 'node:test'
import assert from 'node:assert/strict'
import * as customization from '../src/customization.js'

const { AIR_MAX_PARTS, PARTS, SHOES, buildPartColorway, setMaterialColor } = customization

test('keeps the original eight-part shoe and adds the three-part Air Max without charms', () => {
  assert.deepEqual(PARTS.map(({ material }) => material), [
    'UpperMaterial',
    'ToeCapMaterial',
    'TongueMaterial',
    'LacesMaterial',
    'HeelPanelMaterial',
    'SideAccentsMaterial',
    'MidsoleMaterial',
    'OutsoleMaterial',
  ])

  assert.deepEqual(AIR_MAX_PARTS.map(({ material }) => material), [
    'UpperMaterial',
    'LacesMaterial',
    'MidsoleMaterial',
  ])

  assert.deepEqual(SHOES.map(({ id, src }) => ({ id, src })), [
    { id: 'kickcraft-one', src: '/models/shoe-soleview-final.glb' },
    { id: 'nike-air-max', src: '/models/nike-air-max-custom.glb' },
    { id: 'nike-dunk', src: '/models/nike-dunk.glb' },
  ])

  for (const shoe of SHOES) {
    assert.equal(shoe.charmOffset, undefined)
    assert.equal(shoe.charmScale, undefined)
    assert.equal(shoe.charmDir, undefined)
  }

  const calls = []
  const upper = {
    pbrMetallicRoughness: {
      setBaseColorFactor: color => calls.push(color),
    },
  }
  const model = {
    getMaterialByName: name => name === 'UpperMaterial' ? upper : null,
  }

  assert.equal(setMaterialColor(model, 'UpperMaterial', '#1f5bff'), true)
  assert.deepEqual(calls, ['#1f5bff'])
  assert.equal(setMaterialColor(model, 'MissingMaterial', '#ffffff'), false)
})

test('charms exports are removed from customization module', () => {
  assert.equal(customization.CHARMS, undefined)
  assert.equal(customization.availableCharms, undefined)
  assert.equal(customization.charmSource, undefined)
  assert.equal(customization.charmScale, undefined)
})

test('buildPartColorway repeats a short palette across every editable part', () => {
  const chalk = { name: 'Chalk', value: '#f4f6f9' }
  const graphite = { name: 'Graphite', value: '#222a38' }

  assert.deepEqual(buildPartColorway(PARTS.slice(0, 3), [chalk, graphite]), {
    upper: chalk,
    'toe-cap': graphite,
    tongue: chalk,
  })
  assert.deepEqual(buildPartColorway(PARTS, []), {})
})

import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import path from 'node:path'

const ROOT = path.resolve('.')

test('frontend views and editors remove charm selectors and <extra-model> tags', () => {
  for (const rel of [
    'src/App.vue',
    'src/components/StudioSections.vue',
    'src/components/ScanRegionEditor.vue',
    'src/components/SellerProductEditor.vue',
    'src/components/AdminPanel.vue',
  ]) {
    const content = readFileSync(path.join(ROOT, rel), 'utf8')
    assert.doesNotMatch(content, /<extra-model/, `${rel} must not render <extra-model> charm elements`)
    assert.doesNotMatch(content, /Place charm|Enable 3D Charms|Accessory Charm:|Preview charm/, `${rel} must not expose charm controls`)
  }
})

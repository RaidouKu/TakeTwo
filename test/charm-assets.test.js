import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import path from 'node:path'

const ROOT = path.resolve('.')

test('Take Two neutral primary and preserved legacy studio layout styles are defined', () => {
  const css = readFileSync(path.join(ROOT, 'src', 'style.css'), 'utf8')
  assert.match(css, /--primary:\s*#000000;/i)
  assert.match(css, /--atelier-navy:\s*#111c2d;/i)
  assert.match(css, /--atelier-ochre:\s*#c98a3a;/i)
  assert.match(css, /@starting-style/)
  assert.match(css, /@keyframes kc-pop/)
  assert.match(css, /prefers-reduced-motion:\s*reduce/)
  assert.match(css, /grid-template-columns:\s*minmax\(0,\s*1fr\)\s*440px/)
})

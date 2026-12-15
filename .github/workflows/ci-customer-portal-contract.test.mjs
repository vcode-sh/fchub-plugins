import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'

const ci = readFileSync(new URL('./ci.yml', import.meta.url), 'utf8')
const installer = readFileSync(new URL('../../scripts/wporg/install-static-analysis-dependencies.sh', import.meta.url), 'utf8')

function job(name) {
  const match = ci.match(new RegExp(`^  ${name}:\\n([\\s\\S]*?)(?=^  [A-Za-z0-9_-]+:\\n|(?![\\s\\S]))`, 'm'))
  assert.ok(match, `Expected ${name} job`)
  return match[1]
}

test('Portal has a public PHP floor matrix with source-only quality and package gates', () => {
  const portal = job('customer-portal')
  assert.match(portal, /runs-on: ubuntu-latest/)
  assert.match(portal, /php_version: \['8\.4', '8\.5'\]/)
  assert.match(portal, /fail-fast: false/)
  assert.match(portal, /persist-credentials: false/)
  assert.match(portal, /uses: shivammathur\/setup-php@[a-f0-9]{40}/)
  assert.match(portal, /php-version: \$\{\{ matrix\.php_version \}\}/)
  for (const command of ['composer install --no-interaction --prefer-dist',
    'composer audit --locked --no-interaction', 'composer test']) {
    const step = portal.split(/\n      - /).find((part) => part.includes(`run: ${command}\n`))
    assert.ok(step, command)
    assert.doesNotMatch(step, /\n        if:/, `${command} runs on both PHP versions`)
  }
  for (const command of ['bash scripts/wporg/install-static-analysis-dependencies.sh fchub-customer-portal',
    'composer lint', 'composer analyse', 'npm run test:js',
    'node --test tests/repository/customer-portal-package-contract.test.mjs']) {
    const step = portal.split(/\n      - /).find((part) => part.includes(`run: ${command}\n`))
    assert.ok(step, command)
    assert.match(step, /if: matrix\.php_version == '8\.5'/)
  }
  assert.match(portal, /node-version: '26'/)
  assert.doesNotMatch(portal, /self-hosted|playwright|composer check|npm ci|bun install|secrets\.|docker|test:contract/)
})

test('Portal contracts trigger CI and the workflow contract runs itself', () => {
  for (const filename of ['.github/workflows/ci-customer-portal-contract.test.mjs',
    'tests/repository/customer-portal-package-contract.test.mjs']) {
    const triggers = ci.slice(0, ci.indexOf('\npermissions:'))
    assert.equal(triggers.split(`- '${filename}'`).length - 1, 2, filename)
  }
  assert.match(job('workflow-contract'), /node --test .*\.github\/workflows\/ci-customer-portal-contract\.test\.mjs/)
})

test('Portal analysis selects pinned public Core while older plugin sources stay unchanged', () => {
  assert.match(installer, /fchub-customer-portal\)/)
  assert.match(installer, /2\.3\.1/)
  assert.match(installer, /dcd1af4986129b61e933bd07d9d71ca04087bbf0a7e947421a2ed065cc9f98c1/)
  assert.match(installer, /1\.6\.0/)
  assert.match(installer, /1c8463feee35527cdd344aa87558afa8cd0e9de07e1a5e14f4e1e8984784e6b4/)
  assert.match(installer, /3\.1\.10/)
  assert.doesNotMatch(installer, /fluent-cart-pro|ignoreErrors/)
})

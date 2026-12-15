import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import test from 'node:test'

const repository = path.resolve(import.meta.dirname, '../..')
const slug = 'fchub-customer-portal'

function write(root, relative, content) {
  const target = path.join(root, relative)
  fs.mkdirSync(path.dirname(target), { recursive: true })
  fs.writeFileSync(target, content)
}

test('Portal builds only production bytes without source mutation or dependency tools', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'portal-package-'))
  t.after(() => fs.rmSync(root, { recursive: true, force: true }))
  fs.copyFileSync(path.join(repository, 'build.sh'), path.join(root, 'build.sh'))
  write(root, 'lib/GitHubUpdater.php', '<?php /* must never be copied */\n')
  write(root, 'wporg/plugins.json', '{"submissionPaused":true}\n')

  const main = fs.readFileSync(path.join(repository, 'plugins', slug, `${slug}.php`), 'utf8')
  const headerVersion = main.match(/\* Version:\s*(\S+)/)?.[1]
  const constantVersion = main.match(/define\('FCHUB_CP_VERSION',\s*'([^']+)'\)/)?.[1]
  assert.ok(headerVersion)
  assert.equal(constantVersion, headerVersion)
  const files = new Map([
    [`${slug}.php`, main],
    ['app/Bootstrap/Plugin.php', '<?php /* bootstrap */\n'],
    ['app/Editor/SampleCustomer.php', '<?php /* production preview */\n'],
    ['blocks/dashboard/block.json', '{"name":"fchub/dashboard"}\n'],
    ['blocks/dashboard/editor.js', '/* editor */\n'],
    ['blocks/dashboard/view.js', '/* frontend */\n'],
    ['blocks/dashboard/sections.js', '/* editor sections */\n'],
    ['blocks/dashboard/style.css', '/* styles */\n'],
    ['blocks/widgets/editor.js', '/* widget editor */\n'],
    ['blocks/greeting/block.json', '{"name":"fchub/greeting"}\n'],
  ])
  const plugin = path.join(root, 'plugins', slug)
  for (const [relative, bytes] of files) write(plugin, relative, bytes)
  for (const relative of [
    '.env', '.distignore', 'unknown.php', 'composer.json', 'composer.lock', 'bun.lock',
    'phpcs.xml', 'phpstan.neon', 'phpunit.contract.xml.dist', 'playwright.live.config.mjs',
    'vendor/autoload.php', 'node_modules/package/index.js', 'tests/fixtures/customer.php',
    'tests/live/guard.php', 'tests/live/.runtime/private.json', 'test-results/screenshot.png',
    'reports/results.json', 'app/secret.json', 'blocks/dashboard/source.map',
    'blocks/dashboard/fixture.php',
  ]) write(plugin, relative, 'PRIVATE CANARY\n')
  write(plugin, 'package.json', '{"scripts":{"test:js":"node --test"}}\n')
  write(root, 'outside.php', '<?php /* outside source */\n')
  fs.symlinkSync(path.join(root, 'outside.php'), path.join(plugin, 'app/linked.php'))
  fs.symlinkSync(path.join(root, 'outside.php'), path.join(plugin, 'blocks/linked.js'))
  for (const tool of ['npm', 'bun', 'composer']) {
    write(root, `bin/${tool}`, '#!/bin/sh\necho "Unexpected dependency/build tool" >&2\nexit 99\n')
    fs.chmodSync(path.join(root, 'bin', tool), 0o755)
  }
  const run = () => execFileSync('bash', ['build.sh', slug], {
    cwd: root,
    env: { ...process.env, PATH: `${root}/bin:${process.env.PATH}`, SOURCE_DATE_EPOCH: '1700000000' },
    stdio: 'pipe',
  })
  const zip = path.join(root, 'dist', `${slug}-${headerVersion}.zip`)
  run()
  const first = fs.readFileSync(zip)
  const inventory = execFileSync('unzip', ['-Z1', zip], { encoding: 'utf8' }).trim().split('\n')
  assert.equal(new Set(inventory).size, inventory.length, 'no duplicate archive entries')
  for (const entry of inventory) {
    assert.ok(entry.startsWith(`${slug}/`), `single safe root: ${entry}`)
    assert.ok(!entry.split('/').includes('..') && !entry.includes('\\'), `safe path: ${entry}`)
  }
  assert.deepEqual(inventory.filter((entry) => !entry.endsWith('/')).sort(),
    [...files.keys()].map((relative) => `${slug}/${relative}`).sort())
  const metadata = execFileSync('zipinfo', ['-l', zip], { encoding: 'utf8' })
  assert.doesNotMatch(metadata, /^l[rwx-]{9}/m, 'no symlink entries')
  for (const [relative, bytes] of files) {
    assert.deepEqual(execFileSync('unzip', ['-p', zip, `${slug}/${relative}`]), Buffer.from(bytes))
  }
  const digest = createHash('sha256').update(first).digest('hex')
  assert.equal(fs.readFileSync(`${zip}.sha256`, 'utf8').trim(), `${digest}  ${path.basename(zip)}`)
  assert.equal(fs.existsSync(path.join(plugin, 'lib')), false, 'no updater source mutation')
  run()
  assert.deepEqual(fs.readFileSync(zip), first, 'same epoch produces identical ZIP bytes')
  assert.equal(fs.existsSync(path.join(plugin, 'lib')), false)
})

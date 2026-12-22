import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import test from 'node:test'

const repository = path.resolve(import.meta.dirname, '../..')

/** Everything allowed at the root of each archive; anything else is a leak. */
const packages = {
  'fchub-redsys': [
    'app', 'assets', 'fchub-redsys.php', 'index.php', 'languages', 'lib', 'uninstall.php',
  ],
  'fchub-payment-plans': ['app', 'assets', 'fchub-payment-plans.php', 'languages', 'lib'],
}

/** Files under a directory, relative to it. */
function filesIn(directory) {
  return fs.readdirSync(directory, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => path.relative(directory, path.join(entry.parentPath, entry.name)))
}

/**
 * The real source and the real build.sh, with npm replaced by a stand-in that
 * emits a recognisable bundle, so the contract needs no network and no install.
 */
function createFixture(t, slug) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'plugin-package-'))
  t.after(() => fs.rmSync(root, { recursive: true, force: true }))
  const source = path.join(repository, 'plugins', slug)
  const plugin = path.join(root, 'plugins', slug)
  const skipped = ['node_modules', 'vendor', 'assets/admin'].map((name) => path.join(source, name))

  fs.cpSync(source, plugin, {
    recursive: true,
    filter: (from) => !skipped.includes(from) && path.basename(from) !== 'node_modules',
  })
  fs.cpSync(path.join(repository, 'lib'), path.join(root, 'lib'), { recursive: true })
  fs.cpSync(path.join(repository, 'build.sh'), path.join(root, 'build.sh'))
  fs.mkdirSync(path.join(root, 'wporg'))
  fs.copyFileSync(path.join(repository, 'wporg/plugins.json'), path.join(root, 'wporg/plugins.json'))

  for (const planted of ['vendor/autoload.php', '.phpunit.result.cache', 'NOTES.md']) {
    fs.mkdirSync(path.dirname(path.join(plugin, planted)), { recursive: true })
    fs.writeFileSync(path.join(plugin, planted), 'must not ship\n')
  }

  fs.mkdirSync(path.join(root, 'bin'))
  fs.writeFileSync(path.join(root, 'bin/npm'), `#!/usr/bin/env bash
set -e
[ "$(basename "$PWD")" = frontend ] || exit 98
[ "$1" = run ] || exit 0
[ -z "$BROKEN_BUILD" ] || exit 0
mkdir -p ../assets/admin/.vite ../assets/admin/assets
echo fresh > ../assets/admin/assets/main.js
echo '{}' > ../assets/admin/.vite/manifest.json
echo '{}' > ../assets/admin/.vite/fc-spa-manifest.json
`, { mode: 0o755 })

  const version = fs.readFileSync(path.join(plugin, `${slug}.php`), 'utf8').match(/\* Version:\s*(\S+)/)[1]
  const zip = path.join(root, 'dist', `${slug}-${version}.zip`)
  const build = (env = {}) => execFileSync('bash', ['build.sh', slug], {
    cwd: root,
    env: { ...process.env, PATH: `${root}/bin:${process.env.PATH}`, SOURCE_DATE_EPOCH: '1700000000', ...env },
    stdio: 'pipe',
  })

  return { build, plugin, zip }
}

for (const [slug, roots] of Object.entries(packages)) {
  test(`${slug} ships all of its runtime files and nothing else`, (t) => {
    const { build, plugin, zip } = createFixture(t, slug)
    build()

    const archived = execFileSync('unzip', ['-Z1', zip], { encoding: 'utf8' })
      .trim().split('\n').filter((entry) => !entry.endsWith('/'))
    const expected = roots.flatMap((name) => {
      const target = path.join(plugin, name)
      return fs.statSync(target).isDirectory() ? filesIn(target).map((file) => `${name}/${file}`) : [name]
    })
    assert.deepEqual(archived.sort(), expected.map((file) => `${slug}/${file}`).sort())
    assert.ok(archived.includes(`${slug}/lib/GitHubUpdater.php`))

    const first = fs.readFileSync(zip)
    build()
    assert.deepEqual(fs.readFileSync(zip), first, 'the same epoch must produce identical bytes')
  })
}

test('fchub-payment-plans ships the bundle built from frontend/, or no archive at all', (t) => {
  const { build, zip } = createFixture(t, 'fchub-payment-plans')

  assert.throws(() => build({ BROKEN_BUILD: '1' }), /assets\/admin\/\.vite\/manifest\.json is missing/)
  assert.equal(fs.existsSync(zip), false)

  build()
  const read = (file) => execFileSync('unzip', ['-p', zip, `fchub-payment-plans/${file}`], { encoding: 'utf8' })
  assert.equal(read('assets/admin/assets/main.js'), 'fresh\n')
  assert.equal(read('assets/admin/.vite/fc-spa-manifest.json'), '{}\n')
  assert.notEqual(read('assets/frontend/product-page.js'), '')
})

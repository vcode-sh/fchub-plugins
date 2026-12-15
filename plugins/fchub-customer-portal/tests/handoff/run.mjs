import {execFileSync, spawnSync} from 'node:child_process';
import {mkdirSync, writeFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const data = JSON.parse(execFileSync('docker', ['exec', 'fchub-playground_wpcli', 'php',
    '/fchub-src/fchub-customer-portal/tests/handoff/export.php'], {encoding: 'utf8', maxBuffer: 24 * 1024 * 1024}));
if (!data.cleanup.rolledBack || data.cleanup.transaction !== '0' || !data.cleanup.fixtureRowsAbsent
    || !data.cleanup.ownerPageSettingsThemeUnchanged || data.cleanup.guardEscapes.length) {
    throw Error('Fixture rollback, owner-state preservation or side-effect isolation was not confirmed.');
}
mkdirSync(new URL('./generated/', import.meta.url), {recursive: true});
writeFileSync(new URL('./generated/manifest.json', import.meta.url), JSON.stringify(data));
console.log(`Exported WordPress ${data.runtime.wordpress}, PHP ${data.runtime.php}, FluentCart ${data.native.runtimeVersion}, `
    + `${data.native.entry}, ${Object.keys(data.assets).length} exact assets. Rollback and unchanged owner state confirmed before Chromium.`);
const env = {...process.env};
delete env.NO_COLOR;
const run = spawnSync(process.execPath, [root + 'node_modules/@playwright/test/cli.js', 'test', '-c',
    root + 'playwright.handoff.config.mjs'], {cwd: root, env, stdio: 'inherit'});
process.exitCode = run.status ?? 1;

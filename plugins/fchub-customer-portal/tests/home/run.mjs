import { execFileSync, spawnSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const data = JSON.parse(execFileSync('docker', ['exec', 'fchub-playground_wpcli', 'php',
    '/fchub-src/fchub-customer-portal/tests/home/export.php'], { encoding: 'utf8', maxBuffer: 8 * 1024 * 1024 }));
if (!data.cleanup.rolledBack || !data.cleanup.ownerPageSettingsThemeUnchanged
    || data.cleanup.transaction !== '0' || data.cleanup.ormTransaction !== 0 || data.cleanup.blocked.length) {
    throw new Error('Home export did not restore its managed fixture before browser start.');
}
const generated = new URL('./generated/', import.meta.url);
mkdirSync(generated, { recursive: true });
writeFileSync(new URL('manifest.json', generated), JSON.stringify(data, null, 2));
writeFileSync(new URL('home.html', generated), '<!doctype html><html lang="en"><head><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Home widget acceptance</title>'
    + `<style>${data.css}</style><style>body{margin:24px}.acceptance-container{max-width:1200px;margin:auto}</style>`
    + `</head><body><main class="acceptance-container">${data.html}</main></body></html>`);
console.log(`Actual WordPress ${data.runtime.wordpress} Home widgets exported; SQL and ORM transactions rolled back before Chromium.`);
const env = { ...process.env };
delete env.NO_COLOR;
const result = spawnSync(process.execPath, [root + 'node_modules/@playwright/test/cli.js', 'test',
    '-c', root + 'playwright.home.config.mjs'], { cwd: root, stdio: 'inherit', env });
process.exitCode = result.status ?? 1;

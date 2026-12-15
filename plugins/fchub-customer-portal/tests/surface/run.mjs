import { execFileSync, spawnSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const output = execFileSync('docker', ['exec', 'fchub-playground_wpcli', 'php',
    '/fchub-src/fchub-customer-portal/tests/surface/export.php'], { encoding: 'utf8', maxBuffer: 8 * 1024 * 1024 });
const data = JSON.parse(output);
if (!data.cleanup.rolledBack || data.cleanup.transaction !== '0') throw new Error('Fixture transaction did not close.');
const generated = new URL('./generated/', import.meta.url);
mkdirSync(generated, { recursive: true });
writeFileSync(new URL('manifest.json', generated), JSON.stringify(data, null, 2));
for (const [name, html] of Object.entries(data.views)) {
    const classic = name === 'classic';
    writeFileSync(new URL(`${name}.html`, generated), '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        + '<meta name="viewport" content="width=device-width, initial-scale=1"><style>'
        + (classic ? data.css.slice(data.css.indexOf('@layer fchub-portal')) : data.css)
        + '</style><style>body{margin:24px}.acceptance-container{max-width:1200px;margin:auto}</style></head><body>'
        + `<main class="acceptance-container">${html}</main></body></html>`);
}
console.log(`Exported ${Object.keys(data.views).length} real/runtime surfaces; fixture rolled back before Chromium starts.`);
const childEnv = { ...process.env };
// Playwright forces colour in worker processes; a second inherited flag only produces Node warnings.
delete childEnv.NO_COLOR;
const run = spawnSync(process.execPath, [root + 'node_modules/@playwright/test/cli.js', 'test', '-c', root + 'playwright.surface.config.mjs'],
    { cwd: root, stdio: 'inherit', env: childEnv });
process.exitCode = run.status ?? 1;

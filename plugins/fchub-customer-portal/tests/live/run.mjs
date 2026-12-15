import {execFileSync, spawn} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {withRuntime, withIncompatibleCore} from './Runtime.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const monorepo = fileURLToPath(new URL('../../../../', import.meta.url));
execFileSync('bash', [`${monorepo}build.sh`, 'fchub-customer-portal'], {cwd: monorepo, stdio: 'inherit'});
const version = readFileSync(`${root}fchub-customer-portal.php`, 'utf8').match(/Version:\s*(\S+)/)[1];
function browser(manifestPath, phase) {
    return new Promise((resolve, reject) => {
        const env = {...process.env, FCHUB_CP_LIVE_MANIFEST: manifestPath, FCHUB_CP_LIVE_PHASE: phase};
        delete env.NO_COLOR;
        const child = spawn(process.execPath, [`${root}node_modules/@playwright/test/cli.js`, 'test', '-c',
            `${root}playwright.live.config.mjs`], {cwd: root, env, stdio: 'inherit', detached: true});
        const stop = () => { try { process.kill(-child.pid, 'SIGTERM'); } catch {} };
        process.once('portal-runtime-stop', stop);
        process.once('SIGINT', stop);
        process.once('SIGTERM', stop);
        child.once('error', reject);
        child.once('exit', code => {
            process.removeListener('portal-runtime-stop', stop);
            process.removeListener('SIGINT', stop);
            process.removeListener('SIGTERM', stop);
            code === 0 ? resolve() : reject(Error(`Browser phase ${phase} failed (${code}).`));
        });
    });
}
await withRuntime(`${monorepo}dist/fchub-customer-portal-${version}.zip`, async manifestPath => {
    await browser(manifestPath, 'normal');
    await withIncompatibleCore(manifestPath, path => browser(path, 'incompatible'));
});

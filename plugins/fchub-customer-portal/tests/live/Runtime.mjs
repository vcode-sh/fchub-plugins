import {execFileSync} from 'node:child_process';
import {mkdirSync, writeFileSync, readFileSync, chmodSync, rmSync, lstatSync} from 'node:fs';
import {randomBytes} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {Resources, recoverStale, docker} from './resources.mjs';
import {loopbackTransport} from './transport.mjs';
import {assemble, configure, digest, writePublicManifest} from './source.mjs';

const here = fileURLToPath(new URL('.', import.meta.url));
const base = `${here}.runtime`;
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
export function inspect(manifestPath, input) {
    const manifest = JSON.parse(readFileSync(manifestPath));
    return JSON.parse(docker(['exec', '-i', '--user', 'www-data', manifest.wordpressContainer, 'php', '/portal-harness/inspect.php'], {input: JSON.stringify(input)}));
}
async function ready(origin) {
    let last;
    for (let attempt = 0; attempt < 40; attempt++) {
        try { const response = await fetch(`${origin}/wp-login.php`, {redirect: 'manual', signal: AbortSignal.timeout(1000)}); last = `${response.status} ${response.headers.get('location')}`; if (response.status === 200) return; } catch (error) { last = `${error.message} ${error.cause?.code}`; }
        await pause(250);
    }
    throw Error(`Disposable WordPress did not become HTTP-ready: ${last}`);
}
function freshManifest(runId, origin) {
    const user = kind => ({login: `${runId}-${kind}`, password: randomBytes(20).toString('hex')});
    return {runId, origin, wordpressContainer: `${runId}-wp`, databaseContainer: `${runId}-db`,
        databaseName: `portal_${runId.replaceAll('-', '_')}`, tablePrefix: `p${randomBytes(4).toString('hex')}_`,
        admin: user('admin'), users: {buyer: user('buyer'), editor: user('editor'), unverified: user('unverified')}};
}
function assertEffects(manifestPath, effects = inspect(manifestPath, {op: 'effects'})) {
    if (effects.runtimeHooks.schedulerCallbacks !== 0 || effects.runtimeHooks.profileIdentityHooks !== 2
        || effects.browser.length || effects.cronCount || Object.values(effects.queueCounts).some(Boolean)) {
        throw Error(`Unexpected runtime effects: ${JSON.stringify(effects)}`);
    }
    return effects;
}

export async function withRuntime(zipPath, execute) {
    execFileSync('findmnt', ['/home/vcode/projects']);
    mkdirSync(base, {recursive: true, mode: 0o700});
    const ownership = lstatSync(base);
    if (!ownership.isDirectory() || ownership.isSymbolicLink() || ownership.uid !== process.getuid()) {
        throw Error('Private runtime parent ownership mismatch.');
    }
    chmodSync(base, 0o700);
    recoverStale(base);
    const runId = `cp-${randomBytes(8).toString('hex')}`;
    const directory = `${base}/${runId}`;
    mkdirSync(directory, {mode: 0o755});
    const resources = new Resources(directory, runId);
    let cleaned = false;
    const cleanup = () => { if (!cleaned) { resources.cleanup(); cleaned = true; } };
    const signal = () => {
        process.emit('portal-runtime-stop');
        try { cleanup(); } catch (error) { console.error(error.message); process.exit(1); }
        process.exit(130);
    };
    process.once('SIGINT', signal);
    process.once('SIGTERM', signal);
    try {
        const loopback = [...randomBytes(3)].map(value => value || 1).join('.');
        const manifest = freshManifest(runId, `http://127.${loopback}`);
        manifest.versions = assemble(directory, zipPath);
        const images = {};
        for (const tag of ['wordpress:php8.4-apache', 'mariadb:12.2.2', 'nginx:stable-alpine']) images[tag] = docker(['image', 'inspect', tag, '--format', '{{.Id}}']);
        manifest.images = images;
        const manifestPath = `${directory}/manifest.json`;
        writeFileSync(manifestPath, JSON.stringify(manifest), {mode: 0o600});
        writePublicManifest(directory, manifest);
        writeFileSync(`${directory}/phase`, 'setup', {mode: 0o644});
        mkdirSync(`${directory}/effects`, {mode: 0o777});
        chmodSync(`${directory}/effects`, 0o777);
        writeFileSync(`${directory}/effects/effects.jsonl`, '', {mode: 0o666});
        chmodSync(`${directory}/effects/effects.jsonl`, 0o666);
        const password = randomBytes(24).toString('hex');
        configure(directory, manifest, password, here);
        chmodSync(`${directory}/site/wp-config.php`, 0o644);
        writeFileSync(`${directory}/site/portal-avatar.svg`, '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="#ddd"/></svg>');
        writeFileSync(`${directory}/database.env`, `MARIADB_DATABASE=${manifest.databaseName}\nMARIADB_USER=portal\nMARIADB_PASSWORD=${password}\nMARIADB_ROOT_PASSWORD=${randomBytes(24).toString('hex')}\n`, {mode: 0o600});
        const network = `${runId}-net`;
        const labels = ['--label', `fchub.portal.run=${runId}`];
        resources.create('network', network, ['network', 'create', '--internal', ...labels, network]);
        resources.create('container', manifest.databaseContainer, ['run', '-d', '--name', manifest.databaseContainer, ...labels,
            '--network', network, '--tmpfs', '/var/lib/mysql:rw,size=512m', '--env-file', `${directory}/database.env`, images['mariadb:12.2.2']]);
        for (let attempt = 0; attempt < 60; attempt++) {
            try { docker(['exec', manifest.databaseContainer, 'healthcheck.sh', '--connect', '--innodb_initialized'], {stdio: ['pipe', 'pipe', 'pipe']}); break; }
            catch { if (attempt === 59) throw Error('Disposable database readiness failed.'); await pause(500); }
        }
        resources.create('container', manifest.wordpressContainer, ['run', '-d', '--name', manifest.wordpressContainer, ...labels,
            '--network', network,
            '--mount', `type=bind,src=${directory}/site,dst=/var/www/html`,
            '--mount', `type=bind,src=${directory},dst=/portal-harness,readonly`,
            '--mount', `type=bind,src=${directory}/effects,dst=/portal-effects`,
            '--mount', `type=bind,src=${directory}/php.ini,dst=/usr/local/etc/php/conf.d/portal.ini,readonly`,
            images['wordpress:php8.4-apache']]);
        // Setup runs as root through private CLI; only the completed synthetic web tree becomes writable by Apache.
        docker(['exec', manifest.wordpressContainer, 'php', '/portal-harness/setup.php']);
        docker(['exec', manifest.wordpressContainer, 'chown', `${process.getuid()}:${process.getgid()}`, '/portal-effects/seed.json']);
        Object.assign(manifest, JSON.parse(readFileSync(`${directory}/effects/seed.json`)));
        rmSync(`${directory}/effects/seed.json`);
        writeFileSync(manifestPath, JSON.stringify(manifest));
        writePublicManifest(directory, manifest);
        docker(['exec', manifest.wordpressContainer, 'chown', '-R', 'www-data:www-data', '/var/www/html/wp-content/uploads']);
        loopbackTransport(resources, manifest, network, directory, images['nginx:stable-alpine']);
        writeFileSync(manifestPath, JSON.stringify(manifest));
        writePublicManifest(directory, manifest);
        writeFileSync(`${directory}/phase`, 'safety-probe');
        docker(['exec', '--user', 'www-data', manifest.wordpressContainer, 'php', '/portal-harness/safety.php']);
        writeFileSync(`${directory}/phase`, 'browser');
        try { await ready(manifest.origin); } catch (error) {
            console.error(readFileSync(`${directory}/effects/effects.jsonl`, 'utf8'));
            console.error(docker(['logs', '--tail', '20', manifest.wordpressContainer]));
            throw error;
        }
        assertEffects(manifestPath);
        console.log(`Disposable runtime ready: WordPress ${manifest.versions.wordpress}, FluentCart ${manifest.versions.fluentCart}; internal network, tmpfs DB, loopback HTTP.`);
        try {
            await execute(manifestPath);
        } finally {
            const effects = inspect(manifestPath, {op: 'effects'});
            console.log(`Runtime effects: ${effects.setup.length} setup records, ${effects.backgroundSuppressions.length} explicit background suppressions, ${effects.browser.length} unexpected browser attempts, ${effects.events.length} native events; cron=${effects.cronCount}, queues=${JSON.stringify(effects.queueCounts)}.`);
            assertEffects(manifestPath, effects);
        }
    } finally {
        process.removeListener('SIGINT', signal);
        process.removeListener('SIGTERM', signal);
        cleanup();
        console.log('Verified run-owned containers, network and private directory removed.');
    }
}

export async function withIncompatibleCore(manifestPath, execute) {
    const manifest = JSON.parse(readFileSync(manifestPath));
    const directory = fileURLToPath(new URL('.', `file://${manifestPath}`));
    const file = `${directory}/site/wp-content/plugins/fluent-cart/fluent-cart.php`;
    const original = readFileSync(file, 'utf8');
    const altered = original.replace("'FLUENTCART_VERSION', '2.3.1'", "'FLUENTCART_VERSION', '2.4.0'");
    if (altered === original) throw Error('Copied Core version constant not found.');
    try {
        writeFileSync(`${directory}/phase`, 'incompatible');
        writeFileSync(file, altered);
        docker(['restart', manifest.wordpressContainer]);
        await ready(manifest.origin);
        console.log(`Copied Core metadata fallback: ${digest(original)} -> ${digest(altered)}, 2.3.1 -> 2.4.0.`);
        await execute(manifestPath);
    } finally {
        writeFileSync(file, original);
        writeFileSync(`${directory}/phase`, 'browser');
        docker(['restart', manifest.wordpressContainer]);
        await ready(manifest.origin);
        if (digest(readFileSync(file)) !== digest(original)) throw Error('Copied Core restoration failed.');
    }
}

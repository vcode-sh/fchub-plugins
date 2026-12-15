import {execFileSync} from 'node:child_process';
import {writeFileSync, readFileSync, existsSync, readdirSync, rmSync} from 'node:fs';

export function docker(args, options = {}) {
    return execFileSync('docker', args, {encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, timeout: 120000, ...options}).trim();
}

// Every allocated resource is recoverable by exact name, ID and run label, even after a partial start.
export class Resources {
    constructor(directory, runId) {
        this.directory = directory;
        this.path = `${directory}/resources.json`;
        this.runId = runId;
        this.items = [];
        this.save();
    }
    save() { writeFileSync(this.path, JSON.stringify({runId: this.runId, ownerPid: process.pid, items: this.items}), {mode: 0o600}); }
    create(type, name, args) {
        const item = {type, name, id: null};
        this.items.push(item);
        this.save();
        item.id = docker(args);
        this.save();
        return item.id;
    }
    restoreOwnership(container) {
        const expected = [['site', '/var/www/html'], ['effects', '/portal-effects']];
        for (const [local, target] of expected) {
            if (!container.Mounts?.some(mount => mount.Source === `${this.directory}/${local}` && mount.Destination === target)) {
                throw Error('Refusing ownership restore for unexpected runtime mounts.');
            }
        }
        const owner = `${process.getuid()}:${process.getgid()}`;
        if (container.State.Running) {
            docker(['exec', container.Id, 'chown', '-R', owner, '/var/www/html', '/portal-effects']);
            return;
        }
        const helper = this.create('container', `${this.runId}-permissions`, ['container', 'create',
            '--name', `${this.runId}-permissions`, '--label', `fchub.portal.run=${this.runId}`,
            '--network', 'none', '--read-only', '--cap-drop', 'ALL', '--cap-add', 'CHOWN', '--cap-add', 'DAC_OVERRIDE',
            ...expected.flatMap(([local, target]) => ['--mount', `type=bind,src=${this.directory}/${local},dst=${target}`]),
            '--entrypoint', 'chown', container.Image, '-R', owner, '/var/www/html', '/portal-effects']);
        docker(['start', '-a', helper]);
        const result = JSON.parse(docker(['container', 'inspect', helper]))[0];
        if (result.Id !== helper || result.Config.Labels['fchub.portal.run'] !== this.runId || result.State.ExitCode !== 0) {
            throw Error('Run-owned ownership recovery failed.');
        }
        docker(['container', 'rm', helper]);
    }
    cleanup() {
        for (const item of [...this.items].reverse()) {
            let result;
            try { result = JSON.parse(docker([item.type, 'inspect', item.id || item.name]))[0]; }
            catch (error) {
                if (/No such (container|network|object)/i.test(String(error.stderr))) continue;
                throw error;
            }
            const labels = result.Config?.Labels || result.Labels;
            if (labels?.['fchub.portal.run'] !== this.runId || (item.id && result.Id !== item.id)) {
                throw Error(`Refusing cleanup of unowned ${item.type}: ${item.name}`);
            }
            if (item.type === 'container' && item.name !== `${this.runId}-permissions` && result.Mounts?.some(mount => mount.Source === `${this.directory}/site` && mount.Destination === '/var/www/html')) {
                this.restoreOwnership(result);
            }
            docker(item.type === 'container' ? ['container', 'rm', '-f', result.Id] : ['network', 'rm', result.Id]);
        }
        rmSync(this.directory, {recursive: true});
    }
}

export function recoverStale(base) {
    for (const name of readdirSync(base)) {
        const directory = `${base}/${name}`;
        const path = `${directory}/resources.json`;
        if (!name.startsWith('cp-') || !existsSync(path)) throw Error('Unexpected private runtime directory.');
        const saved = JSON.parse(readFileSync(path));
        if (saved.ownerPid !== process.pid) {
            let alive = false;
            try { process.kill(saved.ownerPid, 0); alive = true; } catch {}
            if (alive) throw Error('Another live runtime owns this private directory.');
        }
        if (saved.runId !== name) throw Error('Runtime ownership manifest mismatch.');
        const resources = Object.create(Resources.prototype);
        Object.assign(resources, {directory, path, ...saved});
        resources.cleanup();
    }
}

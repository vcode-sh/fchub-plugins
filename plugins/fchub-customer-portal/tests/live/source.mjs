import {execFileSync} from 'node:child_process';
import {cpSync, mkdirSync, readdirSync, lstatSync, readFileSync, writeFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {resolve} from 'node:path';
import {docker} from './resources.mjs';

const owner = 'fchub-playground_wordpress';
const coreFiles = ['index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-cron.php',
    'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php'];
export const digest = value => createHash('sha256').update(value).digest('hex');

function validateTree(path) {
    for (const entry of readdirSync(path, {withFileTypes: true})) {
        const child = `${path}/${entry.name}`;
        if (lstatSync(child).isSymbolicLink()) throw Error(`Symlink forbidden in runtime source: ${entry.name}`);
        if (entry.isDirectory()) validateTree(child);
        else if (!entry.isFile()) throw Error('Non-regular runtime source file.');
    }
}

export function assemble(directory, zipPath) {
    const site = `${directory}/site`;
    mkdirSync(`${site}/wp-content/plugins`, {recursive: true});
    mkdirSync(`${site}/wp-content/themes`, {recursive: true});
    for (const source of ['wp-admin', 'wp-includes', ...coreFiles]) {
        docker(['cp', `${owner}:/var/www/html/${source}`, `${site}/${source}`]);
    }
    for (const [source, target] of [['plugins/fluent-cart', 'plugins/fluent-cart'], ['themes/twentytwentyfive', 'themes/twentytwentyfive']]) {
        docker(['cp', `${owner}:/var/www/html/wp-content/${source}`, `${site}/wp-content/${target}`]);
    }
    validateTree(site);
    const entries = execFileSync('unzip', ['-Z1', resolve(zipPath)], {encoding: 'utf8'}).trim().split('\n');
    if (entries.some(path => !path.startsWith('fchub-customer-portal/') || path.split('/').includes('..') || /\/(tests|vendor|node_modules|\.runtime)\//.test(path))) {
        throw Error('Candidate ZIP contains an unexpected path.');
    }
    execFileSync('unzip', ['-q', resolve(zipPath), '-d', `${site}/wp-content/plugins`]);
    validateTree(`${site}/wp-content/plugins/fchub-customer-portal`);
    const version = readFileSync(`${site}/wp-includes/version.php`, 'utf8').match(/\$wp_version\s*=\s*'([^']+)'/)[1];
    const core = readFileSync(`${site}/wp-content/plugins/fluent-cart/fluent-cart.php`, 'utf8');
    if (version !== '7.1.4' || !core.includes("'FLUENTCART_VERSION', '2.3.1'")) throw Error('Unexpected installed runtime versions.');
    return {wordpress: version, fluentCart: '2.3.1', coreHash: digest(core), candidateZipSha256: digest(readFileSync(zipPath))};
}

export function configure(directory, manifest, password, sourceDirectory) {
    const site = `${directory}/site`;
    const config = `<?php\ndefine('DB_NAME', '${manifest.databaseName}');\ndefine('DB_USER', 'portal');\ndefine('DB_PASSWORD', '${password}');\ndefine('DB_HOST', '${manifest.databaseContainer}');\ndefine('DB_CHARSET', 'utf8mb4');\n$table_prefix = '${manifest.tablePrefix}';\ndefine('WP_HOME', '${manifest.origin}');\ndefine('WP_SITEURL', '${manifest.origin}');\ndefine('DISABLE_WP_CRON', true);\ndefine('AUTOMATIC_UPDATER_DISABLED', true);\ndefine('WP_AUTO_UPDATE_CORE', false);\ndefine('WP_ENVIRONMENT_TYPE', 'local');\ndefine('WP_DISABLE_FATAL_ERROR_HANDLER', true);\ndefine('WP_DEBUG', false);\ndefine('WP_CACHE', false);\ndefine('DISALLOW_FILE_MODS', true);\n`;
    writeFileSync(`${site}/wp-config.php`, config + ['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'].map(key => `define('${key}', '${digest(password + key)}');`).join('\n') + "\nif (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');\nrequire_once ABSPATH . 'wp-settings.php';\n", {mode: 0o600});
    writeFileSync(`${site}/.htaccess`, '<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n');
    mkdirSync(`${site}/wp-content/mu-plugins`, {recursive: true});
    cpSync(`${sourceDirectory}/guard.php`, `${site}/wp-content/mu-plugins/portal-guard.php`);
    for (const file of ['setup.php', 'inspect.php', 'safety.php']) cpSync(`${sourceDirectory}/${file}`, `${directory}/${file}`);
    writeFileSync(`${directory}/php.ini`, 'sendmail_path=/bin/false\ndisable_functions=mail\nopcache.enable=0\ndisplay_errors=Off\nlog_errors=On\n');
}

export function writePublicManifest(directory, manifest) {
    const {admin, users, ...publicData} = manifest;
    publicData.users = Object.fromEntries(Object.entries(users).map(([key, {password, ...user}]) => [key, user]));
    writeFileSync(`${directory}/public.json`, JSON.stringify(publicData), {mode: 0o644});
}

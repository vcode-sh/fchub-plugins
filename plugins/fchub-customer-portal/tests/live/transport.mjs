import {writeFileSync} from 'node:fs';
import {docker} from './resources.mjs';

// A fixed-upstream loopback proxy supplies standard HTTP port 80 without changing the isolated app network.
export function loopbackTransport(resources, manifest, network, directory, image) {
    const container = JSON.parse(docker(['container', 'inspect', manifest.wordpressContainer]))[0];
    if (container.Config.Labels['fchub.portal.run'] !== manifest.runId
        || Object.keys(container.NetworkSettings.Networks).join() !== network) throw Error('HTTP container ownership/network mismatch.');
    const address = container.NetworkSettings.Networks[network].IPAddress;
    const bind = new URL(manifest.origin).hostname;
    if (!/^127\.\d+\.\d+\.\d+$/.test(bind)) throw Error('Proxy requires an exact loopback address.');
    const config = `user root;\npid /tmp/nginx.pid;\nerror_log /dev/stderr warn;\nevents { worker_connections 128; }\nhttp {\n access_log off;\n client_body_temp_path /tmp/body;\n proxy_temp_path /tmp/proxy;\n fastcgi_temp_path /tmp/fastcgi;\n uwsgi_temp_path /tmp/uwsgi;\n scgi_temp_path /tmp/scgi;\n server {\n  listen ${bind}:80;\n  location / {\n   proxy_pass http://${address}:80;\n   proxy_set_header Host $http_host;\n   proxy_set_header Connection "";\n   proxy_redirect off;\n   proxy_http_version 1.1;\n   proxy_buffering off;\n   proxy_request_buffering off;\n  }\n }\n}\n`;
    writeFileSync(`${directory}/nginx.conf`, config, {mode: 0o644});
    manifest.proxyContainer = `${manifest.runId}-proxy`;
    resources.create('container', manifest.proxyContainer, ['run', '-d', '--name', manifest.proxyContainer,
        '--label', `fchub.portal.run=${manifest.runId}`, '--network', 'host', '--cap-drop', 'ALL',
        '--cap-add', 'NET_BIND_SERVICE', '--security-opt', 'no-new-privileges:true', '--read-only',
        '--tmpfs', '/tmp:rw,noexec,nosuid,size=32m', '--mount',
        `type=bind,src=${directory}/nginx.conf,dst=/portal-proxy/nginx.conf,readonly`,
        '--entrypoint', 'nginx', image, '-g', 'daemon off;', '-c', '/portal-proxy/nginx.conf']);
    manifest.transport = {mode: 'fixed-upstream nginx proxy', bind, port: 80, upstream: `${address}:80`,
        appNetwork: network, proxyNetwork: 'host', capability: 'NET_BIND_SERVICE'};
}

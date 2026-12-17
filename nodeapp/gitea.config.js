/**
 * PM2 app config for a Gitea instance managed by hcpp-nodeapp. Uses the shared
 * Gitea binary (no NodeJS); nodeapp.js supplies the name ("gitea | <domain>"),
 * user, domain, cwd and the allocated port from
 * /usr/local/hestia/data/hcpp/ports/<user>/<domain>.ports (gitea_port).
 *
 * Each time PM2 parses this file (start, or restart by config file) the [server]
 * ROOT_URL (http/https), HTTP_PORT and LOCAL_ROOT_URL in custom/conf/app.ini are
 * brought up to date.
 */
module.exports = {
    apps: (function() {
        const fs = require('fs');

        // Load default PM2 compatible nodeapp configuration.
        let nodeapp = require('/usr/local/hestia/plugins/nodeapp/nodeapp.js')(__filename);
        const domain = nodeapp._domain;
        const user = nodeapp._user;
        const ini = __dirname + '/custom/conf/app.ini';

        // Set KEY = value inside [section]; mirrors Gitea::set_ini_value() in gitea.php
        function setIni(text, section, key, value) {
            const lines = text.split(/\r?\n/);
            const esc = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            let current = '';
            let last = -1;
            let found = (section === '');
            for (let i = 0; i < lines.length; i++) {
                const m = lines[i].match(/^\s*\[([^\]]+)\]\s*$/);
                if (m) {
                    current = m[1].trim();
                    if (current === section) { found = true; last = i; }
                    continue;
                }
                if (current !== section) continue;
                if (lines[i].trim() !== '') last = i;
                if (new RegExp('^\\s*' + esc + '\\s*=').test(lines[i])) {
                    lines[i] = key + ' = ' + value;
                    return lines.join('\n');
                }
            }
            if (!found) {
                if (lines[lines.length - 1] !== '') lines.push('');
                lines.push('[' + section + ']', key + ' = ' + value, '');
                return lines.join('\n');
            }
            if (section === '' && last < 0) {
                lines.unshift(key + ' = ' + value);
                return lines.join('\n');
            }
            lines.splice(last + 1, 0, key + ' = ' + value);
            return lines.join('\n');
        }

        // http or https, depending on whether the domain has a certificate
        let url = 'http://';
        const sslPath = '/home/' + user + '/conf/web/' + domain + '/ssl';
        if (fs.existsSync(sslPath) && fs.readdirSync(sslPath).length !== 0) {
            url = 'https://';
        }
        url += domain + '/';

        // Bring app.ini up to date; only write when something changed
        if (fs.existsSync(ini)) {
            const before = fs.readFileSync(ini, 'utf8');
            let after = setIni(before, 'server', 'ROOT_URL', url);
            if (nodeapp._port > 0) {
                after = setIni(after, 'server', 'HTTP_PORT', String(nodeapp._port));
                after = setIni(after, 'server', 'LOCAL_ROOT_URL', 'http://127.0.0.1:' + nodeapp._port + '/');
            }
            if (after !== before) fs.writeFileSync(ini, after);
        }

        // Run the shared Gitea binary directly (not through NodeJS)
        nodeapp.script = '/opt/hcpp-gitea/gitea';
        nodeapp.interpreter = 'none';
        delete nodeapp.interpreter_args; // nodeapp's .debug mode is NodeJS only
        nodeapp.args = ['web', '--config', ini];
        nodeapp.env = Object.assign({}, nodeapp.env, {
            GITEA_WORK_DIR: __dirname,
            GITEA_CUSTOM: __dirname + '/custom',
            HOME: '/home/' + user,
            USER: user
        });
        nodeapp.kill_timeout = 10000; // allow Gitea's graceful shutdown
        return [nodeapp];
    })()
}

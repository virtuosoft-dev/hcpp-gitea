<?php
/**
 * End-to-end integration for hcpp-gitea; included by test-gitea.php --integration
 * (root, HestiaCP with pluginable, nodeapp and the gitea plugin installed).
 * Creates and removes its own throwaway Hestia user and domains.
 *
 * Optional environment:
 *   GITEA_TEST_TLD   parent domain for throwaway domains (default "dev.cc"; hcpp-webscale
 *                    servers only accept single-label sub-domains of their wildcard domain)
 *   GITEA_TEST_KEEP  "1" keeps the throwaway user (and its remaining domains)
 */

global $hcpp;

function sh( $cmd, &$rc = null ) {
    $out = []; $rc = 0;
    exec( $cmd . ' 2>&1', $out, $rc );
    return implode( "\n", $out );
}
function hst( $cmd, &$rc = null ) {
    return sh( '/usr/local/hestia/bin/' . $cmd, $rc );
}
function pm2_apps( $user ) {
    global $hcpp;
    $raw = (string) $hcpp->runuser( $user, 'pm2 jlist 2>/dev/null' );
    $list = json_decode( '[' . $hcpp->delLeftMost( $raw, '[' ), true );
    $apps = [];
    foreach ( is_array( $list ) ? $list : [] as $p ) {
        $apps[$p['name']] = [ 'id' => $p['pm_id'], 'pid' => $p['pid'], 'status' => $p['pm2_env']['status'],
                              'restarts' => $p['pm2_env']['restart_time'], 'interpreter' => $p['pm2_env']['exec_interpreter'] ?? '' ];
    }
    return $apps;
}
function has_ssl( $user, $domain ) {
    $dir = "/home/$user/conf/web/$domain/ssl";
    return is_dir( $dir ) && count( array_diff( scandir( $dir ), [ '.', '..' ] ) ) > 0;
}

// Requests go through nginx at the domain's IP with the real Host/SNI (curl --resolve)
$GLOBALS['scheme'] = [];
function scheme( $domain ) { return $GLOBALS['scheme'][$domain] ?? 'http'; }
function url( $domain, $path = '/', $auth = '' ) {
    return scheme( $domain ) . '://' . ( $auth !== '' ? "$auth@" : '' ) . $domain . $path;
}
function curl( $ip, $domain, $args ) {
    $port = scheme( $domain ) === 'https' ? 443 : 80;
    return sh( 'curl -sk --max-time 20 --resolve ' . escapeshellarg( "$domain:$port:$ip" ) . ' ' . $args );
}
function http_code( $ip, $domain, $path = '/', $extra = '' ) {
    return trim( curl( $ip, $domain, "-o /dev/null -w %{http_code} $extra " . escapeshellarg( url( $domain, $path ) ) ) );
}
// Wait until this domain's Gitea answers /api/v1/version (a bare 200 could be nginx's default vhost)
function wait_gitea( $ip, $domain, $tries = 30 ) {
    for ( $i = 0; $i < $tries; $i++ ) {
        if ( Gitea::probe_ok( curl( $ip, $domain, '-w ' . escapeshellarg( '\n%{http_code}' ) . ' ' . escapeshellarg( url( $domain, '/api/v1/version' ) ) ) ) ) return true;
        sleep( 2 );
    }
    return false;
}
function git_cmd( $ip, $domain, $args ) {
    $port = scheme( $domain ) === 'https' ? 443 : 80;
    return sh( 'git -c http.curloptResolve=' . escapeshellarg( "$domain:$port:$ip" ) . ' -c http.sslVerify=false ' . $args );
}
// Abort the run when a prerequisite fails (cleanup still happens)
function must( $cond, $name, $detail = '' ) {
    if ( ! ok( $cond, $name, $detail ) ) throw new Exception( "prerequisite failed: $name" );
}
function ini_value( $file, $section, $key ) {
    $ini = @parse_ini_string( preg_replace( '/^;.*$/m', '', (string) @file_get_contents( $file ) ), true, INI_SCANNER_RAW );
    if ( $section === '' ) return $ini[$key] ?? null;
    return $ini[$section][$key] ?? null;
}
function gitea_as_user( $user, $domain, $args ) {
    $p = Gitea::paths( $user, $domain );
    return sh( 'cd ' . escapeshellarg( $p['work'] ) . ' && runuser -u ' . escapeshellarg( $user ) . ' -- env HOME=' . escapeshellarg( "/home/$user" )
        . ' GITEA_WORK_DIR=' . escapeshellarg( $p['work'] ) . ' ' . Gitea::BIN . ' ' . $args . ' --config ' . escapeshellarg( $p['app_ini'] ) );
}
function dec( $html ) { return html_entity_decode( (string) $html, ENT_QUOTES | ENT_HTML5 ); }
function oneline( $s ) { return trim( preg_replace( '/\s+/', ' ', (string) $s ) ); }

echo "\n# Integration\n";
$tld = getenv( 'GITEA_TEST_TLD' ) ?: 'dev.cc';
$suffix = bin2hex( random_bytes( 3 ) );
$user = 'gt' . $suffix;
$domain = "gt-$suffix.$tld";
$domain2 = "gtqi-$suffix.$tld";
$user_pass = 'U' . bin2hex( random_bytes( 8 ) );
$admin = 'giteaadmin';
$admin_pass = 'P' . bin2hex( random_bytes( 8 ) );
$admin_email = "admin@$domain";
$tmp = sys_get_temp_dir() . "/hcpp-gitea-test-$suffix";
mkdir( $tmp, 0700 );
$ip = trim( sh( "/usr/local/hestia/bin/v-list-sys-ips plain | head -n1 | cut -f1" ) );
echo "# user=$user domain=$domain ip=$ip\n";

try {
    // ---------------------------------------------------------------- plugin install
    $version = trim( (string) @file_get_contents( Gitea::VERSION_FILE ) );
    ok( is_executable( Gitea::BIN ), 'shared binary installed', Gitea::BIN );
    ok( version_compare( $version, Gitea::PINNED_VERSION, '>=' ), "binary version $version >= pinned " . Gitea::PINNED_VERSION );
    ok( strpos( sh( Gitea::BIN . ' --version' ), "gitea version $version" ) !== false, 'binary reports recorded version' );
    ok( is_file( '/usr/local/hestia/web/src/app/WebApp/Installers/Gitea/GiteaSetup.php' ), 'Quick Install app copied into Hestia' );
    ok( isset( $hcpp->gitea ) && $hcpp->gitea instanceof Gitea, 'plugin registered as $hcpp->gitea' );
    ok( is_file( '/usr/local/hestia/data/hcpp/uninstallers/gitea' ), 'uninstall script registered' );
    $hooked = (string) @file_get_contents( '/usr/local/hestia/data/hcpp/hooked-cmds' );
    ok( preg_match( '/^v_delete_web_domain$/m', $hooked ) === 1, 'v-delete-web-domain is hooked' );
    $r = hst( 'v-invoke-plugin gitea_install' );
    ok( strpos( $r, 'already installed' ) !== false, 'gitea_install is a no-op when current', $r );
    $hooks = [];
    foreach ( [ 'nodeapp_autoupdate', 'nodeapp_write_conf_nodeapp', 'v_delete_web_domain', 'v_suspend_web_domain',
                'v_add_web_domain_ssl', 'v_add_web_domain_ssl_output', 'v_delete_web_domain_ssl_output', 'hcpp_add_webapp_xpath' ] as $tag ) {
        foreach ( $hcpp->hcpp_filters[$tag] ?? [] as $cb ) {
            if ( is_array( $cb ) && $cb[0] instanceof Gitea ) $hooks[] = $tag;
        }
    }
    eq( count( array_unique( $hooks ) ), 8, 'Gitea hooks registered (incl. daily nodeapp_autoupdate)', implode( ',', $hooks ) );

    // ---------------------------------------------------------------- throwaway user + domain
    hst( 'v-add-user ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $user_pass ) . ' ' . escapeshellarg( "$user@example.com" ) . ' default', $rc );
    must( $rc === 0, 'create throwaway user' );
    hst( 'v-change-user-shell ' . escapeshellarg( $user ) . ' bash', $rc );
    must( $rc === 0, 'user shell bash' );
    $out = hst( 'v-add-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' ' . escapeshellarg( $ip ), $rc );
    must( $rc === 0, 'create throwaway domain', $out );
    $GLOBALS['scheme'][$domain] = has_ssl( $user, $domain ) ? 'https' : 'http';
    echo "# domain scheme: " . scheme( $domain ) . "\n";

    // A Hestia-managed SSH key must survive Gitea (SSH_CREATE_AUTHORIZED_KEYS_FILE = false)
    sh( 'ssh-keygen -q -t ed25519 -N "" -C hcpp-gitea-test -f ' . escapeshellarg( "$tmp/key" ) );
    hst( 'v-add-user-ssh-key ' . escapeshellarg( $user ) . ' ' . escapeshellarg( trim( file_get_contents( "$tmp/key.pub" ) ) ) );
    $keys_file = "/home/$user/.ssh/authorized_keys";
    clearstatcache();
    $keys_before = [ md5_file( $keys_file ), filemtime( $keys_file ) ];

    // ---------------------------------------------------------------- setup validation
    $bad = [ 'user' => $user, 'domain' => $domain, 'gitea_username' => $admin, 'gitea_email' => $admin_email, 'gitea_password' => 'short' ];
    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $bad ) ) );
    ok( strpos( $r, 'ERROR: The Gitea admin password must be at least 8 characters.' ) !== false, 'setup rejects short password', $r );
    $bad['gitea_password'] = $admin_pass; $bad['gitea_username'] = 'admin..x';
    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $bad ) ) );
    ok( strpos( $r, 'ERROR: Invalid Gitea admin username' ) !== false, 'setup rejects invalid admin username', $r );
    $bad['gitea_username'] = 'api'; // reserved by Gitea itself (passes our regex)
    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $bad ) ) );
    ok( strpos( $r, 'ERROR: Unable to create the Gitea admin user' ) !== false, 'Gitea-side rejection (reserved name) is reported', $r );
    echo "#   " . oneline( $r ) . "\n";
    ok( ! file_exists( Gitea::paths( $user, $domain )['db'] ), 'failed setup removes its fresh database so a retry works' );
    $bad['gitea_username'] = $admin; $bad['domain'] = "nope-$suffix.$tld";
    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $bad ) ) );
    ok( strpos( $r, 'ERROR: Unknown user or domain.' ) !== false, 'setup rejects unknown domain', $r );

    // ---------------------------------------------------------------- setup
    $t0 = microtime( true );
    $opts = [ 'user' => $user, 'domain' => $domain, 'gitea_username' => $admin, 'gitea_email' => $admin_email, 'gitea_password' => $admin_pass ];
    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $opts ) ) );
    echo "#   " . trim( $r ) . sprintf( " (%.1fs)\n", microtime( true ) - $t0 );
    must( strpos( $r, "OK: Gitea installed for $domain" ) === 0, 'gitea_setup OK', $r );

    $p = Gitea::paths( $user, $domain );
    $info = json_decode( hst( 'v-list-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' json' ), true );
    eq( $info[$domain]['PROXY'] ?? null, 'NodeApp', 'proxy template switched to NodeApp' );
    ok( is_file( $p['config_js'] ), 'gitea.config.js copied' );
    clearstatcache();
    eq( substr( sprintf( '%o', fileperms( $p['app_ini'] ) ), -4 ), '0600', 'app.ini mode 0600' );
    eq( substr( sprintf( '%o', fileperms( $p['data'] ) ), -4 ), '0750', 'data dir mode 0750' );
    eq( posix_getpwuid( fileowner( $p['app_ini'] ) )['name'], $user, 'app.ini owned by user' );
    eq( posix_getpwuid( fileowner( $p['db'] ) )['name'], $user, 'gitea.db owned by user' );
    $port = Gitea::parse_port( file_get_contents( "/usr/local/hestia/data/hcpp/ports/$user/$domain.ports" ) );
    ok( $port > 0, "gitea_port allocated ($port)" );
    eq( ini_value( $p['app_ini'], 'server', 'HTTP_PORT' ), (string) $port, 'app.ini HTTP_PORT matches allocated port' );
    eq( ini_value( $p['app_ini'], 'server', 'ROOT_URL' ), scheme( $domain ) . "://$domain/", 'app.ini ROOT_URL matches domain SSL state' );
    eq( ini_value( $p['app_ini'], '', 'RUN_USER' ), $user, 'app.ini RUN_USER' );
    ok( strpos( (string) @file_get_contents( "/home/$user/conf/web/$domain/nginx.conf_nodeapp" ), 'location ^~ / {' ) !== false, 'nginx.conf_nodeapp root location rewritten (^~)' );
    ok( strpos( (string) @file_get_contents( "/home/$user/conf/web/$domain/nginx.ssl.conf_nodeapp" ), 'location ^~ / {' ) !== false, 'nginx.ssl.conf_nodeapp root location rewritten (^~)' );
    clearstatcache();
    ok( [ md5_file( $keys_file ), filemtime( $keys_file ) ] === $keys_before, 'Hestia ~/.ssh/authorized_keys untouched by Gitea' );

    $apps = pm2_apps( $user );
    $name = Gitea::app_name( $domain );
    ok( isset( $apps[$name] ) && $apps[$name]['status'] === 'online', "PM2 app \"$name\" online" );
    eq( $apps[$name]['interpreter'] ?? null, 'none', 'PM2 app runs without NodeJS interpreter' );
    eq( trim( sh( 'ps -o user= -p ' . (int) ( $apps[$name]['pid'] ?? 0 ) ) ), $user, 'gitea process runs as the site user' );
    eq( trim( sh( 'readlink /proc/' . (int) ( $apps[$name]['pid'] ?? 0 ) . '/exe' ) ), Gitea::BIN, 'process is the shared binary' );
    $listen = sh( "ss -ltn | grep ':$port '" );
    ok( strpos( $listen, "127.0.0.1:$port" ) !== false && strpos( $listen, "0.0.0.0:$port" ) === false, 'gitea listens on 127.0.0.1 only', $listen );

    // ---------------------------------------------------------------- HTTP through nginx
    ok( wait_gitea( $ip, $domain, 1 ), 'Gitea API answers through nginx with the domain Host header' );
    $page = curl( $ip, $domain, escapeshellarg( url( $domain, '/' ) ) );
    eq( http_code( $ip, $domain ), '200', 'home page HTTP 200' );
    ok( strpos( $page, "Gitea: $domain" ) !== false, 'home page is this instance (APP_NAME)' );
    if ( scheme( $domain ) === 'https' ) {
        $GLOBALS['scheme'][$domain] = 'http';
        $redir = trim( curl( $ip, $domain, '-o /dev/null -w "%{http_code} %{redirect_url}" ' . escapeshellarg( url( $domain, '/' ) ) ) );
        $GLOBALS['scheme'][$domain] = 'https';
        echo "#   http:// -> $redir\n";
    }
    $ver = json_decode( curl( $ip, $domain, escapeshellarg( url( $domain, '/api/v1/version' ) ) ), true );
    eq( $ver['version'] ?? null, $version, 'API /api/v1/version' );
    ok( strpos( curl( $ip, $domain, escapeshellarg( url( $domain, '/user/sign_up' ) ) ), 'Registration is disabled' ) !== false, 'public registration disabled (sign_up page)' );

    // ---------------------------------------------------------------- repo + git over HTTP
    $auth = escapeshellarg( "$admin:$admin_pass" );
    $code = trim( curl( $ip, $domain, "-o $tmp/create.json -w %{http_code} -u $auth -H 'Content-Type: application/json' -X POST -d "
        . escapeshellarg( json_encode( [ 'name' => 'hello', 'private' => true ] ) ) . ' ' . escapeshellarg( url( $domain, '/api/v1/user/repos' ) ) ) );
    eq( $code, '201', 'create private repo via API (admin basic auth)' );
    $work = "$tmp/work";
    mkdir( $work );
    file_put_contents( "$work/README.md", "hello from hcpp-gitea $suffix\n" );
    file_put_contents( "$work/.gitignore", "*.log\n" );
    sh( 'cd ' . escapeshellarg( $work ) . ' && git init -q -b main && git add -A && git -c user.name=t -c user.email=t@example.com commit -qm init' );
    $remote = url( $domain, "/$admin/hello.git", rawurlencode( $admin ) . ':' . rawurlencode( $admin_pass ) );
    $out = git_cmd( $ip, $domain, '-C ' . escapeshellarg( $work ) . ' push ' . escapeshellarg( $remote ) . ' main' );
    ok( strpos( $out, '[new branch]' ) !== false, 'git push over HTTP(S) with admin credentials', $out );
    echo "#   push: " . oneline( str_replace( $admin_pass, '***', $out ) ) . "\n";
    $branches = curl( $ip, $domain, "-u $auth " . escapeshellarg( url( $domain, "/api/v1/repos/$admin/hello/branches" ) ) );
    ok( strpos( $branches, '"name":"main"' ) !== false, 'pushed branch visible via API (hooks reached the internal API)' );
    eq( http_code( $ip, $domain, "/$admin/hello" ), '404', 'private repo hidden from anonymous visitors' );

    // Read-only scoped token: clone works, push is rejected
    $token = trim( (string) array_slice( explode( "\n", gitea_as_user( $user, $domain,
        'admin user generate-access-token --username ' . escapeshellarg( $admin ) . ' --token-name ro-test --scopes read:repository --raw' ) ), -1 )[0] );
    ok( preg_match( '/^[a-f0-9]{40}$/', $token ) === 1, 'generate read:repository token' );
    $clone = "$tmp/clone";
    $out = git_cmd( $ip, $domain, 'clone -q ' . escapeshellarg( url( $domain, "/$admin/hello.git", "$admin:$token" ) ) . ' ' . escapeshellarg( $clone ) );
    eq( trim( (string) @file_get_contents( "$clone/README.md" ) ), "hello from hcpp-gitea $suffix", 'clone private repo with read-only token', $out );
    $out = git_cmd( $ip, $domain, '-C ' . escapeshellarg( $clone ) . ' pull -q' );
    ok( trim( $out ) === '', 'pull with read-only token', $out );
    if ( is_dir( $clone ) ) {
        file_put_contents( "$clone/second.txt", "nope\n" );
        sh( 'cd ' . escapeshellarg( $clone ) . ' && git add -A && git -c user.name=t -c user.email=t@example.com commit -qm second' );
        $out = git_cmd( $ip, $domain, '-C ' . escapeshellarg( $clone ) . ' push origin main' );
        ok( strpos( $out, '->' ) === false && preg_match( '/403|denied|not allowed|fatal/i', $out ) === 1, 'push with read-only token rejected', $out );
        echo "#   push with read-only token: " . oneline( str_replace( $token, '***', $out ) ) . "\n";
        $branches = curl( $ip, $domain, "-u $auth " . escapeshellarg( url( $domain, "/api/v1/repos/$admin/hello/commits?limit=5" ) ) );
        ok( strpos( $branches, '"message":"second' ) === false, 'rejected commit not in repository' );
    }
    $code = http_code( $ip, $domain, "/api/v1/user/repos", "-H " . escapeshellarg( "Authorization: token $token" ) . " -X POST -H 'Content-Type: application/json' -d '{\"name\":\"nope\"}'" );
    eq( $code, '403', 'read-only token cannot create repos (API 403)' );

    // ---------------------------------------------------------------- nginx dot paths / ACME
    // (Gitea's web UI ignores basic auth, so UI pages are checked on a public repository)
    $code = trim( curl( $ip, $domain, "-o /dev/null -w %{http_code} -u $auth -H 'Content-Type: application/json' -X POST -d "
        . escapeshellarg( json_encode( [ 'name' => 'pub', 'private' => false, 'auto_init' => true, 'gitignores' => 'Go', 'readme' => 'Default' ] ) ) . ' ' . escapeshellarg( url( $domain, '/api/v1/user/repos' ) ) ) );
    eq( $code, '201', 'create public repo with .gitignore' );
    $page = curl( $ip, $domain, '-w ' . escapeshellarg( '\n%{http_code}' ) . ' ' . escapeshellarg( url( $domain, "/$admin/pub/src/branch/main/.gitignore" ) ) );
    ok( substr( $page, -3 ) === '200' && strpos( $page, '.gitignore' ) !== false && strpos( $page, "Gitea: $domain" ) !== false, 'UI page /owner/repo/src/branch/main/.gitignore served by Gitea (NodeApp would 404 dot paths)', substr( $page, -3 ) );
    eq( http_code( $ip, $domain, "/$admin/pub/src/branch/main/.gitignore" ), '200', 'anonymous dotfile UI page 200' );
    eq( http_code( $ip, $domain, "/$admin/hello/raw/branch/main/.gitignore", "-u $auth" ), '200', 'raw dotfile in private repo served (basic auth)' );
    eq( http_code( $ip, $domain, '/.git/config' ), '404', 'unknown dot path still 404 (from Gitea)' );
    eq( http_code( $ip, $domain, '/.well-known/acme-challenge/test' ), '404', 'ACME path without LE conf: 404' );
    $le = "/home/$user/conf/web/$domain/nginx.conf_letsencrypt";
    $le_ssl = "/home/$user/conf/web/$domain/nginx.ssl.conf_letsencrypt";
    $le_existed = file_exists( $le ) || file_exists( $le_ssl );
    if ( ! $le_existed ) {
        file_put_contents( $le, "location ~ \"^/\\.well-known/acme-challenge/(.*)\$\" {\n    default_type text/plain;\n    return 200 \"\$1.THUMB\";\n}\n" );
        symlink( $le, $le_ssl );
        hst( 'v-restart-proxy' );
        sleep( 1 );
        eq( curl( $ip, $domain, escapeshellarg( url( $domain, '/.well-known/acme-challenge/tok123' ) ) ), 'tok123.THUMB', "Hestia's Let's Encrypt regex location still answers ACME challenges" );
        unlink( $le_ssl ); unlink( $le );
        hst( 'v-restart-proxy' );
    }

    // ---------------------------------------------------------------- mail
    $subject = "hcpp-gitea mail test $suffix";
    echo "#   gitea admin sendmail: " . oneline( gitea_as_user( $user, $domain, 'admin sendmail --title ' . escapeshellarg( $subject ) . ' --content "Mail from Gitea" --force' ) ) . "\n";
    if ( is_dir( '/usr/local/hestia/plugins/mailcatcher' ) ) {
        $sock = "/run/hcpp-mailcatcher/$user/http.sock";
        $found = null;
        for ( $i = 0; $i < 45 && $found === null; $i++ ) {
            sleep( 1 );
            if ( ! file_exists( $sock ) ) continue;
            $msgs = json_decode( sh( 'curl -s --max-time 5 --unix-socket ' . escapeshellarg( $sock ) . ' ' . escapeshellarg( "http://localhost/mailcatcher/$user/api/v1/messages" ) ), true );
            foreach ( $msgs['messages'] ?? [] as $m ) {
                if ( ( $m['Subject'] ?? '' ) === $subject ) $found = $m;
            }
        }
        ok( $found !== null, "mail captured in $user's mailcatcher mailbox", oneline( sh( 'grep -ih mail ' . escapeshellarg( "/home/$user/.pm2/logs/" ) . '*.log | tail -n 5' ) ) );
        eq( $found['From']['Address'] ?? null, "gitea@$domain", 'mail From gitea@<domain>' );
        eq( $found['To'][0]['Address'] ?? null, $admin_email, 'mail To admin email' );
        if ( $found ) echo '#   captured: ' . json_encode( [ 'Subject' => $found['Subject'], 'From' => $found['From'], 'To' => $found['To'] ] ) . "\n";
    } else {
        ok( true, 'mailcatcher not installed; mail capture skipped' );
    }

    // ---------------------------------------------------------------- PM2 controls via nodeapp
    // (PM2 stops watching on "pm2 stop"; a later restart of the stopped app does not re-arm it,
    // so this is checked on the instance as started by setup)
    $before = pm2_apps( $user )[$name];
    touch( "{$p['work']}/.restart/restart" );
    for ( $i = 0; $i < 20; $i++ ) { // nodeapp.js watch_delay is 5000 ms
        sleep( 1 );
        $after = pm2_apps( $user )[$name] ?? null;
        if ( $after && $after['pid'] != $before['pid'] ) break;
    }
    ok( $after && $after['pid'] != $before['pid'], 'touching nodeapp/.restart/restart restarts gitea (PM2 watch)' );
    ok( wait_gitea( $ip, $domain ), 'Gitea answers after watch restart' );
    $before = pm2_apps( $user )[$name];
    $hcpp->nodeapp->restart_pm2_ids( [ $before['id'] ], $user );
    sleep( 3 );
    $after = pm2_apps( $user )[$name] ?? null;
    ok( $after && $after['status'] === 'online' && $after['pid'] != $before['pid'], 'nodeapp restart_pm2_ids restarts gitea (new pid)' );
    ok( wait_gitea( $ip, $domain ), 'Gitea answers after nodeapp restart' );
    $hcpp->nodeapp->stop_pm2_ids( [ $after['id'] ], $user );
    sleep( 2 );
    eq( pm2_apps( $user )[$name]['status'] ?? null, 'stopped', 'nodeapp stop_pm2_ids stops gitea' );
    eq( http_code( $ip, $domain, '/api/v1/version' ), '502', 'site down (502) while stopped' );
    $hcpp->nodeapp->restart_pm2_configs( [ $p['config_js'] ], $user );
    sleep( 2 );
    eq( pm2_apps( $user )[$name]['status'] ?? null, 'online', 'nodeapp restart_pm2_configs starts gitea again' );
    ok( wait_gitea( $ip, $domain ), 'Gitea answers after start' );

    // ---------------------------------------------------------------- binary updates
    $before = pm2_apps( $user )[$name];
    $hcpp->gitea->nodeapp_autoupdate(); // what nodeapp fires daily when Hestia autoupdate is on
    sleep( 1 );
    eq( pm2_apps( $user )[$name]['pid'] ?? null, $before['pid'], 'daily nodeapp_autoupdate hook: no restart without a new release' );
    eq( trim( (string) file_get_contents( Gitea::VERSION_FILE ) ), $version, 'daily hook leaves the binary version unchanged' );
    $r = hst( 'v-invoke-plugin gitea_update' );
    ok( strpos( $r, "OK: Gitea $version is up to date" ) !== false, 'gitea_update with no new release', $r );
    eq( pm2_apps( $user )[$name]['pid'] ?? null, $before['pid'], 'no restart when no new version' );
    file_put_contents( Gitea::VERSION_FILE, "28.0.0\n" ); // pretend an older binary is installed
    $r = hst( 'v-invoke-plugin gitea_update' );
    echo "#   " . trim( $r ) . "\n";
    ok( preg_match( '/^OK: Gitea updated from 28\.0\.0 to \d+\.\d+\.\d+; restarted ([1-9]\d*) instance/', $r ) === 1, 'gitea_update downloads, verifies, swaps binary and restarts instances', $r );
    sleep( 2 );
    $after = pm2_apps( $user )[$name] ?? null;
    ok( $after && $after['status'] === 'online' && $after['pid'] != $before['pid'], 'instance restarted after binary swap' );
    ok( wait_gitea( $ip, $domain ), 'Gitea answers after update' );
    $version = trim( (string) @file_get_contents( Gitea::VERSION_FILE ) );

    // ---------------------------------------------------------------- SSL changes rewrite ROOT_URL
    // Make ROOT_URL stale, change SSL, and expect the _output hook to restart Gitea through
    // its config file so ROOT_URL matches the domain's SSL state again. (hcpp-webscale
    // re-adds its wildcard certificate on delete, so the final state is read, not assumed.)
    $ssl_step = function( $label, $cmd ) use ( $ip, $user, $domain, $p, $name ) {
        $stale = has_ssl( $user, $domain ) ? 'http' : 'https';
        file_put_contents( $p['app_ini'], Gitea::set_ini_value( file_get_contents( $p['app_ini'] ), 'server', 'ROOT_URL', "$stale://$domain/" ) );
        $before = pm2_apps( $user )[$name] ?? [ 'pid' => 0 ];
        $out = hst( $cmd, $rc );
        ok( $rc === 0, $label, $out );
        sleep( 3 );
        $GLOBALS['scheme'][$domain] = has_ssl( $user, $domain ) ? 'https' : 'http';
        $after = pm2_apps( $user )[$name] ?? [ 'pid' => 0 ];
        ok( $after['pid'] != $before['pid'], "$label: gitea restarted by the SSL hook" );
        eq( ini_value( $p['app_ini'], 'server', 'ROOT_URL' ), scheme( $domain ) . "://$domain/", "$label: ROOT_URL matches SSL state (" . scheme( $domain ) . ')' );
        ok( wait_gitea( $ip, $domain ), "$label: Gitea answers over " . scheme( $domain ) );
    };
    $ssl = "$tmp/ssl";
    mkdir( $ssl );
    sh( "openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=$domain' -keyout $ssl/$domain.key -out $ssl/$domain.crt" );
    $add = 'v-add-web-domain-ssl ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' ' . escapeshellarg( $ssl );
    $del = 'v-delete-web-domain-ssl ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain );
    if ( has_ssl( $user, $domain ) ) {
        $ssl_step( 'v-delete-web-domain-ssl', $del );
        if ( ! has_ssl( $user, $domain ) ) $ssl_step( 'v-add-web-domain-ssl', $add );
    } else {
        $ssl_step( 'v-add-web-domain-ssl', $add );
        $ssl_step( 'v-delete-web-domain-ssl', $del );
    }

    // ---------------------------------------------------------------- suspend / unsuspend
    hst( 'v-suspend-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) );
    sleep( 2 );
    ok( ! isset( pm2_apps( $user )[$name] ), 'suspend removes the gitea PM2 app' );
    hst( 'v-unsuspend-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) );
    sleep( 2 );
    eq( pm2_apps( $user )[$name]['status'] ?? null, 'online', 'unsuspend starts gitea again (nodeapp)' );
    ok( wait_gitea( $ip, $domain ), 'Gitea answers after unsuspend' );

    $r = hst( 'v-invoke-plugin gitea_setup ' . escapeshellarg( json_encode( $opts ) ) );
    ok( strpos( $r, 'ERROR: A Gitea database already exists' ) !== false, 'setup refuses to overwrite existing data', $r );

    // ---------------------------------------------------------------- real Quick Install via the panel
    $out = hst( 'v-add-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain2 ) . ' ' . escapeshellarg( $ip ), $rc );
    must( $rc === 0, 'create second domain for the panel Quick Install', $out );
    $GLOBALS['scheme'][$domain2] = has_ssl( $user, $domain2 ) ? 'https' : 'http';
    $port_conf = trim( sh( "grep -oP \"^BACKEND_PORT='\\K[0-9]+\" /usr/local/hestia/conf/hestia.conf" ) );
    $panel = 'https://127.0.0.1:' . ( $port_conf !== '' ? $port_conf : '8083' );
    $jar = "$tmp/cookies";
    // Hestia's CSRF policy wants a same-host Referer on panel requests
    $c = 'curl -sk --max-time 120 -b ' . escapeshellarg( $jar ) . ' -c ' . escapeshellarg( $jar ) . ' -H ' . escapeshellarg( "Referer: $panel/list/web/" ) . ' ';
    $tok = function( $html ) { return preg_match( '/name="token" value="([a-f0-9]+)"/', $html, $m ) ? $m[1] : ''; };
    $h = sh( $c . escapeshellarg( "$panel/login/" ) );
    $h = sh( $c . '--data-urlencode ' . escapeshellarg( "user=$user" ) . ' --data-urlencode ' . escapeshellarg( 'token=' . $tok( $h ) ) . ' ' . escapeshellarg( "$panel/login/" ) );
    $login = sh( $c . '-o /dev/null -w "%{http_code} %{redirect_url}" --data-urlencode ' . escapeshellarg( "password=$user_pass" ) . ' --data-urlencode ' . escapeshellarg( 'token=' . $tok( $h ) ) . ' ' . escapeshellarg( "$panel/login/" ) );
    must( strpos( $login, '302' ) === 0 && strpos( $login, '/login/' ) === false, 'panel login as the throwaway user', $login );
    $list = dec( sh( $c . escapeshellarg( "$panel/add/webapp/?domain=$domain2" ) ) );
    ok( strpos( $list, "app=Gitea&domain=$domain2" ) !== false && strpos( $list, 'gitea-thumb.png' ) !== false, 'Gitea tile listed in Quick Install apps' );
    $raw_form = sh( $c . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) );
    $form = dec( $raw_form );
    ok( strpos( $form, 'name="webapp_gitea_username"' ) !== false && preg_match( '/name="webapp_gitea_username"[^>]*value="giteaadmin"|value="giteaadmin"[^>]*name="webapp_gitea_username"/s', $form ) === 1, 'form: admin username field, default giteaadmin' );
    ok( strpos( $form, 'name="webapp_gitea_email"' ) !== false, 'form: admin email field' );
    ok( preg_match( '/js-password-input"\s+name="webapp_gitea_password"/s', $form ) === 1, 'form: admin password field (Hestia password input with strength meter)' );
    ok( strpos( $form, '#webapp_php_version, label[for="webapp_php_version"]{display:none;}' ) !== false, 'form: PHP version selector hidden' );
    ok( strpos( $form, 'Gitea is installed in the "nodeapp" folder' ) !== false, 'form: Gitea notice shown for bash user' );
    ok( strpos( $form, 'Data Loss Warning' ) === false, 'form: no data-loss warning for an empty nodeapp folder' );
    $t0 = microtime( true );
    $post = sh( $c . '-o /dev/null -w "%{http_code} %{redirect_url}" '
        . '--data-urlencode ' . escapeshellarg( 'token=' . $tok( $raw_form ) ) . ' --data-urlencode ok=true '
        . '--data-urlencode webapp_gitea_username=qiadmin --data-urlencode ' . escapeshellarg( "webapp_gitea_email=qi@$domain2" )
        . ' --data-urlencode ' . escapeshellarg( "webapp_gitea_password=$admin_pass" ) . ' --data-urlencode webapp_php_version=8.3 '
        . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) );
    echo "#   Quick Install POST -> $post" . sprintf( " (%.1fs)\n", microtime( true ) - $t0 );
    $after_post = dec( sh( $c . escapeshellarg( "$panel/add/webapp/?domain=$domain2" ) ) );
    ok( strpos( $after_post, 'Gitea installed successfully' ) !== false, 'panel reports "Gitea installed successfully."' );
    $name2 = Gitea::app_name( $domain2 );
    eq( pm2_apps( $user )[$name2]['status'] ?? null, 'online', "PM2 app \"$name2\" online" );
    ok( wait_gitea( $ip, $domain2 ), 'Quick Install domain serves Gitea' );
    eq( http_code( $ip, $domain2, '/api/v1/user', '-u ' . escapeshellarg( "qiadmin:$admin_pass" ) ), '200', 'Quick Install admin can authenticate' );
    $form = dec( sh( $c . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) ) );
    ok( strpos( $form, 'Data Loss Warning' ) !== false, 'form warns about a non-empty nodeapp folder' );
    $post = sh( $c . '-o /dev/null -w "%{http_code}" '
        . '--data-urlencode ' . escapeshellarg( 'token=' . $tok( $form ) ) . ' --data-urlencode ok=true '
        . '--data-urlencode webapp_gitea_username=qiadmin --data-urlencode webapp_gitea_email=bad-email'
        . ' --data-urlencode ' . escapeshellarg( "webapp_gitea_password=$admin_pass" ) . ' '
        . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) );
    $err = dec( sh( $c . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) ) );
    ok( strpos( $err, 'A valid Gitea administrator email is required.' ) !== false, 'panel shows validation error for a bad email' );
    hst( 'v-change-user-shell ' . escapeshellarg( $user ) . ' nologin' );
    $form = dec( sh( $c . escapeshellarg( "$panel/add/webapp/?app=Gitea&domain=$domain2" ) ) );
    ok( strpos( $form, 'must have bash login ability' ) !== false, 'form blocks users without bash' );
    hst( 'v-change-user-shell ' . escapeshellarg( $user ) . ' bash' );

    // ---------------------------------------------------------------- domain delete cleanup
    hst( 'v-delete-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ), $rc );
    ok( $rc === 0, 'delete domain' );
    $apps = pm2_apps( $user );
    ok( ! isset( $apps[$name] ), "PM2 app \"$name\" removed on domain delete", json_encode( array_keys( $apps ) ) );
    ok( isset( $apps[$name2] ) && $apps[$name2]['status'] === 'online', 'other domain\'s Gitea untouched' );
    ok( ! file_exists( "/usr/local/hestia/data/hcpp/ports/$user/$domain.ports" ), 'ports file removed' );
    ok( strpos( (string) @file_get_contents( "/home/$user/.pm2/dump.pm2" ), "\"gitea | $domain\"" ) === false, 'deleted app not in saved PM2 dump (not resurrected on reboot)' );
    ok( trim( sh( "ss -ltn | grep ':$port ' || true" ) ) === '', "port $port no longer listening" );
    hst( 'v-delete-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain2 ) );
    ok( ! isset( pm2_apps( $user )[$name2] ), 'second domain cleaned up' );
} catch ( \Throwable $e ) {
    ok( false, 'integration aborted: ' . $e->getMessage() );
} finally {
    if ( getenv( 'GITEA_TEST_KEEP' ) !== '1' ) {
        // Delete domains first so per-domain hooks run (v-delete-user alone skips them)
        foreach ( [ $domain, $domain2 ] as $d ) {
            if ( is_dir( "/home/$user/web/$d" ) ) hst( 'v-delete-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $d ) );
        }
        hst( 'v-delete-user ' . escapeshellarg( $user ) . ' yes', $rc );
        ok( $rc === 0 && ! is_dir( "/home/$user" ), 'throwaway user deleted' );
        ok( count( glob( "/usr/local/hestia/data/hcpp/ports/$user/*" ) ?: [] ) === 0, 'no ports left for throwaway user' );
        @rmdir( "/usr/local/hestia/data/hcpp/ports/$user" ); // nodeapp leaves the empty per-user dir
        // hcpp-mailcatcher keeps restarting a deleted user's mailbox unit; stop it
        sh( 'systemctl stop ' . escapeshellarg( "hcpp-mailcatcher@$user.service" ) . '; systemctl reset-failed ' . escapeshellarg( "hcpp-mailcatcher@$user.service" ) );
        ok( strpos( sh( 'ps -eo user:32,args' ), Gitea::BIN . ' web --config /home/' . $user . '/' ) === false, 'no gitea process left for throwaway user' );
    } else {
        echo "# kept user $user\n";
    }
    sh( 'rm -rf ' . escapeshellarg( $tmp ) );
}

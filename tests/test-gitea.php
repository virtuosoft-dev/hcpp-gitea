<?php
/**
 * Tests for hcpp-gitea.
 *
 *   php tests/test-gitea.php                  Unit tests (no root, no network)
 *   sudo php tests/test-gitea.php --integration
 *        Also runs a real end-to-end on a Hestia server with the plugin installed at
 *        /usr/local/hestia/plugins/gitea: creates a throwaway user + domain, runs
 *        gitea_setup, checks HTTP through nginx, git push (admin) and clone/pull with a
 *        read-only scoped token, push rejection with that token, mail capture
 *        (hcpp-mailcatcher), PM2 restart through nodeapp, domain delete cleanup, and
 *        finally deletes the user. Set GITEA_TEST_KEEP=1 to keep the user and domain.
 */

$integration = in_array( '--integration', $argv, true );

$pass = 0; $fail = 0;
function ok( $cond, $name, $detail = '' ) {
    global $pass, $fail;
    if ( $cond ) { $pass++; echo "ok   $name\n"; }
    else { $fail++; echo "FAIL $name" . ( $detail !== '' ? " -- $detail" : '' ) . "\n"; }
    return $cond;
}
function eq( $got, $want, $name ) {
    return ok( $got === $want, $name, $got === $want ? '' : 'got ' . var_export( $got, true ) . ', want ' . var_export( $want, true ) );
}

if ( $integration ) {
    if ( posix_getuid() !== 0 ) { echo "--integration must run as root\n"; exit( 2 ); }
    if ( ! is_file( '/usr/local/hestia/plugins/gitea/plugin.php' ) ) { echo "Plugin not installed at /usr/local/hestia/plugins/gitea\n"; exit( 2 ); }
    require_once '/etc/hestiacp/hooks/pluginable.php'; // loads every plugin, including gitea
} else {
    // Minimal stand-ins so gitea.php loads without HestiaCP
    if ( ! class_exists( 'HCPP_Hooks' ) ) { class HCPP_Hooks {} }
    $GLOBALS['hcpp'] = new class { public function register_plugin( $c ) {} };
    require_once __DIR__ . '/../gitea.php';
}

// *************************************************************************
// * Unit tests
// *************************************************************************

// validators
ok( Gitea::valid_user( 'testuser' ), 'valid_user testuser' );
ok( Gitea::valid_user( 'test.user-1' ), 'valid_user with dot and dash' );
ok( ! Gitea::valid_user( '../x' ), 'valid_user rejects traversal' );
ok( ! Gitea::valid_user( '' ), 'valid_user rejects empty' );
ok( ! Gitea::valid_user( "a b" ), 'valid_user rejects space' );
ok( Gitea::valid_domain( 'git.example.com' ), 'valid_domain' );
ok( ! Gitea::valid_domain( 'localhost' ), 'valid_domain requires a dot' );
ok( ! Gitea::valid_domain( 'a/../b.com' ), 'valid_domain rejects path' );
ok( ! Gitea::valid_domain( "x.com'; rm -rf /" ), 'valid_domain rejects shell' );
ok( ! Gitea::valid_domain( '-bad.com' ), 'valid_domain rejects leading dash' );
ok( Gitea::valid_admin_username( 'giteaadmin' ), 'admin username default' );
ok( Gitea::valid_admin_username( 'john.doe-2' ), 'admin username with separators' );
ok( ! Gitea::valid_admin_username( 'john..doe' ), 'admin username rejects consecutive specials' );
ok( ! Gitea::valid_admin_username( '-john' ), 'admin username rejects leading special' );
ok( ! Gitea::valid_admin_username( 'john doe' ), 'admin username rejects space' );
ok( ! Gitea::valid_admin_username( str_repeat( 'a', 41 ) ), 'admin username max 40' );
ok( Gitea::valid_version( '28.4.0' ), 'valid_version' );
ok( ! Gitea::valid_version( '28.4.0-rc1' ), 'valid_version rejects prerelease' );
ok( ! Gitea::valid_version( 'v28.4.0' ), 'valid_version rejects v prefix' );
ok( Gitea::valid_version( Gitea::PINNED_VERSION ), 'pinned version is well formed' );

// release urls / feeds
eq( Gitea::release_arch( "x86_64\n" ), 'amd64', 'release_arch x86_64' );
eq( Gitea::release_arch( 'aarch64' ), 'arm64', 'release_arch aarch64' );
eq( Gitea::release_arch( 'mips' ), '', 'release_arch unsupported' );
eq( Gitea::release_url( '28.4.0' ), 'https://dl.gitea.com/gitea/28.4.0/gitea-28.4.0-linux-amd64', 'release_url' );
eq( Gitea::parse_version_json( '{"latest":{"version":"28.4.0"}}' ), '28.4.0', 'parse_version_json' );
eq( Gitea::parse_version_json( '{"latest":{"version":"v28.5.1"}}' ), '28.5.1', 'parse_version_json strips v' );
eq( Gitea::parse_version_json( '{"latest":{"version":"28.5.0-rc1"}}' ), '', 'parse_version_json rejects prerelease' );
eq( Gitea::parse_version_json( 'Not found' ), '', 'parse_version_json garbage' );
$ls = "abc\trefs/tags/v1.22.0\nabd\trefs/tags/v28.3.0\nabe\trefs/tags/v28.10.0-rc1\nabf\trefs/tags/v28.4.0\nabf\trefs/tags/v28.4.0^{}\n";
eq( Gitea::pick_latest_tag( $ls ), '28.4.0', 'pick_latest_tag ignores prereleases and peeled refs' );
eq( Gitea::pick_latest_tag( "x\trefs/tags/v9.0.0\ny\trefs/tags/v10.0.0\n" ), '10.0.0', 'pick_latest_tag compares numerically' );
eq( Gitea::parse_sha256( "154E775BD6BB589FC14CD93A689D8FBC64090AAA3EC537F0E3AF298B13C6D386  gitea-28.4.0-linux-amd64\n" ),
    '154e775bd6bb589fc14cd93a689d8fbc64090aaa3ec537f0e3af298b13c6d386', 'parse_sha256' );
eq( Gitea::parse_sha256( '<html>404</html>' ), '', 'parse_sha256 rejects non checksum' );
eq( Gitea::parse_binary_version( 'gitea version 28.4.0 built with go1.27.4' ), '28.4.0', 'parse_binary_version' );

// naming / ports / paths
eq( Gitea::app_name( 'git.example.com' ), 'gitea | git.example.com', 'app_name matches nodeapp.js naming' );
eq( Gitea::domain_from_app_name( 'gitea | git.example.com' ), 'git.example.com', 'domain_from_app_name' );
eq( Gitea::domain_from_app_name( 'nodebb | git.example.com' ), '', 'domain_from_app_name ignores other apps' );
eq( Gitea::domain_from_app_name( "gitea | x.com; rm -rf ~" ), '', 'domain_from_app_name rejects unsafe names' );
eq( Gitea::parse_port( "set \$app_port 50000;\nset \$gitea_port 50001;\n" ), 50001, 'parse_port' );
eq( Gitea::parse_port( "set \$xgitea_port 50001;\n" ), 0, 'parse_port exact name' );
eq( Gitea::parse_port( '' ), 0, 'parse_port empty' );
$p = Gitea::paths( 'bob', 'git.example.com' );
eq( $p['work'], '/home/bob/web/git.example.com/nodeapp', 'paths work' );
eq( $p['config_js'], '/home/bob/web/git.example.com/nodeapp/gitea.config.js', 'paths config_js' );
eq( $p['app_ini'], '/home/bob/web/git.example.com/nodeapp/custom/conf/app.ini', 'paths app_ini' );
eq( $p['db'], '/home/bob/web/git.example.com/nodeapp/data/gitea.db', 'paths db' );

// app.ini
$ini = Gitea::app_ini( [ 'user' => 'bob', 'domain' => 'git.example.com', 'port' => 50001,
    'root_url' => 'https://git.example.com/', 'secret_key' => 'SK', 'internal_token' => 'IT',
    'lfs_jwt_secret' => 'LJ', 'jwt_secret' => 'JW' ] );
$parsed = parse_ini_string( preg_replace( '/^;.*$/m', '', $ini ), true, INI_SCANNER_RAW );
ok( is_array( $parsed ), 'app_ini parses as ini' );
eq( $parsed['RUN_USER'] ?? null, 'bob', 'app_ini RUN_USER' );
eq( $parsed['WORK_PATH'] ?? null, '/home/bob/web/git.example.com/nodeapp', 'app_ini WORK_PATH' );
eq( $parsed['server']['HTTP_ADDR'] ?? null, '127.0.0.1', 'app_ini listens on loopback only' );
eq( $parsed['server']['HTTP_PORT'] ?? null, '50001', 'app_ini HTTP_PORT' );
eq( $parsed['server']['ROOT_URL'] ?? null, 'https://git.example.com/', 'app_ini ROOT_URL' );
eq( $parsed['server']['DISABLE_SSH'] ?? null, 'true', 'app_ini DISABLE_SSH' );
eq( $parsed['server']['START_SSH_SERVER'] ?? null, 'false', 'app_ini START_SSH_SERVER' );
eq( $parsed['server']['SSH_CREATE_AUTHORIZED_KEYS_FILE'] ?? null, 'false', 'app_ini never writes ~/.ssh/authorized_keys' );
eq( $parsed['server']['SSH_CREATE_AUTHORIZED_PRINCIPALS_FILE'] ?? null, 'false', 'app_ini never writes ~/.ssh/authorized_principals' );
eq( $parsed['server']['LFS_JWT_SECRET'] ?? null, 'LJ', 'app_ini LFS_JWT_SECRET' );
eq( $parsed['database']['DB_TYPE'] ?? null, 'sqlite3', 'app_ini sqlite' );
eq( $parsed['database']['PATH'] ?? null, '/home/bob/web/git.example.com/nodeapp/data/gitea.db', 'app_ini db path' );
eq( $parsed['repository']['ROOT'] ?? null, '/home/bob/web/git.example.com/nodeapp/data/repositories', 'app_ini repo root' );
eq( $parsed['lfs']['PATH'] ?? null, '/home/bob/web/git.example.com/nodeapp/data/lfs', 'app_ini lfs path' );
eq( $parsed['security']['INSTALL_LOCK'] ?? null, 'true', 'app_ini INSTALL_LOCK' );
eq( $parsed['security']['SECRET_KEY'] ?? null, 'SK', 'app_ini SECRET_KEY' );
eq( $parsed['security']['INTERNAL_TOKEN'] ?? null, 'IT', 'app_ini INTERNAL_TOKEN' );
eq( $parsed['oauth2']['JWT_SECRET'] ?? null, 'JW', 'app_ini oauth2 JWT_SECRET' );
eq( $parsed['service']['DISABLE_REGISTRATION'] ?? null, 'true', 'app_ini registration disabled' );
eq( $parsed['mailer']['ENABLED'] ?? null, 'true', 'app_ini mailer enabled' );
eq( $parsed['mailer']['PROTOCOL'] ?? null, 'sendmail', 'app_ini mailer sendmail' );
eq( $parsed['mailer']['SENDMAIL_PATH'] ?? null, '/usr/sbin/sendmail', 'app_ini sendmail path' );
eq( $parsed['mailer']['FROM'] ?? null, 'Gitea <gitea@git.example.com>', 'app_ini mail FROM' );
eq( $parsed['session']['PROVIDER_CONFIG'] ?? null, '/home/bob/web/git.example.com/nodeapp/data/sessions', 'app_ini sessions' );
eq( $parsed['log']['ROOT_PATH'] ?? null, '/home/bob/web/git.example.com/nodeapp/log', 'app_ini log path' );
eq( $parsed['cron.update_checker']['ENABLED'] ?? null, 'false', 'app_ini disables Gitea update checker' );

// set_ini_value
$t = "A = 1\n\n[server]\nROOT_URL = http://x/\nHTTP_PORT = 1\n\n[db]\nPATH = y\n";
eq( Gitea::set_ini_value( $t, 'server', 'ROOT_URL', 'https://x/' ),
    "A = 1\n\n[server]\nROOT_URL = https://x/\nHTTP_PORT = 1\n\n[db]\nPATH = y\n", 'set_ini_value replaces in section' );
eq( Gitea::set_ini_value( $t, 'server', 'LOCAL_ROOT_URL', 'http://127.0.0.1:2/' ),
    "A = 1\n\n[server]\nROOT_URL = http://x/\nHTTP_PORT = 1\nLOCAL_ROOT_URL = http://127.0.0.1:2/\n\n[db]\nPATH = y\n", 'set_ini_value appends to section end' );
eq( Gitea::set_ini_value( $t, 'db', 'ROOT_URL', 'z' ),
    "A = 1\n\n[server]\nROOT_URL = http://x/\nHTTP_PORT = 1\n\n[db]\nPATH = y\nROOT_URL = z\n", 'set_ini_value does not touch other sections' );
eq( Gitea::set_ini_value( "A = 1\n", 'server', 'HTTP_PORT', '5' ), "A = 1\n\n[server]\nHTTP_PORT = 5\n", 'set_ini_value adds missing section' );
eq( Gitea::set_ini_value( "[server]\nROOT_URL_X = a\n", 'server', 'ROOT_URL', 'b' ), "[server]\nROOT_URL_X = a\nROOT_URL = b\n", 'set_ini_value matches whole key' );
eq( Gitea::set_ini_value( $ini, 'server', 'ROOT_URL', 'https://git.example.com/' ), $ini, 'set_ini_value is idempotent on generated ini' );

// PHP set_ini_value and gitea.config.js setIni() must agree
$node = trim( (string) shell_exec( 'bash -c "source /opt/nvm/nvm.sh >/dev/null 2>&1; command -v node" 2>/dev/null' ) );
if ( $node === '' ) $node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
$js = file_get_contents( __DIR__ . '/../nodeapp/gitea.config.js' );
ok( strpos( $js, '/usr/local/hestia' ) !== false, 'gitea.config.js contains /usr/local/hestia (nodeapp get_config_files check)' );
ok( strpos( $js, "interpreter = 'none'" ) !== false, 'gitea.config.js runs the binary without NodeJS' );
ok( strpos( $js, "'/opt/hcpp-gitea/gitea'" ) !== false, 'gitea.config.js uses the shared binary' );
if ( $node !== '' && preg_match( '/(function setIni\(.*?\n        \})\n/s', $js, $m ) ) {
    $cases = [
        [ $t, 'server', 'ROOT_URL', 'https://x/' ],
        [ $t, 'server', 'LOCAL_ROOT_URL', 'http://127.0.0.1:2/' ],
        [ $t, 'db', 'ROOT_URL', 'z' ],
        [ "A = 1\n", 'server', 'HTTP_PORT', '5' ],
        [ "[server]\nROOT_URL_X = a\n", 'server', 'ROOT_URL', 'b' ],
        [ $ini, 'server', 'HTTP_PORT', '50009' ],
    ];
    $script = tempnam( sys_get_temp_dir(), 'gitea-test-' );
    file_put_contents( $script, $m[1] . "\nconst c = JSON.parse(require('fs').readFileSync(0, 'utf8'));\n"
        . "process.stdout.write(JSON.stringify(c.map(a => setIni(a[0], a[1], a[2], a[3]))));\n" );
    $proc = proc_open( [ $node, $script ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ] ], $pipes );
    fwrite( $pipes[0], json_encode( $cases ) ); fclose( $pipes[0] );
    $res = json_decode( stream_get_contents( $pipes[1] ), true ); fclose( $pipes[1] ); proc_close( $proc );
    unlink( $script );
    foreach ( $cases as $i => $c ) {
        eq( $res[$i] ?? null, Gitea::set_ini_value( $c[0], $c[1], $c[2], $c[3] ), "setIni parity case $i" );
    }
} else {
    ok( false, 'setIni parity (node or setIni() not found)' );
}

// setup verification probe (nginx's default vhost also answers 200)
ok( Gitea::probe_ok( "{\"version\":\"28.4.0\"}\n200" ), 'probe_ok accepts Gitea version JSON' );
ok( ! Gitea::probe_ok( "<html>default vhost</html>\n200" ), 'probe_ok rejects a 200 from another vhost' );
ok( ! Gitea::probe_ok( "{\"version\":\"28.4.0\"}\n502" ), 'probe_ok rejects non-200' );
ok( ! Gitea::probe_ok( '' ), 'probe_ok rejects empty' );

// nginx rewrite
$conf = "location / {\n                    proxy_pass http://127.0.0.1:\$gitea_port;\n                }\n"
      . "location /sub/ {\n                    proxy_pass http://127.0.0.1:\$app_port;\n                }\n";
$r = Gitea::rewrite_root_location( $conf );
ok( strpos( $r, "location ^~ / {\n" ) === 0, 'rewrite_root_location: root prefix wins over dotfile regex' );
ok( strpos( $r, "location /sub/ {" ) !== false, 'rewrite_root_location: subfolder apps untouched' );
ok( strpos( $r, "location /.well-known/acme-challenge/ {" ) !== false, 'rewrite_root_location: ACME prefix keeps LE regex reachable' );
eq( Gitea::rewrite_root_location( $r ), $r, 'rewrite_root_location is idempotent' );
eq( Gitea::rewrite_root_location( "location /sub/ {\n}\n" ), "location /sub/ {\n}\n", 'rewrite_root_location: no root, no change' );

// Quick Install definition
$setup = file_get_contents( __DIR__ . '/../Installers/Gitea/GiteaSetup.php' );
ok( strpos( $setup, 'namespace Hestia\\WebApp\\Installers\\Gitea;' ) !== false, 'GiteaSetup namespace' );
ok( strpos( $setup, '"value" => "giteaadmin"' ) !== false, 'GiteaSetup default admin username' );
ok( strpos( $setup, "v-invoke-plugin gitea_setup" ) !== false, 'GiteaSetup invokes gitea_setup' );
ok( is_file( __DIR__ . '/../Installers/Gitea/gitea-thumb.png' ), 'GiteaSetup thumbnail present' );

// *************************************************************************
// * Integration (root, real HestiaCP)
// *************************************************************************
if ( $integration ) {
    require __DIR__ . '/integration.php';
}

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );

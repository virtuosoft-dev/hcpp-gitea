<?php
/**
 * Extend the HestiaCP Pluginable object with our Gitea object for hosting
 * Gitea instances (shared Go binary, SQLite) per web domain via NodeApp/PM2.
 *
 * @author Virtuosoft/Stephen J. Carnam
 * @license AGPL-3.0, for other licensing options contact support@virtuosoft.com
 * @link https://github.com/virtuosoft-dev/hcpp-gitea
 *
 */

if ( ! class_exists( 'Gitea' ) ) {
    class Gitea extends HCPP_Hooks {

        // Shared binary location; every instance runs this same file
        const BIN_DIR = '/opt/hcpp-gitea';
        const BIN = '/opt/hcpp-gitea/gitea';
        const VERSION_FILE = '/opt/hcpp-gitea/version';

        // Tested release installed by the install/update scripts; the daily
        // autoupdate (when Hestia autoupdate is enabled) moves to the latest stable
        const PINNED_VERSION = '28.4.0';

        const DL_BASE = 'https://dl.gitea.com/gitea';
        const VERSION_URL = 'https://dl.gitea.com/gitea/version.json';
        const GIT_URL = 'https://github.com/go-gitea/gitea.git';
        const PORTS_DIR = '/usr/local/hestia/data/hcpp/ports';

        // Pending SSL changes recorded by the pre-hooks, acted on by the _output hooks
        private $ssl_changed = [];

        // *********************************************************************
        // * Pure helpers (no side effects; covered by tests/test-gitea.php)
        // *********************************************************************

        /**
         * Hestia user names: letters, digits, dot, dash, underscore.
         */
        public static function valid_user( $user ) {
            return is_string( $user ) && preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,31}$/', $user ) === 1;
        }

        /**
         * Domain names (no path separators or traversal).
         */
        public static function valid_domain( $domain ) {
            return is_string( $domain ) && strlen( $domain ) <= 253
                && preg_match( '/^[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?)+$/', $domain ) === 1;
        }

        /**
         * Gitea user names: alphanumeric start/end, '-', '_' and '.' inside, no
         * consecutive specials (Gitea enforces the same; reserved names are left to Gitea).
         */
        public static function valid_admin_username( $name ) {
            return is_string( $name ) && strlen( $name ) <= 40
                && preg_match( '/^[a-zA-Z0-9]+([._-][a-zA-Z0-9]+)*$/', $name ) === 1;
        }

        /**
         * Gitea release versions we accept (stable only, e.g. 28.4.0).
         */
        public static function valid_version( $version ) {
            return is_string( $version ) && preg_match( '/^\d+\.\d+\.\d+$/', $version ) === 1;
        }

        /**
         * Map uname -m output to Gitea's release architecture name.
         */
        public static function release_arch( $machine ) {
            $map = [ 'x86_64' => 'amd64', 'amd64' => 'amd64', 'aarch64' => 'arm64', 'arm64' => 'arm64' ];
            return $map[ trim( (string) $machine ) ] ?? '';
        }

        /**
         * Download URL of a Gitea release binary.
         */
        public static function release_url( $version, $arch = 'amd64' ) {
            return self::DL_BASE . "/$version/gitea-$version-linux-$arch";
        }

        /**
         * Parse https://dl.gitea.com/gitea/version.json, e.g. {"latest":{"version":"28.4.0"}}.
         */
        public static function parse_version_json( $json ) {
            $data = json_decode( (string) $json, true );
            $version = is_array( $data ) && isset( $data['latest']['version'] ) ? trim( (string) $data['latest']['version'] ) : '';
            $version = ltrim( $version, 'v' );
            return self::valid_version( $version ) ? $version : '';
        }

        /**
         * Pick the highest stable vX.Y.Z tag from `git ls-remote --tags` output.
         */
        public static function pick_latest_tag( $ls_remote ) {
            $best = '';
            foreach ( preg_split( '/\r?\n/', (string) $ls_remote ) as $line ) {
                if ( preg_match( '#refs/tags/v(\d+\.\d+\.\d+)$#', trim( $line ), $m ) ) {
                    if ( $best === '' || version_compare( $m[1], $best, '>' ) ) $best = $m[1];
                }
            }
            return $best;
        }

        /**
         * Extract the SHA256 hex digest from a "<hash>  <file>" checksum file.
         */
        public static function parse_sha256( $text ) {
            return preg_match( '/^\s*([a-f0-9]{64})\b/i', (string) $text, $m ) ? strtolower( $m[1] ) : '';
        }

        /**
         * Extract the version from `gitea --version` output.
         */
        public static function parse_binary_version( $text ) {
            return preg_match( '/gitea version (\d+\.\d+\.\d+)\b/', (string) $text, $m ) ? $m[1] : '';
        }

        /**
         * The PM2 app name nodeapp.js generates for a domain's gitea.config.js.
         */
        public static function app_name( $domain ) {
            return "gitea | $domain";
        }

        /**
         * The domain served by a PM2 app name, or '' when it is not a Gitea app.
         */
        public static function domain_from_app_name( $name ) {
            if ( ! is_string( $name ) || strpos( $name, 'gitea | ' ) !== 0 ) return '';
            $domain = substr( $name, 8 );
            return self::valid_domain( $domain ) ? $domain : '';
        }

        /**
         * Read a variable from a nodeapp/pluginable ports file ("set $gitea_port 50001;").
         */
        public static function parse_port( $ports, $name = 'gitea_port' ) {
            foreach ( preg_split( '/\r?\n/', (string) $ports ) as $line ) {
                if ( preg_match( '/^\s*set\s+\$' . preg_quote( $name, '/' ) . '\s+(\d+)\s*;/', $line, $m ) ) {
                    return (int) $m[1];
                }
            }
            return 0;
        }

        /**
         * Paths of an instance for a user and domain.
         */
        public static function paths( $user, $domain ) {
            $work = "/home/$user/web/$domain/nodeapp";
            return [
                'work' => $work,
                'config_js' => "$work/gitea.config.js",
                'custom' => "$work/custom",
                'conf_dir' => "$work/custom/conf",
                'app_ini' => "$work/custom/conf/app.ini",
                'data' => "$work/data",
                'db' => "$work/data/gitea.db",
                'repos' => "$work/data/repositories",
                'lfs' => "$work/data/lfs",
                'sessions' => "$work/data/sessions",
                'log' => "$work/log",
            ];
        }

        /**
         * Build the instance app.ini. $o keys: user, domain, port, root_url, secret_key,
         * internal_token, lfs_jwt_secret, jwt_secret.
         */
        public static function app_ini( $o ) {
            $p = self::paths( $o['user'], $o['domain'] );
            $domain = $o['domain'];
            $port = (int) $o['port'];
            $lines = [
                '; Generated by hcpp-gitea. [server] ROOT_URL, HTTP_PORT and LOCAL_ROOT_URL are',
                '; rewritten by gitea.config.js every time PM2 (re)starts the instance.',
                'APP_NAME = Gitea: ' . $domain,
                'RUN_USER = ' . $o['user'],
                'RUN_MODE = prod',
                'WORK_PATH = ' . $p['work'],
                '',
                '[server]',
                'PROTOCOL = http',
                'HTTP_ADDR = 127.0.0.1',
                'HTTP_PORT = ' . $port,
                'DOMAIN = ' . $domain,
                'ROOT_URL = ' . $o['root_url'],
                'LOCAL_ROOT_URL = http://127.0.0.1:' . $port . '/',
                'APP_DATA_PATH = ' . $p['data'],
                'DISABLE_SSH = true',
                'START_SSH_SERVER = false',
                '; never write the site user\'s ~/.ssh (managed by Hestia)',
                'SSH_CREATE_AUTHORIZED_KEYS_FILE = false',
                'SSH_CREATE_AUTHORIZED_PRINCIPALS_FILE = false',
                'LFS_START_SERVER = true',
                'LFS_JWT_SECRET = ' . $o['lfs_jwt_secret'],
                'OFFLINE_MODE = true',
                '',
                '[database]',
                'DB_TYPE = sqlite3',
                'PATH = ' . $p['db'],
                'SQLITE_JOURNAL_MODE = WAL',
                'LOG_SQL = false',
                '',
                '[repository]',
                'ROOT = ' . $p['repos'],
                '',
                '[lfs]',
                'PATH = ' . $p['lfs'],
                '',
                '[security]',
                'INSTALL_LOCK = true',
                'SECRET_KEY = ' . $o['secret_key'],
                'INTERNAL_TOKEN = ' . $o['internal_token'],
                'REVERSE_PROXY_TRUSTED_PROXIES = 127.0.0.0/8,::1/128',
                '',
                '[oauth2]',
                'JWT_SECRET = ' . $o['jwt_secret'],
                '',
                '[service]',
                'DISABLE_REGISTRATION = true',
                'REQUIRE_SIGNIN_VIEW = false',
                'ENABLE_NOTIFY_MAIL = true',
                'DEFAULT_KEEP_EMAIL_PRIVATE = true',
                'NO_REPLY_ADDRESS = noreply.' . $domain,
                '',
                '[mailer]',
                'ENABLED = true',
                'PROTOCOL = sendmail',
                'SENDMAIL_PATH = /usr/sbin/sendmail',
                'FROM = Gitea <gitea@' . $domain . '>',
                '',
                '[session]',
                'PROVIDER = file',
                'PROVIDER_CONFIG = ' . $p['sessions'],
                '',
                '[log]',
                '; console output is captured by PM2 (NodeApps log viewer); file modes write to ROOT_PATH',
                'MODE = console',
                'LEVEL = info',
                'ROOT_PATH = ' . $p['log'],
                '',
                '[cron.update_checker]',
                '; hcpp-gitea updates the shared binary itself',
                'ENABLED = false',
                '',
            ];
            return implode( "\n", $lines );
        }

        /**
         * Set KEY = value inside [section] of an ini text, keeping everything else
         * intact; the key is added at the end of the section (or a new section).
         * Mirrors setIni() in nodeapp/gitea.config.js.
         */
        public static function set_ini_value( $text, $section, $key, $value ) {
            $lines = preg_split( '/\r?\n/', (string) $text );
            $current = '';
            $last_in_section = -1;
            $found_section = ( $section === '' );
            foreach ( $lines as $i => $line ) {
                if ( preg_match( '/^\s*\[([^\]]+)\]\s*$/', $line, $m ) ) {
                    $current = trim( $m[1] );
                    if ( $current === $section ) { $found_section = true; $last_in_section = $i; }
                    continue;
                }
                if ( $current !== $section ) continue;
                if ( trim( $line ) !== '' ) $last_in_section = $i;
                if ( preg_match( '/^\s*' . preg_quote( $key, '/' ) . '\s*=/', $line ) ) {
                    $lines[$i] = "$key = $value";
                    return implode( "\n", $lines );
                }
            }
            if ( ! $found_section ) {
                if ( end( $lines ) !== '' ) $lines[] = '';
                $lines[] = "[$section]";
                $lines[] = "$key = $value";
                $lines[] = '';
                return implode( "\n", $lines );
            }
            if ( $section === '' && $last_in_section < 0 ) {
                array_unshift( $lines, "$key = $value" );
                return implode( "\n", $lines );
            }
            array_splice( $lines, $last_in_section + 1, 0, [ "$key = $value" ] );
            return implode( "\n", $lines );
        }

        /**
         * Rewrite nodeapp's root proxy location for a Gitea domain. NodeApp's template
         * denies any URI containing "/." (dotfiles), which would 404 Gitea pages such as
         * /owner/repo/src/branch/main/.gitignore. A "^~" root prefix stops regex
         * locations from being checked; a plain prefix location for the ACME path keeps
         * Hestia's Let's Encrypt regex location (nginx.conf_letsencrypt) working.
         */
        public static function rewrite_root_location( $nginx ) {
            if ( strpos( $nginx, 'location ^~ / {' ) !== false ) return $nginx;
            $count = 0;
            $nginx = preg_replace( '#(^|\n)(\s*)location / \{#', '$1$2location ^~ / {', $nginx, 1, $count );
            if ( $count == 0 ) return $nginx;
            $nginx .= "# hcpp-gitea: Gitea serves dot paths (.gitignore, .github); keep ACME challenges for Hestia\n"
                    . "location /.well-known/acme-challenge/ {\n"
                    . "    return 404;\n"
                    . "}\n";
            return $nginx;
        }

        // *********************************************************************
        // * Binary management
        // *********************************************************************

        /**
         * Installed shared binary version ('' when missing).
         */
        private function installed_version() {
            if ( ! is_file( self::BIN ) ) return '';
            $v = trim( (string) @file_get_contents( self::VERSION_FILE ) );
            if ( self::valid_version( $v ) ) return $v;
            return self::parse_binary_version( shell_exec( escapeshellarg( self::BIN ) . ' --version 2>/dev/null' ) );
        }

        /**
         * Latest stable Gitea release; dl.gitea.com feed first, then git tags.
         */
        private function latest_version() {
            $json = shell_exec( 'curl -sSfL --max-time 30 ' . escapeshellarg( self::VERSION_URL ) . ' 2>/dev/null' );
            $version = self::parse_version_json( $json );
            if ( $version !== '' ) return $version;
            $tags = shell_exec( 'git ls-remote --tags ' . escapeshellarg( self::GIT_URL ) . " 'refs/tags/v*' 2>/dev/null" );
            return self::pick_latest_tag( $tags );
        }

        /**
         * Download, verify and atomically install the given release as the shared binary.
         * Returns '' on success or an error message.
         */
        private function install_binary( $version ) {
            global $hcpp;
            if ( ! self::valid_version( $version ) ) return "Invalid Gitea version '$version'.";
            $arch = self::release_arch( php_uname( 'm' ) );
            if ( $arch === '' ) return 'Unsupported CPU architecture: ' . php_uname( 'm' );
            if ( ! is_dir( self::BIN_DIR ) ) mkdir( self::BIN_DIR, 0755, true );
            chmod( self::BIN_DIR, 0755 );

            $url = self::release_url( $version, $arch );
            $tmp = self::BIN_DIR . '/.gitea-' . $version . '.download';
            @unlink( $tmp );
            $hcpp->log( "Gitea: downloading $url" );
            exec( 'curl -sSfL --retry 3 --max-time 1200 -o ' . escapeshellarg( $tmp ) . ' ' . escapeshellarg( $url ) . ' 2>&1', $out, $rc );
            if ( $rc !== 0 || ! is_file( $tmp ) ) {
                @unlink( $tmp );
                return "Download of Gitea $version failed: " . implode( ' ', $out );
            }

            // Verify the published SHA256 checksum when available
            $sum = self::parse_sha256( shell_exec( 'curl -sSfL --max-time 30 ' . escapeshellarg( $url . '.sha256' ) . ' 2>/dev/null' ) );
            if ( $sum !== '' ) {
                $actual = hash_file( 'sha256', $tmp );
                if ( $actual !== $sum ) {
                    @unlink( $tmp );
                    return "Checksum mismatch for Gitea $version (expected $sum, got $actual).";
                }
                $hcpp->log( "Gitea: SHA256 verified $sum" );
            } else {
                $hcpp->log( "Gitea: no SHA256 published for $url; skipping checksum verification" );
            }

            chmod( $tmp, 0755 );
            $reported = self::parse_binary_version( shell_exec( escapeshellarg( $tmp ) . ' --version 2>&1' ) );
            if ( $reported !== $version ) {
                @unlink( $tmp );
                return "Downloaded Gitea binary reports version '$reported', expected $version.";
            }

            // rename() is atomic; running instances keep their old inode until restarted
            if ( ! rename( $tmp, self::BIN ) ) {
                @unlink( $tmp );
                return 'Unable to move the Gitea binary into ' . self::BIN;
            }
            file_put_contents( self::VERSION_FILE, $version . "\n" );
            chmod( self::VERSION_FILE, 0644 );
            $hcpp->log( "Gitea: installed $version at " . self::BIN );
            return '';
        }

        /**
         * Users with a bash shell (the only ones that can run PM2/nodeapp apps).
         */
        private function bash_users() {
            global $hcpp;
            $users = [];
            $all = $hcpp->run( 'v-list-users json' );
            if ( ! is_array( $all ) ) return $users;
            foreach ( $all as $user => $details ) {
                if ( isset( $details['SHELL'] ) && $details['SHELL'] == 'bash' && self::valid_user( $user ) ) {
                    $users[] = $user;
                }
            }
            return $users;
        }

        /**
         * List [user => [app names]] of Gitea PM2 apps across bash users.
         */
        private function list_instances() {
            global $hcpp;
            $found = [];
            foreach ( $this->bash_users() as $user ) {
                if ( ! is_dir( "/home/$user/.pm2" ) ) continue; // never spawn a PM2 daemon just to look
                $raw = (string) $hcpp->runuser( $user, 'pm2 jlist 2>/dev/null' );
                $list = json_decode( '[' . $hcpp->delLeftMost( $raw, '[' ), true );
                if ( ! is_array( $list ) ) continue;
                foreach ( $list as $p ) {
                    $name = isset( $p['name'] ) ? $p['name'] : '';
                    if ( self::domain_from_app_name( $name ) !== '' ) $found[$user][] = $name;
                }
            }
            return $found;
        }

        /**
         * Restart every Gitea PM2 app (after the shared binary changed).
         */
        private function restart_instances() {
            global $hcpp;
            $count = 0;
            foreach ( $this->list_instances() as $user => $names ) {
                $cmd = '';
                foreach ( $names as $name ) {
                    $cmd .= 'pm2 restart ' . escapeshellarg( $name ) . ' > /dev/null 2>&1; ';
                    $count++;
                }
                $cmd .= 'pm2 save --force > /dev/null 2>&1';
                $hcpp->log( "Gitea: restarting instances for $user" );
                $hcpp->runuser( $user, $cmd );
            }
            return $count;
        }

        /**
         * Stop and remove a domain's Gitea PM2 app (nodeapp's shutdown_apps only
         * understands the legacy "app-domain" names).
         */
        private function delete_instance( $user, $domain ) {
            global $hcpp;
            if ( ! self::valid_user( $user ) || ! self::valid_domain( $domain ) ) return;
            if ( ! is_dir( "/home/$user/.pm2" ) ) return;
            $cmd = 'pm2 delete ' . escapeshellarg( self::app_name( $domain ) ) . ' > /dev/null 2>&1; pm2 save --force > /dev/null 2>&1';
            $hcpp->runuser( $user, $cmd );
        }

        /**
         * Whether the domain hosts a Gitea instance at the nodeapp root.
         */
        private function is_gitea_domain( $user, $domain ) {
            if ( ! self::valid_user( $user ) || ! self::valid_domain( $domain ) ) return false;
            return is_file( self::paths( $user, $domain )['config_js'] );
        }

        /**
         * Run a Gitea CLI command as the site user without logging its arguments
         * (they may contain the admin password). Returns [exit code, output].
         */
        private function gitea_cli( $user, $domain, $args ) {
            $p = self::paths( $user, $domain );
            $cmd = 'runuser -u ' . escapeshellarg( $user ) . ' -- env'
                 . ' HOME=' . escapeshellarg( "/home/$user" )
                 . ' USER=' . escapeshellarg( $user )
                 . ' GITEA_WORK_DIR=' . escapeshellarg( $p['work'] )
                 . ' ' . escapeshellarg( self::BIN );
            foreach ( $args as $a ) $cmd .= ' ' . escapeshellarg( $a );
            $cmd .= ' --config ' . escapeshellarg( $p['app_ini'] ) . ' 2>&1';
            $out = []; $rc = 0;
            exec( 'cd ' . escapeshellarg( $p['work'] ) . ' && ' . $cmd, $out, $rc );
            return [ $rc, implode( "\n", $out ) ];
        }

        /**
         * Generate a secret with the Gitea binary itself (formats match what Gitea expects).
         */
        private function generate_secret( $kind ) {
            $out = trim( (string) shell_exec( escapeshellarg( self::BIN ) . ' generate secret ' . escapeshellarg( $kind ) . ' 2>/dev/null' ) );
            return preg_match( '/^[A-Za-z0-9._-]{16,}$/', $out ) ? $out : '';
        }

        /**
         * Whether a domain currently has an SSL certificate (same test as gitea.config.js).
         */
        private static function domain_has_ssl( $user, $domain ) {
            $ssl_dir = "/home/$user/conf/web/$domain/ssl";
            return is_dir( $ssl_dir ) && iterator_count( new \FilesystemIterator( $ssl_dir, \FilesystemIterator::SKIP_DOTS ) ) > 0;
        }

        /**
         * Whether a probe response (body + "\n" + status) is this Gitea answering: HTTP 200
         * and a version JSON (nginx's default vhost also answers 200 for unknown hosts).
         */
        public static function probe_ok( $response ) {
            $pos = strrpos( (string) $response, "\n" );
            if ( $pos === false ) return false;
            $code = trim( substr( $response, $pos + 1 ) );
            $json = json_decode( substr( $response, 0, $pos ), true );
            return $code === '200' && is_array( $json ) && isset( $json['version'] ) && self::valid_version( (string) $json['version'] );
        }

        /**
         * Request /api/v1/version through nginx with the domain's Host header.
         * Returns [ok, description].
         */
        private function probe_http( $user, $domain ) {
            global $hcpp;
            $info = $hcpp->run( 'v-list-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' json' );
            $ip = isset( $info[$domain]['IP'] ) ? $info[$domain]['IP'] : '127.0.0.1';
            if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) $ip = '127.0.0.1';
            $result = '';
            foreach ( [ 'http' => 80, 'https' => 443 ] as $scheme => $port ) {
                // Force-SSL domains redirect plain HTTP; then the HTTPS listener is checked
                $response = (string) shell_exec( 'curl -sk -w ' . escapeshellarg( '\n%{http_code}' ) . ' --max-time 10 --resolve '
                    . escapeshellarg( "$domain:$port:$ip" ) . ' ' . escapeshellarg( "$scheme://$domain/api/v1/version" ) );
                if ( self::probe_ok( $response ) ) return [ true, "$scheme 200" ];
                $result = "$scheme " . trim( substr( $response, (int) strrpos( $response, "\n" ) ) );
            }
            return [ false, $result ];
        }

        // *********************************************************************
        // * Hooks
        // *********************************************************************

        /**
         * Customize the Gitea Quick Install screen.
         */
        public function hcpp_add_webapp_xpath( $xpath ) {
            if ( ! ( isset( $_GET['app'] ) && $_GET['app'] == 'Gitea' ) ) return $xpath;
            if ( ! isset( $_SESSION['user'] ) ) return $xpath;
            global $hcpp;

            // Check for bash shell user
            $user = $_SESSION['user'];
            if ( isset( $_SESSION['look'] ) && $_SESSION['look'] != '' ) {
                $user = $_SESSION['look'];
            }
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $user );
            $domain = isset( $_GET['domain'] ) ? $_GET['domain'] : '';
            $domain = preg_replace( '/[^a-zA-Z0-9\.\-]/', '', $domain );

            $shell = '';
            $user_info = $hcpp->run( 'v-list-user ' . escapeshellarg( $user ) . ' json' );
            if ( is_array( $user_info ) && isset( $user_info[$user]['SHELL'] ) ) {
                $shell = $user_info[$user]['SHELL'];
            }

            if ( $shell != 'bash' ) {
                $style = '<style>div.u-mb10, button[form="main-form"]{display:none;}</style>';
                $notice = '<div class="u-mb10">Cannot continue. User "' . htmlspecialchars( $user, ENT_QUOTES ) . '" must have bash login ability.</div>';
            } else {
                $style = '<style>#webapp_php_version, label[for="webapp_php_version"]{display:none;}</style>';
                $notice = '<div class="u-mb10">
                              Gitea is installed in the "nodeapp" folder (next to "public_html") and served at the
                              domain root. Data (SQLite database, repositories, LFS) is stored in nodeapp/data.
                              Git access is over HTTP(S); SSH is disabled. The administrator account below is
                              created automatically; public registration is disabled.
                          </div>';

                // Remove Hestia's public_html related data loss alert; Gitea lives in nodeapp
                $alert_divs = $xpath->query( '//div[@role="alert"][.//p[contains(., "Data Loss Warning")]]' );
                foreach ( iterator_to_array( $alert_divs ) as $alert_div ) {
                    $alert_div->parentNode->removeChild( $alert_div );
                }

                // Insert our own alert about a non-empty nodeapp folder
                $folder = "/home/$user/web/$domain/nodeapp";
                if ( is_dir( $folder ) && iterator_count( new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) > 0 ) {
                    $notice .= '<div class="alert alert-info u-mb10" role="alert">
                            <i class="fas fa-info"></i>
                            <div>
                                <p class="u-mb10">Data Loss Warning!</p>
                                <p class="u-mb10">Your nodeapp folder already has files uploaded to it. The installer will overwrite your files and/or the installation might fail.</p>
                                <p>Please make sure ~/web/' . htmlspecialchars( $domain, ENT_QUOTES ) . '/nodeapp is empty!</p>
                            </div>
                        </div>';
                }
            }
            $xpath = $hcpp->insert_html( $xpath, '/html/head', $style );
            $this->insert_after_heading( $xpath, $notice );
            return $xpath;
        }

        /**
         * Insert notice HTML right after the page heading (or at the top of the form).
         */
        private function insert_after_heading( $xpath, $html ) {
            global $hcpp;
            $headings = $xpath->query( '//div[contains(@class, "form-container")]/h1' );
            if ( $headings->length == 0 ) {
                return $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]', $html, true );
            }
            $temp = new DOMDocument();
            libxml_use_internal_errors( true );
            $temp->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
            libxml_clear_errors();

            $anchor = $headings->item( 0 );
            $parent = $anchor->parentNode;
            foreach ( $temp->documentElement->childNodes as $child ) {
                $parent->insertBefore( $xpath->document->importNode( $child, true ), $anchor->nextSibling );
            }
            return $xpath;
        }

        /**
         * v-invoke-plugin gitea_install | gitea_update | gitea_uninstall | gitea_setup '<json>'
         */
        public function hcpp_invoke_plugin( $args ) {
            if ( ! is_array( $args ) || count( $args ) < 1 ) return $args;
            switch ( $args[0] ) {
                case 'gitea_install':
                    $this->cmd_install();
                    break;
                case 'gitea_update':
                    $this->cmd_update();
                    break;
                case 'gitea_uninstall':
                    $this->cmd_uninstall();
                    break;
                case 'gitea_setup':
                    $this->cmd_setup( isset( $args[1] ) ? $args[1] : '' );
                    break;
            }
            return $args;
        }

        /**
         * Ensure the shared binary is at least the pinned, tested release.
         */
        private function cmd_install() {
            $installed = $this->installed_version();
            if ( $installed !== '' && version_compare( $installed, self::PINNED_VERSION, '>=' ) ) {
                echo "OK: Gitea $installed already installed at " . self::BIN . "\n";
                return;
            }
            $error = $this->install_binary( self::PINNED_VERSION );
            if ( $error !== '' ) {
                echo "ERROR: $error\n";
                return;
            }
            $restarted = $installed === '' ? 0 : $this->restart_instances();
            echo 'OK: Gitea ' . self::PINNED_VERSION . ' installed at ' . self::BIN
                . ( $installed === '' ? '' : " (was $installed; restarted $restarted instance(s))" ) . "\n";
        }

        /**
         * Move the shared binary to the latest stable release; restart instances only if it changed.
         */
        private function cmd_update() {
            global $hcpp;
            $installed = $this->installed_version();
            $latest = $this->latest_version();
            $hcpp->log( "Gitea update check: installed '$installed', latest '$latest'" );
            if ( $latest === '' ) {
                echo "ERROR: Unable to determine the latest Gitea release.\n";
                return;
            }
            if ( $installed !== '' && version_compare( $installed, $latest, '>=' ) ) {
                echo "OK: Gitea $installed is up to date\n";
                return;
            }
            $error = $this->install_binary( $latest );
            if ( $error !== '' ) {
                echo "ERROR: $error\n";
                return;
            }
            $restarted = $this->restart_instances();
            echo "OK: Gitea updated from " . ( $installed === '' ? 'none' : $installed ) . " to $latest; restarted $restarted instance(s)\n";
        }

        /**
         * Stop all Gitea PM2 apps (their data is kept) and remove the shared binary.
         * The uninstall script does the same without PHP, since the plugin folder is gone by then.
         */
        private function cmd_uninstall() {
            global $hcpp;
            foreach ( $this->list_instances() as $user => $names ) {
                $cmd = '';
                foreach ( $names as $name ) $cmd .= 'pm2 delete ' . escapeshellarg( $name ) . ' > /dev/null 2>&1; ';
                $cmd .= 'pm2 save --force > /dev/null 2>&1';
                $hcpp->runuser( $user, $cmd );
            }
            shell_exec( 'rm -rf ' . escapeshellarg( self::BIN_DIR ) );
            echo "OK: Gitea instances stopped and " . self::BIN_DIR . " removed (instance data kept)\n";
        }

        /**
         * Set up a Gitea instance at the domain root. Prints "OK: ..." or "ERROR: ...".
         */
        private function cmd_setup( $json ) {
            global $hcpp;
            $created_db = false;
            $p = null;
            try {
                $options = json_decode( (string) $json, true );
                if ( ! is_array( $options ) ) throw new Exception( 'Invalid setup options.' );

                $user = isset( $options['user'] ) ? (string) $options['user'] : '';
                $domain = isset( $options['domain'] ) ? (string) $options['domain'] : '';
                if ( ! self::valid_user( $user ) || ! self::valid_domain( $domain ) || ! is_dir( "/home/$user/web/$domain" ) ) {
                    throw new Exception( 'Unknown user or domain.' );
                }
                $hcpp->log( "gitea_setup for $user / $domain" ); // never log $options (password)

                // Gitea is started through nodeapp/PM2, which requires a bash login shell
                $user_info = $hcpp->run( 'v-list-user ' . escapeshellarg( $user ) . ' json' );
                if ( ! is_array( $user_info ) || ! isset( $user_info[$user]['SHELL'] ) || $user_info[$user]['SHELL'] != 'bash' ) {
                    throw new Exception( 'User "' . $user . '" must have bash login ability.' );
                }

                // Administrator account
                $admin_user = trim( isset( $options['gitea_username'] ) ? (string) $options['gitea_username'] : '' );
                $admin_email = trim( isset( $options['gitea_email'] ) ? (string) $options['gitea_email'] : '' );
                $admin_pass = isset( $options['gitea_password'] ) ? (string) $options['gitea_password'] : '';
                if ( ! self::valid_admin_username( $admin_user ) ) {
                    throw new Exception( 'Invalid Gitea admin username (letters, digits and single ".", "-" or "_" between them).' );
                }
                if ( ! filter_var( $admin_email, FILTER_VALIDATE_EMAIL ) ) {
                    throw new Exception( 'A valid Gitea admin email is required.' );
                }
                if ( strlen( $admin_pass ) < 8 ) {
                    throw new Exception( 'The Gitea admin password must be at least 8 characters.' );
                }

                if ( ! isset( $hcpp->nodeapp ) || ! is_object( $hcpp->nodeapp ) ) {
                    throw new Exception( 'The NodeApp plugin (hcpp-nodeapp) is required.' );
                }
                if ( ! is_file( self::BIN ) ) {
                    throw new Exception( 'The Gitea binary is not installed yet; run v-invoke-plugin gitea_install.' );
                }

                $p = self::paths( $user, $domain );
                if ( is_file( $p['db'] ) ) {
                    throw new Exception( "A Gitea database already exists in ~/web/$domain/nodeapp/data; remove it (or the nodeapp folder) to reinstall." );
                }

                // Create the nodeapp folder as root first to avoid CLI permission issues
                if ( ! is_dir( $p['work'] ) ) {
                    mkdir( $p['work'], 0755, true );
                    chown( $p['work'], $user );
                    chgrp( $p['work'], $user );
                }

                // Stop a previous instance of this domain, then copy our PM2 config
                $this->delete_instance( $user, $domain );
                $hcpp->nodeapp->shutdown_apps( $p['work'] );
                $hcpp->copy_folder( __DIR__ . '/nodeapp', $p['work'], $user );
                chmod( $p['work'], 0755 );

                // State folders, private to the site user
                foreach ( [ 'custom', 'conf_dir', 'data', 'repos', 'lfs', 'sessions', 'log' ] as $key ) {
                    if ( ! is_dir( $p[$key] ) ) mkdir( $p[$key], 0750, true );
                }
                shell_exec( 'chown -R ' . escapeshellarg( "$user:$user" ) . ' ' . escapeshellarg( $p['custom'] ) . ' '
                    . escapeshellarg( $p['data'] ) . ' ' . escapeshellarg( $p['log'] ) );
                foreach ( [ 'custom', 'conf_dir', 'data', 'log' ] as $key ) chmod( $p[$key], 0750 );

                // Allocate the HTTP port (gitea.config.js re-reads it on every start)
                $hcpp->nodeapp->allocate_ports( $p['work'] );
                $port = self::parse_port( @file_get_contents( self::PORTS_DIR . "/$user/$domain.ports" ) );
                if ( $port == 0 ) throw new Exception( 'Unable to allocate a Gitea port.' );

                // Generate secrets and write app.ini
                $secrets = [];
                foreach ( [ 'secret_key' => 'SECRET_KEY', 'internal_token' => 'INTERNAL_TOKEN',
                            'lfs_jwt_secret' => 'LFS_JWT_SECRET', 'jwt_secret' => 'JWT_SECRET' ] as $k => $kind ) {
                    $secrets[$k] = $this->generate_secret( $kind );
                    if ( $secrets[$k] === '' ) throw new Exception( "Unable to generate Gitea $kind." );
                }
                $root_url = ( self::domain_has_ssl( $user, $domain ) ? 'https://' : 'http://' ) . $domain . '/';
                $ini = self::app_ini( array_merge( $secrets, [
                    'user' => $user, 'domain' => $domain, 'port' => $port, 'root_url' => $root_url,
                ] ) );
                file_put_contents( $p['app_ini'], $ini );
                chown( $p['app_ini'], $user );
                chgrp( $p['app_ini'], $user );
                chmod( $p['app_ini'], 0600 );

                // Create the database schema and the administrator
                $created_db = true;
                list( $rc, $out ) = $this->gitea_cli( $user, $domain, [ 'migrate' ] );
                if ( $rc !== 0 ) throw new Exception( 'Gitea database migration failed: ' . self::last_line( $out ) );
                list( $rc, $out ) = $this->gitea_cli( $user, $domain, [ 'admin', 'user', 'create',
                    '--username', $admin_user, '--password', $admin_pass, '--email', $admin_email,
                    '--admin', '--must-change-password=false' ] );
                if ( $rc !== 0 ) throw new Exception( 'Unable to create the Gitea admin user: ' . self::last_line( $out ) );
                $created_db = false; // keep the database from here on

                // Switch the domain to the NodeApp proxy (keeping its proxy extensions);
                // nodeapp's hook re-allocates ports, writes nginx files and starts PM2 apps
                $domain_info = $hcpp->run( 'v-list-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' json' );
                $ext = isset( $domain_info[$domain]['PROXY_EXT'] ) ? $domain_info[$domain]['PROXY_EXT'] : '';
                $ext = str_replace( ' ', ',', $ext );
                $hcpp->run( 'v-change-web-domain-proxy-tpl ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . " 'NodeApp' " . escapeshellarg( $ext ) . " 'no'" );
                $hcpp->run( 'v-restart-proxy' );

                // Verify through nginx with the domain's Host header
                $probe = [ false, '' ];
                for ( $i = 0; $i < 30; $i++ ) {
                    $probe = $this->probe_http( $user, $domain );
                    if ( $probe[0] ) break;
                    sleep( 2 );
                }
                if ( ! $probe[0] ) {
                    throw new Exception( "Gitea was installed but $domain/api/v1/version did not answer ({$probe[1]}); check the NodeApps log for \"" . self::app_name( $domain ) . '".' );
                }
                echo "OK: Gitea installed for $domain (admin \"$admin_user\", " . rtrim( $root_url, '/' ) . ")\n";
            } catch ( \Throwable $e ) {
                // Allow a clean retry when we created the database in this run
                if ( $created_db && $p !== null ) {
                    foreach ( [ $p['db'], $p['db'] . '-wal', $p['db'] . '-shm' ] as $f ) @unlink( $f );
                }
                echo 'ERROR: ' . $e->getMessage() . "\n";
            }
        }

        /**
         * Last non-empty line of command output (Gitea prints the reason last).
         */
        private static function last_line( $out ) {
            $lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) $out ) ), 'strlen' ) );
            return count( $lines ) ? end( $lines ) : 'unknown error';
        }

        /**
         * Clean up the domain's Gitea PM2 app when the domain is deleted.
         */
        public function v_delete_web_domain( $args ) {
            if ( isset( $args[0], $args[1] ) && $this->is_gitea_domain( $args[0], $args[1] ) ) {
                $this->delete_instance( $args[0], $args[1] );
            }
            return $args;
        }

        /**
         * Stop the domain's Gitea when the domain is suspended (nodeapp's
         * shutdown_apps does not match "gitea | domain"); unsuspend restarts it via nodeapp.
         */
        public function v_suspend_web_domain( $args ) {
            if ( isset( $args[0], $args[1] ) && $this->is_gitea_domain( $args[0], $args[1] ) ) {
                $this->delete_instance( $args[0], $args[1] );
            }
            return $args;
        }

        /**
         * Remember SSL changes on Gitea domains; ROOT_URL is updated after the command ran.
         */
        public function v_add_web_domain_ssl( $args ) {
            if ( isset( $args[0], $args[1] ) && $this->is_gitea_domain( $args[0], $args[1] ) ) {
                $this->ssl_changed[] = [ $args[0], $args[1] ];
            }
            return $args;
        }

        public function v_delete_web_domain_ssl( $args ) {
            return $this->v_add_web_domain_ssl( $args );
        }

        public function v_add_web_domain_ssl_output( $output ) {
            $this->restart_ssl_changed();
            return $output;
        }

        public function v_delete_web_domain_ssl_output( $output ) {
            $this->restart_ssl_changed();
            return $output;
        }

        /**
         * Restart via the config file so gitea.config.js rewrites ROOT_URL for http/https.
         */
        private function restart_ssl_changed() {
            global $hcpp;
            foreach ( $this->ssl_changed as $pair ) {
                list( $user, $domain ) = $pair;
                $config = self::paths( $user, $domain )['config_js'];
                $hcpp->runuser( $user, 'pm2 restart ' . escapeshellarg( $config ) . ' > /dev/null 2>&1; pm2 save --force > /dev/null 2>&1' );
            }
            $this->ssl_changed = [];
        }

        /**
         * Let Gitea serve dot paths on its domain (see rewrite_root_location).
         */
        public function nodeapp_write_conf_nodeapp( $args ) {
            if ( is_array( $args ) && isset( $args['user'], $args['domain'], $args['nginx'] )
                && $this->is_gitea_domain( $args['user'], $args['domain'] ) ) {
                $args['nginx'] = self::rewrite_root_location( $args['nginx'] );
            }
            return $args;
        }

        /**
         * Daily (only when Hestia autoupdate is enabled): update the shared binary.
         */
        public function nodeapp_autoupdate( $args = null ) {
            global $hcpp;
            $hcpp->run( 'v-invoke-plugin gitea_update' );
            return $args;
        }
    }
    global $hcpp;
    $hcpp->register_plugin( Gitea::class );
}

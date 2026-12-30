<?php
/**
 * Extend the HestiaCP Pluginable object with our MagicLink object for
 * securing entire website domain from public view unless a magiclink
 * URL is first visited by the user's web browser.
 *
 * The gate is written into the plugin owned nginx include files that every
 * Hestia web template already pulls into its server block (nginx.conf_* and
 * nginx.ssl.conf_*). A server level "if" returns before location selection, so
 * the gate protects any backend: proxy_pass (apache), fastcgi_pass (php-fpm)
 * and static files served directly by nginx. No web domain configuration file
 * is edited, so template changes can never break the domain config.
 *
 * @author Virtuosoft/Stephen J. Carnam
 * @license AGPL-3.0, for other licensing options contact support@virtuosoft.com
 * @link https://github.com/virtuosoft-dev/hcpp-magiclink
 *
 */

 if ( ! class_exists( 'MagicLink' ) ) {
    class MagicLink extends HCPP_Hooks {
        public $magiclink_folder = "/usr/local/hestia/data/hcpp/magiclink";
        public $queue_file = "/tmp/magiclink_nginx_modified";
        public $pending_rebuild = false;
        private $pending_package = null;

        /**
         * Invoke one of our root commands and return the decoded JSON reply (or null)
         */
        public function invoke( $cmd, $args = [] ) {
            global $hcpp;
            $line = 'v-invoke-plugin ' . escapeshellarg( $cmd );
            foreach ( $args as $a ) {
                $line .= ' ' . escapeshellarg( (string) $a );
            }
            $out = $hcpp->run( $line );
            if ( is_array( $out ) ) return $out;
            $out = json_decode( trim( (string) $out ), true );
            return is_array( $out ) ? $out : null;
        }

        public static function valid_username( $user ) {
            return is_string( $user ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,28}[A-Za-z0-9]$/', $user ) === 1;
        }

        public static function valid_package_name( $package ) {
            return is_string( $package ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}[A-Za-z0-9]$/', $package ) === 1;
        }

        /**
         * Per-user state as root (the user's package decides enforcement)
         */
        public function get_user_state( $user ) {
            if ( ! self::valid_username( $user ) ) return null;
            return $this->invoke( 'magiclink_user_state', [ $user ] );
        }

        /**
         * Enforced unless explicitly turned off for the user's package (default: enforced)
         */
        public function is_enforced( $user ) {
            $state = $this->get_user_state( $user );
            return ! ( is_array( $state ) && array_key_exists( 'enforce', $state ) && empty( $state['enforce'] ) );
        }

        protected function packages_dir() {
            return '/usr/local/hestia/data/packages';
        }

        /**
         * Read MAGICLINK_ENFORCE from the package file; missing key/package means enforced.
         */
        public function package_enforced( $package ) {
            if ( ! self::valid_package_name( $package ) ) return true;
            $file = $this->packages_dir() . '/' . $package . '.pkg';
            if ( ! is_readable( $file ) ) return true;
            $conf = @file_get_contents( $file );
            if ( $conf === false ) return true;
            if ( preg_match( "/^MAGICLINK_ENFORCE='?([^'\\r\\n]*)'?\\s*$/m", $conf, $m ) ) {
                return strtolower( trim( $m[1] ) ) !== 'no';
            }
            return true;
        }

        /**
         * Persist MAGICLINK_ENFORCE in the package file, preserving its other lines and permissions.
         */
        protected function set_package_enforced( $package, $enable ) {
            if ( ! self::valid_package_name( $package ) ) return false;
            $file = $this->packages_dir() . '/' . $package . '.pkg';
            if ( ! is_file( $file ) || ! is_writable( $file ) ) return false;
            $conf = @file_get_contents( $file );
            if ( $conf === false ) return false;
            $line = "MAGICLINK_ENFORCE='" . ( $enable ? 'yes' : 'no' ) . "'";
            $count = 0;
            $new = preg_replace( '/^MAGICLINK_ENFORCE=.*$/m', $line, $conf, 1, $count );
            if ( ! $count ) $new = rtrim( $conf, "\r\n" ) . "\n" . $line . "\n";
            if ( $new === $conf ) return true;
            $mode = @fileperms( $file );
            $mode = $mode === false ? 0644 : ( $mode & 0777 );
            $tmp = $file . '.tmp.' . getmypid();
            if ( @file_put_contents( $tmp, $new ) === false ) return false;
            @chmod( $tmp, $mode );
            if ( ! @rename( $tmp, $file ) ) {
                @unlink( $tmp );
                return false;
            }
            return true;
        }

        protected function is_root() {
            return function_exists( 'posix_geteuid' ) && posix_geteuid() === 0;
        }

        private function is_admin_context() {
            return isset( $_SESSION['userContext'] ) && $_SESSION['userContext'] === 'admin' && ! empty( $_SESSION['user'] );
        }

        private function valid_post_token() {
            return isset( $_SESSION['token'], $_POST['token'] ) && is_string( $_POST['token'] )
                && hash_equals( (string) $_SESSION['token'], $_POST['token'] );
        }

        private function fragment( $xpath, $html ) {
            $doc = $xpath->document;
            $tmp = new DOMDocument();
            libxml_use_internal_errors( true );
            $tmp->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
            libxml_clear_errors();
            $frag = $doc->createDocumentFragment();
            foreach ( $tmp->documentElement->childNodes as $child ) {
                $frag->appendChild( $doc->importNode( $child, true ) );
            }
            return $frag;
        }

        private function insert_before( $xpath, $node, $html ) {
            $node->parentNode->insertBefore( $this->fragment( $xpath, $html ), $node );
        }

        /**
         * Package screens: add "Enforce secret Magic Link" under the Web section, below
         * WebScale's checkbox. Runs from hcpp_all_xpath so WebScale's edit/add package
         * hooks have already inserted their checkbox.
         */
        public function hcpp_all_xpath( $xpath ) {
            if ( ! $this->is_admin_context() ) return $xpath;
            $path = rtrim( (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
            $is_edit = $path === '/edit/package';
            $is_add = $path === '/add/package';
            if ( ! $is_edit && ! $is_add ) return $xpath;
            if ( $xpath->query( "//input[@id='magiclink_package_enforce']" )->length ) return $xpath;

            $package = trim( (string) ( $_GET['package'] ?? '' ), "'" );
            $posted = null;
            if ( $this->package_post_success( $xpath ) ) {
                $final = $is_edit
                    ? trim( (string) ( $_POST['v_package_new'] ?? $package ), "'" )
                    : trim( (string) ( $_POST['v_package'] ?? '' ), "'" );
                if ( $is_edit && ! self::valid_package_name( $final ) ) $final = $package;
                if ( self::valid_package_name( $final ) ) {
                    $posted = ! empty( $_POST['magiclink_package_enforce'] );
                    $this->invoke( 'magiclink_package_set', [ $final, $posted ? 'yes' : 'no' ] );
                }
                if ( $is_edit ) $package = $final;
            }

            if ( $is_edit ) {
                $checked = $posted !== null ? $posted : ( $package === '' ? true : $this->package_enforced( $package ) );
            } else {
                $checked = $posted !== null ? true : $this->posted_package_checked( true );
            }
            if ( $posted === null ) $checked = $this->posted_package_checked( $checked );
            return $this->render_package_checkbox( $xpath, $checked );
        }

        /**
         * True when the package form was just saved successfully (so the posted checkbox can win).
         */
        private function package_post_success( $xpath ) {
            if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) return false;
            if ( empty( $_POST['magiclink_package_enforce_present'] ) ) return false;
            if ( ! empty( $GLOBALS['read_only'] ) || ! $this->valid_post_token() ) return false;
            return $xpath->query( "//div[contains(@class,'inline-alert-success')]" )->length > 0;
        }

        private function posted_package_checked( $fallback ) {
            if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) return $fallback;
            if ( empty( $_POST['magiclink_package_enforce_present'] ) ) return $fallback;
            return ! empty( $_POST['magiclink_package_enforce'] );
        }

        private function render_package_checkbox( $xpath, $checked ) {
            $target = $xpath->query( "//details[@id='web-options']/div[contains(@class,'collapse-content')]" )->item(0);
            if ( ! $target ) return $xpath;
            $html = '<div class="form-check u-mb10" id="magiclink-package-enforce">'
                . '<input type="hidden" name="magiclink_package_enforce_present" value="1">'
                . '<input class="form-check-input" type="checkbox" name="magiclink_package_enforce" id="magiclink_package_enforce" value="yes"'
                . ( $checked ? ' checked' : '' ) . '>'
                . '<label for="magiclink_package_enforce">Enforce secret Magic Link</label>'
                . '</div>';
            $frag = $this->fragment( $xpath, $html );
            $webscale = $xpath->query( "//input[@id='webscale_package_enforce']/ancestor::div[contains(@class,'form-check')][1]" )->item(0);
            if ( $webscale && $webscale->parentNode ) {
                $webscale->parentNode->insertBefore( $frag, $webscale->nextSibling );
            } else {
                $target->appendChild( $frag );
            }
            return $xpath;
        }

        /**
         * Remember the package being written by v-add-user-package (Hestia rewrites .pkg without our key).
         */
        public function v_add_user_package( $args ) {
            $this->pending_package = null;
            if ( $this->is_root() && is_array( $args ) ) {
                $package = (string) ( $args[1] ?? '' );
                if ( self::valid_package_name( $package ) ) {
                    $this->pending_package = [
                        'package' => $package,
                        'existing' => $this->package_enforced( $package ),
                    ];
                }
            }
            return $args;
        }

        /**
         * After Hestia writes the package file, restore our key: preserve the old setting on edit,
         * or default to on for a newly created package. The Edit/Add Package screen's checkbox is
         * applied afterwards by hcpp_all_xpath() in the web request.
         */
        public function v_add_user_package_output( $output ) {
            if ( $this->pending_package === null ) return $output;
            $pending = $this->pending_package;
            $this->pending_package = null;
            if ( ! $this->is_root() || ! is_array( $pending ) ) return $output;
            if ( preg_match( '/^\s*Error:/m', (string) $output ) ) return $output;
            $package = (string) ( $pending['package'] ?? '' );
            $this->set_package_enforced( $package, ! empty( $pending['existing'] ) );
            return $output;
        }

        /**
         * Clean up the legacy per-user enforce flag when the user is deleted
         */
        public function v_delete_user( $args ) {
            $user = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[0] ?? '' );
            $flag = "{$this->magiclink_folder}/users/$user";
            if ( $user != '' && file_exists( $flag ) ) unlink( $flag );
            return $args;
        }

        /**
         * Delete the magiclink file when the domain is deleted
         */
        public function v_delete_web_domain_backend( $args ) {
            $args = $this->v_delete_web_domain( $args );
            return $args;
        }
        public function v_delete_web_domain( $args ) {
            global $hcpp;
            $hcpp->log( $args );
            $username = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[0] ); // Sanitized username
            $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[1] ); // Allow periods in domain
            if ( file_exists( "{$this->magiclink_folder}/{$username}_{$domain}" ) ) {
                unlink( "{$this->magiclink_folder}/{$username}_{$domain}" );
                $hcpp->log( "Magic Link: {$this->magiclink_folder}/{$username}_{$domain} deleted" );
            }
            $disabled = "{$this->magiclink_folder}/disabled/{$username}_{$domain}";
            if ( file_exists( $disabled ) ) {
                unlink( $disabled );
            }
            return $args;
        }

        /**
         * Append the Magic Link checkbox and URL input field to the web form
         */
        public function hcpp_edit_web_xpath( $xpath ) {
            global $hcpp;

            $user = $_SESSION["user"];
            if ($_SESSION["look"] != "") {
                $user = $_SESSION["look"];
            }
            $enforced = $this->is_enforced( $user );
            $domain = isset( $_GET['domain'] ) ? filter_var( $_GET['domain'], FILTER_SANITIZE_URL ) : '';
            $domain_state = $this->invoke( 'magiclink_domain_state', [ $user, $domain ] );
            $enabled = $enforced || ! ( is_array( $domain_state ) && array_key_exists( 'enabled', $domain_state ) && empty( $domain_state['enabled'] ) );

            // Add "Enable private Magic Link" checkbox and "Magic Link URL" textbox
            $checkboxNode = $xpath->query('//div[@class="form-check u-mb10"][input[@id="v-redirect-checkbox"]]')->item(0);
            if ($checkboxNode) {
                $doc = $xpath->document; // Get the DOMDocument associated with the DOMXPath

                // Create the parent container div with x-data attribute
                $parentDiv = $doc->createElement('div');
                $parentDiv->setAttribute('x-data', '{ magicLinkEnabled: ' . ( $enabled ? 'true' : 'false' ) . ' }');

                // Create the checkbox div
                $checkboxDiv = $doc->createElement('div');
                $checkboxDiv->setAttribute('class', 'form-check u-mb10');

                // Create the checkbox input
                $checkboxInput = $doc->createElement('input');
                $checkboxInput->setAttribute('x-model', 'magicLinkEnabled');
                $checkboxInput->setAttribute('class', 'form-check-input');
                $checkboxInput->setAttribute('type', 'checkbox');
                if ( $enabled ) {
                    $checkboxInput->setAttribute('checked', 'checked');
                }
                $checkboxInput->setAttribute('name', 'v-magiclink-checkbox');
                $checkboxInput->setAttribute('id', 'v-magiclink-checkbox');

                // Create the checkbox label
                $checkboxLabel = $doc->createElement('label', 'Require secret Magic Link to visit site');
                $checkboxLabel->setAttribute('for', 'v-magiclink-checkbox');

                // Add help icon link
                $helpIcon = $doc->createElement('a');
                $helpIcon->setAttribute('href', 'https://devstia.com/about-magiclink');
                $helpIcon->setAttribute('target', '_blank');
                $helpIcon->setAttribute('class', 'u-ml5');
                $helpIcon->appendChild($doc->createElement('i'))->setAttribute('class', 'fas fa-question-circle');

                // Append help icon to the label
                $checkboxLabel->appendChild($helpIcon);

                // Enforced users cannot turn the magic link off
                if ( $enforced ) {
                    $checkboxInput->setAttribute('disabled', 'disabled');
                }

                // Append checkbox input and label to the checkbox div
                $checkboxDiv->appendChild($checkboxInput);
                $checkboxDiv->appendChild($checkboxLabel);
                if ( $enforced ) {
                    $hint = $doc->createElement('small', ' Enforced by administrator');
                    $hint->setAttribute('class', 'u-ml5');
                    $hint->setAttribute('style', 'opacity:.7;');
                    $checkboxDiv->appendChild($hint);
                }

                // Create the container div for Magic Link URL
                $containerDiv = $doc->createElement('div');
                $containerDiv->setAttribute('x-cloak', '');
                $containerDiv->setAttribute('x-show', 'magicLinkEnabled');
                $containerDiv->setAttribute('class', 'u-pl30 u-mb10');

                // Create the inner div
                $innerDiv = $doc->createElement('div');
                $innerDiv->setAttribute('class', 'u-mb10');

                // Create the label
                $label = $doc->createElement('label', 'Magic Link URL');
                $label->setAttribute('for', 'v-magiclink-url');
                $label->setAttribute('class', 'form-label');

                // Create the input
                $input = $doc->createElement('input');
                $input->setAttribute('type', 'text');
                $input->setAttribute('class', 'form-control');
                $input->setAttribute('style', 'font-family: monospace;');
                $input->setAttribute('name', 'v-magiclink-url');
                $input->setAttribute('id', 'v-magiclink-url');
                $input->setAttribute('readonly', 'readonly');
                $input->setAttribute('onclick', 'copyToClipboard(this)'); // Add onclick event

                // Determine the magic link URL
                $domain = $_GET['domain'];
                $domain = filter_var($domain, FILTER_SANITIZE_URL);
                $user = $_SESSION["user"];
                if ($_SESSION["look"] != "") {
                    $user = $_SESSION["look"];
                }
                $link = $hcpp->run( "v-invoke-plugin magiclink_get $user $domain" );
                if ($link == '') {
                    $link = 'http://' . $domain . '/ml_' . $hcpp->random_chars( 7 );
                }else{
                    $link = 'http://' . $domain . '/ml_' . $link;
                }
                $input->setAttribute( 'value', $link );

                // Create the regenerate button
                $regenButton = $doc->createElement('button', 'Regenerate');
                $regenButton->setAttribute('type', 'button');
                $regenButton->setAttribute('class', 'button button-secondary u-mt10');
                $regenButton->setAttribute('id', 'v-magiclink-regenerate');
                $regenButton->setAttribute('onclick', 'regenerateMagicLink()');

                // Append label, input and regenerate button to the inner div
                $innerDiv->appendChild($label);
                $innerDiv->appendChild($input);
                $innerDiv->appendChild($regenButton);

                // Append the inner div to the container div
                $containerDiv->appendChild($innerDiv);

                // Create the small text
                $smallText = $doc->createElement('small', 'Note: click field to copy to clipboard. Append ?redirect=/page to redirect to a specific page.');

                // Append the small text to the container div
                $containerDiv->appendChild($smallText);

                // Append checkbox div and container div to the parent div
                $parentDiv->appendChild($checkboxDiv);
                $parentDiv->appendChild($containerDiv);

                // Insert the parent div into the DOM as the previous sibling
                $checkboxNode->parentNode->insertBefore($parentDiv, $checkboxNode);

                // Locate the closing body tag and insert the script before it
                $bodyNode = $xpath->query('//body')->item(0);
                if ($bodyNode) {
                    $script = $doc->createElement('script', '
                        function regenerateMagicLink() {
                            let dialog = document.getElementById("v-magiclink-confirm");
                            if (!dialog) {
                                dialog = document.createElement("dialog");
                                dialog.id = "v-magiclink-confirm";
                                dialog.className = "modal";
                                dialog.innerHTML =
                                    "<h2 class=\"modal-title\">Regenerate Magic Link</h2>" +
                                    "<p class=\"modal-message\">Regenerating a new unique magic link will lock out users with prior links. Click OK to regenerate. Press save for changes to take effect.</p>" +
                                    "<div class=\"modal-options\">" +
                                    "<button type=\"button\" class=\"button\" id=\"v-magiclink-confirm-ok\">OK</button>" +
                                    "<button type=\"button\" class=\"button button-secondary u-ml5\" id=\"v-magiclink-confirm-cancel\">Cancel</button>" +
                                    "</div>";
                                document.body.appendChild(dialog);
                                dialog.querySelector("#v-magiclink-confirm-cancel").addEventListener("click", function() { dialog.close(); });
                                dialog.querySelector("#v-magiclink-confirm-ok").addEventListener("click", function() { dialog.close(); regenerateMagicLinkNow(); });
                            }
                            dialog.showModal();
                        }

                        function regenerateMagicLinkNow() {
                            const input = document.getElementById("v-magiclink-url");
                            if (!input) { return; }
                            const chars = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
                            const bytes = new Uint32Array(7);
                            crypto.getRandomValues(bytes);
                            let token = "";
                            for (let i = 0; i < 7; i++) { token += chars[bytes[i] % chars.length]; }
                            if (/\/ml_[^\/?]+/.test(input.value)) {
                                input.value = input.value.replace(/\/ml_[^\/?]+/, "/ml_" + token);
                            } else {
                                input.value = input.value.replace(/\/?$/, "") + "/ml_" + token;
                            }
                        }

                        function copyToClipboard(element) {
                            navigator.clipboard.writeText(element.value).then(function() {
                                alert("Copied to clipboard: " + element.value);
                            }).catch(function(error) {
                                console.error("Clipboard copy failed:", error);
                            });
                        }

                        document.addEventListener("DOMContentLoaded", function() {
                            const sslCheckbox = document.getElementById("v_ssl");
                            const magicLinkInput = document.getElementById("v-magiclink-url");
                            if (!sslCheckbox || !magicLinkInput) { return; }
                            const updateMagicLinkProtocol = () => {
                                if (sslCheckbox.checked) {
                                    magicLinkInput.value = magicLinkInput.value.replace(/^http:/, "https:");
                                } else {
                                    magicLinkInput.value = magicLinkInput.value.replace(/^https:/, "http:");
                                }
                            };
                            sslCheckbox.addEventListener("change", updateMagicLinkProtocol);
                            updateMagicLinkProtocol(); // Initial check on page load
                        });
                    ');
                    $bodyNode->appendChild($script);
                }
            }

            return $xpath;
        }

        /**
         * Modify open website link to use magiclink
         *
         * Matches on the href only, so it does not depend on how the link's
         * attributes are laid out or formatted by the template.
         */
        public function hcpp_list_web_html( $html ) {
            global $hcpp;

            // Get the active user
            $user = $_SESSION["user"];
            if ($_SESSION["look"] != "") {
                $user = $_SESSION["look"];
            }
            $links = $hcpp->run( "v-invoke-plugin magiclink_get $user json" );
            if ( ! is_array( $links ) ) {
                return $html;
            }

            // Cycle through the links object
            foreach ( $links as $domain => $link ) {
                $link = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $link );
                if ( $link == '' ) continue;
                $pattern = '~href="(https?://)' . preg_quote( $domain, '~' ) . '/"~i';
                $html = preg_replace( $pattern, 'href="$1' . $domain . '/ml_' . $link . '"', $html );
            }
            return $html;
        }

        /**
         * Save the Magic Link URL to a file
         */
        public function hcpp_ob_started( $args ) {
            global $hcpp;
            if ( ! isset( $_REQUEST['save'] ) ||  !isset( $_REQUEST['v-magiclink-url'] ) ) return $args;
            if ( $_REQUEST['save'] != 'save' ) return $args;

            // Access session variables
            if (session_status() == PHP_SESSION_NONE) {
                session_start();
            }

            // Validate token
            if ( !isset($_SESSION['token']) || $_SESSION['token'] !== $_REQUEST['token'] ) return $args;

            // Get user and domain
            $user = $_SESSION["user"];
            if ($_SESSION["look"] != "") {
                $user = $_SESSION["look"];
            }
            $domain = $_REQUEST['v_domain'];
            $domain = filter_var($domain, FILTER_SANITIZE_URL);

            $enforced = $this->is_enforced( $user );
            if ( $enforced || ( isset( $_REQUEST['v-magiclink-checkbox'] ) && $_REQUEST['v-magiclink-checkbox'] == 'on' ) ) {
                $link = $_REQUEST['v-magiclink-url'];
                $link = filter_var($link, FILTER_SANITIZE_URL);
                $link = $hcpp->getRightMost( $link, '/ml_' );
                $hcpp->run( "v-invoke-plugin magiclink_update $user $domain $link" );
            } else {
                $hcpp->run( "v-invoke-plugin magiclink_disable $user $domain" );
            }
            return $args;
        }

        /**
         * Test the nginx configuration, restore the given backups and keep the
         * previous configuration running when the test fails.
         *
         * @param array $backup Map of file path => previous content (null when absent)
         * @return bool True when nginx accepted the new configuration and was reloaded
         */
        public function reload_nginx( $backup = [] ) {
            global $hcpp;
            exec( '/usr/sbin/nginx -t 2>&1', $output, $return_var );
            if ( $return_var !== 0 ) {
                $hcpp->log( "Magic Link: nginx configuration test failed, restoring previous files:\n" . implode( "\n", $output ) );
                foreach ( $backup as $path => $content ) {
                    if ( $content === null ) {
                        if ( file_exists( $path ) ) unlink( $path );
                    }else{
                        file_put_contents( $path, $content );
                    }
                }
                return false;
            }
            $cmd = '/usr/bin/systemctl reload nginx';
            $cmd = $hcpp->do_action( 'magiclink_restart_proxy', $cmd );
            $hcpp->log( shell_exec( $cmd ) );
            return true;
        }

        /**
         * Build the nginx include file content for a domain
         *
         * Returns an empty string when the domain has no magic link, meaning
         * the gate include files should be removed.
         */
        public function get_magiclink_conf( $username, $domain ) {
            $magiclink_file = "{$this->magiclink_folder}/{$username}_{$domain}";
            if ( ! file_exists( $magiclink_file ) ) return '';
            $link = trim( file_get_contents( $magiclink_file ) );
            if ( $link == '' ) return '';
            $token = 'ml_' . $link;

            // Whitelist the server's own addresses so loopback requests (WP-Cron,
            // health checks, the panel itself) keep working while the site is private
            $addrs = [ '127.0.0.1', '::1' ];
            $conf_folder = "/home/{$username}/conf/web/{$domain}";
            foreach ( [ 'nginx.conf', 'nginx.ssl.conf' ] as $conf_file ) {
                if ( ! file_exists( "$conf_folder/$conf_file" ) ) continue;
                if ( preg_match_all( '/^\s*listen\s+([0-9a-fA-F:.]+):\d+/m', file_get_contents( "$conf_folder/$conf_file" ), $matches ) ) {
                    foreach ( $matches[1] as $ip ) {
                        $addrs[] = $ip;
                    }
                }
            }
            $addrs = array_unique( $addrs );

            $conf = "# begin magiclink - generated file, rewritten whenever the magic link changes\n";
            $conf .= "set \$magiclink_ok 0;\n";
            foreach ( $addrs as $ip ) {
                $conf .= 'if ($remote_addr = "' . $ip . '") { set $magiclink_ok 1; }' . "\n";
            }
            $conf .= 'if ($http_cookie ~* "' . $token . '") { set $magiclink_ok 1; }' . "\n";
            $conf .= 'if ($request_uri ~ "^/' . $token . '(\?|$)") { set $magiclink_ok 1; }' . "\n";
            $conf .= "if (\$magiclink_ok = 0) { return 404; }\n";
            $conf .= "\n";
            $conf .= 'location = /' . $token . " {\n";
            $conf .= '    add_header Set-Cookie "' . $token . '=1; Path=/; Domain=' . $domain . '; HttpOnly; SameSite=Lax";' . "\n";
            $conf .= "    # only allow relative redirects, never off site\n";
            $conf .= "    if (\$arg_redirect ~ \"^/\") { return 302 \$arg_redirect; }\n";
            $conf .= "    return 302 /;\n";
            $conf .= "}\n";
            $conf .= "# end magiclink\n";
            return $conf;
        }

        /**
         * Remove nginx edits left behind by earlier versions of this plugin
         *
         * Earlier versions wrapped proxy_pass lines in the domain's own
         * nginx.conf / nginx.ssl.conf. Those blocks break the nginx configuration
         * on current Hestia templates and must be unwrapped.
         */
        public function strip_legacy_edits( $conf_folder ) {
            global $hcpp;
            foreach ( [ 'nginx.conf', 'nginx.ssl.conf', 'nginx.conf_nodeapp', 'nginx.ssl.conf_nodeapp' ] as $conf_file ) {
                $path = "$conf_folder/$conf_file";
                if ( ! file_exists( $path ) ) continue;
                $content = file_get_contents( $path );
                if ( strpos( $content, '# begin magiclink required' ) === false ) continue;

                $new_lines = [];
                $in_block = false;
                foreach ( explode( "\n", $content ) as $line ) {
                    if ( strpos( $line, '# begin magiclink required' ) !== false ) {
                        $in_block = true;
                        continue;
                    }
                    if ( strpos( $line, '# end magiclink required' ) !== false ) {
                        $in_block = false;
                        continue;
                    }
                    if ( $in_block ) {
                        // Restore the wrapped proxy_pass line
                        if ( strpos( $line, 'proxy_pass' ) !== false ) {
                            $new_lines[] = $line;
                        }
                        continue;
                    }
                    $new_lines[] = $line;
                }
                file_put_contents( $path, implode( "\n", $new_lines ) );
                $hcpp->log( "Magic Link: removed legacy edits from $path" );
            }
        }

        /**
         * Write (or remove) the plugin owned nginx include files for a domain
         *
         * @param array $backup Collects the previous file contents for rollback
         * @return bool True when any file changed
         */
        public function write_magiclink_conf( $username, $domain, &$backup ) {
            global $hcpp;
            $conf_folder = "/home/{$username}/conf/web/{$domain}";
            if ( ! is_dir( $conf_folder ) ) return false;

            $conf = $this->get_magiclink_conf( $username, $domain );
            $changed = false;
            $files = [
                'nginx.conf_magiclink' => 'nginx.conf',
                'nginx.ssl.conf_magiclink' => 'nginx.ssl.conf'
            ];
            foreach ( $files as $file => $conf_file ) {
                $path = "$conf_folder/$file";
                $main = "$conf_folder/$conf_file";
                $backup[$path] = file_exists( $path ) ? file_get_contents( $path ) : null;

                if ( $conf == '' ) {
                    if ( file_exists( $path ) ) {
                        unlink( $path );
                        $changed = true;
                    }
                    continue;
                }

                // The template has to pull in nginx.conf_* / nginx.ssl.conf_* for the
                // include to have any effect; warn instead of silently doing nothing
                $glob = str_replace( 'magiclink', '*', $file );
                if ( ! file_exists( $main ) || strpos( file_get_contents( $main ), $glob ) === false ) {
                    $hcpp->log( "Magic Link: $main does not include $glob, skipping $domain" );
                    unset( $backup[$path] );
                    continue;
                }

                file_put_contents( $path, $conf );
                chmod( $path, 0644 );
                chown( $path, 'root' );
                chgrp( $path, 'root' );
                $changed = true;
            }
            return $changed;
        }

        /**
         * Process protected commands
         */
        public function hcpp_invoke_plugin( $args ) {
            global $hcpp;

            // Update magiclink file
            if ( $args[0] == 'magiclink_update' ) {
                if ( isset( $args[1] ) ) {
                    $username = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[1] ); // Sanitized username
                }
                if ( isset( $args[2] ) ) {
                    $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[2] ); // Allow periods in domain
                }
                $magiclink = null;
                if ( isset( $args[3] ) ) {
                    $magiclink = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[3] ); // Sanitized magiclink
                }

                if ( ! isset( $username ) || ! isset( $domain ) || $username == '' || $domain == '' ) {
                    return $args;
                }

                if ( !file_exists( $this->magiclink_folder ) ) {
                    mkdir( $this->magiclink_folder, 0700, true );
                }
                $magiclink_file = "{$this->magiclink_folder}/{$username}_{$domain}";
                $disabled_file = "{$this->magiclink_folder}/disabled/{$username}_{$domain}";
                if ( $magiclink === null || $magiclink == '' ) {
                    if ( file_exists( $magiclink_file ) ) {
                        unlink( $magiclink_file );
                    }
                }else{
                    file_put_contents( $magiclink_file, $magiclink );
                    chown( $magiclink_file, 'root' );
                    chgrp( $magiclink_file, 'root' );
                    chmod( $magiclink_file, 0600 );
                    if ( file_exists( $disabled_file ) ) {
                        unlink( $disabled_file );
                    }
                }
                $this->queue_magiclink_edits( $username, $domain );
            }

            // Explicitly turn Magic Link off for a domain (remembers the off choice for the checkbox)
            if ( $args[0] == 'magiclink_disable' ) {
                $username = isset( $args[1] ) ? preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[1] ) : '';
                $domain = isset( $args[2] ) ? preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[2] ) : '';
                if ( $username == '' || $domain == '' ) {
                    return $args;
                }
                if ( ! file_exists( $this->magiclink_folder ) ) {
                    mkdir( $this->magiclink_folder, 0700, true );
                }
                $magiclink_file = "{$this->magiclink_folder}/{$username}_{$domain}";
                if ( file_exists( $magiclink_file ) ) {
                    unlink( $magiclink_file );
                }
                $disabled_dir = "{$this->magiclink_folder}/disabled";
                if ( ! file_exists( $disabled_dir ) ) {
                    mkdir( $disabled_dir, 0700, true );
                }
                $disabled_file = "$disabled_dir/{$username}_{$domain}";
                file_put_contents( $disabled_file, '' );
                chown( $disabled_file, 'root' );
                chgrp( $disabled_file, 'root' );
                chmod( $disabled_file, 0600 );
                $this->queue_magiclink_edits( $username, $domain );
            }

            // Return whether Magic Link is enabled for a domain (default true; false when explicitly disabled)
            if ( $args[0] == 'magiclink_domain_state' ) {
                $username = isset( $args[1] ) ? preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[1] ) : '';
                $domain = isset( $args[2] ) ? preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[2] ) : '';
                if ( $username == '' || $domain == '' ) {
                    echo json_encode( [ 'enabled' => true ] );
                    return $args;
                }
                $disabled = "{$this->magiclink_folder}/disabled/{$username}_{$domain}";
                $token = "{$this->magiclink_folder}/{$username}_{$domain}";
                echo json_encode( [
                    'enabled' => ! file_exists( $disabled ),
                    'disabled' => file_exists( $disabled ),
                    'has_link' => file_exists( $token ),
                ] );
                return $args;
            }

            // Read user enforcement from the user's HestiaCP package (default enforced)
            if ( $args[0] == 'magiclink_user_state' ) {
                $user = isset( $args[1] ) ? preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[1] ) : '';
                if ( $user == '' || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,28}[A-Za-z0-9]$/', $user ) ) {
                    echo json_encode( [ 'ok' => false, 'exists' => false, 'enforce' => true ] );
                    return $args;
                }
                $info = json_decode( trim( (string) shell_exec( '/usr/local/hestia/bin/v-list-user ' . escapeshellarg( $user ) . ' json 2>/dev/null' ) ), true );
                $exists = is_array( $info ) && isset( $info[ $user ] );
                $package = $exists ? (string) ( $info[ $user ]['PACKAGE'] ?? '' ) : '';
                $enforce = $exists && $this->package_enforced( $package );
                echo json_encode( [ 'ok' => true, 'user' => $user, 'exists' => $exists, 'package' => $package, 'enforce' => $enforce ] );
                return $args;
            }

            // Set the package's MAGICLINK_ENFORCE value
            if ( $args[0] == 'magiclink_package_set' ) {
                $package = isset( $args[1] ) ? trim( (string) $args[1] ) : '';
                $value = isset( $args[2] ) ? strtolower( trim( (string) $args[2] ) ) : '';
                if ( ! self::valid_package_name( $package ) ) {
                    echo json_encode( [ 'ok' => false ] );
                    return $args;
                }
                $enable = ! in_array( $value, [ 'no', '0', 'false', 'off' ], true );
                echo json_encode( [ 'ok' => $this->set_package_enforced( $package, $enable ) ] );
                return $args;
            }

            // Return magiclink file
            if ( $args[0] == 'magiclink_get' ) {
                if ( isset( $args[1] ) ) {
                    $username = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[1] ); // Sanitized username
                }
                if ( ! isset( $username ) ) {
                    return $args;
                }
                if ( isset( $args[2] ) ) {
                    $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[2] ); // Allow periods in domain
                }

                if ( !file_exists( $this->magiclink_folder ) ) {
                    mkdir( $this->magiclink_folder, 0700, true );
                }

                if ( isset( $domain ) && $domain != 'json' ) {

                    // Return specific domain magiclink
                    $magiclink_file = "{$this->magiclink_folder}/{$username}_{$domain}";
                    if ( file_exists( $magiclink_file ) ) {
                        echo file_get_contents( $magiclink_file );
                    } else {
                        echo "";
                    }
                }else{

                    // Return all magiclinks for the given user as json array
                    $magiclink_files = glob( "{$this->magiclink_folder}/{$username}_*" );
                    $magiclinks = [];
                    foreach ( $magiclink_files as $file ) {
                        $filename = basename( $file );
                        $domain = preg_replace( "/^{$username}_/", "", $filename );
                        $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $domain ); // Allow periods in domain
                        if ( file_exists( $file ) ) {
                            $magiclinks[$domain] = file_get_contents( $file );
                        }
                    }
                    echo json_encode($magiclinks, JSON_PRETTY_PRINT);
                }
            }

            // Process magiclink edits and reload nginx
            if ( $args[0] == 'magiclink_debounce' ) {
                if ( ! file_exists( $this->queue_file ) ) {
                    return $args;
                }
                $lines = file( $this->queue_file );
                unlink( $this->queue_file );

                $seen = [];
                $backup = [];
                $changed = false;
                foreach( $lines as $line ) {
                    $line = preg_split( '/\s+/', trim( $line ) );
                    if ( count( $line ) < 2 ) continue;
                    $user = preg_replace( "/[^a-zA-Z0-9-_]+/", "", trim( $line[0] ) );
                    $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", trim( $line[1] ) );
                    if ( $user == '' || $domain == '' ) continue;
                    if ( isset( $seen["$user $domain"] ) ) continue;
                    $seen["$user $domain"] = true;

                    $conf_folder = "/home/$user/conf/web/$domain";
                    if ( ! is_dir( $conf_folder ) ) continue;

                    // Clean up edits from earlier plugin versions, then write our includes
                    $this->strip_legacy_edits( $conf_folder );
                    if ( $this->write_magiclink_conf( $user, $domain, $backup ) ) {
                        $changed = true;
                    }
                }

                if ( $changed ) {
                    $this->reload_nginx( $backup );
                }
            }
            return $args;
        }

        /**
         * Queue the magiclink edits
         */
        public function queue_magiclink_edits( $username, $domain ) {
            $entry = "$username $domain\n";
            $content = file_exists( $this->queue_file ) ? file_get_contents( $this->queue_file ) : '';
            if ( strpos( $content, "$username $domain" ) === false ) {
                file_put_contents( $this->queue_file, $entry, FILE_APPEND );
            }
        }

        /**
         * Rewrite the magiclink nginx includes on the web domain too
         *
         * Hestia rebuilds (and wipes) the domain's conf folder on certificate
         * renewals, template changes and IP changes, so the include files have to
         * be re-applied after the command finished (v_rebuild_web_domain_output).
         */
        public function v_rebuild_web_domain( $args ) {
            $username = preg_replace( "/[^a-zA-Z0-9-_]+/", "", $args[0] ); // Sanitized username
            $domain = preg_replace( "/[^a-zA-Z0-9-_.]+/", "", $args[1] ); // Allow periods in domain
            if ( $username != '' && $domain != '' ) {
                $this->queue_magiclink_edits( $username, $domain );
                $this->pending_rebuild = true;
            }
            return $args;
        }

        /**
         * After a domain rebuild, apply the queued magiclink edits
         */
        public function v_rebuild_web_domain_output( $output ) {
            if ( $this->pending_rebuild ) {
                $this->pending_rebuild = false;
                $this->start_debounce();
            }
            return $output;
        }

        /**
         * Spawn the debounce script, which applies queued edits and reloads nginx
         */
        public function start_debounce() {
            global $hcpp;
            if ( ! file_exists( $this->queue_file ) ) return;
            $cmd = "nohup " . __DIR__ . "/magiclink_debounce.sh > /dev/null 2>&1 &";
            $hcpp->log( $cmd );
            $hcpp->log( shell_exec( $cmd ) );
        }

        /**
         * Debounce requests for magiclink edits and reloading nginx
         */
        public function v_restart_web( $args ) {
            $this->start_debounce();
            return $args;
        }
        public function v_restart_proxy( $args ) {
            $this->start_debounce();
            return $args;
        }
    }
    global $hcpp;
    $hcpp->register_plugin( MagicLink::class );
}

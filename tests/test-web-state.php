<?php
/**
 * Offline tests for MagicLink's explicit per-domain off state and edit-web checkbox rendering.
 * Run with: php tests/test-web-state.php
 */
if ( session_status() === PHP_SESSION_NONE ) {
    session_start();
}
set_error_handler( function( $errno, $errstr ) {
    if ( strpos( $errstr, 'chown():' ) !== false || strpos( $errstr, 'chgrp():' ) !== false ) return true;
    return false;
} );
$fails = 0;
$count = 0;
function check( $cond, $label ) {
    global $fails, $count;
    $count++;
    if ( $cond ) {
        echo "ok   - $label\n";
    } else {
        $fails++;
        echo "FAIL - $label\n";
    }
}

class HCPP_Hooks {}
class HCPP {
    public $plugins = [];
    public $runs = [];
    public function register_plugin( $class ) { $this->plugins[] = new $class(); }
    public function run( $cmd ) { $this->runs[] = $cmd; return ''; }
    public function log( $m ) {}
    public function do_action( $tag, $arg = '' ) { return $arg; }
    public function random_chars( $n ) { return 'ABCDEFG'; }
    public function getRightMost( $value, $delimiter ) {
        $parts = explode( $delimiter, $value );
        return end( $parts );
    }
}
$hcpp = new HCPP();
require_once __DIR__ . '/../magiclink.php';

class StateMagicLink extends MagicLink {
    public $state = [ 'enforce' => false ];
    public $domain_enabled = true;
    public function get_user_state( $user ) { return $this->state; }
    public function invoke( $cmd, $args = [] ) {
        if ( $cmd === 'magiclink_domain_state' ) {
            return [ 'enabled' => $this->domain_enabled ];
        }
        return [ 'ok' => true ];
    }
}

$scratch = sys_get_temp_dir() . '/magiclink-state-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $scratch, 0700 );
register_shutdown_function( function() use ( $scratch ) {
    exec( 'rm -rf ' . escapeshellarg( $scratch ) );
} );

$ml = new StateMagicLink();
$ml->magiclink_folder = "$scratch/magiclink";
$ml->queue_file = "$scratch/queue";

// Root state / disable / update / delete
ob_start();
$ml->hcpp_invoke_plugin( [ 'magiclink_domain_state', 'testuser', 'example.test' ] );
$json = json_decode( ob_get_clean(), true );
check( is_array( $json ) && $json['enabled'] === true && $json['disabled'] === false, 'new domain defaults enabled' );

$ml->hcpp_invoke_plugin( [ 'magiclink_disable', 'testuser', 'example.test' ] );
$disabled = $ml->magiclink_folder . '/disabled/testuser_example.test';
$token = $ml->magiclink_folder . '/testuser_example.test';
check( is_file( $disabled ) && ! is_file( $token ), 'magiclink_disable records off marker and removes token' );
ob_start();
$ml->hcpp_invoke_plugin( [ 'magiclink_domain_state', 'testuser', 'example.test' ] );
$json = json_decode( ob_get_clean(), true );
check( is_array( $json ) && $json['enabled'] === false && $json['disabled'] === true, 'disabled domain reads back off' );
check( strpos( file_get_contents( $ml->queue_file ), 'testuser example.test' ) !== false, 'disable queues nginx include rewrite' );

$ml->hcpp_invoke_plugin( [ 'magiclink_update', 'testuser', 'example.test', 'tok1234' ] );
check( is_file( $token ) && trim( file_get_contents( $token ) ) === 'tok1234' && ! is_file( $disabled ), 'magiclink_update enables domain and clears off marker' );
ob_start();
$ml->hcpp_invoke_plugin( [ 'magiclink_domain_state', 'testuser', 'example.test' ] );
$json = json_decode( ob_get_clean(), true );
check( is_array( $json ) && $json['enabled'] === true && $json['has_link'] === true, 'enabled domain reads back on' );

$ml->hcpp_invoke_plugin( [ 'magiclink_disable', 'testuser', 'example.test' ] );
$ml->v_delete_web_domain( [ 'testuser', 'example.test' ] );
check( ! is_file( $token ) && ! is_file( $disabled ), 'deleting a domain removes token and off marker' );

// Edit Web Domain rendering: off marker renders unchecked and collapses URL field
function render_edit_web( $ml ) {
    $dom = new DOMDocument();
    libxml_use_internal_errors( true );
    $dom->loadHTML( '<html><body><form><div class="form-check u-mb10"><input type="checkbox" id="v-redirect-checkbox"></div></form></body></html>' );
    libxml_clear_errors();
    $_SESSION['user'] = 'testuser';
    $_SESSION['look'] = '';
    $_GET['domain'] = 'example.test';
    $ml->hcpp_edit_web_xpath( new DOMXPath( $dom ) );
    return $dom->saveHTML();
}

$ml->state = [ 'enforce' => false ];
$ml->domain_enabled = false;
$out = render_edit_web( $ml );
check( preg_match( '/<input[^>]*id="v-magiclink-checkbox"[^>]*>/', $out, $m ) === 1 && strpos( $m[0], 'checked' ) === false,
    'disabled domain renders magic link checkbox unchecked' );
check( strpos( $out, 'magicLinkEnabled: false' ) !== false, 'disabled domain renders x-data false' );

$ml->domain_enabled = true;
$out = render_edit_web( $ml );
check( preg_match( '/<input[^>]*id="v-magiclink-checkbox"[^>]*>/', $out, $m ) === 1 && strpos( $m[0], 'checked' ) !== false,
    'enabled domain renders magic link checkbox checked' );
check( strpos( $out, 'magicLinkEnabled: true' ) !== false, 'enabled domain renders x-data true' );

$ml->state = [ 'enforce' => true ];
$ml->domain_enabled = false;
$out = render_edit_web( $ml );
check( preg_match( '/<input[^>]*id="v-magiclink-checkbox"[^>]*>/', $out, $m ) === 1 && strpos( $m[0], 'checked' ) !== false && strpos( $m[0], 'disabled' ) !== false,
    'package enforcement forces checkbox checked and disabled even if domain was off' );
check( strpos( $out, 'magicLinkEnabled: true' ) !== false, 'package enforcement renders x-data true' );

// Save handler: unticking calls disable; enforced package ignores unticked checkbox
$ml->state = [ 'enforce' => false ];
$_SESSION['user'] = 'testuser';
$_SESSION['look'] = '';
$_SESSION['token'] = 'tok';
$hcpp->runs = [];
$_REQUEST = [
    'save' => 'save',
    'token' => 'tok',
    'v_domain' => 'example.test',
    'v-magiclink-url' => 'https://example.test/ml_ABCDEFG',
];
$ml->hcpp_ob_started( [] );
check( in_array( 'v-invoke-plugin magiclink_disable testuser example.test', $hcpp->runs, true ),
    'saving with checkbox unticked calls magiclink_disable' );

$ml->state = [ 'enforce' => true ];
$hcpp->runs = [];
$ml->hcpp_ob_started( [] );
check( in_array( 'v-invoke-plugin magiclink_update testuser example.test ABCDEFG', $hcpp->runs, true ),
    'saving for an enforced package always enables magic link even if checkbox unticked' );

echo "\n$count checks, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );

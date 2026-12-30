<?php
/**
 * Offline tests for package-based MagicLink enforcement; run with:
 *   php tests/test-package.php
 */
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
    public function register_plugin( $class ) { $this->plugins[] = new $class(); }
    public function run( $cmd ) { return ''; }
    public function log( $m ) {}
    public function do_action( $tag, $arg = '' ) { return $arg; }
}
$hcpp = new HCPP();
require_once __DIR__ . '/../magiclink.php';

class TestMagicLink extends MagicLink {
    public $dir;
    public $root = true;
    public $invoked = [];
    public $state = null;
    public function __construct( $dir ) { $this->dir = $dir; }
    protected function packages_dir() { return $this->dir; }
    protected function is_root() { return $this->root; }
    public function get_user_state( $user ) { return $this->state; }
    public function set_enforced( $package, $enable ) { return $this->set_package_enforced( $package, $enable ); }
    public function invoke( $cmd, $args = [] ) {
        $this->invoked[] = trim( $cmd . ' ' . implode( ' ', $args ) );
        return [ 'ok' => true ];
    }
}

$scratch = sys_get_temp_dir() . '/magiclink-package-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $scratch, 0700 );
register_shutdown_function( function() use ( $scratch ) {
    exec( 'rm -rf ' . escapeshellarg( $scratch ) );
} );

$ml = new TestMagicLink( $scratch );
file_put_contents( $scratch . '/alpha.pkg', "WEB_TEMPLATE='default'\nWEB_ALIASES='5'\n" );
file_put_contents( $scratch . '/beta.pkg', "WEB_TEMPLATE='default'\nMAGICLINK_ENFORCE='no'\n" );
chmod( $scratch . '/alpha.pkg', 0644 );

// Package value handling
check( $ml->package_enforced( 'alpha' ) === true, 'missing key defaults to enforced' );
check( $ml->package_enforced( 'no-such-package' ) === true, 'missing package defaults to enforced' );
check( $ml->package_enforced( '../etc' ) === true, 'invalid package name is not read from disk' );
check( $ml->package_enforced( 'beta' ) === false, 'explicit no reads back as off' );
check( $ml->set_enforced( 'alpha', false ) === true, 'write MAGICLINK_ENFORCE=no' );
check( strpos( file_get_contents( $scratch . '/alpha.pkg' ), "MAGICLINK_ENFORCE='no'\n" ) !== false
    && strpos( file_get_contents( $scratch . '/alpha.pkg' ), "WEB_TEMPLATE='default'\n" ) !== false, 'write keeps other package lines' );
check( ( fileperms( $scratch . '/alpha.pkg' ) & 0777 ) === 0644, 'package file mode preserved' );
check( glob( $scratch . '/*.tmp.*' ) === [], 'no temp file left behind' );
check( $ml->set_enforced( 'alpha', true ) === true && $ml->package_enforced( 'alpha' ) === true, 'write yes reads back as on' );
check( substr_count( file_get_contents( $scratch . '/alpha.pkg' ), 'MAGICLINK_ENFORCE=' ) === 1, 'replaces the key instead of duplicating it' );

// Hestia's v-add-user-package rewrites .pkg from its fixed fields (dropping our key); the hooks restore it.
$ml->set_enforced( 'alpha', false );
$ml->v_add_user_package( [ '/tmp/hst_x', 'alpha', 'yes' ] );
file_put_contents( $scratch . '/alpha.pkg', "WEB_TEMPLATE='default'\n" ); // emulate Hestia's rewrite
$ml->v_add_user_package_output( '' );
check( strpos( file_get_contents( $scratch . '/alpha.pkg' ), "MAGICLINK_ENFORCE='no'\n" ) !== false,
    'rewrite of an existing package preserves its enforcement setting' );
$ml->v_add_user_package( [ '/tmp/hst_y', 'fresh', '' ] );
file_put_contents( $scratch . '/fresh.pkg', "WEB_TEMPLATE='default'\n" );
$ml->v_add_user_package_output( '' );
check( strpos( file_get_contents( $scratch . '/fresh.pkg' ), "MAGICLINK_ENFORCE='yes'\n" ) !== false,
    'new package defaults to enforcement on' );

// User enforcement follows the package state returned by the root side
$ml->state = [ 'enforce' => false ];
check( $ml->is_enforced( 'someone' ) === false, 'is_enforced false when user package is off' );
$ml->state = [ 'enforce' => true ];
check( $ml->is_enforced( 'someone' ) === true, 'is_enforced true when user package is on' );
$ml->state = null;
check( $ml->is_enforced( 'someone' ) === true, 'is_enforced fails closed when root state is unavailable' );

// XPath: checkbox inside Web section, below WebScale's checkbox, checked by default
$ml->set_enforced( 'alpha', true );
$html = '<html><body><form><details class="collapse" id="web-options"><summary>WEB</summary>'
    . '<div class="collapse-content"><div class="form-check u-mb10" id="webscale-package-enforce">'
    . '<input type="checkbox" id="webscale_package_enforce" name="webscale_package_enforce">'
    . '<label for="webscale_package_enforce">Enforce WebScale domain user</label>'
    . '</div></div></details></form></body></html>';
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html );
libxml_clear_errors();
$_SESSION = [ 'user' => 'admin', 'userContext' => 'admin', 'token' => 'tok' ];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/edit/package/?package=alpha';
$_GET = [ 'package' => 'alpha' ];
$_POST = [];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
$x = new DOMXPath( $dom );
$out = $dom->saveHTML();
$wsDiv = $x->query( "//div[@id='webscale-package-enforce']" )->item( 0 );
$mlDiv = $x->query( "//div[@id='magiclink-package-enforce']" )->item( 0 );
$mlInput = $x->query( "//input[@id='magiclink_package_enforce']" )->item( 0 );
$web = $x->query( "//details[@id='web-options']" )->item( 0 );
check( $mlInput !== null && $mlInput->hasAttribute( 'checked' ), 'Edit Package: checked by default' );
check( $mlDiv !== null && $web !== null && $web->contains( $mlDiv ), 'Edit Package: checkbox is inside the Web section' );
check( $mlDiv !== null && $wsDiv !== null && $mlDiv->previousSibling === $wsDiv, 'Edit Package: inserted immediately below WebScale checkbox' );
check( preg_match( '/<label for="magiclink_package_enforce">Enforce secret Magic Link<\/label>/', $out ) === 1, 'caption is exact' );
check( strpos( $out, 'name="magiclink_package_enforce_present"' ) !== false, 'hidden presence marker included' );

// Edit package setting off renders unchecked
$ml->set_enforced( 'beta', false );
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html );
libxml_clear_errors();
$_GET = [ 'package' => 'beta' ];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
check( preg_match( '/id="magiclink_package_enforce"[^>]*>/', $dom->saveHTML(), $m ) === 1 && strpos( $m[0], 'checked' ) === false,
    'Edit Package: off setting rendered unchecked' );

// Without WebScale, fall back to appending inside the Web section
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( '<html><body><details class="collapse" id="web-options"><div class="collapse-content"><div>Web</div></div></details></body></html>' );
libxml_clear_errors();
$_GET = [ 'package' => 'alpha' ];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
$x = new DOMXPath( $dom );
check( $x->query( "//details[@id='web-options']//input[@id='magiclink_package_enforce']" )->length === 1, 'appends inside Web section when WebScale checkbox is absent' );

// Non-package pages are untouched
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html );
libxml_clear_errors();
$_SERVER['REQUEST_URI'] = '/list/web/';
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
check( ( new DOMXPath( $dom ) )->query( "//input[@id='magiclink_package_enforce']" )->length === 0, 'non-package page is untouched' );

// Successful Edit Package POST: root setter receives unchecked value
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html . '<div class="inline-alert-success">Changes have been saved.</div>' );
libxml_clear_errors();
$ml->set_enforced( 'alpha', true );
$ml->invoked = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/edit/package/?package=alpha';
$_GET = [ 'package' => 'alpha' ];
$_POST = [ 'token' => 'tok', 'v_package_new' => 'alpha', 'magiclink_package_enforce_present' => '1' ];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
check( $ml->invoked === [ 'magiclink_package_set alpha no' ], 'Edit Package save posts unchecked value to root setter' );
check( preg_match( '/id="magiclink_package_enforce"[^>]*>/', $dom->saveHTML(), $m ) === 1 && strpos( $m[0], 'checked' ) === false,
    'Edit Package save renders posted unchecked state' );

// Successful Add Package POST: checked by default on the fresh form, but posted unchecked value still saved
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html . '<div class="inline-alert-success">Changes have been saved.</div>' );
libxml_clear_errors();
$ml->invoked = [];
$_SERVER['REQUEST_URI'] = '/add/package/';
$_GET = [];
$_POST = [ 'token' => 'tok', 'v_package' => 'fresh2', 'magiclink_package_enforce_present' => '1' ];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
check( $ml->invoked === [ 'magiclink_package_set fresh2 no' ], 'Add Package save posts unchecked value to root setter' );
check( preg_match( '/id="magiclink_package_enforce"[^>]*>/', $dom->saveHTML(), $m ) === 1 && strpos( $m[0], 'checked' ) !== false,
    'Add Package success renders fresh form with default checked' );

// Failed/unsaved POST: no root call
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( $html );
libxml_clear_errors();
$ml->invoked = [];
$_SERVER['REQUEST_URI'] = '/edit/package/?package=alpha';
$_GET = [ 'package' => 'alpha' ];
$ml->hcpp_all_xpath( new DOMXPath( $dom ) );
check( $ml->invoked === [], 'unsaved Edit Package POST does not change the package' );

// Root command magiclink_package_set
ob_start();
$ml->hcpp_invoke_plugin( [ 'magiclink_package_set', 'alpha', 'no' ] );
$json = json_decode( ob_get_clean(), true );
check( is_array( $json ) && ! empty( $json['ok'] ) && $ml->package_enforced( 'alpha' ) === false, 'root magiclink_package_set persists no' );

echo "\n$count checks, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );

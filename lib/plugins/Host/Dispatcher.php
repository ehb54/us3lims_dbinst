<?php
namespace USLIMS\Plugin\Host;

use USLIMS\Plugin\V1\Action;
use USLIMS\Plugin\V1\Context;
use USLIMS\Plugin\V1\PostAction;

/** The dispatcher's decision for one request. */
final class Route
{
  /** @var int HTTP status; 200 when the handler should run */
  public $status;
  /** @var string reason for the server log, never shown to the browser */
  public $reason;
  /** @var PluginStatus|null */
  public $plugin;
  /** @var string */
  public $handlerClass = '';
  /** @var int Data subject for this action, derived only from the server session. */
  public $investigatorId;
  /** @var string */
  public $action = '';
  /** @var array */
  public $query = array();
  /** @var string absolute path of a declared stylesheet or script to serve instead of running a handler */
  public $asset = '';
  /** @var string the asset's Content-Type */
  public $assetType = '';
  /** @var string the action's method, GET or POST */
  public $method = 'GET';
  /** @var array a POST action's form fields, without csrf_token and operationID */
  public $post = array();
  /** @var string|null the posted operation ID, when it is a well-formed UUID */
  public $operationId;
  /** @var bool the submitted form's token or origin was refused */
  public $formRefused = false;
  /** @var string the Allow header for a 405 */
  public $allow = '';

  public function __construct( int $status, string $reason = '' )
  {
    $this->status = $status;
    $this->reason = $reason;
  }
}

/**
 * Request checks shared by every plugin action: GET or POST, a signed-in
 * session for this instance, the plugin and action through the installed
 * manifest, the action's declared method, and for POST the session's CSRF
 * token and any supplied origin metadata. The browser names a plugin ID and an action;
 * the handler class always comes from the manifest.
 */
final class Dispatcher
{
  /** @var Registry */
  private $registry;

  public function __construct( Registry $registry )
  {
    $this->registry = $registry;
  }

  private static function selectedId( array $session ): int
  {
    $value = array_key_exists( 'id', $session ) ? $session['id'] : $session['loginID'];
    if ( !is_string( $value ) && !is_int( $value ) )
      return 0;
    return (int) filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
  }

  private static function selectionRefusal( array $session ): string
  {
    $selected = self::selectedId( $session );
    if ( !$selected )
      return 'invalid investigator selection';
    if ( $selected !== (int) $session['loginID'] && (int) $session['userlevel'] < 3 )
      return 'investigator selection requires level 3';
    return '';
  }

  /** The selection delegated actions use, or 0 when route() refuses them. */
  public static function usableSelection( array $session ): int
  {
    return self::selectionRefusal( $session ) === '' ? self::selectedId( $session ) : 0;
  }

  /** An account session that lost its credential. Every action refuses it. */
  public static function lacksActorToken( array $session ): bool
  {
    $token = $session['actor_token'] ?? null;
    return ( $token !== null || isset( $session['stored_userlevel'] ) ) && ( !is_string( $token ) || $token === '' );
  }

  // A form can target a different action in the same package. Bind all forms of
  // a delegation-aware package, including forms opened before the first switch.
  private static function boundToken( array $session, string $plugin ): string
  {
    $key = $session['plugin_form_key'] ?? null;
    $csrf = $session['csrf_token'] ?? null;
    if ( !is_string( $key ) || $key === '' || !is_string( $csrf ) || $csrf === '' )
      return '';
    return hash_hmac( 'sha256', implode( '|', array( $session['instance'], $plugin,
      $session['loginID'], self::selectedId( $session ), $csrf ) ), $key );
  }

  public static function formToken( array &$session, Manifest $manifest ): string
  {
    $token = self::sessionToken( $session );
    if ( !$manifest->delegation )
      return $token;
    if ( empty( $session['plugin_form_key'] ) || !is_string( $session['plugin_form_key'] ) )
      $session['plugin_form_key'] = bin2hex( random_bytes( 32 ) );
    return self::boundToken( $session, $manifest->id );
  }

  /** The session rule the menu and direct requests share: signed in to this instance with a valid user level. */
  public static function sessionAllows( array $session, string $instance ): bool
  {
    $whole = function ( $v ) {
      return ( is_int( $v ) && $v >= 0 ) || ( is_string( $v ) && ctype_digit( $v ) );
    };
    return $whole( $session['loginID'] ?? null ) && (int) $session['loginID'] > 0
        && $whole( $session['userlevel'] ?? null ) && ( $session['instance'] ?? null ) === $instance;
  }

  /** Level 0 administers user accounts. It reaches only packages that declare permissions. */
  public static function reachesUnmanaged( array $session ): bool
  {
    return (int) ( $session['userlevel'] ?? 0 ) > 0;
  }

  public function route( string $method, array $session, array $get, array $post = array(), array $server = array() ): Route
  {
    if ( $method !== 'GET' && $method !== 'POST' )
      return self::refuseMethod( 'GET, POST', "method $method not allowed" );
    if ( $method === 'POST' && array_key_exists( 'asset', $get ) )
      return self::refuseMethod( 'GET', 'assets accept GET only' );

    $instance = $this->registry->config()->instance;
    if ( !self::sessionAllows( $session, $instance ) )
      return new Route( 401, 'no signed-in session with plugin access for this instance' );

    $id = $get['plugin'] ?? null;
    $action = $get['action'] ?? null;
    $asset = $get['asset'] ?? null;
    if ( !is_string( $id ) || !Manifest::isPluginId( $id ) )
      return new Route( 404, 'malformed plugin name' );
    if ( $asset === null && !( is_string( $action ) && Manifest::isActionName( $action ) ) )
      return new Route( 404, 'malformed action name' );
    if ( $asset !== null && !( is_string( $asset ) && ( Manifest::isStylesheetPath( $asset ) || Manifest::isScriptPath( $asset ) ) ) )
      return new Route( 404, 'malformed asset path' );

    $plugins = $this->registry->plugins();
    if ( !isset( $plugins[ $id ] ) )
      return new Route( 404, "plugin $id is not installed for $instance" );
    $plugin = $plugins[ $id ];
    if ( !$plugin->available() )
      return new Route( 404, "plugin $id unavailable: {$plugin->reason}" );
    if ( !$plugin->manifest->permissions && !self::reachesUnmanaged( $session ) )
      return new Route( 403, "plugin $id declares no permissions for level 0" );
    if ( $asset !== null )
    {
      // Only assets the installed manifest declares; the path is never built from other input.
      $script = Manifest::isScriptPath( $asset );
      if ( !in_array( $asset, $script ? $plugin->manifest->scripts : $plugin->manifest->stylesheets, true ) )
        return new Route( 404, "plugin $id declares no " . ( $script ? 'script' : 'stylesheet' ) . " $asset" );
      $route = new Route( 200 );
      $route->plugin = $plugin;
      $route->asset = $plugin->manifest->dir . '/' . $asset;
      $route->assetType = $script ? 'text/javascript; charset=utf-8' : 'text/css; charset=utf-8';
      return $route;
    }
    if ( !isset( $plugin->manifest->actions[ $action ] ) )
      return new Route( 404, "plugin $id has no action $action" );
    $declared = $plugin->manifest->methods[ $action ] ?? 'GET';
    if ( $method !== $declared )
      return self::refuseMethod( $declared, "action $action accepts $declared only" );
    $actor = (int) $session['loginID'];
    $selected = self::selectedId( $session );
    $delegates = in_array( $action, $plugin->manifest->delegation, true );
    $refusal = $delegates ? self::selectionRefusal( $session ) : '';
    if ( $refusal !== '' )
      return new Route( 403, $refusal );
    if ( $method === 'POST' )
    {
      if ( $plugin->manifest->delegation )
        $session['csrf_token'] = self::boundToken( $session, $id );
      $refusal = self::postRefusal( $session, $post, $server );
      if ( $refusal !== '' )
      {
        $route = new Route( 403, $refusal );
        $route->formRefused = true;
        return $route;
      }
    }

    $route = new Route( 200 );
    $route->plugin = $plugin;
    $route->method = $method;
    $route->action = $action;
    $route->investigatorId = $delegates ? $selected : $actor;
    $route->handlerClass = $plugin->manifest->actions[ $action ];
    $query = $get;
    unset( $query['plugin'], $query['action'] );
    $route->query = $query;
    if ( $method === 'POST' )
    {
      $operation = $post['operationID'] ?? null;
      if ( is_string( $operation ) && self::isOperationId( $operation ) )
        $route->operationId = strtolower( $operation );
      unset( $post['csrf_token'], $post['operationID'] );
      $route->post = $post;
    }
    return $route;
  }

  private static function refuseMethod( string $allow, string $reason ): Route
  {
    $route = new Route( 405, $reason );
    $route->allow = $allow;
    return $route;
  }

  /**
   * Why a POST is refused, or '' when it carries the session's CSRF token and
   * comes from this site: an Origin header naming this host, or, without one,
   * a Sec-Fetch-Site of same-origin when the browser sends it.
   */
  private static function postRefusal( array $session, array $post, array $server ): string
  {
    $expected = $session['csrf_token'] ?? null;
    $posted = $post['csrf_token'] ?? null;
    if ( !is_string( $expected ) || $expected === '' || !is_string( $posted ) || !hash_equals( $expected, $posted ) )
      return 'missing or wrong CSRF token';
    $host = strtolower( (string) ( $server['HTTP_HOST'] ?? '' ) );
    $origin = $server['HTTP_ORIGIN'] ?? null;
    if ( is_string( $origin ) )
    {
      $parts = parse_url( $origin );
      $named = is_array( $parts ) && isset( $parts['host'] )
             ? strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
      return $named !== '' && $named === $host ? '' : 'cross-site origin ' . substr( $origin, 0, 100 );
    }
    $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
    if ( is_string( $site ) && $site !== 'same-origin' )
      return "cross-site request ($site)";
    return '';
  }

  /** A UUID, as us3_unit_of_work::new_operation_id() and Context::operationIdField() make. */
  public static function isOperationId( string $id ): bool
  {
    return (bool) preg_match( '/^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$/D', $id );
  }

  /** The session's CSRF token, created when missing; the same one plugin_settings.php uses. */
  public static function sessionToken( array &$session ): string
  {
    if ( !is_string( $session['csrf_token'] ?? null ) || $session['csrf_token'] === '' )
      $session['csrf_token'] = bin2hex( random_bytes( 32 ) );
    return $session['csrf_token'];
  }

  /**
   * Same-origin URLs of the plugin's stylesheets, HTML-escaped, with the
   * package version so a new release is fetched again.
   *
   * @return string[]
   */
  public static function stylesheetUrls( PluginStatus $plugin ): array
  {
    return self::assetUrls( $plugin, $plugin->manifest->stylesheets );
  }

  /**
   * Same-origin URLs of the plugin's scripts, HTML-escaped, with the package version.
   *
   * @return string[]
   */
  public static function scriptUrls( PluginStatus $plugin ): array
  {
    return self::assetUrls( $plugin, $plugin->manifest->scripts );
  }

  /** @return string[] */
  private static function assetUrls( PluginStatus $plugin, array $paths ): array
  {
    $urls = array();
    foreach ( $paths as $path )
    {
      $urls[] = htmlspecialchars( 'plugin.php?' . http_build_query(
        array( 'plugin' => $plugin->id, 'asset' => $path, 'v' => $plugin->version ), '', '&' ), ENT_QUOTES );
    }
    return $urls;
  }

  /**
   * Load the package's Composer autoloader and construct the declared handler.
   *
   * @throws \RuntimeException when the declared handler cannot be used
   */
  public static function handler( Route $route ): object
  {
    require_once $route->plugin->manifest->dir . '/vendor/autoload.php';
    $class = $route->handlerClass;
    if ( !class_exists( $class ) )
      throw new \RuntimeException( "handler $class not found" );
    $reflection = new \ReflectionClass( $class );
    $interface = $route->method === 'POST' ? PostAction::class : Action::class;
    if ( !$reflection->implementsInterface( $interface ) || !$reflection->isInstantiable() )
      throw new \RuntimeException( "handler $class does not implement $interface" );
    $constructor = $reflection->getConstructor();
    if ( $constructor !== null && $constructor->getNumberOfRequiredParameters() > 0 )
      throw new \RuntimeException( "handler $class needs constructor arguments" );
    return $reflection->newInstance();
  }

  /** Run the handler for the route's method. */
  public static function run( object $handler, Route $route, Context $context ): void
  {
    if ( $route->method === 'POST' )
      $handler->handlePost( $context, $route->query, $route->post );
    else
      $handler->handle( $context, $route->query );
  }
}

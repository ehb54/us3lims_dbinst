<?php
/*
 * plugin.php
 *
 * Shared entry point for installed plugin actions:
 *   plugin.php?plugin=<id>&action=<name>[&...]
 * GET for most actions; POST, with the session's CSRF token, for actions the
 * manifest declares as POST.
 * See lib/plugins/README.md for plugin API v1.
 */
include_once 'checkinstance.php';
include 'config.php';
require_once __DIR__ . '/lib/plugins/bootstrap.php';
require_once __DIR__ . '/lib/identity.php';

use USLIMS\Plugin\Host\Dispatcher;
use USLIMS\Plugin\Host\RequestContext;

/** Error page in the LIMS layout; reasons go to the log only. */
function plugin_error_page( int $status, string $reason, string $plugin, string $allow = 'GET' )
{
  global $common_dir;
  if ( $reason !== '' )
    error_log( "plugin.php: $status $plugin: $reason" );
  http_response_code( $status );
  if ( $status === 405 )
    header( 'Allow: ' . $allow );
  header( 'Cache-Control: private, no-store' );
  $messages = array(
    400 => 'The request is not valid.',
    401 => 'Please log in to continue.',
    403 => 'The form could not be accepted. Reload the page and submit it again.',
    404 => 'The requested page was not found.',
    405 => 'This page does not accept that kind of request.',
    500 => 'The request could not be completed.',
  );
  $GLOBALS['page_title'] = $messages[ $status ] ?? 'Error';
  $message = htmlspecialchars( $GLOBALS['page_title'], ENT_QUOTES );
  $GLOBALS['plugin_page_html'] = "<div id='content'>\n<p class='message'>$message</p>\n</div>\n";
}

$plugin_page_html = null;
// For the log only: printable characters, no newlines.
$requested_plugin = is_string( $_GET['plugin'] ?? null ) ? preg_replace( '/[^a-z0-9-]/', '?', substr( $_GET['plugin'], 0, 64 ) ) : '';

try
{
  $registry = lims_plugin_registry( (string) $dbname );
  $route = ( new Dispatcher( $registry ) )->route( $_SERVER['REQUEST_METHOD'] ?? '', $_SESSION ?? array(), $_GET,
                                                   $_POST, $_SERVER );
}
catch ( Throwable $e )
{
  $registry = null;
  $route = new \USLIMS\Plugin\Host\Route( 404, 'plugin framework unavailable: ' . $e->getMessage() );
}

if ( $route->status !== 200 )
{
  plugin_error_page( $route->status, $route->reason, $requested_plugin, $route->allow !== '' ? $route->allow : 'GET' );
}
else if ( $route->asset !== '' )
{
  // A stylesheet or script the manifest declares, served same-origin so the site's style-src and script-src 'self' allow it.
  if ( is_link( $route->asset ) || !is_file( $route->asset ) )
  {
    plugin_error_page( 404, 'asset missing or a link: ' . $route->asset, $route->plugin->id );
  }
  else
  {
    // Revalidated on every use, so logout, disablement or expiry take effect at once.
    $etag = '"' . sha1_file( $route->asset ) . '"';
    header( 'Cache-Control: private, no-cache' );
    header( 'ETag: ' . $etag );
    header( 'X-Content-Type-Options: nosniff' );
    // Quoted entity tags (weak or strong) or a bare *, so a comma inside a tag is not a separator.
    $header = trim( (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );
    preg_match_all( '#(?:W/)?("[^"]*")#', $header, $tags );
    if ( $header === '*' || in_array( $etag, $tags[1], true ) )
    {
      http_response_code( 304 );
      exit();
    }
    header( 'Content-Type: ' . $route->assetType );
    header( 'Content-Length: ' . filesize( $route->asset ) );
    readfile( $route->asset );
    exit();
  }
}
else
{
  include 'db.php';
  $context = null;
  try
  {
    $handler = Dispatcher::handler( $route );
    $login_id  = (int) $_SESSION['loginID'];
    $plugin_id = $route->plugin->id;
    $confirmer = function ( $password ) use ( $link, $login_id, $plugin_id ) {
      $r = lims_confirm_person( $link, $login_id, $password, !empty( $GLOBALS['enable_PAM'] ) );
      if ( !$r['ok'] )
        error_log( "plugin.php: $plugin_id: identity not confirmed: {$r['reason']}" );
      return $r['ok'] ? $r['method'] : null;
    };
    $state = $registry->state();
    $state_dir = function () use ( $state, $plugin_id ) {
      return $state->pluginDir( $plugin_id );
    };
    $context = new RequestContext( $plugin_id, (string) $registry->state()->instanceId(),
                                   $login_id, $link, Dispatcher::sessionToken( $_SESSION ),
                                   $route->operationId, $confirmer, $state_dir );
    // Release the session lock before plugin work; session writes after this are discarded.
    session_write_close();
    $buffers = ob_get_level();
    ob_start();
    Dispatcher::run( $handler, $route, $context );
    // A redirect replaces anything the handler echoed.
    if ( $context->redirectUrl() !== null && headers_sent() )
      error_log( "plugin.php: {$route->plugin->id} redirect dropped: output already sent" );
    else if ( $context->redirectUrl() !== null )
    {
      while ( ob_get_level() > $buffers )
        ob_end_clean();
      header( 'Cache-Control: private, no-store' );
      header( 'Location: ' . $context->redirectUrl(), true, 303 );
      exit();
    }
    ob_end_flush();
  }
  catch ( Throwable $e )
  {
    while ( ob_get_level() > 0 )
      ob_end_clean();
    $context = null;
    if ( headers_sent() )
    {
      error_log( "plugin.php: {$route->plugin->id} failed after output: " . $e->getMessage() );
      exit();
    }
    header_remove();
    plugin_error_page( 500, get_class( $e ) . ': ' . $e->getMessage(), $route->plugin->id );
  }

  if ( $context !== null && $context->page() !== null )
  {
    $page = $context->page();
    $page_title = htmlspecialchars( $page['title'], ENT_QUOTES );
    // header.php links each comma-separated entry of $css and loads each of $js.
    $plugin_stylesheets = Dispatcher::stylesheetUrls( $route->plugin );
    if ( count( $plugin_stylesheets ) > 0 )
      $css = implode( ',', $plugin_stylesheets );
    $plugin_scripts = Dispatcher::scriptUrls( $route->plugin );
    if ( count( $plugin_scripts ) > 0 )
      $js = implode( ',', $plugin_scripts );
    $plugin_page_html = "<div id='content'>\n" . $page['html'] . "\n</div>\n";
  }
}

if ( $plugin_page_html !== null )
{
  header( 'Content-Type: text/html; charset=utf-8' );
  header( 'Cache-Control: private, no-store' );
  include 'header.php';
  echo $plugin_page_html;
  include $common_dir . 'footer.php';
}
exit();

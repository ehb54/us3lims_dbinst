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
require_once __DIR__ . '/lib/plugins/Host/HostConfig.php';
if ( !\USLIMS\Plugin\Host\HostConfig::isProvisioned( (string) $dbname, $GLOBALS ) )
{
  http_response_code( 404 );
  exit();
}

require_once __DIR__ . '/lib/plugins/bootstrap.php';
require_once __DIR__ . '/lib/identity.php';

use USLIMS\Plugin\Host\Dispatcher;
use USLIMS\Plugin\Host\HostConfig;
use USLIMS\Plugin\Host\RequestContext;
use USLIMS\Plugin\Host\IdentityRefused;

/** Error page in the LIMS layout; reasons go to the log only. */
function plugin_error_page( int $status, string $reason, string $plugin, string $allow = 'GET', bool $form = false )
{
  global $common_dir;
  if ( $reason !== '' )
    error_log( "plugin.php: $status $plugin: " . HostConfig::logText( $reason ) );
  http_response_code( $status );
  if ( $status === 405 )
    header( 'Allow: ' . $allow );
  header( 'Cache-Control: private, no-store' );
  $messages = array(
    400 => 'The request is not valid.',
    401 => 'Please log in to continue.',
    403 => $form
      ? 'The form could not be accepted. Reload the page and submit it again.'
      : 'You do not have permission to perform this action. If you selected another investigator, check the selection.',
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
  plugin_error_page( $route->status, $route->reason, $requested_plugin, $route->allow !== '' ? $route->allow : 'GET', $route->formRefused );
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
  $buffers = ob_get_level();
  try
  {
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
    if ( Dispatcher::lacksActorToken( $_SESSION ) )
      throw new IdentityRefused( 'Missing account session' );
    $context = new RequestContext( $plugin_id, (string) $registry->state()->instanceId(),
                                   $login_id, $link, Dispatcher::formToken( $_SESSION, $route->plugin->manifest ),
                                   $route->operationId, $confirmer, $state_dir, $registry,
                                   $route->investigatorId, $_SESSION['actor_token'] ?? null,
                                   Dispatcher::usableSelection( $_SESSION ), Dispatcher::reachesUnmanaged( $_SESSION ) );
    // Release the session lock before plugin work; session writes after this are discarded.
    session_write_close();
    if ( $context->isDelegated() )
    {
      if ( $context->userLevel() < 3 )
        throw new IdentityRefused( 'Investigator selection no longer allowed' );
      $context->investigator();
    }
    if ( !$context->allowsAction( $route->plugin->manifest, $route->action ) )
      throw new IdentityRefused( 'Permission denied' );
    $handler = Dispatcher::handler( $route );
    // Even a small php.ini output_buffering setting copies a single large echo.
    // Leave custom handlers (e.g. compression) and any existing output alone.
    $buffer = ob_get_status();
    if ( $buffer && $buffer['name'] === 'default output handler' && $buffer['buffer_used'] === 0
         && ( $buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) )
      ob_end_clean();

    // GET downloads go straight to the client. Keep small incidental POST output
    // discardable for a redirect, but let streamed writes through in chunks.
    $buffers = ob_get_level();
    if ( $route->method === 'POST' )
      ob_start( null, 8192 );
    if ( $route->method === 'POST' && $context->isDelegated() )
      error_log( 'plugin.php: ' . json_encode( array( 'event' => 'delegated_request', 'time' => gmdate( 'c' ),
        'instance' => $dbname, 'plugin' => $plugin_id, 'action' => $route->action, 'loginID' => $login_id,
        'investigatorID' => $context->investigatorId(), 'operationID' => $route->operationId ) ) );
    Dispatcher::run( $handler, $route, $context );
    // A redirect can replace only output that has not been sent.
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
    if ( ob_get_level() > $buffers )
      ob_end_flush();
  }
  catch ( Throwable $e )
  {
    while ( ob_get_level() > $buffers )
      ob_end_clean();
    $context = null;
    if ( headers_sent() )
    {
      error_log( "plugin.php: {$route->plugin->id} failed after output: " . HostConfig::logText( $e->getMessage() ) );
      exit();
    }
    header_remove();
    plugin_error_page( $e instanceof IdentityRefused ? 403 : 500, get_class( $e ) . ': ' . $e->getMessage(), $route->plugin->id );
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
    $identityNotice = '';
    if ( $context->isDelegated() )
    {
      $subject = $context->investigator();
      $actor = $context->currentUser();
      $display = function ( $person ) {
        return htmlspecialchars( trim( $person['fname'] . ' ' . $person['lname'] ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' )
             . ' (#' . $person['personID'] . ')';
      };
      $identityNotice = "<p class='message'><strong>Investigator: " . $display( $subject )
                      . ' · Signed in as: ' . $display( $actor ) . '</strong></p>';
    }
    else if ( (int) ( $_SESSION['id'] ?? $login_id ) !== $login_id )
      $identityNotice = "<p class='message'>This action uses your signed-in account, not the selected investigator.</p>";
    $plugin_page_html = "<div id='content'>\n" . $identityNotice . $page['html'] . "\n</div>\n";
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

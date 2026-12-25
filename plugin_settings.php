<?php
/*
 * plugin_settings.php
 *
 * Instance administrators (levels 0, 4 and 5): the instance ID, the plugin
 * license key, enablement, and installing packages already staged on the server.
 * Staging code and updating an installed package are deployment steps.
 */
include_once 'checkinstance.php';

if ( (int) ( $_SESSION['loginID'] ?? 0 ) <= 0 || !in_array( (string) ( $_SESSION['userlevel'] ?? '' ), array( '0', '4', '5' ), true ) || ( $_SESSION['instance'] ?? '' ) !== $dbname )
{
  header( 'Location: index.php' );
  exit();
}

include 'config.php';
require_once __DIR__ . '/lib/plugins/Host/HostConfig.php';
if ( !\USLIMS\Plugin\Host\HostConfig::isProvisioned( (string) $dbname, $GLOBALS ) )
{
  http_response_code( 404 );
  exit();
}

require_once __DIR__ . '/lib/plugins/bootstrap.php';

use USLIMS\Plugin\Host\Diagnostics;
use USLIMS\Plugin\Host\Dispatcher;
use USLIMS\Plugin\Host\License;
use USLIMS\Plugin\Host\LicenseException;

$h = function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); };
$registry = lims_plugin_registry( (string) $dbname );
$state = $registry->state();
$token = Dispatcher::sessionToken( $_SESSION );

if ( $_SERVER['REQUEST_METHOD'] === 'POST' )
{
  $notice = '';
  $event = null;
  if ( !is_string( $_POST['csrf_token'] ?? null ) || !hash_equals( $token, $_POST['csrf_token'] ) )
  {
    $notice = 'The form expired. Please try again.';
  }
  else
  {
    try
    {
      if ( isset( $_POST['diagnose'] ) )
      {
        $id = is_string( $_POST['diagnose'] ) ? $_POST['diagnose'] : '';
        $target = $registry->available( $id );
        if ( !$target || !$target->manifest->health )
          throw new RuntimeException( 'Diagnostics are unavailable for this plugin' );
        include 'db.php';
        Diagnostics::run( $registry, $id, (int) $_SESSION['loginID'], $link );
        $event = 'diagnostics_run';
        $notice = 'Updated diagnostics for ' . $id . '.';
      }
      else if ( isset( $_POST['save_license'] ) )
      {
        $instanceId = $state->ensureInstanceId();
        $license = $registry->verifier()->decode( (string) ( $_POST['license_key'] ?? '' ) );
        $status = $license->status( $instanceId, time() );
        if ( $status === License::WRONG_INSTANCE )
          throw new LicenseException( 'the key was issued for a different instance ID' );
        if ( $status === License::EXPIRED )
          throw new LicenseException( 'the key expired ' . $license->expiresText() );
        $state->replaceLicense( (string) $_POST['license_key'] );
        $event = 'license_saved';
        $notice = 'License key saved: ' . $license->scopeText() . '. Active through ' . $license->paidThrough() . ' UTC.';
      }
      else if ( isset( $_POST['remove_license'] ) )
      {
        if ( ( $_POST['confirm_remove'] ?? '' ) !== '1' )
          throw new RuntimeException( 'confirm the removal first' );
        $state->removeLicense();
        $event = 'license_removed';
        $notice = 'License key removed.';
      }
      else if ( isset( $_POST['install'] ) )
      {
        $id = is_string( $_POST['package'] ?? null ) ? $_POST['package'] : '';
        $version = is_string( $_POST['version'] ?? null ) ? $_POST['version'] : '';
        $manifest = $registry->stagedPackages()[$id][$version]['manifest'] ?? null;
        if ( !$manifest )
          throw new RuntimeException( 'this package is not ready to install' );
        if ( $manifest->permissionProvider )
        {
          // Without its procedure, recording a provider would close every managed plugin action.
          include 'db.php';
          $found = $link->query( "SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()"
                               . " AND ROUTINE_TYPE = 'PROCEDURE' AND ROUTINE_NAME = 'lims_plugin_permissions'" );
          if ( !$found || !$found->num_rows )
            throw new RuntimeException( 'run the database updates for this package first' );
        }
        $state->recordSet( $state->deployment(), array( $id => $version ), array( $id => $manifest->permissionProvider ) );
        $event = 'plugin_installed';
        $notice = "Installed $id $version. It stays off until you enable it.";
      }
      else if ( isset( $_POST['plugin_id'], $_POST['enable'] ) )
      {
        $id = (string) $_POST['plugin_id'];
        $state->setEnabled( $id, $_POST['enable'] === '1' );
        $event = $_POST['enable'] === '1' ? 'plugin_enabled' : 'plugin_disabled';
        $notice = ( $_POST['enable'] === '1' ? 'Enabled ' : 'Disabled ' ) . $id . '.';
      }
    }
    catch ( LicenseException $e )
    {
      $notice = 'The license key was not saved; the current key is unchanged. Reason: ' . $e->getMessage() . '.';
    }
    catch ( Throwable $e )
    {
      error_log( 'plugin_settings.php: ' . $e->getMessage() );
      $notice = 'The change was not saved: ' . $e->getMessage() . '.';
    }
  }
  if ( $event !== null )
  {
    $entry = array( 'time' => gmdate( 'c' ), 'instance' => $dbname, 'loginID' => (int) $_SESSION['loginID'],
                    'event' => $event );
    if ( in_array( $event, array( 'plugin_enabled', 'plugin_disabled', 'plugin_installed', 'diagnostics_run' ), true ) )
      $entry['plugin'] = $id;
    if ( $event === 'plugin_installed' )
      $entry['version'] = $version;
    error_log( 'plugin_settings.php: ' . json_encode( $entry ) );
  }
  $_SESSION['plugin_settings_notice'] = array( $event !== null, $notice );
  $details = isset( $entry['plugin'] ) ? '?details=' . rawurlencode( $entry['plugin'] ) : '';
  header( 'Location: plugin_settings.php' . $details );
  exit();
}

$notice = $_SESSION['plugin_settings_notice'] ?? null;
unset( $_SESSION['plugin_settings_notice'] );

try
{
  $instanceId = $state->ensureInstanceId();
}
catch ( Throwable $e )
{
  error_log( 'plugin_settings.php: ' . $e->getMessage() );
  $instanceId = null;
}

$page_title = 'Plugin Management';
header( 'Cache-Control: private, no-store' );
$css = 'css/plugin_settings.css';
include 'header.php';
$csrf = "<input type='hidden' name='csrf_token' value='" . $h( $token ) . "' />";
$badge = function ( $kind, $text ) use ( $h ) { return "<span class='plugin-state plugin-state-$kind'>" . $h( $text ) . "</span>"; };

echo "<div id='content' class='plugin-settings'>\n<h1 class='title'>Plugin Management</h1>\n";

if ( $notice )
  echo "<p class='plugin-notice plugin-notice-" . ( $notice[0] ? 'ok' : 'error' ) . "'>" . $h( $notice[1] ) . "</p>\n";

require __DIR__ . '/lib/plugins/dashboard.php';

echo "<section id='license'>\n<h2>Instance and license</h2>\n";
if ( $instanceId === null )
  echo "<p class='plugin-notice plugin-notice-error'>The plugin state directory " . $h( $state->dir() ) . " cannot be written, so this instance has no ID yet.</p>\n";
else
  echo "<dl><dt>Instance ID</dt><dd><code>" . $h( $instanceId ) . "</code></dd></dl>\n<p>Send this ID when requesting a license key.</p>\n";
echo "<dl>\n";
if ( $ls['license'] !== null )
{
  $l = $ls['license'];
  $status = $ls['status'] === License::VALID ? $badge( 'ok', 'Active' ) : $badge( 'bad', $ls['reason'] );
  echo "<dt>Status</dt><dd>$status</dd>\n<dt>Scope</dt><dd>" . $h( $l->scopeText() ) . "</dd>\n"
     . "<dt>Active through</dt><dd>" . $h( $l->paidThrough() ) . " UTC (expires " . $h( $l->expiresText() ) . ")</dd>\n";
}
else
{
  echo "<dt>Status</dt><dd>" . ( $ls['status'] === 'none' ? $badge( 'off', 'No license key' ) : $badge( 'bad', $ls['reason'] ) ) . "</dd>\n";
}
echo "</dl>\n";

echo <<<HTML
<details><summary>Save or renew license</summary>
<form method='post'>$csrf
  <p><label for='license_key'>Paste a new or renewed license key.</label> The current key stays in use unless the new key is valid.</p>
  <textarea id='license_key' name='license_key' rows='4' cols='80' required='required'></textarea><br />
  <input type='submit' name='save_license' value='Save license key' />
</form>
</details>
</section>

HTML;

if ( $state->licenseToken() !== null )
{
  echo <<<HTML
<section class='plugin-danger'>
<h3>Remove the license key</h3>
<form method='post'>$csrf
  <label><input type='checkbox' name='confirm_remove' value='1' required='required' />
    I understand that every plugin stops working until a new key is saved.</label>
  <input type='submit' name='remove_license' value='Remove license key' />
</form>
</section>

HTML;
}

echo "</div>\n";
include $common_dir . 'footer.php';
exit();

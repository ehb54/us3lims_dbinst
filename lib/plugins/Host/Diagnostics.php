<?php
namespace USLIMS\Plugin\Host;

use USLIMS\Plugin\V1\DiagnosticContext;
use USLIMS\Plugin\V1\HealthProvider;

/** The dashboard reads snapshots only. An explicit admin POST checks one available package. */
final class Diagnostics
{
  const MAX_AGE = 300;

  /** Keep only bounded, plain-text fields, including when reading a saved snapshot. */
  private static function checks( $rows ): ?array
  {
    if ( !is_array( $rows ) || !$rows || count( $rows ) > 32 )
      return null;
    $checks = array();
    foreach ( $rows as $row )
    {
      if ( !is_array( $row ) || !in_array( $row['status'] ?? null, array( 'ok', 'warning', 'error' ), true ) )
        return null;
      foreach ( array( 'label' => 80, 'message' => 512 ) as $key => $limit )
      {
        if ( !is_string( $row[$key] ?? null ) || trim( $row[$key] ) === '' ||
             strlen( $row[$key] ) > $limit || !preg_match( '//u', $row[$key] ) )
          return null;
      }
      $checks[] = array( 'label' => $row['label'], 'status' => $row['status'], 'message' => $row['message'] );
    }
    return $checks;
  }

  public static function run( Registry $registry, string $id, int $loginId, \mysqli $db ): void
  {
    $plugin = $registry->available( $id );
    if ( !$plugin || !$plugin->manifest->health )
      throw new \RuntimeException( 'Diagnostics are unavailable for this plugin.' );

    $state = $registry->state();
    $class = $plugin->manifest->health;
    $level = ob_get_level();
    ob_start( function () { return ''; }, 8192 );
    try
    {
      require_once $plugin->manifest->dir . '/vendor/autoload.php';
      if ( !is_subclass_of( $class, HealthProvider::class ) )
        throw new \RuntimeException( 'Invalid provider' );
      $context = new DiagnosticContext( $state->instanceId(), $loginId, $db, $state->pluginDir( $id ) );
      $checks = self::checks( ( new $class() )->checks( $context ) );
      if ( !$checks )
        throw new \RuntimeException( 'Invalid checks' );
    }
    catch ( \Throwable $e )
    {
      error_log( "Plugin diagnostics failed for $id: " . get_class( $e ) );
      $checks = array( array( 'label' => 'Diagnostics', 'status' => 'error',
                              'message' => 'Check failed. Verify the provider and its configuration.' ) );
    }
    finally
    {
      while ( ob_get_level() > $level && ob_end_clean() ) {}
    }
    $state->saveHealthSnapshot( $id, array( 'version' => $plugin->version, 'provider' => $class,
                                           'time' => time(), 'checks' => $checks ) );
  }

  /** Readiness is advisory. It never grants access or changes dispatch. */
  public static function report( Registry $registry, PluginStatus $plugin ): array
  {
    $provider = $plugin->manifest->health ?? null;
    $data = $provider ? $registry->state()->healthSnapshot( $plugin->id ) : null;
    $time = $data['time'] ?? null;
    $checks = array();
    if ( is_int( $time ) && $time > 0 && $time <= $registry->now() &&
         ( $data['version'] ?? null ) === $plugin->version && ( $data['provider'] ?? null ) === $provider )
      $checks = self::checks( $data['checks'] ?? null ) ?? array();

    $statuses = array_column( $checks, 'status' );
    if ( !$plugin->available() )
      $label = 'Blocked';
    elseif ( !$provider )
      $label = 'No diagnostics';
    elseif ( !$checks )
      $label = 'Not checked';
    elseif ( $registry->now() - $time > self::MAX_AGE )
      $label = 'Stale';
    elseif ( in_array( 'error', $statuses, true ) )
      $label = 'Not ready';
    elseif ( in_array( 'warning', $statuses, true ) )
      $label = 'Warning';
    else
      $label = 'Ready';

    return array( 'label' => $label, 'time' => $checks ? $time : null, 'checks' => $checks );
  }
}

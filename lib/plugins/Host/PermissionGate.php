<?php
namespace USLIMS\Plugin\Host;

/** One actor, one request. The menu and direct actions use the same rules. */
final class PermissionGate
{
  private $registry;
  private $db;
  private $identity;
  private $selected;
  private $unmanaged;
  private $level;
  private $rules = array();
  private $loaded = false;

  /**
   * $selected is the session's usable investigator selection, or 0 when delegated
   * actions must be refused. $unmanaged admits packages without permissions.
   */
  public function __construct( Registry $registry, \mysqli $db, RequestIdentity $identity, ?int $selected = null,
                               bool $unmanaged = true )
  {
    $this->selected = $selected ?? $identity->investigatorId();
    $this->unmanaged = $unmanaged;
    $this->registry = $registry;
    $this->db = $db;
    $this->identity = $identity;
  }

  public function allows( Manifest $manifest, string $action ): bool
  {
    if ( !isset( $manifest->actions[$action] ) )
      return false;
    if ( in_array( $action, $manifest->delegation, true ) && !$this->selectionAllowed( $manifest ) )
      return false;
    if ( !$manifest->permissions )
      return $this->unmanaged;
    return isset( $manifest->actionPermissions[$action] ) && $this->can( $manifest->actionPermissions[$action] );
  }

  private function selectionAllowed( Manifest $manifest ): bool
  {
    if ( $this->selected === $this->identity->loginId() )
      return true;
    if ( !$this->selected )
      return false;
    try
    {
      if ( !$this->identity->canSelect( $this->selected ) )
        return false;
    }
    catch ( \Throwable $e )
    {
      error_log( 'lims plugins: investigator lookup failed: ' . HostConfig::logText( $e->getMessage() ) );
      return false;
    }
    return !$manifest->delegationPermission || $this->can( $manifest->delegationPermission );
  }

  public function can( string $key ): bool
  {
    $catalog = $this->registry->permissionCatalog();
    if ( !isset( $catalog[$key] ) || !$this->registry->available( $catalog[$key]['plugin'] ) )
      return false;
    if ( !$this->loaded )
    {
      $this->loaded = true;
      try
      {
        $this->load();
      }
      catch ( \Throwable $e )
      {
        $this->level = null;
        error_log( 'lims plugins: managed actions closed: ' . HostConfig::logText( $e->getMessage() ) );
      }
    }
    if ( $this->level === null )
      return false;
    $default = in_array( $this->level, $catalog[$key]['levels'], true );
    // A published rule cannot take the policy editor away from level 5, so a
    // mistaken policy can always be corrected.
    if ( $default && $this->level === 5 &&
         $this->registry->plugins()[$catalog[$key]['plugin']]->manifest->permissionProvider )
      return true;
    return $this->rules[$key] ?? $default;
  }

  private function load(): void
  {
    $actor = $this->identity->currentUser();
    if ( $actor['userlevel'] < 0 )
      return;
    // A site without a policy provider uses manifest defaults. Never treat a
    // failed query or an unavailable deployed provider as an empty policy.
    $id = (int) $actor['personID'];
    try
    {
      $result = $this->db->query( "CALL lims_plugin_permissions($id)" );
    }
    catch ( \mysqli_sql_exception $e )
    {
      if ( $e->getCode() !== 1305 )
        throw $e;
      $result = false;
    }
    if ( !$result )
    {
      if ( $this->db->errno !== 1305 )
        throw new \RuntimeException( 'Policy lookup unavailable: ' . $this->db->error );
      $blockers = array();
      foreach ( $this->registry->plugins() as $plugin )
      {
        if ( $plugin->recordedProvider === true || ( $plugin->manifest && $plugin->manifest->permissionProvider ) )
          $blockers[] = "{$plugin->id} {$plugin->version} is a permission provider";
        else if ( !$plugin->manifest && $plugin->recordedProvider === null )
          $blockers[] = "{$plugin->id} {$plugin->version} has no recorded role and its manifest cannot be used ({$plugin->reason})";
      }
      if ( $blockers )
        throw new \RuntimeException( 'procedure lims_plugin_permissions is missing and ' . implode( ', ', $blockers ) );
      $this->level = $actor['userlevel'];
      return;
    }
    try
    {
      $head = $result->fetch_assoc();
      if ( !$head || (int) $head['personID'] !== $id || !isset( $head['effective_level'] ) )
        throw new \RuntimeException( 'Invalid policy response' );
      // Both lookups use the same database authority. An entitlement may
      // change between reads. Do not authorize a mixed actor snapshot.
      if ( $this->identity->hasActorSession() && (int) $head['effective_level'] !== $actor['userlevel'] )
        throw new \RuntimeException( 'Actor authority changed during request' );
      $this->level = (int) $head['effective_level'];
      while ( $row = $result->fetch_assoc() )
      {
        if ( !isset( $row['permission_key'], $row['allowed'] ) ||
             !in_array( (string) $row['allowed'], array( '0', '1' ), true ) )
          throw new \RuntimeException( 'Invalid permission' );
        $this->rules[$row['permission_key']] = (bool) $row['allowed'];
      }
    }
    finally
    {
      $result->free();
      while ( $this->db->more_results() )
      {
        if ( !$this->db->next_result() )
          throw new \RuntimeException( 'Incomplete policy response' );
        if ( $extra = $this->db->store_result() )
          $extra->free();
      }
    }
  }
}

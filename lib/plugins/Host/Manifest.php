<?php
namespace USLIMS\Plugin\Host;

final class ManifestException extends \RuntimeException
{
}

/**
 * A plugin's composer.json, read as data and validated against plugin API v1.
 */
final class Manifest
{
  const API = 1;
  const API_REVISION = 1;
  const FIELDS = array( 'api', 'apiRevision', 'id', 'actions', 'menu', 'stylesheets', 'scripts',
                        'delegation', 'delegationPermission', 'permissions', 'permissionProvider', 'health', 'settings' );

  /** Minimum host revision. Zero denotes a legacy package without a minimum. */
  public $apiRevision = 0;
  const SECTIONS = array( 'navigation', 'project', 'analysis', 'status-monitor', 'general' );

  /** @var string */
  public $dir;
  /** @var string */
  public $name;
  /** @var string */
  public $id;
  /** @var string */
  public $version;
  /** @var string[] Actions that use the LIMS investigator selection. */
  public $delegation = array();
  public $permissions = array();
  public $actionPermissions = array();
  public $permissionProvider = false;
  public $delegationPermission;
  /** @var array{section:string,sectionLabel?:string,label:string,action:string}|null */
  public $menu;
  /** @var array[] every landing link, the first being $menu */
  public $menus = array();
  /** @var array<string,string> action name => handler class */
  public $actions;
  /** @var array<string,string> action name => GET or POST */
  public $methods;
  /** @var string|null optional HealthProvider class */
  public $health;
  /** @var string|null declared GET action for administrator settings */
  public $settings;
  /** @var string[] stylesheets (package-relative paths) core serves and links on the plugin's pages */
  public $stylesheets = array();
  /** @var string[] scripts (package-relative paths) core serves and loads on the plugin's pages */
  public $scripts = array();

  public static function isPluginId( string $id ): bool
  {
    return (bool) preg_match( '/^[a-z](?:[a-z0-9-]{0,62}[a-z0-9])?$/D', $id );
  }

  /** A package-relative stylesheet path: lowercase segments, no "." or ".." segment, ending in .css. */
  public static function isStylesheetPath( string $path ): bool
  {
    return (bool) preg_match( '#^[a-z0-9_-]+(/[a-z0-9_-]+)*(\.[a-z0-9_-]+)*\.css$#D', $path );
  }

  /** A package-relative script path: lowercase segments, no "." or ".." segment, ending in .js. */
  public static function isScriptPath( string $path ): bool
  {
    return (bool) preg_match( '#^[a-z0-9_-]+(/[a-z0-9_-]+)*(\.[a-z0-9_-]+)*\.js$#D', $path );
  }

  private static function validClass( $class ): bool
  {
    return is_string( $class ) && preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $class );
  }

  public static function isActionName( string $name ): bool
  {
    return (bool) preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $name );
  }

  /**
   * @throws ManifestException when the manifest is missing, malformed or does
   *         not match the deployment record
   */
  public static function load( string $dir, string $expectedId, string $expectedVersion ): self
  {
    $file = $dir . '/composer.json';
    if ( !is_file( $file ) )
      throw new ManifestException( 'package not installed' );
    $data = json_decode( (string) @file_get_contents( $file ), true );
    if ( !is_array( $data ) )
      throw new ManifestException( 'composer.json is not valid JSON' );

    if ( ( $data['type'] ?? null ) !== 'lims-plugin' )
      throw new ManifestException( 'package type is not lims-plugin' );
    $lims = $data['extra']['lims'] ?? null;
    if ( !is_array( $lims ) )
      throw new ManifestException( 'extra.lims is missing' );
    if ( ( $lims['api'] ?? null ) !== self::API )
      throw new ManifestException( 'unsupported plugin API ' . json_encode( $lims['api'] ?? null ) );

    foreach ( array_keys( $lims ) as $field )
      if ( !in_array( $field, self::FIELDS, true ) )
        throw new ManifestException( 'unknown extra.lims field ' . $field );
    if ( array_key_exists( 'apiRevision', $lims ) )
    {
      if ( !is_int( $lims['apiRevision'] ) || $lims['apiRevision'] < 1 )
        throw new ManifestException( 'extra.lims.apiRevision must be a positive integer' );
      if ( $lims['apiRevision'] > self::API_REVISION )
        throw new ManifestException( 'requires plugin API v1 revision ' . $lims['apiRevision'] .
                                     ', host supports revision ' . self::API_REVISION );
    }

    $m = new self();
    $m->apiRevision = $lims['apiRevision'] ?? 0;
    $m->dir     = $dir;
    $m->name    = is_string( $data['name'] ?? null ) ? $data['name'] : '';
    $m->id      = is_string( $lims['id'] ?? null ) ? $lims['id'] : '';
    $m->version = is_string( $data['version'] ?? null ) ? $data['version'] : '';

    if ( !self::isPluginId( $m->id ) )
      throw new ManifestException( 'invalid plugin ID' );
    if ( $m->id !== $expectedId )
      throw new ManifestException( "plugin ID {$m->id} does not match the deployment record" );
    if ( $m->version === '' || $m->version !== $expectedVersion )
      throw new ManifestException( "package version {$m->version} does not match the deployment record ($expectedVersion)" );

    $actions = $lims['actions'] ?? null;
    if ( !is_array( $actions ) || count( $actions ) === 0 )
      throw new ManifestException( 'no actions declared' );
    $m->actions = array();
    $m->methods = array();
    foreach ( $actions as $name => $declaration )
    {
      if ( !is_string( $name ) || !self::isActionName( $name ) )
        throw new ManifestException( 'invalid action name' );
      // "name": "Class" is a GET action; "name": {"class": "Class", "method": "POST"} declares the method.
      $class = $declaration;
      $method = 'GET';
      if ( is_array( $declaration ) )
      {
        if ( array_diff( array_keys( $declaration ), array( 'class', 'method' ) ) )
          throw new ManifestException( "action $name may declare only class and method" );
        $class = $declaration['class'] ?? null;
        $method = $declaration['method'] ?? 'GET';
        if ( $method !== 'GET' && $method !== 'POST' )
          throw new ManifestException( "action $name method must be GET or POST" );
      }
      if ( !self::validClass( $class ) )
        throw new ManifestException( "invalid handler class for action $name" );
      $m->actions[ $name ] = $class;
      $m->methods[ $name ] = $method;
    }

    $m->permissionProvider = $lims['permissionProvider'] ?? false;
    if ( !is_bool( $m->permissionProvider ) )
      throw new ManifestException( 'invalid permissionProvider flag' );
    if ( array_key_exists( 'permissions', $lims ) )
    {
      if ( !is_array( $lims['permissions'] ) || !$lims['permissions'] )
        throw new ManifestException( 'expected named permissions' );
      foreach ( $lims['permissions'] as $name => $spec )
      {
        $key = str_replace( '-', '_', $m->id ) . '.' . $name;
        if ( !is_string( $name ) || strlen( $key ) > 128 ||
             !preg_match( '/^[a-z][a-z0-9_]*(?:[.][a-z][a-z0-9_]*)*$/D', $name ) ||
             !is_array( $spec ) || !is_string( $spec['label'] ?? null ) ||
             trim( $spec['label'] ) === '' || strlen( $spec['label'] ) > 120 ||
             !is_array( $spec['levels'] ?? null ) || !is_array( $spec['actions'] ?? null ) || array_values( $spec['actions'] ) !== $spec['actions'] ||
             array_values( $spec['levels'] ) !== $spec['levels'] ||
             ( !$spec['actions'] && ( $lims['delegationPermission'] ?? null ) !== $name ) )
          throw new ManifestException( 'invalid permission declaration' );
        foreach ( $spec['levels'] as $level )
          if ( !is_int( $level ) || $level < 1 || $level > 5 )
            throw new ManifestException( 'invalid permission level' );
        foreach ( $spec['actions'] as $action )
        {
          if ( !is_string( $action ) || !isset( $m->actions[$action] ) || isset( $m->actionPermissions[$action] ) )
            throw new ManifestException( 'unknown or duplicate permission action' );
          $m->actionPermissions[$action] = $key;
        }
        $m->permissions[$key] = array( 'plugin' => $m->id, 'label' => $spec['label'], 'levels' => $spec['levels'] );
      }
      if ( count( $m->actionPermissions ) !== count( $m->actions ) )
        throw new ManifestException( 'map each action to a permission' );
    }

    $delegation = $lims['delegation'] ?? null;
    if ( !is_array( $delegation ) || array_values( $delegation ) !== $delegation )
      throw new ManifestException( 'declare delegation as a list of action names' );
    foreach ( $delegation as $action )
    {
      if ( !is_string( $action ) || !isset( $m->actions[$action] ) || in_array( $action, $m->delegation, true ) )
        throw new ManifestException( 'delegation must name distinct declared actions' );
      $m->delegation[] = $action;
    }

    if ( array_key_exists( 'delegationPermission', $lims ) )
    {
      $name = $lims['delegationPermission'];
      if ( !$m->delegation || !is_string( $name ) || !isset( $lims['permissions'][$name] ) )
        throw new ManifestException( 'unknown delegation permission' );
      $m->delegationPermission = str_replace( '-', '_', $m->id ) . '.' . $name;
    }

    if ( array_key_exists( 'health', $lims ) )
    {
      if ( !self::validClass( $lims['health'] ) )
        throw new ManifestException( 'invalid health provider class' );
      $m->health = $lims['health'];
    }
    if ( array_key_exists( 'settings', $lims ) )
    {
      if ( !is_string( $lims['settings'] ) || ( $m->methods[$lims['settings']] ?? null ) !== 'GET' )
        throw new ManifestException( 'settings must name a declared GET action' );
      $m->settings = $lims['settings'];
    }

    // One landing link, or a list of them (the first is the plugin's main link)
    $menus = $lims['menu'] ?? null;
    if ( is_array( $menus ) && array_keys( $menus ) === range( 0, count( $menus ) - 1 ) && count( $menus ) > 0 )
      $menus = array_values( $menus );
    elseif ( $menus !== null )
      $menus = array( $menus );
    foreach ( $menus ?? array() as $menu )
    {
      if ( !is_array( $menu ) || !is_string( $menu['section'] ?? null )
           || !is_string( $menu['label'] ?? null ) || !is_string( $menu['action'] ?? null ) )
        throw new ManifestException( 'menu needs section, label and action' );
      $section = $menu['section'];
      if ( !self::isPluginId( $section ) )
        throw new ManifestException( 'invalid menu section ID' );
      $custom = !in_array( $section, self::SECTIONS, true );
      if ( $custom && ( !is_string( $menu['sectionLabel'] ?? null ) || trim( $menu['sectionLabel'] ) === '' ) )
        throw new ManifestException( "unknown menu section $section needs a sectionLabel" );
      if ( trim( $menu['label'] ) === '' )
        throw new ManifestException( 'empty menu label' );
      if ( !isset( $m->actions[ $menu['action'] ] ) )
        throw new ManifestException( "menu action {$menu['action']} is not declared" );
      if ( $m->methods[ $menu['action'] ] !== 'GET' )
        throw new ManifestException( "menu action {$menu['action']} must be a GET action" );
      $entry = array( 'section' => $menu['section'], 'label' => $menu['label'], 'action' => $menu['action'] );
      if ( $custom )
        $entry['sectionLabel'] = trim( $menu['sectionLabel'] );
      $m->menus[] = $entry;
    }
    $m->menu = $m->menus[0] ?? null;

    $stylesheets = $lims['stylesheets'] ?? array();
    if ( !is_array( $stylesheets ) )
      throw new ManifestException( 'stylesheets must be a list' );
    foreach ( $stylesheets as $path )
    {
      if ( !is_string( $path ) || !self::isStylesheetPath( $path ) )
        throw new ManifestException( 'invalid stylesheet path' );
      if ( !is_file( $dir . '/' . $path ) )
        throw new ManifestException( "stylesheet $path is missing" );
      $m->stylesheets[] = $path;
    }

    $scripts = $lims['scripts'] ?? array();
    if ( !is_array( $scripts ) )
      throw new ManifestException( 'scripts must be a list' );
    foreach ( $scripts as $path )
    {
      if ( !is_string( $path ) || !self::isScriptPath( $path ) )
        throw new ManifestException( 'invalid script path' );
      if ( !is_file( $dir . '/' . $path ) )
        throw new ManifestException( "script $path is missing" );
      $m->scripts[] = $path;
    }

    if ( !is_file( $dir . '/vendor/autoload.php' ) )
      throw new ManifestException( 'vendor/autoload.php is missing; build the package with Composer' );

    return $m;
  }
}

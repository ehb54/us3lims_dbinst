<?php
namespace USLIMS\Plugin\Host;

use USLIMS\Plugin\V1\Context;

/** Core's Context, built from server-side state only. */
final class RequestContext implements Context
{
  /** @var string */
  private $pluginId;
  /** @var string */
  private $instanceId;
  /** @var RequestIdentity */
  private $identity;
  private $gate;
  /** @var \mysqli */
  private $db;
  /** @var array{title:string,html:string}|null */
  private $page;
  /** @var string */
  private $csrfToken;
  /** @var string|null */
  private $operationId;
  /** @var string|null */
  private $redirectUrl;
  /** @var callable|null fn( string $password ): ?string */
  private $confirmer;
  /** @var callable|null fn(): string */
  private $stateDir;

  /** @var Registry|null */
  private $registry;

  public function __construct( string $pluginId, string $instanceId, int $loginId, \mysqli $db,
                               string $csrfToken = '', ?string $operationId = null, ?callable $confirmer = null,
                               ?callable $stateDir = null, ?Registry $registry = null,
                               ?int $investigatorId = null, ?string $actorToken = null,
                               ?int $selectedId = null, bool $unmanaged = true )
  {
    $this->registry    = $registry;
    $this->confirmer   = $confirmer;
    $this->stateDir    = $stateDir;
    $this->pluginId    = $pluginId;
    $this->instanceId  = $instanceId;
    $this->identity    = new RequestIdentity( $db, $loginId, $investigatorId ?? $loginId, $actorToken );
    if ( $registry )
      $this->gate = new PermissionGate( $registry, $db, $this->identity, $selectedId, $unmanaged );
    $this->db          = $db;
    $this->csrfToken   = $csrfToken;
    $this->operationId = $operationId;
  }

  public function instanceId(): string
  {
    return $this->instanceId;
  }

  public function licenseCoverage(): ?array
  {
    return $this->registry ? $this->registry->licenseCoverage( $this->pluginId ) : null;
  }

  public function loginId(): int
  {
    return $this->identity->loginId();
  }

  public function investigatorId(): int { return $this->identity->investigatorId(); }
  public function isDelegated(): bool { return $this->investigatorId() !== $this->loginId(); }
  public function currentUser(): array { return $this->identity->currentUser(); }
  public function investigator(): array { return $this->identity->investigator(); }
  public function userLevel(): int { return $this->currentUser()['userlevel']; }
  public function hasActorSession(): bool { return $this->identity->hasActorSession(); }
  public function callAsActor( string $procedure, array $args = array() ): array
  {
    return $this->identity->callAsActor( $procedure, $args );
  }

  public function can( string $permission ): bool
  {
    return $this->gate && $this->gate->can( $permission );
  }

  public function permissionCatalog(): array
  {
    return $this->registry ? $this->registry->permissionCatalog() : array();
  }

  public function allowsAction( Manifest $manifest, string $action ): bool
  {
    return $this->gate && $this->gate->allows( $manifest, $action );
  }

  public function db(): \mysqli
  {
    return $this->db;
  }

  public function actionUrl( string $action, array $params = array() ): string
  {
    return 'plugin.php?' . http_build_query( array( 'plugin' => $this->pluginId, 'action' => $action ) + $params, '', '&' );
  }

  /** Checks the destination with the session's selection. A link is never an authorization grant. */
  public function destinationUrl( string $id, string $action, array $params = array() ): ?string
  {
    $plugin = $this->registry ? $this->registry->available( $id ) : null;
    if ( !$plugin || ( $plugin->manifest->methods[$action] ?? null ) !== 'GET' || !$this->allowsAction( $plugin->manifest, $action ) )
      return null;
    return 'plugin.php?' . http_build_query( array( 'plugin' => $id, 'action' => $action ) + $params, '', '&' );
  }

  /** The GET action owns its technical check. Never load an unavailable package. */
  public function destinationReady( string $id, string $action, array $needs = array() ): bool
  {
    if ( $this->destinationUrl( $id, $action ) === null )
      return false;
    try
    {
      $plugin = $this->registry->available( $id );
      require_once $plugin->manifest->dir . '/vendor/autoload.php';
      $class = $plugin->manifest->actions[$action];
      if ( !method_exists( $class, 'ready' ) )
        return false;
      // PHP accepts extra arguments on user functions. Reject a partial contract
      // before a handler can accidentally ignore a required workflow check.
      $method = new \ReflectionMethod( $class, 'ready' );
      if ( !$method->isPublic() || !$method->isStatic() || $method->getNumberOfParameters() !== 3 ||
           (string) $method->getReturnType() !== 'bool' )
        throw new \UnexpectedValueException( 'Bad readiness signature' );
      $types = array( 'mysqli', 'string', 'array' );
      foreach ( $method->getParameters() as $index => $param )
        if ( (string) $param->getType() !== $types[$index] || $param->isPassedByReference() || $param->isVariadic() )
          throw new \UnexpectedValueException( 'Bad readiness parameter' );
      return $class::ready( $this->db, $this->registry->state()->dir() . '/data/' . $id, $needs ) === true;
    }
    catch ( \Throwable $e )
    {
      error_log( "lims plugins: readiness failed for $id/$action" );
      return false;
    }
  }

  /** Only a recent successful check from this installed version counts. */
  public function workerReady( string $id, string $worker ): bool
  {
    $plugin = $this->registry ? $this->registry->available( $id ) : null;
    if ( !$plugin || !Manifest::isActionName( $worker ) )
      return false;
    $file = $this->registry->state()->dir() . "/data/$id/worker-$worker.json";
    $status = json_decode( (string) @file_get_contents( $file ), true );
    if ( !is_int( $status['time'] ?? null ) || $status['time'] <= 0 )
      return false;
    $age = $this->registry->now() - $status['time'];
    return $age >= 0 && $age <= 300 && ( $status['version'] ?? null ) === $plugin->version;
  }

  public function renderPage( string $title, string $contentHtml ): void
  {
    $this->page = array( 'title' => $title, 'html' => $contentHtml );
  }

  /** @return array{title:string,html:string}|null */
  public function page(): ?array
  {
    return $this->page;
  }

  public function csrfField(): string
  {
    return "<input type='hidden' name='csrf_token' value='" . htmlspecialchars( $this->csrfToken, ENT_QUOTES ) . "' />";
  }

  public function operationIdField(): string
  {
    $b = random_bytes( 16 );
    $b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
    $b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
    $id = vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
    return "<input type='hidden' name='operationID' value='$id' />";
  }

  public function operationId(): ?string
  {
    return $this->operationId;
  }

  public function redirect( string $action, array $params = array() ): void
  {
    $this->redirectUrl = $this->actionUrl( $action, $params );
  }

  public function confirmIdentity( string $password ): ?string
  {
    if ( $this->confirmer === null || $password === '' )
      return null;
    $method = ( $this->confirmer )( $password );
    return $method === 'password' || $method === 'pam' ? $method : null;
  }

  public function stateDir(): string
  {
    if ( $this->stateDir === null )
      throw new \RuntimeException( 'no plugin state directory' );
    return ( $this->stateDir )();
  }

  public function redirectUrl(): ?string
  {
    return $this->redirectUrl;
  }
}

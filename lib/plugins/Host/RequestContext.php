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
  /** @var int */
  private $loginId;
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

  public function __construct( string $pluginId, string $instanceId, int $loginId, \mysqli $db,
                               string $csrfToken = '', ?string $operationId = null, ?callable $confirmer = null,
                               ?callable $stateDir = null )
  {
    $this->confirmer   = $confirmer;
    $this->stateDir    = $stateDir;
    $this->pluginId    = $pluginId;
    $this->instanceId  = $instanceId;
    $this->loginId     = $loginId;
    $this->db          = $db;
    $this->csrfToken   = $csrfToken;
    $this->operationId = $operationId;
  }

  public function instanceId(): string
  {
    return $this->instanceId;
  }

  public function loginId(): int
  {
    return $this->loginId;
  }

  public function db(): \mysqli
  {
    return $this->db;
  }

  public function actionUrl( string $action, array $params = array() ): string
  {
    return 'plugin.php?' . http_build_query( array( 'plugin' => $this->pluginId, 'action' => $action ) + $params, '', '&' );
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

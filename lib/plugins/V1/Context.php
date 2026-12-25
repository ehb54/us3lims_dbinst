<?php
namespace USLIMS\Plugin\V1;

/**
 * Trusted request state core passes to a plugin action.
 */
interface Context
{
  /** Stable per-instance ID from the instance's plugin settings. */
  public function instanceId(): string;

  /**
   * This plugin's cover under the instance's active license key: the end as a UTC Unix time and
   * the SHA-256 of the key. Null when no active key covers it. Since revision 2.
   *
   * @return array{expiresAt:int,digest:string}|null
   */
  public function licenseCoverage(): ?array;

  /** The signed-in person's actual loginID; never a delegated investigator. */
  public function loginId(): int;

  /** Data subject for this plugin. Actor-only packages always work as loginId(). */
  public function investigatorId(): int;
  public function isDelegated(): bool;

  /** @return array{personID:int,fname:string,lname:string,userlevel:int} Current actor, including effective level. */
  public function currentUser(): array;
  /** @return array{personID:int,fname:string,lname:string} No authority is inherited from the subject. */
  public function investigator(): array;
  public function userLevel(): int;

  /** Check a fully qualified permission for the actor. Unknown keys are denied. */
  public function can( string $permission ): bool;
  /** Installed permission keys mapped to plugin, label and default levels. */
  public function permissionCatalog(): array;

  /** Whether the instance sign-in supplied a database actor session. */
  public function hasActorSession(): bool;
  /** Call a fixed token-first procedure. Pass only the remaining positional arguments. */
  public function callAsActor( string $procedure, array $args = array() ): array;

  /** Available GET destination, its technical prerequisites, and a version-matched worker heartbeat. */
  public function destinationUrl( string $id, string $action, array $params = array() ): ?string;
  public function destinationReady( string $id, string $action, array $needs = array() ): bool;
  public function workerReady( string $id, string $worker ): bool;

  /** The instance's existing database connection. */
  public function db(): \mysqli;

  /** Relative URL of another action of the same plugin. */
  public function actionUrl( string $action, array $params = array() ): string;

  /**
   * Show HTML content inside the LIMS page layout once the handler returns.
   * Set the status code with http_response_code() first if it is not 200.
   */
  public function renderPage( string $title, string $contentHtml ): void;

  /** The host's hidden form fields, including CSRF and any investigator binding, for every form that posts to a POST action. */
  public function csrfField(): string;

  /** A hidden field with a new operation ID, so a repeated submission can return the first result. */
  public function operationIdField(): string;

  /** The posted operation ID of a POST action, or null when none or a malformed one was sent. */
  public function operationId(): ?string;

  /** Answer with a 303 to another action of the same plugin once the handler returns, instead of a page. */
  public function redirect( string $action, array $params = array() ): void;

  /**
   * Confirms that $password is the signed-in person's own credential (loginId(), never a
   * delegated investigator), checked as sign-in checks it, on an activated and enabled account.
   * Returns how it was confirmed, 'password' or 'pam', or null when it was not. It changes
   * neither the session nor the database; a refusal's reason goes to the server log only.
   */
  public function confirmIdentity( string $password ): ?string;

  /**
   * This plugin's directory for its own files on this instance: outside the code tree, kept
   * across upgrades, and shared by the web server and the deployment account. Created on first use.
   */
  public function stateDir(): string;
}

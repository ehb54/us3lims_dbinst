<?php
namespace USLIMS\Plugin\V1;

/** Inputs for instance-wide checks. No session, form, redirect or page operations. */
final class DiagnosticContext
{
  private $instanceId;
  private $loginId;
  private $db;
  private $stateDir;

  public function __construct( string $instanceId, int $loginId, \mysqli $db, string $stateDir )
  {
    $this->instanceId = $instanceId;
    $this->loginId = $loginId;
    $this->db = $db;
    $this->stateDir = $stateDir;
  }

  public function instanceId(): string { return $this->instanceId; }
  public function loginId(): int { return $this->loginId; }
  public function db(): \mysqli { return $this->db; }
  public function stateDir(): string { return $this->stateDir; }
}

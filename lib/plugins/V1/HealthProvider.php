<?php
namespace USLIMS\Plugin\V1;

/** Optional, read-only checks for the instance administrator. No output or secrets. */
interface HealthProvider
{
  /** @return array[] Each check has a label, status (ok, warning or error) and message. */
  public function checks( DiagnosticContext $context ): array;
}

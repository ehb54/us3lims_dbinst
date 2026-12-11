<?php
// Who may view and cancel jobs, decided by the instance database for the signed-in person.
// The pages pass the sign-in token opened at login ($_SESSION['actor_token']); a missing or
// expired token is refused. The rule itself lives in job_view_scope() and job_cancel_decision().

require_once __DIR__ . '/report_authority.php';

// The first result set of a CALL as rows, or null when the call failed.
function job_authority_call( $link, $dbname, $proc, $types, array $args )
{
  $sets = report_authority_call( $link, $dbname, $proc, $types, $args );
  return $sets[0] ?? null;
}

// The jobs the signed-in person may list: 'own' (submitter or investigator), 'instance', 'host' (this
// instance, and other instances where the host runs several), or null for none. Listing only: a job of
// another instance is never cancelled, whatever the scope.
function job_view_scope( $link, $dbname )
{
  $rows = job_authority_call( $link, $dbname, 'job_view_scope', 's', array( report_authority_token() ) );
  $scope = $rows && (int) $rows[0]['status'] === 0 ? $rows[0]['scope'] : null;
  // The host scope lists other instances' jobs: level 5 is not enough once the host names its operators
  if ( $scope === 'host' )
  {
    require_once __DIR__ . '/host_operator.php';
    if ( !is_host_operator( (array) ( $_SESSION ?? array() ) ) )
      $scope = 'instance';
  }
  return $scope;
}

// Whether the signed-in person may cancel a job of this instance. Name the HPC request, the dispatch
// request or both. $audit = true records the decision, for the moment the page acts on it.
// Returns array( 'allowed' => bool, 'scope' => ?string, 'reason' => ?string ).
function job_cancel_decision( $link, $dbname, $hpcRequestID, $dispatchRequestID, $audit = false )
{
  $hpc  = $hpcRequestID === null ? null : (int) $hpcRequestID;
  $disp = $dispatchRequestID === null ? null : (int) $dispatchRequestID;
  $rows = job_authority_call( $link, $dbname, 'job_cancel_decision', 'siii',
                              array( report_authority_token(), $hpc, $disp, $audit ? 1 : 0 ) );
  if ( ! $rows )
    return array( 'allowed' => false, 'scope' => null, 'reason' => 'unavailable' );
  return array( 'allowed' => (int) $rows[0]['status'] === 0, 'scope' => $rows[0]['scope'], 'reason' => $rows[0]['reason'] );
}

// Keeps the level the instance database reports for the sign-in token (the stored level raised by groups)
// as the session's level, and the stored one beside it. Returns the effective level, or null and leaves
// the session unchanged when the database cannot say.
function login_apply_effective_level( $link, $dbname, $token )
{
  $rows = job_authority_call( $link, $dbname, 'account_effective_level', 's', array( (string) $token ) );
  if ( ! $rows || (int) $rows[0]['status'] !== 0 || $rows[0]['effective_level'] === null )
    return null;
  $_SESSION['stored_userlevel'] = (int) $rows[0]['stored_level'];
  $_SESSION['userlevel']        = (int) $rows[0]['effective_level'];
  return $_SESSION['userlevel'];
}

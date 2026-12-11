<?php
// Metascheduler intake for the submit pages. A submission to an active pool
// records each HPC request it creates together with its dispatch row in one
// instance-database transaction; the dispatch worker submits them later.
// require_cluster.php decides which submissions come here; a manually chosen
// cluster never does, and every function here is a no-op for it.

include_once $class_dir . 'dispatch_ledger.php';

function dispatch_intake_active()
{
  return ! empty( $_SESSION['cluster']['dispatch'] );
}

// Whether this page recorded and committed a dispatch submission.
function dispatch_intake_received()
{
  return ! empty( $GLOBALS['dispatch_intake_committed'] );
}

// The submission's key, fixed before any request ID exists: an autoflow stage
// occurrence set by submitone.php, else a nonce made once per selection.
function dispatch_intake_nonce()
{
  if ( ! empty( $_SESSION['dispatch_intake_key'] ) )
    return $_SESSION['dispatch_intake_key'];
  if ( empty( $_SESSION['cluster']['nonce'] ) )
    $_SESSION['cluster']['nonce'] = bin2hex( random_bytes( 16 ) );
  return $_SESSION['cluster']['nonce'];
}

// Whether the person submitting may have this analysis recorded, decided by the instance database:
// a web page asks job_submit_authorize about its sign-in token and the investigator whose data it
// runs; an autoflow stage has no sign-in, so its submitter must still be an active account. Returns
// array( 'submitterID' => id ) or array( 'error' => the message for the page ).
function dispatch_intake_authorize( $link, $dbname )
{
  $refused = array( 'error' => 'You may not submit this analysis, so nothing was submitted.' );
  $unreadable = array( 'error' => 'Your authorization could not be checked, so nothing was submitted.' );

  if ( $GLOBALS['is_cli'] ?? false )
  {
    include_once $GLOBALS['class_dir'] . 'dispatch_authorization.php';
    $person = dispatch_load_person_authorization( $link, $dbname, (int) ( $_SESSION['loginID'] ?? 0 ) );
    if ( $person === false )
      return $unreadable;
    if ( $person === null || empty( $person['active'] ) )
      return array( 'error' => "The submitter's account is not active, so nothing was submitted." );
    return array( 'submitterID' => (int) $_SESSION['loginID'] );
  }

  include_once __DIR__ . '/job_authority.php';
  $investigator = isset( $_SESSION['id'] ) ? (int) $_SESSION['id'] : null;
  $experiment   = null;
  $rows = job_authority_call( $link, $dbname, 'job_submit_authorize', 'sii',
                              array( job_authority_token(), $investigator, $experiment ) );
  if ( ! $rows )
    return $unreadable;
  if ( (int) $rows[0]['status'] !== 0 )
  {
    error_log( "dispatch intake: job_submit_authorize refused: " . ( $rows[0]['reason'] ?? 'unknown' ) );
    return $refused;
  }
  return array( 'submitterID' => (int) $rows[0]['submitterID'] );
}

// Start this page's intake for the analysis $input (its payload, which
// identifies it apart from request IDs). Returns array( 'receipt' => rows )
// for a submission already received with the same input, array( 'error' => )
// when its key was used for different input, else array() after opening the
// transaction that will hold every request this page creates.
function dispatch_intake_begin( $link, $dbname, array $input )
{
  $authorized = dispatch_intake_authorize( $link, $dbname );
  if ( isset( $authorized['error'] ) )
  {
    unset( $_SESSION['cluster'] );
    return array( 'error' => $authorized['error'] );
  }
  $GLOBALS['dispatch_intake_submitter'] = $authorized['submitterID'];
  unset( $input['cluster'] );
  $checksum = hash( 'sha256', json_encode( $input ) );
  $GLOBALS['dispatch_intake_pool'] = $_SESSION['cluster']['shortname'];
  $prior = dispatch_intake_existing( $link, $dbname, $_SESSION['loginID'], dispatch_intake_nonce() );
  if ( $prior )
  {
    unset( $_SESSION['cluster'] );
    if ( $prior[0]['intakeChecksum'] !== $checksum )
      return array( 'error' => 'This submission key was already used for a different analysis; nothing was submitted.' );
    $GLOBALS['dispatch_intake_committed'] = true;
    return array( 'receipt' => $prior );
  }
  $GLOBALS['dispatch_intake_rows'] = array();
  $GLOBALS['dispatch_intake_errors'] = array();
  $GLOBALS['dispatch_intake_checksum'] = $checksum;
  mysqli_begin_transaction( $link );
  return array();
}

// Whether the service account can read a file the web server wrote and write
// its directory, where staging finalizes the archive and the job script.
function dispatch_intake_worker_can_read( $path )
{
  if ( ! is_file( $path ) || ! is_readable( $path ) )
    return false;
  $us3 = function_exists( 'posix_getpwnam' ) ? posix_getpwnam( 'us3' ) : false;
  if ( ! $us3 )
    return true;
  foreach ( array( $path, dirname( $path ) ) as $p )
  {
    $mode = fileperms( $p );
    $group = function_exists( 'posix_getgrgid' ) ? posix_getgrgid( filegroup( $p ) ) : false;
    $in_group = filegroup( $p ) === $us3['gid'] || ( $group && in_array( 'us3', $group['members'], true ) );
    $need = $p === $path ? 4 : 3;
    $have = fileowner( $p ) === $us3['uid'] ? ( $mode >> 6 ) & 7
          : ( $in_group ? ( $mode >> 3 ) & 7 : $mode & 7 );
    if ( ( $have & $need ) !== $need )
      return false;
  }
  return true;
}

// Record one request the page created from its XML $filename. A failure
// clears $files_ok and is added to the page's $missit_msg.
function dispatch_intake_note( $link, $dbname, $HPCAnalysisRequestID, $filename, &$files_ok, &$missit_msg )
{
  if ( ! dispatch_intake_active() || ! $files_ok )
    return;
  dispatch_last_error( '' );
  $error = dispatch_intake_add( $link, $dbname, $HPCAnalysisRequestID, $filename );
  if ( $error !== '' )
  {
    $files_ok = false;
    $missit_msg .= '<br/>' . htmlspecialchars( $error, ENT_QUOTES );
    ## gridctl's notice names this, not an unrelated notice from a page included later.
    if ( $GLOBALS['is_cli'] ?? false )
      $GLOBALS['gridctl_submission_failure_reason'] = rtrim( $error, '.' )
        . ( dispatch_last_error() !== '' ? ': ' . dispatch_last_error() : '' );
  }
}

// Record one request; returns an error message, or '' on success.
function dispatch_intake_add( $link, $dbname, $HPCAnalysisRequestID, $filename )
{
  global $is_cli, $ID;

  if ( ! dispatch_intake_worker_can_read( $filename ) )
    return "The analysis input $filename cannot be used by the submission service; nothing was submitted.";
  $nonce = dispatch_intake_nonce();
  list( $id, $created ) = dispatch_intake( $link, $dbname, array(
    'logicalKey'           => dispatch_intake_key( $dbname, $_SESSION['loginID'], $nonce,
                                                   count( $GLOBALS['dispatch_intake_rows'] ) ),
    'HPCAnalysisRequestID' => $HPCAnalysisRequestID,
    'autoflowAnalysisID'   => ( $is_cli && ! empty( $ID ) ) ? (int) $ID : null,
    'stageName'            => $is_cli ? 'autoflow' : 'interactive',
    'parentBatchKey'       => dispatch_intake_batch_key( $dbname, $_SESSION['loginID'], $nonce ),
    'batchSealed'          => 0,
    'submitterID'          => $GLOBALS['dispatch_intake_submitter'] ?? $_SESSION['loginID'],
    'investigatorID'       => $_SESSION['id'],
    'pool'                 => $_SESSION['cluster']['shortname'],
    'inputRef'             => $filename,
    'inputChecksum'        => hash_file( 'sha256', $filename ),
    'intakeChecksum'       => $GLOBALS['dispatch_intake_checksum'],
    'priorityDirective'    => function_exists( 'priority_nice_string' ) ? priority_nice_string() : '',
  ) + dispatch_intake_wait_settings() );
  if ( $id <= 0 )
    return 'The request could not be recorded for dispatch; nothing was submitted.';
  if ( ! $created )
    return 'This submission was already received.';
  $GLOBALS['dispatch_intake_rows'][] = array( 'dispatchRequestID' => $id, 'HPCAnalysisRequestID' => $HPCAnalysisRequestID );
  return '';
}

// The installation's wait notification and maximum dispatch wait, in seconds.
function dispatch_intake_wait_settings()
{
  return array(
    'notify_seconds'   => isset( $GLOBALS['global_dispatch_notify_seconds'] )
                          ? (int) $GLOBALS['global_dispatch_notify_seconds'] : 3600,
    'deadline_seconds' => isset( $GLOBALS['global_dispatch_max_wait_seconds'] )
                          ? (int) $GLOBALS['global_dispatch_max_wait_seconds'] : 86400,
  );
}

// Finish the page's intake: with $files_ok, seal the requests as one
// submission (a batch when there are several), point an autoflow stage at its
// request, and commit; otherwise roll every one of them back. Returns
// $files_ok as it stands after the intake. A no-op for a direct submission.
function dispatch_intake_close( $link, $dbname, $files_ok, &$missit_msg )
{
  global $is_cli, $ID;

  if ( ! dispatch_intake_active() )
    return $files_ok;
  $rows = $GLOBALS['dispatch_intake_rows'];
  $ok = $files_ok && $rows;
  $nonce = dispatch_intake_nonce();
  dispatch_last_error( '' );
  if ( $ok && count( $rows ) === 1 )
    $ok = dispatch_affected( $link, "UPDATE `$dbname`.dispatch_request SET parentBatchKey = NULL WHERE parentBatchKey = ?",
                             's', array( dispatch_intake_batch_key( $dbname, $_SESSION['loginID'], $nonce ) ) ) === 1;
  ## By primary key: a LEFT(logicalKey) match scanned the table and waited on other pages' open intakes.
  if ( $ok )
  {
    $ids = array_map( 'intval', array_column( $rows, 'dispatchRequestID' ) );
    $ok = dispatch_affected( $link, "UPDATE `$dbname`.dispatch_request SET batchSealed = 1 WHERE dispatchRequestID IN ("
                             . implode( ',', $ids ) . ")" ) === count( $rows );
  }
  ## The stage holds as READY until the worker reports acceptance or failure.
  if ( $ok && $is_cli && ! empty( $ID ) )
    $ok = dispatch_affected( $link, "UPDATE `$dbname`.autoflowAnalysis SET currentHPCARID = ?, status = 'READY',
                                     statusMsg = 'Analysis received; waiting for dispatch' WHERE requestID = ?",
                             'ii', array( (int) $rows[0]['HPCAnalysisRequestID'], (int) $ID ) ) >= 0;
  ## A failed statement is already closed, so mysqli_error() no longer has its error.
  $db_error = $ok ? '' : ( mysqli_error( $link ) !== '' ? mysqli_error( $link ) : dispatch_last_error() );
  $ok ? mysqli_commit( $link ) : mysqli_rollback( $link );
  if ( ! $ok && $files_ok )
  {
    $missit_msg .= '<br/>The analysis could not be recorded for dispatch; nothing was submitted.';
    ## gridctl's notice names this, not an unrelated notice from a page included later.
    if ( $is_cli )
      $GLOBALS['gridctl_submission_failure_reason'] = 'the analysis could not be recorded for dispatch'
                                                    . ( $db_error !== '' ? ": $db_error" : '' );
  }
  $GLOBALS['dispatch_intake_committed'] = $ok;
  unset( $_SESSION['cluster'] );
  return $ok;
}

function dispatch_intake_title( $title )
{
  return dispatch_intake_received() ? str_replace( 'Submitted', 'Received', $title ) : $title;
}

// The receipt shown once the submission is committed: received, not yet submitted to a scheduler.
function dispatch_intake_receipt_html( array $rows, $pool )
{
  $ids = array();
  foreach ( $rows as $r )
    $ids[] = (int) $r['dispatchRequestID'];
  $pool = htmlspecialchars( (string) $pool, ENT_QUOTES );
  $which = count( $ids ) === 1 ? "Dispatch request {$ids[0]}"
         : count( $ids ) . ' dispatch requests (' . implode( ', ', $ids ) . ')';
  return "<pre>\n  Analysis received. Checking available resources in '$pool'.\n"
       . "  $which. The queue page shows where it is submitted.\n";
}

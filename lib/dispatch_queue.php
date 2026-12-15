<?php
// Metascheduler requests on the queue pages: those not yet handed to the job
// monitor are listed from their dispatch rows, with the state's message and a
// cancel action that follows the dispatch claim rules. Accepted jobs appear
// in the existing job list and are cancelled through its Delete action.

include_once $class_dir . 'dispatch_ledger.php';
include_once $class_dir . 'dispatch_messages.php';
include_once __DIR__ . '/job_authority.php';

// States listed here; MONITORED and CLOSED jobs are in the job list.
function dispatch_queue_states()
{
  return array( 'PENDING', 'ASSESSING', 'WAITING', 'BLOCKED', 'STAGING', 'SUBMITTING', 'SUBMISSION_UNKNOWN',
                'ACCEPTED', 'FAILED', 'EXPIRED', 'CANCELLED' );
}

// Finished without a job: listed for a day after they finish, so the submitter sees why.
function dispatch_queue_finished_states()
{
  return array( 'FAILED', 'EXPIRED', 'CANCELLED' );
}

// The most requests one page lists.
const DISPATCH_QUEUE_MAX_ROWS = 500;

// What a state means for the submitter, escaped. Operators (level 4 and up)
// also see the recorded detail, correlated by request and attempt.
function dispatch_queue_message( array $row )
{
  $text = htmlspecialchars( dispatch_public_message( $row ), ENT_QUOTES );
  if ( (int) $_SESSION['userlevel'] >= 4 && (string) $row['reason'] !== '' )
    $text .= "<br/><span class='operator_detail'>Request " . (int) $row['dispatchRequestID']
           . ( ! empty( $row['attemptToken'] ) ? ', attempt ' . htmlspecialchars( $row['attemptToken'], ENT_QUOTES ) : '' )
           . ': ' . htmlspecialchars( (string) $row['reason'], ENT_QUOTES ) . '</span>';
  return $text;
}

// This instance's dispatch requests the viewer may see, as the database decides: those they submitted
// or are the investigator of (level 2), or every one in the instance (level 3 and up). The newest $max, oldest first, plus
// one more when there are older ones; or only request $id.
function dispatch_queue_rows( $link, $dbname, $id = null, $max = DISPATCH_QUEUE_MAX_ROWS )
{
  if ( ! dispatch_db_name_ok( $dbname ) || ! dispatch_rows( $link, "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'dispatch_request'", 's', array( $dbname ) ) )
    return array();
  $states = "'" . implode( "','", array_diff( dispatch_queue_states(), dispatch_queue_finished_states() ) ) . "'";
  $done   = "'" . implode( "','", dispatch_queue_finished_states() ) . "'";
  $scope = job_view_scope( $link, $dbname );
  if ( $scope === null )
    return array();
  $own = $scope === 'own';
  $types = ( $own ? 'ii' : '' ) . ( $id !== null ? 'i' : '' );
  $args = array_merge( $own ? array( (int) $_SESSION['loginID'], (int) $_SESSION['loginID'] ) : array(),
                       $id !== null ? array( (int) $id ) : array() );
  $rows = dispatch_rows( $link, "SELECT r.dispatchRequestID, r.HPCAnalysisRequestID, r.pool, r.state, r.reason, r.reasonCode,
        r.selectedCluster, r.retryAt, r.deadlineAt, r.createdAt, r.cancelRequested, r.parentBatchKey, r.notifiedAt,
        (SELECT schedulerJobID FROM `$dbname`.dispatch_attempt a WHERE a.dispatchRequestID = r.dispatchRequestID
          AND a.phase = 'ACCEPTED' LIMIT 1) AS schedulerJobID,
        (SELECT attemptToken FROM `$dbname`.dispatch_attempt a WHERE a.dispatchRequestID = r.dispatchRequestID
          ORDER BY attemptID DESC LIMIT 1) AS attemptToken,
        h.analType
      FROM `$dbname`.dispatch_request r
      LEFT JOIN `$dbname`.HPCAnalysisRequest h ON h.HPCAnalysisRequestID = r.HPCAnalysisRequestID
      WHERE ( r.state IN ($states) OR ( r.state IN ($done) AND r.updatedAt >= UTC_TIMESTAMP() - INTERVAL 1 DAY ) )"
      . ( $own ? ' AND ( r.submitterID = ? OR r.investigatorID = ? )' : '' ) . ( $id !== null ? ' AND r.dispatchRequestID = ?' : '' ) . "
      ORDER BY r.createdAt DESC, r.dispatchRequestID DESC LIMIT " . ( (int) $max + 1 ), $types, $args );
  // The cancel button follows the database's answer for each request, asked without recording it
  foreach ( $rows as &$r )
    $r['mayCancel'] = ! in_array( $r['state'], dispatch_queue_finished_states(), true ) && (int) $r['cancelRequested'] === 0
                      && job_cancel_decision( $link, $dbname, null, (int) $r['dispatchRequestID'] )['allowed'];
  unset( $r );
  return array_reverse( $rows );
}

function dispatch_queue_may_cancel( array $row )
{
  return ! empty( $row['mayCancel'] );
}

function dispatch_queue_html( array $rows, $max = DISPATCH_QUEUE_MAX_ROWS )
{
  if ( ! $rows )
    return '';
  ## dispatch_queue_rows() returns one more than $max when older requests are not listed.
  $more = count( $rows ) > $max;
  if ( $more )
    $rows = array_slice( $rows, -$max );
  $html = "<h4>Waiting for dispatch</h4>\n"
        . ( $more ? "<p class='dispatch_queue_more'>Only the newest $max requests are listed.</p>\n" : '' )
        . "<table class='dispatch_queue'>\n"
        . "<tr><th>Request</th><th>Pool</th><th>Type</th><th>Received (UTC)</th><th>Status</th><th></th></tr>\n";
  foreach ( $rows as $r )
  {
    $id = (int) $r['dispatchRequestID'];
    $button = dispatch_queue_may_cancel( $r )
      ? "<form action='queue_viewer.php' method='post'>"
        . "<input type='hidden' name='dispatchRequestID' value='$id' />"
        . "<input type='hidden' name='csrf_token' value='" . csrf_token() . "' />"
        . "<input type='submit' name='dispatch_cancel' value='Cancel' /></form>"
      : '';
    $html .= "<tr class='dispatch_" . strtolower( $r['state'] ) . "' data-dispatch-id='$id'>"
           . "<td>" . (int) $r['HPCAnalysisRequestID'] . "</td>"
           . "<td>" . htmlspecialchars( $r['pool'], ENT_QUOTES ) . "</td>"
           . "<td>" . htmlspecialchars( (string) $r['analType'], ENT_QUOTES ) . "</td>"
           . "<td>" . htmlspecialchars( $r['createdAt'], ENT_QUOTES ) . "</td>"
           . "<td class='dispatch_message'>" . dispatch_queue_message( $r ) . "</td>"
           . "<td>$button</td></tr>\n";
  }
  return $html . "</table>\n";
}

// The queue page's cancel action for a dispatch request; the database must allow the viewer to cancel
// it, and the decision is recorded. Returns the ledger's answer, or 'denied'.
function dispatch_queue_cancel( $link, $dbname, $id )
{
  if ( ! job_cancel_decision( $link, $dbname, null, (int) $id, true )['allowed'] )
    return 'denied';
  return dispatch_request_cancel( $link, $dbname, (int) $id );
}

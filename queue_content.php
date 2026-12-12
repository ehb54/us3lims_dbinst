<?php
/*
 * queue_content.php
 *
 * Creates the content for the LIMS3 queue viewer. Updated by Ajax.
 *
 */
include_once 'checkinstance.php';

if ( $_SESSION['userlevel'] < 2 )
{
  header('Location: index.php');
  exit();
}

$start_time = dt_now();

include_once 'config.php';
include_once 'db.php';
include_once 'lib/utility.php';
include_once 'lib/job_authority.php';
include_once 'lib/dispatch_queue.php';

// Metascheduler requests waiting for dispatch come first, from their dispatch rows.
echo dispatch_queue_html( dispatch_queue_rows( $link, $dbname ) );

// Handle both mysqli exception and false-return modes. Log connection
// diagnostics server-side and keep credentials out of the response.
$globaldb       = false;
$globaldb_error = '';

try
{
  $globaldb = mysqli_connect( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
  if ( ! $globaldb )
    $globaldb_error = mysqli_connect_error();
}
catch ( mysqli_sql_exception $e )
{
  $globaldb_error = $e->getMessage();
}

if ( ! $globaldb )
{
  error_log( "queue_content.php: cannot connect to global database "
             . "$globaldbname on $globaldbhost as $globaldbuser: $globaldb_error" );
  echo "<p>Cannot open the global database. See the server error log.</p>\n";
  return;
}

// What the signed-in person may list, as the database decides: their own jobs, this instance's, or (host
// operator, multi-tenant host only) every instance's.
$scope = job_view_scope( $link, $dbname );
if ( $scope === null )
{
  echo "<p>You have no access to the queue.</p>\n";
  return;
}
// A single-tenant deployment never lists other instances, whatever the scope.
$is_local_deploy = is_single_tenant_deployment() || $scope !== 'host';

// Two clusters can reuse a job number, so rows are keyed by gfac.analysis id
// and matched to their result by request where it is recorded.
$request = gfac_analysis_has_request_id( $globaldb ) ? 'analysis.HPCAnalysisRequestID' : 'NULL';
$columns = "analysis.id, analysis.gfacID, analysis.us3_db, analysis.cluster, analysis.status,"
         . " analysis.metaschedulerClusterExecuting, $request";
$query  = "SELECT $columns FROM analysis ";
if ( $is_local_deploy ) {
  $query .= "WHERE us3_db = '$dbname' ";
}

if ( $scope === 'own' ) {
    $submitterGUID = preg_replace( '/^.*_/', '', $_SESSION["user_id"] );
    $query =
        "SELECT $columns"
        . " FROM gfac.analysis"
        . " INNER JOIN $dbname.HPCAnalysisResult ON " . gfac_result_match( $globaldb, "$dbname.HPCAnalysisResult" )
        . " INNER JOIN $dbname.HPCAnalysisRequest ON $dbname.HPCAnalysisResult.HPCAnalysisRequestID = $dbname.HPCAnalysisRequest.HPCAnalysisRequestID"
        . " WHERE analysis.us3_db = '$dbname' AND ( $dbname.HPCAnalysisRequest.submitterGUID = '$submitterGUID' OR $dbname.HPCAnalysisRequest.investigatorGUID = '$submitterGUID' )"
        . " "
        ;
}

$query .= "ORDER BY time ";
$result = mysqli_query( $globaldb, $query )
          or die( "Query failed : $query<br />" . mysqli_error($globaldb));
if ( mysqli_num_rows( $result ) == 0 )
{
    if ( $_SESSION['userlevel'] < 4 ) {
        if ( $_SESSION['userlevel'] == 2 ) {
            echo "<p>You have no <b>$dbname</b> jobs currently queued, running or completing.</p>\n";
        } else {
            echo "<p>No <b>$dbname</b> jobs are currently queued, running or completing.</p>\n";
        }
    } else {
        echo "<p>No jobs are currently queued, running or completing.</p>\n";
    }
  return;
}

// Get all the info from the global db at once to avoid switching more than necessary
$global_info = array();
$global_clusters = [];
$global_clusters_executing = [];
$gfac_IDs_per_db = array();
$global_jobs = [];
while ( list( $analysisID, $gfacID, $us3_db, $cluster, $status, $clusterExecuting, $requestID ) = mysqli_fetch_array( $result ) ) {
    // us3_db is put into SQL as a database name: only names the job monitor accepts.
    if ( ! preg_match( '/^uslims3_[A-Za-z0-9_]+\z/', (string) $us3_db ) ) continue;
    $gfac_IDs_per_db[$us3_db][] = (string)$gfacID;
    $global_info[ $analysisID ]               = $us3_db;
    $global_jobs[ $analysisID ]               = [ 'gfacID' => (string)$gfacID, 'requestID' => $requestID ];
    $global_clusters[ $analysisID ]           = $cluster;
    $global_clusters_executing[ $analysisID ] = $clusterExecuting;
    $global_gfac_status[ $analysisID ]        = $status;
}
$batch_results = array();
foreach ( $gfac_IDs_per_db as $us3_db => $gfacIDs ) {
    // gfacIDs are strings (Airavata IDs are not numeric), so quote each one
    $db_gfacIDs = implode(',', array_map(function($id) use ($globaldb) {
        return "'" . mysqli_real_escape_string($globaldb, $id) . "'";
    }, array_unique($gfacIDs)));
    $query = "SELECT r.HPCAnalysisResultID, r.gfacID, r.HPCAnalysisRequestID, queueStatus, lastMessage, updateTime, editXMLFilename, " .
        "investigatorGUID, submitterGUID, submitTime, clusterName, method, runID, analType, inv.email as inv_email, sub.email as sub_email " .
        "FROM $us3_db.HPCAnalysisResult r ".
        "JOIN $us3_db.HPCAnalysisRequest q on r.HPCAnalysisRequestID = q.HPCAnalysisRequestID ".
        "JOIN $us3_db.experiment e on q.experimentID = e.experimentID " .
        "JOIN $us3_db.people inv on inv.personGUID = investigatorGUID " .
        "JOIN $us3_db.people sub on sub.personGUID = submitterGUID " .
        "WHERE r.gfacID IN ($db_gfacIDs) " .
        "AND r.HPCAnalysisResultID IN (" .
        "  SELECT MAX(HPCAnalysisResultID) FROM $us3_db.HPCAnalysisResult " .
        "  WHERE gfacID IN ($db_gfacIDs) GROUP BY gfacID, HPCAnalysisRequestID" .
        ")";

    $result = mysqli_query($globaldb, $query);
    if ($result) {
        while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
            $batch_results[$us3_db]["{$row['gfacID']}/{$row['HPCAnalysisRequestID']}"] = $row;
            $latest = $batch_results[$us3_db][$row['gfacID']] ?? null;
            if ($latest === null || $latest['HPCAnalysisResultID'] < $row['HPCAnalysisResultID']) {
                $batch_results[$us3_db][$row['gfacID']] = $row;
            }
        }
    }
}
// Now get the info we need from each of the local databases
$display_info = array();

foreach ( $global_info as $l_analysisID => $db )
{
    // Rows written before the request was recorded keep the latest result.
    $job    = $global_jobs[ $l_analysisID ];
    $lookup = $job['requestID'] === null ? $job['gfacID'] : "{$job['gfacID']}/{$job['requestID']}";
    if (!isset($batch_results[$db][$lookup])) {
        $status = get_status( $job['gfacID'], $job['requestID'], $db, $globaldb );
    }
    else{
        $status = $batch_results[$db][$lookup];
    }
    $info = process_status_data( $status, $l_analysisID, $db );

  #elog( "info:\n" . json_encode( $info, JSON_PRETTY_PRINT ) );
  if ( $info !== false ){
    $display_info[$l_analysisID] = $info;
    $runID       = $info['runID'];
    $analType    = $info['analType'];
    $queueStatus = $info['queueStatus'];

    if ( !isset( $summary_data[ $runID ] ) ) {
        $summary_data[ $runID ] = array( 'count' => 0, 'analTypes' => array() );
    }
    $summary_data[ $runID ]['count']++;

    if ( !isset( $summary_data[ $runID ]['analTypes'][ $analType ] ) ) {
        $summary_data[ $runID ]['analTypes'][ $analType ] = array( 'count' => 0, 'statuses' => array() );
    }
    $summary_data[ $runID ]['analTypes'][ $analType ]['count']++;

    if ( !isset( $summary_data[ $runID ]['analTypes'][ $analType ]['statuses'][ $queueStatus ] ) ) {
        $summary_data[ $runID ]['analTypes'][ $analType ]['statuses'][ $queueStatus ] = 0;
    }
    $summary_data[ $runID ]['analTypes'][ $analType ]['statuses'][ $queueStatus ]++;
  }
}
mysqli_close( $globaldb );

// Sort $display_info according to preferred sort_order or default to submitTime
$sort_order = $_SESSION['queue_viewer_sort_order'] ?? 'submitTime';
uasort( $display_info, 'cmp' );

$content = "<div class='queue_content'>\n";
// Add summary table
$content .= "<div id='selection_controls'>\n";
$content .= "  <input type='checkbox' id='select_all_jobs' /> Select All <span id='count_all'>(0/0)</span>\n";
$content .= "  <span id='global_select_count'>Selected Jobs: 0</span>\n";
$content .= "  <input type='button' id='bulk_delete_button' class='d-none' value='Delete Selected Jobs' />\n";
$content .= "</div>\n";
$content .= "<table class='summary_table'>\n";
$content .= "<tr><th>Run ID</th><th>Analysis Type</th><th>Status</th></tr>\n";

ksort( $summary_data );
$total_jobs = count($display_info);
foreach ( $summary_data as $runID => $run_info ) {
    $run_rowspan = 0;
    foreach ( $run_info['analTypes'] as $analType => $anal_info ) {
        $run_rowspan += count( $anal_info['statuses'] );
    }

    $first_run = true;
    ksort( $run_info['analTypes'] );
    foreach ( $run_info['analTypes'] as $analType => $anal_info ) {
        $anal_rowspan = count( $anal_info['statuses'] );
        $first_anal = true;
        ksort( $anal_info['statuses'] );
        foreach ( $anal_info['statuses'] as $status => $count ) {
            $runIDEsc     = htmlspecialchars( (string) $runID, ENT_QUOTES, 'UTF-8' );
            $analTypeEsc  = htmlspecialchars( (string) $analType, ENT_QUOTES, 'UTF-8' );
            $statusEsc    = htmlspecialchars( (string) $status, ENT_QUOTES, 'UTF-8' );
            $content .= "<tr>";
            if ( $first_run ) {
                $content .= "<td rowspan='$run_rowspan'><input type='checkbox' class='select_runID' data-runid='$runIDEsc' /> $runIDEsc <span class='count_runID' data-runid='$runIDEsc'>(0/{$run_info['count']})</span></td>";
                $first_run = false;
            }
            if ( $first_anal ) {
                $content .= "<td rowspan='$anal_rowspan'><input type='checkbox' class='select_runID_anal' data-runid='$runIDEsc' data-analtype='$analTypeEsc' /> $analTypeEsc <span class='count_runID_anal' data-runid='$runIDEsc' data-analtype='$analTypeEsc'>(0/{$anal_info['count']})</span></td>";
                $first_anal = false;
            }
            $content .= "<td><input type='checkbox' class='select_runID_anal_status' data-runid='$runIDEsc' data-analtype='$analTypeEsc' data-status='$statusEsc' /> <span class='queue-status $statusEsc'>$statusEsc</span> <span class='count_runID_anal_status' data-runid='$runIDEsc' data-analtype='$analTypeEsc' data-status='$statusEsc'>(0/$count)</span></td>";
            $content .= "</tr>\n";
        }
    }
}
$content .= "</table><br/>\n";
$count_jobs = count( $display_info );
$is_are     = "are";
$strjob     = "jobs";
if ( $count_jobs == 1 )
{
  $is_are     = "is";
  $strjob     = "job";
}

if ( $_SESSION['userlevel'] < 4 ) {
    if ( $_SESSION['userlevel'] == 2 ) {
        $content .= "<p>You have $count_jobs <b>$dbname</b> $strjob" .
            " queued, running or completing.</p>\n";
    } else {
        $content .= "<p>There $is_are $count_jobs <b>$dbname</b> $strjob" .
            " queued, running or completing.</p>\n";
    }
} else {
  $content .= "<p>There $is_are $count_jobs $strjob" .
      " queued, running or completing.</p>\n";
}

$content .= "<table>\n";
$content .= "<tr><td colspan='5' class='decoration'><hr/></td></tr>\n";

foreach( $display_info as $display )
{
  foreach ( $display as $key => $value )
  {
    $$key = (empty($value)) ? "" : html_entity_decode(stripslashes( nl2br($value)), ENT_COMPAT | ENT_HTML401 );
  }

  $db_info = ( $_SESSION['userlevel'] >= 2 ) ? "$database (ID: $HPCAnalysisRequestID)" : "";

  // A job of another instance can be read but not selected for cancel
  $select = ( $database === $dbname )
          ? "<input type='checkbox' class='select_job' data-gfacid='$gfacID' data-cluster='$cancel_cluster' data-runid='$runID' data-analtype='$analType' data-status='$queueStatus' />"
          : "";
  $content .= "<tr><th>{$select}Run ID:</th>\n" .
            "<td colspan='3'>$runID $triple $db_info</td>\n" .
            "<td rowspan='6'>\n" .
            display_buttons( $database, $cancel_cluster, $gfacID, $jobEmail, $analysisID, $display['HPCAnalysisRequestID'] ) .
            "</td></tr>\n";

  if ( isset( $display['cluster_executing'] ) &&
       strlen( $display['cluster_executing'] ) ) {
      $clusterName = "metascheduler:" . $display['cluster_executing'];
  }

  $statusEsc = htmlspecialchars( $queueStatus, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
  $content .= <<<HTML
  <tr><th>Owner:</th>
      <td colspan='3'>$jobEmail</td></tr>

  <tr><th>Last message:</th>
      <td colspan='3'>$lastMessage</td></tr>

  <tr><th>Status:</th>
      <td><span class='queue-status $statusEsc'>$statusEsc</span></td>
      <th>Analysis Type:</th>
      <td>$analType</td></tr>

  <tr><th>Submitted on:</th>
      <td>$submitTime</td>
      <th rowspan='2'>Running on:</th>
      <td rowspan='2'>$cluster<br>($clusterName)</td></tr>

  <tr><th>Last Status Update:</th>
      <td>$updateTime</td></tr>

  <tr><td colspan='5' class='decoration'><hr/></td></tr>
HTML;
}

$content .= "</table>\n";

$content .= "</div>\n";

elog( sprintf( "queue_content run time %.2fs", dt_duration_seconds( $start_time, dt_now() ) ) );
echo $content;
exit();

// Function to get the information we need from an individual database
function get_status( $gfacID, $requestID, $us3_db, $globaldb )
{
  $gfacID  = mysqli_real_escape_string( $globaldb, $gfacID );
  $request = $requestID === null ? '' : "AND r.HPCAnalysisRequestID = " . (int) $requestID . " ";
  // Ok, now get what we can from the HPC tables
  $query  = "SELECT r.HPCAnalysisRequestID, queueStatus, lastMessage, updateTime, editXMLFilename, " .
            "investigatorGUID, submitterGUID, submitTime, clusterName, method, runID, analType, inv.email as inv_email, sub.email as sub_email " .
            "FROM $us3_db.HPCAnalysisResult r ".
            "JOIN $us3_db.HPCAnalysisRequest q on r.HPCAnalysisRequestID = q.HPCAnalysisRequestID ".
            "JOIN $us3_db.experiment e on q.experimentID = e.experimentID " .
            "JOIN $us3_db.people inv on inv.personGUID = investigatorGUID " .
            "JOIN $us3_db.people sub on sub.personGUID = submitterGUID " .
            "WHERE r.gfacID = '$gfacID' " . $request .
            "ORDER BY HPCAnalysisResultID DESC LIMIT 1";
  $result = mysqli_query( $globaldb, $query );
  if ( ! $result || mysqli_num_rows( $result ) == 0 )
    return false;

    return mysqli_fetch_array( $result, MYSQLI_ASSOC );
}

function process_status_data($status, $analysisID, $us3_db) {
    global $global_clusters, $global_clusters_executing, $global_gfac_status, $global_jobs;

    // Make a few helpful changes
    $triple = '';
    if ( ! empty( $status['editXMLFilename'] ) )
    {
        $xmlparts = explode( '.', $status['editXMLFilename'] );
        $triple = '( ' .
            $xmlparts[ 3 ] . '/' .
            $xmlparts[ 4 ] . '/' .
            $xmlparts[ 5 ] . ' )';
    }
    unset( $status['editXMLFilename'] );
    $status['triple'] = $triple;

    $status['cluster'] = $global_clusters[ $analysisID ];
    $status['cluster_executing'] = $global_clusters_executing[ $analysisID ];
    // Cancel identifies the job by the cluster it runs on.
    $status['cancel_cluster'] = strlen( (string) $status['cluster_executing'] )
                              ? $status['cluster_executing'] : $status['cluster'];
    $status['gfac_analysis_status'] = $global_gfac_status[ $analysisID ];

    if ( !strncmp( $global_gfac_status[ $analysisID ], 'CANCEL', 6 ) ) {
        $status['queueStatus'] = "canceled";
    }

    $jobEmail = $status['inv_email'];
    if ( $status['investigatorGUID'] != $status['submitterGUID'] )
    {
        $sub_email = $status['sub_email'];
        $jobEmail .= " ($sub_email)";
    }
    $status['jobEmail'] = $jobEmail;

    $status['database'] = $us3_db;
    $status['gfacID'] = $global_jobs[ $analysisID ]['gfacID'];
    $status['analysisID'] = $analysisID;

    return $status;
}

// A function to compare to items
function cmp( $a, $b )
{
  global $sort_order;

  if ( $a[ $sort_order ] == $b[ $sort_order ] )
    return 0;

  return ( $a[ $sort_order ] < $b[ $sort_order ] ) ? -1 : 1;
}

// If current user is authorized to delete this job, display
//  a delete button
function display_buttons( $current_db, $cluster, $gfacID, $jobEmail, $analysisID, $requestID )
{
  global $display_info;

  $buttons = "";

  // Let's see if the current job has already been deleted
  if ( $display_info[$analysisID]['queueStatus'] == 'aborted' 
       || $display_info[$analysisID]['queueStatus'] == 'canceled' )
    return "";

  if ( is_authorized( $current_db, $requestID ) )
  {
    // Button to delete current job from the queue
    $buttons = "<form action='queue_viewer.php' method='post'>\n" .
               "  <input type='hidden' name='cluster' value='$cluster' />\n" .
               "  <input type='hidden' name='gfacID' value='$gfacID' />\n" .
               "  <input type='hidden' name='jobEmail' value='$jobEmail' />\n" .
               "  <input type='hidden' name='csrf_token' value='" . csrf_token() . "' />\n" .
               "  <input type='submit' name='delete' value='Delete' />\n" .
               "</form>\n";

    // Button to resubmit current job to a different cluster
    /*
    $buttons .= "<form action='resubmit_analysis.php' method='post'>\n" .
                "  <input type='hidden' name='cluster' value='$cluster' />\n" .
                "  <input type='hidden' name='gfacID' value='$gfacID' />\n" .
                "  <input type='hidden' name='jobEmail' value='$jobEmail' />\n" .
               ?? "  <input type='hidden' name='HPCID' value='$HPCAnalysisID' />\n" .
                "  <input type='submit' name='resubmit' value='Resubmit' />\n" .
                "</form>\n";
    */

  }

  return $buttons;
}

// Figure out if current user is authorized to delete this job (the instance database decides)
function is_authorized( $current_db, $requestID )
{
  global $dbname, $link;   // The database we're logged into

  // Another instance's job (listed for the host operator) is never cancelled from here
  if ( $current_db !== $dbname )
    return false;
  if ( $requestID === null || $requestID === '' )
    return false;
  return job_cancel_decision( $link, $dbname, (int) $requestID, null )['allowed'];
}


?>

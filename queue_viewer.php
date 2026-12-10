<?php
/*
 * queue_viewer.php
 *
 * Displays the queue viewer
 *
 */
include_once 'checkinstance.php';

if ( $_SESSION['userlevel'] < 2 )
{
  header('Location: index.php');
  exit();
} 

if ( isset( $_POST['sort_order'] ) )
{
  $_SESSION['queue_viewer_sort_order'] = $_POST['sort_order'];

  header( "Location: {$_SERVER['PHP_SELF']}" );
  exit();
}

include 'config.php';
include 'db.php';
include 'lib/utility.php';       // Information about the clusters
include_once $class_dir . 'cancel_result.php';   // CANCEL_* outcomes, used by do_delete()
include_once 'lib/job_authority.php';            // who may list and cancel jobs, decided by the database

if ( isset( $_POST['delete'] ) )
{
  do_delete();
  header( "Location: {$_SERVER['PHP_SELF']}" );
  exit();
}

// A metascheduler request not yet handed to the monitor is cancelled in the
// dispatch ledger, never with scancel.
if ( isset( $_POST['dispatch_cancel'] ) )
{
  include_once 'lib/dispatch_queue.php';
  if ( hash_equals( csrf_token(), (string) ( $_POST['csrf_token'] ?? '' ) ) )
    dispatch_queue_cancel( $link, $dbname, (int) ( $_POST['dispatchRequestID'] ?? 0 ) );
  header( "Location: {$_SERVER['PHP_SELF']}" );
  exit();
}

// define( 'DEBUG', true );
// Get sort order from session or default to submitTime
$sort_order = $_SESSION['queue_viewer_sort_order'] ?? 'submitTime';

// Start displaying page
$page_title = "Queue Viewer";
$js     = 'js/queue_viewer.js';
$css    = 'css/queue_viewer.css';
include 'header.php';
?>
<!-- Begin page content -->
<div id='content'>

  <h1 class="title">Queue Viewer</h1>
  <!-- Place page content here -->

  <h3>LIMS v3 Queue</h3>

  <table>
  <tr><th>Sort order</th>
      <td><?php echo order_select( $sort_order ); ?></td>
  </table>

  <div id='queue_content' data-csrf='<?php echo csrf_token(); ?>'></div>

</div>

<?php
include $common_dir . 'footer.php';
exit();

// Function to create a dropdown for sort order
function order_select( $current_order = NULL )
{
  // A list of ways to sort the queue viewer
  $sortorder = array();

  $sortorder['submitTime']   = 'Time submitted';
  $sortorder['runID']        = 'Run ID';
  $sortorder['queueStatus']  = 'Status';
  $sortorder['method']       = 'Analysis type';
  $sortorder['updateTime']   = 'Date last updated';
  $sortorder['clusterName']  = 'Cluster';

  $text  = "<form action='{$_SERVER['PHP_SELF']}' method='post'>\n";
  $text .= "<select name='sort_order' size='1'
                    class='onchange-form-submit' >\n";
  foreach ( $sortorder as $order => $display )
  {
    $selected = ( $current_order == $order ) ? " selected='selected'" : "";
    $text .= "  <option value='$order'$selected>$display</option>\n";
  }

  $text .= "</select>\n" .
           "</form>\n";

  return $text;
}

// A function to delete the selected job
function do_delete()
{
  if ( ! hash_equals( csrf_token(), (string) ( $_POST['csrf_token'] ?? '' ) ) )
      return;

  // Jobs are identified by cluster and gfacID, since scheduler IDs are only unique per cluster
  $authorized_jobs = get_gfacIDs_authorized();

  // Selecting several jobs at once cancels them one request at a time, each
  // with its own scancel timeout+retry. Once a cluster has already failed to
  // answer once in this request, it is very unlikely to answer a second
  // (ultrascan-tickets: multi-select cancel could stack N * ~32s of timeouts
  // against one unreachable cluster before the page could redirect). Skip
  // the remote attempt for every later job on an already-failed cluster in
  // this same request; jobmonitor.php's own independent poll of that
  // cluster will still see the job as missing/canceled and finalize it on
  // its own regardless of whether scancel itself ever got through.
  $failed_clusters = array();

  if ( isset( $_POST['gfacIDs'], $_POST['clusters'] ) && is_array( $_POST['gfacIDs'] ) && is_array( $_POST['clusters'] ) )
  {
      foreach ( $_POST['gfacIDs'] as $i => $gfacID )
      {
          $cluster = $_POST['clusters'][$i] ?? '';
          if ( !in_array( "$cluster/$gfacID", $authorized_jobs, true ) ) {
              continue;
          }
          delete_single_job( $gfacID, $cluster, $failed_clusters );
      }
      return;
  }
  if ( isset( $_POST['gfacID'], $_POST['cluster'] ) ) {
      $gfacID   = $_POST['gfacID'];
      $cluster  = $_POST['cluster'];
      if ( !in_array( "$cluster/$gfacID", $authorized_jobs, true ) ) {
          return;
      }
      delete_single_job( $gfacID, $cluster, $failed_clusters );
  }
}

function delete_single_job( $gfacID, $cluster, array &$failed_clusters )
{
  global $global_cluster_details;
  global $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname;

  // We need cluster and other info for this gfacID
  $gLink = mysqli_connect( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
  if ( ! $gLink ) return;

  // $cluster is the execution cluster: two jobs can share a number when a
  // pool sends them to different clusters.
  $request = gfac_analysis_has_request_id( $gLink ) ? 'HPCAnalysisRequestID' : 'NULL';
  $query = "SELECT id, us3_db, $request AS requestID, cluster, metaschedulerClusterExecuting FROM analysis"
         . " WHERE gfacID = ? AND COALESCE( NULLIF( metaschedulerClusterExecuting, '' ), cluster ) = ?";
  $stmt = mysqli_prepare( $gLink, $query );
  if ( ! $stmt )
  {
      // Failed to prepare statement; close connection and abort deletion for this job
      mysqli_close( $gLink );
      return;
  }
  mysqli_stmt_bind_param( $stmt, 'ss', $gfacID, $cluster );
  mysqli_stmt_execute( $stmt );
  $result = mysqli_stmt_get_result( $stmt );
  mysqli_stmt_close( $stmt );
  if ( $row = mysqli_fetch_assoc( $result ) )
  {
  // The instance database decides, and records, who may cancel this job. Another instance's job is
  // reached only by the host operator, through the host-wide list get_gfacIDs_authorized() built.
  global $link, $dbname;
  if ( $row[ 'us3_db' ] === $dbname )
  {
    // A job row without its request id (an older gfac table) keeps the list's scope as the only check
    if ( $row[ 'requestID' ] !== null
         && ! job_cancel_decision( $link, $dbname, (int) $row[ 'requestID' ], null, true )[ 'allowed' ] )
    {
      mysqli_close( $gLink );
      return;
    }
  }
  elseif ( job_view_scope( $link, $dbname ) !== 'host' )
  {
    mysqli_close( $gLink );
    return;
  }

  if ( in_array( $cluster, $failed_clusters, true ) )
  {
    $cancel = array(
       'outcome' => CANCEL_UNREACHABLE,
       'message' => "Cancel not sent: cluster $cluster did not respond to an earlier cancel in this batch,"
                    . " so this job may still be running. Try again once the cluster is reachable."
    );
  }
  else
  {
    $cancel = cancelLocalJob( $gfacID, $cluster );

    if ( $cancel[ 'outcome' ] === CANCEL_UNREACHABLE )
      $failed_clusters[] = $cluster;
  }

  if ( cancel_outcome_is_settled( $cancel[ 'outcome' ] ) )
  {
    // Record a settled cancellation in both databases.
    updateLimsStatus( $gfacID, $row, 'aborted',  $cancel[ 'message' ] );
    updateGFACStatus( $row[ 'id' ], 'CANCELED', $cancel[ 'message' ] );
  }
  else
  {
    // Preserve job status when cancellation is unconfirmed; update the message.
    updateLimsStatus( $gfacID, $row, null, $cancel[ 'message' ] );
    updateGFACStatus( $row[ 'id' ], null, $cancel[ 'message' ] );
  }
  }
  mysqli_close( $gLink );
}

/**
 * Cancel a job authorized by get_gfacIDs_authorized().
 *
 * Returns an array with 'outcome' (a CANCEL_* constant) and 'message'
 * (user-facing text), classified by cancel_outcome_from_result().
 * remote_exec applies timeouts and transport-error retries. scancel is
 * idempotent; the web request uses a 15-second timeout and one retry.
 */
function cancelLocalJob( $gfacID, $cluster )
{
   global $global_cluster_details;
   global $class_dir;

   $self = "queue_viewer.php::cancelLocalJob";

   if ( ! class_exists( 'remote_exec' ) )
      require_once $class_dir . 'remote_exec.php';

   require_once $class_dir . 'cancel_result.php';

   try
   {
      $rx = new remote_exec( $cluster, $global_cluster_details, 'elog' );
   }
   catch ( InvalidArgumentException $e )
   {
      elog( "$self cluster $cluster has invalid settings in global_config.php: " . $e->getMessage() );

      return array(
         'outcome' => CANCEL_UNCONFIGURED,
         'message' => "Cannot cancel: cluster $cluster has invalid settings on this LIMS."
      );
   }

   if ( ! $rx->is_configured() )
   {
      elog( "$self cluster $cluster missing or has no 'name' in global_config.php \$global_cluster_details" );

      return array(
         'outcome' => CANCEL_UNCONFIGURED,
         'message' => "Cannot cancel: cluster $cluster is not configured on this LIMS."
      );
   }

   elog( "$self gfacID $gfacID cluster $cluster" );

   // Escape the job ID for the remote shell, in addition to remote_exec's
   // quoting of the local SSH command.
   $res = $rx->run( 'scancel ' . escapeshellarg( $gfacID ), array(
      'label'      => 'scancel',
      'timeout'    => 15,
      'retries'    => 1,
      'retry_wait' => 2,
   ) );

   $cancel = cancel_outcome_from_result( $res, $cluster );

   elog( "$self gfacID $gfacID {$cancel['outcome']} after {$res['attempts']} attempt(s)"
         . " [{$res['class']} exit {$res['exit_code']}]: {$cancel['message']}" );

   return $cancel;
}

// Function to update the status on an arbitrary lims database
// $job is the job's gfac.analysis row (us3_db, requestID).
function updateLimsStatus( $gfacID, $job, $status, $message )
{
  global $configs;
  global $dbhost, $dbname, $link;

  $db = $job[ 'us3_db' ];

  // Using credentials that will work for all databases, when the host leaves them in the web tier.
  // Without them this instance's own database is reached through its own connection; another
  // instance's request is left for the host's monitor, as the web tier has no credential for it.
  if ( isset( $configs[ 'us3php' ][ 'password' ] ) )
  {
    $us3link = mysqli_connect( $dbhost, 'us3php', $configs[ 'us3php' ][ 'password' ], $db );
    if ( ! $us3link ) return false;
  }
  elseif ( $db === $dbname && isset( $link ) )
  {
    $us3link = mysqli_connect( $dbhost, $GLOBALS[ 'dbusername' ], $GLOBALS[ 'dbpasswd' ], $db );
    if ( ! $us3link ) return false;
  }
  else
  {
    error_log( "queue_viewer: no credential to update the request status in $db" );
    return false;
  }

  // A null status updates lastMessage while preserving queueStatus.
  if ( $status === null )
  {
    $query = "UPDATE HPCAnalysisResult SET lastMessage = ? WHERE gfacID = ? ";
    $args  = [ $message, $gfacID ];
    $types = 'ss';
  }
  else
  {
    $query = "UPDATE HPCAnalysisResult SET " .
             "queueStatus = ?, " .
             "lastMessage = ? " .
             "WHERE gfacID = ? ";
    $args  = [ $status, $message, $gfacID ];
    $types = 'sss';
  }
  if ( $job[ 'requestID' ] !== null )
  {
    $query .= "AND HPCAnalysisRequestID = ? ";
    $args[] = (int) $job[ 'requestID' ];
    $types .= 'i';
  }

  $stmt = mysqli_prepare( $us3link, $query );
  $stmt->bind_param( $types, ...$args );
  $stmt->execute()
        or die( "Query failed : $query<br />\n" . $stmt->error );
  $stmt->close();

  mysqli_close( $us3link );
}

// Function to update the GFAC status, mostly because job is canceled
function updateGFACStatus( $analysisID, $status, $message )
{
  global $globaldbhost;
  global $globaldbuser;
  global $globaldbpasswd;
  global $globaldbname;

  // Connect to the global GFAC database
  $gLink = mysqli_connect( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
  if ( ! $gLink )
    return;

  // A null status updates queue_msg while preserving the analysis status enum.
  if ( $status === null )
  {
    $query = "UPDATE analysis SET queue_msg = ? WHERE id = ? ";
    $args  = [ $message, $analysisID ];
    $types = 'si';
  }
  else
  {
    $query = "UPDATE analysis " .
             "SET status = ?, " .
             "queue_msg = ? " .
             "WHERE id = ? ";
    $args  = [ strtoupper( $status ), $message, $analysisID ];
    $types = 'ssi';
  }

  $stmt = mysqli_prepare( $gLink, $query );
  $stmt->bind_param( $types, ...$args );
  $stmt->execute()
        or die( "Query failed : $query<br />\n" . $stmt->error );
  $stmt->close();
  mysqli_close( $gLink );
}

function get_gfacIDs_authorized()
{
  global $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname;
  global $ipaddr, $dbname;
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
        error_log( "queue_viewer.php: cannot connect to global database "
                   . "$globaldbname on $globaldbhost as $globaldbuser: $globaldb_error" );
        echo "<p>Cannot open the global database. See the server error log.</p>\n";
        return array();
    }

    // Apply the same scope as queue_content.php; delete_single_job() asks the database again per job.
    global $link;
    $scope = job_view_scope( $link, $dbname );
    if ( $scope === null )
        return array();
    $is_local_deploy = is_single_tenant_deployment() || $scope !== 'host';

    $submitterGUID = preg_replace( '/^.*_/', '', $_SESSION["user_id"] );
    $query =
            "SELECT analysis.gfacID as gfacID, analysis.us3_db, analysis.status,"
            . " COALESCE( NULLIF( analysis.metaschedulerClusterExecuting, '' ), analysis.cluster ) AS cluster"
            . " FROM gfac.analysis";

    if ( $is_local_deploy ) {

        $query .= " INNER JOIN $dbname.HPCAnalysisResult ON " . gfac_result_match( $globaldb, "$dbname.HPCAnalysisResult" )
        . " INNER JOIN $dbname.HPCAnalysisRequest ON $dbname.HPCAnalysisResult.HPCAnalysisRequestID = $dbname.HPCAnalysisRequest.HPCAnalysisRequestID"
        . " WHERE analysis.us3_db = '$dbname'";
    }

    if ( $scope === 'own' ){
        $query .= " AND ($dbname.HPCAnalysisRequest.submitterGUID = '$submitterGUID' or $dbname.HPCAnalysisRequest.investigatorGUID = '$submitterGUID')";
    }

    $query .= " ORDER BY time ";
    $result = mysqli_query( $globaldb, $query )
    or die( "Query failed : $query<br />");
    $authorized_gfacIDs = array();
    if ( mysqli_num_rows( $result ) == 0 )
    {
        return $authorized_gfacIDs;
    }

    while ( $row = mysqli_fetch_assoc( $result ) )
    {
        $authorized_gfacIDs[] = $row['cluster'] . '/' . $row['gfacID'];
    }
    mysqli_close( $globaldb );
    return $authorized_gfacIDs;
}

?>

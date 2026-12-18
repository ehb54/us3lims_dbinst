<?php
/*
 * utility.php
 *
 * A place to store a few common functions
 *
 */

## collect config info

function collect_config_info() {
    global $class_dir;
    global $admin_list;  ##  can be set in global or dbinst specific config
    global $clusters;
    global $global_cluster_details;

    $debug = false;
    
    ## anonymous error message function - local in scope
    $error_msg = function( $msg ) {
        $emsg = "ERROR: lib/utility.php : $msg";
        $GLOBALS[ 'cluster_config_errors' ][] = $msg;
        if ( PHP_SAPI === 'cli' ) echo "$emsg<br>";
        error_log( $emsg );
    };

    ## anonymous info message function - local in scope

    $debug_msg = function( $msg, $debug ) {
        if ( $debug ) {
            $emsg = "info: lib/utility.php : $msg";
            echo "$emsg<br>";
        }
    };
    
    if ( !isset( $class_dir ) ) {
        $error_msg( "\$class_dir is not set" );
        return;
    }

    if ( !is_dir( $class_dir ) ) {
        $error_msg( "\$class_dir [$class_dir] is not a directory" );
        return;
    }

    // Filter local copies of the configuration maps loaded below, preserving
    // the global maps for other consumers.

    $cluster_details       = isset( $GLOBALS[ 'cluster_details' ] )
                             ? $GLOBALS[ 'cluster_details' ] : null;
    $cluster_configuration = isset( $GLOBALS[ 'cluster_configuration' ] )
                             ? $GLOBALS[ 'cluster_configuration' ] : null;

    if ( !isset( $cluster_configuration ) || !is_array( $cluster_configuration ) ) {
        $error_msg( "\$cluster_configuration not set or is not an array" );
        return;
    }

    if ( !isset( $cluster_details ) || !is_array( $cluster_details ) ) {
        $error_msg( "\$cluster_details not set or is not an array" );
        return;
    }

    ## if inactive or corrupt in $cluster_configuration remove from $cluster_details

    foreach ( $cluster_details as $k => $v ) {
        ## echo json_encode( $v, JSON_PRETTY_PRINT ) . "<br>";
        if ( !array_key_exists( $k, $cluster_configuration ) ) {
            ## disable cluster not present in $cluster_configuration
            unset( $cluster_details[$k] );
            continue;
        }
        if ( !is_array( $cluster_configuration[$k] ) ) {
            $error_msg( "cluster configuratin for cluster $k is not an array" );
            ## disable cluster corrupt in $cluster_configuration
            unset( $cluster_details[$k] );
            continue;
        }
        if ( !array_key_exists( 'active', $cluster_configuration[$k] ) ||
             $cluster_configuration[$k]['active'] == false
            ) {
            ## disable active==false cluster in $cluster_configuration
            unset( $cluster_details[$k] );
            continue;
        }
    }

    $global_cluster_details = $cluster_details;

    $clusters = [];
    foreach ( $cluster_details as $k => $v ) {
        ## echo json_encode( $v, JSON_PRETTY_PRINT ) . "<br>";
        if ( !array_key_exists( 'active', $v ) ) {
            $error_msg( "cluster details missing 'active' flag for cluster $k" );
            continue;
        }
        if ( !$v['active'] ) {
            $debug_msg( "cluster $k not active", $debug );
            continue;
        }
        if ( !array_key_exists( $k, $cluster_configuration ) ) {
            $debug_msg( "cluster $k would be active, but not present in \$cluster_configuration", $debug );
            continue;
        }
        if ( !array_key_exists( 'active', $cluster_configuration[$k] ) ) {
            $debug_msg( "cluster $k missing 'active' in \$cluster_configuration", $debug );
            continue;
        }
        if ( !$cluster_configuration[$k]['active'] ) {
            $debug_msg( "cluster $k would be active, but inactive in \$cluster_configuration", $debug );
            continue;
        }
        if ( !array_key_exists( 'name', $v ) ) {
            $error_msg( " cluster details missing 'name' for cluster $k" );
            continue;
        }
        if ( array_key_exists( 'clusters', $v ) ) {
            $v['queue'] = 'n/a';
            if ( count( $v['clusters'] ) == 0 ) {
                $error_msg( " metascheduling clusters is empty for cluster $k" );
                continue;
            }
        }
        if ( !array_key_exists( 'queue', $v ) ) {
            $error_msg( "cluster details missing 'queue' for cluster $k" );
            continue;
        }
        $debug_msg( "cluster $k adding", $debug );
        $clusters[] = new cluster_info( $v['name'], $k, $v['queue'] );
    }
}

// Load configuration at file scope so deployment settings are available
// to functions through globals. Set $class_dir before including this file.

$utility_config_error = function( $msg ) {
    $emsg = "ERROR: lib/utility.php : $msg";
    $GLOBALS[ 'cluster_config_errors' ][] = $msg;
    if ( PHP_SAPI === 'cli' ) echo "$emsg<br>";
    error_log( $emsg );
};

// Use the first existing cluster configuration, without merging candidates:
//   1. $full_path/cluster_config.php (instance)
//   2. ../cluster_config.php (site)
//   3. ../uslims3_newlims/cluster_config.php (shared default)
// Relative paths resolve against the working directory. Keep this precedence
// consistent with class/jobsubmit.php.

$utility_dbinst_config_file = null;
$utility_global_config_file = null;

if ( !isset( $class_dir ) ) {
    $utility_config_error( "\$class_dir is not set" );
} else if ( !is_dir( $class_dir ) ) {
    $utility_config_error( "\$class_dir [$class_dir] is not a directory" );
} else {
    // remote_exec::localhost_flag() reads cluster_details' 'localhost' flag
    require_once $class_dir . 'remote_exec.php';

    $utility_dbinst_config_candidates = array();

    if ( isset( $full_path ) ) {
        $utility_dbinst_config_candidates[] = rtrim( $full_path, '/' ) . '/cluster_config.php';
    }

    $utility_dbinst_config_candidates[] = '../cluster_config.php';
    $utility_dbinst_config_candidates[] = '../uslims3_newlims/cluster_config.php';

    foreach ( $utility_dbinst_config_candidates as $utility_candidate ) {
        if ( file_exists( $utility_candidate ) ) {
            $utility_dbinst_config_file = $utility_candidate;
            break;
        }
    }

    $utility_global_config_file = "$class_dir/../global_config.php";

    if ( $utility_dbinst_config_file === null ) {
        $utility_config_error( "no cluster_config.php file found" );
    } else if ( !file_exists( $utility_global_config_file ) ) {
        $utility_config_error( "\$global_config_file_dir [$utility_global_config_file] does not exist" );
    } else {
        ## read global config first, so the dbinst config overrides it

        try {
            include( $utility_global_config_file );
        } catch ( Exception $e ) {
            $utility_config_error( "including $utility_global_config_file " . $e->getMessage() );
        }

        try {
            include( $utility_dbinst_config_file );
        } catch ( Exception $e ) {
            $utility_config_error( "including $utility_dbinst_config_file " . $e->getMessage() );
        }
    }
}

unset( $utility_config_error, $utility_dbinst_config_file, $utility_global_config_file,
       $utility_dbinst_config_candidates, $utility_candidate );

collect_config_info();

// $single_tenant_deployment in global_config.php restricts queue views to
// $dbname, including for level-4 admins. Unset means single tenant: a host
// must opt in to letting admins see and cancel other databases' jobs.
function is_single_tenant_deployment()
{
    global $single_tenant_deployment;

    return isset( $single_tenant_deployment ) ? (bool) $single_tenant_deployment : true;
}

// Whether the gfac database on $gfac_link records each job's request
// (added by the 4.3.0 upgrade; two clusters can reuse a job number).
function gfac_analysis_has_request_id( $gfac_link )
{
    try {
        $result = mysqli_query( $gfac_link, "SHOW COLUMNS FROM analysis LIKE 'HPCAnalysisRequestID'" );
    } catch ( mysqli_sql_exception $e ) {
        $result = false;
    }

    return $result && mysqli_num_rows( $result ) > 0;
}

// SQL condition matching gfac.analysis to the HPCAnalysisResult alias $result.
function gfac_result_match( $gfac_link, $result )
{
    $match = "$result.gfacID = analysis.gfacID";
    if ( gfac_analysis_has_request_id( $gfac_link ) )
        $match .= " AND ( analysis.HPCAnalysisRequestID IS NULL"
                . " OR analysis.HPCAnalysisRequestID = $result.HPCAnalysisRequestID )";

    return $match;
}

if ( empty( $admin_list ) || !is_array( $admin_list ) ) {
    ## admin_list must be set in global_config.php or cluster_config.php
    error_log( "ERROR: lib/utility.php: \$admin_list is not set or empty; check global_config.php" );
}

// Per-session token for state-changing forms
function csrf_token()
{
  if ( empty( $_SESSION['csrf_token'] ) )
    $_SESSION['csrf_token'] = bin2hex( random_bytes( 32 ) );

  return $_SESSION['csrf_token'];
}

function emailsyntax_is_valid($email)
{
  return filter_var( $email, FILTER_VALIDATE_EMAIL ) !== false;
}

function PAM_name_is_valid($name)
{
        
  if ( emailsyntax_is_valid( $name ) ) {
    return TRUE;
  }

  $pattern  = '/^([0-9a-zA-Z]*([-|_]?[0-9a-zA-Z]+)*)' .
              '(([-|_]?)\.([-|_]?)[0-9a-zA-Z]*([-|_]?[0-9a-zA-Z]+)+)*([-|_]?)$/i';
  $match    = preg_match( $pattern, $name );
  if ( $match ) {
     return TRUE;
  }
  return FALSE;
}

// Push output written so far through to the web server. With output_buffering
// on, a large batch holds back its progress lines long enough for Apache's
// proxy timeout to drop the request mid-submit (ultrascan-tickets#1115).
// Flushes the top buffer without ending it, so callers capturing output with
// ob_start() (e.g. gridctl submitone.php) still receive everything. A buffer
// started without PHP_OUTPUT_HANDLER_FLUSHABLE is left alone: ob_flush() on it
// only raises a notice.
function flush_output()
{
  $status = ob_get_status();
  if ( ! empty( $status ) && ( $status[ 'flags' ] & PHP_OUTPUT_HANDLER_FLUSHABLE ) ) {
    ob_flush();
  }
  flush();
}

// Random Password generator. 
// http://www.phpfreaks.com/quickcode/Random_Password_Generator/56.php
/**
 * Generates a random password of either a fixed length or a variable length.
 *
 * The password consists of alphanumeric characters excluding easily confused ones.
 * If a fixed length is provided, the password will be exactly that length; otherwise,
 * it will be a random length between 6 and 12 characters.
 *
 * @param int $fixed_length The fixed length for the password. If zero or not provided,
 *                          a random length between 6 and 12 will be used.
 * @return string           A randomly generated password.
 */
function makeRandomPassword($fixed_length = 0 ): string
{
  $salt = "abchefghjkmnpqrstuvwxyz0123456789";
  srand( (double)microtime() * 1234567 ); 
  $i    = 0;
  $pass = '';
  // length of random password
  if ( $fixed_length > 0 ) {
    $max_len = $fixed_length;
  } else {
    $max_len = rand(6, 12);
  }
  while ( $i <= $max_len )
  {
    $num  = rand() % 33;
    $tmp  = substr($salt, $num, 1);
    $pass = $pass . $tmp;
    $i++;
  }
  return $pass;
}

// Marks every cluster with no cluster_status row as down, and returns their short
// names. $reason, when given, says why no row was found at all.
// $global_cluster_details, when given, exempts a metascheduler pool entry (its
// own row carries a 'clusters' array rather than a real sshport/queue) from
// this: a pool has no real host to probe status on, by design -- cluster_status
// .php never writes a row for one -- so having no row is expected there, not a
// down/unhealthy signal. Mirrors dispatch_is_pool_entry()'s shape check
// (gridctl's dispatch_policy.php) and require_cluster.php's own copy of it.
function mark_clusters_without_status( &$clusters, $have_row, $reason = '', $global_cluster_details = null )
{
   if ( !is_array( $clusters ) )
     return array();

   $marked = array();
   foreach ( $clusters as $cluster )
   {
     if ( in_array( $cluster->short_name, $have_row ) )
       continue;

     $entry = is_array( $global_cluster_details )
            ? ( $global_cluster_details[ $cluster->short_name ] ?? null ) : null;
     if ( is_array( $entry ) && array_key_exists( 'clusters', $entry ) && is_array( $entry[ 'clusters' ] ) )
       continue;

     $cluster->status = 'down';
     $marked[]        = $cluster->short_name;
   }

   if ( count( $marked ) > 0 )
     error_log( "lib/utility.php: no cluster_status row for "
                . implode( ', ', $marked ) . "; treating as down."
                . ( $reason != '' ? " Cause: $reason." : "" )
                . " Check that cluster_status.php is still running from cron." );

   return $marked;
}

// The 'warn' tooltip ("last health check failed")
// is accurate for a real cluster, but a metascheduler pool's own 'warn'
// (pool_status_from_members()) means "some members down/draining/warn or
// unauthorized", not that anything was ever probed for the pool entry
// itself -- cluster_status.php never writes a row for one. Same shape
// check as mark_clusters_without_status()/dispatch_is_pool_entry()
// (gridctl's dispatch_policy.php).
function cluster_warn_tooltip( $short_name, $global_cluster_details )
{
   $entry = is_array( $global_cluster_details )
          ? ( $global_cluster_details[ $short_name ] ?? null ) : null;
   return ( is_array( $entry ) && array_key_exists( 'clusters', $entry ) && is_array( $entry[ 'clusters' ] ) )
        ? 'one or more pool members are down, draining, degraded, or not authorized for this account'
        : 'last health check failed';
}

// A pool's own cluster_info stayed at the
// constructor default ('*') once exempted above, since nothing ever
// derived it from the pool's actual members -- so a pool row looked
// selectable on the submission page even with every member down. 'down'
// only when every member is down/draining, since the dispatch worker can
// still route a real submission to any one healthy member regardless of
// the others; 'warn' when some but not all are down/draining/warn, so an
// operator sees degraded capacity before it is a full outage; otherwise
// left alone (every member already reports its own healthy status).
//
// Pure: takes the already-resolved member statuses as plain strings, not
// the pool's own name or $clusters, so it is testable without constructing
// cluster_info objects at all.
function pool_status_from_members( array $member_statuses )
{
   if ( empty( $member_statuses ) )
     return 'down'; // no members configured at all: nothing a submission could ever reach

   $down_like = function( $status ) { return $status === 'down' || $status === 'draining'; };

   $down_count = count( array_filter( $member_statuses, $down_like ) );

   if ( $down_count === count( $member_statuses ) )
     return 'down';

   if ( $down_count > 0 || in_array( 'warn', $member_statuses, true ) )
     return 'warn';

   return 'up';
}

// Applies pool_status_from_members() to every pool entry in $clusters, once every real
// cluster's own status is already resolved (i.e. after mark_clusters_without_status() and
// the cluster_status query loop above have both run). A pool member not itself present in
// $clusters (not independently active, or filtered out upstream) is treated as 'down' --
// absent data is not evidence of health.
//
// A member this account is not authorized to use (cluster_is_authorized())
// is treated as 'down' here too, the same as an absent one, so a pool whose
// only healthy member this account can never be routed to does not report
// 'warn' (implying "degraded but usable") and stay pre-checked. $is_authorized defaults to
// cluster_is_authorized() itself (the real, session-based check);
// injectable so a test can drive this without a session.
function resolve_pool_statuses( array &$clusters, $global_cluster_details, ?callable $is_authorized = null )
{
   if ( !is_array( $global_cluster_details ) )
     return;

   if ( $is_authorized === null )
     $is_authorized = 'cluster_is_authorized';

   $status_by_name = array();
   foreach ( $clusters as $cluster )
     $status_by_name[ $cluster->short_name ] = $cluster->status;

   foreach ( $clusters as $cluster )
   {
      $entry = $global_cluster_details[ $cluster->short_name ] ?? null;
      if ( !is_array( $entry ) || !isset( $entry[ 'clusters' ] ) || !is_array( $entry[ 'clusters' ] ) )
        continue;

      $member_statuses = array();
      foreach ( $entry[ 'clusters' ] as $member_name )
        $member_statuses[] = $is_authorized( $member_name )
                            ? ( $status_by_name[ $member_name ] ?? 'down' )
                            : 'down';

      $cluster->status = pool_status_from_members( $member_statuses );
   }
}

// A class to keep track of cluster information, and what clusters are available
class cluster_info
{
   public $name;
   public $short_name;
   public $queue;
   public $running;
   public $queued;
   public $status;

   public function __construct( $n, $s, $q )
   {
      $this->name       = $n;
      $this->short_name = $s;
      $this->queue      = $q;
      $this->running    = "*";
      $this->queued     = "*";
      $this->status     = "*";
   }
}

// The cluster lists and checks below and in the pages read $_SESSION['clusterAuth'];
// bring it up to date with the people row first, so a change on Edit Users needs
// no new login. Most callers include db.php before this file; for the few that
// don't (show_clusters.php), open it here instead of at "Reset default db" below,
// which then reuses this $link. When the row can't be read, the session keeps
// its old list for display, and cluster_auth_unavailable() stops a submission.
include_once __DIR__ . '/cluster_auth.php';
if ( PHP_SAPI !== 'cli' && isset( $_SESSION[ 'loginID' ] ) && ! ( ( $link ?? null ) instanceof mysqli ) )
  include "db.php";
$GLOBALS[ 'cluster_auth_refresh_failed' ] = ( refresh_session_cluster_auth( $link ?? null ) === false );

if ( !isset( $clusters ) || !is_array( $clusters ) || count( $clusters ) == 0 ) {
    // Normalize to an empty array: the health loop below counts and indexes
    // $clusters, which is a TypeError on PHP 8 when it is unset or not an array.
    error_log( "ERROR: lib/utility.php: \$clusters is empty after collect_config_info(); check global_config.php and cluster_config.php" );
    $clusters = array();
}

global $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname;

if ( file_exists('../down_clusters.php') ) include '../down_clusters.php';

// PHP 8.1 throws on a failed connect; without gfac the cluster health is unknown.
try
{
  $gfac_link = mysqli_connect( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
}
catch ( mysqli_sql_exception $e )
{
  $gfac_link = false;
}
if ( ! $gfac_link )
  error_log( "lib/utility.php: cannot connect to the job-tracking database; cluster health is unavailable" );

// Maximum age of cron-generated cluster health records, in seconds.
// Defaults to 1800, two 12-minute cron runs with slow probes; a nonpositive
// value disables the age check.
global $global_cluster_status_max_age_seconds;
$cluster_status_max_age = isset( $global_cluster_status_max_age_seconds )
                          ? (int) $global_cluster_status_max_age_seconds : 1800;

$query     = "SELECT cluster, running, queued, status, "
           . "TIMESTAMPDIFF(SECOND, time, NOW()) AS age FROM cluster_status";
$result    = $gfac_link ? mysqli_query( $gfac_link, $query ) : false;
$have_row  = array();

while ( $result && list( $cluster, $running, $queued, $status, $age ) = mysqli_fetch_row( $result ) )
{
   // Treat expired health records as down to disable cluster selection.
   if ( $cluster_status_max_age > 0 && $age !== null && (int) $age > $cluster_status_max_age )
   {
     error_log( "lib/utility.php: cluster_status row for '$cluster' is {$age}s old"
                . " (limit {$cluster_status_max_age}s); treating as down."
                . " Check that cluster_status.php is still running from cron." );
     $status = 'down';
   }

   if ( isset( $down_clusters ) && in_array( $cluster, $down_clusters ) )
     $status = 'down';

   if ( isset( $draining_clusters ) && in_array( $cluster, $draining_clusters ) )
     $status = 'draining';

   for ( $ii = 0; $ii < count( $clusters ); $ii++ )
   {
     if ( $clusters[$ii]->short_name == $cluster )
     {
       $clusters[$ii]->running = $running;
       $clusters[$ii]->queued  = $queued;
       $clusters[$ii]->status  = $status;
       $have_row[] = $cluster;
     }
   }
}

// A cluster with no cluster_status row has never been probed, or its probe has
// stopped writing. That is the same unknown as an expired row, so treat it the
// same way rather than leaving it selectable on a constructor default -- except
// a metascheduler pool, which has no probe of its own by design (exempted
// above) and gets its own status derived from its members, below, instead.
mark_clusters_without_status( $clusters, $have_row, $gfac_link ? '' : 'the job-tracking database is unreachable',
                               $global_cluster_details );
resolve_pool_statuses( $clusters, $global_cluster_details );

if ( $gfac_link )
  mysqli_close( $gfac_link );

// Reset default db
include "db.php";

// Is this session allowed to submit to $shortname?
//
// showClusters() filters the select list by clusterAuth, but that is display
// only: the submission pages take the cluster out of $_POST and put it in the
// session without checking it again, so a posted name that was never offered
// was accepted. The rule here is the one the list applies, kept in one place so
// the two cannot drift: userlevel 2 or above, the cluster configured, and the
// cluster named in this session's authorizations -- except for the entry
// flagged 'localhost' => true (common's flag for "this is the
// appliance's own co-located node", not an external HPC resource), which is
// always authorized regardless of clusterAuth.
//
// THE BUG this carves out. gridctl's submitone.php builds $_SESSION[
// 'clusterAuth'] for an autoflow/GMP submission from the run owner's own
// people.clusterAuthorizations column, with no interactive user or form in
// the loop at all. The schema's own default value for that column
// (lonestar5:stampede2:comet:jetstream) names only retired national HPC
// resources, and nothing adds a GMP site's own local cluster to it for a
// new account -- so on a GMP site, every autoflow run owned by an
// account still on that default fails its first stage outright, 4.2.0
// never checked this at all. A remote, non-local cluster still needs a
// real authorization entry; only the host's own node is exempt, since it
// is inherent site infrastructure the LIMS host already controls, not an
// external allocation a site admin grants per account.
function cluster_is_authorized( $shortname )
{
   global $clusters, $global_cluster_details;

   if ( ! isset( $_SESSION[ 'userlevel' ] ) || $_SESSION[ 'userlevel' ] < 2 )
     return false;

   if ( ! is_array( $clusters ) )
     return false;

   $configured = false;
   foreach ( $clusters as $cluster )
   {
     if ( $cluster->short_name === $shortname )
     {
       $configured = true;
       break;
     }
   }

   if ( ! $configured )
     return false;

   ## Still gated on userlevel and configuration above; only the clusterAuth
   ## list is skipped for the host's own node. A configured string 'false' is false.
   if ( remote_exec::localhost_flag( $global_cluster_details[ $shortname ][ 'localhost' ] ?? false ) )
     return true;

   return isset( $_SESSION[ 'clusterAuth' ] )
          && is_array( $_SESSION[ 'clusterAuth' ] )
          && in_array( $shortname, $_SESSION[ 'clusterAuth' ] );
}

// Must a submission to $shortname stop because this request could not read the
// account's current cluster authorizations (lib/cluster_auth.php)? The list in
// the session is then the one from an earlier page and may name a cluster that
// has since been removed. The host's own 'localhost' node needs no
// authorization (cluster_is_authorized()), and on the command line the
// session's list is the one gridctl's submitone.php just read from the row, so
// neither stops here.
function cluster_auth_unavailable( $shortname )
{
   global $global_cluster_details;

   if ( empty( $GLOBALS[ 'cluster_auth_refresh_failed' ] ) )
     return false;

   return ! remote_exec::localhost_flag( $global_cluster_details[ $shortname ][ 'localhost' ] ?? false );
}

// The message for cluster_auth_unavailable(), as HTML.
function cluster_auth_unavailable_message()
{
   return "<b>This account's cluster authorizations could not be read just now, so nothing was submitted.</b><br/>"
        . "Please try again in a moment. If this keeps happening, let your administrator know.";
}

// Is $shortname a metascheduler pool that is switched off and that this account may use?
function cluster_is_disabled_pool( $shortname )
{
   global $global_cluster_details;

   $entry = $global_cluster_details[ $shortname ] ?? null;
   return is_array( $entry )
          && isset( $entry[ 'clusters' ] ) && is_array( $entry[ 'clusters' ] )
          && array_key_exists( 'active', $entry ) && ! $entry[ 'active' ]
          && ( $_SESSION[ 'userlevel' ] ?? 0 ) >= 2
          && is_array( $_SESSION[ 'clusterAuth' ] ?? null )
          && in_array( $shortname, $_SESSION[ 'clusterAuth' ] );
}

// Stop with a message when the posted cluster is not this user's to use. The
// pages that submit call this straight after reading $_POST['cluster'].
function require_authorized_cluster( $shortname )
{
   if ( cluster_auth_unavailable( $shortname ) )
   {
     error_log( "lib/utility.php: session for "
                . ( $_SESSION[ 'email' ] ?? 'unknown' )
                . " chose cluster '" . (string) $shortname . "'; not saved: the account's cluster authorizations could not be read" );
     include 'header.php';
     echo "<div id='content'>\n"
        . "<h3>Cluster not available</h3>\n"
        . "<p class='red'>" . cluster_auth_unavailable_message() . "</p>\n"
        . "</div>\n";
     global $common_dir;
     include $common_dir . 'footer.php';
     exit();
   }

   if ( cluster_is_authorized( $shortname ) )
     return;

   error_log( "lib/utility.php: session for "
              . ( $_SESSION[ 'email' ] ?? 'unknown' )
              . " posted unauthorized cluster '" . (string) $shortname . "'" );

   ## gridctl's submitone_shutdown_handler() reads this global to record why
   ## an include()d page exit()ed; without it an autoflow refusal records
   ## whatever incidental PHP warning fired instead of the actual reason.
   ## Harmless on a direct web submission, where no handler reads it.
   $disabled = cluster_is_disabled_pool( $shortname );
   $GLOBALS[ 'gridctl_submission_failure_reason' ] = $disabled
       ? "metascheduler '" . (string) $shortname . "' is disabled (active=false)"
       : "cluster '" . (string) $shortname . "' is not authorized for this account";

   ## Names the cluster and points back to queue setup, where a different
   ## (authorized) cluster can be chosen. Includes the local 'header.php'
   ## first, like every other stop page (lib/submit_stop.php, DMGA_2.php,
   ## 2DSA_2.php, ...), for the page's <html>/<head>, navigation and CSS.
   include 'header.php';
   $name = htmlspecialchars( (string) $shortname, ENT_QUOTES );
   $text = $disabled
         ? "<p class='red'>The metascheduler '$name' is disabled (active=false).</p>\n"
         . "<p>Nothing was submitted. Choose a cluster and submit again.</p>\n"
         : "<p class='red'>The cluster '$name' is not available to this account.</p>\n"
         . "<p>Go back and choose a different cluster, or contact your site administrator"
         . " if this one should be authorized for you.</p>\n";
   echo "<div id='content'>\n"
      . "<h3>Cluster not available</h3>\n"
      . $text
      . "</div>\n";
   // $common_dir is set in config.php's global scope; a function doesn't see
   // it without this, and the footer would silently fail to load.
   global $common_dir;
   include $common_dir . 'footer.php';
   exit();
}

// Function to show appropriate clusters
function showClusters()
{
  global $clusters;
  global $global_cluster_details;

  if ( $_SESSION['userlevel'] < 2 )
    return( "" );

  $text = "    <fieldset class='mt-1em' id='clusters'>\n" .
          "      <legend>Available Clusters:</legend>\n";

  // Double check cluster authorizations
  if ( $_SESSION['userlevel'] >= 4         ||
       ( isset($_SESSION['clusterAuth'])   &&
         count($_SESSION['clusterAuth']) > 0) )
  {
    $text .= <<<HTML
    <div class='table-scroll'><table>
    <tr><th>Cluster</th><th>Status</th><th>Queue Name</th> <th>Running / Queued</th> <th>Likely Run Wait</th></tr>

HTML;

    $visible_rows = 0;
    $checked  = " checked='checked'";      // check the first one
    $gamcnms  = "";
    $ngamc    = 0;
    foreach ( $clusters as $cluster )
    {
      // Only list clusters that are authorized for the user
      if (  in_array( $cluster->short_name, $_SESSION['clusterAuth'] ) )
      {
        $disabled = ( $cluster->status == 'down' ) ? " disabled='disabled'" : "";
        $disabled = ( $cluster->status == 'draining' ) ? " disabled='disabled'" : $disabled;
        $clload   = "<td>n/a</td>";
        $health = htmlspecialchars( (string) $cluster->status, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
        $status_label = "<span class='cluster-status $health'>$health</span>";
        $clstat   = "<td>$status_label</td>";

        // Color-code entry based on status and queue counts
        if ( $cluster->status != 'down'  &&  $cluster->status != 'draining' )
        {
          // A failed health probe reports 'warn' for a real cluster; a
          // degraded pool (some members down/draining/warn/unauthorized)
          // reports it too, for a different reason -- cluster_warn_tooltip()
          // tells them apart.
          $clstat   = ( $cluster->status == 'warn' )
                    ? "<td class='text-darkorange' title='" . cluster_warn_tooltip( $cluster->short_name, $global_cluster_details ) . "'>$status_label</td>"
                    : "<td class='text-green'>$status_label</td>";
          $cque     = $cluster->queued;
          $crun     = $cluster->running;
  
          // Missing counts use "*". Keep the default "n/a" load until both
          // counts are numeric; placeholders cannot be used in arithmetic.
          if ( is_numeric( $cque )  &&  is_numeric( $crun ) )
          {
          if ( $cque != 0  &&   $crun != 0 )
          {
            $qrrat     = (int)( ( $crun * 100 ) / $cque );
            if ( $qrrat < 80 )
              $clload     = "<td class='wait-long'>long</td>";
            else if ( $qrrat > 120 )
              $clload     = "<td class='wait-short'>short</td>";
            else
              $clload     = "<td class='wait-medium'>medium</td>";
          }

          else if ( $cque == 0 )
            $clload     = "<td class='wait-short'>short</td>";

          else
            $clload     = "<td class='wait-long'>long</td>";
          }
        }
  
        else if ( $cluster->status == 'down' )
        {
          $clstat   = "<td class='text-red'>$status_label</td>";
        }
  
        else if ( $cluster->status == 'draining' )
        {
          $clstat   = "<td class='text-darkviolet'>$status_label</td>";
        }

        ++$visible_rows;
        $clname = $cluster->name;
        if ( preg_match( '/-gamc/', $cluster->short_name ) )
        {  // Keep track of "-gamc" type names
           if ( $ngamc == 0 )
              $gamcnms  = $cluster->short_name;
           else
              $gamcnms .= "|$cluster->short_name";
           $ngamc++;
        }

        $value = "$clname:$cluster->short_name:$cluster->queue";
        $text .= "     <tr><td class='cluster' width=150 >" .
                 "$cluster->short_name</td>\n" .
                 "$clstat " .
                 "<td>$cluster->queue</td>"   .
                 "<td>$cluster->running / $cluster->queued</td> " .
                 "$clload</tr>\n";

        if ( $disabled == "" )
           $checked = "";
      }
    }
    if ( $visible_rows === 0 )
      $text .= "<tr><td colspan='5'>No clusters are listed for this account.</td></tr>";
    $mctext = "";
    if ( $ngamc > 0 )
    {  // Add note about choosing "-gamc" cluster
       $mctext .= <<<HTML
       </table>
       <table>
HTML;
    }

    $text .= <<<HTML
    $mctext
    </table></div>

HTML;
  }

  else
  {
    $text .= <<<HTML
    <p class='message'>Cluster authorizations cannot be found. Try 
       logging in again, and if that doesn&rsquo;t work contact 
       the system administrator.</p>
    <p><a href='login_form.php'>Login form</a></p>

HTML;

  }

  $text .= "     </fieldset>\n";

  return( $text );
}

// Function to return appropriate clusters
function tigre( $force_pmg = false )
{
  global $clusters;
  global $global_cluster_details;

  if ( $_SESSION['userlevel'] < 2 )
    return( "" );

  $fieldset_id = $force_pmg ? 'parallel-clusters' : 'clusters';
  $text = "    <fieldset class='mt-1em cluster-options' id='$fieldset_id'>\n" .
          "      <legend>Select Cluster</legend>\n";

  ## do we have mgroupcount && mc_iterations > 1?
  $pmg_job =
      $force_pmg
      || (
          array_key_exists( 'payload_mgr', $_SESSION )
          && array_key_exists( 'job_parameters',  $_SESSION[ 'payload_mgr' ] )
          && array_key_exists( 'req_mgroupcount', $_SESSION[ 'payload_mgr' ][ 'job_parameters' ] )
          && $_SESSION[ 'payload_mgr' ][ 'job_parameters' ][ 'req_mgroupcount' ] > 1
          && array_key_exists( 'mc_iterations', $_SESSION[ 'payload_mgr' ][ 'job_parameters' ] )
          && $_SESSION[ 'payload_mgr' ][ 'job_parameters' ][ 'mc_iterations' ] > 1
      )
      ;

  // Double check cluster authorizations
  if ( $_SESSION['userlevel'] >= 4         ||
       ( isset($_SESSION['clusterAuth'])   &&
         count($_SESSION['clusterAuth']) > 0) )
  {
    $text .= <<<HTML
    <div class='table-scroll'><table>
    <tr><th>Cluster</th><th>Status</th><th>Queue Name</th> <th>Running / Queued</th> <th>Likely Run Wait</th></tr>

HTML;

    // An active metascheduler pool, when one is listed and usable, is the
    // preselected destination; otherwise the first usable cluster, as before.
    $listed = function ( $cluster ) use ( $pmg_job, $global_cluster_details ) {
      return (
            in_array( $cluster->short_name, $_SESSION['clusterAuth'] )
            && array_key_exists( $cluster->short_name, $global_cluster_details )
            && (
                (
                 ## pmg job and pmj true
                 $pmg_job
                 && array_key_exists( 'pmg', $global_cluster_details[$cluster->short_name] )
                 && $global_cluster_details[$cluster->short_name]['pmg'] == true
                )
                ||
                (
                 ## !pmg job and pmjonly not set or false
                 !$pmg_job
                 && (
                      !array_key_exists( 'pmgonly', $global_cluster_details[$cluster->short_name] )
                      || $global_cluster_details[$cluster->short_name]['pmgonly'] == false
                 )
                )
            )
            );
    };
    $preselect = null;
    foreach ( $clusters as $cluster )
    {
      if ( ! $listed( $cluster ) || $cluster->status == 'down' || $cluster->status == 'draining' )
        continue;
      if ( $preselect === null )
        $preselect = $cluster->short_name;
      if ( isset( $global_cluster_details[ $cluster->short_name ]['clusters'] ) )
      {
        $preselect = $cluster->short_name;
        break;
      }
    }
    $gamcnms  = "";
    $ngamc    = 0;
  
    foreach ( $clusters as $cluster )
    {
        ## Only list clusters that are authorized for the user
        if ( $listed( $cluster ) )
        {
        $disabled = ( $cluster->status == 'down' ) ? " disabled='disabled'" : "";
        $disabled = ( $cluster->status == 'draining' ) ? " disabled='disabled'" : $disabled;
        $clload   = "<td>n/a</td>";
        $health = htmlspecialchars( (string) $cluster->status, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
        $status_label = "<span class='cluster-status $health'>$health</span>";
        $clstat   = "<td>$status_label</td>";

        // Color-code entry based on status and queue counts
        if ( $cluster->status != 'down'  &&  $cluster->status != 'draining' )
        {
          // A failed health probe reports 'warn' for a real cluster; a
          // degraded pool (some members down/draining/warn/unauthorized)
          // reports it too, for a different reason -- cluster_warn_tooltip()
          // tells them apart.
          $clstat   = ( $cluster->status == 'warn' )
                    ? "<td class='text-darkorange' title='" . cluster_warn_tooltip( $cluster->short_name, $global_cluster_details ) . "'>$status_label</td>"
                    : "<td class='text-green'>$status_label</td>";
          $cque     = $cluster->queued;
          $crun     = $cluster->running;
  
          // Missing counts use "*". Keep the default "n/a" load until both
          // counts are numeric; placeholders cannot be used in arithmetic.
          if ( is_numeric( $cque )  &&  is_numeric( $crun ) )
          {
          if ( $cque != 0  &&   $crun != 0 )
          {
            $qrrat     = (int)( ( $crun * 100 ) / $cque );
            if ( $qrrat < 80 )
              $clload     = "<td class='wait-long'>long</td>";
            else if ( $qrrat > 120 )
              $clload     = "<td class='wait-short'>short</td>";
            else
              $clload     = "<td class='wait-medium'>medium</td>";
          }

          else if ( $cque == 0 )
            $clload     = "<td class='wait-short'>short</td>";

          else
            $clload     = "<td class='wait-long'>long</td>";
          }
        }
  
        else if ( $cluster->status == 'down' )
        {
          $clstat   = "<td class='text-red'>$status_label</td>";
        }
  
        else if ( $cluster->status == 'draining' )
        {
          $clstat   = "<td class='text-darkviolet'>$status_label</td>";
        }

        $clname = $cluster->name;
        if ( preg_match( '/-gamc/', $cluster->short_name ) )
        {  // Keep track of "-gamc" type names
           if ( $ngamc == 0 )
              $gamcnms  = $cluster->short_name;
           else
              $gamcnms .= "|$cluster->short_name";
           $ngamc++;
        }

        $value = "$clname:$cluster->short_name:$cluster->queue";
        $checked = $cluster->short_name === $preselect ? " checked='checked'" : "";
        $text .= "     <tr><td class='cluster' width=150 >" .
                 "<input type='radio' name='cluster' " .
                 "value='$value'$checked$disabled />" .
                 "$cluster->short_name</td>\n" .
                 "$clstat " .
                 "<td>$cluster->queue</td>"   .
                 "<td>$cluster->running / $cluster->queued</td> " .
                 "$clload</tr>\n";
      }
    }
    $mctext = "";
##    if ( $ngamc > 0 )
##    {  // Add note about choosing "-gamc" cluster
##       $mctext .= <<<HTML
##       </table><table><tr><td class='text-darkviolet'>
##<b>N.B.</b> For GA-MC jobs, select any existing "-gamc" variation of a chosen cluster.</td></tr>
## HTML;
##    }
    $text .= <<<HTML
    $mctext
    </table></div>
    <p><input class='submit action-primary' type='submit' name='TIGRE' value='Submit'/></p>

HTML;
  }

  else
  {
    $text .= <<<HTML
    <p class='message'>Cluster authorizations cannot be found. Try 
       logging in again, and if that doesn&rsquo;t work contact 
       the system administrator.</p>
    <p><a href='login_form.php'>Login form</a></p>

HTML;

  }

  $text .= "     </fieldset>\n";

  ## debugging
  ## file_put_contents( "/tmp/debug2", json_encode( $_SESSION[ 'payload_mgr' ], JSON_PRETTY_PRINT ) );
  ## $text .= $pmg_job ? "is pmg_job" : "not pmg_job";

  return( $text );
}

/**
 * Generates a Universally Unique IDentifier, version 4.
 *
 * RFC 4122 (http://www.ietf.org/rfc/rfc4122.txt) defines a special type of Globally
 * Unique IDentifiers (GUID), as well as several methods for producing them. One
 * such method, described in section 4.4, is based on truly random or pseudo-random
 * number generators, and is therefore implementable in a language like PHP.
 *
 * We choose to produce pseudo-random numbers with the Mersenne Twister, and to always
 * limit single generated numbers to 16 bits (ie. the decimal value 65535). That is
 * because, even on 32-bit systems, PHP's RAND_MAX will often be the maximum *signed*
 * value, with only the equivalent of 31 significant bits. Producing two 16-bit random
 * numbers to make up a 32-bit one is less efficient, but guarantees that all 32 bits
 * are random.
 *
 * The algorithm for version 4 UUIDs (ie. those based on random number generators)
 * states that all 128 bits separated into the various fields (32 bits, 16 bits, 16 bits,
 * 8 bits and 8 bits, 48 bits) should be random, except : (a) the version number should
 * be the last 4 bits in the 3rd field, and (b) bits 6 and 7 of the 4th field should
 * be 01. We try to conform to that definition as efficiently as possible, generating
 * smaller values where possible, and minimizing the number of base conversions.
 *
 * @copyright   Copyright (c) CFD Labs, 2006. This function may be used freely for
 *              any purpose ; it is distributed without any form of warranty whatsoever.
 * @author      David Holmes <dholmes@cfdsoftware.net>
 *
 * @return  string  A UUID, made up of 32 hex digits and 4 hyphens.
 */

function uuid() {
   
    // The field names refer to RFC 4122 section 4.1.2

    return sprintf('%04x%04x-%04x-%03x4-%04x-%04x%04x%04x',
        mt_rand(0, 65535), mt_rand(0, 65535), // 32 bits for "time_low"
        mt_rand(0, 65535), // 16 bits for "time_mid"
        mt_rand(0, 4095),  // 12 bits before the 0100 of (version) 4 for "time_hi_and_version"
        bindec(substr_replace(sprintf('%016b', mt_rand(0, 65535)), '01', 6, 2)),
            // 8 bits, the last two of which (positions 6 and 7) are 01, for "clk_seq_hi_res"
            // (hence, the 2nd hex digit after the 3rd hyphen can only be 1, 5, 9 or d)
            // 8 bits for "clk_seq_low"
        mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535) // 48 bits for "node" 
    ); 
}

// Function to send out an arbitrary email message
function LIMS_mailer( $email, $subject, $message )
{
  global $org_name, $admin_email;     // From config.php

  $now = time();
  $servname = $_SERVER['SERVER_NAME'];

  //$headers = "From: $org_name Admin<$admin_email>"     . "\n";
  //$headers = "From: us3@uslims3.aucsolutions.com"     . "\n";       
   $headers = "From: us3@" . $servname . "\n";       
  

  // Set the reply address
  $headers .= "Reply-To: $org_name<$admin_email>"      . "\n";
  $headers .= "Return-Path: $org_name<$admin_email>"   . "\n";

  // Try to avoid spam filters
  $headers .= "Message-ID: <" . $now . "info@" . $servname . ">\n";
  $headers .= "X-Mailer: PHP v" . phpversion()         . "\n";
  $headers .= "MIME-Version: 1.0"                      . "\n";
  $headers .= "Content-Transfer-Encoding: 8bit"        . "\n";

  mail($email, "$subject - $now", $message, $headers);
}

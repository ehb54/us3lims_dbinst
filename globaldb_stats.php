<?php
/*
 * globaldb_stats.php
 *
 * A home page for generating/viewing/exporting global database stats. Host operators only: the
 * rebuild copies every instance's people and jobs into one database, which is a host duty.
 * The rebuild is a POST with the page's token, audited, and one at a time. Where the host keeps
 * its database credentials out of the web tier (no us3php and limsadmin sections in the web
 * credential file), the rebuild is the host command `uslims_usage.php --create` and the quarterly
 * report reads through the read-only [globalstats] entry, when the host provides one.
 *
 */
include_once 'checkinstance.php';
include 'config.php';
include 'db.php';
include 'current_db_list.php';
include 'lib/utility.php';
include 'lib/host_operator.php';
include 'lib/host_sql.php';
include_once 'lib/report_authority.php';

host_operator_require( $_SESSION );   // Host operators only: level 5 and on the host's list

// The instance database also decides (level 5 and this page) with the person's sign-in token
if ( ! export_allowed( $link, 'globaldb_stats' ) )
{
  header('Location: index.php');
  exit();
}

$global_db = 'uslims3_global';

// What this web tier may open. Present on hosts that have not moved their credentials out of reach.
$v1pass = $configs[ 'us3php' ][ 'password' ] ?? null;
$v2pass = $configs[ 'limsadmin' ][ 'password' ] ?? null;
$can_generate = is_string( $v1pass ) && is_string( $v2pass );
// The global database for the report: the legacy admin account, else the read-only entry the host provides
if ( is_string( $v2pass ) )
  $stats_login = array( 'lims3_admin', $v2pass );
elseif ( isset( $configs[ 'globalstats' ][ 'user' ], $configs[ 'globalstats' ][ 'password' ] ) )
  $stats_login = array( (string) $configs[ 'globalstats' ][ 'user' ], (string) $configs[ 'globalstats' ][ 'password' ] );
else
  $stats_login = null;

$conn1 = null;   // the instance databases, opened for the rebuild only
$conn2 = null;   // the global database

function stats_open_global()
{
  global $conn2, $stats_login, $dbhost, $global_db;

  if ( $conn2 === null && $stats_login !== null )
    $conn2 = @mysqli_connect( $dbhost, $stats_login[ 0 ], $stats_login[ 1 ], $global_db ) ?: null;
  return $conn2;
}

// Make sure output buffering is off and cleared for this page
while (ob_get_level())
  ob_end_flush();

if (ob_get_length() === false)
  ob_start();

$cluster_list = array(
                'ls5.tacc.utexas.edu'             => 'lonestar5',
                'stampede2.tacc.xsede.org'        => 'stampede2',
                'comet.sdsc.edu'                  => 'comet',
                'juwels.fz-juelich.de'            => 'juwels',
                'uslims.uleth.ca'                 => 'demeler3'
                );

// Figure out which clusters were selected
$selected_clusters = array();
if ( $_POST )
{
  foreach ( $_POST as $key => $value )
  {
    // HTML translates the periods into underscores
    $key = implode( '.', explode( '_', $key ) );
    if ( array_key_exists( $key, $cluster_list ) )
      $selected_clusters[$key] = $cluster_list[$key];
  }
}

else
  $selected_clusters = $cluster_list;

// Start displaying page
$page_title = 'Global DB Statistics';
$js  = 'js/export.js';
include 'header.php';

?>
<!-- Begin page content -->
<div id='content'>

  <h1 class="title">Global DB Statistics</h1>
  <!-- Place page content here -->

<?php
echo host_operator_notice( $_SESSION );

// Generate global data or view/export report
if (isset($_POST['generate']))
  generate_request();

else if ( isset($_POST['by_quarter']) )
{
  if ( stats_open_global() === null )
    echo "<p class='message'>The report cannot read the global database from the web: this host has no read-only"
       . " [globalstats] entry in the web credential file. Run <code>uslims_usage.php --csv</code> on the host.</p>\n";
  else
    by_quarter();
}

// Menu and general stuff
$start_year_menu = start_year_menu();

// Develop cluster checkboxes
$cluster_boxes = '';
foreach ( $cluster_list as $key => $value )
{
  $checked = ( array_key_exists( $key, $selected_clusters ) ) 
           ? " checked='checked'" : "" ;
  $cluster_boxes .= "  <tr><td><input type='checkbox' name='$key' \n" .
                    "                $checked />$key</td></tr>\n";
}
$count_boxes = count( $cluster_list ) + 1;

$csrf_field = "<input type='hidden' name='csrf_token' value='" . host_h( csrf_token() ) . "' />";
$self_url   = host_h( $_SERVER['PHP_SELF'] );
$generate_cell = $can_generate
  ? "<input type='submit' name='generate' value='Generate Global DB' /> (Just do this once.)"
  : "Run <code>uslims_usage.php --create</code> on the host to rebuild the global tables.";

echo <<<HTML
<form action="$self_url" method='post'>
  $csrf_field
  <fieldset>
  <label>Select from the following information</label>

  <table cellspacing='10' cellpadding='0' class='noborder'>
  <tr><th>Starting year for report:</th>
      <td>$start_year_menu</td>
  </tr>

  <tr><th rowspan='$count_boxes'>Clusters to include:</th></tr>
$cluster_boxes

  <tr><th rowspan='2'>Actions:</th>
      <td>$generate_cell</td>
  </tr>
  <tr><td><input type='submit' name='by_quarter' value='Quarterly Report' /></td>
  </tr>
  
  </table>
  </fieldset>
</form>

HTML;

?>
</div>

<?php
include $common_dir . 'footer.php';
exit();

// Function to create a starting year dropdown list box
function start_year_menu()
{
  $earliest_year = 2011;
  $current_year  = date( 'Y' );

  // Keep previously-selected year, if possible
  $start_year = $_POST['start_year'] ?? $current_year - 1;

  $menu = "<select name='start_year' size='1'>\n";
  for ( $year = $earliest_year; $year <= $current_year; $year++ )
  {
    $selected = ( $year == $start_year ) ? " selected='selected'" : "";
    $menu    .= "  <option value='$year'$selected>$year</option>\n";
  }

  $menu .= "</select>\n";

  return $menu;
}

/*
 * The rebuild request: the page's token, the credentials, one rebuild at a time, and a record of
 * its start and end (or of why it was refused). The statements of generate() are unchanged.
 */
function generate_request()
{
  global $link, $dbname, $dbhost, $can_generate, $v1pass, $v2pass, $global_db, $conn1, $conn2;

  if ( !hash_equals( csrf_token(), (string) ( $_POST['csrf_token'] ?? '' ) ) )
  {
    echo "<p class='message'>The form expired. Nothing was rebuilt; submit it again.</p>\n";
    return;
  }
  if ( !$can_generate )
  {
    echo "<p class='message'>This web tier holds no database credentials for the rebuild. Run"
       . " <code>uslims_usage.php --create</code> on the host.</p>\n";
    return;
  }

  $conn1 = @mysqli_connect( $dbhost, 'us3php', $v1pass, $dbname );
  $conn2 = @mysqli_connect( $dbhost, 'lims3_admin', $v2pass, $global_db );
  if ( !$conn1 || !$conn2 )
  {
    echo "<p class='message'>Could not connect to the databases for the rebuild.</p>\n";
    return;
  }

  // A named lock on the server: a second rebuild, from any instance, is refused while one runs
  $got = mysqli_query( $conn2, "SELECT GET_LOCK( 'us3_global_stats_rebuild', 0 )" );
  $row = $got ? mysqli_fetch_row( $got ) : null;
  if ( !$row || (int) $row[0] !== 1 )
  {
    host_stats_audit_call( $link, $dbname, 'REFUSED', 'another rebuild is running' );
    echo "<p class='message'>Another rebuild is running. Try again when it has finished.</p>\n";
    return;
  }
  if ( !host_stats_audit_call( $link, $dbname, 'START', 'rebuild' ) )
  {
    mysqli_query( $conn2, "DO RELEASE_LOCK( 'us3_global_stats_rebuild' )" );
    echo "<p class='message'>The rebuild could not be recorded in the audit, so it was not started.</p>\n";
    return;
  }

  generate();

  host_stats_audit_call( $link, $dbname, 'DONE', '' );
  mysqli_query( $conn2, "DO RELEASE_LOCK( 'us3_global_stats_rebuild' )" );
}

function host_stats_audit_call( $link, $dbname, $phase, $detail )
{
  require_once __DIR__ . '/lib/job_authority.php';
  $rows = job_authority_call( $link, $dbname, 'host_stats_audit', 'sss', array( report_authority_token(), $phase, $detail ) );
  return $rows && (int) $rows[0]['status'] === 0;
}

/*
 * Function to copy selected db information from different individual lims
 *  tables into a temporary global database
 */
function generate()
{
  global $dblist;
  global $conn1, $conn2;
  global $dbhost;

  // We probably need more time for this one
  set_time_limit(600);

  $global_db =    'uslims3_global';

  // Delete existing records from global DB

  $query  = "DELETE FROM submissions ";
  mysqli_query( $conn2, $query )
        or die("Query failed : $query\n" . mysqli_error($conn2));

  $query  = "DELETE FROM investigators ";
  mysqli_query( $conn2, $query )
        or die("Query failed : $query\n" . mysqli_error($conn2));

  echo "<pre>\n";

  // Now get info from each database and add it
  foreach ( $dblist as $db )
  {
    echo "Using $db.";

    $query  = "SELECT q.HPCAnalysisRequestID, startTime, endTime, " .
              "CPUTime, clusterName, CPUCount, " .
              "i.personID AS investigatorID, s.personID AS submitterID, " .
              "CONCAT(i.lname, ', ', i.fname) AS investigatorName, " .
              "CONCAT(s.lname, ', ', s.fname) AS submitterName " .
              "FROM HPCAnalysisRequest q, HPCAnalysisResult r, " .
              "people i, people s " .
              "WHERE q.HPCAnalysisRequestID = r.HPCAnalysisRequestID " .
              "AND investigatorGUID = i.personGUID " .
              "AND submitterGUID = s.personGUID " .
              "AND clusterName IS NOT NULL ";          // These are canceled jobs
    mysqli_select_db( $conn1, $db )
              or die("Could not select database $db on $dbhost.");
    $result = mysqli_query( $conn1, $query )
              or die("Query failed : $query\n" . mysqli_error($conn1));
    echo ".";
    ob_flush();
    flush();

    // Now update the global database
    while ( $row = mysqli_fetch_array($result) )
    {
      // Make variables
      foreach ($row as $key => $value )
      {
        $$key = $value;
      }
      $investigatorName = preg_replace( "/D\'/", "D", $investigatorName );
      $submitterName    = preg_replace( "/D\'/", "D", $submitterName );

      // Values come from tenant databases; each goes into the global database escaped
      $esc = function ( $v ) use ( $conn2 ) { return mysqli_real_escape_string( $conn2, (string) $v ); };
      $query  = "INSERT INTO submissions " .
                "SET HPCAnalysis_ID = " . (int) $HPCAnalysisRequestID . ", " .
                "db = '" . $esc( $db ) . "', " .
                "DateTime = '" . $esc( $startTime ) . "', " .
                "EndDateTime = '" . $esc( $endTime ) . "', " .
                "CPUTime = '" . $esc( $CPUTime ) . "', " .
                "Cluster_Name = '" . $esc( $clusterName ) . "', " .
                "CPU_Number = " . (int) $CPUCount . ", " .
                "InvestigatorID = " . (int) $investigatorID . ", " .
                "Investigator_Name = '" . $esc( $investigatorName ) . "', " .
                "SubmitterID = " . (int) $submitterID . ", " .
                "Submitter_Name = '" . $esc( $submitterName ) . "' ";
      mysqli_query( $conn2, $query )
            or die("Query failed : $query\n" . mysqli_error($conn2));
    }
    echo ".";
    ob_flush();
    flush();

    // Now a table of investigator statistics
    $query  = "SELECT personID, " .
              "CONCAT(lname, ', ', fname) AS investigatorName, " .
              "email, signup, lastLogin, userlevel " .
              "FROM people " .
              "ORDER BY lname, fname ";
    mysqli_select_db( $conn1, $db )
              or die("Could not select database $db on $dbhost, $db.");
    $result = mysqli_query( $conn1, $query )
              or die("Query failed : $query\n" . mysqli_error($conn1));
    echo ".";
    ob_flush();
    flush();

    // Now the global database
    while ( $row = mysqli_fetch_array($result) )
    {
      // Make variables
      foreach ($row as $key => $value )
      {
        $$key = $value;
      }
      $investigatorName = preg_replace( "/D\'/", "D", $investigatorName );

      // The global tables are in the global database: this insert went to the instance connection before
      $esc = function ( $v ) use ( $conn2 ) { return mysqli_real_escape_string( $conn2, (string) $v ); };
      $query  = "INSERT INTO investigators " .
                "SET InvestigatorID = " . (int) $personID . ", " .
                "Investigator_Name = '" . $esc( $investigatorName ) . "', " .
                "db = '" . $esc( $db ) . "', " .
                "Email = '" . $esc( $email ) . "', " .
                "Signup = '" . $esc( $signup ) . "', " .
                "LastLogin = '" . $esc( $lastLogin ) . "', " .
                "Userlevel = '" . $esc( $userlevel ) . "' ";
      mysqli_query( $conn2, $query )
            or die("Query failed : $query\n" . mysqli_error($conn2));

      echo ".";
      ob_flush();
      flush();
    }

    echo "\n";
  }

  echo "</pre>\n";
}

/*
 * Produces a table with quarterly statistics report information
 *  on individual cluster usage. Uses HPC result tables
 *  across all databases
 * Be sure to use the generate() function first, to create a global 
 *  database with all the information we need.
 *
 */
function by_quarter()
{
  global $conn2, $dbhost;
  global $page_title;
  global $selected_clusters;

  $end_year  = date( 'Y' );

  // Keep selected year, if possible
  $start_year = $_POST['start_year'] ?? $end_year - 1;

  $cluster_comma_list = "'" . implode( "', '", array_keys( $selected_clusters ) ) . "'";

  $quarters = array( '', '1st', '2nd', '3rd', '4th' );

  $super_tot = 0;

  $column_count = count( $selected_clusters ) + 5;
  echo <<<HTML
  <table cellpadding='10' cellspacing='0' class='style1'>
    <thead>
    <tr><th colspan='$column_count'>Cluster Usage Report ($start_year - $end_year)</th></tr>
    </thead>

    <tfoot>
      <tr><td colspan='$column_count'><input type='button' value='Export'
                     class='onclick-export-file' />
          </td></tr>
    </tfoot>

    <tbody>

HTML;
    
  // For export file
  $export  = array();
  $counter = 0;

  for ( $year = $start_year; $year <= $end_year; $year++ )
  {
    // Column headings
    echo "  <tr class='bg-lightblue'><th>Quarter/<br />\n" .
         "          $year</th>\n";
    $export[$counter]['Quarter'] = $year;
    foreach ( $selected_clusters as $cluster => $shortname )
    {
      echo "      <th>$shortname</th>\n";
      $export[$counter][$shortname] = '';
    }

    // The last few columns
    echo <<<HTML
      <th>Total</th>
      <th>#Investigators</th>
      <th>#Submitters</th>
      <th>#Jobs</th>
  </tr>

HTML;
    
    $export[$counter]['Total']         = '';
    $export[$counter]['Investigators'] = '';
    $export[$counter]['Submitters']    = '';
    $export[$counter]['Jobs']          = '';
    $counter++;

    $grand_tot = 0;

    for ( $quarter = 1; $quarter <= 4; $quarter++)
    {
      switch ( $quarter )
      {
          case 1 :
            $start = "$year-01-01";
            $end   = "$year-03-31";
            break;

          case 2 :
            $start = "$year-04-01";
            $end   = "$year-06-30";
            break;

          case 3 :
            $start = "$year-07-01";
            $end   = "$year-09-30";
            break;

          case 4 :
            $start = "$year-10-01";
            $end   = "$year-12-31";
            break;

          default :
            break;
      }

      // Start a row
      $quarter_sum = 0;
      echo "  <tr><th>{$quarters[$quarter]}</th>\n";
      $export[$counter]['Quarter'] = $quarters[$quarter];
      foreach ( $selected_clusters as $cluster => $shortname )
      {
        // CPUTime is in seconds, so 60 * 60 = hours
        $query  = "SELECT SUM(CPUTime*CPU_Number)/3600.0 " .
                  "FROM submissions " .
                  "WHERE Cluster_Name = '$cluster' " .
                  "AND DateTime >= '$start 00:00:00' " .
                  "AND DateTime <= '$end 23:59:59' ";
        $result = mysqli_query( $conn2, $query )
                  or die("Query failed : $query\n" . mysqli_error($conn2));
   
        list($time) = mysqli_fetch_array($result);
        $time = ( $time == NULL ) ? 0 : $time;
        $quarter_sum += $time;

        echo "      <td>" . round($time, 1) . "</td>\n";
        $export[$counter][$shortname] = round($time, 1);
      }
   
      // Now let's get investigator and submitter stats
      $query  = "SELECT COUNT(DISTINCT Investigator_Name), " .
                "COUNT(DISTINCT Submitter_Name), " .
                "COUNT(DISTINCT HPCAnalysis_ID) " .
                "FROM submissions " .
                "WHERE Cluster_Name IN ( $cluster_comma_list ) " .
                "AND DateTime >= '$start 00:00:00' " .
                "AND DateTime <= '$end 23:59:59' ";
      $result = mysqli_query( $conn2, $query )
                or die("Query failed : $query\n" . mysqli_error($conn2));
   
      $grand_tot += $quarter_sum;
      $quarter_sum_rounded = round( $quarter_sum, 1 );
   
      list($inv_count, $sub_count, $job_count) = mysqli_fetch_array($result);
      echo <<<HTML
      <td>$quarter_sum_rounded</td>
      <td>$inv_count</td>
      <td>$sub_count</td>
      <td>$job_count</td>
  </tr>

HTML;
      $export[$counter]['Total']         = $quarter_sum_rounded;
      $export[$counter]['Investigators'] = $inv_count;
      $export[$counter]['Submitters']    = $sub_count;
      $export[$counter]['Jobs']          = $job_count;

      $counter++;
    }

    // In this case it's probably easier just to do another query for totals
    $start   = "$year-01-01";
    $end     = "$year-12-31";

    echo " <tr><th>Tot</th>\n";
    $export[$counter]['Quarter'] = 'Tot';
    foreach ( $selected_clusters as $cluster => $shortname)
    {
      // CPUTime is in seconds, so 60 * 60 = hours
      $query  = "SELECT SUM(CPUTime*CPU_Number)/3600.0 " .
                "FROM submissions " .
                "WHERE Cluster_Name = '$cluster' " .
                "AND DateTime >= '$start 00:00:00' " .
                "AND DateTime <= '$end 23:59:59' ";
      $result = mysqli_query( $conn2, $query )
                or die("Query failed : $query\n" . mysqli_error($conn2));
   
      list($time) = mysqli_fetch_array($result);
      $time = ( $time == NULL ) ? 0 : $time;
      echo "      <th>" . round($time, 1) . "</th>\n";
      $export[$counter][$shortname] = round($time, 1);
    }

    // Now let's get investigator and submitter stats
    $query  = "SELECT COUNT(DISTINCT Investigator_Name), " .
              "COUNT(DISTINCT Submitter_Name), " .
              "COUNT(DISTINCT HPCAnalysis_ID) " .
              "FROM submissions " .
              "WHERE Cluster_Name IN ( $cluster_comma_list ) " .
              "AND DateTime >= '$start 00:00:00' " .
              "AND DateTime <= '$end 23:59:59' ";
    $result = mysqli_query( $conn2, $query )
              or die("Query failed : $query\n" . mysqli_error($conn2));

    list($inv_count, $sub_count, $job_count) = mysqli_fetch_array($result);
    $grand_tot_rounded = round( $grand_tot, 1 );
    echo <<<HTML
      <th>$grand_tot_rounded</th>
      <th>$inv_count</th>
      <th>$sub_count</th>
      <th>$job_count</th>
  </tr>

HTML;

    $export[$counter]['Total']         = $grand_tot_rounded;
    $export[$counter]['Investigators'] = $inv_count;
    $export[$counter]['Submitters']    = $sub_count;
    $export[$counter]['Jobs']          = $job_count;

    $super_tot += $grand_tot;

    $counter++;
  }

  // Now let's get a super-grant total from all years
  $start   = "$start_year-01-01";
  $end     = "$end_year-12-31";

  echo "  <tr><th>All</th>\n";
  $export[$counter]['Quarter'] = 'All';

  foreach ( $selected_clusters as $cluster => $shortname )
  {
    // CPUTime is in seconds, so 60 * 60 = hours
    $query  = "SELECT SUM(CPUTime*CPU_Number)/3600.0 " .
              "FROM submissions " .
              "WHERE Cluster_Name = '$cluster' " .
              "AND DateTime >= '$start 00:00:00' " .
              "AND DateTime <= '$end 23:59:59' ";
    $result = mysqli_query( $conn2, $query )
              or die("Query failed : $query\n" . mysqli_error($conn2));

    list($time) = mysqli_fetch_array($result);
    $time = ( $time == NULL ) ? 0 : $time;
    echo "      <th>" . round($time, 1) . "</th>\n";
    $export[$counter][$shortname] = round($time, 1);
  }

  // Now let's get investigator and submitter stats
  $query  = "SELECT COUNT(DISTINCT Investigator_Name), " .
            "COUNT(DISTINCT Submitter_Name), " .
            "COUNT(DISTINCT HPCAnalysis_ID) " .
            "FROM submissions " .
            "WHERE Cluster_Name IN ( $cluster_comma_list ) " .
            "AND DateTime >= '$start 00:00:00' " .
            "AND DateTime <= '$end 23:59:59' ";
  $result = mysqli_query( $conn2, $query )
            or die("Query failed : $query\n" . mysqli_error($conn2));

  list($inv_count, $sub_count, $job_count) = mysqli_fetch_array($result);
  $super_tot_rounded = round( $super_tot, 1 );
  echo <<<HTML
      <th>$super_tot_rounded</th>
      <th>$inv_count</th>
      <th>$sub_count</th>
      <th>$job_count</th>
  </tr>

HTML;

  echo "</tbody>\n" .
       "</table>\n";

  $export[$counter]['Total']         = $super_tot_rounded;
  $export[$counter]['Investigators'] = $inv_count;
  $export[$counter]['Submitters']    = $sub_count;
  $export[$counter]['Jobs']          = $job_count;

  $notes = <<<HTML

  <h4>Notes:</h4>

  <ul><li>Time is in CPU - Hours</li>

      <li>The totals at the bottom of the investigators and submitters columns 
          don&rsquo;t necessarily add up to the total of the numbers in the 
          columns. This is because the total is the number of unique individuals. 
          In other words, some people might have submitted jobs in more than 
          one quarter, but the total would only count them once.</li>
  </ul>


HTML;

  echo $notes;
  //$export[$counter]['Notes'] = strip_tags( $notes );

  $_SESSION['exporttitle']    = $page_title;
  $_SESSION['exportfile']     = $export;
  $_SESSION['exportproducer'] = array( 'id' => (int) $_SESSION['id'], 'page' => 'globaldb_stats', 'time' => time() );

}
?>

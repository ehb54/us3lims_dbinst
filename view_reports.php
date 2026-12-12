<?php
/*
 * view_reports.php
 *
 * View the report information that was stored in the DB by UltraScan III
 *
 */
include_once 'checkinstance.php';

if ( ! isset( $_SESSION['id'] ) )
{
  header('Location: index.php');
  exit();
}
// Buffered so a refused request can be answered as a missing page after the header is built
$report_ob_floor = ob_get_level();
ob_start();

$myID = $_SESSION['id'];

include 'config.php';
include 'db.php';
global $link;
include 'lib/utility.php';
include 'lib/reports.php';
ini_set('display_errors', 'On');

// The database decides who may read reports; a person with no report access gets a missing page
if ( report_picker_people( $link ) === null )
  report_not_found( $report_ob_floor );

// Start displaying page
$page_title = "View Reports";
$css = 'css/reports.css?v=5855cc374ffa';
$js  = 'js/reports.js';
include 'header.php';

?>
<!-- Begin page content -->
<div id='content' class='selector-page'>

  <h1 class="title">View Reports</h1>
  <!-- Place page content here -->

<?php
if ( isset( $_POST['change_cell'] ) )
{
   $personID = $_POST['personID'] ?? $myID;
   $reportID = $_POST['reportID'] ?? -1;

   $person_info = people_select( $link, 'people_select', $personID );
   $run_info    = run_select( $link, 'run_select', $reportID, $personID );
   $triple_list = tripleList( $link, $reportID );
   $combo_info  = combo_info( $link, $reportID );

  $text =<<<HTML
  <div id='personID'>$person_info</div>
  <div id='report_content'>
    <div id='runID'>$run_info</div>
    <div id='tripleID'>$triple_list</div>
    <div id='combos'>$combo_info</div>
  </div>

  <script src='js/reports_install_change_handlers.js' type='text/javascript'></script>
HTML;
}

else if ( isset( $_GET['triple'] ) )
{
   $docTypes = array();
   if ( isset( $_GET['a'] ) )
   {
      // Check the listed document types against the db
      $proposed_docTypes = explode( ',', $_GET['a'] );

      $dbTypes = array();
      $query  = "SELECT DISTINCT documentType FROM reportDocument " .
                "ORDER BY documentType ";
      $result = mysqli_query( $link, $query )
                or die( "Query failed : $query<br />\n" . mysqli_error($link) );
      while ( list( $dbType ) = mysqli_fetch_array( $result ) )
         $dbTypes[] = $dbType;

      // Now prune out document types that aren't in the db
      $docTypes = array();
      foreach ( $proposed_docTypes as $t )
      {
          if ( in_array( $t, $dbTypes ) )
             $docTypes[] = $t;
      }
   }

   $text = tripleDetail( $link, $_GET['triple'], $docTypes );
   if ( $text === null )
      report_not_found( $report_ob_floor );
}

else if ( isset( $_GET['combo'] ) )
{
   $text = comboDetail( $link, $_GET['combo'] );
   if ( $text === null )
      report_not_found( $report_ob_floor );
}

else
{
  $personID = $_GET['personID'] ?? $myID;
  $reportID = $_GET['reportID'] ?? -1;
  $person_info = people_select( $link, 'people_select', $personID );
  $run_info    = run_select( $link, 'run_select', $reportID, $personID );
  $triple_list = "";
  $combo_info  = "";
  if ("$reportID" != "-1")
  {
      $triple_list = tripleList( $link, $reportID );
      $combo_info  = combo_info( $link, $reportID );
  }

  $text =<<<HTML
  <div id='personID'>$person_info</div>
  <div id='report_content'>
    <div id='runID'>$run_info</div>
    <div id='tripleID'>$triple_list</div>
    <div id='combos'>$combo_info</div>
  </div>

  <script src='js/reports_install_change_handlers.js' type='text/javascript'></script>
HTML;
}

echo $text;
?>
</div>

<?php
include $common_dir . 'footer.php';
exit();

?>

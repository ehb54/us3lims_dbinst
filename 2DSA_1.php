<?php
/*
 * 2DSA_1.php
 *
 * A place to start entering submission parameters for the 2DSA analysis
 *
 */
global $link;
global $is_cli;
include_once 'checkinstance.php';
elogrsp( __FILE__ );

if ( ($_SESSION['userlevel'] != 2) &&
     ($_SESSION['userlevel'] != 3) &&
     ($_SESSION['userlevel'] != 4) &&
     ($_SESSION['userlevel'] != 5) )    // only data analyst and up
{
  header('Location: index.php');
  if ( $is_cli ) {
    $errstr = "ERROR: " . __FILE__ . " user level is insufficient";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  exit();
} 

// Verify that job submission is ok now
include_once 'lib/motd.php';
if ( motd_isblocked() && ($_SESSION['userlevel'] < 4) )
{
  header("Location: index.php");
  if ( $is_cli ) {
    $errstr =  "ERROR: " . __FILE__ . " Job submission is blocked";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  exit();
}

// Verify that there is something in the queue
if ( ! isset( $_SESSION['request'] ) || sizeof( $_SESSION['request'] ) < 1 )
{
  header("Location: queue_setup_1.php");
  if ( $is_cli ) {
    $errstr = "ERROR: " . __FILE__ . " empty queue";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  exit();
}

// define( 'DEBUG', true );

include_once 'config.php';
include_once 'db.php';
include_once 'lib/utility.php';
include_once 'lib/payload_manager.php';
include_once 'lib/controls.php';
include_once 'lib/global_fit_check.php';
include_once 'lib/cosed_check.php';

// Make sure the advancement level is set
$advanceLevel = ( isset($_SESSION['advancelevel']) )
              ? $_SESSION['advancelevel'] : 0;

$separate_datasets = ( isset( $_SESSION['separate_datasets'] ) )
                   ? $_SESSION['separate_datasets'] : 1;
$advanced_review   = ( isset( $_SESSION['advanced_review'  ] ) )
                   ? $_SESSION['advanced_review'  ] : 0;

// To support multiple datasets, let's keep track of which one we're on
$num_datasets = sizeof( $_SESSION['request'] );

// Create the payload manager
$payload  = new Payload_2DSA( $_SESSION );
elogrsp( __FILE__ . " after new payload" );
$submit_refused = $_SESSION['global_fit_refusal'] ?? '';
unset( $_SESSION['global_fit_refusal'] );
$cosed_refused = $_SESSION['cosed_refusal'] ?? '';
unset( $_SESSION['cosed_refusal'] );

// First, let's see if the "TIGRE" button has been pressed
if ( isset($_POST['TIGRE']) )
{
  $dataset_id = $num_datasets - 1;

  // Save cluster information
  if ( isset($_POST['cluster']) )
  {
    $gwhostid   = 'uslims3';
    if ( isset( $_SESSION[ 'gwhostid' ] ) )
      $gwhostid   = $_SESSION[ 'gwhostid' ];
    list( $cluster_name, $cluster_shortname, $queue ) = explode(":", $_POST['cluster'] );
    // The select list is filtered for display only, so the posted name is
    // checked here before it reaches the session or a submission.
    require_authorized_cluster( $cluster_shortname );
    $cluster_authorized = $cluster_shortname;
    if ( preg_match( "/alamo/", $gwhostid )  &&  $cluster_shortname == 'alamo' )
    {  // alamo-to-alamo uses alamo-local as cluster
      $cluster_shortname = 'alamo-local';
    }
    $_SESSION['cluster']              = array();
    $_SESSION['cluster']['name']      = $cluster_name;
    $_SESSION['cluster']['shortname'] = $cluster_shortname;
    // The name checked above; lib/require_cluster.php checks it again at submit.
    $_SESSION['cluster']['authorizedShortname'] = $cluster_authorized;
    if ( $cluster_shortname == 'jacinto' )
    {
      if ( isset($_SESSION['separate_datasets']) )
      {
        if ( $_SESSION['separate_datasets'] == 0 )
        {
          $queue = 'ngenseq';
        }
      }

      if ( $num_datasets > 4 )
        $queue = 'ngenseq';
    }
    $_SESSION['cluster']['queue']     = $queue;
  }

  if ( $num_datasets > 1  &&  $advanced_review == 0 )
  { // For multiple datasets and no advanced review, create all payloads
    $payload->clear();
    for ( $jdataset_id = 0; $jdataset_id < ( $num_datasets - 1 ); $jdataset_id++ )
    {
      $payload->acquirePostedData( $jdataset_id, $num_datasets );
    }
    $payload->save();
    elogrsp( __FILE__ . "after payload->save() 1" );
  }

  // get previous payload data and add this session to it
  $payload->restore();
  $payload->add( 'cluster', $_SESSION['cluster'] );
  $payload->acquirePostedData( $dataset_id, $num_datasets );
  $payload->save();
  elogrsp( __FILE__ . "after payload->save() 2" );

  // Check to see if the file is too big
  if ( $advanceLevel == 0 )
    ; //    check_filesize();

//  $payload->show();

  // A refused submission shows the form again with the reason
  $submit_refused = global_fit_refusal( $payload->get( 'job_parameters' ), $num_datasets, $separate_datasets );
  $cosed_refused  = cosed_submission_refusal( $payload->get( 'method' ), $payload->get_array( 'dataset' ) );
  if ( $is_cli  &&  ( $submit_refused != ''  ||  $cosed_refused != '' ) ) {
    foreach ( array_filter( array( $submit_refused, $cosed_refused ) ) as $reason )
      $cli_errors[] = $reason;
    return;
  }

  if ( $submit_refused == ''  &&  $cosed_refused == '' ) {
    if ( $is_cli ) {
      $_REQUEST = [];
      $_POST    = [];
      include "2DSA_2.php";
      return;
    } else {
      header("Location: 2DSA_2.php");
      exit();
    }
  }
}

// Now let's see if the "next" button has been pressed
else if ( isset($_POST['next']) )
{
  $dataset_id = ( $_POST['dataset_id'] < $num_datasets - 1 )
                ? $_POST['dataset_id'] : $num_datasets - 1;

  // get previous payload data and add this session to it
  $payload->restore();
  $payload->acquirePostedData( $dataset_id, $num_datasets );
  $payload->save();
  elogrsp( __FILE__ . "after payload->save() 3" );

  $dataset_id++;
}

// In this case it's the first time here
else
{
  $dataset_id = 0;

  // Add the initial options to the payload
  $payload->clear();

  $payload->save();
  elogrsp( __FILE__ . "after payload->save() 4" );

  // If multi-data and no advanced review, point to last dataset
  if ( $advanced_review == 0  &&
       $num_datasets > 1 )
    $dataset_id = $num_datasets - 1;
}

// Get some other session data
$editMeniscus = $_SESSION['request'][$dataset_id]['editMeniscus'];
$dataLeft     = $_SESSION['request'][$dataset_id]['dataLeft'];

// Start displaying page
$page_title = '2DSA Analysis';
$css = 'css/slider.css';
$js = 'js/analysis.js,js/2DSA.js';
include 'header.php';

$new_noise = '';
if ( isset($_SESSION['edit_select_type'])  &&
     $_SESSION['edit_select_type'] == 0 )
{  // If latest edits and noise, reset the noises
  set_latest_noises( $link );
  $new_noise = $_SESSION['new_noise'];
}

?>
<!-- Begin page content -->
<div id='content' class='workflow-page'>

  <h1 class="title"><?php echo $page_title; ?></h1>
  <!-- Place page content here -->
  <?php echo $new_noise; ?>
  <?php if ( $submit_refused !== '' && $advanced_review && $dataset_id > 0 )
          $submit_refused .= ' Start the analysis again to change this setting on the first dataset.';
        if ( $submit_refused !== '' ) echo "<p class='message'><b>" . htmlspecialchars( $submit_refused ) . "</b></p>\n"; ?>
  <?php echo $payload->cosed_form_notice( $cosed_refused ); ?>

<div>
<form action="<?php echo $_SERVER['PHP_SELF']; ?>" method="post"
      class='onsubmit-return-validate-this-args'
      data-args='<?php echo htmlspecialchars( json_encode( [ (int)$advanceLevel, (int)$dataset_id, (int)$num_datasets, (int)$separate_datasets, (float)$editMeniscus, (float)$dataLeft ] ), ENT_QUOTES ); ?>'
      >

<?php
// if ( isset($error) ) echo $error;

  $max_dset_id  = $num_datasets - 1;
  $dataset_id   = min( $dataset_id, $max_dset_id );
  $display_dsid = ( $advanced_review == 0 ) ? 0 : $dataset_id;

  display( $display_dsid, $num_datasets );

  // Display some information about the current dataset
  echo "  <fieldset>\n" .
       "    <h3>Dataset control:</h3>\n" .
       "    <ul>\n" .
       "      <li>Current dataset number: " . ($dataset_id + 1) . "</li>\n" .
       "      <li>Run Name: {$_SESSION['request'][$dataset_id]['filename']}</li>\n" .
       "      <li>Number of datasets: $num_datasets</li>\n" .
       "    </ul>\n";

  // Add some controls to move to the next dataset, if there's more than one
  if ( $num_datasets > 1 && $dataset_id < $max_dset_id )
  {
    echo "    <input type='hidden' name='dataset_id' value='$dataset_id' />\n" .
         "    <input class='submit' type='submit' name='next' value='Next Dataset --&gt;' /></p>\n";
  }

  echo "  </fieldset>\n";

  if ( $dataset_id == $max_dset_id )
  {
    echo tigre();
  }

?>

</form>
<?php $payload->show(); ?>

</div>

</div>

<?php
include $common_dir . 'footer.php';
if ( $is_cli ) {
  echo __FILE__ . " exiting 4\n";
}
exit();

// A function to display controls for one dataset
function display( $dataset_id, $num_datasets )
{
  // Get edited data profile
  global $separate_datasets;
  $parts = explode( ".", $_SESSION['request'][$dataset_id]['editFilename'] );
  $edit_text = $parts[1];
  echo "  <fieldset>" .
       "    <legend>Initialize 2DSA Parameters - " .
       "{$_SESSION['request'][$dataset_id]['filename']}; " .
       "Edit profile: $edit_text; " .
       "            Dataset " . ($dataset_id + 1) . " of $num_datasets</legend>\n";

  if ( $dataset_id == 0 )
  {
    s_grid_points();
    ff0_grid_points();
    montecarlo();
    if ( $num_datasets > 1  &&  $separate_datasets == 2 )
    {
      PMGC_option();
    }
    tinoise_option();
  }
 
  echo<<<HTML
    <p><button class='onclick-return-toggle-advanced' id='show'>
      Show Advanced Options</button></p>

    <div id='advanced' class='d-none'>

HTML;

  if ( $dataset_id == 0 )
  {
    rinoise_option();
    fit_menibott();
    iterations_option();

    debug_option();
  }

  simpoints_input();
  band_volume_input();
  radial_grid_input();
  time_grid_input();

  echo<<<HTML
    </div>

    <input class="submit onclick-window-location-arg" type="button" 
            data-arg='queue_setup_2.php'
            value="Edit Profiles"/>
    <input class="submit onclick-window-location-arg" type="button" 
            data-arg='queue_setup_1.php'
            value="Change Experiment"/>
  </fieldset>
HTML;
  }

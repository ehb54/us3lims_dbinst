<?php
/*
 * PCSA_1.php
 *
 * A place to start entering submission parameters for the PCSA analysis
 *
 */
include_once 'checkinstance.php';
elogrsp( __FILE__ );

if ( ($_SESSION['userlevel'] != 2) &&
     ($_SESSION['userlevel'] != 3) &&
     ($_SESSION['userlevel'] != 4) &&
     ($_SESSION['userlevel'] != 5) )    // only data analyst and up
{
  if ( $is_cli ) {
    $errstr = "ERROR: " . __FILE__ . " user level is insufficient";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  header('Location: index.php');
  exit();
} 

// Verify that job submission is ok now
include_once 'lib/motd.php';
if ( motd_isblocked() && ($_SESSION['userlevel'] < 4) )
{
  if ( $is_cli ) {
    $errstr =  "ERROR: " . __FILE__ . " Job submission is blocked";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  header("Location: index.php");
  exit();
}

// Verify that there is something in the queue
if ( ! isset( $_SESSION['request'] ) || sizeof( $_SESSION['request'] ) < 1 )
{
  if ( $is_cli ) {
    $errstr = "ERROR: " . __FILE__ . " empty queue";
    echo "$errstr\n";
    $cli_errors[] = $errstr;
    return;
  }
  header("Location: queue_setup_1.php");
  exit();
}

// define( 'DEBUG', true );

include_once 'config.php';
include_once 'db.php';
include_once 'lib/utility.php';
include_once 'lib/payload_manager.php';
include_once 'lib/controls.php';
include_once 'lib/cosed_check.php';

// Make sure the advancement level is set
$advanceLevel = $_SESSION['advancelevel'] ?? 0;

$separate_datasets = $_SESSION['separate_datasets'] ?? 1;
$advanced_review   = $_SESSION['advanced_review'  ] ?? 0;

// To support multiple datasets, let's keep track of which one we're on
$num_datasets = sizeof( $_SESSION['request'] );

// Create the payload manager
$payload  = new Payload_PCSA( $_SESSION );
elogrsp( __FILE__ . " after new payload" );
$cosed_refused = $_SESSION['cosed_refusal'] ?? '';
unset( $_SESSION['cosed_refusal'] );

// First, let's see if the "TIGRE" button has been pressed
if ( isset($_POST['TIGRE']) )
{
  $dataset_id = $num_datasets - 1;

  // Save cluster information
  if ( isset($_POST['cluster']) )
  {
    list( $cluster_name, $cluster_shortname, $queue ) = explode(":", $_POST['cluster'] );
    $gwhostid   = $_SESSION[ 'gwhostid' ] ?? 'uslims3';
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
  $cosed_refused = cosed_submission_refusal( $payload->get( 'method' ), $payload->get_array( 'dataset' ) );
  if ( $cosed_refused !== '' )
  {
    if ( $is_cli )
    {
      $cli_errors[] = $cosed_refused;
      return;
    }
    $_SESSION['cosed_refusal'] = $cosed_refused;
    header( 'Location: PCSA_1.php' );
    exit();
  }

  if ( $is_cli ) {
    $_REQUEST = [];
    $_POST    = [];
    include "PCSA_2.php";
    return;
  } else {
    header("Location: PCSA_2.php");
    exit();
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
$page_title = 'PCSA Analysis';
$css = 'css/slider.css';
$js = 'js/analysis.js,js/PCSA.js';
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
  $parts = explode( ".", $_SESSION['request'][$dataset_id]['editFilename'] );
  $edit_text = $parts[1];
  echo "  <fieldset>" .
       "    <legend>Initialize PCSA Parameters - " .
       "{$_SESSION['request'][$dataset_id]['filename']}; " .
       "Edit profile: $edit_text; " .
       "            Dataset " . ($dataset_id + 1) . " of $num_datasets</legend>\n";

  if ( $dataset_id == 0 )
  {
    pcsa_pars_setup();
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

?>

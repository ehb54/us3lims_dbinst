<?php
/*
 * controls.php
 *
 * functions relating to the display of controls in the html window
 *
 */

// These are controls that can be displayed in multiple analysis methods

// Function to display monte carlo option
function montecarlo()
{
echo<<<HTML
      <fieldset>
        <legend>Monte Carlo Iterations</legend>
        <div class='newslider' id='montecarlo-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='mc_iterations' type='number'
                        id='mc_iterations'
                        size='12'
                        value='1' /></label>
        <label class="field-pair">Minimum: <input id="montecarlo-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="montecarlo-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display PMGC options
function PMGC_option()
{
    global $global_cluster_details, $class_dir;
    if ( isset( $class_dir ) && is_file( $class_dir . 'jobsubmit.php' ) )
        require_once $class_dir . 'jobsubmit.php';

    $cluster_msg = "<tr><th>Cluster</th><th class='text-center'>Time limit</th></tr>";

##          <p>
##          Note: The actual group count number is dependent on the capacity and the 
##          architecture of the selected back end system. Generally, the group count number
##          will be adjusted downward to 1-7/8/16/32 depending on the number of demes or
##
##          datasets requested and the capacity of the system. Currently, the maximum number of
##          cores that can be requested ( that is, #cores_per_group x #groups ) are as follows:
##          </p>


    foreach ( $global_cluster_details as $k => $v ) {
        if ( !is_array( $v )
             || !array_key_exists( 'active', $v )
             || $v['active'] == false
             || !array_key_exists( 'pmg', $v )
             || $v['pmg'] == false
             || !array_key_exists( 'clusterAuth', $_SESSION )
             || !in_array( $k, $_SESSION[ 'clusterAuth' ] )
            ) {
            continue;
        }
        // The submission planner owns pinned defaults. Older common versions
        // can only tell us the configured cap, which may be absent.
        $pinned = is_callable( [ 'jobsubmit', 'pinned_walltime_minutes' ] )
            ? jobsubmit::pinned_walltime_minutes( $v ) : null;
        $minutes = $pinned ?? (int) ( $v['maxtime'] ?? 0 );
        if ( $minutes > 0 )
            $limit = $minutes % 60 ? "$minutes min" : ( $minutes / 60 ) . ' h';
        else
            $limit = $pinned === 0 ? 'Unlimited' : 'Variable';
        $cluster_msg .=
            "<tr><td>$k</td>"
            . "<td class='text-center'>"
            . $limit
            . "</td></tr>"
            ;
    }

    echo<<<HTML
      <fieldset>
        <legend>Parallel Threads Option</legend>

        <div>
          <p>                              
          Genetic Algorithm - Monte Carlo jobs can be performed in parallel threads
          (checkbox below) to speed up the calculation. You can request parallel
          threads in increments of 4, running multiples of 4 parallel genetic
          algorithm processes at a time. For example, if you select 4 threads, a
          64-iteration Monte Carlo job will run 16 Monte Carlo iterations in each
          thread, or if you select 8 threads, you can run the same job with 8
          iterations per threads. The larger the number of threads is, the faster the
          job will complete, however, the waiting time until the job starts might
          increase significantly before you get a sufficient amount of free compute
          resources.

          <br><br><span class='text-darkred'>N.B. Monte Carlo iterations should be a multiple of the number of threads. e.g. if you select 32 threads, iterations should be 64 or 96.</span>
          </p>                                        
          <table class='noborder mx-auto' >
            $cluster_msg                                        
          </table>
        </div>

        <table class='noborder' >
        <tr><td>

        <label class="field-pair"><input type='checkbox' name='PMGC_enable' id='PMGC_enable' /> Use Parallel Threads</label>
        <br/>
        <fieldset name='PMGC_count' id='PMGC_count' class='d-none'>
          <legend id='req_mgroupcount-legend'>Threads</legend>
            <select name="req_mgroupcount" aria-labelledby='req_mgroupcount-legend' id='req_mgroupcount'>
              <option value='1' selected='selected'>1</option>
              <option value='2'>2</option>
              <option value='3'>3</option>
              <option value='4'>4</option>
              <option value='8'>8</option>
              <option value='12'>12</option>
              <option value='16'>16</option>
              <option value='20'>20</option>
              <option value='24'>24</option>
              <option value='28'>28</option>
              <option value='32'>32</option>
            </select>
        </fieldset>

        </td>

        </table>

      </fieldset>
HTML;
}

// Function to display # simulation points input
function simpoints_input()
{
echo<<<HTML
      <fieldset>
        <legend>Simulation Points</legend>
        <div class='newslider' id='simpoints-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='simpoints-value' type='number'
                        id='simpoints-value'
                        size='12'
                        value='200' /></label>
        <label class="field-pair">Minimum: <input id="simpoints-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="simpoints-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display band loading volume input (in ml)
function band_volume_input()
{
echo<<<HTML
      <fieldset>
        <legend>Band Loading Volume</legend>
        <div class='newslider' id='band_volume-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='band_volume-value' type='number' step='any'
                        id='band_volume-value'
                        size='12'
                        value='0.015' /></label>
        <label class="field-pair">Minimum: <input id="band_volume-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="band_volume-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display radial grid input
function radial_grid_input()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend id='radial_grid-legend'>Radial Grid</legend>
          <select name="radial_grid" aria-labelledby='radial_grid-legend'>
            <option value="0" selected="selected">ASTFEM</option>
            <option value="1">Claverie</option>
            <option value="2">Moving hat</option>
          </select>
      </fieldset>
HTML;
}

// Function to display time grid input
function time_grid_input()
{
echo<<<HTML
        <fieldset class='option_value'>
          <legend>Time Grid</legend>
          <label class="field-pair"><input type="radio" name="time_grid"  size='5'
                      value="1" checked='checked' /> ASTFEM</label><br/>
          <label class="field-pair"><input type="radio" name="time_grid"  size='5'
                      value="0" /> Constant</label><br/>
        </fieldset>
HTML;
}

// Function to display debug options
function debug_option()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend>Debug Options</legend>
        <label class="field-pair"><input type='checkbox' name='debug_timings' id='debug_timings'/> Debug Timings</label>
        <br/>
        <fieldset>
          <legend>Debug Level</legend>
          <div class="newslider" id="debug_level-slider"></div>
          <br/>
          <label class="field-pair">Value: <input name='debug_level-value' type='number'
                          id='debug_level-value'
                          size='3'
                          value='0' /></label>
          <label class="field-pair">Minimum: <input id='debug_level-min'
                          size='3'
                          disabled='disabled' /></label>
          <label class="field-pair">Maximum: <input id='debug_level-max'
                          size='3'
                          disabled='disabled' /></label>

        </fieldset>
        <fieldset>
          <legend>Debug Text</legend>
          <label class="field-pair">Value: <input name='debug_text-value'
                          id='debug_text-value'
                          size='24'
                          value='' /></label>
        </fieldset>
      </fieldset>
HTML;
}

// Function to check the file sizes
function check_filesize()
{
  // check sizes of the files we're submitting
  $max_size = 0;
  foreach ( $_SESSION['request'] as $cellinfo )
  {
    $filename = $cellinfo['path'] . '/' . $cellinfo['filename'];
    $file_size = filesize( $filename );
    if ( $file_size > $max_size ) $max_size = $file_size;
  }

  if ( $max_size < 2000 ) return;

  include 'config.php';

  // Display error page
  $page_title = "Job Rejected";
  include 'top.php';
  include 'links.php';

  echo <<<HTML
  <!-- Begin page content -->
  <div id='content'>

    <h1 class="title">Job Rejected</h1>
    <!-- Place page content here -->

    <p>Your dataset exceeds 0.5 MB in size. This exceeds the currently
       allowed dataset. Please re-edit your data and reduce the number
       of scans included by either deleting baseline scans at the end
       of the experiment or by using the "Scan Exclusion Profile" editor.</p>  

    <p>If you have any questions about this policy please contact
       Borries Demeler (<a href="mailto:demeler@biochem.uthscsa.edu">
       demeler@biochem.uthscsa.edu</a>).</p>

    <p><a href="queue_setup_1.php">Submit another request</a></p>

  </div>

HTML;

  include 'bottom.php';
}

// Controls that are used in the 2DSA Analysis

// Function to display s grid points
function s_grid_points()
{
echo<<<HTML
    <fieldset class='option_value'>
       <legend>S-Value Resolution</legend>
       <label class="field-pair"><input type="number" step="any" value="1" name="s_value_min"/> S-Value Minimum</label><br/>
       <label class="field-pair"><input type="number" step="any" value="10" name="s_value_max"/> S-Value Maximum</label><br/>
       <label class="field-pair"><input type="number" step="any" value="64" name="s_grid_points"/> S-Value Resolution (total grid points)</label><br/>
    </fieldset>
HTML;
}
 
// Function to display MW_constraint setup
function mw_constraint()
{
echo<<<HTML
    <fieldset class='option_value' id='mw_constraints'>
       <legend>Molecular Weight Constraints</legend>
       <label class="field-pair"><input type="number" step="any" value="100" name="mw_value_min"/> Molecular Weight Minimum (Daltons)</label><br/>
       <label class="field-pair"><input type="number" step="any" value="1000" name="mw_value_max"/> Molecular Weight Maximum (Daltons)</label><br/>
       <label class="field-pair"><input type="number" step="any" value="10" name="grid_res"/> Grid Resolution</label><br/>
       <label class="field-pair"><input type="number" step="any" value="4" name="oligomer" id="largest_oligomer"
               class='onchange-generate-oligomer-string'/> Largest Oligomer</label><br/>
       <label class="field-pair"><input type='checkbox' name='selectmonomer' value='1' id='selectmonomer'
               class='onchange-generate-oligomer-string'/> Select Individual Monomers</label>
    </fieldset>
HTML;
}

// function to display f/f0 setup
function ff0_grid_points()
{
echo<<<HTML
    <fieldset class='option_value'>
      <legend>f/f0 Resolution</legend>
      <label class="field-pair"><input type="number" step="any" value="1" name="ff0_min"/> f/f0 Minimum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="4" name="ff0_max"/> f/f0 Maximum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="64" name="ff0_grid_points"/> f/f0 Resolution (total grid points)</label><br/>
    </fieldset>
HTML;
}

// Function to display a custom grid model dropdown
function CG_select_setup( $link )
{
  $personID = $_SESSION['id'];
  $query  = "SELECT model.modelID, description, lastUpdated " .
            "FROM modelPerson, model " .
            "WHERE personID = ? " .
            "AND modelPerson.modelID = model.modelID " .
            "AND description LIKE '%CustomGrid%' " .
            "ORDER BY lastUpdated DESC ";
  $stmt = mysqli_prepare( $link, $query );
  $stmt->bind_param( "i", $personID );
  $stmt->execute();
  $result = $stmt->get_result()
  or die( "Query failed : $query<br />\n" . mysqli_error($link) );

  if ( $result->num_rows == 0 )
  {
    echo <<<HTML
      <fieldset class='option_value'>
        <legend>Custom Grid Model</legend>
        <p>There are no custom grid models available</p>
      </fieldset>
HTML;

    return;
  }

  $models = '';
  while ( list( $modelID, $description, $lastUpdated ) = mysqli_fetch_array( $result ) )
  {
    $descr = explode( ".", $description );
    array_pop( $descr );                  // pop off the .model part
    $description = implode( ".", $descr );
    $models .= "            <option value='$modelID'>$lastUpdated $description</option>\n";
  }
  $result->close();
  $stmt->close();
 
echo<<<HTML
      <fieldset class='option_value'>
        <legend id='CG_modelID-legend'>Custom Grid Model</legend>
          <select name="CG_modelID" aria-labelledby='CG_modelID-legend'>
            $models
          </select>
      </fieldset>
HTML;
}

// Function to display a discrete GA model dropdown
function DMGA_select_setup( $link )
{
  $personID = $_SESSION['id'];
  $query  = "SELECT model.modelID, description, lastUpdated " .
            "FROM modelPerson, model " .
            "WHERE personID = ? " .
            "AND modelPerson.modelID = model.modelID " .
            "AND description LIKE '%DMGA_Constr%' " .
            "ORDER BY lastUpdated DESC ";
            //"AND description LIKE '%CustomGrid%' " .
  $stmt = mysqli_prepare( $link, $query );
  $stmt->bind_param( "i", $personID );
  $stmt->execute();
  $result = $stmt->get_result()
  or die( "Query failed : $query<br />\n" . mysqli_error($link) );

  if ( $result->num_rows == 0 )
  {
    echo <<<HTML
      <fieldset class='option_value'>
        <legend>Discrete GA Constraints Model</legend>
        <p>There are no discrete GA constraints models available</p>
      </fieldset>
HTML;

    return;
  }

  $models = '';
  while ( list( $modelID, $description, $lastUpdated ) = mysqli_fetch_array( $result ) )
  {
    $descr = explode( ".", $description );
    array_pop( $descr );                  // pop off the .model part
    $description = implode( ".", $descr );
    $models .= "            <option value='$modelID'>$lastUpdated $description</option>\n";
  }
  $result->close();
  $stmt->close();

echo<<<HTML
      <fieldset class='option_value'>
        <legend id='DC_modelID-legend'>Discrete GA Constraints Model</legend>
          <select name="DC_modelID" aria-labelledby='DC_modelID-legend'>
            $models
          </select>
      </fieldset>
HTML;
}

// Function to display uniform grid setup
function uniform_grid_setup()
{
echo<<<HTML
    <fieldset class='option_value'>
      <legend id='uniform-grid-legend'>Uniform Grid Repetitions</legend>
      <select name="uniform grid" aria-labelledby='uniform-grid-legend' id='uniform_grid'>
        <option value='1'>1</option>
        <option value='2'>2</option>
        <option value='3'>3</option>
        <option value='4'>4</option>
        <option value='5'>5</option>
        <option value='6' selected='selected'>6</option>
        <option value='7'>7</option>
        <option value='8'>8</option>
        <option value='9'>9</option>
        <option value='10'>10</option>
        <option value='11'>11</option>
        <option value='12'>12</option>
        <option value='13'>13</option>
        <option value='14'>14</option>
        <option value='15'>15</option>
        <option value='16'>16</option>
        <option value='17'>17</option>
        <option value='18'>18</option>
        <option value='19'>19</option>
        <option value='20'>20</option>
      </select>
    </fieldset>
HTML;
}

// Function to display the time invariant noise option
function tinoise_option()
{
echo<<<HTML
     <fieldset class='option_value'>
      <legend>Fit Time Invariant Noise</legend>
      <label class="field-pair"><input type="radio" name="tinoise_option" value="1"/> On</label><br/>
      <label class="field-pair"><input type="radio" name="tinoise_option" value="0" checked='checked'/> Off</label><br/>
    </fieldset>
HTML;
}

// Function to display the radially-invariant noise option
function rinoise_option()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend>Fit Radially Invariant Noise</legend>
        <label class="field-pair"><input type="radio" name="rinoise_option" value="1"/> On</label><br/>
        <label class="field-pair"><input type="radio" name="rinoise_option" value="0" checked='checked'/> Off</label><br/>
      </fieldset>
HTML;
}

 
//          <input type="number" step="any" name="meniscus_range" value="0.03"/>Fit Range (cm)<br/>
// Function to display the fit meniscus/bottom option
function fit_menibott()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend id='fit_mb_select-legend'>Fit Meniscus | Bottom</legend>
          <select name="fit_mb_select" aria-labelledby='fit_mb_select-legend' size="4">
            <option value="0" selected="selected" class='onclick-hide-arg' data-arg=1 >None</option>
            <option value="1" class='onclick-show-ctl-arg' data-arg=1 >Fit Meniscus</option>
            <option value="2" class='onclick-show-ctl-arg' data-arg=1 >Fit Bottom</option>
            <option value="3" class='onclick-show-ctl-arg' data-arg=1 >Fit Meniscus and Bottom</option>
          </select>
        <div class='d-none' id="mag1">
          <br/>
          <label class="field-pair"><input type="number" step="any" value="0.03" name="meniscus_range"/> Fit Range (cm)</label>
          <br/>
          <fieldset>
            <legend>Fit Grid Points</legend>
            <div class='newslider' id='meniscus-slider'></div>
            <br/>
            <label class="field-pair">Value: <input name='meniscus_points' type='number'
                            id='meniscus_points'
                            size='12'
                            value='11' /></label>
            <label class="field-pair">Minimum: <input id="meniscus-min"
                            size='12'
                            disabled="disabled" /></label>
            <label class="field-pair">Maximum: <input id="meniscus-max"
                            size='12'
                            disabled="disabled" /></label>
          </fieldset>
        </div>
      </fieldset>
HTML;
}
 
// Function to display the iterations option
function iterations_option()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend>Use Iterative Method</legend>
        <label class="field-pair"><input type="radio" name="iterations_option" value="1"
               class='onclick-show-ctl-arg' data-arg=2 > On</label><br/>
        <label class="field-pair"><input type="radio" name="iterations_option" value="0"
               class='onclick-hide-arg' data-arg=2 checked='checked'/> Off</label><br/>
        <div class='d-none' id="mag2">
          <br/>
          <fieldset>
            <legend>Maximum Number of Iterations</legend>
            <div class='newslider' id='iterations-slider'></div>
            <br />
            <label class="field-pair">Value: <input name='max_iterations' type='number'
                            id='max_iterations'
                            size='12'
                            value='10' /></label>
            <label class="field-pair">Minimum: <input id="iterations-min"
                            size='12'
                            disabled="disabled" /></label>
            <label class="field-pair">Maximum: <input id="iterations-max"
                            size='12'
                            disabled="disabled" /></label>
          </fieldset>
        </div>
      </fieldset>
HTML;
}

// Controls that are used in the GA analysis

// Function to display the demes input
function demes_setup()
{
    global $global_cluster_details;

    $demes_msg = '<tr><th>Cluster</th><th>Max demes</th></tr>';

    foreach ( $global_cluster_details as $k => $v ) {
        if ( !is_array( $v )
             || !array_key_exists( 'active', $v )
             || $v['active'] == false
             || !array_key_exists( 'pmg', $v )
             || $v['pmg'] == false
             || !array_key_exists( 'clusterAuth', $_SESSION )
             || !in_array( $k, $_SESSION[ 'clusterAuth' ] )
            ) {
            continue;
        }
        $demes_msg .=
            "<tr><td>$k</td><td class='text-center'>"
            . sprintf( "%d", ( $v['maxproc'] / $v['ppbj'] ) - 1 )
            . "</td></tr>"
            ;
    }

echo<<<HTML
      <fieldset class='option_value d-none' >
        <legend>Demes</legend>

        <div class='newslider' id='demes-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='demes-value' type='number'
                        id='demes-value'
                        size='4'
                        value='1' /></label>
        <label class="field-pair">Minimum: <input id="demes-min"
                        size='3'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="demes-max"
                        size='3'
                        disabled="disabled" /></label>

        <div>
        <p>
          Note: The default demes value of 1 signifies automatic cluster-dependent determination.
          The actual number of demes is dependent on the capacity and the architecture of the
          selected back end system.  
          Generally, demes + 1 will be adjusted upward in units of 8, 12, or 16, but limited
          to the capacity of the system. Currently, the maximum demes values are as follows:
          <table class='noborder mx-auto' >
            $demes_msg
          </table>
        </p>
        </div>

      </fieldset>
HTML;
}

// Function to display the population size input
function genes_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Population Size</legend>
        <div class='newslider' id='genes-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='genes-value' type='number'
                        id='genes-value'
                        size='12'
                        value='200' /></label>
        <label class="field-pair">Minimum: <input id="genes-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="genes-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the generations input
function generations_setup()
{
echo<<<HTML
       <fieldset>
        <legend>Generations</legend>
        <div class='newslider' id='generations-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='generations-value' type='number'
                        id='generations-value'
                        size='12'
                        value='100' /></label>
        <label class="field-pair">Minimum: <input id="generations-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="generations-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the crossover percent setup
function crossover_percent()
{
echo<<<HTML
      <fieldset>
        <legend>Crossover Percent</legend>
        <div class='newslider' id='crossover-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='crossover-value' type='number'
                        id='crossover-value'
                        size='12'
                        value='50' /></label>
        <label class="field-pair">Minimum: <input id="crossover-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="crossover-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the mutation percent setup
function mutation_percent()
{
echo<<<HTML
      <fieldset>
        <legend>Mutation Percent</legend>
        <div class='newslider' id='mutation-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='mutation-value' type='number'
                        id='mutation-value'
                        size='12'
                        value='50' /></label>
        <label class="field-pair">Minimum: <input id="mutation-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="mutation-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the plague percent setup
function plague_percent()
{
echo<<<HTML
      <fieldset>
        <legend>Plague Percent</legend>
        <div class='newslider' id='plague-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='plague-value' type='number'
                        id='plague-value'
                        size='12'
                        value='4' /></label>
        <label class="field-pair">Minimum: <input id="plague-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="plague-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the elitism setup
function elitism_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Elitism</legend>
        <div class='newslider' id='elitism-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='elitism-value' type='number'
                        id='elitism-value'
                        size='12'
                        value='2' /></label>
        <label class="field-pair">Minimum: <input id="elitism-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="elitism-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the setup of the migration rate
function migration_rate()
{
echo<<<HTML
      <fieldset>
        <legend>Migration Rate</legend>
        <div class='newslider' id='migration-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='migration-value' type='number'
                        id='migration-value'
                        size='12'
                        value='3' /></label>
        <label class="field-pair">Minimum: <input id="migration-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="migration-max"
                        size=12
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the regularization setup for GA methods
function ga_regularization_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Regularization (in %)</legend>
        <div class='newslider' id='regularization-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='regularization-value' type='number'
                        id='regularization-value'
                        size='12'
                        value='5' /></label>
        <label class="field-pair">Minimum: <input id="regularization-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="regularization-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the random seed input
function random_seed()
{
echo<<<HTML
      <fieldset>
        <legend>Random Seed</legend>
        <div class='newslider' id='seed-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='seed-value' type='number' step='any'
                        id='seed-value'
                        size='12'
                        value='0' /></label>
        <label class="field-pair">Minimum: <input id="seed-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="seed-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the conc_threshold input
function conc_threshold_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Concentration Threshold</legend>
        <div class="newslider" id="conc_threshold-slider"></div>
        <br/>
        <label class="field-pair">Value: <input name="conc_threshold-value" type='number' step='any'
                        id="conc_threshold-value"
                        size='12'
                        value="0.00001" /></label>
        <label class="field-pair">Minimum: <input id="conc_threshold-min"
                        size='12'
                        disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="conc_threshold-max"
                        size='12'
                        disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the s_grid input
function s_grid_setup()
{
echo<<<HTML
      <fieldset>
        <legend>S Grid</legend>
        <div class="newslider" id="s_grid-slider"></div>
        <br/>
        <label class="field-pair">Value: <input name="s_grid-value" type='number'
                        id="s_grid-value"
                        size='12'
                        value="100" /></label>
        <label class="field-pair">Minimum: <input id="s_grid-min"
                        size='12'
                        disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="s_grid-max"
                        size='12'
                        disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the k_grid input
function k_grid_setup()
{
echo<<<HTML
      <fieldset>
        <legend>K Grid</legend>
        <div class="newslider" id="k_grid-slider">
        </div>
        <br/>
        <label class="field-pair">Value: <input name="k_grid-value" type='number'
                        id="k_grid-value"
                        size='12'
                        value="100" /></label>
        <label class="field-pair">Minimum: <input id="k_grid-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="k_grid-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display the s_grid input
function p_grid_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Constraints Parameter Grid</legend>
        <div class="newslider" id="p_grid-slider"></div>
        <br/>
        <label class="field-pair">Value: <input name="p_grid-value" type='number'
                        id="p_grid-value"
                        size='12'
                        value="1000" /></label>
        <label class="field-pair">Minimum: <input id="p_grid-min"
                        size='12'
                        disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="p_grid-max"
                        size='12'
                        disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the mutate_sigma input
function mutate_sigma_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Mutate Sigma</legend>
        <div class="newslider" id="mutate_sigma-slider"></div>
        <br/>
        <label class="field-pair">Value: <input name="mutate_sigma-value" type='number' step='any'
                      id="mutate_sigma-value"
                      size='12'
                      value="0" /></label>
        <label class="field-pair">Minimum: <input id="mutate_sigma-min"
                      size='12'
                      disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="mutate_sigma-max"
                      size='12'
                      disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the mutate_s input
function mutate_s_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Mutate s</legend>
        <div class="newslider" id="mutate_s-slider">
        </div>
        <br/>
        <label class="field-pair">Value: <input name="mutate_s-value" type='number'
                        id="mutate_s-value"
                        size='12'
                        value="20" /></label>
        <label class="field-pair">Minimum: <input id="mutate_s-min"
                        size='12'
                        disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="mutate_s-max"
                        size='12'
                        disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the mutate_k input
function mutate_k_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Mutate k</legend>
        <div class="newslider" id="mutate_k-slider"></div>
        <br/>
        <label class="field-pair">Value: <input name="mutate_k-value" type='number'
                        id="mutate_k-value"
                        size='12'
                        value="20" /></label>
        <label class="field-pair">Minimum: <input id="mutate_k-min"
                        size='12'
                        disabled="disabled"/></label>
        <label class="field-pair">Maximum: <input id="mutate_k-max"
                        size='12'
                        disabled="disabled"/></label>
      </fieldset>
HTML;
}

// Function to display the mutate_sk input
function mutate_sk_setup()
{
echo<<<HTML
      <fieldset>
        <legend>Mutate s and k</legend>
        <div class="newslider" id="mutate_sk-slider">
        </div>
        <br/>
        <label class="field-pair">Value: <input name="mutate_sk-value" type='number'
                        id="mutate_sk-value"
                        size='12'
                        value="20" /></label>
        <label class="field-pair">Minimum: <input id="mutate_sk-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="mutate_sk-max"
                        size='12'
                        disabled="disabled" /></label>
      </fieldset>
HTML;
}

// Function to display minimize option input
function minimize_opt_setup()
{
echo<<<HTML
      <fieldset class='option_value'>
        <legend id='minimize_opt-value-legend'>Gradient Search Minimization</legend>
          <select name="minimize_opt-value" aria-labelledby='minimize_opt-value-legend'>
            <option value="2" selected="selected">At any final generation</option>
            <option value="1">Only after full generations</option>
          </select>
      </fieldset>
HTML;
}

// Function to display various PCSA parameters
function pcsa_pars_setup()
{
echo<<<HTML
    <fieldset>
      <legend id='curve_type-legend'>Parametrically Constrained Spectrum Analysis Curve Type</legend>
      <select name="curve_type" aria-labelledby='curve_type-legend' id='curve_type' class='onchange-showhide-value-3-4'>
        <option value="SL">Straight Line</option>
        <option value="IS" selected='selected'>Increasing Sigmoid</option>
        <option value="DS">Decreasing Sigmoid</option>
        <option value="All">All [ SL + IS + DS ]</option>
        <option value="HL">Horizontal Line [ C(s) ]</option>
        <option value="2O">2nd-Order Power Law</option>
      </select>
    </fieldset>
    <fieldset>
      <legend id='solute_type-legend'>X - Y - Z Solute Type</legend>
      <select name="solute_type" aria-labelledby='solute_type-legend' id='solute_type' class='onchange-showhide-value-3-4'>
        <option value="013.skv">s - f/f0 - vbar</option>
        <option value="023.swv">s - mw - vbar</option>
        <option value="031.svk">s - vbar - f/f0</option>
        <option value="032.svw">s - vbar - mw</option>
        <option value="043.sdv">s - D - vbar</option>
        <option value="103.ksv">f/f0 - s - vbar</option>
        <option value="123.kwv">f/f0 - mw - vbar</option>
        <option value="132.kvw">f/f0 - vbar - mw</option>
        <option value="143.kdv">f/f0 - D - vbar</option>
        <option value="203.wsv">mw - s - vbar</option>
        <option value="213.wkv">mw - f/f0 - vbar</option>
        <option value="231.wvk">mw - vbar - f/f0</option>
        <option value="243.wdv">mw - D - vbar</option>
        <option value="301.vsk">vbar - s - f/f0</option>
        <option value="302.vsw">vbar - s - mw</option>
        <option value="312.vkv">vbar - f/f0 - mw</option>
        <option value="321.vwk">vbar - mw - f/f0</option>
        <option value="341.vdv">vbar - D - f/f0</option>
        <option value="342.vdv">vbar - D - mw</option>
        <option value="403.dsv">D - s - vbar</option>
        <option value="413.dkv">D - k - vbar</option>
        <option value="423.dkv">D - mw - vbar</option>
        <option value="431.dvk">D - vbar - f/f0</option>
        <option value="432.dvw">D - vbar - mw</option>
      </select>
    </fieldset>
    <fieldset class='option_value'>
      <legend>X - Y - Z Ranges / Value</legend>
      <label class="field-pair"><input type="number" step="any" value="1" name="x_min"/> X Minimum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="10" name="x_max"/> X Maximum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="1" name="y_min"/> Y Minimum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="4" name="y_max"/> Y Maximum</label><br/>
      <label class="field-pair"><input type="number" step="any" value="0" name="z_value"/> Z Value / Coefficients (Z=0 -> dataset vbar)</label><br/>
    </fieldset>
    <div class='d-block' id="mag3">
    <fieldset name='vars_count' id='vars_count'>
      <legend>Variations Count</legend>
        <div class='newslider' id='varcount-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='vars_count' type='number'
                        id='varcount_points'
                        size='12'
                        value='10' /></label>
        <label class="field-pair">Minimum: <input id="varcount-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="varcount-max"
                        size='12'
                        disabled="disabled" /></label>
    </fieldset>
    </div>
    <div class='d-none' id="mag4">
    <fieldset name='hlvs_count' id='hlvs_count'>
      <legend>Variations Count (HL)</legend>
        <div class='newslider' id='hlvcount-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='hl_vars_count' type='number'
                        id='hlvcount_points'
                        size='12'
                        value='100' /></label>
        <label class="field-pair">Minimum: <input id="hlvcount-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="hlvcount-max"
                        size='12'
                        disabled="disabled" /></label>
    </fieldset>
    </div>
    <fieldset name='gfit_iters' id='gfit_iters'>
      <legend>Grid Fit Iterations</legend>
        <div class='newslider' id='gfititer-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='gfit_iterations' type='number'
                        id='gfit_iterations'
                        size='12'
                        value='3' /></label>
        <label class="field-pair">Minimum: <input id="gfititer-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="gfititer-max"
                        size='12'
                        disabled="disabled" /></label>
    </fieldset>
    <fieldset>
      <legend id='thr_deltr_ratio-legend'>Threshold Delta-RMSD Ratio</legend>
      <select name="thr_deltr_ratio" aria-labelledby='thr_deltr_ratio-legend' id='thr_deltr_ratio'>
        <option value="0.001">0.001</option>
        <option value="0.0001" selected='selected'>0.0001</option>
        <option value="0.00001">0.00001</option>
        <option value="0.000001">0.000001</option>
      </select>
    </fieldset>
    <fieldset name='curve_points' id='curve_points'>
      <legend>Curve Resolution Points</legend>
        <div class='newslider' id='curvpoint-slider'></div>
        <br />
        <label class="field-pair">Value: <input name='curves_points' type='number'
                        id='curves_points'
                        size='12'
                        value='200' /></label>
        <label class="field-pair">Minimum: <input id="curvpoint-min"
                        size='12'
                        disabled="disabled" /></label>
        <label class="field-pair">Maximum: <input id="curvpoint-max"
                        size='12'
                        disabled="disabled" /></label>
    </fieldset>
    <fieldset class='option_value'>
      <legend>Tikhonov Regularization</legend>
      <label class="field-pair"><input type="radio" name="tikreg_option" class='onclick-hide-arg' data-arg=5
                   value="0" checked='checked'/> Off</label><br/>
      <label class="field-pair"><input type="radio" name="tikreg_option" class='onclick-show-ctl-arg' data-arg=5
                   value="1" /> On (specified alpha)</label><br/>
      <label class="field-pair"><input type="radio" name="tikreg_option" class='onclick-hide-arg' data-arg=5
                   value="2" /> On (auto-computed alpha)</label><br/>
      <div class='d-none' id="mag5">
        <br/>
        <label class="field-pair"><input type="number" step="any" name="tikreg_alpha" value="0.275" size='6'/> Regularization Alpha Parameter</label><br/>
      </div>
    </fieldset>
HTML;
}

?>

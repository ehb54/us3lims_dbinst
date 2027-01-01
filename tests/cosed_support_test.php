<?php
/*
 * Co-sedimenting buffer support: buffer XML, refused submissions, component
 * records, forced grids and what the submission forms say about them. Needs no
 * database, config.php or web server:
 *
 *   php -d error_reporting=E_ALL -d display_errors=1 tests/cosed_support_test.php
 */

if ( PHP_SAPI !== 'cli' )
  exit();

set_error_handler( function( $severity, $message, $file, $line )
{
  if ( ! ( error_reporting() & $severity ) )
    return false;
  throw new ErrorException( $message, 0, $severity, $file, $line );
} );

// Empty config.php and db.php, found ahead of any the checkout has
$stub_dir = sys_get_temp_dir() . '/cosed_test_' . bin2hex( random_bytes( 8 ) );
mkdir( $stub_dir, 0700 );
file_put_contents( "$stub_dir/config.php", "<?php\n" );
file_put_contents( "$stub_dir/db.php", "<?php\n" );
ini_set( 'error_log', "$stub_dir/error.log" );
register_shutdown_function( function() use ( $stub_dir )
{
  foreach ( array( "$stub_dir/app/lib", "$stub_dir/app", $stub_dir ) as $dir )
  {
    array_map( 'unlink', array_filter( glob( "$dir/*" ), 'is_file' ) );
    if ( is_dir( $dir ) )
      rmdir( $dir );
  }
} );
set_include_path( $stub_dir . PATH_SEPARATOR . get_include_path() );

require __DIR__ . '/../lib/file_writer.php';
require __DIR__ . '/../lib/payload_manager.php';

$checks   = 0;
$failures = 0;

function check( $label, callable $test )
{
  global $checks, $failures;

  $checks++;
  try
  {
    $test();
  }
  catch ( Throwable $e )
  {
    $failures++;
    echo "FAIL $label\n     " . $e->getMessage() . "\n";
  }
}

function same( $expected, $actual, $what = 'value' )
{
  if ( $expected !== $actual )
    throw new Exception( "$what: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

function component( array $changes = array() )
{
  return $changes + array(
    'id'      => 7,
    'guid'    => '0f8fad5b-d9cb-469f-a165-70867728950e',
    'name'    => 'CsCl & <salt>',
    'conc'    => '1.5',
    's'       => '0.12',
    'D'       => '18.4',
    'dens'    => '1.0 0.1 0.2 0.3 0.4 0.5',
    'visc'    => '1.1 0.6 0.7 0.8 0.9 1.2',
    'vbar'    => '0.27',
    'overlay' => 1,
  );
}

function dataset( array $changes = array() )
{
  return $changes + array(
    'density'         => '0.998234',
    'viscosity'       => '1.00194',
    'compress'        => '0',
    'manual'          => '0',
    'cosedcomponents' => array(),
    'speedsteps'      => array( array( 'speed' => 50000 ) ),
  );
}

// Returns writeBufferXml()'s result and what it wrote
function buffer_xml( array $dataset )
{
  $xml = new XMLWriter();
  $xml->openMemory();
  $error = File_writer::writeBufferXml( $xml, $dataset );

  return array( $error, $xml->outputMemory() );
}

function attributes( SimpleXMLElement $element )
{
  $found = array();
  foreach ( $element->attributes() as $name => $value )
    $found[$name] = (string)$value;

  return $found;
}

//----- <buffer> compressibility

$written = array(
  "'0'"             => array( '0',       array(),              '0' ),
  'nonzero'         => array( '4.6e-10', array(),              '4.6e-10' ),
  'null'            => array( null,      array(),              '0' ),
  'empty'           => array( '',        array(),              '0' ),
  'blank'           => array( '  ',      array(),              '0' ),
  "'0' with cosed"  => array( '0',       array( component() ), '0' ),
  '0.0 with cosed'  => array( 0.0,       array( component() ), '0' ),
  'null with cosed' => array( null,      array( component() ), '0' ),
  'empty with cosed' => array( '',       array( component() ), '0' ),
);
foreach ( $written as $label => list( $compress, $cosed, $expected ) )
{
  check( "buffer compress $label is written", function() use ( $compress, $cosed, $expected )
  {
    list( $error, $text ) = buffer_xml( dataset( array( 'compress' => $compress, 'cosedcomponents' => $cosed ) ) );
    same( '', $error, 'error' );
    $buffer = attributes( new SimpleXMLElement( $text ) );
    same( array( 'density' => '0.998234', 'viscosity' => '1.00194', 'compress' => $expected, 'manual' => '0' ),
          $buffer, '<buffer> attributes' );
  } );
}

$refused = array(
  "'4.6e-10' with cosed" => array( '4.6e-10', array( component() ) ),
  '-4.6e-10 with cosed'  => array( -4.6e-10,  array( component() ) ),
);
foreach ( array( 'abc' => 'abc', "'NaN'" => 'NaN', "'INF'" => 'INF', "'-INF'" => '-INF', '1e999' => '1e999',
                 'NAN' => NAN, 'INF' => INF ) as $label => $value )
{
  $refused["$label with cosed"]    = array( $value, array( component() ) );
  $refused["$label without cosed"] = array( $value, array() );
}
foreach ( $refused as $label => list( $compress, $cosed ) )
{
  check( "buffer compress $label is refused", function() use ( $compress, $cosed )
  {
    $ds = dataset( array( 'compress' => $compress, 'cosedcomponents' => $cosed ) );
    list( $error, $text ) = buffer_xml( $ds );
    same( true, $error !== '', 'has an error' );
    same( '', $text, 'XML written' );
    same( true, cosed_submission_refusal( '2DSA', array( $ds ) ) !== '', 'submission refused' );
  } );
}

//----- <cosedcomponent>

// The attributes us_mpi_analysis reads (us_mpi_jobconfig.cpp, read_cosed_component)
check( 'cosedcomponent has every attribute', function()
{
  list( $error, $text ) = buffer_xml( dataset( array( 'cosedcomponents' => array( component() ) ) ) );
  same( '', $error, 'error' );
  $buffer = new SimpleXMLElement( $text );
  same( 1, count( $buffer->cosedcomponent ), 'components' );
  same( array( 'id'      => '7',
               'guid'    => '0f8fad5b-d9cb-469f-a165-70867728950e',
               'name'    => 'CsCl & <salt>',
               'conc'    => '1.5',
               's'       => '0.12',
               'D'       => '18.4',
               'dens'    => '1.0 0.1 0.2 0.3 0.4 0.5',
               'visc'    => '1.1 0.6 0.7 0.8 0.9 1.2',
               'vbar'    => '0.27',
               'overlay' => '1' ),
        attributes( $buffer->cosedcomponent[0] ), 'attributes' );
} );

check( 'cosedcomponent omits an empty guid and defaults overlay', function()
{
  $no_overlay = component( array( 'guid' => null, 'name' => 'NaCl', 'guid' => '' ) );
  unset( $no_overlay['overlay'] );
  list( $error, $text ) = buffer_xml( dataset( array(
    'cosedcomponents' => array( component( array( 'guid' => '', 'overlay' => 0 ) ), $no_overlay ) ) ) );
  same( '', $error, 'error' );
  $buffer = new SimpleXMLElement( $text );
  same( 2, count( $buffer->cosedcomponent ), 'components' );
  foreach ( $buffer->cosedcomponent as $element )
  {
    same( array( 'id', 'name', 'conc', 's', 'D', 'dens', 'visc', 'vbar', 'overlay' ),
          array_keys( attributes( $element ) ), 'attribute names' );
    same( '0', (string)$element['overlay'], 'overlay' );
  }
} );

//----- refused submissions

$cosed_ds = dataset( array( 'cosedcomponents' => array( component() ) ) );

foreach ( array( 'GA', 'GA_MC', 'GA-MC', 'ga', 'DMGA', 'DMGA_MC', 'DMGA-MC' ) as $method )
{
  check( "$method with cosed components is refused", function() use ( $method, $cosed_ds )
  {
    same( true, cosed_submission_refusal( $method, array( $cosed_ds ) ) !== '', 'refused' );
    same( true, cosed_submission_refusal( $method, array( dataset(), $cosed_ds ) ) !== '', 'refused in dataset 2' );
  } );
}

foreach ( array( '2DSA', '2DSA_CG', 'PCSA', 'GA', 'GA_MC', 'DMGA', 'DMGA_MC' ) as $method )
{
  check( "$method without cosed components is allowed", function() use ( $method )
  {
    $multi = dataset( array( 'speedsteps' => array( array(), array() ), 'compress' => '4.6e-10' ) );
    same( '', cosed_submission_refusal( $method, array( dataset(), $multi ) ), 'refusal' );
  } );
}

foreach ( array( '2DSA', '2DSA_CG', 'PCSA' ) as $method )
{
  check( "$method single-speed with a sedimenting component is allowed", function() use ( $method, $cosed_ds )
  {
    same( '', cosed_submission_refusal( $method, array( $cosed_ds ) ), 'refusal' );
  } );
}

foreach ( array( '0.12' => '0.12', '-0.12' => -0.12, 'abc' => 'abc', 'NaN' => 'NaN', 'NAN' => NAN, 'INF' => INF,
                 'empty' => '', 'null' => null ) as $label => $s )
{
  check( "multi-speed with s = $label is refused", function() use ( $s )
  {
    $ds = dataset( array( 'speedsteps'      => array( array(), array() ),
                          'cosedcomponents' => array( component( array( 's' => '0' ) ),
                                                      component( array( 's' => $s, 'name' => 'NaCl', 'guid' => '' ) ) ) ) );
    same( true, cosed_submission_refusal( '2DSA', array( $ds ) ) !== '', 'refused' );
  } );
}

check( 'multi-speed with only diffusing components is allowed', function()
{
  $ds = dataset( array( 'speedsteps'      => array( array(), array() ),
                        'cosedcomponents' => array( component( array( 's' => '0' ) ),
                                                    component( array( 's' => 0.0, 'name' => 'NaCl', 'guid' => '' ) ),
                                                    component( array( 's' => '0.000', 'name' => 'KCl', 'guid' => '' ) ) ) ) );
  same( '', cosed_submission_refusal( '2DSA', array( $ds ) ), 'refusal' );
} );

check( 'every dataset is checked', function()
{
  $bad     = dataset( array( 'compress' => 'abc' ) );
  $refusal = cosed_submission_refusal( '2DSA', array( dataset(), $bad ) );
  same( true, strpos( $refusal, 'Dataset 2: ' ) === 0, "names dataset 2 ($refusal)" );
} );

check( 'File_writer::write() refuses before touching the database', function()
{
  global $cosed_ds;

  $job = array( 'method' => 'GA', 'dataset' => array( $cosed_ds ) );
  same( false, ( new File_GA() )->write( $job, 1 ), 'write()' );
} );

//----- component records

// Asserts a refusal that names the dataset, its buffer, the component and what
// is wrong
function refused_for( array $components, array $expected )
{
  $ds      = dataset( array( 'cosedcomponents' => $components, 'auc' => 'run.RA.2.A.280.auc',
                             'buffer_description' => 'CsCl in PBS' ) );
  $refusal = cosed_submission_refusal( '2DSA', array( dataset(), $ds ) );

  foreach ( array_merge( array( 'Dataset 2 (run.RA.2.A.280.auc, buffer "CsCl in PBS"): ' ), $expected ) as $text )
    same( true, strpos( $refusal, $text ) !== false, "'$text' in '$refusal'" );
}

$valid = array(
  'the usual record'           => array(),
  's negative'                 => array( 's' => '-0.12' ),
  'vbar negative'              => array( 'vbar' => -0.1 ),
  'zero conc and D'            => array( 'conc' => '0', 'D' => 0.0 ),
  'padded numbers'             => array( 'conc' => " 1.5 ", 'D' => "18.4\n", 's' => '1e-2' ),
  'database floats'            => array( 'conc' => 1.5, 's' => 0.12, 'D' => 18.4, 'vbar' => 0.27 ),
  'irregular coefficient gaps' => array( 'dens' => "  1  0\t0\n0 0 0 ", 'visc' => '1e0 -1.5 0 0 0 .5' ),
  'no overlay value'           => array( 'overlay' => null ),
);
foreach ( $valid as $label => $changes )
{
  check( "component with $label is accepted", function() use ( $changes )
  {
    same( '', cosed_submission_refusal( '2DSA', array( dataset( array(
      'cosedcomponents' => array( component( $changes ) ) ) ) ) ), 'refusal' );
  } );
}

$invalid = array();
foreach ( array( 'conc', 's', 'D', 'vbar' ) as $field )
{
  foreach ( array( 'missing' => null, 'empty' => '', 'not numeric' => 'abc', 'NaN' => NAN, 'INF' => INF,
                   "'nan'" => 'nan', '1e999' => '1e999' ) as $label => $value )
    $invalid["$field $label"] = array( array( $field => $value ), "$field is missing or not a finite number" );
}
$invalid['conc negative'] = array( array( 'conc' => '-1' ), 'conc must not be negative' );
$invalid['D negative']    = array( array( 'D' => -18.4 ),   'D must not be negative' );
foreach ( array( 'dens' => 'density', 'visc' => 'viscosity' ) as $field => $what )
{
  foreach ( array( 'missing' => null, 'empty' => '', 'of 5' => '1 2 3 4 5', 'of 7' => '1 2 3 4 5 6 7',
                   'not numeric' => '1 2 x 4 5 6', 'NaN' => '1 2 NaN 4 5 6', 'INF' => '1 2 3 4 5 INF',
                   'comma separated' => '1,2,3,4,5,6' ) as $label => $value )
    $invalid["$field $label"] = array( array( $field => $value ), "the $what coefficients must be 6 finite numbers" );
}
foreach ( $invalid as $label => list( $changes, $expected ) )
{
  check( "component with $label is refused", function() use ( $changes, $expected )
  {
    refused_for( array( component( $changes ) ), array( 'Component "CsCl & <salt>": ', $expected ) );
  } );
}

check( 'component without a name is refused', function()
{
  refused_for( array( component( array( 'name' => '  ' ) ) ), array( 'Component <unnamed>: the name is missing' ) );
} );

// The layers us_mpi_analysis makes: overlay 1, T, true or another integer is upper
$layers = array(
  'both upper'              => array( 1,      '1',     'upper' ),
  "upper as 'T' and 'true'" => array( 'T',    'TRUE',  'upper' ),
  'both lower'              => array( 0,      '0',     'lower' ),
  "lower as 'false' and ''" => array( 'false', '',     'lower' ),
  'upper and lower'         => array( 1,      0,       '' ),
  "'true' and 'false'"      => array( 'true', 'false', '' ),
);
foreach ( $layers as $label => list( $first, $second, $layer ) )
{
  check( "the same name, $label", function() use ( $first, $second, $layer )
  {
    $components = array( component( array( 'overlay' => $first ) ), component( array( 'overlay' => $second ) ) );

    if ( $layer === '' )
      same( '', cosed_submission_refusal( '2DSA', array( dataset( array( 'cosedcomponents' => $components ) ) ) ),
            'refusal' );
    else
      refused_for( $components,
                   array( "Component \"CsCl & <salt>\" is listed more than once in the $layer layer" ) );
  } );
}

check( 'names that differ only in case are different components', function()
{
  same( '', cosed_submission_refusal( '2DSA', array( dataset( array( 'cosedcomponents' => array(
    component( array( 'name' => 'CsCl' ) ), component( array( 'name' => 'cscl', 'guid' => '' ) ) ) ) ) ) ), 'refusal' );
} );

check( 'two names with one GUID are refused', function()
{
  refused_for( array( component( array( 'name' => 'CsCl' ) ), component( array( 'name' => 'NaCl' ) ) ),
               array( 'Component "NaCl" shares its GUID with component "CsCl"' ) );
} );

check( 'File_writer::write() refuses an invalid component', function()
{
  $job = array( 'method' => '2DSA', 'dataset' => array( dataset( array(
    'cosedcomponents' => array( component( array( 'D' => null ) ) ) ) ) ) );
  $GLOBALS['cli_errors'] = array();
  same( false, ( new File_2DSA() )->write( $job, 1 ), 'write()' );
  same( true, strpos( $GLOBALS['cli_errors'][0], 'D is missing or not a finite number' ) !== false, 'reason' );
} );

//----- what the submission forms say

// Each form runs as a first visit, from a copy of the checkout in which the
// database lookups and the page chrome are replaced
function write_file( $path, $text )
{
  global $app_dir;

  file_put_contents( "$app_dir/$path", $text );
}

// A copy of a source file with one function replaced
function patched( $file, $function, $replacement )
{
  $source = file_get_contents( __DIR__ . "/../$file" );
  $source = str_replace( "function $function(", "$replacement\n function {$function}_unused(", $source, $count );
  if ( $count !== 1 )
    throw new Exception( "$function() not found once in $file" );

  return $source;
}

$app_dir = "$stub_dir/app";
mkdir( $app_dir );
mkdir( "$app_dir/lib" );
$forms = array( '2DSA_1.php', '2DSA-CG_1.php', 'PCSA_1.php', 'GA_1.php', 'DMGA_1.php' );
foreach ( array_merge( $forms, array( 'lib/cosed_check.php', 'lib/global_fit_check.php' ) ) as $file )
  copy( __DIR__ . "/../$file", "$app_dir/$file" );
foreach ( array( 'config.php', 'db.php', 'header.php', 'footer.php', 'lib/motd.php', 'lib/utility.php' ) as $file )
  write_file( $file, "<?php\n" );
write_file( 'config.php', "<?php\nif ( ! defined( 'DEBUG' ) ) define( 'DEBUG', false );\n\$global_cluster_details = array();\n" );
write_file( 'lib/motd.php', "<?php\nfunction motd_isblocked() { return false; }\n" );
write_file( 'checkinstance.php', "<?php\nfunction elogrs( \$m ) {}\nfunction elogrsp( \$m ) {}\n" );
write_file( 'lib/utility.php', "<?php\nfunction tigre() { return ''; }\n" );
write_file( 'lib/payload_manager.php', patched( 'lib/payload_manager.php', 'getDBParams',
  'function getDBParams( $dataset_id, &$params ) { $params = $GLOBALS["fixtures"][$dataset_id]; }' ) );
$controls = patched( 'lib/controls.php', 'CG_select_setup', 'function CG_select_setup( $link ) {}' );
$controls = str_replace( 'function DMGA_select_setup(',
  "function DMGA_select_setup( \$link ) {}\n function DMGA_select_setup_unused(", $controls );
write_file( 'lib/controls.php', $controls );
write_file( 'run.php', <<<'PHP'
<?php
list( , $form, $scenario ) = $argv;
$scenario = unserialize( base64_decode( $scenario ) );
$fixtures = $scenario['fixtures'];
$_SESSION = $scenario['session'];
$_SERVER['PHP_SELF'] = "/$form";
$is_cli     = false;
$link       = null;
$global_cluster_details = array();
$common_dir = '';
include $form;
PHP
);

function render( $form, array $fixtures, $advanced_review = 0 )
{
  global $app_dir;

  $request = array();
  foreach ( array_keys( $fixtures ) as $id )
    $request[$id] = array( 'filename' => "run.RA.$id.A.280.auc", 'editFilename' => 'run.edit.RA.1.A.280.xml',
                           'editMeniscus' => 5.9, 'dataLeft' => 6.0 );
  $scenario = array( 'fixtures' => $fixtures,
                     'session'  => array( 'userlevel' => 2, 'request' => $request,
                                          'separate_datasets' => 2, 'advanced_review' => $advanced_review ) );
  $command  = escapeshellarg( PHP_BINARY ) . ' -d error_reporting=E_ALL -d display_errors=1 run.php ' .
              escapeshellarg( $form ) . ' ' . escapeshellarg( base64_encode( serialize( $scenario ) ) );
  $output   = array();
  exec( 'cd ' . escapeshellarg( $app_dir ) . " && $command 2>&1", $output, $status );
  $page     = implode( "\n", $output );
  same( 0, $status, "exit status ($page)" );
  // PCSA_1.php's display() reads $separate_datasets without declaring it global
  $messages = preg_grep( '/Undefined variable:? \$?separate_datasets .*PCSA_1\.php/', $output, PREG_GREP_INVERT );
  same( array(), array_values( preg_grep( '/(Warning|Notice|Deprecated|Fatal error)(<\/b>)?:/', $messages ) ),
        'PHP messages' );
  same( true, strpos( $page, 'name="radial_grid"' ) !== false, "the form was rendered ($page)" );

  return $page;
}

// The page's co-sedimenting message, one entry a line
function message( $page )
{
  if ( ! preg_match_all( "#<p class='message'>(.*?)</p>#s", $page, $found ) )
    return array();

  return explode( "<br />\n", implode( "<br />\n", $found[1] ) );
}

$plain    = dataset();
$affected = dataset( array( 'cosedcomponents' => array( component() ), 'buffer_description' => '<b>CsCl</b> "x"' ) );
$override = 'Radial Grid ASTFVM, Time Grid Moving (listed as ASTFEM), whatever is selected.';
$label    = 'Dataset %d (run.RA.%d.A.280.auc, buffer &quot;&lt;b&gt;CsCl&lt;/b&gt; &quot;x&quot;&quot;): ';

foreach ( $forms as $form )
{
  $is_ga = strpos( $form, 'GA' ) !== false;

  check( "$form says nothing for ordinary datasets", function() use ( $form, $plain )
  {
    same( array(), message( render( $form, array( $plain ) ) ), 'one dataset' );
    same( array(), message( render( $form, array( $plain, $plain ) ) ), 'two datasets' );
  } );

  check( "$form with an affected dataset", function() use ( $form, $affected, $override, $label, $is_ga )
  {
    $lines = message( render( $form, array( $affected ) ) );
    same( 2, count( $lines ), 'lines' );
    same( true, strpos( $lines[1], sprintf( $label, 1, 0 ) ) === 0, "escaped names ({$lines[1]})" );
    if ( $is_ga )
    {
      same( '<b>This job cannot be submitted:</b>', $lines[0], 'title' );
      same( true, strpos( $lines[1], 'GA and DMGA analyses do not support' ) !== false, $lines[1] );
    }
    else
    {
      same( '<b>Co-sedimenting buffer components override the selected grid settings:</b>', $lines[0], 'title' );
      same( sprintf( $label, 1, 0 ) . $override, $lines[1], 'dataset line' );
    }
  } );

  foreach ( array( 'first page' => 1, 'last page' => 0 ) as $page_label => $advanced_review )
  {
    check( "$form with a mixed fit, $page_label", function() use ( $form, $plain, $affected, $override, $label,
                                                                  $is_ga, $advanced_review )
    {
      $lines = message( render( $form, array( $plain, $affected, $plain ), $advanced_review ) );
      same( $is_ga ? 2 : 3, count( $lines ), 'lines' );
      same( true, strpos( $lines[1], sprintf( $label, 2, 1 ) ) === 0, "names dataset 2 ({$lines[1]})" );
      if ( ! $is_ga )
      {
        same( sprintf( $label, 2, 1 ) . $override, $lines[1], 'dataset line' );
        same( 'All other datasets keep the selected settings.', $lines[2], 'others' );
      }
    } );
  }

  check( "$form shows an invalid component before submission", function() use ( $form )
  {
    $bad  = dataset( array( 'cosedcomponents' => array( component( array( 'D' => null ) ) ) ) );
    $page = render( $form, array( $bad ) );
    same( true, strpos( $page, 'This job cannot be submitted:' ) !== false, 'refused' );
    same( false, strpos( $page, 'override the selected' ), 'no override claim' );
    same( false, strpos( $page, '<salt>' ), 'unescaped name' );
  } );
}

//----- forced grids

// The real acquirePostedData(), with the database lookups replaced
trait Stub_lookups
{
  public $cosed = array();

  function getDBParams( $dataset_id, &$params )
  {
    $params['centerpiece_shape'] = 'standard';
    $params['cosedcomponents']   = $this->cosed;
  }

  function model_concentration( $editedDataID )
  {
    return 1.0;
  }

  function show( $HPCAnalysisRequestID = 0, $filenames = array() )
  {
  }
}

class Stub_2DSA    extends Payload_2DSA    { use Stub_lookups; }
class Stub_2DSA_CG extends Payload_2DSA_CG { use Stub_lookups; }
class Stub_GA      extends Payload_GA      { use Stub_lookups; }
class Stub_DMGA    extends Payload_DMGA    { use Stub_lookups; }
class Stub_PCSA    extends Payload_PCSA    { use Stub_lookups; }

$posted_grids = array(
  'default'    => array( '0', '1' ),
  'Constant'   => array( '0', '0' ),
  'Claverie'   => array( '1', '0' ),
  'Moving hat' => array( '2', '0' ),
);
$_SESSION = array( 'request' => array( 1 => array(
  'rawDataID' => 1, 'filename' => 'run.RA.1.A.280.auc', 'editedDataID' => 1,
  'editFilename' => 'run.edit.RA.1.A.280.xml', 'noiseIDs' => array() ) ) );

foreach ( array( 'Stub_2DSA', 'Stub_2DSA_CG', 'Stub_GA', 'Stub_DMGA', 'Stub_PCSA' ) as $class )
{
  foreach ( $posted_grids as $label => list( $radial, $time ) )
  {
    foreach ( array( 'with' => array( component() ), 'without' => array() ) as $with => $cosed )
    {
      check( "$class $label grids $with cosed components", function() use ( $class, $radial, $time, $cosed )
      {
        $_POST = array( 'simpoints-value' => '200', 'radial_grid' => $radial, 'time_grid' => $time );
        $payload        = new $class( array() );
        $payload->cosed = $cosed;
        // Dataset 1: the part every dataset runs, without the job-wide fields
        $payload->acquirePostedData( 1, 2 );
        $sent = $payload->get( 'dataset' )[1];

        same( $cosed ? 4 : $radial, $sent['radial_grid'], 'radial_grid' );
        same( $cosed ? 1 : $time,   $sent['time_grid'],   'time_grid' );
      } );
    }
  }
}

// One job with a dataset of each kind
$_SESSION['request'][2] = array( 'filename' => 'run.RA.2.A.280.auc' ) + $_SESSION['request'][1];

check( 'only the affected dataset of a job changes grids, and the notice names it', function() use ( $affected )
{
  $_POST          = array( 'simpoints-value' => '200', 'radial_grid' => '1', 'time_grid' => '0' );
  $payload        = new Stub_2DSA( array() );
  $payload->cosed = array( component() );
  $payload->acquirePostedData( 1, 3 );
  $payload->cosed = array();
  $payload->acquirePostedData( 2, 3 );
  $sent = $payload->get( 'dataset' );

  same( array( 4, 1 ),     array( $sent[1]['radial_grid'], $sent[1]['time_grid'] ), 'grids with components' );
  same( array( '1', '0' ), array( $sent[2]['radial_grid'], $sent[2]['time_grid'] ), 'grids without' );

  $notice = cosed_grid_notice( '2DSA', array( 1 => $affected, 2 => dataset() ) );
  same( 1, substr_count( $notice, 'Radial Grid ASTFVM' ), 'overridden datasets' );
  same( true,  strpos( $notice, 'Dataset 2 (' ) !== false, 'names the affected one' );
  same( false, strpos( $notice, 'Dataset 3' ), 'leaves the other out' );
} );

check( 'a dataset stays listed when its buffer description is not UTF-8', function()
{
  $ds = dataset( array( 'cosedcomponents' => array( component() ), 'buffer_description' => "10 \xB5M CsCl" ) );
  same( 1, substr_count( cosed_grid_notice( '2DSA', array( $ds ) ), 'M CsCl&quot;): Radial Grid ASTFVM' ), 'lines' );
  same( 1, substr_count( cosed_grid_notice( 'GA', array( $ds ) ), 'M CsCl&quot;): GA and DMGA' ), 'refusal lines' );
} );

echo ( $failures ? "$failures of $checks checks FAILED\n" : "All $checks checks passed\n" );
exit( $failures ? 1 : 0 );

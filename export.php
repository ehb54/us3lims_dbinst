<?php
/*
 * export.php
 *
 * Delivers the spreadsheet file a page built for the signed-in person. The page that built the data names
 * itself and the person in the session; the instance database decides again at delivery whether that page's
 * export may be taken, and records it.
 */
include_once 'checkinstance.php';
include 'db.php';
include 'lib/report_authority.php';

// The buffer lives this long after the page built it
const EXPORT_BUFFER_SECONDS = 900;

function export_refuse()
{
  header( 'Location: index.php' );
  exit();
}

if ( ! isset( $_SESSION['id'] ) )
  export_refuse();

if ( ! isset( $_SESSION['exportfile'] ) || ! is_array( $_SESSION['exportfile'] ) || ! $_SESSION['exportfile']
     || ! isset( $_SESSION['exportproducer'] ) )
{
  echo "<pre>No data has been selected</pre>\n";
  exit();
}

// Only the person the data was built for takes it, from the page that built it, while it is fresh
$producer = $_SESSION['exportproducer'];
if ( ! is_array( $producer )
     || (int) ( $producer['id'] ?? 0 ) !== (int) $_SESSION['id']
     || (int) ( $producer['time'] ?? 0 ) < time() - EXPORT_BUFFER_SECONDS )
{
  unset( $_SESSION['exportfile'], $_SESSION['exporttitle'], $_SESSION['exportproducer'] );
  echo "<pre>No data has been selected</pre>\n";
  exit();
}

$export = array_values( $_SESSION['exportfile'] );

// The database decides again who may take this page's export, and records it
if ( ! export_audited( $link, (string) ( $producer['page'] ?? '' ), count( $export ) ) )
  export_refuse();

// Change to "," for csv
$delimiter = "\t";

header( "Content-Type: application/vnd.ms-excel" );
header( "Content-Disposition: attachment; filename=export.xls" );
header( "Cache-Control: private, no-store" );
header( "Pragma: no-cache" );
header( "Expires: 0" );
header( "X-Content-Type-Options: nosniff" );
header( "Content-Transfer-Encoding: binary" );

// See if there is a page title
if ( isset( $_SESSION['exporttitle'] ) )
  echo export_cell( $_SESSION['exporttitle'] ) . "\r\n\r\n";

// Next, column names
echo implode( $delimiter, array_map( 'export_cell', array_keys( $export[0] ) ) ) . "\r\n";

// Loop through data and create detail lines
foreach ( $export as $row )
  echo implode( $delimiter, array_map( 'export_cell', (array) $row ) ) . "\r\n";

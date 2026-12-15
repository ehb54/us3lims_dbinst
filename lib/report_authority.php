<?php
// Who may read an ordinary report and take an export, decided by the instance database for the signed-in
// person. The pages pass the sign-in token opened at login ($_SESSION['actor_token']); a missing or expired
// token is refused. The rules live in report_read_authorize*(), report_picker_owners(), report_list(),
// export_authorize() and export_audit(). A request ID is never an authority.

// Every result set of a CALL, each as a list of rows, or null when the call failed.
function report_authority_call( $link, $dbname, $proc, $types, array $args )
{
  if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $dbname ) )
    return null;
  $marks = implode( ', ', array_fill( 0, count( $args ), '?' ) );
  try
  {
    $stmt = mysqli_prepare( $link, "CALL `$dbname`.$proc( $marks )" );
    if ( ! $stmt )
      return null;
    mysqli_stmt_bind_param( $stmt, $types, ...$args );
    if ( ! mysqli_stmt_execute( $stmt ) )
    {
      mysqli_stmt_close( $stmt );
      return null;
    }
    $sets = array();
    do
    {
      $res = mysqli_stmt_get_result( $stmt );
      if ( $res )
      {
        $sets[] = mysqli_fetch_all( $res, MYSQLI_ASSOC );
        mysqli_free_result( $res );
      }
    } while ( mysqli_stmt_more_results( $stmt ) && mysqli_stmt_next_result( $stmt ) );
    mysqli_stmt_close( $stmt );
    return $sets;
  }
  catch ( Throwable $e )
  {
    error_log( "report_authority: $proc failed: " . $e->getMessage() );
    return null;
  }
}

function report_authority_token()
{
  return (string) ( $_SESSION['actor_token'] ?? '' );
}

function report_authority_dbname()
{
  global $dbname;
  return $dbname;
}

// Whether the signed-in person may read the report, triple (or combination) or document. $kind is 'report',
// 'triple' or 'document'. A refusal and a missing record are the same answer.
function report_read_allowed( $link, $kind, $id )
{
  $proc = array( 'report'   => 'report_read_authorize',
                 'triple'   => 'report_read_authorize_triple',
                 'document' => 'report_read_authorize_document' )[ $kind ] ?? null;
  if ( $proc === null || ! is_numeric( $id ) || (int) $id != $id )
    return false;
  $sets = report_authority_call( $link, report_authority_dbname(), $proc, 'si', array( report_authority_token(), (int) $id ) );
  return $sets && $sets[0] && (int) $sets[0][0]['status'] === 0;
}

// The investigators the picker offers (personID, lname, fname), or null when the person has no report access
function report_picker_people( $link )
{
  $sets = report_authority_call( $link, report_authority_dbname(), 'report_picker_owners', 's', array( report_authority_token() ) );
  if ( ! $sets || ! $sets[0] || (int) $sets[0][0]['status'] !== 0 )
    return null;
  return $sets[1] ?? array();
}

// The reports (reportID, runID) of one investigator the person may read, or null when they may not
function report_list_for( $link, $personID )
{
  $sets = report_authority_call( $link, report_authority_dbname(), 'report_list', 'si', array( report_authority_token(), (int) $personID ) );
  if ( ! $sets || ! $sets[0] || (int) $sets[0][0]['status'] !== 0 )
    return null;
  return $sets[1] ?? array();
}

// Answers a refused report request the way a missing page answers. $ob_floor is the output buffer level to keep.
function report_not_found( $ob_floor = 0 )
{
  while ( ob_get_level() > $ob_floor )
    ob_end_clean();
  if ( ! headers_sent() )
    http_response_code( 404 );
  echo "<!DOCTYPE html>\n<html><head><title>404 Not Found</title></head><body>\n" .
       "<h1>Not Found</h1>\n<p>The requested URL was not found on this server.</p>\n</body></html>\n";
  exit();
}

function report_h( $text )
{
  return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

// Whether the signed-in person may take the export of this page (the instance database decides)
function export_allowed( $link, $page )
{
  $sets = report_authority_call( $link, report_authority_dbname(), 'export_authorize', 'ss', array( report_authority_token(), (string) $page ) );
  return $sets && $sets[0] && (int) $sets[0][0]['status'] === 0;
}

// Decides again at delivery and records the export (page and row count). True when the export may go out.
function export_audited( $link, $page, $rows )
{
  $sets = report_authority_call( $link, report_authority_dbname(), 'export_audit', 'ssi', array( report_authority_token(), (string) $page, (int) $rows ) );
  return $sets && $sets[0] && (int) $sets[0][0]['status'] === 0;
}

// One cell of a spreadsheet export. A cell a spreadsheet would read as a formula (it starts with = + - @, a
// tab or a carriage return) gets a leading apostrophe; a plain number stays a number. Tabs and line breaks
// inside a cell become spaces so a value cannot add columns or rows.
function export_cell( $value )
{
  if ( $value === null )
    return '';
  $text = (string) $value;
  if ( is_int( $value ) || is_float( $value ) || preg_match( '/^[+-]?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $text ) )
    return $text;
  $formula = $text !== '' && strpos( "=+-@\t\r", $text[0] ) !== false;
  $text    = preg_replace( '/[\t\r\n]+/', ' ', $text );
  return $formula ? "'" . $text : $text;
}

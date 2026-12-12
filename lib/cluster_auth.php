<?php
/*
 * cluster_auth.php
 *
 * Keeps the session's cluster authorizations current with the people table.
 *
 */

if ( ! function_exists( 'refresh_session_cluster_auth' ) )
{
// Re-read the logged-in account's people.clusterAuthorizations into
// $_SESSION['clusterAuth'].
//
// checkuser.php copies the column into the session at login, and the cluster
// lists and the submit-time check (lib/utility.php, lib/controls.php) read
// that copy. Without a refresh, a change made on Edit Users reached the person
// only at their next login, and a removed cluster stayed usable until then.
// lib/utility.php calls this once on each page that shows or checks clusters:
// one primary-key lookup of one column.
//
// The row is the login account's (loginID), never the identity taken on Select
// Another User: select_user.php keeps the login account's own authorizations
// too.
//
// Skipped on the command line, where gridctl's submitone.php builds the
// session for an autoflow stage itself from the run owner's row, and
// dispatchone.php has no session. $sapi is there for tests.
//
// A failed query leaves the session as it is (the value from login, as
// before) and logs why; lib/utility.php then has the submission pages stop
// with a retry message rather than submit on that old list. A people row
// that is gone clears the list.
//
// Returns true when the session was set from the database, false when it
// could not be read (no connection, or the query failed), and null when
// there was nothing to read: on the command line, or with no one logged in.
function refresh_session_cluster_auth( $link, $sapi = PHP_SAPI )
{
  if ( $sapi === 'cli' || ! isset( $_SESSION[ 'loginID' ] ) )
    return null;

  $personID = (int) $_SESSION[ 'loginID' ];
  if ( ! ( $link instanceof mysqli ) )
  {
    error_log( "lib/cluster_auth.php: cluster authorizations for personID $personID not refreshed: "
               . "no database connection" );
    return false;
  }

  $value    = null;
  $found    = false;
  try
  {
    $stmt = mysqli_prepare( $link, "SELECT clusterAuthorizations FROM people WHERE personID = ?" );
    if ( ! $stmt )
    {
      error_log( "lib/cluster_auth.php: cluster authorizations for personID $personID not refreshed: "
                 . mysqli_error( $link ) );
      return false;
    }
    $stmt->bind_param( 'i', $personID );
    if ( ! $stmt->execute() )
    {
      error_log( "lib/cluster_auth.php: cluster authorizations for personID $personID not refreshed: "
                 . $stmt->error );
      $stmt->close();
      return false;
    }
    $stmt->bind_result( $value );
    $found = $stmt->fetch();
    $stmt->close();
  }
  catch ( Throwable $e )
  {
    error_log( "lib/cluster_auth.php: cluster authorizations for personID $personID not refreshed: "
               . $e->getMessage() );
    return false;
  }

  if ( $found === false )
  {
    error_log( "lib/cluster_auth.php: cluster authorizations for personID $personID not refreshed: fetch failed" );
    return false;
  }

  // Split the same way checkuser.php does at login.
  $_SESSION[ 'clusterAuth' ] = $found
                             ? explode( ':', stripslashes( (string) $value ) )
                             : array();
  return true;
}
}

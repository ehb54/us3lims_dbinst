<?php
/*
 * logout.php
 *
 * Log out of the system
 *
 */
include 'checkinstance.php';

// End the sign-in the account procedures act on, so the token is useless from here on
if ( !empty( $_SESSION['actor_token'] ) ) {
  include_once 'db.php';
  try {
    $stmt = $link->prepare( "CALL account_session_close( ?)" );
    if ( $stmt ) {
      $stmt->bind_param( 's', $_SESSION['actor_token'] );
      $stmt->execute();
      $res = $stmt->get_result();
      if ( $res ) $res->close();
      while ( $stmt->more_results() ) { $stmt->next_result(); }
      $stmt->close();
    }
  } catch ( Throwable $e ) {
    error_log( 'logout: could not close the sign-in: ' . $e->getMessage() );
  }
}

// Unset all of the session variables.
$_SESSION = array();

// If it's desired to kill the session, also delete the session cookie.
// Note: This will destroy the session, and not just the session data!
if ( isset( $_COOKIE[session_name()] ) ) 
{
    setcookie( session_name(), '', time()-42000, '/' );
}

// Finally, destroy the session.
session_destroy();

header('Location: index.php');
?>

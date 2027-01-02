<?php
/*
 * activate.php
 *
 * Activates a new account from the email verification
 *
 */

include 'config.php';
include 'db.php';
require_once __DIR__ . '/lib/people_audit.php';
global $link;
global $admin, $admin_email, $admin_phone;

// These variables should be in the URL string
if (! isset($_GET['id']) || ! isset($_GET['code'] ) )
{
  $message = "Your account cannot be activated without the information that " .
             "was sent to you in the email. If you have any questions, please " .
             "contact $admin at $admin_email or $admin_phone\n";
  include 'index.php';
  exit();
}

$userid = $_GET['id'];
settype( $userid, 'int' );       // Removes any remaining characters in URL
$code   = $_GET['code'];

// Lock the account so repeated clicks produce only one activation event.
$activated = false;
$saved = save_with_account_audit( $link, function () use ( $link, $userid, $code, &$activated )
{
  $stmt = $link->prepare(
    'SELECT activated, email, fname, lname FROM people
     WHERE personID = ? AND password = ? AND account_enabled = 1 FOR UPDATE'
  );
  if ( !$stmt || !$stmt->bind_param( 'is', $userid, $code ) || !$stmt->execute() )
    throw new RuntimeException( 'Account activation lookup failed', audit_errno( $link, $stmt ) );
  $result = $stmt->get_result();
  $row = $result ? $result->fetch_assoc() : null;
  $stmt->close();
  if ( !$row )
    return;
  if ( (int) $row['activated'] === 1 )
  {
    $activated = true;
    return;
  }

  $stmt = $link->prepare( 'UPDATE people SET activated = 1 WHERE personID = ? AND activated = 0' );
  if ( !$stmt || !$stmt->bind_param( 'i', $userid ) || !$stmt->execute() || $stmt->affected_rows !== 1 )
    throw new RuntimeException( 'Account activation failed', audit_errno( $link, $stmt ) );
  $stmt->close();

  $actor = [ 'personID' => null, 'email' => null, 'name' => 'Email activation' ];
  $name = trim( $row['fname'] . ' ' . $row['lname'] );
  if ( !write_audit_row( $link, $userid, $row['email'], $name, 'UPDATE',
                         [ 'activated' => 0 ], [ 'activated' => 1 ], 'Email activation', $actor ) )
    throw new RuntimeException( 'Account activation audit failed' );
  $activated = true;
} );

if ( !$saved || !$activated )
{
    $message = "Your account could not be activated.";
} 
else
{
    $message = "Your account has been activated.  You may login below.";
}

include 'login.php';
?>

<?php
/*
 * recover_password.php
 *
 * Creates a new password and sends it to registered email address
 *
 */

include 'config.php';
include 'db.php';
include 'lib/utility.php';
require_once __DIR__ . '/lib/people_audit.php';

if ( !isset( $enable_PAM ) ) {
  $enable_PAM = false;
}

if ( $enable_PAM ) {
   include 'login.php';
   exit();
}

$email_address = stripslashes( $_POST['email_address'] );

if ( ! $email_address )
{
  $message =  "Error: E-mail address is missing!";
  include 'lost_password.php';
  exit();
}

// Quick check to see if record exists  

$query = "SELECT personID, activated, fname, lname, email FROM people " .
         "WHERE email=?";
$stmt = mysqli_prepare( $link, $query );
mysqli_stmt_bind_param( $stmt, 's', $email_address );
mysqli_stmt_execute( $stmt );
$result = $stmt->get_result();

$row_count = $result->num_rows;
$row       = mysqli_fetch_row( $result );

if ( $row_count == 0 )
{
  $message = "No records were found matching your email address ($email_address)<br/>";
  include 'lost_password.php';
  exit();
}

// The lookup ignores case, so the stored address can differ from the one typed.
list($personID, $activated, $fname, $lname, $stored_email) = $row;
$result->close();
$stmt->close();

// Sometimes users come here before account is activated, and a new
//   password will break the activation, so...
if ( $activated == 0 )
{
  $message = "Error: This account has not been activated yet. " .
  "Please activate your account first. " .
  "The activation code was sent to your e-mail address: $email_address.";
  include 'login.php';
  exit();
}

// Everything looks ok, generate password, update it and send it!
    
$random_password = makeRandomPassword();

$db_password = md5($random_password);

$saved = save_with_account_audit( $link, function () use ( $link, $db_password, $personID, $stored_email, $fname, $lname )
{
  // Recheck eligibility in case the address or activation changed after lookup.
  $stmt = $link->prepare( 'UPDATE people SET password = ? WHERE personID = ? AND email = ? AND activated = 1' );
  if ( !$stmt || !$stmt->bind_param( 'sis', $db_password, $personID, $stored_email ) ||
       !$stmt->execute() || $stmt->affected_rows !== 1 )
    throw new RuntimeException( 'Password recovery failed', audit_errno( $link, $stmt ) );
  $stmt->close();

  $actor = [ 'personID' => null, 'email' => null, 'name' => 'Password recovery' ];
  if ( !write_audit_row( $link, $personID, $stored_email, trim( $fname . ' ' . $lname ),
                         'UPDATE', null, [ 'passwordReset' => true ], 'Password recovery', $actor ) )
    throw new RuntimeException( 'Password recovery audit failed' );
}, $no_column );

if ( !$saved )
{
  $message = $no_column
    ? 'Your password could not be reset. Please contact the system administrator.'
    : 'Your password could not be reset. Please try again.';
  include 'lost_password.php';
  exit();
}

$subject = "System Password";
$message = "We have reset your password at your request.
    
New Password: $random_password
    
https://$org_site

Please save this message for your reference.
Thanks!
The $org_name Admins.
   
This is an automated response, do not reply!";

LIMS_mailer( $stored_email, $subject, $message );

$message =  "Your password has been sent to you via email. " . 
            "Please check your email for your new password.";

include 'login.php';

?>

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

$query = "SELECT personID, activated FROM people " .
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

list($personID, $activated) = $row;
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

$stmt = $link->prepare( "CALL account_reset_password( ?, ? )" );
$stmt->bind_param( 'ss', $email_address, $db_password );
$stmt->execute()
      or die("Query failed : account_reset_password" . mysqli_error( $link ));
$res    = $stmt->get_result();
$status = $res ? $res->fetch_assoc() : null;
if ( $res ) $res->close();
while ( $stmt->more_results() ) { $stmt->next_result(); }
$stmt->close();
if ( !$status || intval( $status['status'] ) !== 0 )
{
  $message = "The password could not be reset. Please try again later.";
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

LIMS_mailer( $email_address, $subject, $message );

$message =  "Your password has been sent to you via email. " . 
            "Please check your email for your new password.";

include 'login.php';

?>

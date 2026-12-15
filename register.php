<?php
/*
 * register.php
 *
 * Creates a new account from the information submitted
 *
 */

include 'checkinstance.php';

include 'config.php';
include 'db.php';
include 'lib/utility.php';

// Get the information the new user posted
include 'get_user_info.php';

// Let's see if there were any error messages
if ( ! empty($message) )
{
  $_SESSION['message'] = 'You did not submit the following required information:<br/>' .
             $message;

  $_SESSION['POST'] = $_POST;
  header( "Location: newaccount.php" ); // Show the form again!
  exit(); 
}

// Ensure that the user's email address or username does not exist in the DB
$query        = "SELECT count(*) FROM people WHERE email = ?";
$stmt         = mysqli_prepare( $link, $query );
$stmt->bind_param( 's', $email );
$stmt->execute();
$result       = $stmt->get_result();
list($count)  = mysqli_fetch_row( $result );
$result->close();
$stmt->close();
if ( $count > 0 )
{
    $_SESSION['message'] = "Your email address is already registered.<br/>"  .
               "Please submit a different Email address "  .
               "or <a href=lost_password.php>request a new password</a> for this address.<br/>";

    $_SESSION['POST'] = $_POST;
    unset( $_SESSION['POST']['email'] );
    header( "Location: newaccount.php" ); // Show the form again!
    exit(); 
}

// Not going back
unset( $_SESSION['POST'] );

// Now we can start drawing the page
$page_title = "New Account Registration";
include 'header.php';
?>
<div id='content' class='account-page'>
<div class='account-card'>
  <p class='account-eyebrow'>UltraScan III &middot; LIMS</p>
  <h1 class="title">New Account Registration</h1>

<?php
$random_password = makeRandomPassword();
$db_password = md5($random_password);

$uuid = uuid();

// Enter info into the Database. The account is created as a registered user (level 1) that must
// still be activated with the emailed code; the database procedure sets both.
$stmt = $link->prepare( "CALL account_register( ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ? )" );
$set_gmp = ( isset( $enable_GMP ) && $enable_GMP ) ? 1 : 0;
$stmt->bind_param( 'ssssssssssssi', $uuid, $lname, $fname, $organization, $address, $city, $state, $zip,
                   $country, $phone, $email, $db_password, $set_gmp );
$stmt->execute()
      or die("Query failed : account_register<br />\n" . mysqli_error($link));
$reg    = $stmt->get_result();
$regrow = $reg ? $reg->fetch_assoc() : null;
if ( $reg ) $reg->close();
while ( $stmt->more_results() ) { $stmt->next_result(); }
$stmt->close();
$userid = $regrow ? intval( $regrow['personID'] ) : 0;
$result = $userid > 0;

if ( ! $result )
{
    echo '<p>There has been an error creating your account. ' .
         'Please contact the system administrator: '          .
         "<a href='mailto:$admin_email'>"              .
         "&lt;$admin_email&gt;</a>.</p>"               .
         "</div></div></body></html>";
    exit();
} 

// Mail the user

$subject = "Your new $org_name Account";

$message = "Dear $fname $lname,
You have registered your $org_name account at $org_site.
You are two steps away from logging in and accessing the system.
To activate your account, please click here:

https://$org_site/activate.php?id=$userid&code=$db_password
    
Once you activate your membership, you will be able to login with the 
following information:

    E-mail Address: $email
    Password: $random_password
    
Please save this message for your reference.
Thanks!
The $org_name Admins.

This is an automated response, do not reply!";

LIMS_mailer($email, $subject, $message);

echo "<p>Your login information has been mailed to your email address.\n" .
     "   Please check your e-mail and follow the directions in order to \n" .
     "   activate your new account within one week.</p>\n";

?>
<p class="account-new"><a href="login.php">&larr; Back to sign in</a></p>
</div>
</div>

<?php
include $common_dir . 'footer.php';
?>

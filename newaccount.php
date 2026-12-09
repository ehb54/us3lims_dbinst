<?php
/*
 * newaccount.php
 *
 * Allows a user to create a new account
 *
 */

// checkinstance.php (not a bare session_start()): sets the same Secure/
// HttpOnly/SameSite cookie flags and HTTPS enforcement every other page
// gets, which this page -- reachable by a not-yet-logged-in visitor --
// used to skip entirely.
include 'checkinstance.php';

include_once 'config.php';
include_once 'db.php';
include_once 'lib/utility.php';

$page_title = 'New Account';
$js = 'js/edit_users.js';
include 'header.php';
?>

<div id='content' class='account-page'>

<div class="account-card account-card-wide">
<p class="account-eyebrow">UltraScan III &middot; LIMS</p>
<h1 class="title">Create an account</h1>

<?php
// Are we being directed to enter the data?
if ( isset( $_POST['enter_request'] ) )
{
  // Check if they match
  if ( $_POST['captcha'] == $_SESSION['captcha'] )
    enter_record();

  else
    do_captcha( "Entered text does not match." );
}

else if ( isset( $_SESSION['message'] ) )
{
  // Then we are being redirected back here from register.php
  $message = $_SESSION['message'];
  unset( $_SESSION['message'] );

  enter_record( $message );
}

else                  // Just display the captcha
  do_captcha();

?>

<p class="account-new"><a href="login.php">&larr; Back to sign in</a></p>
</div>
</div>

<?php

include $common_dir . 'footer.php';
exit();

function enter_record( $message = '' )
{
  if ( isset($message) && isset($_SESSION['POST']) )
  {
    // Get posted information from register.php. Escaped here, once, right
    // after reading it back -- these values are re-shown below as HTML
    // attribute values (value='...'), and this re-show path never used to
    // run at all (the old session mismatch lost the values before it could),
    // so a quote or markup in any of them -- a last name like "O'Brien", or
    // a deliberate payload -- never had to be escaped before. It does now.
    $lname        = htmlspecialchars( $_SESSION['POST']['lname'], ENT_QUOTES );
    $fname        = htmlspecialchars( $_SESSION['POST']['fname'], ENT_QUOTES );
    $organization = htmlspecialchars( $_SESSION['POST']['organization'], ENT_QUOTES );
    $address      = htmlspecialchars( $_SESSION['POST']['address'], ENT_QUOTES );
    $city         = htmlspecialchars( $_SESSION['POST']['city'], ENT_QUOTES );
    $state        = htmlspecialchars( $_SESSION['POST']['state'], ENT_QUOTES );
    $zip          = htmlspecialchars( $_SESSION['POST']['zip'], ENT_QUOTES );
    $country      = htmlspecialchars( $_SESSION['POST']['country'], ENT_QUOTES );
    $phone        = htmlspecialchars( $_SESSION['POST']['phone'], ENT_QUOTES );

    // email might have been unset
    if ( isset( $_SESSION['POST']['email'] ) )
      $email = htmlspecialchars( $_SESSION['POST']['email'], ENT_QUOTES );

    unset( $_SESSION['POST'] );

    echo "<p class='message'>$message</p>\n";
  }

  echo<<<HTML

    <p>Please enter your contact information. All fields
       are required.</p>

    <p class='account-note'>Please provide a valid mailing address for correspondence.</p>

    <form action="register.php" method="post"
          class='onsubmit-return-validate-this'>
    <table cellspacing='0' cellpadding='10'>
      <thead>
        <tr><th colspan='2'>Personal Information</th></tr>
      </thead>

      <tbody>

      <tr><th><label for='register-fname'>First Name:</label></th>
          <td><input type='text' name='fname' id='register-fname' size='40'
                     maxlength='64' value='$fname' /></td></tr>
      <tr><th><label for='register-lname'>Last Name:</label></th>
          <td><input type='text' name='lname' id='register-lname' size='40'
                     maxlength='64' value='$lname' /></td></tr>
      <tr><th><label for='register-organization'>Organization:</label></th>
          <td><input type='text' name='organization' id='register-organization' size='40'
                     maxlength='128' value='$organization' /></td></tr>
      <tr><th><label for='register-address'>Address:</label></th>
          <td><input type='text' name='address' id='register-address' size='40'
                     maxlength='128' value='$address' /></td></tr>
      <tr><th><label for='register-city'>City:</label></th>
          <td><input type='text' name='city' id='register-city' size='40'
                     maxlength='64' value='$city' /></td></tr>
      <tr><th><label for='register-state'>State (Province):</label></th>
          <td><input type='text' name='state' id='register-state' size='40'
                     maxlength='64' value='$state' /></td></tr>
      <tr><th><label for='register-zip'>Postal Code (Zip):</label></th>
          <td><input type='text' name='zip' id='register-zip' size='40'
                     maxlength='16' value='$zip' /></td></tr>
      <tr><th><label for='register-country'>Country:</label></th>
          <td><input type='text' name='country' id='register-country' size='40'
                     maxlength='64' value='$country' /></td></tr>
      <tr><th><label for='register-phone'>Phone:</label></th>
          <td><input type='text' name='phone' id='register-phone' size='40'
                     maxlength='64' value='$phone' /></td></tr>
      <tr><th><label for='register-email'>Email:</label></th>
          <td><input type='text' name='email' id='register-email' size='40'
                     maxlength='64' value='$email' /></td></tr>
      </tbody>
      <tfoot>
        <tr><td colspan='2'><input type='submit' name='create'
                             value='Create New Account' /></td></tr>
      </tfoot>

    </table>
    </form>

HTML;

}

// Function to display a captcha and request human input
function do_captcha( $msg = "" )
{
  $message = ( empty( $msg ) ) ? "" : "<p class='text-red'>$msg</p>";
  $act     = htmlentities($_SERVER['PHP_SELF'], ENT_COMPAT | ENT_HTML401);
  // Let's just use the random password function we already have
  $pw      = makeRandomPassword(6);
  $_SESSION['captcha'] = $pw;

echo<<<HTML
  <div id='captcha'>

  <img src='create_captcha.php' alt='Captcha image' />

  <form action="$act" method="post">
    <p><label for='captcha-answer'>Please enter the code above to proceed to new account request</label></p>

    $message
    <p><input type='text' name='captcha' id='captcha-answer' size='40' maxlength='10' /></p>

    <p><input type='submit' name='enter_request' value='Continue' />
       <input type='reset' value='Reset' /></p>

  </form>

  </div>

HTML;
}
?>

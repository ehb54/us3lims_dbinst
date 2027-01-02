<?php
/*
 * profile.php
 *
 * A place for a user to edit/update his own info
 *
 */
include_once 'checkinstance.php';

include 'db.php';
include 'lib/utility.php';
require_once __DIR__ . '/lib/people_audit.php';
// ini_set('display_errors', 'On');
if ( !isset( $enable_PAM ) ) {
  $enable_PAM = false;
}

if ( $enable_PAM
     && $_SESSION['authenticatePAM'] == true ) {
  include 'header.php';
  include $common_dir . 'footer.php';
  exit();
}

if ( !isset( $_SESSION['id'] ) ) {
  include 'login.php';
  exit();
}

// Are we being directed here from a push button?
if (isset($_POST['update']))
{
  do_update($link);
  exit();
}

// Start displaying page
$page_title = 'My Profile';
$js = 'js/edit_users.js';
include 'header.php';
?>
<div id='content' class='record-page'>

  <h1 class="title">My Profile</h1>

  <?php if ( isset($_SESSION['message']) )
        {
          echo "<p class='message'>{$_SESSION['message']}</p>\n";
          unset($_SESSION['message']);
        } ?>

<?php
// Edit or display a record
if ( isset($_POST['edit']) || isset($_GET['edit']) )
  edit_record($link);

else
  display_record($link);

?>

</div>

<?php
include $common_dir . 'footer.php';
exit();

// Function to update the current record
function do_update($link)
{
  global $message;
  $ID  = $_SESSION['id'];
  include 'get_user_info.php';

  // Check password length
  if ( !empty($_POST['pw1']) && strlen($_POST['pw1']) > 127 ){
    $message .= "--password must be less than 128 characters long.<br />";
  }
  elseif ( !empty($_POST['pw2']) && strlen($_POST['pw2']) > 127 ){
    $message .= "--password must be less than 128 characters long.<br />";
  }
  // We can't use any sanitization here, because it would alter the password potentially
  // -- except trim(), to match checkuser.php's own trim() of the submitted login
  // password: without it, a password set here with a leading/trailing space could
  // never be used to log in again (checkuser.php trims before hashing, so the
  // re-typed password's hash would never match what was stored here untrimmed).
  $pw1 = trim($_POST['pw1']);
  $pw2 = trim($_POST['pw2']);

  if ( $pw1 != $pw2 )
    $message .= "--passwords do not match.";
  // An all-spaces entry trims to '', the same as the field being left blank
  // -- so below, nothing distinguishes "did not try to change the
  // password" from "tried to, but it was silently dropped", and the
  // all-spaces case got the same "Personal information updated." as a
  // real change. $_POST['pw1'] (untrimmed) is checked here instead of
  // $pw1, specifically to catch that case before it is lost.
  elseif ( $pw1 === '' && $_POST['pw1'] !== '' )
    $message .= "--password cannot be all spaces.";

  if ( empty($message) )
  {
    // language=MariaDB
    $query = "UPDATE people " .
             "SET lname      = ?, " .
             "fname          = ?, " .
             "organization   = ?, " .
             "address        = ?, " .
             "city           = ?, " .
             "state          = ?, " .
             "zip            = ?, " .
             "country        = ?, " .
             "phone          = ?, " .
             "email          = ?  ";
    $args = [ $lname, $fname, $organization, $address, $city, $state,
              $zip, $country, $phone, $email ];
    $args_type = 'ssssssssss';
    // See if password has changed
    $pw = null;
    if ( $pw1 !== '' )
    {
      $pw = md5($pw1);
      $query .= ", password = ? ";
      $args[] = $pw;
      $args_type .= 's';
    }

    $query .= "WHERE personID = ? ";
    $args[] = $ID;
    $args_type .= 'i';
    $duplicate_email = false;
    $saved = save_with_account_audit( $link, function () use ( $link, $ID, $pw, $query, $args_type, $args, &$duplicate_email )
    {
      list( $before, $password_change ) = audit_profile_snapshot( $link, $ID, $pw );
      // Before the update, so a change to the actor's own email is recorded under the old one.
      $actor = audit_actor_snapshot( $link );
      $stmt = $link->prepare( $query );
      if ( !$stmt || !$stmt->bind_param( $args_type, ...$args ) || !$stmt->execute() )
      {
        $errno = audit_errno( $link, $stmt );
        // ER_DUP_ENTRY: email is the only unique column this update sets.
        $duplicate_email = ( $errno === 1062 );
        throw new RuntimeException( 'Profile update failed', $errno );
      }
      $stmt->close();

      list( $after ) = audit_profile_snapshot( $link, $ID );
      $diff = audit_diff( $before, $after );
      if ( $diff === null && !$password_change )
        return;
      if ( $password_change )
      {
        $diff = $diff ?? [ 'old' => null, 'new' => [] ];
        $diff['new']['passwordChanged'] = true;
      }

      $name = trim( $before['fname'] . ' ' . $before['lname'] );
      if ( !write_audit_row( $link, $ID, $before['email'], $name, 'UPDATE',
                             $diff['old'], $diff['new'], 'My Profile', $actor ) )
        throw new RuntimeException( 'Profile audit failed' );
    }, $no_column );
    if ( !$saved )
    {
      if ( $duplicate_email )
        $_SESSION['message'] = 'That email address is already registered to another account. Changes were not recorded.';
      else if ( $no_column )
        $_SESSION['message'] = 'Your profile could not be saved. Please contact the system administrator.';
      else
        $_SESSION['message'] = 'Your profile could not be saved. Please try again.';
      header( "Location: {$_SERVER['PHP_SELF']}" );
      exit();
    }

    // Now update the session variables
    $_SESSION['firstname']    = stripslashes( (string) $fname );
    $_SESSION['lastname']     = stripslashes( (string) $lname );
    $_SESSION['phone']        = $phone;
    // The session email stays the signed-in person's while they act for someone else.
    if ( (int) $_SESSION['loginID'] === (int) $ID )
      $_SESSION['email']      = stripslashes( (string) $email );

    $_SESSION['message'] = "Personal information updated.";
  }

  else
    $_SESSION['message'] = "The following errors were noted:<br />" .
                           $message .
                           "Changes were not recorded.";

  header("Location: {$_SERVER['PHP_SELF']}");
  exit();
}

// Function to display record
function display_record($link)
{
  $ID = $_SESSION['id'];

  $query  = "SELECT lname, fname, organization, " .
            "address, city, state, zip, country, phone, email " .
            "FROM people " .
            "WHERE personID = $ID ";
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));

  $row    = mysqli_fetch_array($result, MYSQLI_ASSOC);

  foreach ($row as $key => $value)
  {
    $$key = (empty($value)) ? "" : html_entity_decode(stripslashes( $value ), ENT_COMPAT | ENT_HTML401);
  }

$record_name = htmlspecialchars( trim( "$fname $lname" ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method='post'>
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>$record_name</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'>
                          <input type='submit' name='edit' value='Edit' />
                          <input type='hidden' name='personID' value='$ID' />
          </td></tr>
    </tfoot>
    <tbody>
      <tr><th>First Name:</th>
          <td>$fname</td></tr>
      <tr><th>Last Name:</th>
          <td>$lname</td></tr>
      <tr><th>Organization:</th>
          <td>$organization</td></tr>
      <tr><th>Address:</th>
          <td>$address</td></tr>
      <tr><th>City:</th>
          <td>$city</td></tr>
      <tr><th>State (Province):</th>
          <td>$state</td></tr>
      <tr><th>Postal Code (Zip):</th>
          <td>$zip</td></tr>
      <tr><th>Country:</th>
          <td>$country</td></tr>
      <tr><th>Phone:</th>
          <td>$phone</td></tr>
      <tr><th>Email:</th>
          <td>$email</td></tr>
    </tbody>
  </table>
  </form>

HTML;
}

// Function to edit a record
function edit_record($link)
{
  $ID = $_SESSION['id'];

  $query  = "SELECT lname, fname, organization, " .
            "address, city, state, zip, country, phone, email " .
            "FROM people " .
            "WHERE personID = $ID ";
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));

  $row = mysqli_fetch_array($result);

  $lname           = htmlspecialchars( html_entity_decode(stripslashes($row['lname']), ENT_COMPAT | ENT_HTML401), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
  $fname           = htmlspecialchars( html_entity_decode(stripslashes($row['fname']), ENT_COMPAT | ENT_HTML401), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
  $organization    = html_entity_decode(stripslashes($row['organization']), ENT_COMPAT | ENT_HTML401);
  $address         = html_entity_decode(stripslashes($row['address']), ENT_COMPAT | ENT_HTML401);
  $city            = html_entity_decode(stripslashes($row['city']), ENT_COMPAT | ENT_HTML401);
  $state           = html_entity_decode(stripslashes($row['state']), ENT_COMPAT | ENT_HTML401);
  $zip             = html_entity_decode(stripslashes($row['zip']), ENT_COMPAT | ENT_HTML401);
  $country         = html_entity_decode(stripslashes($row['country']), ENT_COMPAT | ENT_HTML401);
  $phone           =                                 $row['phone'];
  $email           =                    stripslashes($row['email']);

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method="post"
        class='onsubmit-return-validate-this'>
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='8'>Edit My Information</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='update' value='Update' />
                          <input type='reset' /></td></tr>
    </tfoot>
    <tbody>

    <tr><th>First Name:</th>
        <td><input type='text' name='fname' size='40'
                   maxlength='64' value='$fname' /></td></tr>
    <tr><th>Last Name:</th>
        <td><input type='text' name='lname' size='40'
                   maxlength='64' value='$lname' /></td></tr>
    <tr><th>Organization:</th>
        <td><input type='text' name='organization' size='40'
                   maxlength='128' value='$organization' /></td></tr>
    <tr><th>Address:</th>
        <td><input type='text' name='address' size='40'
                   maxlength='128' value='$address' /></td></tr>
    <tr><th>City:</th>
        <td><input type='text' name='city' size='40'
                   maxlength='64' value='$city' /></td></tr>
    <tr><th>State (Province):</th>
        <td><input type='text' name='state' size='40'
                   maxlength='64' value='$state' /></td></tr>
    <tr><th>Postal Code (Zip):</th>
        <td><input type='text' name='zip' size='40'
                   maxlength='16' value='$zip' /></td></tr>
    <tr><th>Country:</th>
        <td><input type='text' name='country' size='40'
                   maxlength='64' value='$country' /></td></tr>
    <tr><th>Phone:</th>
        <td><input type='text' name='phone' size='40'
                   maxlength='64' value='$phone' /></td></tr>
    <tr><th>Email (required):</th>
        <td><input type='text' name='email' size='40'
                   maxlength='64' value='$email' /></td></tr>
    <tr><th>New Password (or leave blank to leave password unchanged):</th>
        <td><input type='password' name='pw1' size='40'
                   maxlength='127' /></td></tr>
    <tr><th>New Password Again (must match):</th>
        <td><input type='password' name='pw2' size='40'
                   maxlength='127' /></td></tr>

    </tbody>
  </table>
  </form>

HTML;
}
?>

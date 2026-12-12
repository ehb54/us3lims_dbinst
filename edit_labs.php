<?php
/*
 * edit_labs.php
 *
 * A place to edit/update the lab table
 *
 */
include_once 'checkinstance.php';

if ( !isset($_SESSION['userlevel']) ||
     intval($_SESSION['userlevel']) < 4 )   // Level 4 and above, as the lab procedures require
{
  header('Location: index.php');
  exit();
}

include 'config.php';
include 'db.php';
include 'lib/utility.php';
// ini_set('display_errors', 'On');


// Are we being directed here from a push button?
if (isset($_POST['prior']))
{
  do_prior($link);
  exit();
}

else if (isset($_POST['next']))
{
  do_next($link);
  exit();
}

else if (isset($_POST['delete']))
{
  do_delete($link);
  exit();
}

else if (isset($_POST['update']))
{
  do_update($link);
  exit();
}

else if (isset($_POST['create']))
{
  do_create($link);
  exit();
}

// Start displaying page
$page_title = 'Edit Labs';
$js = 'js/edit_labs.js';
include 'header.php';

?>
<!-- Begin page content -->
<div id='content' class='record-page'>

  <h1 class="title">Edit Labs</h1>
  <!-- Place page content here -->
  <?php if ( isset($_SESSION['message']) )
        {
          echo "<p class='message'>{$_SESSION['message']}</p>\n";
          unset($_SESSION['message']);
        } ?>

<?php
// Edit or display a record
if ( isset($_POST['edit']) )
  edit_record($link);

else if ( isset($_POST['new']) )
  do_new($link);

else
  display_record($link);

?>
</div>

<?php
include $common_dir . 'footer.php';
exit();

// Function to redirect to prior record
function do_prior($link)
{
  $labID = $_POST['labID'];

  $query  = "SELECT labID FROM lab " .
            "ORDER BY name ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  // Find prior record
  $current = null;
  list($current) = mysqli_fetch_array($result);
  while ($current != null && $labID != $current)
  {
    $prior = $current;
    list($current) = mysqli_fetch_array($result);
  }

  $redirect = ($prior == null) ? "" : "?ID=$prior";
  header("Location: $_SERVER[PHP_SELF]$redirect");
  exit();
}

// Function to redirect to next record
function do_next($link)
{
  $labID = $_POST['labID'];

  $query  = "SELECT labID FROM lab " .
            "ORDER BY name ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  // Find next record
  $next = null;
  while ($labID != $next)
    list($next) = mysqli_fetch_array($result);
  list($next) = mysqli_fetch_array($result);

  $redirect = ($next == null) ? "?ID=$labID" : "?ID=$next";
  header("Location: $_SERVER[PHP_SELF]$redirect");
  exit();
}

// Escapes a value for HTML text and attributes
function el_h( $value )
{
  return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}

// Turns a stored value back into the text that was typed
function el_decode( $value )
{
  return html_entity_decode( stripslashes( (string) $value ), ENT_COMPAT | ENT_HTML401 );
}

// The signed-in person's sign-in token, which the lab procedures check and act for
function el_actor_token()
{
  return (string) ( $_SESSION['actor_token'] ?? '' );
}

// Calls a lab procedure and returns its first result row, or null when the call failed
function el_call( $link, $sql, $types, array $args )
{
  $stmt = $link->prepare( $sql );
  if ( !$stmt )
  {
    error_log( 'lab procedure prepare failed: ' . $link->error );
    return null;
  }
  $stmt->bind_param( $types, ...$args );
  if ( !$stmt->execute() )
  {
    error_log( 'lab procedure failed: ' . $stmt->error );
    $stmt->close();
    return null;
  }
  $row = null;
  $res = $stmt->get_result();
  if ( $res )
  {
    $row = $res->fetch_assoc();
    $res->close();
  }
  while ( $stmt->more_results() )
    $stmt->next_result();
  $stmt->close();
  return $row;
}

// The message for a refused or failed lab change; $dependents is what blocks a delete
function el_status_message( $status, $what, $dependents = '' )
{
  if ( $status === 201 )
    return el_actor_token() === ''
         ? "Your sign-in cannot change labs. Sign out and sign in again, then retry.\n"
         : "Not authorized to $what this lab.\n";
  if ( $status === 566 )
    return "This lab cannot be deleted while it is in use (" .
           htmlspecialchars( $dependents, ENT_QUOTES, 'UTF-8' ) . ").\n";
  if ( $status === 505 )
    return "That lab no longer exists.\n";
  if ( $status === 402 )
    return "That lab already exists.\n";
  return "An error occurred and the lab was not $what" . "d. Please try again.\n";
}

// Function to delete the current record
function do_delete($link)
{
  $labID = intval( $_POST['labID'] ?? 0 );

  // The database refuses the delete while instruments, rotors or experiments use the lab
  $row = el_call( $link, 'CALL lab_delete( ?, ? )', 'si', [ el_actor_token(), $labID ] );
  if ( $row === null )
    $_SESSION['message'] = el_status_message( -1, 'delete' );
  else if ( intval( $row['status'] ) !== 0 )
    $_SESSION['message'] = el_status_message( intval( $row['status'] ), 'delete', (string) ( $row['dependents'] ?? '' ) );

  header("Location: $_SERVER[PHP_SELF]");
}

// Function to update the current record
function do_update($link)
{
  $labID       = intval( $_POST['labID'] ?? 0 );
  $name        = addslashes(htmlentities($_POST['name'] ?? '', ENT_COMPAT | ENT_HTML401));
  $contact     = addslashes(htmlentities($_POST['contact'] ?? '', ENT_COMPAT | ENT_HTML401));

  // A NULL room leaves the room as it is; this page does not edit it
  $row = el_call( $link, 'CALL lab_update( ?, ?, ?, ?, ? )', 'sisss',
                  [ el_actor_token(), $labID, $name, $contact, null ] );
  if ( $row === null )
    $_SESSION['message'] = el_status_message( -1, 'update' );
  else if ( intval( $row['status'] ) !== 0 )
    $_SESSION['message'] = el_status_message( intval( $row['status'] ), 'update' );

  header("Location: $_SERVER[PHP_SELF]?ID=$labID");
  exit();
}

// Function to create a new record
function do_create($link)
{
  $guid = uuid();

  $name        = addslashes(htmlentities($_POST['name'] ?? '', ENT_COMPAT | ENT_HTML401));
  $contact     = addslashes(htmlentities($_POST['contact'] ?? '', ENT_COMPAT | ENT_HTML401));

  $row = el_call( $link, 'CALL lab_create( ?, ?, ?, ?, ? )', 'sssss',
                  [ el_actor_token(), $guid, $name, $contact, null ] );
  $new = 0;
  if ( $row === null )
    $_SESSION['message'] = el_status_message( -1, 'create' );
  else if ( intval( $row['status'] ) !== 0 )
    $_SESSION['message'] = el_status_message( intval( $row['status'] ), 'create' );
  else
    $new = intval( $row['labID'] );

  $redirect = ( $new > 0 ) ? "?ID=$new" : "";
  header("Location: {$_SERVER['PHP_SELF']}$redirect");
}

// Function to display and navigate records
function display_record($link)
{
  // Find a record to display
  $labID = get_id($link);
  if ($labID === false)
    return;

  // Anything other than a number here is a security risk
  if (!(is_numeric($labID)))
    return;
  $labID = intval($labID);
  // language=MariaDB
  $query  = "SELECT name, building AS contact " .
            "FROM lab " .
            "WHERE labID = ? ";

  // Prepared statement
  if ($stmt = mysqli_prepare($link, $query)) {
   $stmt->bind_param('i', $labID);
   $stmt->execute();
   $stmt->store_result();
   $num_of_rows = $stmt->num_rows;
   $stmt->bind_result($name, $contact);
   $stmt->fetch();

   $stmt->free_result();
   $stmt->close();
  }

  /* This code was replace by the prepared statement above
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));

  $row    = mysqli_fetch_array($result, MYSQLI_ASSOC);

  // Create local variables; make sure IE displays empty cells properly
  foreach ($row as $key => $value)
  {
    $$key = (empty($value)) ? "&nbsp;" : html_entity_decode( stripslashes( nl2br($value) ) );
  }
  */

  // Populate a list box to allow user to jump to another record
  $nav_listbox =  "<select name='nav_box' id='nav_box' " .
                  "        class='onchange-get-lab' >" .
                  "  <option value='null'>None selected...</option>\n";
  $query  = "SELECT labID, name FROM lab ORDER BY name";
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));
  while (list($t_id, $t_name) = mysqli_fetch_array($result))
  {
    $selected = ($labID == $t_id) ? " selected='selected'" : "";
    $t_id   = intval($t_id);
    $t_name = el_h( el_decode( $t_name ) );
    $nav_listbox .= "  <option$selected value='$t_id'>$t_name</option>\n";
  }
  $nav_listbox .= "</select>\n";
  $name    = el_h( el_decode( $name ) );
  $contact = el_h( el_decode( $contact ) );

$record_name = htmlspecialchars( html_entity_decode( stripslashes( (string) $name ), ENT_COMPAT | ENT_HTML401, 'UTF-8' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method='post'>
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>$record_name</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'>Jump to: $nav_listbox
                          <input type='submit' name='prior' value='&lt;' />
                          <input type='submit' name='next' value='&gt;' />
                          <input type='submit' name='new' value='New' />
                          <input type='submit' name='edit' value='Edit' />
                          <input type='submit' name='delete' value='Delete' />
                          <input type='hidden' name='labID' value='$labID' />
          </td></tr>
    </tfoot>
    <tbody>
      <tr><th>Facility Name:</th>
          <td>$name</td></tr>
      <tr><th>Contact Information:</th>
          <td>$contact</td></tr>
    </tbody>
  </table>
  </form>

HTML;
}

// Function to figure out which record to display
function get_id($link)
{
  // See if we are being directed to a particular record
  if (isset($_GET['ID']))
    return( $_GET['ID'] );

  // We don't know which record, so just find the first one
  $query  = "SELECT labID FROM lab " .
            "ORDER BY name " .
            "LIMIT 1 ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  if (mysqli_num_rows($result) == 1)
  {
    list($labID) = mysqli_fetch_array($result);
    return( $labID );
  }

  // If we're here, there aren't any records
echo<<<HTML
  <form action='{$_SERVER['PHP_SELF']}' method='post'>
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>Edit Labs</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='new' value='New' />
          </td></tr>
    </tfoot>
    <tbody>
      <tr><th>Status:</th>
          <td>There are no records to display</td></tr>
    </tbody>
  </table>
  </form>

HTML;

  return( false );
}

// Function to edit a record
function edit_record($link)
{
  // Get the record we need to edit
  if ( isset( $_POST['edit'] ) )
    $labID = $_POST['labID'];

  else if ( isset( $_GET['edit'] ) )
    $labID = $_GET['edit'];

  else
  {
    // How did we get here?
    echo "<p>There was a problem with the edit request.</p>\n";
    return;
  }
  // language=MariaDB
  $query  = "SELECT name, building AS contact " .
            "FROM lab " .
            "WHERE labID = ? ";
  $stmt = $link->prepare( $query );
  $stmt->bind_param( 'i', $labID );
  $stmt->execute()
          or die( "Query failed : $query<br />\n" . $stmt->error );
  $result = $stmt->get_result()
          or die( "Query failed : $query<br />\n" . $stmt->error );

  $row = mysqli_fetch_array($result);
  $result->close();
  $stmt->close();


  $name    = el_h( el_decode( $row['name'] ) );
  $contact = el_h( el_decode( $row['contact'] ) );
  $labID   = intval( $labID );

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method="post">
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='8'>Edit Labs</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='update' value='Update' />
                          <input type='hidden' name='labID' value='$labID' />
                          <input type='reset' /></td></tr>
    </tfoot>
    <tbody>


    <tr><th>Facility Name:</th>
        <td><input type='text' name='name' size='40'
                   maxlength='255' value='$name' /></td></tr>
    <tr><th>Contact Information:</th>
        <td><textarea name='contact' rows='6' cols='65'
                      wrap='virtual'>$contact</textarea></td></tr>

    </tbody>
  </table>
  </form>

HTML;
}

// Function to create a new record
function do_new($link)
{

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method="post">
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='8'>Edit Labs</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='create' value='Create' />
                          <input type='reset' /></td></tr>
    </tfoot>
    <tbody>


    <tr><th>Name:</th>
        <td><input type='text' name='name' size='40'
                   maxlength='256' /></td></tr>
    <tr><th>Contact Information:</th>
        <td><textarea name='contact' rows='6' cols='65'
                      wrap='virtual'></textarea></td></tr>


    </tbody>
  </table>
  </form>

HTML;
}

?>

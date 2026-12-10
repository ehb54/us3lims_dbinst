<?php
/*
 * edit_users_actions.php
 *
 * All action and helper functions for edit_users.php.
 *
 * Extracted into a separate file so that the dispatch layer, HTML output,
 * and session-guard exit() in edit_users.php are kept separate from the
 * business logic.  Production behavior is unchanged: edit_users.php includes
 * this file and calls the same functions as before.
 */

require_once __DIR__ . '/lib/account_roles.php';

// ---------------------------------------------------------------------------
// Repost on validation failure
// ---------------------------------------------------------------------------

/**
 * Stash this request's $_POST so the redirect that a validation failure
 * sends the browser to can redisplay the form with what was actually
 * typed, instead of the blank/stale defaults edit_record()/do_new() would
 * otherwise show. 'type' tells edit_users.php's dispatcher which form to
 * route back into.
 */
function _eu_stash_repost( $type, array $post )
{
  $_SESSION[ 'edit_users_repost' ] = array( 'type' => $type, 'post' => $post );
}

/**
 * One field's value from a stashed repost, HTML-escaped for use in a
 * value='...' attribute the same way the rest of this file's form markup
 * is built. $override is the 'post' array from _eu_stash_repost(), or null
 * when there is nothing to restore (the normal, non-error case).
 */
function eu_restored_value( $override, $key, $default = '' )
{
  if ( $override === null || ! array_key_exists( $key, $override ) ) {
    return $default;
  }
  return htmlentities( trim( (string) $override[ $key ] ), ENT_QUOTES );
}

// ---------------------------------------------------------------------------
// Redirect-and-exit wrapper
// ---------------------------------------------------------------------------

/**
 * Send an HTTP redirect and terminate execution.
 * Replaces every inline header()/exit() pair inside action functions.
 */
function _eu_redirect_and_exit( $url )
{
  header( "Location: $url" );
  exit();
}

// ---------------------------------------------------------------------------
// Audit helpers
// ---------------------------------------------------------------------------

// Fields that must never appear in audit JSON columns.
// Covers passwords, hashes, tokens, and system-managed timestamps.
define( 'AUDIT_EXCLUDED_FIELDS', [
  'password',
  'passwd',
  'pwd',
  'hash',
  'token',
  'reset_token',
  'session',
  'lastLogin',
  'personGUID',
] );

// Returns an array with the three changed-by identity fields sourced from the
// current session.  Uses loginID (never changes in delegation) rather than id.
function audit_actor_snapshot()
{
  return [
    'personID' => isset( $_SESSION['loginID'] ) ? intval( $_SESSION['loginID'] ) : null,
    'email'    => $_SESSION['email']     ?? null,
    'name'     => isset( $_SESSION['firstname'], $_SESSION['lastname'] )
                  ? trim( $_SESSION['firstname'] . ' ' . $_SESSION['lastname'] )
                  : null,
  ];
}

// Removes excluded fields from an associative array before it is written to
// an audit column.  Returns the filtered array, or null if the input is null.
function audit_filter_values( $values )
{
  if ( $values === null ) return null;
  return array_diff_key( $values, array_flip( AUDIT_EXCLUDED_FIELDS ) );
}

// Computes a diff between two associative arrays representing the same row.
// Returns [ 'old' => [...], 'new' => [...] ] containing only keys whose
// values differ.  Excluded fields are stripped before comparison.
// Returns null for both sides if no auditable fields changed.
function audit_diff( $old_row, $new_row )
{
  $old_row = audit_filter_values( $old_row );
  $new_row = audit_filter_values( $new_row );

  $old_diff = [];
  $new_diff = [];

  $all_keys = array_unique( array_merge( array_keys( $old_row ), array_keys( $new_row ) ) );
  foreach ( $all_keys as $key )
  {
    $old_val = $old_row[ $key ] ?? null;
    $new_val = $new_row[ $key ] ?? null;
    // Cast to string for comparison so '1' and 1 are treated as equal.
    if ( (string) $old_val !== (string) $new_val )
    {
      $old_diff[ $key ] = $old_val;
      $new_diff[ $key ] = $new_val;
    }
  }

  if ( empty( $old_diff ) && empty( $new_diff ) ) return null;

  return [ 'old' => $old_diff, 'new' => $new_diff ];
}

// Makes sure people_audit has its created_at_utc column, adding it on a host the upgrade has not
// reached yet. Called before a save's transaction: ALTER TABLE commits implicitly, so inside one
// it would commit the user change before the audit row is written. False when the column is
// missing and this account cannot add it; the save is then refused rather than written unflagged.
function ensure_audit_flag_column( $link )
{
  try
  {
    $res = mysqli_query( $link, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
                              . " AND TABLE_NAME = 'people_audit' AND COLUMN_NAME = 'created_at_utc'" );
    if ( $res && (int) mysqli_fetch_row( $res )[ 0 ] > 0 )
      return true;
    return (bool) mysqli_query( $link, "ALTER TABLE people_audit ADD COLUMN IF NOT EXISTS created_at_utc TINYINT(1) NOT NULL DEFAULT 0" );
  }
  catch ( mysqli_sql_exception $e )
  {
    error_log( 'people_audit created_at_utc column: ' . $e->getMessage() );
    return false;
  }
}

// Refuses the save when ensure_audit_flag_column() could not provide the column.
// $repost_type ('update' or 'create') keeps the form the admin typed for the redisplay.
function _eu_refuse_without_audit_column( $repost_type = null )
{
  if ( $repost_type !== null )
    _eu_stash_repost( $repost_type, $_POST );
  $_SESSION['message'] = 'The change was not saved: the people_audit table lacks its created_at_utc column and'
                       . ' this account cannot add it. Ask the administrator to run uslims_upgrade.php --apply.';
  _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
}

// Inserts one row into people_audit.
//
// Parameters:
//   $link       -- the mysqli connection
//   $personID   -- the people.personID that was created/updated/deleted
//   $user_email -- email snapshot of the user at the time of the action
//   $user_name  -- name snapshot of the user at the time of the action
//   $action     -- one of the people_audit action enum values
//   $old_values -- associative array or null; will be filtered and JSON-encoded
//   $new_values -- associative array or null; will be filtered and JSON-encoded
//   $notes      -- optional VARCHAR(255) string, or null
//
// Does not throw.  Logs any error to the PHP error log and returns false on
// failure so that the caller can decide whether to propagate the error.
// When called inside a transaction the caller is responsible for rolling back
// if a false return value must abort the operation.
function write_audit_row( $link, $personID, $user_email, $user_name, $action, $old_values, $new_values, $notes = null )
{
  $actor = audit_actor_snapshot();

  $old_json = ( $old_values !== null ) ? json_encode( audit_filter_values( $old_values ) ) : null;
  $new_json = ( $new_values !== null ) ? json_encode( audit_filter_values( $new_values ) ) : null;

  // created_at is written explicitly as UTC_TIMESTAMP(), not left to the
  // column's own DEFAULT CURRENT_TIMESTAMP: CURRENT_TIMESTAMP is the
  // session's time zone, which on a host whose MySQL session is not UTC
  // records audit events under local time while every other timestamp this
  // table is read against (view_people_audit.php's filters and display) is
  // documented and labeled as UTC. Unconditional, not gated on whether
  // this instance's migration boundary has been recorded yet: a
  // newinst-created instance never gets a boundary row at all, so gating
  // on one would leave every row a fresh instance writes in local time.
  //
  // created_at_utc = 1 is dbutils' own per-row signal (utility.php's
  // ensure_people_audit_utc_flag_column()/migrate_people_audit_created_at_
  // to_utc()) that this row is already correct and must never be shifted
  // by the local-time-to-UTC migration -- set here, at the moment of
  // writing, rather than inferred later from timing or an auditID
  // snapshot, which is exactly what let a row written in the gap between
  // this code going live and uslims_upgrade.php actually completing get
  // wrongly reconverted. The caller ensures the column before its
  // transaction (ensure_audit_flag_column()).

  $sql = "INSERT INTO people_audit
            ( personID,  user_email,  user_name,  changed_by_personID,  changed_by_email,  changed_by_name,  action,  old_values,  new_values,  notes,  created_at,      created_at_utc )
          VALUES
            ( ?,         ?,           ?,          ?,                    ?,                 ?,                ?,       ?,           ?,           ?,      UTC_TIMESTAMP(), 1 )";

  $stmt = $link->prepare( $sql );
  if ( !$stmt )
  {
    error_log( 'people_audit prepare failed: ' . $link->error );
    return false;
  }

  $stmt->bind_param(
    'ississssss',
    $personID,
    $user_email,
    $user_name,
    $actor['personID'],
    $actor['email'],
    $actor['name'],
    $action,
    $old_json,
    $new_json,
    $notes
  );

  $ok = $stmt->execute();
  if ( !$ok )
    error_log( 'people_audit insert failed: ' . $stmt->error );

  $stmt->close();
  return $ok;
}

// Loads instrument permissions for a given personID from the permits table.
// Returns a deterministic sorted colon-delimited string of instrumentIDs,
// e.g. '1:3:7'.  Returns an empty string if no permits exist.
// Must be called inside an open transaction when used for audit snapshots.
function audit_load_instrument_permissions( $link, $personID )
{
  $stmt = $link->prepare( "SELECT DISTINCT instrumentID FROM permits WHERE personID = ? ORDER BY instrumentID ASC" );
  if ( !$stmt )
  {
    error_log( 'audit_load_instrument_permissions prepare failed: ' . $link->error );
    return '';
  }
  $stmt->bind_param( 'i', $personID );
  $stmt->execute();
  $result = $stmt->get_result();
  $ids    = [];
  while ( $row = $result->fetch_row() )
    $ids[] = $row[0];
  $result->close();
  $stmt->close();
  return implode( ':', $ids );
}

// ---------------------------------------------------------------------------
// Authorization helpers
// ---------------------------------------------------------------------------

// Returns true if the actor (by userlevel) may manage the target (by userlevel).
// userlevel 5: any account. userlevel 4: levels 0-5. userlevel 0: levels 0-3.
// All other actors: denied (they should not be on this page at all).
function can_manage_userlevel( $actor_level, $target_level )
{
  return account_may_manage( $actor_level, $target_level );
}

// The signed-in person, who never changes while working on behalf of another.
function eu_actor_id()
{
  return intval( $_SESSION['loginID'] ?? ( $_SESSION['id'] ?? 0 ) );
}

// Loads userlevel for a given personID from the database.
// Returns the userlevel as an integer, or false if the record does not exist.
// Fails closed: returns false on any error or missing record.
function get_target_userlevel( $link, $personID )
{
  $personID = intval( $personID );
  $query    = "SELECT userlevel FROM people WHERE personID = ? LIMIT 1";
  $stmt     = $link->prepare( $query );
  if ( !$stmt ) return false;
  $stmt->bind_param( 'i', $personID );
  $stmt->execute();
  $result = $stmt->get_result();
  if ( !$result || $result->num_rows < 1 ) {
    $stmt->close();
    return false;
  }
  $row = $result->fetch_assoc();
  $stmt->close();
  return intval( $row['userlevel'] );
}

// ---------------------------------------------------------------------------
// Navigation
// ---------------------------------------------------------------------------

// Function to redirect to prior record
function do_prior($link)
{
  $personID = $_POST['personID'];

  $querywhere = "";
  if ( $_SESSION['userlevel'] == 0 ) {
      $querywhere = "WHERE userlevel <= 3 ";
  }

  $query  = "SELECT personID FROM people $querywhere" .
            "ORDER BY lname, fname ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  // Find prior record
  list($current) = mysqli_fetch_array($result);
  $prior = null;
  while ($current != NULL && $personID != $current)
  {
    $prior = $current;
    list($current) = mysqli_fetch_array($result);
  }

  $redirect = ($prior == null) ? "" : "?personID=$prior";
  header("Location: {$_SERVER['PHP_SELF']}$redirect");
}

// Function to redirect to next record
function do_next($link)
{
  $personID = $_POST['personID'];

  $querywhere = "";
  if ( $_SESSION['userlevel'] == 0 ) {
      $querywhere = "WHERE userlevel <= 3 ";
  }

  $query  = "SELECT personID FROM people $querywhere" .
            "ORDER BY lname, fname ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  // Find next record
  $current = null;
  while ($personID != $current)
    list($current) = mysqli_fetch_array($result);
  list($next) = mysqli_fetch_array($result);

  $redirect = ($next == null) ? "?personID=$personID" : "?personID=$next";
  header("Location: {$_SERVER['PHP_SELF']}$redirect");
}

// ---------------------------------------------------------------------------
// Delete
// ---------------------------------------------------------------------------

// Function to delete the current record
function do_delete($link)
{
  global $admin_list;      // To protect our admin entries
  global $enable_PAM;

  $personID    = intval( $_POST['personID'] );
  $actor_level = intval( $_SESSION['userlevel'] );

  // Server-side authorization: verify actor may manage this target
  $target_level = get_target_userlevel( $link, $personID );
  if ( $target_level === false || !can_manage_userlevel( $actor_level, $target_level ) ) {
    $_SESSION['message'] = "Not authorized to delete this account.";
    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
    return;
  }

  // Nobody deletes their own account here, and only a host operator deletes a host operator.
  if ( !account_may_change_authority( $actor_level, eu_actor_id(), $personID, $target_level ) ) {
    $_SESSION['message'] = "Not authorized to delete this account.";
    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
    return;
  }

  // Without $admin_list the admin accounts cannot be protected, so refuse.
  if ( empty( $admin_list ) || !is_array( $admin_list ) ) {
    $_SESSION['message'] = "Account deletion is disabled: \$admin_list is not set in global_config.php.";
    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
    return;
  }

  $admins = implode( "','", $admin_list );

  if ( !ensure_audit_flag_column( $link ) )
  {
    _eu_refuse_without_audit_column();
    return;
  }

  $link->begin_transaction();
  account_declare_actor( $link, eu_actor_id() );
  try
  {
    // Fetch full row snapshot for audit inside the transaction so the
    // read and the delete are atomic — no window for another process to
    // change the row between the snapshot and the delete.
    $snap_query = "SELECT lname, fname, organization, address, city, state, zip, country,
                          phone, email, activated, account_enabled, userlevel, advancelevel,
                          clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
                   FROM people
                   WHERE personID = ?
                     AND email NOT IN ( '$admins' )";
    $snap_stmt  = $link->prepare( $snap_query );
    $snap_stmt->bind_param( 'i', $personID );
    if ( !$snap_stmt->execute() )
      throw new RuntimeException( 'Pre-delete snapshot query failed: ' . $snap_stmt->error );
    $snap_result     = $snap_stmt->get_result();
    $delete_snapshot = $snap_result->fetch_assoc();   // null if admin-protected
    $snap_result->close();
    $snap_stmt->close();

    $userNamePAM = $delete_snapshot['userNamePAM'] ?? null;

    $query = "DELETE FROM people " .
             "WHERE personID = ? " .
             "AND email NOT IN ( '$admins' ) ";
    $stmt = $link->prepare( $query );
    $stmt->bind_param( 'i', $personID );
    if ( !$stmt->execute() )
      throw new RuntimeException( 'Delete failed: ' . $stmt->error );
    $affected = $stmt->affected_rows;
    $stmt->close();

    // Only write audit row if the DELETE actually removed a row.
    // affected_rows == 0 means the admin-guard IN clause blocked it.
    if ( $affected > 0 && $delete_snapshot !== null )
    {
      $ok = write_audit_row( $link, $personID,
                              $delete_snapshot['email'] ?? null,
                              trim( ( $delete_snapshot['fname'] ?? '' ) . ' ' . ( $delete_snapshot['lname'] ?? '' ) ) ?: null,
                              'DELETE',
                              $delete_snapshot, null );
      if ( !$ok )
        throw new RuntimeException( 'Audit insert failed for DELETE of personID ' . $personID );
    }

    $link->commit();
    account_release_actor( $link );
  }
  catch ( RuntimeException $e )
  {
    $link->rollback();
    account_release_actor( $link );
    error_log( $e->getMessage() );
    $_SESSION['message'] = 'An error occurred and the account was not deleted. Please try again.';
    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
    return;
  }

  $pam_message = '';
  if ( $enable_PAM && !empty( $userNamePAM ) ) {
    $pam_message = grant_integrity( $userNamePAM, false, 0 );
  }

  $_SESSION['message'] = implode( '<br>', array_filter( [ 'User account was deleted.', $pam_message ] ) );

  _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
}

// ---------------------------------------------------------------------------
// Update
// ---------------------------------------------------------------------------

// Function to update the current record
function do_update($link)
{
  global $enable_PAM;
  global $enable_GMP;
  include __DIR__ . '/get_user_info.php';

  $personID    = intval( $_POST['personID'] );
  $actor_level = intval( $_SESSION['userlevel'] );

  // Server-side authorization: verify actor may manage this target
  $target_level = get_target_userlevel( $link, $personID );
  if ( $target_level === false || !can_manage_userlevel( $actor_level, $target_level ) ) {
    $_SESSION['message'] = "Not authorized to update this account.";
    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
    return;
  }

  $activated       = ( $_POST['activated'] == 'on' ) ? 1 : 0;
  $account_enabled = ( isset( $_POST['account_enabled'] ) && $_POST['account_enabled'] == 'on' ) ? 1 : 0;
  $userlevel       = intval( $_POST['userlevel'] );
  $advancelevel    = $_POST['advancelevel'];

  // Role and status are changed only where the actor has that authority over this account:
  // never one's own, only a host operator's for a host operator, and a role no higher than the
  // actor's grant ceiling (levels 0-3 for an account administrator, 0-4 for a superuser). A request
  // beyond that keeps the stored value, is audited as a rejection, and the rest of the edit goes ahead.
  $escalation_notes = null;
  if ( !account_may_grant( $actor_level, eu_actor_id(), $personID, $target_level, $userlevel ) ) {
    $escalation_notes = 'Submitted role ' . $userlevel . ' rejected for actor level ' . $actor_level
                      . '; kept ' . $target_level . '.';
    $userlevel = $target_level;
  }

  if ( isset( $enable_GMP ) && $enable_GMP ) {
    $gmpReviewerRole = $_POST['gmpReviewerRole'];
  }
  else {
    $gmpReviewerRole = 'NONE';
  }
  if ( $gmpReviewerRole == '' ) {
    $gmpReviewerRole = 'NONE';
  }
  if ( $enable_PAM ) {
      $authenticatePAM = ( isset( $_POST['authenticatePAM'] ) && $_POST['authenticatePAM'] == 'on' ) ? 1 : 0;
      $userNamePAM     = $_POST['userNamePAM'] ?? $_POST['email'];
  }

  // Get cluster information
  global $clusters;
  $userClusterAuth = array();
  foreach ( $clusters as $cluster )
  {
    if ( isset($_POST[$cluster->short_name]) == 'on' )
      $userClusterAuth[] = $cluster->short_name;
  }

  $clusterAuth = implode( ":", $userClusterAuth );

  // Get operator permissions
  $instrumentIDs = array();
  foreach( $_POST as $ndx => $value )
  {
    $exploded = explode( "_", $ndx );
    if ( count( $exploded ) > 1 ) {
      $prefix       = $exploded[ 0 ];
      $instrumentID = $exploded[ 1 ];
      if ( $prefix == 'inst' && $value == 'on' ) {
        $instrumentIDs[] = $instrumentID;
      }
    }
  }

  if ( empty($message) && !ensure_audit_flag_column( $link ) )
  {
    _eu_refuse_without_audit_column( 'update' );
    return;
  }

  if ( empty($message) )
  {
    $link->begin_transaction();
    account_declare_actor( $link, eu_actor_id() );
    try
    {
      // Fetch pre-update snapshot for audit diff inside the transaction so the
      // read and the update are atomic — no window for another process to
      // change the row between the snapshot and the update.
      $pre_stmt = $link->prepare(
        "SELECT lname, fname, organization, address, city, state, zip, country,
                phone, email, activated, account_enabled, userlevel, advancelevel,
                clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
         FROM people WHERE personID = ?"
      );
      $pre_stmt->bind_param( 'i', $personID );
      if ( !$pre_stmt->execute() )
        throw new RuntimeException( 'Pre-update snapshot query failed: ' . $pre_stmt->error );
      $pre_result   = $pre_stmt->get_result();
      $pre_snapshot = $pre_result->fetch_assoc();
      $pre_result->close();
      $pre_stmt->close();

      // Account status follows the same rule as the role: an edit that is not the actor's to make
      // leaves the stored status in place, so an unrelated profile edit never activates, deactivates,
      // enables or disables anyone.
      if ( !account_may_change_authority( $actor_level, eu_actor_id(), $personID, $target_level ) ) {
        if ( $activated != intval( $pre_snapshot['activated'] ) || $account_enabled != intval( $pre_snapshot['account_enabled'] ) )
          $escalation_notes = trim( ( $escalation_notes ?? '' ) . ' Submitted account status rejected for actor level '
                                    . $actor_level . '; kept.' );
        $activated       = intval( $pre_snapshot['activated'] );
        $account_enabled = intval( $pre_snapshot['account_enabled'] );
      }

      // Augment people snapshot with instrument permissions so permit changes
      // are included in the audit diff alongside people field changes.
      $pre_snapshot['instrumentPermissions'] = audit_load_instrument_permissions( $link, $personID );

      // Also capture last_userNamePAM from the snapshot for the PAM grant_integrity call.
      $last_userNamePAM = $pre_snapshot['userNamePAM'] ?? null;
      // language=MariaDB
      $query = "UPDATE people " .
               "SET lname             = ?,   " .
               "fname                 = ?,   " .
               "organization          = ?,   " .
               "address               = ?,   " .
               "city                  = ?,   " .
               "state                 = ?,   " .
               "zip                   = ?,   " .
               "country               = ?,   " .
               "phone                 = ?,   " .
               "email                 = ?,   " .
               "activated             = ?,   " .
               "account_enabled       = ?,   " .
               "userlevel             = ?,   " .
               "advancelevel          = ?,   " .
               "clusterAuthorizations = ?    ";
      $args = [ $lname, $fname, $organization, $address, $city, $state, $zip, $country, $phone, $email,
                $activated, $account_enabled, $userlevel, $advancelevel, $clusterAuth ];
      $arg_types = 'ssssssssssiiiis';
      if ( isset( $enable_GMP ) && $enable_GMP ) {
        $query .= ", gmpReviewerRole = ? ";
        $args[] = $gmpReviewerRole;
        $arg_types .= 's';
      }
      if ( isset( $enable_PAM ) && $enable_PAM ) {
          $query .= ", authenticatePAM = ?, userNamePAM = ? ";
          $args[] = $authenticatePAM;
          $args[] = $userNamePAM;
          $arg_types .= 'is';
      }
      $query .= "WHERE personID = ? ";
      $arg_types .= 'i';
      $args[] = $personID;
      $stmt = $link->prepare( $query );
      $stmt->bind_param( $arg_types, ...$args );
      if ( !$stmt->execute() )
        throw new RuntimeException( 'Update failed: ' . $stmt->error );
      $stmt->close();

      // Now delete operator permissions, because we're going to redo it
      $query  = "DELETE FROM permits " .
                "WHERE personID = ? ";
      $stmt = $link->prepare( $query );
      $stmt->bind_param( 'i', $personID );
      if ( !$stmt->execute() )
        throw new RuntimeException( 'Permits delete failed: ' . $stmt->error );
      $stmt->close();

      $query  = "INSERT INTO permits " .
          "SET instrumentID = ?, " .
          "personID         = ? ";
      $stmt = $link->prepare( $query );

      // Now add the new ones
      foreach ( $instrumentIDs as $instrumentID )
      {
        $stmt->bind_param( 'ii', $instrumentID, $personID );
        if ( !$stmt->execute() )
          throw new RuntimeException( 'Permits insert failed: ' . $stmt->error );
      }
      $stmt->close();

      // Fetch post-update snapshot and compute diff for audit.
      $post_stmt = $link->prepare(
        "SELECT lname, fname, organization, address, city, state, zip, country,
                phone, email, activated, account_enabled, userlevel, advancelevel,
                clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
         FROM people WHERE personID = ?"
      );
      $post_stmt->bind_param( 'i', $personID );
      if ( !$post_stmt->execute() )
        throw new RuntimeException( 'Post-update snapshot query failed: ' . $post_stmt->error );
      $post_result   = $post_stmt->get_result();
      $post_snapshot = $post_result->fetch_assoc();
      $post_result->close();
      $post_stmt->close();

      // Augment post-update snapshot with the now-committed permit state.
      $post_snapshot['instrumentPermissions'] = audit_load_instrument_permissions( $link, $personID );

      // User identity sourced from pre-update snapshot for both audit rows.
      $user_email = $pre_snapshot['email'] ?? null;
      $user_name  = trim( ( $pre_snapshot['fname'] ?? '' ) . ' ' . ( $pre_snapshot['lname'] ?? '' ) ) ?: null;

      // Write escalation audit row first if a clamp occurred.
      if ( $escalation_notes !== null )
      {
        $ok = write_audit_row( $link, $personID, $user_email, $user_name, 'ESCALATION_REJECTED', null, null, $escalation_notes );
        if ( !$ok )
          throw new RuntimeException( 'Audit insert failed for ESCALATION_REJECTED, personID ' . $personID );
      }

      // Write the field-change audit row if anything auditable changed.
      $diff = audit_diff( $pre_snapshot, $post_snapshot );
      if ( $diff !== null )
      {
        // Select action label by priority: account gate > userlevel > generic update.
        if ( array_key_exists( 'account_enabled', $diff['new'] ) )
          $audit_action = $diff['new']['account_enabled'] ? 'ACCOUNT_ENABLE' : 'ACCOUNT_DISABLE';
        elseif ( array_key_exists( 'userlevel', $diff['new'] ) )
          $audit_action = 'USERLEVEL_CHANGE';
        else
          $audit_action = 'UPDATE';

        $ok = write_audit_row( $link, $personID, $user_email, $user_name, $audit_action, $diff['old'], $diff['new'] );
        if ( !$ok )
          throw new RuntimeException( 'Audit insert failed for ' . $audit_action . ', personID ' . $personID );
      }

      $link->commit();
      account_release_actor( $link );
    }
    catch ( RuntimeException $e )
    {
      $link->rollback();
      account_release_actor( $link );
      error_log( $e->getMessage() );
      $_SESSION['message'] = 'An error occurred and the account was not updated. Please try again.';
      _eu_stash_repost( 'update', $_POST );
      _eu_redirect_and_exit( $_SERVER['PHP_SELF'] . "?personID=$personID" );
      return;
    }

    if ( $enable_PAM ) {
      if ( $last_userNamePAM != $userNamePAM ) {
        $msg_old = !empty( $last_userNamePAM ) ? grant_integrity( $last_userNamePAM, false, 0 ) : '';
        $msg_new = grant_integrity( $userNamePAM, $authenticatePAM, $userlevel );
        $_SESSION['message'] = implode( '<br>', array_filter( [ $msg_old, $msg_new ] ) );
      } else {
        $_SESSION['message'] =
            grant_integrity( $userNamePAM, $authenticatePAM, $userlevel )
            ;
      }
    }

    if ( empty( $_SESSION['message'] ) ) {
      $_SESSION['message'] = 'User account settings were updated successfully.';
    }
  }

  else {
    $_SESSION['message'] = "The following errors were noted:<br />" .
                           $message .
                           "Changes were not recorded.";
    _eu_stash_repost( 'update', $_POST );
  }

  _eu_redirect_and_exit( $_SERVER['PHP_SELF'] . "?personID=$personID" );
}

// ---------------------------------------------------------------------------
// Create
// ---------------------------------------------------------------------------

// Function to create a new record
function do_create($link)
{
  global $enable_PAM;
  global $enable_GMP;

  include __DIR__ . '/get_user_info.php';

  $guid = uuid();

  if ( empty($message) )
  {
    $userlevel = 1; // default for new users

    $query = "INSERT INTO people " .
             "SET lname        = ?, " .
             "fname            = ?, " .
             "personGUID       = ?, " .
             "organization     = ?, " .
             "address          = ?, " .
             "city             = ?, " .
             "state            = ?, " .
             "zip              = ?, " .
             "country          = ?, " .
             "phone            = ?, " .
             "email            = ?, " .
             "userlevel        = ?, " .
             "advancelevel     = 0, " .
             "activated        = 1, " .
             "userNamePAM      = ?, " .
             "password         = '__invalid__', " .
             "signup           = NOW()  ";    // account_enabled defaults to 1
    $args = [ $lname, $fname, $guid, $organization, $address, $city, $state, $zip, $country, $phone, $email,
        $userlevel, $userNamePAM ];
    $args_type = 'sssssssssssis';
    if ( isset( $enable_GMP ) && $enable_GMP ) {
      $query .= ", gmpReviewerRole = ? ";
      $args[] = $gmpReviewerRole;
      $args_type .= 's';
    }
    if ( isset( $enable_PAM ) && $enable_PAM ) {
        $query .= ", authenticatePAM = ? ";
        $args[] = $authenticatePAM;
        $args_type .= 'i';
    }
    $stmt = $link->prepare( $query );
    $stmt->bind_param( $args_type, ...$args );

    if ( !ensure_audit_flag_column( $link ) )
    {
      _eu_refuse_without_audit_column( 'create' );
      return;
    }

    $link->begin_transaction();
    account_declare_actor( $link, eu_actor_id() );
    try
    {
      if ( !$stmt->execute() )
        throw new RuntimeException( 'Create failed: ' . $stmt->error );
      $new = $stmt->insert_id;
      $stmt->close();

      // Fetch the newly created row to capture DB-applied defaults in the audit record.
      $snap_stmt = $link->prepare(
        "SELECT lname, fname, organization, address, city, state, zip, country,
                phone, email, activated, account_enabled, userlevel, advancelevel,
                clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
         FROM people WHERE personID = ?"
      );
      $snap_stmt->bind_param( 'i', $new );
      if ( !$snap_stmt->execute() )
        throw new RuntimeException( 'Post-create snapshot query failed: ' . $snap_stmt->error );
      $snap_result     = $snap_stmt->get_result();
      $create_snapshot = $snap_result->fetch_assoc();
      $snap_result->close();
      $snap_stmt->close();

      $ok = write_audit_row( $link, $new,
                              $create_snapshot['email'] ?? null,
                              trim( ( $create_snapshot['fname'] ?? '' ) . ' ' . ( $create_snapshot['lname'] ?? '' ) ) ?: null,
                              'CREATE', null, $create_snapshot );
      if ( !$ok )
        throw new RuntimeException( 'Audit insert failed for CREATE, personID ' . $new );

      $link->commit();
      account_release_actor( $link );
    }
    catch ( RuntimeException $e )
    {
      $link->rollback();
      account_release_actor( $link );
      error_log( $e->getMessage() );
      $_SESSION['message'] = 'An error occurred and the account was not created. Please try again.';
      _eu_stash_repost( 'create', $_POST );
      _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
      return;
    }

    if ( $enable_PAM ) {
      $_SESSION['message'] = grant_integrity( $userNamePAM, $authenticatePAM, $userlevel );
    }

    if ( empty( $_SESSION['message'] ) ) {
      $_SESSION['message'] = 'User account was created successfully.';
    }

    _eu_redirect_and_exit( $_SERVER['PHP_SELF'] . "?personID=$new" );
    return;
  }

  else {
    $_SESSION['message'] = "The following errors were noted:<br />" .
                           $message .
                           "New user was not created!";
    _eu_stash_repost( 'create', $_POST );
  }

  _eu_redirect_and_exit( $_SERVER['PHP_SELF'] );
}

// ---------------------------------------------------------------------------
// Display / navigation
// ---------------------------------------------------------------------------

// Function to display and navigate records
function display_record($link)
{
  global $enable_PAM;
  global $enable_GMP;

  // Find a record to display
  $personID = get_id($link);
  if ($personID === false)
    return;

  $query  = "SELECT lname, fname, organization, " .
            "address, city, state, zip, country, phone, email, " .
            "activated, account_enabled, userlevel, advancelevel, clusterAuthorizations ";
  if ( $enable_GMP ) {
      $query .= ", gmpReviewerRole ";
  }
  if ( $enable_PAM ) {
      $query .= ", authenticatePAM, userNamePAM ";
  }
  $query .= "FROM people WHERE personID = ? ";
  $stmt = $link->prepare( $query );
  $stmt->bind_param( 'i', $personID );
  $stmt->execute()
  or die("Query failed : $query<br />\n" . $stmt->error);
  $result = $stmt->get_result()
  or die("Query failed : $query<br />\n" . $stmt->error);

  $row    = mysqli_fetch_array($result, MYSQLI_ASSOC);

  // Profiles are shown only for accounts the viewer may manage
  if ( !$row || !can_manage_userlevel( $_SESSION['userlevel'], $row['userlevel'] ) )
  {
    $result->close();
    $stmt->close();
    echo "<p class='message'>Not authorized to view this account.</p>\n";
    return;
  }

  foreach ($row as $key => $value)
  {
    $$key = (empty($value)) ? "" : html_entity_decode(stripslashes( $value ), ENT_COMPAT | ENT_HTML401);
  }
  $result->close();
  $stmt->close();

  $userlevel             = $row['userlevel'];    // 0 translates to null
  $userlevel_name        = htmlentities( account_role_name( $userlevel ), ENT_QUOTES );
  $advancelevel          = $row['advancelevel']; // 0 translates to null
  $gmpReviewerRole       = $row['gmpReviewerRole'] ?? 'NONE';
  $authenticatePAM       = $row['authenticatePAM'] ?? 0;
  $userNamePAM           = $row['userNamePAM'] ?? $row['email'];
  $activated             = ( $row['activated'] == 1 ) ? "Activated" : "Not Activated";
  $account_enabled_disp  = ( $row['account_enabled'] == 1 ) ? "Enabled" : "Disabled";
  $clusterAuth           = explode( ":", $row['clusterAuthorizations'] );
  $clusterAuthorizations = implode( ", ", $clusterAuth );

  // Operator permissions
  $query  = "SELECT name " .
            "FROM permits, instrument " .
            "WHERE permits.personID = ? " .
            "AND permits.instrumentID = instrument.instrumentID ";
  $stmt = $link->prepare( $query );
  $stmt->bind_param( 'i', $personID );
  $stmt->execute()
        or die("Query failed : $query<br />\n" . $stmt->error);
  $result = $stmt->get_result()
          or die("Query failed : $query<br />\n" . $stmt->error);

  $instruments = array();
  while ( list( $instName ) = mysqli_fetch_array( $result ) )
    $instruments[] = $instName;
  $instruments_text = implode( ", ", $instruments );
  $result->close();
  $stmt->close();

  // Populate a list box to allow user to jump to another record
  $nav_listbox =  "<select name='nav_box' id='nav_box' " .
                  "class='onchange-get-person' >" .
                  "  <option value='null'>None selected...</option>\n";
  $querywhere = "";
  if ( $_SESSION['userlevel'] == 0 ) {
      $querywhere = "WHERE userlevel <= 3 ";
  }
  $query  = "SELECT personID, lname, fname FROM people $querywhere" .
            "ORDER BY lname, fname ";
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));
  while (list($t_id, $t_last, $t_first) = mysqli_fetch_array($result))
  {
    $t_last   = html_entity_decode( stripslashes($t_last), ENT_COMPAT | ENT_HTML401  );
    $t_first  = html_entity_decode( stripslashes($t_first), ENT_COMPAT | ENT_HTML401 );
    $selected = ($personID == $t_id) ? " selected='selected'" : "";
    $nav_listbox .= "  <option$selected value='$t_id'>$t_last, $t_first</option>\n";
  }
  $nav_listbox .= "</select>\n";

  $extrasGMP =
    $enable_GMP
    ? "<tr><th>GMP Reviewer Role:</th>"
      . "<td>$gmpReviewerRole</td></tr>"
    : ""
    ;

  $extrasPAM =
    $enable_PAM
    ? "<tr><th colspan='2' class='form-section-header'>Authentication</th></tr>"
      . "<tr><th>Authenticate via PAM:</th>"
      . "<td>" . ( $authenticatePAM ? "yes" : "no" ) . "</td></tr>"
      . "<tr><th>User name (PAM):</th>"
      . " <td>$userNamePAM</td></tr>"
    : ""
    ;

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method='post'>
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>Edit Profile</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'>Jump to: $nav_listbox
                          <input type='submit' name='prior' value='&lt;' />
                          <input type='submit' name='next' value='&gt;' />
                          <input type='submit' name='new' value='New' />
                          <input type='submit' name='edit' value='Edit' />
                          <input type='submit' name='delete' value='Delete' />
                          <input type='hidden' name='personID' value='$personID' />
          </td></tr>
    </tfoot>
    <tbody>
      <tr><th colspan='2' class='form-section-header'>Profile Information</th></tr>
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
      <tr><th>Postal Code:</th>
          <td>$zip</td></tr>
      <tr><th>Country:</th>
          <td>$country</td></tr>
      <tr><th>Phone:</th>
          <td>$phone</td></tr>
      <tr><th>Email:</th>
          <td>$email</td></tr>
      <tr><th colspan='2' class='form-section-header'>Account Access</th></tr>
      <tr><th>Registration:</th>
          <td>$activated</td></tr>
      <tr><th>Account status:</th>
          <td>$account_enabled_disp</td></tr>
      <tr><th colspan='2' class='form-section-header'>Authorization</th></tr>
      <tr><th>Role:</th>
          <td>$userlevel_name</td></tr>
      <tr><th>Advance Level:</th>
          <td>$advancelevel</td></tr>
      $extrasGMP
      $extrasPAM
      <tr><th colspan='2' class='form-section-header'>System Access</th></tr>
      <tr><th>Cluster Authorizations:</th>
          <td>$clusterAuthorizations</td></tr>
      <tr><th>Instrument Permissions:</th>
          <td>$instruments_text</td></tr>
    </tbody>
  </table>
  </form>

HTML;
}

// Function to figure out which record to display
function get_id($link)
{
  // See if we are being directed to a particular record
  if (isset($_GET['personID']))
  {
    $personID = $_GET['personID'];
    settype( $personID, 'int' );       // Removes any remaining characters in URL
    return( $personID );
  }

  // We don't know which record, so just find the first one this person may manage
  $querywhere = ( intval( $_SESSION['userlevel'] ?? 0 ) == 0 ) ? "WHERE userlevel BETWEEN 0 AND 3 " : "";
  $query  = "SELECT personID FROM people $querywhere" .
            "ORDER BY lname, fname " .
            "LIMIT 1 ";
  $result = mysqli_query($link, $query)
      or die("Query failed : $query<br />\n" . mysqli_error($link));

  if (mysqli_num_rows($result) == 1)
  {
    list($personID) = mysqli_fetch_array($result);
    return( $personID );
  }

  // If we're here, there aren't any records
echo<<<HTML
  <form action='{$_SERVER['PHP_SELF']}' method='post'>
  <table cellspacing='0' cellpadding='0' class='style1'>
    <thead>
      <tr><th colspan='2'>Edit Profile</th></tr>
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

// ---------------------------------------------------------------------------
// Edit form
// ---------------------------------------------------------------------------

// Function to edit a record
function edit_record($link, $override = null)
{
  global $enable_GMP;
  global $enable_PAM;

  // Get the record we need to edit. $override (a failed update's own
  // $_POST, stashed by _eu_stash_repost()) still names the record by its
  // own personID, same as a normal edit request would.
  $personID = $override['personID'] ?? $_POST['personID'];

  $query  = "SELECT lname, fname, organization, " .
      "address, city, state, zip, country, phone, email, " .
      "activated, account_enabled, userlevel, advancelevel, clusterAuthorizations ";
  if ( $enable_GMP ) {
      $query .= ", gmpReviewerRole ";
  }
  if ( $enable_PAM ) {
      $query .= ", authenticatePAM, userNamePAM ";
  }
  $query .= "FROM people WHERE personID = ? ";
  $stmt = $link->prepare( $query );
  $stmt->bind_param( 'i', $personID );

  $stmt->execute()
          or die("Query failed : $query<br />\n" . $stmt->error);
  $result = $stmt->get_result()
          or die("Query failed : $query<br />\n" . $stmt->error);

  $row = mysqli_fetch_array($result);

  if ( !$row || !can_manage_userlevel( $_SESSION['userlevel'], $row['userlevel'] ) )
  {
    $result->close();
    $stmt->close();
    echo "<p class='message'>Not authorized to edit this account.</p>\n";
    return;
  }

  $lname           = html_entity_decode(stripslashes($row['lname']), ENT_COMPAT | ENT_HTML401);
  $fname           = html_entity_decode(stripslashes($row['fname']), ENT_COMPAT | ENT_HTML401);
  $organization    = html_entity_decode(stripslashes($row['organization']), ENT_COMPAT | ENT_HTML401);
  $address         = html_entity_decode(stripslashes($row['address']), ENT_COMPAT | ENT_HTML401);
  $city            = html_entity_decode(stripslashes($row['city']), ENT_COMPAT | ENT_HTML401);
  $state           = html_entity_decode(stripslashes($row['state']), ENT_COMPAT | ENT_HTML401);
  $zip             = html_entity_decode(stripslashes($row['zip']), ENT_COMPAT | ENT_HTML401);
  $country         = html_entity_decode(stripslashes($row['country']), ENT_COMPAT | ENT_HTML401);
  $phone           =                                 $row['phone'];
  $email           =                    stripslashes($row['email']);
  $userlevel       =                                 $row['userlevel'];
  $advancelevel    =                                 $row['advancelevel'];
  $clusterAuth     =                                 $row['clusterAuthorizations'];

  $gmpReviewerRole =                                 $row['gmpReviewerRole'] ?? 'NONE';
  $authenticatePAM =                                 $row['authenticatePAM'] ?? 0;
  $userNamePAM     =                                 $row['userNamePAM'] ?? $email;
  $result->close();
  $stmt->close();

  // A validation failure on the last attempt to save this record: show what
  // was actually typed, not the database's still-unchanged values, so the
  // only thing the user has to fix is whatever the error message named.
  global $clusters;
  if ( $override !== null )
  {
    $lname           = eu_restored_value( $override, 'lname', $lname );
    $fname           = eu_restored_value( $override, 'fname', $fname );
    $organization    = eu_restored_value( $override, 'organization', $organization );
    $address         = eu_restored_value( $override, 'address', $address );
    $city            = eu_restored_value( $override, 'city', $city );
    $state           = eu_restored_value( $override, 'state', $state );
    $zip             = eu_restored_value( $override, 'zip', $zip );
    $country         = eu_restored_value( $override, 'country', $country );
    $phone           = eu_restored_value( $override, 'phone', $phone );
    $email           = eu_restored_value( $override, 'email', $email );
    $userlevel       = isset( $override['userlevel'] ) ? intval( $override['userlevel'] ) : $userlevel;
    $advancelevel    = $override['advancelevel'] ?? $advancelevel;
    $row['activated']       = ( isset( $override['activated'] ) && $override['activated'] == 'on' ) ? 1 : 0;
    $row['account_enabled'] = ( isset( $override['account_enabled'] ) && $override['account_enabled'] == 'on' ) ? 1 : 0;

    if ( $enable_GMP ) {
      $gmpReviewerRole = $override['gmpReviewerRole'] ?? $gmpReviewerRole;
    }
    if ( $enable_PAM ) {
      $authenticatePAM = ( isset( $override['authenticatePAM'] ) && $override['authenticatePAM'] == 'on' ) ? 1 : 0;
      $userNamePAM     = eu_restored_value( $override, 'userNamePAM', $userNamePAM );
    }

    // Same checkbox names do_update() itself reads -- rebuild the colon-
    // delimited list from what was actually posted, not what is still
    // saved in the database.
    $checked_clusters = array();
    foreach ( $clusters as $cluster ) {
      if ( isset( $override[ $cluster->short_name ] ) && $override[ $cluster->short_name ] == 'on' ) {
        $checked_clusters[] = $cluster->short_name;
      }
    }
    $clusterAuth = implode( ':', $checked_clusters );
  }

  // Create dropdowns
  $userlevel_text    = account_role_select( $userlevel, $_SESSION['userlevel'], eu_actor_id(), $personID );
  $advancelevel_text = advancelevel_select( $advancelevel );
  $activated_chk     = ( $row['activated'] == 1 )        ? " checked='checked'" : "";
  $acct_enabled_chk  = ( $row['account_enabled'] == 1 )  ? " checked='checked'" : "";
  $activated_text    = "<label><input type='checkbox' name='activated'$activated_chk /> Activated</label>";
  $acct_enabled_text = "<label><input type='checkbox' name='account_enabled'$acct_enabled_chk /> Enabled</label>";

  // Figure out checks for cluster authorizations
  foreach ( $clusters as $cluster )
  {
    $checked_cluster  = "checked_$cluster->short_name";
    $$checked_cluster = ( strpos($clusterAuth, $cluster->short_name) === false ) ? "" : "checked='checked'";
  }

  $cluster_table = "<table cellspacing='0' cellpadding='5' class='noborder'>\n";
  foreach ( $clusters as $cluster )
  {
    $checked_cluster  = "checked_$cluster->short_name";
    $cluster_table   .= "  <tr><td>$cluster->short_name:</td>\n" .
                        "      <td><input type='checkbox' " .
                        "name='$cluster->short_name' {$$checked_cluster} /></td>\n" .
                        "  </tr>\n";
  }
  $cluster_table .= "</table>\n";

  // A list of all the instruments
  $query  = "SELECT instrumentID, name " .
            "FROM instrument ";
  $result = mysqli_query($link, $query)
            or die("Query failed : $query<br />\n" . mysqli_error($link));
  $instruments = array();
  while ( list( $instrumentID, $instName ) = mysqli_fetch_array( $result ) )
    $instruments[ $instrumentID ] = $instName;

  // A list of current user operator permissions
  $query  = "SELECT instrumentID " .
            "FROM permits " .
            "WHERE personID = ? " ;
  $stmt = $link->prepare( $query );
  $stmt->bind_param( 'i', $personID );
  $stmt->execute()
        or die( "Query failed : $query<br />\n" . $stmt->error );
  $result = $stmt->get_result()
          or die( "Query failed : $query<br />\n" . $stmt->error );

  $instrAuth = array();
  while ( list( $instrumentID ) = mysqli_fetch_array( $result ) )
    $instrAuth[] = $instrumentID;
  $stmt->close();
  $result->close();
  $instrAuth_text = implode( ":", $instrAuth );

  // Same as the cluster checkboxes above: on a repost, what was actually
  // posted (do_update() reads these as 'inst_<id>') wins over what the
  // database still has on file.
  if ( $override !== null )
  {
    $checked_instruments = array();
    foreach ( $instruments as $instrumentID => $instName ) {
      if ( isset( $override[ "inst_$instrumentID" ] ) && $override[ "inst_$instrumentID" ] == 'on' ) {
        $checked_instruments[] = $instrumentID;
      }
    }
    $instrAuth_text = implode( ":", $checked_instruments );
  }

  foreach ( $instruments as $instrumentID => $instName )
  {
    $checked_instr  = "checked_$instrumentID";
    $instrID        = "$instrumentID";   // as a string
    $$checked_instr = ( strpos( $instrAuth_text, $instrID ) === false ) ? "" : "checked='checked'";
  }

  $instrument_table = "<table cellspacing='0' cellpadding='5' class='noborder'>\n";
  foreach ( $instruments as $instrumentID => $instName )
  {
    $checked_instrument  = "checked_$instrumentID";
    $instrument_table   .= "  <tr><td>$instName:</td>\n" .
                           "      <td><input type='checkbox' name='inst_$instrumentID' {$$checked_instrument} /></td>\n" .
                           "  </tr>\n";
  }
  $instrument_table .= "</table>\n";

  $authenticatePAM_text =
     "<input type='checkbox' name='authenticatePAM'"
     . ( $authenticatePAM ? " checked" : "" )
     . ">"
     ;

  $extrasGMP =
    $enable_GMP
    ? "<tr><th>GMP Reviewer Role:</th>"
      . "<td>"
      . "<select name='gmpReviewerRole'>"
      . "<option value='NONE'" . ( $gmpReviewerRole == "NONE" ? " selected" : "" ) . ">None</option>"
      . "<option value='REVIEWER'" . ( $gmpReviewerRole == "REVIEWER" ? " selected" : "" ) . ">Reviewer</option>"
      . "<option value='APPROVER'" . ( $gmpReviewerRole == "APPROVER" ? " selected" : "" ) . ">Approver</option>"
      . "</select>"
      . "</td>"
      . "</tr>"
    : ""
    ;

  $extrasPAM =
    $enable_PAM
    ? "<tr><th colspan='2' class='form-section-header'>Authentication</th></tr>"
      . "<tr><th>Authenticate via PAM:</th>"
      .  "<td>$authenticatePAM_text</td></tr>"
      .  "<tr><th>User name (PAM):</th>"
      // Not marked required: get_user_info.php only enforces this when
      // "Authenticate via PAM" above is checked -- otherwise it silently
      // falls back to the email address, by design.
      .  "<td><input type='text' name='userNamePAM' size='40'"
      .  "          maxlength='64' value='$userNamePAM' /></td></tr>"
    : ""
    ;

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method="post"
        class='onsubmit-return-validate-this' >
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>Edit Profile</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='update' value='Update' />
                          <input type='hidden' name='personID' value='$personID' />
                          <input type='reset' /></td></tr>
    </tfoot>
    <tbody>

    <tr><th colspan='2' class='form-section-header'>Profile Information</th></tr>
    <tr><td colspan='2' class='required-note'>* required</td></tr>
    <tr><th>First Name: *</th>
        <td><input type='text' name='fname' size='40'
                   maxlength='64' value='$fname' required /></td></tr>
    <tr><th>Last Name: *</th>
        <td><input type='text' name='lname' size='40'
                   maxlength='64' value='$lname' required /></td></tr>
    <tr><th>Organization: *</th>
        <td><input type='text' name='organization' size='40'
                   maxlength='128' value='$organization' required /></td></tr>
    <tr><th>Address: *</th>
        <td><input type='text' name='address' size='40'
                   maxlength='128' value='$address' required /></td></tr>
    <tr><th>City: *</th>
        <td><input type='text' name='city' size='40'
                   maxlength='64' value='$city' required /></td></tr>
    <tr><th>State (Province): *</th>
        <td><input type='text' name='state' size='40'
                   maxlength='64' value='$state' required /></td></tr>
    <tr><th>Postal Code: *</th>
        <td><input type='text' name='zip' size='40'
                   maxlength='16' value='$zip' required /></td></tr>
    <tr><th>Country: *</th>
        <td><input type='text' name='country' size='40'
                   maxlength='64' value='$country' required /></td></tr>
    <tr><th>Phone: *</th>
        <td><input type='text' name='phone' size='40'
                   maxlength='64' value='$phone' required /></td></tr>
    <tr><th>Email: *</th>
        <td><input type='text' name='email' size='40'
                   maxlength='64' value='$email' required /></td></tr>

    <tr><th colspan='2' class='form-section-header'>Account Access</th></tr>
    <tr><th>Registration:</th>
        <td>$activated_text</td></tr>
    <tr><th>Account status:</th>
        <td>$acct_enabled_text</td></tr>

    <tr><th colspan='2' class='form-section-header'>Authorization</th></tr>
    <tr><th>Role:</th>
        <td>$userlevel_text</td></tr>
    <tr><th>Advance Level:</th>
        <td>$advancelevel_text</td></tr>
    $extrasGMP
    $extrasPAM

    <tr><th colspan='2' class='form-section-header'>System Access</th></tr>
    <tr><th>Cluster Authorizations:</th>
        <td>$cluster_table</td></tr>
    <tr><th>Instrument Permissions:</th>
        <td>$instrument_table</td></tr>

    </tbody>
  </table>
  </form>

HTML;
}

// Function to create a new record
function do_new($link, $override = null)
{
   global $enable_GMP;
   global $enable_PAM;

   // A validation failure on the last attempt to create this record: show
   // what was actually typed, same as edit_record() does for an update.
   $fname           = eu_restored_value( $override, 'fname' );
   $lname           = eu_restored_value( $override, 'lname' );
   $organization    = eu_restored_value( $override, 'organization' );
   $address         = eu_restored_value( $override, 'address' );
   $city            = eu_restored_value( $override, 'city' );
   $state           = eu_restored_value( $override, 'state' );
   $zip             = eu_restored_value( $override, 'zip' );
   $country         = eu_restored_value( $override, 'country' );
   $phone           = eu_restored_value( $override, 'phone' );
   $email           = eu_restored_value( $override, 'email' );
   $gmpReviewerRole = $override['gmpReviewerRole'] ?? 'NONE';
   // Checked by default on a fresh form, same as before; a repost reflects
   // whatever was actually submitted instead.
   $authenticatePAM_checked = ( $override === null || ( isset( $override['authenticatePAM'] ) && $override['authenticatePAM'] == 'on' ) )
                            ? ' checked' : '';
   $userNamePAM     = eu_restored_value( $override, 'userNamePAM' );

   $extrasGMP =
    $enable_GMP
    ? "<tr><th>GMP Reviewer Role:</th>"
      . "<td>"
      . "<select name='gmpReviewerRole'>"
      . "<option value='NONE'"     . ( $gmpReviewerRole == 'NONE'     ? ' selected' : '' ) . ">None</option>"
      . "<option value='REVIEWER'" . ( $gmpReviewerRole == 'REVIEWER' ? ' selected' : '' ) . ">Reviewer</option>"
      . "<option value='APPROVER'" . ( $gmpReviewerRole == 'APPROVER' ? ' selected' : '' ) . ">Approver</option>"
      . "</select>"
      . "</td>"
      . "</tr>"
    : ""
    ;

   $extrasPAM =
    $enable_PAM
    ? "<tr><th>Authenticate via PAM:</th>"
      . "<td><input type='checkbox' name='authenticatePAM'$authenticatePAM_checked>"
      . "</td></tr>"
      // Not marked required: left blank with "Authenticate via PAM"
      // unchecked, get_user_info.php falls back to the email address.
      . "<tr><th>User name (PAM):</th>"
      . "<td><input type='text' name='userNamePAM' size='40'"
      . "               maxlength='64' value='$userNamePAM'></td></tr>"
    : ""
    ;

echo<<<HTML
  <form action="{$_SERVER['PHP_SELF']}" method="post"
        class='onsubmit-return-validate-this' >
  <table cellspacing='0' cellpadding='10' class='style1'>
    <thead>
      <tr><th colspan='2'>Create a New Profile</th></tr>
    </thead>
    <tfoot>
      <tr><td colspan='2'><input type='submit' name='create' value='Create' />
                          <input type='reset' /></td></tr>
    </tfoot>
    <tbody>

    <tr><th colspan='2' class='form-section-header'>Profile Information</th></tr>
    <tr><td colspan='2' class='required-note'>* required</td></tr>
    <tr><th>First Name: *</th>
        <td><input type='text' name='fname' size='40'
                   maxlength='64' value='$fname' required /></td></tr>
    <tr><th>Last Name: *</th>
        <td><input type='text' name='lname' size='40'
                   maxlength='64' value='$lname' required /></td></tr>
    <tr><th>Organization: *</th>
        <td><input type='text' name='organization' size='40'
                   maxlength='128' value='$organization' required /></td></tr>
    <tr><th>Address: *</th>
        <td><input type='text' name='address' size='40'
                   maxlength='128' value='$address' required /></td></tr>
    <tr><th>City: *</th>
        <td><input type='text' name='city' size='40'
                   maxlength='64' value='$city' required /></td></tr>
    <tr><th>State (Province): *</th>
        <td><input type='text' name='state' size='40'
                   maxlength='64' value='$state' required /></td></tr>
    <tr><th>Postal Code: *</th>
        <td><input type='text' name='zip' size='40'
                   maxlength='16' value='$zip' required /></td></tr>
    <tr><th>Country: *</th>
        <td><input type='text' name='country' size='40'
                   maxlength='64' value='$country' required /></td></tr>
    <tr><th>Phone: *</th>
        <td><input type='text' name='phone' size='40'
                   maxlength='64' value='$phone' required /></td></tr>
    <tr><th>Email: *</th>
        <td><input type='text' name='email' size='40'
                   maxlength='64' value='$email' required /></td></tr>

    <tr><th colspan='2' class='form-section-header'>Authentication</th></tr>
    $extrasGMP
    $extrasPAM

    </tbody>
  </table>
  </form>

HTML;
}

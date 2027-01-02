<?php
// Shared account audit helpers for administration and self-service.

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

// Driver error text can quote submitted values, so only its number is logged.
function audit_errno( $link, $stmt = null )
{
  return (int) ( $stmt ? $stmt->errno : $link->errno );
}

// loginID stays with the signed-in operator during delegation, while the session
// name becomes the subject's, so the actor is read from the operator's own row.
// Throws when that row cannot be read. Call it before changing or deleting an
// account that may be the operator's own.
function audit_actor_snapshot( $link )
{
  if ( !isset( $_SESSION['loginID'] ) )
    throw new RuntimeException( 'Missing signed-in operator' );

  $login_id = intval( $_SESSION['loginID'] );
  $stmt = $link->prepare( 'SELECT fname, lname, email FROM people WHERE personID = ?' );
  if ( !$stmt || !$stmt->bind_param( 'i', $login_id ) || !$stmt->execute() )
    throw new RuntimeException( 'Audit actor lookup failed', audit_errno( $link, $stmt ) );
  $result = $stmt->get_result();
  $row = $result ? $result->fetch_assoc() : null;
  $stmt->close();
  if ( !$row )
    throw new RuntimeException( 'Missing audit actor' );

  // Stored values carry addslashes() from get_user_info.php; checkuser.php strips them too.
  return [
    'personID' => $login_id,
    'email'    => stripslashes( (string) $row['email'] ),
    'name'     => trim( stripslashes( $row['fname'] . ' ' . $row['lname'] ) ),
  ];
}

function audit_filter_values( $values )
{
  if ( $values === null ) return null;
  return array_diff_key( $values, array_flip( AUDIT_EXCLUDED_FIELDS ) );
}

// Return null when no auditable field changed.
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
    if ( (string) $old_val !== (string) $new_val )
    {
      $old_diff[ $key ] = $old_val;
      $new_diff[ $key ] = $new_val;
    }
  }

  if ( empty( $old_diff ) && empty( $new_diff ) ) return null;

  return [ 'old' => $old_diff, 'new' => $new_diff ];
}

// Check only: uslims_upgrade.php adds the column, the web account never alters tables.
function ensure_audit_flag_column( $link )
{
  try
  {
    $res = mysqli_query( $link, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
                              . " AND TABLE_NAME = 'people_audit' AND COLUMN_NAME = 'created_at_utc'" );
    $errno = audit_errno( $link );
  }
  catch ( mysqli_sql_exception $e )
  {
    $res   = false;
    $errno = (int) $e->getCode();
  }
  if ( !$res )
  {
    error_log( "people_audit created_at_utc column check failed: errno $errno" );
    return false;
  }
  if ( (int) mysqli_fetch_row( $res )[ 0 ] > 0 )
    return true;
  error_log( 'people_audit lacks the created_at_utc column, so account changes are refused:'
           . ' run uslims_upgrade.php --apply on the LIMS host or php migrate_people_audit_utc.php --apply on an already upgraded host' );
  return false;
}

// Public requests supply an explicit actor. Returns false, or throws when the
// signed-in actor cannot be read; the caller rolls back either way.
function write_audit_row( $link, $personID, $user_email, $user_name, $action, $old_values, $new_values, $notes = null, $actor = null )
{
  if ( $actor === null )
    $actor = audit_actor_snapshot( $link );

  // Invalid UTF-8 cannot be encoded. Refuse the write rather than record altered values.
  $json = [];
  foreach ( [ $old_values, $new_values ] as $values )
  {
    $encoded = ( $values !== null ) ? json_encode( audit_filter_values( $values ) ) : null;
    if ( $encoded === false )
    {
      error_log( 'people_audit values could not be encoded: json error ' . json_last_error() );
      return false;
    }
    $json[] = $encoded;
  }
  list( $old_json, $new_json ) = $json;

  // Mark UTC rows so the upgrade skips them during timestamp conversion.
  $sql = "INSERT INTO people_audit
            ( personID,  user_email,  user_name,  changed_by_personID,  changed_by_email,  changed_by_name,  action,  old_values,  new_values,  notes,  created_at,      created_at_utc )
          VALUES
            ( ?,         ?,           ?,          ?,                    ?,                 ?,                ?,       ?,           ?,           ?,      UTC_TIMESTAMP(), 1 )";

  $stmt = $link->prepare( $sql );
  if ( !$stmt )
  {
    error_log( 'people_audit prepare failed: errno ' . audit_errno( $link ) );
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
    error_log( 'people_audit insert failed: errno ' . audit_errno( $link, $stmt ) );

  $stmt->close();
  return $ok;
}

// Read back database defaults before committing the new account.
function audit_account_creation( $link, $personID, $self_registration = false )
{
  $stmt = $link->prepare(
    "SELECT lname, fname, organization, address, city, state, zip, country,
            phone, email, activated, account_enabled, userlevel, advancelevel,
            clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
     FROM people WHERE personID = ?"
  );
  if ( !$stmt || !$stmt->bind_param( 'i', $personID ) || !$stmt->execute() )
    throw new RuntimeException( 'Account audit snapshot failed', audit_errno( $link, $stmt ) );
  $result = $stmt->get_result();
  $row = $result ? $result->fetch_assoc() : null;
  $stmt->close();
  if ( !$row )
    throw new RuntimeException( 'Missing account audit snapshot' );

  // A public signup has no authenticated actor, even if a session exists.
  $actor = $self_registration ? [ 'personID' => null, 'email' => null, 'name' => 'Self-registration' ] : null;
  $name = trim( $row['fname'] . ' ' . $row['lname'] ) ?: null;
  if ( !write_audit_row( $link, $personID, $row['email'], $name, 'CREATE', null, $row,
                         $self_registration ? 'Self-registration' : null, $actor ) )
    throw new RuntimeException( 'Account creation audit failed' );
}

// The callback must throw on failure. Keep mail and session changes outside.
function save_with_account_audit( $link, $save, &$no_column = null )
{
  $no_column = false;
  $started = false;
  try
  {
    if ( !ensure_audit_flag_column( $link ) )   // logs the reason
    {
      $no_column = true;
      return false;
    }
    if ( !$link->begin_transaction() )
      throw new RuntimeException( 'Could not start account transaction', audit_errno( $link ) );
    $started = true;
    $save();
    if ( !$link->commit() )
      throw new RuntimeException( 'Account commit failed', audit_errno( $link ) );
    return true;
  }
  catch ( Throwable $e )
  {
    if ( $started )
      $link->rollback();
    // Driver errors can include submitted values.
    error_log( 'Account transaction failed: ' . get_class( $e ) . ' at ' .
               basename( $e->getFile() ) . ':' . $e->getLine() . ' code ' . $e->getCode() );
    return false;
  }
}

// Compare passwords in SQL to keep hashes out of the audit snapshot.
function audit_profile_snapshot( $link, $id, $proposed_password = null )
{
  $stmt = $link->prepare(
    'SELECT lname, fname, organization, address, city, state, zip, country, phone, email,
            (password <=> ?) AS matches_proposal
       FROM people WHERE personID = ? FOR UPDATE'
  );
  if ( !$stmt || !$stmt->bind_param( 'si', $proposed_password, $id ) || !$stmt->execute() )
    throw new RuntimeException( 'Profile snapshot failed', audit_errno( $link, $stmt ) );
  $result = $stmt->get_result();
  $row = $result ? $result->fetch_assoc() : null;
  $stmt->close();
  if ( !$row )
    throw new RuntimeException( 'Missing profile snapshot' );
  $password_change = $proposed_password !== null && !$row['matches_proposal'];
  unset( $row['matches_proposal'] );
  return [ $row, $password_change ];
}

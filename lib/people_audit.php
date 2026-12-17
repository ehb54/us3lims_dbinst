<?php
// Shared account audit helpers for administration and self-service.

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
//   $actor      -- explicit attribution for public requests, otherwise the login.
// Callers must roll back on false or an exception.
function write_audit_row( $link, $personID, $user_email, $user_name, $action, $old_values, $new_values, $notes = null, $actor = null )
{
  if ( $actor === null )
    $actor = audit_actor_snapshot();

  $old_json = ( $old_values !== null ) ? json_encode( audit_filter_values( $old_values ) ) : null;
  $new_json = ( $new_values !== null ) ? json_encode( audit_filter_values( $new_values ) ) : null;

  if ( $old_json === false || $new_json === false )
    return false;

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

// Read only auditable fields, including the defaults applied by the database.
// Both creation paths call this inside the same transaction as the INSERT.
function audit_account_creation( $link, $personID, $self_registration = false )
{
  $stmt = $link->prepare(
    "SELECT lname, fname, organization, address, city, state, zip, country,
            phone, email, activated, account_enabled, userlevel, advancelevel,
            clusterAuthorizations, gmpReviewerRole, authenticatePAM, userNamePAM
     FROM people WHERE personID = ?"
  );
  if ( !$stmt || !$stmt->bind_param( 'i', $personID ) || !$stmt->execute() )
    throw new RuntimeException( 'Account audit snapshot failed' );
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
function save_with_account_audit( $link, $save )
{
  $started = false;
  try
  {
    // Schema preparation may run DDL, which commits an open transaction.
    if ( !ensure_audit_flag_column( $link ) || !$link->begin_transaction() )
      throw new RuntimeException( 'Could not start account transaction' );
    $started = true;
    $save();
    if ( !$link->commit() )
      throw new RuntimeException( 'Account commit failed' );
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

// Only the comparison result leaves MariaDB. Never select a stored password
// into a profile snapshot. Lock the row until the change and audit commit.
function audit_profile_snapshot( $link, $id, $proposed_password = null )
{
  $stmt = $link->prepare(
    'SELECT lname, fname, organization, address, city, state, zip, country, phone, email,
            (password <=> ?) AS matches_proposal
       FROM people WHERE personID = ? FOR UPDATE'
  );
  if ( !$stmt || !$stmt->bind_param( 'si', $proposed_password, $id ) || !$stmt->execute() )
    throw new RuntimeException( 'Profile snapshot failed' );
  $result = $stmt->get_result();
  $row = $result ? $result->fetch_assoc() : null;
  $stmt->close();
  if ( !$row )
    throw new RuntimeException( 'Missing profile snapshot' );
  $password_change = $proposed_password !== null && !$row['matches_proposal'];
  unset( $row['matches_proposal'] );
  return [ $row, $password_change ];
}

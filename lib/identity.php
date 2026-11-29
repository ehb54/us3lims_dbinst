<?php
// Credential checks shared by sign-in (checkuser.php) and plugin confirmation (Context::confirmIdentity()).
// Neither reads or writes the session, and neither writes the database.

// Whether $passwd is the account's credential: its PAM identity when $pam, else its stored MD5.
// $error gets PAM's reason on a PAM failure.
function lims_password_matches( array $row, $passwd, $pam, &$error = null )
{
  $error = null;
  if ( !is_string( $passwd ) || $passwd === '' )
    return false;
  if ( $pam )
    return function_exists( 'pam_auth' ) && pam_auth( (string) $row['userNamePAM'], $passwd, $error );
  return is_string( $row['password'] ?? null ) && hash_equals( $row['password'], md5( $passwd ) );
}

// Confirms that $passwd belongs to the account $personID, as sign-in would accept it: the
// credential matches, and the account is activated and enabled. A PAM account is checked
// through PAM when the instance enables it. Changes nothing.
// array( 'ok' => bool, 'method' => 'password' or 'pam', 'reason' => for the server log only ).
function lims_confirm_person( $link, $personID, $passwd, $enable_PAM )
{
  // Trimmed as sign-in trims it, and as profile.php stores it.
  $passwd = is_string( $passwd ) ? trim( $passwd ) : '';
  $stmt = mysqli_prepare( $link, 'SELECT password, userNamePAM, authenticatePAM, activated, account_enabled'
                               . ' FROM people WHERE personID = ?' );
  if ( !$stmt )
    return array( 'ok' => false, 'method' => '', 'reason' => 'people lookup failed: ' . mysqli_error( $link ) );
  $id = (int) $personID;
  mysqli_stmt_bind_param( $stmt, 'i', $id );
  $row = mysqli_stmt_execute( $stmt ) ? mysqli_fetch_assoc( mysqli_stmt_get_result( $stmt ) ) : null;
  mysqli_stmt_close( $stmt );
  if ( !$row )
    return array( 'ok' => false, 'method' => '', 'reason' => "no people row for $id" );

  $pam    = $enable_PAM && (int) $row['authenticatePAM'] === 1;
  $method = $pam ? 'pam' : 'password';
  if ( !lims_password_matches( $row, $passwd, $pam, $error ) )
    return array( 'ok' => false, 'method' => $method, 'reason' => $pam ? "PAM authentication failed for $id: $error" : "wrong password for $id" );
  if ( (int) $row['activated'] !== 1 )
    return array( 'ok' => false, 'method' => $method, 'reason' => "account $id is not activated" );
  if ( (int) $row['account_enabled'] !== 1 )
    return array( 'ok' => false, 'method' => $method, 'reason' => "account $id is disabled" );
  return array( 'ok' => true, 'method' => $method, 'reason' => '' );
}

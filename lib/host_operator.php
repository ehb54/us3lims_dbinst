<?php
/*
 * host_operator.php
 *
 * Who is a host operator. A host operator is a level 5 account that is also on the host's own list,
 * $host_operators in global_config.php (email addresses or person GUIDs). The list is owned by the host
 * account and is not writable from the web, so no tenant editor can add to it.
 * With no list set, level 5 behaves as it did before and the pages show a notice.
 */

// The configured list, lowercased, or null when none is set. An empty list is not a list.
function host_operator_list()
{
  $list = $GLOBALS[ 'host_operators' ] ?? null;
  if ( !is_array( $list ) )
    return null;
  $out = array();
  foreach ( $list as $entry )
    if ( is_string( $entry ) && trim( $entry ) !== '' )
      $out[] = strtolower( trim( $entry ) );
  return $out ? $out : null;
}

// The person GUID inside the session's user_id ("First_Last_GUID"), or ''
function host_operator_session_guid( array $session )
{
  return preg_match( '/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', (string) ( $session[ 'user_id' ] ?? '' ), $m )
       ? strtolower( $m[ 1 ] ) : '';
}

// Whether this session holds level 5 with no list set. Such a session is a host operator as in 4.2.
function host_operator_unlisted( array $session, $list = false )
{
  $list = $list === false ? host_operator_list() : $list;
  return (int) ( $session[ 'userlevel' ] ?? -1 ) === 5 && $list === null;
}

// Level 5, and on the list once a list exists
function is_host_operator( array $session, $list = false )
{
  if ( (int) ( $session[ 'userlevel' ] ?? -1 ) !== 5 )
    return false;
  $list = $list === false ? host_operator_list() : $list;
  if ( $list === null )
    return true;
  $email = strtolower( trim( (string) ( $session[ 'email' ] ?? '' ) ) );
  $guid  = host_operator_session_guid( $session );
  return ( $email !== '' && in_array( $email, $list, true ) ) || ( $guid !== '' && in_array( $guid, $list, true ) );
}

// The page ends here for anyone else, as if it did not exist
function host_operator_require( array $session )
{
  if ( is_host_operator( $session ) )
    return;
  header( 'HTTP/1.1 404 Not Found' );
  echo "Not found\n";
  exit();
}

// A line for the page when level 5 is trusted only because no list is set
function host_operator_notice( array $session )
{
  if ( !host_operator_unlisted( $session ) )
    return '';
  return "<p class='message'>No host operator list is set. Every level 5 account on this instance is treated as a host operator."
       . " Set \$host_operators in global_config.php to name them.</p>\n";
}

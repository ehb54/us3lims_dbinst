<?php
/*
 * host_sql.php
 *
 * Helpers for the support SQL page: what a statement is, and the audit call.
 */

// 'READ' for a statement that only reads (SELECT, SHOW, DESCRIBE, EXPLAIN), else 'WRITE'.
// Comments and white space before the first word are skipped.
function host_sql_statement_kind( $sql )
{
  $rest = (string) $sql;
  do
  {
    $before = $rest;
    $rest = ltrim( $rest );
    $rest = preg_replace( '~^/\*.*?\*/~s', '', $rest );
    $rest = preg_replace( '~^(--[ \t]|#)[^\r\n]*~', '', $rest );
    if ( $rest === null )
      return 'WRITE';
  } while ( $rest !== $before );

  if ( !preg_match( '/^([A-Za-z]+)/', $rest, $m ) )
    return 'WRITE';
  if ( !in_array( strtoupper( $m[ 1 ] ), array( 'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN' ), true ) )
    return 'WRITE';
  // A SELECT that writes a file is not a read
  if ( preg_match( '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $rest ) )
    return 'WRITE';
  return 'READ';
}

// Record a statement in the access audit. True only when the database accepted it.
function host_sql_audit( $link, $dbname, $sql, $kind )
{
  require_once __DIR__ . '/job_authority.php';
  $rows = job_authority_call( $link, $dbname, 'host_sql_audit', 'sss',
                              array( report_authority_token(), hash( 'sha256', (string) $sql ), $kind ) );
  return $rows && (int) $rows[ 0 ][ 'status' ] === 0;
}

function host_h( $value )
{
  return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

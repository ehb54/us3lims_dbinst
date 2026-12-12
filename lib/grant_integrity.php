<?php
/*
 * grant_integrity.php
 *
 * functions to add/remove grants for config.php: $enable_PAM systems
 * primarily used by edit_users.php
 * code modified from uslims_permissions.php
 */

## collect config info

function db_obj_result( $db_handle, $query, $expectedMultiResult = false, $emptyok = false ) {
    $result = @mysqli_query( $db_handle, $query );

    if ( !$result || ( is_object( $result ) && !$result->num_rows ) ) {
        if ( $result ) {
            # $result->free_result();
        }
        if ( $emptyok ) {
            return false;
        }
        error_log( "db query failed : $query\ndb query error: " . mysqli_error($db_handle) . "\n" );
        if ( $result ) {
            debug_json( "query result", $result );
        }
        exit;
    }

    if ( is_object( $result ) && $result->num_rows > 1 && !$expectedMultiResult ) {
        error_log( "WARNING: db query returned " . $result->num_rows . " rows : $query\n" );
    }    

    if ( $expectedMultiResult ) {
        return $result;
    } else {
        if ( is_object( $result ) ) {
            return mysqli_fetch_object( $result );
        } else {
            return $result;
        }
    }
}

// Names the host tools never create, change or drop through a PAM identity: service accounts, the
// accounts an instance creates for itself, and any names the host lists in $pam_reserved_names.
function pam_reserved_names()
{
    global $dbusername, $web_dbusername, $pam_reserved_names;

    $names = array( 'root', 'mysql', 'mariadb.sys', 'us3php', 'gfac', 'lims3_admin', 'limsadmin', 'grants',
                    'superuser', 'new_us3user', 'us3_notice', 'public' );
    foreach ( array( $dbusername ?? null, $web_dbusername ?? null ) as $own )
        if ( is_string( $own ) && $own !== '' )
            $names[] = $own;
    if ( isset( $pam_reserved_names ) && is_array( $pam_reserved_names ) )
        foreach ( $pam_reserved_names as $extra )
            if ( is_string( $extra ) && $extra !== '' )
                $names[] = $extra;
    return array_map( 'strtolower', $names );
}

// '' when the name may be used for a host database account, else the reason
function pam_grant_name_error( $name )
{
    if ( !is_string( $name ) || $name === '' )
        return 'there is no PAM user name';
    if ( strlen( $name ) > 63 || !preg_match( '/^[A-Za-z0-9][A-Za-z0-9._@+|-]*$/', $name )
         || !function_exists( 'PAM_name_is_valid' ) || !PAM_name_is_valid( $name ) )
        return 'it is not a valid PAM user name (letters, digits and . _ @ + - only)';
    if ( in_array( strtolower( $name ), pam_reserved_names(), true ) || preg_match( '/_(web|sec|user)$/i', $name ) )
        return 'it is the name of a service account';
    return '';
}

// Record a grant change or refusal in the access audit through the instance database.
function pam_grant_audit( $kind, $name, $detail )
{
    global $link, $dbname;

    if ( !isset( $link ) || !( $link instanceof mysqli ) )
        return false;
    require_once __DIR__ . '/job_authority.php';
    $rows = job_authority_call( $link, $dbname, 'host_pam_audit', 'ssss',
                                array( report_authority_token(), $kind, (string) $name, (string) $detail ) );
    return $rows && (int) $rows[0]['status'] === 0;
}

// The name as a quoted account in a statement: the user part escaped, the host fixed to '%'
function pam_account( $db_handle, $user, $host = '%' ) {
    return "'" . mysqli_real_escape_string( $db_handle, $user ) . "'@'" . mysqli_real_escape_string( $db_handle, $host ) . "'";
}

function pam_db_ident( $db ) {
    return '`' . str_replace( '`', '``', $db ) . '`';
}

function do_user_delete( $db_handle, $user ) {
    return db_obj_result( $db_handle, "DROP USER " . pam_account( $db_handle, $user ) );
}
 
function do_user_add( $db_handle, $user ) {
    return db_obj_result( $db_handle, "CREATE USER IF NOT EXISTS " . pam_account( $db_handle, $user ) . " IDENTIFIED VIA PAM USING 'mariadb' REQUIRE SSL", true );
}

function do_db_add( $db_handle, $db, $user ) {
    return db_obj_result( $db_handle, "GRANT USAGE,SELECT,INSERT,UPDATE,DELETE,EXECUTE ON " . pam_db_ident( $db ) . ".* TO " . pam_account( $db_handle, $user ) . " IDENTIFIED VIA PAM USING 'mariadb' REQUIRE SSL", true );
}

function do_db_remove( $db_handle, $db, $user ) {
    return db_obj_result( $db_handle, "REVOKE SELECT,INSERT,UPDATE,DELETE,EXECUTE ON " . pam_db_ident( $db ) . ".* from " . pam_account( $db_handle, $user ), true );
}

function get_grants( $db_handle, $user, $host = '%' ) {

    // SHOW GRANTS throws mysqli_sql_exception when the MariaDB user does not exist.
    // Treat that as zero grants — analyze_grants() will schedule the needed repairs
    // (add_usage + add_grants) to recreate the user and its permissions.
    try {
        $res2 = db_obj_result( $db_handle, "show grants for " . pam_account( $db_handle, $user, $host ), true, true );
    } catch ( mysqli_sql_exception $e ) {
        $res2 = false;
    }

    # build grant info tables for user
    $grants                         = (object)[];

    $grants->usage                  = (object)[];
    $grants->usage->exists          = false;
    $grants->usage->pam             = false;
    $grants->usage->ssl             = false;
    $grants->usage->expected_format = false;

    $grants->dbs                    = (object)[];

    $grants->unknown_lines          = 0;

    if ( $res2 ) {
        while( $row2 = mysqli_fetch_array($res2) ) {
            foreach ( $row2 as $v ) {
                if ( preg_match( '/^GRANT USAGE/', $v ) ) {
                    $grants->usage->exists = true;
                    if ( preg_match( '/IDENTIFIED VIA PAM/i', $v ) ) {
                        $grants->usage->pam = true;
                        $grants->usage->ssl = true;
                    }
                    if ( preg_match( '/REQUIRE SSL/', $v ) ) {
                        $grants->usage->ssl = true;
                    }
                    if ( strstr( $v, "USAGE ON *.* TO ", $v ) ) {
                        $grants->usage->expected_format = true;
                    }
                }
                else if ( preg_match( '/^GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE ON `([^`]+)`/', $v, $matches ) ) {
                    $grants->dbs->{$matches[1]} = (object)[];
                } else {
                    ++$grants->unknown_lines;
                }
            }
        }
    }

    return $grants;
}

function analyze_grants( $db, $grants, $authenticatePAM = false, $userlevel = 0 ) {

    $tofix         = (object)[];
    $tofix->errors = "";
    
    if ( $authenticatePAM && $userlevel >= 2 ) {
        if ( !$grants->usage->exists ) {
            $tofix->errors .= " Missing USAGE;";
            $tofix->add_usage = true;
        }
        if ( !isset( $grants->dbs->{$db} ) ) {
            $tofix->errors .= " Missing GRANTS;";
            $tofix->add_grants = true;
        }
    } else {
        if ( $grants->usage->exists
             && count( (array) $grants->dbs ) - ( isset( $grants->dbs->{$db} ) ? 1 : 0 ) <= 0
            ) {
            $tofix->errors .= " Has USAGE;";
            $tofix->remove_usage = true;
        }
        if ( isset( $grants->dbs->{$db} ) ) {
            $tofix->errors .= " Has GRANTS;";
            $tofix->remove_grants = true;
        }
    }

    if ( $grants->unknown_lines ) {
        $tofix->errors .= sprintf( " %d unknown lines;", $grants->unknown_lines );
    }

    $tofix->errors = trim( $tofix->errors, "; " );

    return $tofix;
}


function grant_integrity( $user, $authenticatePAM, $userlevel ) {
    global $dbname;

    global $dbhost;
    global $configs;

    // The host tools act only on a name that cannot reach a service account. An unusable stored name
    // is left alone; one the editor is setting up is refused and recorded.
    $bad = pam_grant_name_error( $user );
    if ( $bad !== '' ) {
        if ( !$authenticatePAM ) {
            return "";
        }
        pam_grant_audit( 'REFUSED', $user, $bad );
        return "No database account was made for '" . htmlspecialchars( (string) $user, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . "': $bad.";
    }

    // Hosts that keep the grants credential out of the web tier have the host apply the grants
    if ( !isset( $configs[ 'grants' ][ 'user' ], $configs[ 'grants' ][ 'password' ] ) ) {
        pam_grant_audit( 'PENDING', $user, 'left for the host command' );
        return "Database grants for '$user' are applied on the host: run uslims_permissions.php --grant-integrity $dbname --grant-integrity-fix as root.";
    }

    $db_handle = @mysqli_connect( $dbhost, $configs[ 'grants' ][ 'user' ], $configs[ 'grants' ][ 'password' ] );
    if ( !$db_handle ) {
        return "Error contacting the database when trying to check GRANT permissions!";
    }

    $grants = get_grants( $db_handle, $user );

    // An account of that name that is not a PAM account is not ours to create, change or drop
    if ( $grants->usage->exists && !$grants->usage->pam ) {
        mysqli_close( $db_handle );
        pam_grant_audit( 'REFUSED', $user, 'a database account of that name exists and is not a PAM account' );
        return "No database account was changed for '$user': an account of that name already exists and is not a PAM account.";
    }

    $tofix = analyze_grants(
        $dbname
        ,$grants
        ,$authenticatePAM
        ,$userlevel
        );

    if ( empty( $tofix->errors ) ) {
        mysqli_close( $db_handle );
        return "";
    }

    $errors = "";

    $anywork = false;

    if ( isset( $tofix->remove_usage ) ) {
        $anywork = true;
        if ( !do_user_delete( $db_handle, $user ) ) {
            $errors .= "ERRORS encounterd when trying to delete user '$user'<br>";
        } else {
            pam_grant_audit( 'REMOVE', $user, "account dropped" );
        }
    } else if ( isset( $tofix->remove_grants ) ) {
        $anywork = true;
        if ( !do_db_remove( $db_handle, $dbname, $user ) ) {
            $errors .= "ERRORS encounterd when trying to remove user '$user' from db '$dbname'<br>";
        } else {
            pam_grant_audit( 'REMOVE', $user, "grants on $dbname revoked" );
        }
    }

    if ( isset( $tofix->add_usage ) ) {
        $anywork = true;
        if ( !do_user_add( $db_handle, $user ) ) {
            $errors .= "ERRORS encounterd when trying to add user '$user'<br>";
        }
    }
    if ( isset( $tofix->add_grants ) ) {
        $anywork = true;
        if ( !do_db_add( $db_handle, $dbname, $user ) ) {
            $errors .= "ERRORS encounterd when trying to add user '$user' to db '$dbname'<br>";
        } else {
            pam_grant_audit( 'ADD', $user, "grants on $dbname" );
        }
    }

    mysqli_close( $db_handle );

    if ( empty( $errors ) && $anywork ) {
        return "GRANTS successfully updated for '$user'";
    }
    return $errors;
}

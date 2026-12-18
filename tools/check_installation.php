<?php
/*
 * Post-upgrade installation check.
 *
 * Read-only. Answers "we changed things and believe they are right; prove it"
 * for the configuration surface: the versioned base, per-instance overlays,
 * the compatibility shims, credentials, and the deployment globals whose keys
 * moved. It writes nothing, connects to no cluster, and prints no secret.
 * It also scans the web root for backup copies of the files that hold
 * credentials (config.php~, global_config.php.bak, an .ini.orig, ...), which
 * the web server sends as plain text, and checks that Apache refuses
 * backup file names there in every virtual host.
 *
 * Exit status: 0 when nothing failed (warnings allowed), 1 when any check
 * failed, 2 when the check tool could not run at all.
 *
 * Usage:
 *   php tools/check_installation.php [options]
 *
 *   --config-root=PATH        default: the loader's compiled-in root
 *   --credentials-file=PATH   default: ~us3/lims/.us3lims.ini
 *   --global-config=PATH      deployment global_config.php to inspect
 *   --instance=NAME           check only this instance; repeatable
 *   --dbinst-root=PATH        where instance checkouts live, for the
 *                             unmigrated-instance scan
 *   --web-root=PATH           the web server's document root, scanned for
 *                             backup copies of credential files; default: the
 *                             directory above the dbinst root (uslims3) or
 *                             above common/
 *   --deep                    also open each database with its real credentials
 *   --quiet                   print only WARN and FAIL lines
 *   --help                    print this text
 */

if ( php_sapi_name() !== 'cli' )
{
  header( 'HTTP/1.1 403 Forbidden' );
  exit( "check_installation.php is a command line tool\n" );
}

require_once __DIR__ . '/../lib/dbinst_config_loader.php';

/* ------------------------------------------------------------------ report */

$GLOBALS[ 'check_counts' ]  = array( 'PASS' => 0, 'WARN' => 0, 'FAIL' => 0 );
$GLOBALS[ 'check_quiet' ]   = false;
$GLOBALS[ 'check_section' ] = '';

function check_section( $title )
{
  $GLOBALS[ 'check_section' ] = $title;
  if ( !$GLOBALS[ 'check_quiet' ] )
    echo "\n== $title\n";
}

function check_report( $status, $name, $detail = '' )
{
  $GLOBALS[ 'check_counts' ][ $status ]++;

  if ( $GLOBALS[ 'check_quiet' ] && $status === 'PASS' )
    return $status === 'PASS';

  if ( $GLOBALS[ 'check_quiet' ] && $GLOBALS[ 'check_section' ] !== '' )
  {
    echo "\n== " . $GLOBALS[ 'check_section' ] . "\n";
    $GLOBALS[ 'check_section' ] = '';
  }

  printf( "  [%-4s] %-46s %s\n", $status, $name, $detail );
  return $status === 'PASS';
}

function check_pass( $name, $detail = '' ) { return check_report( 'PASS', $name, $detail ); }
function check_warn( $name, $detail = '' ) { return check_report( 'WARN', $name, $detail ); }
function check_fail( $name, $detail = '' ) { return check_report( 'FAIL', $name, $detail ); }

function check_abort( $message )
{
  fwrite( STDERR, "ERROR: $message\n" );
  exit( 2 );
}

/* ------------------------------------------------------------- small tools */

/*
 * A subprocess that dies reports a fatal with a stack trace. The useful part
 * is the exception message; the frames are noise in a one-line report and
 * would push the rest of the check off screen.
 */
function check_condense_error( $text )
{
  if ( preg_match( '/Uncaught \w+(?:\\\\\w+)*: (.+?) in \//s', $text, $m ) )
    return trim( $m[ 1 ] );

  $first = strtok( trim( $text ), "\n" );
  return $first === false ? 'failed with no output' : $first;
}

/*
 * Run PHP in a clean process and decode its JSON.
 *
 * Needed for two independent reasons: the loader refuses to load a second
 * instance in one process, and a deployment global_config.php is executable
 * code we do not want in the checker's own scope.
 */
function check_subprocess( $source )
{
  // The source goes in on stdin, so nothing is written to a shared temp directory
  $process = proc_open( escapeshellarg( PHP_BINARY ) . ' 2>&1',
                        array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ) ),
                        $pipes );
  if ( !is_resource( $process ) )
    check_abort( 'could not start ' . PHP_BINARY );

  fwrite( $pipes[ 0 ], $source );
  fclose( $pipes[ 0 ] );
  $text = trim( stream_get_contents( $pipes[ 1 ] ) );
  fclose( $pipes[ 1 ] );
  $code = proc_close( $process );

  if ( $code !== 0 )
    return array( 'ok' => false, 'error' => check_condense_error( $text ) );

  $decoded = json_decode( $text, true );
  if ( !is_array( $decoded ) )
    return array( 'ok' => false, 'error' => $text );

  return array( 'ok' => true, 'data' => $decoded );
}

function check_mode( $path )
{
  $perms = @fileperms( $path );
  return $perms === false ? null : ( $perms & 0777 );
}

function check_owner( $path )
{
  $uid = @fileowner( $path );
  if ( $uid === false )
    return '?';

  $entry = function_exists( 'posix_getpwuid' ) ? posix_getpwuid( $uid ) : false;
  return $entry ? $entry[ 'name' ] : (string) $uid;
}

/*
 * The program a cron line runs when its name matches $names (a regex), or ''.
 * That is the command word itself, or the script php, sh or bash runs, through
 * the wrappers crontabs use: "cd dir;", exec, command, time, cronic, nice,
 * nohup, env, timeout, ionice, flock, sudo, su, runuser and VAR=value, with
 * quotes dropped so sh -c '...' and su -c "..." are read through. A line that
 * only names the file, such as test -f on it, runs none, and neither does php
 * in a mode that doesn't run the script (-l, --syntax-check, -s, -w, -i, -v,
 * -m, --rf and the like) or sh/bash -n. $system: /etc/crontab or
 * /etc/cron.d, whose lines name the account after the schedule; otherwise the
 * line is $account's own. $runs_as gets the account the program runs as
 * (sudo -u, runuser -u and su change it). $commented: read a line commented
 * out (any leading # marks, #lims-upgrade# among them) as the run it would be.
 */
function check_cron_program( $line, $names, $system, $account, &$runs_as = null, $commented = false )
{
  $runs_as = '';
  $text = trim( (string) $line );
  if ( $commented )
    $text = trim( preg_replace( '/^(?:#lims-upgrade#|#\s*)+/', '', $text ) );
  elseif ( strpos( $text, '#' ) === 0 )
    return '';

  // Five time fields or an @keyword, so prose in a comment is not a line
  $one   = '(?:\*|\d+(?:-\d+)?|[a-z]{3}(?:-[a-z]{3})?)(?:\/\d+)?';
  $field = "$one(?:,$one)*";
  if ( !preg_match( "/^(@[a-z]+|(?:$field\\s+){4}$field)\\s+(.+)\$/i", $text, $m ) )
    return '';
  $command = $m[ 2 ];
  $user    = $account;
  if ( $system )
  {
    if ( !preg_match( '/^(\S+)\s+(.+)$/', $command, $m ) )
      return '';
    $user    = $m[ 1 ];
    $command = $m[ 2 ];
  }

  $wrappers = array( 'exec', 'command', 'time', 'cronic', 'chronic', 'nice', 'nohup', 'env', 'timeout', 'ionice',
                     'flock', 'sudo', 'su', 'runuser' );
  // php options that don't run the script: lint, highlight, strip, the information modes
  $no_run   = array( '-l', '--syntax-check', '-s', '--syntax-highlight', '--syntax-highlighting', '-w', '--strip',
                     '-i', '--info', '-v', '--version', '-m', '--modules', '-h', '--help', '--rf', '--rc', '--re',
                     '--rz', '--ri', '--ini' );
  $command  = str_replace( array( '"', "'" ), ' ', $command );
  // The account su, sudo -u or runuser -u switch to carries on into the rest
  // of the line: with the quotes dropped, su -c "cd dir; php x" is read as
  // su -c cd dir, then php x
  $as = $user;
  foreach ( preg_split( '/\s*(?:;|&&|\|\||\|)\s*/', $command ) as $simple )
  {
    $words = preg_split( '/\s+/', trim( $simple ), -1, PREG_SPLIT_NO_EMPTY );
    $n     = count( $words );
    $i     = 0;
    while ( $i < $n )
    {
      $base = basename( $words[ $i ] );
      if ( preg_match( '/^[A-Za-z_]\w*=/', $words[ $i ] ) )
      {
        $i++;
        continue;
      }
      if ( !in_array( $base, $wrappers, true ) )
        break;
      $i++;
      // Its options, with the value nice -n, ionice -c, timeout -s/-k and sudo/runuser -u take
      while ( $i < $n && ( $words[ $i ][ 0 ] === '-' || preg_match( '/^[A-Za-z_]\w*=/', $words[ $i ] ) ) )
      {
        if ( $words[ $i ] === '-u' && $i + 1 < $n && in_array( $base, array( 'sudo', 'runuser' ), true ) )
          $as = $words[ $i + 1 ];
        $value = in_array( $words[ $i ], array( '-n', '-s', '-k', '-u', '-g', '-w', '-E', '-a' ), true )
              || ( $words[ $i ] === '-c' && !in_array( $base, array( 'su', 'runuser' ), true ) );
        $i += $value ? 2 : 1;
      }
      // The duration timeout takes, the lock file flock takes, the account su takes
      if ( in_array( $base, array( 'timeout', 'flock', 'su' ), true ) && $i < $n
           && ( $base !== 'timeout' || preg_match( '/^\d/', $words[ $i ] ) ) )
      {
        if ( $base === 'su' )
          $as = $words[ $i ];
        $i++;
        while ( $base === 'su' && $i < $n && $words[ $i ][ 0 ] === '-' )
          $i++;
      }
    }
    if ( $i >= $n )
      continue;

    $base = basename( $words[ $i ] );
    if ( !preg_match( $names, $base ) && preg_match( '/^(php[\d.]*|php-cli|sh|bash)$/', $base ) )
    {
      // Interpreter options; -d, -c and -z take a value. A mode that doesn't run
      // the script (php -l, sh -n) means this command runs nothing.
      $shell = $base === 'sh' || $base === 'bash';
      $i++;
      while ( $i < $n && $words[ $i ][ 0 ] === '-' )
      {
        if ( $shell ? preg_match( '/^-[a-z]*n/', $words[ $i ] ) : in_array( $words[ $i ], $no_run, true ) )
          continue 2;
        $i += in_array( $words[ $i ], array( '-d', '-c', '-z' ), true ) ? 2 : 1;
      }
      $base = $i < $n ? basename( $words[ $i ] ) : '';
    }
    if ( $base !== '' && preg_match( $names, $base ) )
    {
      $runs_as = $as;
      return $base;
    }
  }
  return '';
}

/*
 * Where cron runs $script. /etc/crontab and /etc/cron.d name the account after
 * the schedule; $account's own crontab runs as $account, and only root and
 * $account can read it. A line counts when it runs $script (check_cron_program()),
 * not when it only names it, as an inventory job's test -f does. Returns the
 * places that run it as $account ('runs'), those that run it as another account
 * ('others', "place as account"), those with only a commented-out run ('off'),
 * and those that could not be read ('unread').
 */
function check_cron_lines( $script, $account )
{
  $found  = array( 'runs' => array(), 'others' => array(), 'off' => array(), 'unread' => array() );
  $tables = array();
  foreach ( array_merge( array( '/etc/crontab' ), glob( '/etc/cron.d/*' ) ?: array() ) as $file )
  {
    $text = is_file( $file ) ? @file_get_contents( $file ) : null;
    if ( $text === false )
      $found[ 'unread' ][] = $file;
    elseif ( $text !== null )
      $tables[ $file ] = array( true, $text );
  }

  $self = function_exists( 'posix_geteuid' ) ? posix_getpwuid( posix_geteuid() ) : false;
  $self = $self ? $self[ 'name' ] : '';
  $own  = "$account's crontab";
  if ( $self === 'root' || $self === $account )
  {
    exec( 'crontab -l' . ( $self === 'root' ? ' -u ' . escapeshellarg( $account ) : '' ) . ' 2>&1', $out, $code );
    if ( $code === 0 )
      $tables[ $own ] = array( false, implode( "\n", $out ) );
    elseif ( !preg_match( '/no crontab for/i', implode( "\n", $out ) ) )
      $found[ 'unread' ][] = $own;
  }
  else
    $found[ 'unread' ][] = $own;

  $names = '/^' . preg_quote( $script, '/' ) . '$/';
  foreach ( $tables as $where => $table )
    foreach ( explode( "\n", $table[ 1 ] ) as $line )
    {
      if ( check_cron_program( $line, $names, $table[ 0 ], $account, $runs_as ) !== '' )
      {
        if ( $runs_as === $account )
          $found[ 'runs' ][] = $where;
        else
          $found[ 'others' ][] = "$where as $runs_as";
      }
      elseif ( check_cron_program( $line, $names, $table[ 0 ], $account, $runs_as, true ) !== '' )
        $found[ 'off' ][] = $where;
    }

  return array_map( function ( $places ) { return array_values( array_unique( $places ) ); }, $found );
}

/* Reject anything readable beyond its owner and group. */
function check_secret_mode( $path, $label )
{
  $mode = check_mode( $path );
  if ( $mode === null )
    return check_fail( "$label permissions", "cannot stat $path" );

  $printable = sprintf( '%04o owner=%s', $mode, check_owner( $path ) );

  if ( $mode & 0004 )
    return check_fail( "$label permissions", "world readable ($printable): $path" );
  if ( $mode & 0002 )
    return check_fail( "$label permissions", "world writable ($printable): $path" );
  if ( $mode & 0020 )
    return check_warn( "$label permissions", "group writable ($printable): $path" );

  return check_pass( "$label permissions", $printable );
}

/* The base holds no secrets, so only writability beyond the owner matters. */
function check_writable_mode( $path, $label )
{
  $mode = check_mode( $path );
  if ( $mode === null )
    return check_fail( "$label permissions", "cannot stat $path" );

  $printable = sprintf( '%04o owner=%s', $mode, check_owner( $path ) );

  if ( $mode & 0002 )
    return check_fail( "$label permissions", "world writable ($printable): $path" );
  if ( $mode & 0020 )
    return check_warn( "$label permissions", "group writable ($printable): $path" );

  return check_pass( "$label permissions", $printable );
}

## [ key => null ] for a configured field, [ key => value ] for one still holding a shipped
## placeholder, in any case: a value starting with CHANGE-ME, one using config.php.template's
## placeholder domain CHANGE-ME.example.org (us3-admin@CHANGE-ME.example.org), or ipa_ext's
## documentation address 203.0.113.1. A real name merely containing the word is not flagged.
function check_placeholder_fields( array $values, array $keys )
{
  $result = array();
  foreach ( $keys as $key )
  {
    $value = (string) ( $values[ $key ] ?? '' );
    $placeholder = $key === 'ipa_ext'
                 ? trim( $value ) === '203.0.113.1'
                 : stripos( ltrim( $value ), 'CHANGE-ME' ) === 0 || stripos( $value, 'CHANGE-ME.example.org' ) !== false;
    $result[ $key ] = $placeholder ? $value : null;
  }
  return $result;
}

## The host base's placeholder fields.
function check_base_placeholder_fields( array $base_values )
{
  return check_placeholder_fields( $base_values, array( 'org_name', 'site_author', 'ipa_ext' ) );
}

/* ---------------------------------------------------------------- options */

$options = getopt( '', array(
  'config-root::', 'credentials-file::', 'global-config::',
  'instance::', 'dbinst-root::', 'web-root::', 'deep', 'quiet', 'help'
) );

if ( isset( $options[ 'help' ] ) )
{
  // Print the header comment, not the source
  preg_match( '~/\*(.*?)\*/~s', file_get_contents( __FILE__ ), $m );
  echo preg_replace( '/^ ?\* ?/m', '', trim( $m[ 1 ] ) ) . "\n";
  exit( 0 );
}

$GLOBALS[ 'check_quiet' ] = isset( $options[ 'quiet' ] );
$deep = isset( $options[ 'deep' ] );

$config_root_given = isset( $options[ 'config-root' ] );
$config_root = $config_root_given
             ? rtrim( $options[ 'config-root' ], '/' )
             : us3_dbinst_config_root();

$credentials = isset( $options[ 'credentials-file' ] )
             ? $options[ 'credentials-file' ]
             : us3_dbinst_config_credentials_file();

$only = array();
if ( isset( $options[ 'instance' ] ) )
  $only = is_array( $options[ 'instance' ] )
        ? $options[ 'instance' ] : array( $options[ 'instance' ] );

echo "UltraScan LIMS installation check\n";
echo "Config root:  $config_root\n";
echo "Credentials:  " . ( $credentials === '' ? '(unresolved)' : $credentials ) . "\n";
echo "Checker from: " . realpath( __DIR__ . '/..' ) . "\n";
echo "Contract:     v" . us3_dbinst_config_contract_version()
   . ' (' . us3_dbinst_config_base_filename() . ")\n";

/* ------------------------------------------------------------- host base */

check_section( 'Host base' );

$base_values = null;

if ( !is_dir( $config_root ) )
{
  /*
   * Migration is opt-in per instance, so a site with nothing migrated has no
   * config root and is not broken. Only an explicit --config-root asserts that
   * one should be there.
   */
  $config_root_given
    ? check_fail( 'config root exists', $config_root )
    : check_warn( 'base and overlay configuration installed',
                  "none at $config_root; every instance is on a legacy "
                  . 'config.php, which is a supported state' );
}
else
{
  check_pass( 'config root exists', $config_root );

  $base_path = $config_root . '/' . us3_dbinst_config_base_filename();
  if ( !is_file( $base_path ) )
  {
    check_fail( 'base file exists', $base_path );

    /* A base for another contract version is the likely upgrade mistake. */
    foreach ( glob( $config_root . '/dbinst-base.v*.php' ) ?: array() as $other )
      check_warn( 'base file version', 'found ' . basename( $other )
                  . ', this code wants ' . us3_dbinst_config_base_filename() );
  }
  else
  {
    check_pass( 'base file exists', $base_path );
    check_writable_mode( $base_path, 'base file' );

    try
    {
      $base_values = us3_dbinst_config_load_base( $config_root );
      check_pass( 'base validates against the v'
                  . us3_dbinst_config_contract_version() . ' contract',
                  count( $base_values ) . ' values' );

      ## The shipped base template's own
      ## placeholder values ('CHANGE-ME: your organization's name', etc.)
      ## are valid strings as far as the v1 contract's own type-checking
      ## is concerned, so an unedited base passes every check above this
      ## one and renders every page with the literal placeholder text --
      ## nothing here ever flagged that until now.
      foreach ( check_base_placeholder_fields( $base_values ) as $key => $value )
      {
        $value === null
          ? check_pass( "base $key is configured", (string) $base_values[ $key ] )
          : check_fail( "base $key is configured", "still the shipped placeholder: $value" );
      }

      foreach ( array( 'submit_dir', 'class_dir' ) as $key )
      {
        $dir = $base_values[ $key ];
        is_dir( $dir )
          ? check_pass( "base $key exists", $dir )
          : check_warn( "base $key exists", "not a directory: $dir" );
      }

      $dbinst_root = rtrim( $base_values[ 'dbinst_root' ], '/' );
      is_dir( $dbinst_root )
        ? check_pass( 'base dbinst_root exists', $dbinst_root )
        : check_fail( 'base dbinst_root exists', "not a directory: $dbinst_root" );

      /* Configuration under the dbinst root is inside the served tree. */
      if ( strpos( realpath( $config_root ) . '/', $dbinst_root . '/' ) === 0 )
        check_fail( 'base is outside the served tree',
                    "$config_root is under $dbinst_root" );
      else
        check_pass( 'base is outside the served tree' );
    }
    catch ( RuntimeException $e )
    {
      check_fail( 'base validates', $e->getMessage() );
    }
  }

  $instances_dir = $config_root . '/instances';
  if ( !is_dir( $instances_dir ) )
    check_fail( 'instances directory exists', $instances_dir );
  else
  {
    check_pass( 'instances directory exists', $instances_dir );

    /*
     * Expected 2750 us3:<web group>. Overlays are PHP that us3 later includes,
     * so a group- or world-writable directory lets the web tier replace them.
     */
    $perms = @fileperms( $instances_dir ) & 07777;
    $group = @filegroup( $instances_dir );
    $entry = function_exists( 'posix_getgrgid' ) ? posix_getgrgid( $group ) : false;
    $printable = sprintf( '%04o owner=%s group=%s', $perms, check_owner( $instances_dir ),
                          $entry ? $entry[ 'name' ] : $group );

    if ( $perms & 0022 )
      check_fail( 'instances directory permissions', "writable beyond its owner ($printable)" );
    elseif ( function_exists( 'posix_getpwnam' ) && posix_getpwnam( 'us3' ) &&
             check_owner( $instances_dir ) !== 'us3' )
      check_fail( 'instances directory permissions', "not owned by us3 ($printable)" );
    elseif ( $perms !== 02750 )
      check_warn( 'instances directory permissions', "expected 2750 ($printable)" );
    elseif ( isset( $base_path ) && is_file( $base_path ) && @filegroup( $base_path ) !== $group )
      check_warn( 'instances directory permissions', "group differs from the base file's ($printable)" );
    else
      check_pass( 'instances directory permissions', $printable );
  }
}

/* ----------------------------------------------------------- credentials */

check_section( 'Credentials' );

if ( $credentials === '' )
  check_fail( 'credential file resolved',
              'no us3 account found and no --credentials-file given' );
elseif ( !is_file( $credentials ) )
  check_fail( 'credential file exists', $credentials );
elseif ( !is_readable( $credentials ) )
  check_fail( 'credential file readable by this account', $credentials );
else
{
  check_pass( 'credential file exists', $credentials );
  check_secret_mode( $credentials, 'credential file' );

  $parsed = @parse_ini_file( $credentials, true );
  if ( !is_array( $parsed ) )
    check_fail( 'credential file parses', $credentials );
  elseif ( !isset( $parsed[ 'gfac' ][ 'password' ] ) ||
           !is_string( $parsed[ 'gfac' ][ 'password' ] ) ||
           $parsed[ 'gfac' ][ 'password' ] === '' )
    check_fail( 'credential file has a job-tracking database password',
                'migrated instances fail every request without it' );
  else
    check_pass( 'credential file has a job-tracking database password' );

  /*
   * The file is resolved from the us3 account's home while web requests
   * usually run as another account. A legacy config.php degraded quietly when
   * the web account could not read it; a migrated instance fails outright, so
   * this is worth naming rather than leaving to discovery.
   */
  $mode = check_mode( $credentials );
  if ( $mode !== null && !( $mode & 0040 ) )
    check_warn( 'credential file readable by the web account',
                sprintf( 'mode %04o is owner-only; confirm the web account is '
                         . 'the owner (%s)', $mode, check_owner( $credentials ) ) );
  else
    check_warn( 'credential file readable by the web account',
                'verify from the web account; this check runs as '
                . ( function_exists( 'posix_geteuid' )
                    ? check_owner( $credentials ) . '-readable, uid '
                      . posix_geteuid() : 'an unknown uid' ) );
}

/* ---------------------------------------------------- credential backups */

/*
 * Whether a file name is a backup copy of a file that holds credentials:
 * config.php (global_config.php, listen-config.php and an instance's
 * <instance>.config.php.legacy-<time> too) or an .ini file. 'served' when the
 * web server sends it as plain text, 'executed' when Apache hands it to PHP
 * instead (see check_php_runs(); $php and $dir as there), and '' for any
 * other name, the live files and the shipped .template files included.
 *
 * A backup name is the file's name with anything after it (~, .bak, .orig,
 * .save, .swp, a date, a number, emacs' .~1~), or an editor's autosave
 * (#config.php#) or swap file (.config.php.swp) of one. dbutils'
 * webroot_backups.php has the same rule for the tool that moves these copies
 * out of the web root; keep the two in step.
 */
function check_credential_backup_kind( $name, $php = null, $dir = '' )
{
  $name       = (string) $name;
  $credential = 'config\.php|\.ini(?![a-z0-9])';

  if ( preg_match( '/^#(.+)#$/s', $name, $m ) || preg_match( '/^\.(.+)\.sw[a-p]$/is', $name, $m ) )
  {
    if ( !preg_match( "/$credential/i", $m[ 1 ] ) )
      return '';
  }
  /* The live file has nothing after its name. */
  elseif ( !preg_match( "/($credential)(.+)$/is", $name, $m ) )
    return '';
  elseif ( strcasecmp( $m[ 2 ], '.template' ) === 0
           || strcasecmp( $name, 'config.php.base-overlay-candidate' ) === 0 )
    return '';

  return check_php_runs( $name, $php, $dir ) ? 'executed' : 'served';
}

/*
 * Whether Apache hands a file named $name in directory $dir to PHP rather
 * than sending it: one of the PHP handler sections in $php (the 'php' of
 * check_apache_backup_facts()) matches the name and applies to $dir. Where
 * Apache's configuration could not be read ($php null), only a name that ends
 * in .php: every PHP handler covers those (RHEL's php.conf \.(php|phar)$,
 * Debian's \.ph(ar|p|tml)$, an FPM pool's \.php$), and Apache's expressions
 * are case-sensitive.
 */
function check_php_runs( $name, $php, $dir )
{
  if ( $php === null )
    return (bool) preg_match( '/\.php$/', $name );
  foreach ( $php as $handler )
    if ( @preg_match( "\x01" . $handler[ 0 ] . "\x01", $name ) === 1
         && check_apache_dirs_cover( $handler[ 1 ], $dir ) )
      return true;
  return false;
}

/*
 * Run a command: its standard output, standard error and exit status. Both
 * pipes are read as they fill, so neither blocks the command.
 */
function check_run( $command )
{
  $process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
  if ( !is_resource( $process ) )
    return array( '', "could not run $command", -1 );

  $text = array( 1 => '', 2 => '' );
  $open = array( 1 => $pipes[ 1 ], 2 => $pipes[ 2 ] );
  while ( $open )
  {
    $read  = array_values( $open );
    $write = null;
    $error = null;
    if ( stream_select( $read, $write, $error, null ) === false )
      break;
    foreach ( $read as $stream )
    {
      $fd    = array_search( $stream, $open, true );
      $chunk = fread( $stream, 65536 );
      if ( $chunk !== false && $chunk !== '' )
        $text[ $fd ] .= $chunk;
      elseif ( feof( $stream ) )
      {
        fclose( $stream );
        unset( $open[ $fd ] );
      }
    }
  }
  foreach ( $open as $stream )
    fclose( $stream );

  return array( $text[ 1 ], $text[ 2 ], proc_close( $process ) );
}

function check_not_root()
{
  return function_exists( 'posix_geteuid' ) && posix_geteuid() !== 0;
}

/* Whether $path is $dir or under it. */
function check_path_within( $path, $dir )
{
  return $path === $dir || strpos( $path, rtrim( $dir, '/' ) . '/' ) === 0;
}

/*
 * The backup copies of credential files that the web server sends as plain
 * text from $root, sorted, each at the path it is served from. find rather
 * than a PHP directory walk: it tells files from directories by the directory
 * entries alone, so a web root with a large data directory is scanned without
 * a stat of every file in it. .git directories are skipped. Apache follows a
 * symbolic link to a directory, so the scan does too: the directory it leads
 * to is scanned as part of the web root, unless it holds the web root itself
 * (a link to / or to a parent), which is reported instead. $extra are more
 * directories to scan as served (the common directory global_config.php is
 * in). A file reached at more than one path is listed once, at its path under
 * $root where it has one. $php is the PHP handler, as
 * check_credential_backup_kind() takes it. $errors gets what kept
 * the scan from being whole: find's complaints (a directory this account
 * cannot read) and links not followed.
 */
function check_webroot_credential_backups( $root, &$errors = null, $php = null, $extra = array() )
{
  $scan  = array( 'root' => rtrim( $root, '/' ), 'top' => realpath( $root ), 'php' => $php,
                  'queue' => array( rtrim( $root, '/' ) ), 'scanned' => array(), 'found' => array(),
                  'errors' => array() );
  $later = array();   /* the extra directories, scanned once all that the web root leads to has been */
  foreach ( $extra as $dir )
    if ( file_exists( $dir ) )
      $later[] = rtrim( $dir, '/' );
  while ( $scan[ 'queue' ] || $later )
  {
    $dir = $scan[ 'queue' ] ? array_shift( $scan[ 'queue' ] ) : array_shift( $later );
    if ( check_scan_wanted( $scan, $dir ) )
      check_scan_dir( $scan, $dir );
  }
  $errors = $scan[ 'errors' ];
  $paths  = array();
  foreach ( $scan[ 'found' ] as $rank )
    $paths[] = substr( $rank, 1 );
  sort( $paths );
  return $paths;
}

/*
 * Whether check_webroot_credential_backups() scans $dir: not when it is in a
 * directory already scanned, nor when it holds the web root (an error then),
 * nor past 100 directories (an error too).
 */
function check_scan_wanted( &$scan, $dir )
{
  $real = realpath( $dir );
  if ( $real === false )
  {
    $scan[ 'errors' ][] = "$dir could not be resolved";
    return false;
  }
  foreach ( $scan[ 'scanned' ] as $done )
    if ( check_path_within( $real, $done ) )
      return false;
  if ( $scan[ 'top' ] !== false && $real !== $scan[ 'top' ] && check_path_within( $scan[ 'top' ], $real ) )
  {
    $scan[ 'errors' ][] = "$dir leads to $real, which holds the web root; not scanned";
    return false;
  }
  if ( count( $scan[ 'scanned' ] ) >= 100 )
  {
    $scan[ 'errors' ][] = "more than 100 linked directories; $dir not scanned";
    return false;
  }
  $scan[ 'scanned' ][] = $real;
  return true;
}

/*
 * check_webroot_credential_backups() for one directory: its copies into
 * 'found', keyed by the real directory and the name, its links to directories
 * onto 'queue'.
 */
function check_scan_dir( &$scan, $dir )
{
  list( $out, $err, $rc ) = check_run(
      'find -H ' . escapeshellarg( $dir )
    . " -type d -name .git -prune -o -type l -printf 'l%p\\0' -o -type f"
    . " \\( -iname '*config.php?*' -o -iname '*.ini?*' -o -name '#*#' -o -iname '.*.sw?' \\) -printf 'f%p\\0'" );
  if ( $rc !== 0 )
  {
    $lines = array_values( array_filter( array_map( 'trim', explode( "\n", $err ) ), 'strlen' ) );
    $scan[ 'errors' ] = array_merge( $scan[ 'errors' ], $lines ? $lines : array( "find exited with status $rc" ) );
  }
  foreach ( explode( "\0", $out ) as $entry )
  {
    if ( $entry === '' )
      continue;
    $path = substr( $entry, 1 );
    if ( $entry[ 0 ] === 'l' && is_dir( $path ) )
    {
      $scan[ 'queue' ][] = $path;
      continue;
    }
    if ( check_credential_backup_kind( basename( $path ), $scan[ 'php' ], dirname( $path ) ) !== 'served' || !is_file( $path ) )
      continue;
    /* Named by its path under the web root where it has one, so that every scan names it alike */
    $key  = realpath( dirname( $path ) ) . '/' . basename( $path );
    $rank = ( check_path_within( $path, $scan[ 'root' ] ) ? '0' : '1' ) . $path;
    if ( !isset( $scan[ 'found' ][ $key ] ) || strcmp( $rank, $scan[ 'found' ][ $key ] ) < 0 )
      $scan[ 'found' ][ $key ] = $rank;
  }
}

$GLOBALS[ 'check_backups_reported' ] = array();

/*
 * One FAIL for each backup copy, under one name that uslims_upgrade.php's last
 * step recognizes. The path only, never the contents.
 */
function check_credential_backup_fail( $path )
{
  $real = realpath( dirname( $path ) );
  $key  = ( $real === false ? dirname( $path ) : $real ) . '/' . basename( $path );
  if ( isset( $GLOBALS[ 'check_backups_reported' ][ $key ] ) )
    return;
  $GLOBALS[ 'check_backups_reported' ][ $key ] = true;
  check_fail( 'no credential backups in the web root', $path );
}

/* An unnumbered line under the report's last check, such as what to do about it. */
function check_hint( $text )
{
  if ( $GLOBALS[ 'check_quiet' ] && $GLOBALS[ 'check_section' ] !== '' )
  {
    echo "\n== " . $GLOBALS[ 'check_section' ] . "\n";
    $GLOBALS[ 'check_section' ] = '';
  }
  echo '         ' . str_replace( "\n", "\n         ", wordwrap( $text, 70 ) ) . "\n";
}

/* ------------------------------------------------- Apache's configuration */

/* An Apache argument without its quotes. */
function check_apache_unquote( $arg )
{
  $arg = trim( (string) $arg );
  if ( strlen( $arg ) >= 2 && ( $arg[ 0 ] === '"' || $arg[ 0 ] === "'" ) && substr( $arg, -1 ) === $arg[ 0 ] )
    return substr( $arg, 1, -1 );
  return $arg;
}

/*
 * The expression of the general backup rule dbutils' uslims_upgrade.php step 7
 * installs (webroot_deny_backups_regex() there; keep the two in step): names
 * ending in ~, .bak, .orig, .save or .swp, or starting or ending with #, in
 * any case, whatever the file holds.
 */
define( 'CHECK_DENY_BACKUPS_REGEX', '(?i)(^#|#$|~$|\.(bak|orig|save|swp)$)' );

/*
 * Whether a <FilesMatch> expression is the general backup rule. No probe of
 * names can show that another expression covers every backup name: one limited
 * to config.php's names passes any probe built on config.php and leaves
 * airavata-client-properties.ini.bak served. So any other expression is
 * coverage that cannot be established, and does not count.
 */
function check_apache_regex_is_general( $regex )
{
  return $regex === CHECK_DENY_BACKUPS_REGEX;
}

/*
 * Whether a <FilesMatch> expression looks like a backup rule: it refuses
 * config.php~ and no ordinary file. Such a rule that is not the general one is
 * named in the WARN, as not counting.
 */
function check_apache_regex_names_backups( $regex )
{
  $pattern = "\x01" . $regex . "\x01";
  if ( @preg_match( $pattern, 'config.php~' ) !== 1 )
    return false;
  foreach ( array( 'config.php', 'index.php', 'style.css' ) as $name )
    if ( @preg_match( $pattern, $name ) !== 0 )
      return false;
  return true;
}

/*
 * The files Apache reads, from httpd -t -D DUMP_INCLUDES (or apache2ctl's):
 * path, line and children each, in its order, where line is the line of the
 * including file that read it and children are the indexes of the files it
 * includes. The first is the main configuration file.
 */
function check_apache_include_tree( $dump )
{
  $nodes  = array();
  $parent = array();   /* depth and index of each file the next ones may be included from */
  foreach ( explode( "\n", (string) $dump ) as $line )
  {
    if ( !preg_match( '#^( *)\((\*|\d+)\) (/.*?)\s*$#', $line, $m ) )
      continue;
    $depth = strlen( $m[ 1 ] );
    while ( $parent && $parent[ count( $parent ) - 1 ][ 0 ] >= $depth )
      array_pop( $parent );
    $index   = count( $nodes );
    $nodes[] = array( 'path' => $m[ 3 ], 'line' => $m[ 2 ] === '*' ? 0 : (int) $m[ 2 ], 'children' => array() );
    if ( $parent )
      $nodes[ $parent[ count( $parent ) - 1 ][ 1 ] ][ 'children' ][] = $index;
    elseif ( $index > 0 )
      $nodes[ 0 ][ 'children' ][] = $index;
    $parent[] = array( $depth, $index );
  }
  return $nodes;
}

/*
 * The <FilesMatch> and <Files ~> sections in the files Apache reads, read in
 * its order through the include tree, so that a file included inside a
 * <VirtualHost> is read as part of it. Each: the file, its expression, the
 * directives directly inside it, whether another section is nested in it, and
 * the sections around it, outermost first, each tag in lower case, argument,
 * tag as written. $unread gets the files that could not be read; what they
 * include is read as inside an unknown section.
 */
function check_apache_files_sections( $includes_dump, &$unread = null )
{
  $unread   = array();
  $sections = array();
  $nodes    = check_apache_include_tree( $includes_dump );
  if ( $nodes )
    check_apache_read_sections( $nodes, 0, array(), $sections, $unread );
  return $sections;
}

/* check_apache_files_sections() for file $index of the tree, inside the sections $stack. */
function check_apache_read_sections( $nodes, $index, $stack, &$sections, &$unread )
{
  $node     = $nodes[ $index ];
  $contents = @file_get_contents( $node[ 'path' ] );
  if ( $contents === false )
  {
    $unread[] = $node[ 'path' ];
    $stack[]  = array( 'unread', $node[ 'path' ], '' );
    foreach ( $node[ 'children' ] as $child )
      check_apache_read_sections( $nodes, $child, $stack, $sections, $unread );
    return;
  }
  $children = array();
  foreach ( $node[ 'children' ] as $child )
    $children[ $nodes[ $child ][ 'line' ] ][] = $child;
  foreach ( check_apache_logical_lines( $contents ) as $logical )
  {
    list( $first, $last, $line ) = $logical;
    check_apache_read_line( $line, $node[ 'path' ], $stack, $sections );
    /* What an Include on this line read, inside the sections open here */
    for ( $at = $first; $at <= $last; $at++ )
    {
      foreach ( isset( $children[ $at ] ) ? $children[ $at ] : array() as $child )
        check_apache_read_sections( $nodes, $child, $stack, $sections, $unread );
      unset( $children[ $at ] );
    }
  }
  /* An include the file's lines did not place */
  foreach ( $children as $list )
    foreach ( $list as $child )
      check_apache_read_sections( $nodes, $child, $stack, $sections, $unread );
}

/*
 * A configuration file's directives: first line, last line and text each, a
 * line ending in \ going on in the next (Apache numbers a directive by its
 * last line), without comments and blank lines.
 */
function check_apache_logical_lines( $contents )
{
  $lines   = preg_split( '/\r?\n/', (string) $contents );
  $count   = count( $lines );
  $logical = array();
  $k       = 0;
  while ( $k < $count )
  {
    $first = $k + 1;
    $line  = $lines[ $k ];
    $k++;
    while ( substr( $line, -1 ) === '\\' && $k < $count )
    {
      $line = substr( $line, 0, -1 ) . ' ' . $lines[ $k ];
      $k++;
    }
    $line = trim( $line );
    if ( $line !== '' && $line[ 0 ] !== '#' )
      $logical[] = array( $first, $k, $line );
  }
  return $logical;
}

/*
 * One directive of file $path for check_apache_read_sections(): a section
 * opened or closed on $stack, a <FilesMatch> or <Files ~> added to $sections,
 * or a directive added to the one it is directly in.
 */
function check_apache_read_line( $line, $path, &$stack, &$sections )
{
  $open = $stack ? $stack[ count( $stack ) - 1 ] : null;
  $in   = ( $open !== null && isset( $open[ 3 ] ) ) ? $open[ 3 ] : null;
  if ( preg_match( '#^</\s*[\w:]+\s*>#', $line ) )
  {
    array_pop( $stack );
    return;
  }
  if ( !preg_match( '#^<\s*([\w:]+)(?:\s+(.*?))?\s*>$#', $line, $m ) )
  {
    if ( $in !== null )
      $sections[ $in ][ 'directives' ][] = $line;
    return;
  }
  if ( $in !== null )
    $sections[ $in ][ 'nested' ] = true;
  $tag   = strtolower( $m[ 1 ] );
  $arg   = isset( $m[ 2 ] ) ? $m[ 2 ] : '';
  $entry = array( $tag, $arg, $m[ 1 ] );
  $regex = null;
  if ( $tag === 'filesmatch' )
    $regex = check_apache_unquote( $arg );
  elseif ( $tag === 'files' && preg_match( '/^~\s*(.+)$/', trim( $arg ), $f ) )
    $regex = check_apache_unquote( $f[ 1 ] );
  if ( $regex !== null )
  {
    $entry[ 3 ]  = count( $sections );
    $sections[] = array( 'file' => $path, 'regex' => $regex, 'directives' => array(),
                         'nested' => false, 'stack' => $stack );
  }
  $stack[] = $entry;
}

/* The modules httpd -t -D DUMP_MODULES lists as loaded (rewrite_module, ...). */
function check_apache_loaded_modules( $dump )
{
  preg_match_all( '/^\s*(\w+_module)\s+\((?:static|shared)\)/m', (string) $dump, $m );
  return $m[ 1 ];
}

/*
 * Whether <IfModule $arg> holds: the module, by its name (ssl_module) or its
 * source file's (mod_ssl.c), is loaded, or with ! is not.
 */
function check_apache_ifmodule_holds( $arg, $modules )
{
  $name = check_apache_unquote( $arg );
  $not  = substr( $name, 0, 1 ) === '!';
  $name = ltrim( $not ? substr( $name, 1 ) : $name );
  if ( preg_match( '/^mod_(\w+)\.c$/', $name, $m ) )
    $name = $m[ 1 ] . '_module';
  elseif ( preg_match( '/^(prefork|worker|event)\.c$/', $name, $m ) )
    $name = 'mpm_' . $m[ 1 ] . '_module';
  elseif ( $name === 'core.c' )
    $name = 'core_module';
  elseif ( $name === 'http_core.c' )
    $name = 'http_module';
  return in_array( $name, $modules, true ) !== $not;
}

/*
 * Where the sections around a rule ($stack, as check_apache_files_sections()
 * gives it) let it apply: the <Directory> and <DirectoryMatch> sections among
 * them, as tag and argument, which check_apache_dirs_cover() checks for a
 * given directory; and why it does not apply to every request for a file
 * there, '' when it does. Besides those, only an <IfModule> that holds leaves
 * a rule in force for every request: a <VirtualHost> confines it to that
 * virtual host, <If>, <Location> and the like to some requests, and
 * <IfDefine> and <IfVersion> depend on how Apache is started. $modules null:
 * <IfModule> is not known.
 */
function check_apache_scope( $stack, $modules )
{
  $dirs = array();
  foreach ( $stack as $section )
  {
    list( $tag, $arg, $written ) = $section;
    if ( $tag === 'directory' || $tag === 'directorymatch' )
      $dirs[] = array( $tag, $arg );
    elseif ( $tag === 'unread' )
      return array( $dirs, "included from $arg, which could not be read" );
    elseif ( $tag !== 'ifmodule' || $modules === null || !check_apache_ifmodule_holds( $arg, $modules ) )
      return array( $dirs, "inside <$written" . ( $arg === '' ? '' : " $arg" ) . '>' );
  }
  return array( $dirs, '' );
}

/*
 * Whether <Directory> and <DirectoryMatch> sections ($dirs, as
 * check_apache_scope() gives them) all apply to the files in directory $dir;
 * with $tree, in every directory under it too. A <Directory> applies at and
 * below its path; a regular expression is tried on the directory's path (and,
 * for $tree, on one below it).
 */
function check_apache_dirs_cover( $dirs, $dir, $tree = false )
{
  $dir = rtrim( $dir, '/' );
  foreach ( $dirs as $section )
  {
    list( $tag, $arg ) = $section;
    $arg = check_apache_unquote( $arg );
    if ( $tag === 'directorymatch' || preg_match( '/^~\s*(.+)$/', $arg, $m ) )
    {
      $regex = $tag === 'directorymatch' ? $arg : check_apache_unquote( $m[ 1 ] );
      foreach ( $tree ? array( "$dir/", "$dir/a/b/" ) : array( "$dir/" ) as $path )
        if ( @preg_match( "\x01" . $regex . "\x01", $path ) !== 1 )
          return false;
      continue;
    }
    $at = rtrim( $arg, '/' );
    if ( $at === '' )
      continue;
    for ( $path = $dir; $path !== $at && !fnmatch( $at, $path, FNM_PATHNAME ); $path = dirname( $path ) )
      if ( $path === '/' || $path === '.' || $path === '' )
        return false;
  }
  return true;
}

/*
 * What Apache's configuration does with backup names and with PHP, from the
 * sections check_apache_files_sections() read and the loaded modules
 * ($modules null when not known):
 *   'deny' file, dirs, why (as check_apache_scope() gives them) and general
 *          for each rule that refuses backup names: Require all denied (or
 *          2.2's Deny from all) and nothing that lets another request in,
 *          directly in a <FilesMatch> (or <Files ~>) whose expression looks
 *          like a backup rule; general: the expression is the general rule
 *   'php'  expression and dirs for each section that hands the files it
 *          matches to PHP (SetHandler application/x-httpd-php, or an FPM
 *          pool's proxy:...fcgi://) in every request there; a handler set
 *          with AddHandler or AddType is not read, so it never makes a copy
 *          count as run by PHP
 */
function check_apache_backup_facts( $sections, $modules )
{
  $facts = array( 'deny' => array(), 'php' => array() );
  foreach ( $sections as $section )
  {
    if ( $section[ 'nested' ] )
      continue;
    list( $dirs, $why ) = check_apache_scope( $section[ 'stack' ], $modules );
    $denied   = false;
    $let_in   = false;
    $handler  = null;
    foreach ( $section[ 'directives' ] as $line )
    {
      if ( preg_match( '/^(Require\s+all\s+denied|Deny\s+from\s+all)\s*$/i', $line ) )
        $denied = true;
      elseif ( preg_match( '/^(Require|Allow|Satisfy)\b/i', $line ) )
        $let_in = true;
      elseif ( preg_match( '/^SetHandler\s+(.+)$/i', $line, $m ) )
        $handler = check_apache_unquote( $m[ 1 ] );
    }
    if ( $denied && !$let_in && check_apache_regex_names_backups( $section[ 'regex' ] ) )
      $facts[ 'deny' ][] = array( $section[ 'file' ], $dirs, $why,
                                  check_apache_regex_is_general( $section[ 'regex' ] ) );
    if ( $why === '' && $handler !== null
         && preg_match( '#^(application/x-httpd-php|proxy:.*fcgi://.*)$#i', $handler ) )
      $facts[ 'php' ][] = array( $section[ 'regex' ], $dirs );
  }
  return $facts;
}

/*
 * Apache's configuration, read once with the first of httpd and apache2ctl
 * here: check_apache_backup_facts() with 'command' and 'unread' (files that
 * could not be read) added, or a string saying why it could not be read.
 * Apache's own list of the files it loads needs root where only root can read
 * the TLS key.
 */
function check_apache_facts()
{
  static $facts = null;
  if ( $facts !== null )
    return $facts;

  $apache = '';
  foreach ( array( '/usr/sbin/httpd', '/usr/bin/httpd', '/usr/sbin/apache2ctl' ) as $candidate )
    if ( is_executable( $candidate ) ) { $apache = $candidate; break; }
  if ( $apache === '' )
    return $facts = 'no Apache here (httpd, apache2ctl)';

  list( $dump, $dump_err, $dump_rc ) = check_run( escapeshellarg( $apache ) . ' -t -D DUMP_INCLUDES' );
  if ( $dump_rc !== 0 )
    return $facts = "could not read Apache's configuration: "
                  . strtok( trim( $dump_err !== '' ? $dump_err : $dump ) . "\n", "\n" )
                  . ( check_not_root() ? ' (run as root)' : '' );
  list( $mods, , $mods_rc ) = check_run( escapeshellarg( $apache ) . ' -t -D DUMP_MODULES' );

  $sections = check_apache_files_sections( $dump, $unread );
  $facts    = check_apache_backup_facts( $sections, $mods_rc === 0 ? check_apache_loaded_modules( $mods ) : null );
  $facts[ 'command' ] = $apache;
  $facts[ 'unread' ]  = $unread;
  return $facts;
}

/* The PHP handler sections, as check_credential_backup_kind() takes them: null when not known. */
function check_php_handler()
{
  $facts = check_apache_facts();
  return is_array( $facts ) ? $facts[ 'php' ] : null;
}

/*
 * The credential files' copies in one instance docroot. Each one the web
 * server sends as text is a FAIL. One that Apache hands to PHP instead is a
 * WARN, as before: it belongs outside the web root too. Paths only, never
 * contents.
 */
function check_docroot_config_copies( $dir, $instance, $config_root )
{
  $dir      = rtrim( $dir, '/' );
  $served   = array();
  $executed = array();
  foreach ( @scandir( $dir ) ?: array() as $name )
  {
    $path = "$dir/$name";
    if ( !is_file( $path ) )
      continue;
    $kind = check_credential_backup_kind( $name, check_php_handler(), $dir );
    if ( $kind === 'served' )
      $served[] = $path;
    elseif ( $kind === 'executed' )
      $executed[] = $path;
  }

  foreach ( $served as $path )
    check_credential_backup_fail( $path );

  $label = "$instance docroot has no config.php copies";
  if ( $executed )
    check_warn( $label, count( $executed ) . ' found, e.g. ' . $executed[0]
                . ' -- move them under ' . $config_root . '/instances, outside the web root' );
  elseif ( !$served )
    check_pass( $label );
}

/* -------------------------------------------------------------- instances */

check_section( 'Instances' );

$overlays = array();
foreach ( glob( $config_root . '/instances/*.php' ) ?: array() as $path )
  $overlays[] = basename( $path, '.php' );

if ( $only )
  $overlays = array_values( array_intersect( $overlays, $only ) );

if ( !$overlays )
  check_warn( 'migrated instances found',
              'none; every instance is still on a legacy config.php' );

$copy_checked = array();
foreach ( $overlays as $instance )
{
  check_section( "Instance $instance" );
  $overlay_path = $config_root . '/instances/' . $instance . '.php';
  check_secret_mode( $overlay_path, 'overlay' );

  /* The loader refuses a second instance per process, so isolate each one. */
  $probe = check_subprocess(
      "<?php\n"
    . 'define(' . var_export( 'US3_DBINST_CONFIG_ROOT', true ) . ', '
    . var_export( $config_root, true ) . ");\n"
    . 'define(' . var_export( 'US3_DBINST_CREDENTIALS_FILE', true ) . ', '
    . var_export( $credentials, true ) . ");\n"
    . 'require ' . var_export( __DIR__ . '/../lib/dbinst_config_loader.php', true ) . ";\n"
    . '$v = us3_dbinst_config_load(' . var_export( $instance, true ) . ", null, true);\n"
      /* Names and paths only. Nothing here may carry a credential. */
    . "echo json_encode(array(\n"
    . "  'dbname' => \$v['dbname'], 'dbhost' => \$v['dbhost'],\n"
    . "  'full_path' => \$v['full_path'], 'data_dir' => \$v['data_dir'],\n"
    . "  'org_site' => \$v['org_site'],\n"
    . "  'has_globaldbpasswd' => \$v['globaldbpasswd'] !== '',\n"
    . "));\n" );

  if ( !$probe[ 'ok' ] )
  {
    check_fail( 'effective configuration loads', $probe[ 'error' ] );
    continue;
  }

  $effective = $probe[ 'data' ];
  check_pass( 'effective configuration loads',
              'db=' . $effective[ 'dbname' ] . ' site=' . $effective[ 'org_site' ] );

  $effective[ 'dbname' ] === $instance
    ? check_pass( 'database name matches the instance' )
    : check_fail( 'database name matches the instance',
                  $effective[ 'dbname' ] . " != $instance" );

  $effective[ 'has_globaldbpasswd' ]
    ? check_pass( 'global database password resolved' )
    : check_fail( 'global database password resolved', 'empty' );

  foreach ( array( 'full_path' => 'FAIL', 'data_dir' => 'FAIL' ) as $key => $severity )
  {
    $dir = $effective[ $key ];
    if ( !is_dir( $dir ) )
      check_fail( "$key exists", $dir );
    elseif ( $key === 'data_dir' && !is_writable( $dir ) )
      check_warn( "$key writable", "not writable by this account: $dir" );
    else
      check_pass( "$key exists", $dir );
  }

  /* The shim, and the marker gridctl/submitctl.php greps for. */
  check_docroot_config_copies( $effective[ 'full_path' ], $instance, $config_root );
  $copy_checked[ realpath( $effective[ 'full_path' ] ) ] = true;
  $config_php = rtrim( $effective[ 'full_path' ], '/' ) . '/config.php';
  if ( !is_file( $config_php ) )
  {
    check_fail( 'config.php present', $config_php );
    continue;
  }

  $source = (string) file_get_contents( $config_php );
  $is_shim = strpos( $source, 'us3_dbinst_config_bootstrap' ) !== false;

  check_pass( 'config.php present',
              $is_shim ? 'base+overlay shim' : 'legacy complete file' );

  if ( strpos( $source, '$is_cli' ) === false )
    check_fail( 'config.php declares $is_cli literally',
                'submitctl.php greps for it and skips instances without it' );
  else
    check_pass( 'config.php declares $is_cli literally' );

  if ( $is_shim )
  {
    if ( strpos( $source, var_export( $instance, true ) ) === false )
      check_fail( 'shim names this instance', $config_php );
    else
      check_pass( 'shim names this instance' );

    $loader = rtrim( $effective[ 'full_path' ], '/' ) . '/lib/dbinst_config_loader.php';
    if ( !is_file( $loader ) )
      check_fail( 'instance ships a loader', $loader );
    else
    {
      $declared = @file_get_contents( $loader );
      if ( preg_match( '/function\s+us3_dbinst_config_contract_version\s*\(\s*\)'
                       . '\s*\{\s*return\s+(\d+)\s*;/', (string) $declared, $m ) )
      {
        (int) $m[ 1 ] === us3_dbinst_config_contract_version()
          ? check_pass( 'instance loader contract version', 'v' . $m[ 1 ] )
          : check_fail( 'instance loader contract version',
                        'instance is v' . $m[ 1 ] . ', base is v'
                        . us3_dbinst_config_contract_version() );
      }
      else
        check_fail( 'instance loader declares a contract version', $loader );
    }
  }
  else
    check_warn( 'instance is migrated',
                'an overlay exists but config.php is still the legacy file' );


  if ( $deep )
  {
    $connect = check_subprocess(
        "<?php\n"
      . 'define(' . var_export( 'US3_DBINST_CONFIG_ROOT', true ) . ', '
      . var_export( $config_root, true ) . ");\n"
      . 'define(' . var_export( 'US3_DBINST_CREDENTIALS_FILE', true ) . ', '
      . var_export( $credentials, true ) . ");\n"
      . 'require ' . var_export( __DIR__ . '/../lib/dbinst_config_loader.php', true ) . ";\n"
      . '$v = us3_dbinst_config_load(' . var_export( $instance, true ) . ", null, true);\n"
      . "\$r = array('instance' => false, 'global' => false);\n"
      . "foreach (array('instance' => array('dbhost','dbusername','dbpasswd','dbname'),\n"
      . "               'global' => array('globaldbhost','globaldbuser','globaldbpasswd','globaldbname'))\n"
      . "         as \$which => \$k) {\n"
      . "  try { \$c = @mysqli_connect(\$v[\$k[0]], \$v[\$k[1]], \$v[\$k[2]], \$v[\$k[3]]);\n"
      . "        \$r[\$which] = (bool) \$c; if (\$c) mysqli_close(\$c); }\n"
      . "  catch (Throwable \$e) { \$r[\$which] = false; }\n"
      . "}\n"
      . "echo json_encode(\$r);\n" );

    if ( !$connect[ 'ok' ] )
      check_fail( 'database connections', $connect[ 'error' ] );
    else
    {
      $connect[ 'data' ][ 'instance' ]
        ? check_pass( 'instance database connects', $effective[ 'dbname' ] )
        : check_fail( 'instance database connects', $effective[ 'dbname' ]
                      . ' on ' . $effective[ 'dbhost' ] );
      $connect[ 'data' ][ 'global' ]
        ? check_pass( 'global database connects' )
        : check_fail( 'global database connects', 'job-tracking database' );
    }
  }
}

/* ------------------------------------------------- unmigrated instances */

/*
 * Most instances are still on a complete config.php, and they can be broken by
 * an upgrade too. The one thing worth asserting without executing them is the
 * marker gridctl/submitctl.php greps for: an instance whose config.php lacks a
 * literal $is_cli is skipped by the submission daemon, and nothing surfaces
 * that in the web UI or the job logs.
 */
check_section( 'Unmigrated instances' );

$dbinst_root = '';
if ( isset( $options[ 'dbinst-root' ] ) )
  $dbinst_root = rtrim( $options[ 'dbinst-root' ], '/' );
elseif ( is_array( $base_values ) )
  $dbinst_root = rtrim( $base_values[ 'dbinst_root' ], '/' );
else
  foreach ( array( '/srv/www/htdocs/uslims3', '/var/www/html/uslims3' ) as $candidate )
    if ( is_dir( $candidate ) ) { $dbinst_root = $candidate; break; }

if ( $dbinst_root === '' || !is_dir( $dbinst_root ) )
  check_warn( 'dbinst root located',
              'pass --dbinst-root=PATH to check instances that are not migrated' );
else
{
  check_pass( 'dbinst root located', $dbinst_root );
  $legacy = 0;

  $docroots = glob( $dbinst_root . '/uslims3_*', GLOB_ONLYDIR ) ?: array();
  foreach ( glob( $dbinst_root . '/*/config.php' ) ?: array() as $config_php )
    $docroots[] = dirname( $config_php );
  if ( is_file( $dbinst_root . '/config.php' ) )
    $docroots[] = $dbinst_root;

  foreach ( array_unique( $docroots ) as $dir )
  {
    $instance = $dir === $dbinst_root ? 'default' : basename( $dir );

    /* newlims is the metadata application and uslims3_data the shared submit area. */
    if ( in_array( $instance, array( 'newlims', 'uslims3_newlims', 'uslims3_data' ), true ) )
      continue;
    if ( $only && !in_array( $instance, $only, true ) )
      continue;
    if ( !isset( $copy_checked[ realpath( $dir ) ] ) )
      check_docroot_config_copies( $dir, $instance, $config_root );
    // Inspect copy names for any docroot. Execute legacy configuration only
    // for the conventional instance checkouts covered by the existing scan.
    if ( in_array( $instance, $overlays, true ) || strpos( $instance, 'uslims3_' ) !== 0 )
      continue;

    $config_php = $dir . '/config.php';
    if ( !is_file( $config_php ) )
    {
      check_fail( "$instance config.php present", $config_php );
      continue;
    }

    $source = (string) file_get_contents( $config_php );

    /*
     * A shim with no overlay behind it is the one state that looks unmigrated
     * from here but is not: every request to the instance fatals in the loader.
     * Classifying by the file's content rather than by the overlay's presence
     * is what tells the two apart.
     */
    if ( strpos( $source, 'us3_dbinst_config_bootstrap' ) !== false )
      check_fail( "$instance overlay present",
                  "config.php is a base+overlay shim but $config_root/instances/"
                  . "$instance.php is missing; every request will fail" );
    else
      $legacy++;

    strpos( $source, '$is_cli' ) === false
      ? check_fail( "$instance declares \$is_cli literally",
                    'submitctl.php will skip this instance' )
      : check_pass( "$instance declares \$is_cli literally" );

    $lint = array();
    $code = 0;
    exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $config_php ) . ' 2>&1', $lint, $code );
    $code === 0
      ? check_pass( "$instance config.php parses" )
      : check_fail( "$instance config.php parses", implode( ' ', $lint ) );

    /* The same placeholder scan as the host base, over the values the legacy file sets. */
    if ( $code === 0 && strpos( $source, 'us3_dbinst_config_bootstrap' ) === false )
    {
      $fields = array( 'org_name', 'org_site', 'site_author', 'admin', 'admin_email' );
      $probe  = check_subprocess( '<?php chdir(' . var_export( $dir, true ) . '); $is_cli = true; '
                                  . '@include ' . var_export( $config_php, true ) . '; '
                                  . '$v = array(); foreach ( ' . var_export( $fields, true ) . ' as $f ) if ( isset( $$f ) ) $v[ $f ] = $$f; '
                                  . 'echo json_encode( $v, JSON_INVALID_UTF8_SUBSTITUTE );' );
      if ( !$probe[ 'ok' ] )
        check_warn( "$instance config.php values readable", $probe[ 'error' ] );
      else
      {
        /* A variable the file does not set is named; the others are still scanned. */
        foreach ( array_diff( $fields, array_keys( (array) $probe[ 'data' ] ) ) as $key )
          check_warn( "$instance $key is configured", "config.php does not set \$$key" );
        $present = array_values( array_intersect( $fields, array_keys( (array) $probe[ 'data' ] ) ) );
        foreach ( check_placeholder_fields( (array) $probe[ 'data' ], $present ) as $key => $value )
          if ( $value !== null )
            check_fail( "$instance $key is configured", "still the shipped placeholder: $value" );
      }
    }
  }

  check_pass( 'unmigrated instances scanned', "$legacy on legacy config.php" );
}

/* ------------------------------------------------------ deployment globals */

check_section( 'Deployment globals' );

$global_config = isset( $options[ 'global-config' ] ) ? $options[ 'global-config' ] : '';
if ( $global_config === '' )
{
  foreach ( array( '/srv/www/htdocs/common/global_config.php',
                   '/var/www/html/common/global_config.php' ) as $candidate )
    if ( is_file( $candidate ) ) { $global_config = $candidate; break; }
}

if ( $global_config === '' || !is_file( $global_config ) )
  check_warn( 'global_config.php found',
              'not found; pass --global-config=PATH to check it' );
else
{
  check_pass( 'global_config.php found', $global_config );

  $probe = check_subprocess(
      "<?php\n"
    . 'include ' . var_export( $global_config, true ) . ";\n"
    . "\$globals = array();\n"
    . "foreach (get_defined_vars() as \$k => \$x)\n"
    . "  if (strpos(\$k, 'global_') === 0) \$globals[] = \$k;\n"
    . "echo json_encode(array(\n"
    . "  'globals' => \$globals,\n"
    . "  'clusters' => isset(\$cluster_details) && is_array(\$cluster_details)\n"
    . "                ? \$cluster_details : null,\n"
    . "  'breaker_dir' => isset(\$global_circuit_breaker_dir)\n"
    . "                   ? \$global_circuit_breaker_dir : null,\n"
    . "));\n" );

  if ( !$probe[ 'ok' ] )
    check_fail( 'global_config.php loads', $probe[ 'error' ] );
  else
  {
    check_pass( 'global_config.php loads',
                count( $probe[ 'data' ][ 'globals' ] ) . ' global_* settings' );

    /*
     * Keys retired when remote timeout, retry, and breaker policy moved into
     * remote_exec. A deployment that still sets one is not broken by it, but
     * the operator believes they have configured something that no longer
     * has a reader.
     */
    $retired = array(
      'global_ssh_connect_timeout_seconds', 'global_ssh_command_timeout_seconds',
      'global_ssh_copy_timeout_seconds', 'global_ssh_retries',
      'global_ssh_retry_wait_seconds', 'global_circuit_breaker_failures',
      'global_circuit_breaker_cooldown_seconds', 'global_circuit_breaker_disabled',
      'global_timeout_bin', 'global_cluster_down_after_failures',
    );
    ## Not retired, despite sitting next to those: $global_sbatch_submit_retries
    ## and $global_sbatch_submit_retry_wait_seconds are read by submit_slurm when
    ## sbatch provably never started, and the shipped template sets both, so
    ## listing them here warned about a standard installation's own defaults.
    $found = array_values( array_intersect( $retired, $probe[ 'data' ][ 'globals' ] ) );
    $found
      ? check_warn( 'no retired global keys are set', implode( ', ', $found ) )
      : check_pass( 'no retired global keys are set' );

    /*
     * These are different: remote_exec throws on a cluster entry that still
     * carries one, so every call to that cluster fails.
     */
    $legacy_cluster = array( 'ssh_connect_timeout', 'ssh_command_timeout',
                             'ssh_copy_timeout', 'ssh_retries', 'ssh_retry_wait' );
    $limits = array( 'connect_timeout_seconds' => array( 1, 300 ),
                     'command_timeout_seconds' => array( 1, 3600 ),
                     'copy_timeout_seconds'    => array( 1, 86400 ) );

    $clusters = $probe[ 'data' ][ 'clusters' ];
    if ( !is_array( $clusters ) )
      check_warn( 'cluster_details defined', 'not an array or not defined' );
    else
    {
      $bad = array();
      foreach ( $clusters as $name => $details )
      {
        if ( !is_array( $details ) )
          continue;

        foreach ( $legacy_cluster as $key )
          if ( array_key_exists( $key, $details ) )
            $bad[] = "$name.$key";

        if ( array_key_exists( 'remote_exec_overrides', $details ) )
        {
          $over = $details[ 'remote_exec_overrides' ];
          if ( !is_array( $over ) || $over === array() )
            $bad[] = "$name.remote_exec_overrides must be a non-empty array";
          else
            foreach ( $over as $key => $value )
            {
              if ( !isset( $limits[ $key ] ) )
                $bad[] = "$name.remote_exec_overrides.$key is not a known key";
              elseif ( !is_int( $value ) || $value < $limits[ $key ][ 0 ] ||
                       $value > $limits[ $key ][ 1 ] )
                $bad[] = "$name.remote_exec_overrides.$key out of range";
            }
        }
      }

      $bad
        ? check_fail( 'cluster entries use the current key surface',
                      implode( '; ', $bad ) )
        : check_pass( 'cluster entries use the current key surface',
                      count( $clusters ) . ' clusters' );

      /*
       * cluster_status.php probes each active cluster from its global_config.php
       * entry: the entry's queue, and for a remote entry its status_script (the
       * path of gridctl's status/slurm on the cluster). An entry missing either
       * is skipped with no row written, and the web tier treats a cluster with
       * no row as down. The host's own entry (localhost) falls back to its own
       * checkout's script, so it needs only a queue.
       */
      $unprobed = array();
      foreach ( $clusters as $name => $details ) {
        ## A metascheduler pool derives its status from its members; only real clusters need a probe.
        if ( ! is_array( $details ) || empty( $details[ 'active' ] )
             || ( isset( $details[ 'clusters' ] ) && is_array( $details[ 'clusters' ] ) ) )
          continue;
        $active_count = isset( $active_count ) ? $active_count + 1 : 1;
        $local = isset( $details[ 'localhost' ] )
               && ( is_string( $details[ 'localhost' ] )
                    ? filter_var( $details[ 'localhost' ], FILTER_VALIDATE_BOOLEAN )
                    : (bool) $details[ 'localhost' ] );
        if ( trim( (string) ( isset( $details[ 'queue' ] ) ? $details[ 'queue' ] : '' ) ) === '' )
          $unprobed[] = "$name has no queue";
        elseif ( ! $local
                 && trim( (string) ( isset( $details[ 'status_script' ] ) ? $details[ 'status_script' ] : '' ) ) === '' )
          $unprobed[] = "$name has no status_script";
      }

      if ( empty( $active_count ) )
        check_warn( 'active clusters have a status probe', 'no cluster is active' );
      elseif ( $unprobed )
        check_fail( 'active clusters have a status probe',
                    implode( '; ', $unprobed )
                    . '; cluster_status.php skips it and the web tier greys out a cluster with no cluster_status row' );
      else
        check_pass( 'active clusters have a status probe', $active_count . ' active' );
    }

    /*
     * The breaker is cross-process memory. If the directory is unusable it
     * silently disables itself and every call reverts to per-process retry.
     *
     * State is kept per account in a subdirectory of this one, at 0700 with files
     * at 0600, so the web tier and the us3 daemons do not share a file that
     * decides whether a cluster is contacted. What matters here is only that the
     * parent is writable, since each account creates its own subdirectory.
     */
    $breaker = $probe[ 'data' ][ 'breaker_dir' ];
    if ( $breaker === null )
    {
      /*
       * remote_exec::default_breaker_dir(): ~us3/lims/etc/circuit-breaker, or
       * the BREAKER_DIR constant when there is no us3 account. This used to
       * assume /var/tmp/us3-circuit-breaker, which is the one location the code
       * deliberately avoids, so the tool reported a path nothing would use.
       */
      $us3     = function_exists( 'posix_getpwnam' ) ? @posix_getpwnam( 'us3' ) : false;
      $breaker = ( is_array( $us3 ) && isset( $us3[ 'dir' ] ) ? $us3[ 'dir' ] : '/home/us3' )
                 . '/lims/etc/circuit-breaker';
      check_pass( 'breaker directory owner', "code default ($breaker)" );
    }
    elseif ( preg_match( '#^/var/tmp(/|$)#', $breaker ) )
      /*
       * systemd PrivateTmp gives each service its own /var/tmp, so state written
       * there is invisible to the other side and aged out underneath both.
       */
      check_fail( 'breaker directory owner',
                  "$breaker is under /var/tmp, which PrivateTmp splits per service"
                  . " and tmpfiles ages out; use a path under ~us3/lims/etc" );
    else
      check_warn( 'breaker directory owner',
                  "global_config.php overrides the code default: $breaker" );

    if ( is_dir( $breaker ) )
      is_writable( $breaker )
        ? check_pass( 'breaker directory writable', $breaker )
        : check_fail( 'breaker directory writable',
                      "not writable by this account: $breaker" );
    else
    {
      $parent = dirname( $breaker );
      is_dir( $parent ) && is_writable( $parent )
        ? check_pass( 'breaker directory creatable', "parent $parent is writable" )
        : check_fail( 'breaker directory creatable',
                      "$breaker is absent and $parent is not writable" );
    }
  }
}

/* ------------------------------------------------------------------ web root */

/*
 * Apache's PHP handler runs only names that end in .php, so a config.php~ or a
 * global_config.php.bak is sent as plain text, credentials and all. The whole
 * web root is scanned, not only the instance docroots above: common/ holds
 * global_config.php and the Airavata bridge's .ini, and an operator can leave
 * a copy anywhere. The scan follows links to directories, as Apache does, and
 * scans the directory global_config.php is in as well, wherever it is.
 */
check_section( 'Web root' );

$web_root = '';
$candidates = array();
if ( isset( $options[ 'web-root' ] ) )
  $candidates[] = rtrim( $options[ 'web-root' ], '/' );
else
{
  if ( $dbinst_root !== '' && basename( $dbinst_root ) === 'uslims3' )
    $candidates[] = dirname( $dbinst_root );
  if ( $global_config !== '' && is_file( $global_config ) )
    $candidates[] = dirname( dirname( $global_config ) );
  array_push( $candidates, '/srv/www/htdocs', '/var/www/html' );
}
foreach ( $candidates as $candidate )
  if ( $candidate !== '' && is_dir( $candidate ) ) { $web_root = $candidate; break; }

if ( $web_root === '' )
  check_warn( 'web root located', 'pass --web-root=PATH to scan it for backups of credential files' );
else
{
  check_pass( 'web root located', $web_root );

  $common = ( $global_config !== '' && is_file( $global_config ) ) ? array( dirname( $global_config ) ) : array();
  foreach ( check_webroot_credential_backups( $web_root, $scan_errors, check_php_handler(), $common ) as $path )
    check_credential_backup_fail( $path );

  if ( $scan_errors )
    check_warn( 'web root scanned completely', count( $scan_errors ) . ' error(s), e.g. ' . $scan_errors[ 0 ]
                . ( check_not_root() ? '; run as root' : '' ) );
  elseif ( !$GLOBALS[ 'check_backups_reported' ] )
    check_pass( 'no credential backups in the web root', $web_root );
}

if ( $GLOBALS[ 'check_backups_reported' ] )
  check_hint( 'The web server sends each backup above as plain text. Move them out of the web root, into a '
              . "directory only root can read, with dbutils' uslims_webroot_backups.php --apply." );

/*
 * The scan finds the copies there are now; a rule in Apache keeps the next one
 * from being served. uslims_upgrade.php step 7 installs lims-deny-backups.conf,
 * which refuses names ending in ~, .bak, .orig, .save or .swp, or starting or
 * ending with #, under the web root. Only that general rule counts, and only
 * where it applies to every request for a file under the web root: a rule with
 * another expression may cover only some names (config.php's, say), and one
 * inside a <VirtualHost> leaves the other virtual hosts serving them (see
 * check_apache_scope()). A WARN, not a FAIL: a web server set up another way may refuse them where
 * this cannot see.
 */
if ( $web_root !== '' )
{
  $label = 'web server refuses backup file names';
  $facts = check_apache_facts();
  if ( !is_array( $facts ) )
    check_warn( $label, $facts . "; confirm the web server refuses names ending in ~ under $web_root" );
  else
  {
    $rule_file = '';
    $limits    = array();
    foreach ( $facts[ 'deny' ] as $rule )
    {
      list( $file, $dirs, $why, $general ) = $rule;
      if ( $general && $why === '' && check_apache_dirs_cover( $dirs, $web_root, true ) )
      {
        $rule_file = $file;
        break;
      }
      if ( !$general )
        $limits[] = "$file refuses only the names its own expression matches, so it does not count; only "
                  . CHECK_DENY_BACKUPS_REGEX . ' does';
      elseif ( $why !== '' )
        $limits[] = "$file refuses them only $why";
      else
        $limits[] = "$file refuses them only in directories that leave part of $web_root out";
    }
    $unread = count( $facts[ 'unread' ] );
    $rule_file !== ''
      ? check_pass( $label, $rule_file )
      : check_warn( $label, "no file Apache loads refuses names ending in ~, .bak, .orig, .save or .swp, or starting"
                    . " or ending with #, in every request for a file under $web_root"
                    . ( $limits ? ' (' . implode( '; ', array_unique( $limits ) ) . ')' : '' )
                    . ( $unread ? " ($unread could not be read" . ( check_not_root() ? '; run as root' : '' ) . ')' : '' )
                    . '; uslims_upgrade.php step 7 installs lims-deny-backups.conf' );
  }
}

/* --------------------------------------------------------- dispatch service */

/*
 * The metascheduler dispatch worker runs inside submitctl.php as us3. On disk:
 * its receipt spool and the independent heartbeat check with its cron line.
 * With --deep, as the daemon's own database account from listen-config.php:
 * the worker's heartbeat while one is expected, the gfac and instance dispatch
 * tables (seeing an instance's tables through the gfac connection also shows
 * the one-server requirement holds), and open urgent alert items.
 */
check_section( 'Dispatch service' );

$us3_entry = function_exists( 'posix_getpwnam' ) ? posix_getpwnam( 'us3' ) : false;
$us3_lims  = ( $us3_entry ? $us3_entry[ 'dir' ] : '/home/us3' ) . '/lims';
$us3_bin   = is_file( "$us3_lims/bin/gridctl/listen-config.php" ) ? "$us3_lims/bin/gridctl" : "$us3_lims/bin";

$spool = "$us3_lims/etc/dispatch-spool";
if ( !is_dir( $spool ) )
  check_warn( 'dispatch receipt spool exists', "$spool is absent; the worker creates it on first use" );
else
{
  $mode = check_mode( $spool );
  ( $mode & 0077 ) === 0 && check_owner( $spool ) === 'us3'
    ? check_pass( 'dispatch receipt spool is private to us3', $spool )
    : check_fail( 'dispatch receipt spool is private to us3',
                  sprintf( '%s is %04o %s; it holds submission receipts', $spool, $mode, check_owner( $spool ) ) );
  $held = glob( "$spool/*.json" ) ?: array();
  $held
    ? check_warn( 'no unreplayed dispatch receipts', count( $held ) . " in $spool; the worker replays them once the database is back" )
    : check_pass( 'no unreplayed dispatch receipts' );
}

$heartbeat_check = '';
foreach ( array( "$us3_bin/dispatch_heartbeat_check.php", "$us3_lims/bin/dispatch_heartbeat_check.php" ) as $candidate )
  if ( $heartbeat_check === '' && is_file( $candidate ) )
    $heartbeat_check = $candidate;

$heartbeat_check !== ''
  ? check_pass( 'dispatch heartbeat check installed', $heartbeat_check )
  : check_warn( 'dispatch heartbeat check installed', "dispatch_heartbeat_check.php is not under $us3_lims/bin" );

/*
 * The file alone checks nothing: cron runs it every five minutes as us3, from
 * /etc/crontab (where us3lims-roles and uslims_upgrade.php add it) or from
 * us3's own crontab. Without it nobody hears that the worker died while a pool
 * is active.
 */
if ( $heartbeat_check !== '' )
{
  $cron = check_cron_lines( 'dispatch_heartbeat_check.php', 'us3' );
  if ( $cron[ 'runs' ] )
    check_pass( 'dispatch heartbeat check runs from cron', implode( ', ', $cron[ 'runs' ] ) );
  else
  {
    if ( $cron[ 'others' ] )
      $why = 'run from ' . implode( ', ', $cron[ 'others' ] ) . ', but it must run as us3';
    elseif ( $cron[ 'off' ] )
      $why = 'commented out in ' . implode( ', ', $cron[ 'off' ] )
           . '; an upgrade comments out the LIMS cron lines, so re-enable it once the upgrade is done';
    else
      $why = "no line in /etc/crontab, /etc/cron.d or us3's crontab runs it; uslims_upgrade.php --apply adds it,"
           . " as us3lims-roles' play does on a host it builds";
    check_warn( 'dispatch heartbeat check runs from cron',
                $why . ( $cron[ 'unread' ] ? ' (not read: ' . implode( ', ', $cron[ 'unread' ] ) . '; run as root to see them)' : '' ) );
  }
}

if ( $deep )
{
  /*
   * The worker records a heartbeat only while it does dispatch work: while a
   * pool is active, or while a request accepted earlier is unfinished, during
   * which it keeps etc/dispatch-worker.on under ~us3/lims. With neither it
   * records none, and there is nothing to check. This is the rule of gridctl's
   * dispatch_heartbeat_expected(), which the cron check uses, including its two
   * minutes for the worker to notice an edited pool list. Unknown when the pool
   * list or that directory can't be read: then the heartbeat is checked.
   */
  $active_pools = null;
  if ( isset( $clusters ) && is_array( $clusters ) )
  {
    $active_pools = array();
    foreach ( $clusters as $name => $details )
      if ( is_array( $details ) && isset( $details[ 'clusters' ] ) && is_array( $details[ 'clusters' ] )
           && ( !array_key_exists( 'active', $details ) || $details[ 'active' ] ) )
        $active_pools[] = "'$name'";
  }
  clearstatcache();
  $worker_marker = "$us3_lims/etc/dispatch-worker.on";
  $marker_seen   = @stat( "$us3_lims/etc/." ) !== false;
  $pool_edited   = $global_config !== '' && is_file( $global_config )
                  ? max( 0, time() - (int) @filemtime( $global_config ) ) : null;
  $pools_named = !$active_pools ? '' : ( count( $active_pools ) > 1
                                         ? ' although pools ' . implode( ', ', $active_pools ) . ' are active'
                                         : " although pool {$active_pools[0]} is active" );
  $beat_expect = 'yes';  // or 'soon' or 'no'
  $beat_why    = '';     // why one is expected, before the hint
  $beat_unsure = '';     // why it is checked without knowing, after the hint
  if ( $active_pools === null )
    $beat_unsure = ' (checked: the cluster list in global_config.php could not be read)';
  elseif ( !$marker_seen )
    $beat_unsure = " (checked: $us3_lims/etc could not be read; run as us3 or root)";
  elseif ( is_file( $worker_marker ) )
    $beat_why = $pools_named !== '' ? $pools_named : " although $worker_marker shows the worker settling an accepted request";
  elseif ( $active_pools && $pool_edited !== null && $pool_edited < 120 )
    $beat_expect = 'soon';
  elseif ( $active_pools )
    $beat_why = $pools_named;
  else
    $beat_expect = 'no';

  $common_class = $global_config !== '' ? dirname( $global_config ) . '/class' : '';
  $probe = check_subprocess(
      "<?php\n"
    . "\$us3bin = " . var_export( $us3_bin, true ) . ";\n"
    . "include " . var_export( "$us3_bin/listen-config.php", true ) . ";\n"
    . "require " . var_export( "$common_class/dispatch_alerts.php", true ) . ";\n"
    . "require " . var_export( "$common_class/dispatch_schema.php", true ) . ";\n"
    . "mysqli_report(MYSQLI_REPORT_OFF);\n"
    . "\$l = @mysqli_connect(\$dbhost, \$user, \$passwd, 'gfac');\n"
    . "if (!\$l) { echo json_encode(array('connect' => mysqli_connect_error())); exit; }\n"
    . "\$inst = array_column(dispatch_rows(\$l, \"SELECT SCHEMA_NAME FROM information_schema.SCHEMATA\n"
    . "  WHERE SCHEMA_NAME LIKE 'uslims3\\\\_%'\"), 'SCHEMA_NAME');\n"
    . "\$missing = array();\n"
    . "foreach (\$inst as \$db) if (!dispatch_rows(\$l, \"SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?\n"
    . "  AND TABLE_NAME = 'people'\", 's', array(\$db))) continue;\n"
    . "  else if (dispatch_schema_problems(\$l, \$db, dispatch_instance_tables())) \$missing[] = \$db;\n"
    . "echo json_encode(array('connect' => '', 'heartbeat' => dispatch_heartbeat_status(\$l, 'gfac'),\n"
    . "  'gfac' => dispatch_schema_problems(\$l, 'gfac', dispatch_gfac_tables()),\n"
    . "  'instances' => \$missing,\n"
    . "  'urgent' => dispatch_rows(\$l, \"SELECT kind, destination, instanceDb FROM dispatch_alert\n"
    . "     WHERE openFlag = 1 AND urgency = 'urgent'\")));\n" );

  if ( !$probe[ 'ok' ] )
    check_fail( 'dispatch database checks run', $probe[ 'error' ] );
  elseif ( $probe[ 'data' ][ 'connect' ] !== '' )
    check_fail( 'the daemon account connects to the job-tracking database', $probe[ 'data' ][ 'connect' ] );
  else
  {
    $d = $probe[ 'data' ];
    $d[ 'gfac' ]
      ? check_fail( 'job-tracking database dispatch tables', implode( '; ', $d[ 'gfac' ] ) . '; run uslims_upgrade.php' )
      : check_pass( 'job-tracking database dispatch tables' );
    $d[ 'instances' ]
      ? check_fail( 'instance dispatch tables on the job-tracking database server', implode( ', ', $d[ 'instances' ] )
                    . ' lack them or are on another server; run uslims_upgrade.php' )
      : check_pass( 'instance dispatch tables on the job-tracking database server' );
    $beat = $d[ 'heartbeat' ];
    $last = $beat[ 'age' ] === null ? 'never recorded' : "last {$beat['age']} s ago";
    if ( $beat[ 'ok' ] )
      check_pass( 'dispatch worker heartbeat', "{$beat['age']} s ago from {$beat['worker']}" );
    elseif ( $beat_expect === 'no' )
      check_pass( 'dispatch worker heartbeat',
                  "none expected: no pool is active and no request is unfinished, so the worker records none ($last)" );
    elseif ( $beat_expect === 'soon' )
      check_warn( 'dispatch worker heartbeat',
                  "$last; global_config.php changed $pool_edited s ago and the worker starts on its next pass, so check again in two minutes" );
    else
      check_fail( 'dispatch worker heartbeat', $last . $beat_why
                  . ( $beat[ 'age' ] === null ? '; is submitctl.php running under us3-listen?' : '; check submitctl.php under us3-listen' )
                  . $beat_unsure );
    $urgent = array_map( function ( $a ) { return $a[ 'kind' ] . ( $a[ 'destination' ] ? " at {$a['destination']}" : '' )
                                                  . ( $a[ 'instanceDb' ] ? " ({$a['instanceDb']})" : '' ); }, $d[ 'urgent' ] );
    $urgent
      ? check_warn( 'no urgent dispatch alerts open', implode( '; ', $urgent ) . '; see the dispatch dashboard' )
      : check_pass( 'no urgent dispatch alerts open' );
  }
}

/* ------------------------------------------------------------------ summary */

$counts = $GLOBALS[ 'check_counts' ];
echo "\n";
echo "Summary: {$counts['PASS']} passed, {$counts['WARN']} warnings, "
   . "{$counts['FAIL']} failed\n";

if ( $counts[ 'FAIL' ] )
{
  echo "Result: NOT READY. Resolve the failures above before serving traffic.\n";
  exit( 1 );
}

echo $counts[ 'WARN' ]
   ? "Result: OK with warnings. Review each warning; several are checks this\n"
     . "        tool cannot make on your behalf, such as access from the web\n"
     . "        account rather than the account running this command.\n"
   : "Result: OK.\n";
exit( 0 );

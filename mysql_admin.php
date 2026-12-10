<?php
/*
 * mysql_admin.php
 *
 * Host operator's page to enter SQL queries directly. Statements that only read run read-only; a
 * statement that changes data needs the "Allow changes" box. Every statement is recorded in the access
 * audit by its SHA-256 digest before it runs.
 *
 */
include_once 'checkinstance.php';
include 'config.php';
include 'db.php';
include 'lib/utility.php';
include 'lib/host_operator.php';
include 'lib/host_sql.php';

host_operator_require( $_SESSION );   // Host operators only

$page_title = 'MySQL Administration';
include 'header.php';
?>
<div id='content'>

  <h1 class="title">MySQL Administration</h1>

<?php
echo host_operator_notice( $_SESSION );

if (isset($_POST['do_sql']))
{
  // Process the submitted SQL statement
  $query = stripslashes( (string) ( $_POST['query'] ?? '' ) );

  // Display another SQL input box at the top of the screen
  SQL_input_form($query);

  $kind       = host_sql_statement_kind( $query );
  $write_mode = ( $_POST['write_mode'] ?? '' ) === '1';

  if ( !hash_equals( csrf_token(), (string) ( $_POST['csrf_token'] ?? '' ) ) )
  {
    echo "<p class='m-2em-0-20em'>The form expired. Nothing was run; submit it again.</p>\n";
  }
  elseif ( $kind === 'WRITE' && !$write_mode )
  {
    host_sql_audit( $link, $dbname, $query, 'REFUSED' );
    echo "<p class='m-2em-0-20em'>This statement can change data, so it was not run. Tick &ldquo;Allow changes&rdquo; to run it.</p>\n";
  }
  elseif ( !host_sql_audit( $link, $dbname, $query, $kind ) )
  {
    echo "<p class='m-2em-0-20em'>The statement could not be recorded in the audit, so it was not run.</p>\n";
  }
  else
  {
    if ( $kind === 'READ' )
      mysqli_query( $link, 'START TRANSACTION READ ONLY' );
    $result = mysqli_query( $link, $query );
    $error  = $result ? '' : mysqli_error( $link );
    $rows   = $result === TRUE ? mysqli_affected_rows( $link ) : 0;
    if ( $kind === 'READ' )
      mysqli_query( $link, 'ROLLBACK' );

    if ( !$result )
      echo "<p class='m-2em-0-20em'>Query failed: " . host_h( $error ) . "</p>\n";

    // Check to see if we have any rows
    else if ($result === TRUE)
    {
      // The result of an UPDATE, DELETE, DROP, INSERT, etc.
      echo "<p class='m-2em-0-20em'>" . (int) $rows . " rows affected</p>\n";
    }

    // Only SELECT, DESCRIBE, etc. here
    else if (mysqli_num_rows($result) < 1)
    {
      echo "<p class='m-2em-0-20em'>No rows returned</p>\n";
    }

    else
    {
      // Display query results in a table
      $num_cols = mysqli_num_fields($result);
      echo "<table cellspacing='0' class='style1'>\n" .
           "  <thead><tr><th colspan='$num_cols'>Query Result</th></tr></thead>\n" .
           "  <tbody>\n" .
           "  <tr>\n";

      // First, table headers with column names
      for ($i = 0; $i < $num_cols; $i++)
      {
        $field_name = mysqli_fetch_field_direct($result, $i)->name;
        echo "    <th>" . host_h( $field_name ) . "</th>\n";
      }
      echo "</tr>\n";

      // Now the query's returned data
      while ($row = mysqli_fetch_array($result, MYSQLI_NUM))
      {
        echo "<tr>\n";
        foreach ($row as $column)
        {
          echo "  <td>" . host_h( $column ) . "</td>\n";
        }
        echo "</tr>\n";
      }
      echo "  </tbody>\n" .
           "</table>\n";
    }
  }
}

else
{
  // First time here, so just display a box for SQL input
  SQL_input_form();

  // Display the table structures
  $query = "SHOW TABLES ";
  $result = mysqli_query( $link, $query )
            or die("Query failed : " . host_h( mysqli_error($link) ));
  $tables = array();
  while ($row = mysqli_fetch_array($result, MYSQLI_NUM))
    $tables[] = $row[0];

  // Now we have an array of the table names
  echo "<h4>Table structures:</h4>\n";
  foreach ($tables as $table)
  {
    $query = "DESC `" . str_replace( '`', '``', $table ) . "` ";
    $result = mysqli_query( $link, $query )
              or die ("Query failed : " . host_h( mysqli_error($link) ));
    echo "<table cellspacing='0' cellpadding='4' class='style1'>\n" .
         "  <thead><tr><th colspan='6'>" . host_h( $table ) . "</th></tr></thead>\n" .
         "  <tbody>\n" .
         "  <tr>\n" .
         "    <th>Field</th>\n" .
         "    <th>Type</th>\n" .
         "    <th>Null</th>\n" .
         "    <th>Key</th>\n" .
         "    <th>Default</th>\n" .
         "    <th>Extra</th>\n" .
         "  </tr>\n";
    while ($row = mysqli_fetch_array($result))
    {
      echo "  <tr>\n";
      for ( $i = 0; $i < 6; $i++ )
        echo "    <td>" . host_h( $row[$i] ) . "</td>\n";
      echo "  </tr>\n";
    }
    echo "  </tbody>\n" .
         "</table>\n";
  }

}
?>
 
</div>

<?php
include $common_dir . 'footer.php';
exit();

function SQL_input_form($last_query = "")
{
    echo "<form action='" . host_h( $_SERVER['PHP_SELF'] ) . "' method='post'>\n"
        . "<input type='hidden' name='csrf_token' value='" . host_h( csrf_token() ) . "' />\n"
        . "<p>mysql> <br />"
        . "<textarea name='query' rows='6' cols='65' wrap='virtual'>" . host_h( $last_query ) . "</textarea><br />\n"
        . "<label><input type='checkbox' name='write_mode' value='1' /> Allow changes (statements that read run read-only without it)</label><br />\n"
        . "<input type='submit' name='do_sql' value='Submit' />\n"
        . "</p></form>\n";
}
?>

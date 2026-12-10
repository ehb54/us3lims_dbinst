<?php
/*
 * account_roles.php
 *
 * The shipped account roles, by name, and the rules for who may assign them.
 * people.userlevel stays the stored value; these functions only name it and decide
 * who may change it. The database enforces the same rules (us3_people_authorize).
 *
 *   Actor level   Role ceiling   Targets it may manage
 *   0 (account administrator)   3   levels 0-3
 *   4 (superuser)               4   levels 0-5
 *   5 (host operator)           4   any level
 *   Level 5 is never assigned here. Nobody changes their own role or status.
 *   Only a level 5 actor changes the role or status of a level 5 account.
 */

// The roles a site can assign, in the order they are offered
function account_role_catalog()
{
  return array(
    0 => array( 'name' => 'Account administrator', 'help' => 'Manages accounts only; no scientific access.' ),
    1 => array( 'name' => 'Registered user',       'help' => 'Signed up; no scientific access yet.' ),
    2 => array( 'name' => 'Analyst',               'help' => 'Works on own records and on records shared with them.' ),
    3 => array( 'name' => 'Data manager',          'help' => 'Selects any investigator in the institution; administrative access to data.' ),
    4 => array( 'name' => 'Superuser',             'help' => 'Manages any account and has the widest ordinary scientific scope.' ),
  );
}

// 5 is a host power: shown by name, never offered
function account_role_name( $level )
{
  $level = intval( $level );
  $roles = account_role_catalog();
  if ( isset( $roles[ $level ] ) )
    return $roles[ $level ]['name'];
  if ( $level == 5 )
    return 'Host operator';
  return "Nonstandard value $level (needs review)";
}

function account_role_is_standard( $level )
{
  $level = intval( $level );
  return $level >= 0 && $level <= 5;
}

// Highest level the actor may assign, or -1 when the actor assigns none
function account_grant_ceiling( $actor_level )
{
  $actor_level = intval( $actor_level );
  if ( $actor_level == 0 ) return 3;
  if ( $actor_level == 4 || $actor_level == 5 ) return 4;
  return -1;
}

function account_may_manage( $actor_level, $target_level )
{
  $actor_level  = intval( $actor_level );
  $target_level = intval( $target_level );
  if ( $actor_level == 5 ) return true;
  if ( $actor_level == 4 ) return $target_level >= 0 && $target_level <= 5;
  if ( $actor_level == 0 ) return $target_level >= 0 && $target_level <= 3;
  return false;
}

// May the actor change the role or the status of this target at all?
function account_may_change_authority( $actor_level, $actor_id, $target_id, $target_level )
{
  if ( intval( $actor_id ) == intval( $target_id ) )
    return false;
  if ( !account_may_manage( $actor_level, $target_level ) )
    return false;
  if ( intval( $target_level ) == 5 && intval( $actor_level ) != 5 )
    return false;
  return true;
}

// May the actor give this target the new level? Keeping the current level is always fine.
function account_may_grant( $actor_level, $actor_id, $target_id, $target_level, $new_level )
{
  if ( intval( $new_level ) === intval( $target_level ) )
    return true;
  if ( !account_may_change_authority( $actor_level, $actor_id, $target_id, $target_level ) )
    return false;
  $new_level = intval( $new_level );
  return $new_level >= 0 && $new_level <= account_grant_ceiling( $actor_level );
}

// The role picker. A person who cannot change this account's role sees the current role as text.
// A nonstandard current value stays selected, flagged for review, and is kept unless changed.
function account_role_select( $current, $actor_level, $actor_id, $target_id )
{
  $current = intval( $current );
  $name    = htmlentities( account_role_name( $current ), ENT_QUOTES );

  if ( !account_may_change_authority( $actor_level, $actor_id, $target_id, $current ) )
  {
    return "<input type='hidden' name='userlevel' value='$current' /> "
         . "<input type='text' value='$name' disabled='disabled' />\n";
  }

  $text = "<select name='userlevel'>\n";
  if ( !account_role_is_standard( $current ) )
    $text .= "  <option value='$current' selected='selected'>$name</option>\n";
  foreach ( account_role_catalog() as $level => $role )
  {
    if ( $level > account_grant_ceiling( $actor_level ) )
      continue;
    $selected = ( $current == $level ) ? " selected='selected'" : "";
    $title    = htmlentities( $role['help'], ENT_QUOTES );
    $label    = htmlentities( $role['name'], ENT_QUOTES );
    $text    .= "  <option value='$level'$selected title='$title'>$label</option>\n";
  }
  if ( $current == 5 )
    $text .= "  <option value='5' selected='selected'>Host operator</option>\n";
  $text .= "</select>\n";
  return $text;
}

// Tells the database who is acting, so its account rules apply to the statements that follow on this
// connection, and that this request writes its own audit row. Call release_actor() after.
function account_declare_actor( $link, $actor_id )
{
  return (bool) mysqli_query( $link, "SET @US3_ACTOR_ID = " . intval( $actor_id ) . ", @US3_AUDIT_BY_APP = 1" );
}

function account_release_actor( $link )
{
  return (bool) mysqli_query( $link, "SET @US3_ACTOR_ID = NULL, @US3_AUDIT_BY_APP = 0" );
}

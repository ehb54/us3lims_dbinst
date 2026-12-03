<?php
// Coordinated writes from instance pages (ultrascan-tickets#1356), through the shared unit of work
// in common (class/us3_unit_of_work.php).
global $class_dir;
require_once $class_dir . 'us3_unit_of_work.php';

// The client name pages record: this page and the instance code's version.
function page_client()
{
  $version = trim( (string) @file_get_contents( dirname( __DIR__ ) . '/VERSION' ) );
  return trim( 'lims/' . basename( $_SERVER['SCRIPT_NAME'] ?? 'lims', '.php' ) . " $version" );
}

// Marks $link's writes as made for the signed-in person (no person before sign-in) by this page.
function attribute_page_writes( $link )
{
  $personID = isset( $_SESSION['loginID'] ) ? (int) $_SESSION['loginID'] : 0;
  return us3_unit_of_work::attribute( $link, $personID, page_client() );
}

// A hidden field holding a new operation ID, for a form whose submission creates a record:
// a repeated submission of that form then returns the first one's result instead of creating
// another.
function operation_id_field()
{
  return "<input type='hidden' name='operationID' value='" . us3_unit_of_work::new_operation_id() . "' />";
}

// One operation ID per page drawn, for its forms' heredocs: {$GLOBALS['new_operation_id']}.
$GLOBALS['new_operation_id'] = us3_unit_of_work::new_operation_id();

// The posted operation ID, or a new one when the form sent none.
function posted_operation_id()
{
  $id = isset( $_POST['operationID'] ) ? (string) $_POST['operationID'] : '';
  return preg_match( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id ) ? $id : us3_unit_of_work::new_operation_id();
}

// Creates a project owned by $ownerID, with its owner row, in one unit of work. Returns the new
// (or, for a repeated submission, the first) project ID, or dies with the reason.
function create_project( $link, $ownerID )
{
  $result = create_project_result( $link, $ownerID );
  if ( ! in_array( $result['status'], array( 'ok', 'replayed' ), true ) )
    die( 'The project could not be created: ' . htmlspecialchars( $result['status'] . ': ' . ( $result['error'] ?? '' ) ) );
  return (int) $result['receipt']['projectID'];
}

// As create_project(), returning us3_unit_of_work::run()'s result.
function create_project_result( $link, $ownerID )
{
  $result = us3_unit_of_work::run( $link, array(
      'operationID'    => posted_operation_id(),
      'kind'           => 'project.create',
      'request'        => 'project.create:' . (int) $ownerID,
      'actingPersonID' => isset( $_SESSION['loginID'] ) ? (int) $_SESSION['loginID'] : 0,
      'client'         => page_client() ),
    function ( us3_unit_of_work $uow ) use ( $link, $ownerID ) {
      $uow->exec( "INSERT INTO project ( projectGUID ) VALUES ( UUID() )" );
      $projectID = (int) mysqli_insert_id( $link );
      $uow->exec( "INSERT INTO projectPerson ( projectID, personID ) VALUES ( ?, ? )", 'ii',
                  array( $projectID, (int) $ownerID ) );
      return array( 'receipt' => array( 'projectID' => $projectID ) );
    } );
  attribute_page_writes( $link );
  return $result;
}

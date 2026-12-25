<?php
namespace USLIMS\Plugin\Host;

/** The signed-in actor and the data subject are separate even when their IDs agree. */
final class RequestIdentity
{
  private $db;
  private $login;
  private $subject;
  private $token;
  private $people = array();

  public function __construct( \mysqli $db, int $login, int $subject, ?string $token )
  {
    $this->db = $db;
    $this->login = $login;
    $this->subject = $subject;
    $this->token = $token;
  }

  public function loginId(): int { return $this->login; }
  public function investigatorId(): int { return $this->subject; }
  public function hasActorSession(): bool { return $this->token !== null; }

  /** A successful lookup is shared by all uses of this identity within this request. */
  private function person( int $id ): array
  {
    if ( isset( $this->people[$id] ) )
      return $this->people[$id];
    $stmt = $this->db->prepare( 'SELECT personID, fname, lname, userlevel FROM people'
                              . ' WHERE personID = ? AND activated = 1 AND account_enabled = 1' );
    if ( !$stmt )
      throw new \RuntimeException( 'Account lookup unavailable' );
    try
    {
      if ( !$stmt->bind_param( 'i', $id ) || !$stmt->execute() || !( $result = $stmt->get_result() ) )
        throw new \RuntimeException( 'Account lookup failed' );
      $row = $result->fetch_assoc();
    }
    finally
    {
      $stmt->close();
    }
    if ( !$row )
      throw new IdentityRefused( 'Account unavailable' );
    $person = array( 'personID' => $id, 'fname' => (string) $row['fname'], 'lname' => (string) $row['lname'] );
    if ( $id !== $this->login )
    {
      $level = $this->currentUser()['userlevel'];
      if ( $level < 3 || ( $level < 4 && (int) $row['userlevel'] > 3 ) )
        throw new IdentityRefused( 'Investigator unavailable at this level' );
    }
    if ( $id === $this->login )
    {
      $level = (int) $row['userlevel'];
      if ( $this->hasActorSession() )
      {
        // The 4.3 account pages apply group authority. Never fall back on a refused session.
        $authority = $this->callAsActor( 'account_effective_level', array() )[0][0] ?? array();
        if ( (int) ( $authority['status'] ?? -1 ) !== 0 || (int) ( $authority['activated'] ?? 0 ) !== 1 ||
             (int) ( $authority['account_enabled'] ?? 0 ) !== 1 || !isset( $authority['effective_level'] ) )
          throw new IdentityRefused( 'Account session unavailable' );
        $level = (int) $authority['effective_level'];
      }
      $person['userlevel'] = $level;
    }
    return $this->people[$id] = $person;
  }

  public function currentUser(): array { return $this->person( $this->login ); }

  /** Whether the actor may work for this active account now. A failed lookup throws. */
  public function canSelect( int $id ): bool
  {
    try
    {
      $this->person( $id );
      return true;
    }
    catch ( IdentityRefused $e )
    {
      return false;
    }
  }

  public function investigator(): array
  {
    $person = $this->person( $this->subject );
    unset( $person['userlevel'] );
    return $person;
  }

  /** Bind the actor credential inside core. The caller supplies only business arguments. */
  public function callAsActor( string $procedure, array $args ): array
  {
    if ( !$this->hasActorSession() )
      throw new IdentityRefused( 'This operation requires a database sign-in' );
    if ( !preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $procedure ) )
      throw new \InvalidArgumentException( 'Invalid procedure name' );
    $types = 's';
    foreach ( $args as $arg )
    {
      if ( !is_int( $arg ) && !is_string( $arg ) && $arg !== null )
        throw new \InvalidArgumentException( 'Unsupported procedure argument' );
      $types .= is_int( $arg ) ? 'i' : 's';
    }
    $values = array_merge( array( $this->token ), array_values( $args ) );
    $stmt = $this->db->prepare( "CALL $procedure(?" . str_repeat( ',?', count( $args ) ) . ')' );
    if ( !$stmt )
      throw new \RuntimeException( 'Actor procedure unavailable', $this->db->errno );
    try
    {
      if ( !$stmt->bind_param( $types, ...$values ) || !$stmt->execute() )
        throw new \RuntimeException( 'Actor procedure failed', $stmt->errno );
      $sets = array();
      do
      {
        $result = $stmt->get_result();
        if ( $result )
        {
          $sets[] = $result->fetch_all( MYSQLI_ASSOC );
          $result->free();
        }
        if ( $stmt->errno )
          throw new \RuntimeException( 'Actor result failed', $stmt->errno );
      } while ( $stmt->more_results() && $stmt->next_result() );
      if ( $stmt->errno )
        throw new \RuntimeException( 'Actor procedure failed', $stmt->errno );
      return $sets;
    }
    finally
    {
      $stmt->close();
    }
  }
}

final class IdentityRefused extends \RuntimeException {}

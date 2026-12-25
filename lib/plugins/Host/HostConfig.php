<?php
namespace USLIMS\Plugin\Host;

/**
 * Plugin locations and trusted license keys, resolved from deployment
 * configuration only. Nothing here comes from the request.
 */
final class HostConfig
{
  /** @var string */
  public $instance;
  /** @var string */
  public $pluginRoot;
  /** @var string */
  public $stateRoot;
  /** @var string[] raw 32-byte Ed25519 public keys */
  public $publicKeys;

  public function __construct( string $instance, string $pluginRoot, string $stateRoot, array $publicKeys )
  {
    if ( !self::validInstance( $instance ) )
      throw new \InvalidArgumentException( 'invalid instance name' );
    $this->instance   = $instance;
    $this->pluginRoot = rtrim( $pluginRoot, '/' );
    $this->stateRoot  = rtrim( $stateRoot, '/' );
    $this->publicKeys = array_values( $publicKeys );
  }

  private static function validInstance( string $instance ): bool
  {
    return (bool) preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $instance );
  }

  private static function limsHome(): string
  {
    $pw = function_exists( 'posix_getpwnam' ) ? posix_getpwnam( 'us3' ) : false;
    return ( $pw && !empty( $pw['dir'] ) ? $pw['dir'] : '/home/us3' ) . '/lims';
  }

  private static function stateRoot( array $config ): string
  {
    $root = $config['lims_plugin_state_root'] ?? null;
    return is_string( $root ) ? rtrim( $root, '/' ) : self::limsHome() . '/etc/plugins';
  }

  // Only deployment provisions an instance. A shared root alone opts in no sites.
  public static function isProvisioned( string $instance, array $config ): bool
  {
    if ( !self::validInstance( $instance ) )
      return false;
    $dir = self::stateRoot( $config ) . '/' . $instance;
    return @is_file( $dir . '/deployment.json' ) || @is_file( $dir . '/instance-id' );
  }

  /**
   * Resolve from config.php values. $lims_plugin_root and
   * $lims_plugin_state_root override the defaults under the us3 account's
   * home, the same home config.php reads .us3lims.ini from.
   */
  public static function fromConfig( string $dbname, array $config = array() ): self
  {
    $root = $config['lims_plugin_root'] ?? null;
    if ( !is_string( $root ) )
      $root = self::limsHome() . '/plugins';
    return new self( $dbname, $root, self::stateRoot( $config ), self::trustedKeys() );
  }

  /**
   * Built-in vendor keys, plus a development key from the server
   * environment (LIMS_PLUGIN_TEST_PUBLIC_KEY). Production hosts do not set it.
   *
   * @return string[]
   */
  public static function trustedKeys(): array
  {
    $keys = array();
    foreach ( require __DIR__ . '/../license_keys.php' as $encoded )
    {
      $raw = self::decodeKey( $encoded );
      if ( $raw !== null )
        $keys[] = $raw;
    }
    $test = getenv( 'LIMS_PLUGIN_TEST_PUBLIC_KEY' );
    if ( is_string( $test ) && $test !== '' )
    {
      $raw = self::decodeKey( $test );
      if ( $raw !== null )
        $keys[] = $raw;
    }
    return $keys;
  }

  /** One bounded log line, whatever a package or the database put in the message. */
  public static function logText( string $text ): string
  {
    return substr( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text ), 0, 500 );
  }

  public static function decodeKey( string $encoded ): ?string
  {
    $raw = Base64Url::decode( trim( $encoded ) );
    return ( $raw !== null && strlen( $raw ) === 32 ) ? $raw : null;
  }
}

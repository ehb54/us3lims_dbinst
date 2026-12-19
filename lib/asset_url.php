<?php
/*
 * asset_url.php
 *
 * Our CSS and JS URLs with common's version key, or unchanged while common
 * is older than this checkout.
 */

if ( !function_exists( 'asset_url' ) )
{
  function asset_url( $url, $common_dir = null )
  {
    if ( $common_dir === null && isset( $GLOBALS['common_dir'] ) )
    {
      $common_dir = $GLOBALS['common_dir'];
    }
    if ( !function_exists( 'us3lims_asset_url' ) && $common_dir !== null &&
         is_readable( $common_dir . 'asset_url.php' ) )
    {
      include_once $common_dir . 'asset_url.php';
    }

    return function_exists( 'us3lims_asset_url' )
      ? us3lims_asset_url( $url, dirname( __DIR__ ) )
      : $url;
  }
}

<?php
/*
 * top.php
 *
 */

include 'config.php';

if (!isset($page_title)) $page_title = '';
if (!isset($page_css  )) $page_css   = 'page';
$title_devel = '';
if ( preg_match( "/_devel/", $class_dir ) )
   $title_devel = '&nbsp;&nbsp;[Development]';

$common_css = '/common/css/common.css';
$common_css_file = $common_dir . 'css/common.css';
$common_css_hash = is_readable( $common_css_file ) ? @hash_file( 'sha256', $common_css_file ) : false;
if ( $common_css_hash !== false )
  $common_css .= '?v=' . substr( $common_css_hash, 0, 12 );

if ( ! defined( 'USLIMS_PROGRESS_DOCUMENT_STARTED' ) )
  echo '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN"'
     . ' "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">' . "\n";

echo<<<HTML
<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en" lang="en">
<!--
Description   : Website designed and implemented by Dan Zollars 
                and Borries Demeler, 2010

Copyright     : Copyright (c), 2011
                Bioinformatics Core Facility
                Department of Biochemistry
                UTHSCSA
                All Rights Reserved

Website       : http://bioinformatics.uthscsa.edu

Version       : beta

Released      : 6/30/2011

-->

<head>
  <meta http-equiv="content-type" content="text/html; charset=utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>$page_title -
         $org_name $title_devel</title>
  <meta name="Author" content="$site_author" />
  <meta name="keywords" content="$site_keywords" />
  <meta name="description" content="$site_desc" />
  <meta name="robots" content="index, follow" />
  <meta name="verify-v1" content="+TIfXSnY08mlIGLtDJVkQxTV4kDYMoWu2GLfWLI7VBE=" />
  <link rel="shortcut icon" href="images/favicon.ico" />
  <link href="$common_css" rel="stylesheet" type="text/css" />
  <script src="js/main.js" type="text/javascript"></script>
  <script type='text/javascript' src='js/jquery.js'></script>
  <script type='text/javascript' src='js/jquery-ui.js'></script>
  <link rel='stylesheet' type='text/css' href='css/slider.css' />

HTML;

if ( isset( $css ) )
{
  $css_files = explode(",", $css);
  foreach ($css_files as $css_file)
    echo "  <link rel='stylesheet' type='text/css' href='$css_file' />\n";
}

if ( isset( $js ) )
{
  $javascripts = explode(",", $js);
  foreach ($javascripts as $javascript)
    echo "  <script src='$javascript' type='text/javascript'></script>\n";
}

echo<<<HTML

</head>

<body>

<!-- begin header -->
<div id="header" class='text-center'>
   <table class='noborder'>
   <tr><td><img src='images/USLIMS3-banner.png' alt='USLims 3 banner' /></td>
       <td class='w-400px-valign-middle'></td>
   </tr>
   </table>
   <span class='font-bold-white-20px'>
    $org_name ($dbname)$title_devel</span>

HTML;

include $common_dir . 'topmenu.php';

echo<<<HTML
</div>

<!-- Begin page content -->
<div id='$page_css'>

HTML;

if ( ! isset( $nolinks ) )
  include_once 'links.php';
?>

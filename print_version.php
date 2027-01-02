<?php
/*
 * print_version.php
 *
 * A program to create a page suitable for printing
 *
 */
include_once 'checkinstance.php';
include_once 'lib/asset_url.php';

$page_title   = $_SESSION['print_title'];
$page_content = $_SESSION['print_text'];

$utilities_css = asset_url( '/common/css/utilities.css' );
$main_print_css = asset_url( 'css/main_print.css' );
$print_version_css = asset_url( 'css/print_version.css' );
$sorttable_js = asset_url( 'js/sorttable.js' );
echo<<<HTML
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN"
    "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">

<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en" lang="en">
<!--
Description   : Website designed and implemented by Dan Zollars 
                and Borries Demeler, 2010

Copyright     : Copyright (c), 2010
                Bioinformatics Core Facility
                Department of Biochemistry
                UTHSCSA
                All Rights Reserved

Website       : http://bioinformatics.uthscsa.edu

Version       : beta

Released      : 3/1/2010

-->
<head>
  <meta http-equiv="content-type" content="text/html; charset=utf-8" />
  <title>$page_title -
         $org_name</title>
  <meta name="Author" content="$site_author" />
  <meta name="keywords" content="$site_keywords" />
  <meta name="description" content="$site_desc" />
  <meta name="robots" content="index, nofollow" />
  <link rel="shortcut icon" href="images/favicon.ico" />
  <link href="$utilities_css" rel="stylesheet" type="text/css" />
  <link href="$main_print_css" rel="stylesheet" type="text/css" />
  <link href="$print_version_css" rel="stylesheet" type="text/css" />
  <script src="$sorttable_js" type="text/javascript"></script>

HTML;

?>
</head>

<body>

<!-- begin header -->
<div id="header">
  <h3 class='text-left'>UltraScan III LIMS Portal</h3>
</div>

<?php

echo <<<HTML
  <!-- Begin page content -->
<div id='content_print'>
  <h2>$page_title</h2>

  <div>$page_content</div>
</div>

HTML;

  $today  = date("Y\-m\-d");
echo<<<HTML
  <!-- end content -->
  <div class='clear-both'></div>

<!-- end page -->
<div id="footer">
<div id="info">
  Date Printed: $today <br />
  Copyright &copy; $copyright_date<br />
  Bioinformatics<br />
  Core Facility,<br />
  UTHSCSA
</div>
</div>

</body>
</html>

HTML;
?>

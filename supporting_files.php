<?php
/*
 * supporting_files.php
 *
 * A place to edit/update the supporting files
 *
 */
include_once 'checkinstance.php';

if ( $_SESSION['userlevel'] < 1 )
{
  header('Location: index.php');
  exit();
}

include 'config.php';
include 'db.php';
include 'lib/utility.php';

// Start displaying page
$page_title = 'Supporting Files';
$css = 'css/supporting_files.css';
$js = 'js/supporting_files.js';
include 'header.php';

$supporting_files_setup_js = asset_url( 'js/supporting_files_setup.js' );
echo <<< HTML
<!-- Begin page content -->
<div id="content">
  <h1 class="title">Supporting Files</h1>
<div id="sf_content">
  <div id="sf_navbar" class="sf_item">
    <button type="button" id="sf_view" aria-pressed="false">View / Edit</button>
    <button type="button" id="sf_new" aria-pressed="false">New</button>
  </div>

  <div id="sf_edit_item">
    <input type="checkbox" id="sf_edit" class='onchange-set-edit-mode' >
    <label id="sf_edit_label" for="sf_edit">Edit Document</label>
  </div>

  <fieldset id="sf_sel_proj_item" class="sf_item">
    <label for="sf_sel_proj">Project:</label>
    <select id="sf_sel_proj" class='onchange-select-project' >
      <option value="EMPTY">--- Empty ---</option>
    </select>
  </fieldset>

  <fieldset id="sf_sel_file_item" class="sf_item">
    <label for="sf_sel_file">Document:</label>
    <select id="sf_sel_file" class='onchange-select-document' >
      <option value="EMPTY">--- Empty ---</option>
    </select>
    <button id="sf_prev" type="button"> Previous </button>
    <button id="sf_next" type="button"> Next </button>
  </fieldset>

  <div class="sf_item">
    <label for="sf_desc"> Description: </label>
    <input type="text" name="sf_desc" id="sf_desc" value="">
  </div>

  <div class="sf_item">
    <label for="sf_filename"> Filename: </label>
    <input type="text" name="sf_filename" id="sf_filename" value="" readonly>
    <input type="file" name="sf_browse" id="sf_browse" aria-label="Choose file" class='onchange-browse-document' >
  </div>

  <div class="sf_item" id="sf_class_item">
    <label id="sf_class_label" for="sf_sel_class">Category:</label>
    <select id="sf_sel_class" class='onchange-select-class' >
      <option value="EMPTY">--- Empty ---</option>
    </select>
    <input type="text" id="sf_txt_class" aria-labelledby="sf_class_label" value="" readonly>
  </div>

  <div class="sf_item" id="sf_subclass_item">
    <label id="sf_subclass_label" for="sf_sel_subclass">Subcategory:</label>
    <select id="sf_sel_subclass">
      <option value="EMPTY">--- Empty ---</option>
    </select>
    <input type="text" id="sf_txt_subclass" aria-labelledby="sf_subclass_label" value="" readonly>
  </div>

  <div id="sf_status_button_item">
    <div>
      <input type="text" id="sf_status" aria-label="File status" value="" readonly>
    </div>

    <div id="sf_button_item" class="sf_item">
      <button id="sf_save" type="button"> Save File </button>
      <button id="sf_update" type="button"> Update </button>
      <button id="sf_delete" type="button"> Delete </button>
      <button id="sf_upload" type="button"> Upload </button>
    </div>
  </div>

  <br>
  <object id="pdf_viewer" type="application/pdf" data="" width="800" height="600"></object>
  <img id="image_viewer" src="" alt="">
  <div>
    <textarea id="txt_viewer" rows="20" cols="100" readonly></textarea>
  </div>

</div>
</div>

<script src='$supporting_files_setup_js' type='text/javascript'></script>

HTML;

echo "<!-- Footer -->";

include $common_dir . 'footer.php';
exit();



?>

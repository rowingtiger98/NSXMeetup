<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  IMPORT FUNCTIONS                                           */
/*                                                             */
/*  Shared by the admin tools' import pages, which copy things */
/*  from the other events the user manages: sponsors and       */
/*  sponsorship levels (sponsor_management.php), agenda events */
/*  (EXPERIENCEManagement.php), and hotels and attractions     */
/*  (LOCALAttractionFunctions.php). The pages are run by       */
/*  assets/js/imports.js.                                      */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/endpointGuard.php';  // EndpointLoggedInUser(), EventAdminRespond()

/* ************************************************************************ */
/* Function:    ImportNameKey                                               */
/* Description: A name for spotting duplicates - ignoring case and extra    */
/*              spaces.                                                     */
/* ************************************************************************ */
function ImportNameKey($name) {
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$name) ?? (string)$name));
}

/* ************************************************************************ */
/* Function:    EventsToImportFrom                                          */
/* Description: The other events the logged-in user manages (their Events   */
/*              You Manage list).                                           */
/* Returns:     array of EVENT_ID => row (EVENT_ID, EVENT_Name,             */
/*              EVENT_Start_Date), most recent event first                  */
/* ************************************************************************ */
function EventsToImportFrom(PDO $pdo, $event_id) {
    $events = array_column($pdo->query('SELECT EVENT_ID, EVENT_Name, EVENT_Start_Date FROM nsx_meetup_events
                                        WHERE EVENT_ID IN ('.IntegerList(EndpointLoggedInUser()['NSX_User_Events_Administered']).')
                                        ORDER BY EVENT_Start_Date DESC, EVENT_ID DESC')->fetchAll(PDO::FETCH_ASSOC), null, 'EVENT_ID');
    unset($events[(int)$event_id]);
    return $events;
}

/* ************************************************************************ */
/* Function:    ImportPageStart / ImportNameCell / ImportPageButtons        */
/* Description: The parts every import page has. A row's box to tick is     */
/*              import_<id>; a value to send with it is import_value_<id>.  */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function ImportPageStart($title, $event_id) {
    return '<div id="import_container" event_id="'.(int)$event_id.'" csrf_token="'.htmlspecialchars(app_csrf_token(), ENT_QUOTES).'">'
          .'<h2>'.$title.'</h2><div style="margin-bottom:1em;" id="back_navigation_button"></div>';
}

function ImportNameCell($id, $name, $already_added) {
    $name = htmlspecialchars((string)$name, ENT_QUOTES);
    return '<td>'.($already_added ? $name : '<input type="checkbox" id="import_'.$id.'" class="import_checkbox" item_id="'.$id.'"><label for="import_'.$id.'">'.$name.'</label>').'</td>';
}

function ImportPageButtons() {
    return '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:1em;">'
          .'<a href="#" id="import_button" class="button primary disabled">Import Selected</a>'
          .'<a href="#" id="import_select_all" class="button">Select All</a>'
          .'<span id="import_status" class="frontpage_upload_status" style="margin-top:0;"></span></div>';
}

/* ************************************************************************ */
/* Function:    RunImport                                                   */
/* Description: Runs $import (which adds the rows) so that everything is    */
/*              added or nothing is: if it throws, the rows and the picture */
/*              files it copied are removed and the request ends with a     */
/*              'Fail' response.                                            */
/* Inputs:      $what - e.g. 'sponsors', for the messages. $import - called */
/*              with an array by reference, for CopyImportedImage().        */
/* ************************************************************************ */
function RunImport(PDO $pdo, $event_id, $what, callable $import) {
    $copied = [];
    try {
        $pdo->beginTransaction();
        $import($copied);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($copied as $path) {
            unlink(__DIR__.'/'.$path);
        }
        error_log('Importing '.$what.' failed for event '.$event_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The '.$what.' could not be imported. Please try again.']);
    }
}

/* ************************************************************************ */
/* Function:    CopyImportedImage                                           */
/* Description: Copies a picture for an imported item, so that replacing or */
/*              deleting one item's picture never removes the other's.      */
/* Inputs:      $copied - RunImport()'s list of the files copied so far.    */
/*              $source - the site-relative picture. $event, $dir - the     */
/*              event and the site-relative folder to copy to (created if   */
/*              needed). $name - the start of the new file's name, e.g.     */
/*              sponsor_12; the date and time are added, as for an upload.  */
/* Returns:     the new site-relative path, or '' if it couldn't be copied  */
/* ************************************************************************ */
function CopyImportedImage(array &$copied, $source, array $event, $dir, $name) {
    if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $source, $match) || !is_file(__DIR__.'/'.$source)) {
        error_log('CopyImportedImage: no such picture: '.$source);
        return '';
    }
    if ($dir === '' || !is_dir(__DIR__.'/events/'.$event['EVENT_Directory'])
        || (!is_dir(__DIR__.'/'.$dir) && !mkdir(__DIR__.'/'.$dir, 0755, true))) {
        error_log('CopyImportedImage: could not use the folder '.$dir.' for event '.$event['EVENT_ID']);
        return '';
    }
    $extension = str_replace('jpeg', 'jpg', strtolower($match[1]));
    for ($time = time(); is_file(__DIR__.'/'.($path = $dir.'/'.$name.'_'.date('Ymd_His', $time).'.'.$extension)); $time++);
    if (!copy(__DIR__.'/'.$source, __DIR__.'/'.$path)) {
        error_log('CopyImportedImage: could not copy '.$source.' to '.$path);
        return '';
    }
    $copied[] = $path;
    return $path;
}

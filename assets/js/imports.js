// -------------------------------------------------------------------------------------
// The admin tools' import pages, which copy things from the other events the user
// manages: sponsors, sponsorship levels, agenda events, and hotels and attractions.
// The server's side of what they share is in importFunctions.php.
// -------------------------------------------------------------------------------------

// What differs between the pages, by the id of the link that opens them:
//   url, page, save - the endpoint, and its methods for the page and for saving
//   field           - the posted array: field[id] = the row's import_value_<id>, or 1
//   list_status     - where the tool's own page shows a message
//   back, show_list - the back button's action, and what shows the tool's own page
var IMPORT_PAGES = {
    import_sponsors_link: {
        url: 'sponsor_management.php', page: 'RenderImportSponsorsSection', save: 'ImportSponsors',
        field: 'sponsors', one: 'Sponsor', many: 'Sponsors', list_status: '#sponsor_list_status', back: 'backtoeditsponsors',
        show_list: function(event_id, message) { RenderSponsorManagementInterface(event_id, message); }
    },
    import_sponsorship_levels_link: {
        url: 'sponsor_management.php', page: 'RenderImportSponsorshipLevelsSection', save: 'ImportSponsorshipLevels',
        field: 'levels', one: 'Level', many: 'Levels', list_status: '#sponsorship_level_list_status', back: 'backtoeditsponsorshiplevels',
        show_list: function(event_id, message) { RenderSponsorshipManagementInterface(event_id, message); }
    },
    import_agenda_events_link: {
        url: 'EXPERIENCEManagement.php', page: 'RenderImportWeekendEventsSection', save: 'ImportWeekendEvents',
        field: 'experiences', one: 'Agenda Event', many: 'Agenda Events', list_status: '#agenda_import_status', back: 'backtoagendaevents',
        show_list: function(event_id, message) { RenderWeekendEvents(event_id, message); }
    },
    import_attractions_link: {
        url: 'LOCALAttractionFunctions.php', page: 'RenderImportAttractionsSection', save: 'ImportAttractions',
        field: 'attractions', one: 'Attraction', many: 'Attractions', list_status: '#attraction_import_status', back: 'backtoattractions',
        show_list: function(event_id, message) { RenderEditLocalAttraction.call($('<a>').attr('event_id', event_id)[0], null, message); }
    }
};

// -------------------------------------------------------------------------------------
// Function: 	RenderImportPage
// Description: Opens the import page for the clicked link (one of IMPORT_PAGES).
// -------------------------------------------------------------------------------------
function RenderImportPage(event) {
    event.preventDefault();
    if (!ConfirmLeaveAdminPage()) { // changes that haven't been saved (adminmenu.js)
        return;
    }
    var event_id = $(this).attr('event_id');
    var type = IMPORT_PAGES[this.id];
    $.ajax({
        url: type.url,
        type: 'POST',
        dataType: 'json',
        data: {method: type.page, event_id: event_id},
        success: function(results) {
            if (results[0] !== 'Pass') {
                ShowUploadStatus($(type.list_status), [].concat(results[1]).join(' '), true);
                return;
            }
            $("#main_content_container").html(results[1]);
            window.scrollTo(0, 0);
            RenderBackButton(type.back, event_id);

            $("#go_to_sponsorship_levels").on('click', function(click) {
                click.preventDefault();
                MarkAdminTool('sponsorship_level_management');
                RenderSponsorshipManagementInterface(event_id);
            });
            var boxes = $(".import_checkbox");
            boxes.on('change', function() {
                CountImports(type);
            });
            $("#import_select_all").toggle(boxes.length > 1).on('click', function(click) {
                click.preventDefault();
                boxes.prop('checked', boxes.not(':checked').length > 0);
                CountImports(type);
            });
            $("#import_button").on('click', function(click) {
                click.preventDefault();
                SaveImports(type);
            });
            CountImports(type);
        },
        error: function(xhr, status) {
            if (status !== 'abort') {
                ShowUploadStatus($(type.list_status), 'The ' + type.many.toLowerCase() + ' to import could not be loaded. Please try again.', true);
            }
        }
    });
}

// Keeps the Import and Select All buttons in step with the ticked boxes
function CountImports(type) {
    var boxes = $(".import_checkbox");
    var count = boxes.filter(':checked').length;
    $("#import_button").toggleClass('disabled', count === 0)
        .text(count === 0 ? 'Import Selected ' + type.many : 'Import ' + count + ' ' + (count === 1 ? type.one : type.many));
    $("#import_select_all").text(count === boxes.length ? 'Select None' : 'Select All');
}

// -------------------------------------------------------------------------------------
// Function: 	SaveImports
// Description: Adds the ticked items to the event, then returns to the tool's own page.
// -------------------------------------------------------------------------------------
function SaveImports(type) {
    var button = $("#import_button");
    if (button.hasClass('disabled')) {
        return;
    }
    var event_id = $("#import_container").attr('event_id');
    var status = $("#import_status");
    var data = {method: type.save, event_id: event_id, csrf_token: $("#import_container").attr('csrf_token')};
    $(".import_checkbox:checked").each(function() {
        var id = $(this).attr('item_id');
        var value = $("#import_value_" + id);  // e.g. a sponsor's level for this event
        data[type.field + '[' + id + ']'] = value.length ? value.val() || '' : '1';
    });

    button.addClass('disabled');
    ShowUploadProgress(status, 'Importing...');
    $.ajax({
        url: type.url,
        type: 'POST',
        dataType: 'json',
        data: data,
        success: function(results) {
            if (results[0] == 'Pass') {
                type.show_list(event_id, results[1]);
            } else {
                ShowUploadStatus(status, [].concat(results[1]).join(' '), true);
                button.removeClass('disabled');
            }
        },
        error: function(xhr, textStatus, error) {
            console.log('(SaveImports) failed:', xhr.status, textStatus, error, xhr.responseText);
            ShowUploadStatus(status, 'The ' + type.many.toLowerCase() + ' could not be imported. Please try again.', true);
            button.removeClass('disabled');
        }
    });
}

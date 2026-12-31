// -------------------------------------------------------------------------------------
// Events You Manage and Overlord Tools: the tools menu on the left of the account page
// (MyAccountInfo.php). The menus themselves come from RenderMyAccountManage and
// RenderOverlordTools in ACCOUNTManagement.php. Each tool opens beside it, in #main_content_container.
// -------------------------------------------------------------------------------------

// What each menu button's action opens. Called with the event's id, and the button as "this".
var ADMIN_TOOLS = {
    find_edit_registration:              function(event_id) { RenderFindEditRegistration(event_id); },
    addon_item_orders:                   function(event_id) { RenderAddonOrders(event_id); },
    registration_statistics_information: function(event_id) { RenderRegistrationStatistics(event_id); },
    email_list_generation:               function(event_id) { RenderEmailListGeneration(event_id); },
    download_labels_csv:                 function() { Download_Labels_CSV.call(this); },
    edit_registration_types:             function(event_id) { RenderRegistrationTypes(event_id); },
    edit_form_questions:                 function(event_id) { RenderEventQuestions(event_id); },
    edit_items_for_sale:                 function(event_id) { RenderItemsForSale(event_id); },
    edit_event_payments:                 function(event_id) { RenderEditEventSettings(event_id, 'payments'); },
    edit_event_settings:                 function(event_id) { RenderEditEventSettings(event_id, 'settings'); },
    edit_weekend_events:                 function(event_id) { RenderWeekendEvents(event_id); },
    render_local_attractions:            function() { RenderEditLocalAttraction.call(this); },
    sponsorship_level_management:        function(event_id) { RenderSponsorshipManagementInterface(event_id); },
    sponsor_management:                  function(event_id) { RenderSponsorManagementInterface(event_id); },
    create_event:                        function() { RenderCreateEvent(); }
};
var ADMIN_DOWNLOADS = ['download_labels_csv'];       // these leave the open tool where it is
var ADMIN_EVENT_KEY = 'nsxmeetup_managed_event';     // remembers the last event managed in this browser

// Fields that save themselves as they change (or only filter a list, or hold nothing worth keeping),
// so leaving them isn't losing anything
var ADMIN_SELF_SAVING_FIELDS = '#participant_name_search, #my_account_password_current, .regtype_enabled_checkbox, .experience_display_checkbox, .question_active_checkbox, .item_active_checkbox, .addon_paid_checkbox, .addon_picked_checkbox, #addon_order_search, #addon_order_filter, '
    + '[id^="participant_paid_checkbox_"], .event_banner_show_checkbox, .event_banner_frontpage_checkbox, input[type="file"][id$="_upload"], '
    + '#edit_sponsor_logo, #sponsor_management_interface input, #sponsorship_level_management_interface input';
// Requests that save a whole form
var ADMIN_FORM_SAVES = /^(SaveEventSettings|SaveRegistrant|SaveAddPassenger|(Add|Save)(RegistrationType|WeekendEvent|EventQuestion|ItemForSale)|Update(Sponsor|SponsorshipLevel)Details|EnterNew\w+|Import\w+|SaveMy\w+|ChangeMyPassword)$/;

var admin_page_requests = [];   // the open page's loading requests
var admin_changed_fields = [];  // fields typed in or picked since the last save
var admin_stripe_return = '';   // 'back' or 'expired' just after coming back from Stripe's sign-up page

// -------------------------------------------------------------------------------------
// Function: 	RenderMyAccountManage
// Description: Events You Manage: the event tools, for the event last managed in this
//              browser, or else the one the server picked (the next event).
// -------------------------------------------------------------------------------------
function RenderMyAccountManage() {
    LoadAdminMenu('RenderMyAccountManage');
}

// -------------------------------------------------------------------------------------
// Function: 	RenderOverlordTools
// Description: Overlord Tools: the site-wide tools, for overlords only.
// -------------------------------------------------------------------------------------
function RenderOverlordTools() {
    LoadAdminMenu('RenderOverlordTools');
}

// -------------------------------------------------------------------------------------
// Function: 	LoadAdminMenu
// Description: Gets a menu from the server (method), wires it up and opens its first
//              tool. With no menu, shows the server's message instead.
// -------------------------------------------------------------------------------------
function LoadAdminMenu(method) {
    $.ajax({
        url: 'ACCOUNTManagement.php',
        type: 'POST',
        data: {method: method},
        success: function(data) {
            var results = MyAccountResults(data);
            if (results[0] != 'Pass') {
                $("#main_content_container").html($('<p class="event_settings_error">').text([].concat(results[1] || ['The tools could not be loaded.']).join(' ')));
                return;
            }
            $("#admin_menu_content").html(results[1]);
            $("#admin_shell").toggleClass('active', results[1] !== '');

            var select = $("#admin_event_select");
            var last_event = '';
            try {
                last_event = localStorage.getItem(ADMIN_EVENT_KEY) || '';
            } catch (e) {}
            if (select.find('option').filter(function() { return this.value === last_event; }).length) {
                select.val(last_event);
            }
            select.data('event_id', select.val()).on('change', ChangeManagedEvent);
            $(".admin_menu_tool").on('click', function() {
                OpenAdminTool(this);
            });

            var first_tool = (admin_stripe_return && $('.admin_menu_tool[action="edit_event_payments"]')[0]) || $(".admin_menu_tool")[0];
            if (first_tool) {
                OpenAdminTool(first_tool);
            } else {
                $("#main_content_container").html(results[2]);
            }
        },
        error: function(xhr, status) {
            if (status !== 'abort') {
                $("#main_content_container").html('<p class="event_settings_error">The tools could not be loaded. Please reload the page.</p>');
            }
        }
    });
}

// -------------------------------------------------------------------------------------
// Function: 	ChangeManagedEvent
// Description: The event drop down. Opens the same tool for the chosen event.
// -------------------------------------------------------------------------------------
function ChangeManagedEvent() {
    var select = $(this);
    if (!ConfirmLeaveAdminPage()) {
        select.val(select.data('event_id'));  // stay on the event they were editing
        return;
    }
    select.data('event_id', select.val());
    try {
        localStorage.setItem(ADMIN_EVENT_KEY, select.val());
    } catch (e) {}

    OpenAdminTool($(".admin_menu_tool.active")[0] || $(".admin_menu_tool")[0], true);
}

// -------------------------------------------------------------------------------------
// Function: 	OpenAdminTool
// Description: Opens a menu button's tool for the chosen event. already_confirmed skips
//              the unsaved changes question when it has just been asked.
// -------------------------------------------------------------------------------------
function OpenAdminTool(button, already_confirmed) {
    var action = $(button).attr('action');
    var event_id = $("#admin_event_select").val();
    // Some of the tools read these from the button that opened them
    $(button).attr({event_id: event_id || '', event_name: $("#admin_event_select option:selected").text()});

    if (ADMIN_DOWNLOADS.indexOf(action) !== -1) {
        ToggleAdminMenu(false);
        ADMIN_TOOLS[action].call(button, event_id);
        return;
    }
    if (!already_confirmed && !ConfirmLeaveAdminPage()) {
        return;
    }
    ToggleAdminMenu(false);
    MarkAdminTool(action);
    StartAccountPage();

    // A long page may have been scrolled down - start the new one at its top
    var shell_top = $("#admin_shell").offset().top;
    if ($(window).scrollTop() > shell_top) {
        window.scrollTo(0, shell_top);
    }
    ADMIN_TOOLS[action].call(button, event_id);
}

// Highlights the open tool in the menu
function MarkAdminTool(action) {
    $(".admin_menu_tool").removeClass('active').removeAttr('aria-current');
    $('.admin_menu_tool[action="' + action + '"]').addClass('active').attr('aria-current', 'page');
}

// -------------------------------------------------------------------------------------
// Function: 	StartAccountPage
// Description: Gets #main_content_container ready for another page: stops anything still
//              loading for the last one, so it can't appear over the new one.
// -------------------------------------------------------------------------------------
function StartAccountPage() {
    var requests = admin_page_requests;
    admin_page_requests = [];
    requests.forEach(function(xhr) { xhr.abort(); });
    admin_changed_fields = [];
    if (window.tinymce) {
        tinymce.remove();
    }
    $("#main_content_container").html('<p id="account_page_loading">Loading...</p>');
}

// -------------------------------------------------------------------------------------
// Function: 	OpenStripeReturn
// Description: Stripe sends an admin back to MyAccountInfo.php?stripe_event=N&stripe=back
//              after its sign-up page: open that event's Payment Options. Returns false
//              for an ordinary visit.
// -------------------------------------------------------------------------------------
function OpenStripeReturn() {
    var params = new URLSearchParams(window.location.search);
    var event_id = params.get('stripe_event') || '';
    if (!/^\d+$/.test(event_id)) {
        return false;
    }
    admin_stripe_return = (params.get('stripe') === 'expired') ? 'expired' : 'back';
    try {
        localStorage.setItem(ADMIN_EVENT_KEY, event_id);
    } catch (e) {}
    history.replaceState(null, '', window.location.pathname);  // so a reload is an ordinary visit
    $("#myaccount_link_managing")[0].click();
    return true;
}

// Hides the menu, for the header's other pages (Account Information, Events You've Registered For)
function CloseAdminMenu() {
    ToggleAdminMenu(false);
    $("#admin_shell").removeClass('active');
    $("#admin_menu_content").empty();
}

// The menu slides in from the left on phones and tablets
function ToggleAdminMenu(open) {
    $("#admin_shell").toggleClass('menu_open', open);
    $("#admin_menu_toggle").attr('aria-expanded', open ? 'true' : 'false');
}

// -------------------------------------------------------------------------------------
// Function: 	HasUnsavedChanges
// Description: True if a field on the open page has been changed and not saved. Fields
//              that are gone (the page was redrawn) or hidden (a cancelled edit box)
//              don't count.
// -------------------------------------------------------------------------------------
function HasUnsavedChanges() {
    var changed = admin_changed_fields.some(function(field) {
        if (!document.contains(field) || !$(field).parent().is(':visible')) {
            return false;
        }
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.checked !== field.defaultChecked;
        }
        if (field.tagName === 'SELECT') {
            var original = $(field).find('option').filter(function() { return this.defaultSelected; }).last();
            return field.value !== (original.length ? original.val() : (field.options.length ? field.options[0].value : ''));
        }
        return field.value !== field.defaultValue;
    });
    return changed || !!(window.tinymce && tinymce.get().some(function(editor) { return editor.isDirty(); }));
}

function ConfirmLeaveAdminPage() {
    return !HasUnsavedChanges() || confirm("You have changes that haven't been saved. Leave this page without saving them?");
}

// The posted method of a jQuery request, whether its data is a query string or a FormData
function PostedMethod(settings) {
    if (window.FormData && settings.data instanceof FormData) {
        return String(settings.data.get('method') || '');
    }
    var match = /(?:^|&)method=([^&]*)/.exec(settings.data || '');
    return match ? decodeURIComponent(match[1]) : '';
}

$(document).ready(function() {
    $("#admin_menu_toggle").on('click', function() {
        ToggleAdminMenu(!$("#admin_shell").hasClass('menu_open'));
    });
    $("#admin_menu_shade").on('click', function() {
        ToggleAdminMenu(false);
    });
    $(document).on('keydown', function(event) {
        if (event.key === 'Escape') {
            ToggleAdminMenu(false);
        }
    });

    // Only fields the user has clicked or typed in count as changed: browsers and password managers
    // fill in saved logins and addresses by themselves. (isTrusted: some of them fake the clicks too.)
    ['pointerdown', 'click', 'keydown', 'paste', 'drop'].forEach(function(type) {
        $("#main_content_container")[0].addEventListener(type, function(event) {
            if (event.isTrusted && event.key !== 'Tab') {
                event.target.admin_touched = true;
            }
        }, true);
    });
    $("#main_content_container").on('input change', 'input, select, textarea', function() {
        if (this.admin_touched && !$(this).is(ADMIN_SELF_SAVING_FIELDS) && admin_changed_fields.indexOf(this) === -1) {
            admin_changed_fields.push(this);
        }
    });

    // Home and Log Out leave the page altogether. In the capture phase, to ask before the
    // phone menu's own click handling. (The other header links ask for themselves.)
    document.addEventListener('click', function(event) {
        var link = event.target.closest ? event.target.closest('#header a[href$=".php"], #navPanel a[href$=".php"]') : null;
        if (link && !ConfirmLeaveAdminPage()) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    $(document).ajaxSend(function(event, xhr, settings) {
        if (/^(NewRender|Render|CreateConfirmationPage|CreateEnterNewEventPage)/.test(PostedMethod(settings))) {
            admin_page_requests.push(xhr);
        }
    }).ajaxSuccess(function(event, xhr, settings) {
        if (ADMIN_FORM_SAVES.test(PostedMethod(settings)) && !/^\s*\["fail/i.test(xhr.responseText || '')) {
            admin_changed_fields = [];
        }
    }).ajaxError(function(event, xhr, settings, error) {
        if (error !== 'abort') {  // most tools leave the page as it was when they can't be loaded
            $("#account_page_loading").addClass('event_settings_error').text('This page could not be loaded. Please try again.');
        }
    }).ajaxComplete(function(event, xhr) {
        admin_page_requests = admin_page_requests.filter(function(request) { return request !== xhr; });
    });
});

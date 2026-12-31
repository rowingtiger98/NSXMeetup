// -------------------------------------------------------------------------------------
// Add-On Orders (ORDERManagement.php): what registrants ordered, with Paid and Picked Up
// checkboxes that save as soon as they change.
// -------------------------------------------------------------------------------------
function RenderAddonOrders(event_id) {
    $.ajax({
        url: 'ORDERManagement.php',
        type: 'POST',
        dataType: 'json',
        data: {method: 'RenderAddonOrders', event_id: event_id},
        success: function(results) {
            if (results[0] != 'Pass') {
                $("#main_content_container").html($('<p class="event_settings_error">').text([].concat(results[1]).join(' ')));
                return;
            }
            $("#main_content_container").html(results[1]);
            $("#addon_order_search").on('input', FilterAddonOrders);
            $("#addon_order_filter").on('change', FilterAddonOrders);
            $("#addon_download_button").on('click', DownloadAddonOrders);
            $("#addon_orders").on('change', '.addon_paid_checkbox', function() {
                SaveAddonOrderCheckbox(this, {method: 'SetAddonOrderPaid', participant_id: $(this).closest('.addon_order').attr('participant_id'), paid: this.checked ? '1' : '0'});
            }).on('change', '.addon_picked_checkbox', function() {
                SaveAddonOrderCheckbox(this, {method: 'SetAddonItemPickedUp', order_id: $(this).attr('order_id'), picked_up: this.checked ? '1' : '0'});
            });
        },
        error: function(xhr, status) {
            if (status !== 'abort') {
                $("#main_content_container").html('<p class="event_settings_error">The add-on orders could not be loaded. Please try again.</p>');
            }
        }
    });
}

// Saves a checkbox and updates the totals. If that fails, it goes back to how it was.
function SaveAddonOrderCheckbox(checkbox, data) {
    var tool = $("#addon_orders");
    var show = function(text, failed) {
        $("#addon_order_messages").html($('<p>').toggleClass('event_settings_error', failed).text(text));
    };
    checkbox.disabled = true;
    $.ajax({
        url: 'ORDERManagement.php',
        type: 'POST',
        dataType: 'json',
        data: $.extend({event_id: tool.attr('event_id'), csrf_token: tool.attr('csrf_token')}, data),
        success: function(results) {
            if (results[0] != 'Pass') {
                checkbox.checked = !checkbox.checked;
                show([].concat(results[1]).join(' '), true);
                return;
            }
            $("#addon_summary").html(results[1].summary);
            show(results[1].message, false);
        },
        error: function() {
            checkbox.checked = !checkbox.checked;
            show('The change could not be saved. Please try again.', true);
        },
        complete: function() {
            checkbox.disabled = false;
        }
    });
}

// Shows the orders that match the search box and the drop down
function FilterAddonOrders() {
    var words = $("#addon_order_search").val().toLowerCase().split(/\s+/).filter(Boolean);
    var filter = $("#addon_order_filter").val();
    var shown = 0;
    $(".addon_order").each(function() {
        var text = $(this).text().toLowerCase();
        var match = words.every(function(word) { return text.indexOf(word) !== -1; });
        if (filter === 'unpaid') {
            match = match && !$(this).find('.addon_paid_checkbox').prop('checked');
        } else if (filter === 'pickup') {
            match = match && $(this).find('.addon_picked_checkbox:not(:checked)').length > 0;
        }
        $(this).toggle(match);
        shown += match ? 1 : 0;
    });
    $("#addon_no_matches").toggle(shown === 0);
}

function DownloadAddonOrders() {
    $.ajax({
        url: 'ORDERManagement.php',
        type: 'POST',
        dataType: 'json',
        data: {method: 'DownloadAddonOrders', event_id: $("#addon_orders").attr('event_id')},
        success: function(results) {
            if (results[0] != 'Pass') {
                $("#addon_order_messages").html($('<p class="event_settings_error">').text([].concat(results[1]).join(' ')));
                return;
            }
            // The mark at the start tells Excel the file is UTF-8, so accented names come out right
            var url = URL.createObjectURL(new Blob(['\ufeff' + results[1]], {type: 'text/csv;charset=utf-8'}));
            var link = $('<a>').attr({href: url, download: 'addon_orders.csv'}).appendTo('body');
            link[0].click();
            link.remove();
            setTimeout(function() { URL.revokeObjectURL(url); }, 1000);
        },
        error: function() {
            $("#addon_order_messages").html('<p class="event_settings_error">The orders could not be downloaded. Please try again.</p>');
        }
    });
}

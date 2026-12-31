// -------------------------------------------------------------------------------------
// Add-On Items (ITEMManagement.php): the list of an event's items, and the Add / Edit
// box with their pictures and options. Shares its messages and button helpers with the
// Registration Types tool (regtypes.js).
// -------------------------------------------------------------------------------------
var item_option_number = 0;  // makes each option's input ids unique

// -------------------------------------------------------------------------------------
// Function: 	RenderItemsForSale
// Description: Opens the Add-On Items tool for an event.
// -------------------------------------------------------------------------------------
function RenderItemsForSale(event_id) {
	$.ajax({
	    url: 'ITEMManagement.php',
	    type: 'POST',
	    dataType: 'json',
	    data: {method: 'RenderItemsForSale', event_id: event_id},
	    success: function(results) {
            if (results[0] != 'Pass') {
                $("#main_content_container").html('<p class="event_settings_error">' + EscapeRegTypeText([].concat(results[1]).join(' ')) + '</p>');
                return;
            }
            $("#main_content_container").html(results[1]);
            $(document).off('keydown.item_modal').on('keydown.item_modal', function(event) {
                if (event.key === 'Escape' && $("#item_modal").is(':visible')) {
                    CloseItemForm(event);
                }
            });
            // Delegated, so the buttons keep working after the list is redrawn
            $("#item_tool")
                .on('click', '#item_add_button', function(event) {
                    event.preventDefault();
                    OpenItemForm('', {});
                })
                .on('click', '.item_edit_button', function(event) {
                    event.preventDefault();
                    var row = $(this).closest('.item_row');
                    OpenItemForm(row.attr('item_id'), JSON.parse(row.attr('item_data')), row.find('.item_active_checkbox').prop('checked'));
                })
                .on('change', '.item_active_checkbox', SetItemForSaleActive)
                .on('click', '.item_move_button', MoveItemForSale)
                .on('click', '.item_delete_button', DeleteItemForSale)
                .on('click', '.item_cancel_button', CloseItemForm)
                .on('click', '#item_save_button', SaveItemForSale)
                .on('input', '.item_amount', FilterRegistrationTypeCost)
                .on('change', '#item_picture_file', AddItemPictures)
                .on('click', '.item_picture_main_button', function(event) {
                    event.preventDefault();
                    var pictures = $("#item_form").data('pictures');
                    pictures.unshift(pictures.splice($(this).closest('.item_picture').index(), 1)[0]);
                    ShowItemPictures();
                })
                .on('click', '.item_picture_remove_button', function(event) {
                    event.preventDefault();
                    $("#item_form").data('pictures').splice($(this).closest('.item_picture').index(), 1);
                    ShowItemPictures();
                })
                .on('click', '#item_add_option_button', function(event) {
                    event.preventDefault();
                    AddItemOption({}).find('.item_option_label').focus();
                })
                .on('click', '.item_remove_option_button', function(event) {
                    event.preventDefault();
                    $(this).closest('.item_option').remove();
                })
                .on('click', '.item_option_up_button', function(event) {
                    event.preventDefault();
                    var option = $(this).closest('.item_option');
                    option.insertBefore(option.prev());
                })
                .on('change', '.item_option_type', function() {
                    ShowItemOptionSettings($(this).closest('.item_option'));
                })
                .on('click', '.item_add_choice_button', function(event) {
                    event.preventDefault();
                    AddItemChoice($(this).closest('.item_option'), {}).find('.item_choice_text').focus();
                })
                .on('click', '.item_remove_choice_button', function(event) {
                    event.preventDefault();
                    $(this).closest('.item_choice').remove();
                });
	    },
	    error: function(xhr, status) {
            if (status !== 'abort') {
                $("#main_content_container").html('<p class="event_settings_error">The add-on items could not be loaded. Please try again.</p>');
            }
	    }
	  });
}

// -------------------------------------------------------------------------------------
// Function: 	OpenItemForm
// Description: Shows the Add / Edit box: empty for a new item (item_id ''), or filled
//              with a row's item_data.
// -------------------------------------------------------------------------------------
function OpenItemForm(item_id, data, active) {
    var form = $("#item_form");
    form.attr('item_id', item_id);
    $("#item_modal_title").text(item_id ? 'Edit Item' : 'Add an Item');
    form.find('[item_field]').not(':checkbox').each(function() {
        $(this).val(data[$(this).attr('item_field')] || '');
    });
    $("#item_active").prop('checked', item_id ? active : true);
    form.data('pictures', (data.pictures || []).slice());
    ShowItemPictures();
    $("#item_options").empty();
    $.each(data.options || [], function(i, option) {
        AddItemOption(option);
    });
    form.find('.regtype_messages').empty();

    form.find('input, textarea').each(function() {  // what's in the box now is what counts as unchanged
        this.defaultValue = this.value;
        this.defaultChecked = this.checked;
    });
    form.data('opened_as', ItemFormSnapshot());
    admin_changed_fields = [];
    $("#item_modal").show().scrollTop(0);
    $("#item_name").focus();
}

// Everything in the box, to tell if it has changed
function ItemFormSnapshot() {
    var form = $("#item_form");
    var values = form.find('[item_field]').map(function() {
        return this.type === 'checkbox' ? this.checked : this.value;
    }).get();
    return JSON.stringify([values, ItemFormOptions(), $.map(form.data('pictures'), function(picture) { return picture.url; })]);
}

function CloseItemForm(event) {
    event.preventDefault();
    if (ItemFormSnapshot() !== $("#item_form").data('opened_as') && !confirm("This item has changes that haven't been saved. Close it without saving them?")) {
        return;
    }
    $("#item_modal").hide();
}

// -------------------------------------------------------------------------------------
// Pictures: #item_form's 'pictures' is the list, main picture first - each {path, url}
// for one already saved, or {file, url} for a new one.
// -------------------------------------------------------------------------------------
function ShowItemPictures() {
    var pictures = $("#item_form").data('pictures');
    var max = parseInt($("#item_tool").attr('max_pictures'), 10);
    $("#item_pictures").empty();
    $.each(pictures, function(i, picture) {
        var box = $('<div class="item_picture"></div>').append($('<img>').attr({src: picture.url, alt: 'Picture ' + (i + 1)}));
        box.append(i === 0 ? '<span class="item_picture_main">Main picture</span>' : '<a href="#" class="button small item_picture_main_button">Make Main</a>');
        box.append('<a href="#" class="button small item_picture_remove_button">Remove</a>');
        $("#item_pictures").append(box);
    });
    $("#item_picture_file").toggle(pictures.length < max);
}

function AddItemPictures() {
    var form = $("#item_form");
    var pictures = form.data('pictures');
    var max = parseInt($("#item_tool").attr('max_pictures'), 10);
    var problems = [];
    $.each(Array.prototype.slice.call(this.files), function(i, file) {
        if (['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) === -1) {
            problems.push(file.name + ' is not a JPEG, PNG or WebP picture.');
        } else if (file.size > FRONTPAGE_IMAGE_MAX_BYTES) {
            problems.push(file.name + ' is too large. Please choose one under 10 MB.');
        } else if (pictures.length >= max) {
            problems.push(file.name + ' was not added - an item can have at most ' + max + ' pictures.');
        } else {
            pictures.push({file: file, url: URL.createObjectURL(file)});
        }
    });
    this.value = '';  // so the same picture can be chosen again after it's removed
    ShowItemPictures();
    if (problems.length) {
        ShowRegistrationTypeMessages(form.find('.regtype_messages'), problems, true);
    } else {
        form.find('.regtype_messages').empty();
    }
}

// -------------------------------------------------------------------------------------
// Options
// -------------------------------------------------------------------------------------
function AddItemOption(data) {
    var option = $($("#item_option_template").prop('content')).children().clone();
    var prefix = 'item_option_' + (++item_option_number) + '_';
    option.attr('option_id', data.id || '');
    $.each(['label', 'type', 'price', 'required'], function(i, key) {
        var input = option.find('.item_option_' + key).attr('id', prefix + key);
        input.siblings('label').attr('for', prefix + key);
        if (key === 'required') {
            input.prop('checked', !!data.required);
        } else if (data[key]) {
            input.val(data[key]);
        }
    });
    $("#item_options").append(option);
    $.each(data.choices || [], function(i, choice) {
        AddItemChoice(option, choice);
    });
    ShowItemOptionSettings(option);
    return option;
}

// Shows the settings for the option's type. One with choices starts with two empty ones.
function ShowItemOptionSettings(option) {
    var type = option.find('.item_option_type');
    var has_choices = type.find('option:selected').attr('has_choices') === '1';
    option.find('.item_option_choices_section').toggle(has_choices);
    option.find('.item_option_price_section').toggle(type.val() === 'CHECKBOX');
    if (has_choices && option.find('.item_choice').length === 0) {
        AddItemChoice(option, {});
        AddItemChoice(option, {});
    }
}

function AddItemChoice(option, data) {
    var choice = $($("#item_choice_template").prop('content')).children().clone();
    choice.attr('choice_key', data.key || '');
    choice.find('.item_choice_text').val(data.text || '');
    choice.find('.item_choice_price').val(data.price || '');
    option.find('.item_option_choices').append(choice);
    return choice;
}

// The options as ItemPostedOptions (ITEMManagement.php) reads them
function ItemFormOptions() {
    return $("#item_options .item_option").map(function() {
        var option = $(this);
        return {
            id: option.attr('option_id'),
            type: option.find('.item_option_type').val(),
            label: option.find('.item_option_label').val(),
            required: option.find('.item_option_required').prop('checked') ? 1 : 0,
            price: option.find('.item_option_price').val(),
            choices: option.find('.item_choice').map(function() {
                return {key: $(this).attr('choice_key'), text: $(this).find('.item_choice_text').val(), price: $(this).find('.item_choice_price').val()};
            }).get()
        };
    }).get();
}

// -------------------------------------------------------------------------------------
// Function: 	SendItemRequest
// Description: Posts a change for one item. data is a FormData or null, and messages gets
//              any errors. on_pass is called with the server's result when it succeeds,
//              and on_done always, with true if it succeeded.
// -------------------------------------------------------------------------------------
function SendItemRequest(method, item_id, data, extra, messages, on_pass, on_done) {
    var tool = $("#item_tool");
    var passed = false;
    data = data || new FormData();
    data.append('method', method);
    data.append('event_id', tool.attr('event_id'));
    data.append('csrf_token', tool.attr('csrf_token'));
    data.append('item_id', item_id);
    $.each(extra, function(key, value) {
        data.append(key, value);
    });

	$.ajax({
	    url: 'ITEMManagement.php',
	    type: 'POST',
	    dataType: 'json',
	    data: data,
	    processData: false,
	    contentType: false,
	    success: function(results) {
            if (results[0] == 'Pass') {
                passed = true;
                on_pass(results[1]);
            } else {
                ShowRegistrationTypeMessages(messages, [].concat(results[1]), true);
            }
	    },
	    error: function(xhr, status, error) {
            console.log('(' + method + ') request failed:', xhr.status, status, error, xhr.responseText);
            var reason = (method === 'AddItemForSale' || method === 'SaveItemForSale') ? ' If you added pictures, they may be too large to send together - try saving with one at a time.' : ' Please try again.';
            ShowRegistrationTypeMessages(messages, ['The request could not be completed.' + reason], true);
	    },
	    complete: function() {
            if (on_done) {
                on_done(passed);
            }
	    }
	  });
}

function SaveItemForSale(event) {
    event.preventDefault();
    var button = $(this);
    if (button.hasClass('disabled')) {
        return;
    }
    var form = $("#item_form");
    var item_id = form.attr('item_id');
    var data = new FormData();
    form.find('[item_field]').each(function() {
        data.append($(this).attr('item_field'), (this.type === 'checkbox') ? (this.checked ? '1' : '0') : $(this).val());
    });
    data.append('options', JSON.stringify(ItemFormOptions()));
    data.append('pictures', JSON.stringify($.map(form.data('pictures'), function(picture, i) {
        if (picture.path) {
            return picture.path;
        }
        data.append('picture_' + i, picture.file);
        return 'picture_' + i;
    })));

    SendItemRequest(item_id ? 'SaveItemForSale' : 'AddItemForSale', item_id, data, {}, form.find('.regtype_messages'), function(list_html) {
        $("#item_modal").hide();
        $("#item_list").html(list_html);
        ShowRegistrationTypeMessages($("#item_list_messages"), [item_id ? 'Item saved.' : 'Item added.'], false);
    }, BusyRegistrationTypeButton(button, 'Saving...'));
}

// Saves a row's For Sale checkbox as soon as it changes. If that fails, it goes back to how it was.
function SetItemForSaleActive() {
    var checkbox = $(this);
    var active = this.checked;
    checkbox.prop('disabled', true);
    SendItemRequest('SetItemForSaleActive', checkbox.closest('.item_row').attr('item_id'), null, {active: active ? '1' : '0'}, $("#item_list_messages"), function(message) {
        ShowRegistrationTypeMessages($("#item_list_messages"), [message], false);
    }, function(passed) {
        checkbox.prop('disabled', false);
        if (!passed) {
            checkbox.prop('checked', !active);
        }
    });
}

function MoveItemForSale(event) {
    event.preventDefault();
    var button = $(this);
    if (button.hasClass('disabled')) {
        return;
    }
    $("#item_list .item_move_button").addClass('disabled');
    SendItemRequest('MoveItemForSale', button.closest('.item_row').attr('item_id'), null, {direction: button.attr('direction')}, $("#item_list_messages"), function(list_html) {
        $("#item_list").html(list_html);
        $("#item_list_messages").empty();
    }, function() {
        $("#item_list .item_move_button").removeClass('disabled');
    });
}

// The first click asks for confirmation on the button itself; a second within a few seconds deletes the item
function DeleteItemForSale(event) {
    event.preventDefault();
    var button = $(this);
    if (button.hasClass('disabled')) {
        return;
    }
    if (!button.hasClass('regtype_confirm_delete')) {
        button.addClass('regtype_confirm_delete').text('Click again to delete');
        setTimeout(function() {
            button.removeClass('regtype_confirm_delete').text('Delete');
        }, 4000);
        return;
    }
    button.removeClass('regtype_confirm_delete').text('Delete');  // so a failed delete asks again
    SendItemRequest('DeleteItemForSale', button.closest('.item_row').attr('item_id'), null, {}, $("#item_list_messages"), function(list_html) {
        $("#item_list").html(list_html);
        ShowRegistrationTypeMessages($("#item_list_messages"), ['Item deleted.'], false);
    }, BusyRegistrationTypeButton(button, 'Deleting...'));
}

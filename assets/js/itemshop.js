// -------------------------------------------------------------------------------------------
// Add-On Items on the registration form (RenderItemShop in itemOrders.php). Each item's Add
// button puts a copy of its <template> - the item's options and a quantity - on the card.
// What's on the page is what's ordered: ItemShopOrder() is sent with the main registrant
// (EnterUserToParticipantDatabase in register.js), and the server checks and prices it again.
// -------------------------------------------------------------------------------------------
var ITEM_SHOP_KEY = 'nsxmeetup_item_shop_';
var item_shop_ids = 0;

function InitItemShop() {
	var shop = $("#item_shop");
	shop.on('click', '.shop_add_button', function() {
		AddItemShopLine($(this).closest('.shop_item')).find('select, input, textarea').first().trigger('focus');
	});
	shop.on('click', '.shop_remove_button', function() {
		$(this).closest('.shop_line').remove();
		UpdateItemShop();
	});
	shop.on('click', '.shop_item_thumbnail', function() {
		$(this).addClass('selected').siblings().removeClass('selected');
		$(this).closest('.shop_item_pictures').find('.shop_item_picture').attr('src', $(this).find('img').attr('src'));
	});
	shop.on('change input', '.shop_line :input', function() {
		$(this).closest('.shop_option').removeClass('missing');
		UpdateItemShop();
	});
	UpdateItemShop();
}

// Adds an order line to an item's card, giving its fields and labels their own ids
function AddItemShopLine(item) {
	var line = $(item.children('template').prop('content').firstElementChild.cloneNode(true));
	line.find(':input').not('button').each(function() {
		var id = 'shop_field_' + (++item_shop_ids);
		this.id = id;
		var label = $(this).next('label');
		(label.length ? label : $(this).prevAll('label').first()).attr('for', id);
	});
	line.find('.shop_option').each(function() {
		$(this).find('input[type="radio"]').attr('name', 'shop_radio_' + (++item_shop_ids));
	});
	item.children('.shop_lines').append(line);
	UpdateItemShop();
	return line;
}

// Prices, the total, and how many more of each item can be added
function UpdateItemShop() {
	var total = 0;
	var money = function(cents) { return '$' + (cents / 100).toFixed(2); };
	$("#item_shop .shop_item").each(function() {
		var item = $(this);
		var lines = item.find('.shop_line');
		var ordered = 0;
		lines.each(function() { ordered += parseInt($(this).find('.shop_quantity').val(), 10); });
		var more = Math.max(0, parseInt(item.attr('limit'), 10) - ordered);

		lines.each(function() {
			var quantity = parseInt($(this).find('.shop_quantity').val(), 10);
			var cents = parseInt(item.attr('cents'), 10);
			$(this).find('.shop_option option:selected, .shop_option input:checked').each(function() {
				cents += parseInt($(this).attr('cents'), 10) || 0;
			});
			$(this).find('.shop_line_total').text(money(cents * quantity));
			total += cents * quantity;
			$(this).find('.shop_quantity option').each(function() {
				this.disabled = parseInt(this.value, 10) > quantity + more;
			});
		});
		var button = item.children('.shop_add_button');
		button.prop('disabled', more === 0).toggleClass('disabled', more === 0);
		button.text(lines.length === 0 ? button.attr('add_text') : (more === 0 ? 'Limit Reached' : 'Add Another'));
	});
	$("#item_shop_total").text(money(total));
}

// An option's answer: a choice's key, a list of keys, true / false, or text
function ItemShopAnswer(option) {
	switch (option.attr('option_type')) {
		case 'CHECKBOX':
			return option.find('input').is(':checked');
		case 'CHECKBOXES':
			return option.find('input:checked').map(function() { return this.value; }).get();
		case 'RADIO':
			return option.find('input:checked').val() || '';
		default:
			return $.trim(option.find('select, input, textarea').val());
	}
}

// The order, as ItemCheckOrder (itemOrders.php) reads it
function ItemShopOrder() {
	return $("#item_shop .shop_line").map(function() {
		var answers = {};
		$(this).find('.shop_option').each(function() {
			answers[$(this).attr('option_id')] = ItemShopAnswer($(this));
		});
		return {item_id: $(this).closest('.shop_item').attr('item_id'), quantity: parseInt($(this).find('.shop_quantity').val(), 10), answers: answers};
	}).get();
}

// False if a required option is blank - those are outlined in yellow, like the rest of the form
function ItemShopComplete() {
	var complete = true;
	$('#item_shop .shop_line .shop_option[required_option="1"]').each(function() {
		var answer = ItemShopAnswer($(this));
		var missing = (answer === false || answer.length === 0);
		$(this).toggleClass('missing', missing);
		complete = complete && !missing;
	});
	return complete;
}

// Kept for Change Registration on the checkout page, like the rest of the form (SaveRegistrationForm)
function SaveItemShop(event_id) {
	try {
		sessionStorage.setItem(ITEM_SHOP_KEY + event_id, JSON.stringify(ItemShopOrder()));
	} catch (e) {}
}

function RestoreItemShop(event_id) {
	var order = null;
	try {
		order = JSON.parse(sessionStorage.getItem(ITEM_SHOP_KEY + event_id));
		sessionStorage.removeItem(ITEM_SHOP_KEY + event_id);
	} catch (e) {}
	(Array.isArray(order) ? order : []).forEach(function(saved) {
		var item = $('#item_shop .shop_item[item_id="' + parseInt(saved.item_id, 10) + '"]');
		if (!item.children('.shop_add_button:enabled').length) {
			return; // no longer for sale, or no more left
		}
		var line = AddItemShopLine(item);
		line.find('.shop_option').each(function() {
			var answer = saved.answers[$(this).attr('option_id')];
			var fields = $(this).find(':input');
			switch ($(this).attr('option_type')) {
				case 'CHECKBOX':
					fields.prop('checked', answer === true);
					break;
				case 'CHECKBOXES':
				case 'RADIO':
					var picked = [].concat(answer);
					fields.each(function() { this.checked = picked.indexOf(this.value) !== -1; });
					break;
				case 'SELECT':
					if (fields.find('option').filter(function() { return this.value === answer; }).length) {
						fields.val(answer);
					}
					break;
				default:
					fields.val(answer);
			}
		});
		var quantity = line.find('.shop_quantity');
		if (quantity.find('option:enabled').filter(function() { return this.value === String(saved.quantity); }).length) {
			quantity.val(String(saved.quantity));
		}
		UpdateItemShop();
	});
}

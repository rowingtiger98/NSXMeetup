<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  ADD-ON ITEMS                                               */
/*                                                             */
/*  Admin tool for the things an event sells during            */
/*  registration (nsx_meetup_addon_items): name, description, price, */
/*  up to three pictures, limits, and the options a buyer      */
/*  picks from (nsx_meetup_addon_item_options - sizes, colors, a     */
/*  name to print...). Separate from the registration form     */
/*  questions, which every registrant answers.                 */
/*  Every request must come from a logged-in admin of the      */
/*  event (or an overlord), and changes must carry the         */
/*  session's CSRF token. Only the methods listed below can be */
/*  called.                                                    */
/*                                                             */
/*  Orders (nsx_meetup_addon_item_orders) copy the item's name,      */
/*  price and answers, so an item can be edited after it has   */
/*  been ordered, but not deleted - it can be turned off.      */
/*                                                             */
/*  The list and form use the Registration Types tool's styles */
/*  (regtype_* classes in nsxmeetup.css), plus the item_*      */
/*  classes in admintools.css.                                 */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/eventAdmin.php';
require_once __DIR__ . '/eventImages.php';  // EventItemImageDirectory(), ItemImages(), ItemImageURL(), CheckFrontpageImageUpload(), SaveFrontpageImage()

app_session_start();

const ITEM_METHODS = ['RenderItemsForSale', 'AddItemForSale', 'SaveItemForSale', 'SetItemForSaleActive', 'MoveItemForSale', 'DeleteItemForSale'];

/* Option types: 'choices' - the admin lists choices to pick from. (items.js reads these from the form) */
const ITEM_OPTION_TYPES = [
    'SELECT'     => ['name' => 'Drop-down list',              'choices' => true],
    'RADIO'      => ['name' => 'Buttons - pick one',          'choices' => true],
    'CHECKBOXES' => ['name' => 'Checkboxes - pick any',       'choices' => true],
    'CHECKBOX'   => ['name' => 'Single checkbox',             'choices' => false],
    'TEXT'       => ['name' => 'Text box - one line',         'choices' => false],
    'TEXTAREA'   => ['name' => 'Text box - several lines',    'choices' => false],
];
const ITEM_NAME_MAX        = 100;    // ITEM_Name and OPTION_Label are varchar(100)
const ITEM_DESCRIPTION_MAX = 5000;
const ITEM_CHOICE_TEXT_MAX = 100;
const ITEM_OPTIONS_MAX     = 15;
const ITEM_CHOICES_MAX     = 60;
const ITEM_QUANTITY_MAX    = 100000;
const ITEM_PRICE_MAX       = 9999.99;
const ITEM_IMAGE_MAX_SIZE  = 1200;   // pictures are scaled to fit a 1200 x 1200 box
const ITEM_PREVIEW         = 120;    // characters of the description shown in the list

if (isset($_POST['method']) && in_array($_POST['method'], ITEM_METHODS, true)) {
    $_POST['method']();
}

/* ************************************************************************ */
/* Function:    ItemLoadEvent                                               */
/* Description: Loads and authorizes the posted event like                  */
/*              EventAdminLoadEvent, checks the CSRF token for changes, and */
/*              makes sure the items tables have been created.              */
/* Inputs:      $is_change - true for requests that change data.            */
/* Returns:     [PDO, array]                                                */
/* ************************************************************************ */
function ItemLoadEvent($is_change) {
    list($pdo, $event) = EventAdminLoadEvent();
    if ($is_change && !app_csrf_valid($_POST['csrf_token'] ?? null)) {
        EventAdminRespond('Fail', ['This page has expired. Reload the page and try again.']);
    }
    try {
        foreach (['nsx_meetup_addon_items', 'nsx_meetup_addon_item_options', 'nsx_meetup_addon_item_orders'] as $table) {
            $pdo->query('SELECT 1 FROM '.$table.' LIMIT 1')->closeCursor();
        }
    } catch (PDOException $e) {
        error_log('ItemLoadEvent: '.$e->getMessage());
        EventAdminRespond('Fail', ['Add-On Items aren\'t set up yet: their database tables are missing (migrations/2026-12-30_items_for_sale.sql).']);
    }
    return [$pdo, $event];
}

/* ************************************************************************ */
/* Function:    ItemPosted                                                  */
/* Description: The posted item's row, if it belongs to the event. Ends the */
/*              request otherwise.                                          */
/* Returns:     array                                                       */
/* ************************************************************************ */
function ItemPosted(PDO $pdo, $event_id) {
    $item_id = filter_var($_POST['item_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($item_id !== false) {
        $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_addon_items WHERE ITEM_ID = ? AND EVENT_ID = ?');
        $stmt->execute([$item_id, $event_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }
    EventAdminRespond('Fail', ['That item could not be found. Reload the page and try again.']);
}

/* ************************************************************************ */
/* Function:    ItemOptions                                                 */
/* Description: The options of the event's items, in order.                 */
/* Returns:     array - ITEM_ID => list of ['id', 'type', 'label',          */
/*              'required', 'cents', 'choices' => list of ['key', 'text',   */
/*              'cents']]                                                   */
/* ************************************************************************ */
function ItemOptions(PDO $pdo, $event_id) {
    $stmt = $pdo->prepare('SELECT o.* FROM nsx_meetup_addon_item_options o JOIN nsx_meetup_addon_items i ON i.ITEM_ID = o.ITEM_ID WHERE i.EVENT_ID = ? ORDER BY o.OPTION_Order_Number, o.OPTION_ID');
    $stmt->execute([$event_id]);
    $options = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $choices = json_decode((string)$row['OPTION_Choices'], true);
        $options[(int)$row['ITEM_ID']][] = [
            'id'       => (int)$row['OPTION_ID'],
            'type'     => $row['OPTION_Type'],
            'label'    => $row['OPTION_Label'],
            'required' => (int)$row['OPTION_Required'],
            'cents'    => (int)$row['OPTION_Price_Cents'],
            'choices'  => is_array($choices) ? $choices : [],
        ];
    }
    return $options;
}

/* ************************************************************************ */
/* Function:    ItemOrderedCounts                                           */
/* Description: How many of each of the event's items have been ordered.    */
/* Returns:     array - ITEM_ID => quantity                                 */
/* ************************************************************************ */
function ItemOrderedCounts(PDO $pdo, $event_id) {
    $stmt = $pdo->prepare('SELECT ITEM_ID, SUM(ORDER_Quantity) FROM nsx_meetup_addon_item_orders WHERE EVENT_ID = ? GROUP BY ITEM_ID');
    $stmt->execute([$event_id]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/* ************************************************************************ */
/* Function:    ItemCents                                                   */
/* Description: A typed dollar amount ("25", "$25.00") in cents.            */
/* Returns:     int, or null if it isn't an amount up to ITEM_PRICE_MAX     */
/* ************************************************************************ */
function ItemCents($text) {
    $text = is_scalar($text) ? ltrim(trim((string)$text), '$') : '';
    return preg_match('/^(\d{1,4}(\.\d{0,2})?|\.\d{1,2})$/', $text) ? (int)round((float)$text * 100) : null;
}

/* ************************************************************************ */
/* Function:    ItemMoney                                                   */
/* Description: Cents as dollars, e.g. $25.00.                              */
/* ************************************************************************ */
function ItemMoney($cents) {
    return '$'.number_format($cents / 100, 2);
}

/* ************************************************************************ */
/* Function:    ItemPostedValues                                            */
/* Description: Validates the posted item, except its options and pictures. */
/* Returns:     [values, errors]                                            */
/* ************************************************************************ */
function ItemPostedValues() {
    $text = function ($key) { return trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : ''); };
    $errors = [];
    $values = ['name' => $text('name'), 'description' => $text('description'), 'cents' => ItemCents($text('price')),
               'quantity' => null, 'max' => null, 'last_date' => null];

    if ($values['name'] === '') {
        $errors[] = 'Please enter the item\'s name.';
    } elseif (mb_strlen($values['name']) > ITEM_NAME_MAX) {
        $errors[] = 'The name must be '.ITEM_NAME_MAX.' characters or fewer.';
    }
    if (mb_strlen($values['description']) > ITEM_DESCRIPTION_MAX) {
        $errors[] = 'The description must be '.number_format(ITEM_DESCRIPTION_MAX).' characters or fewer.';
    }
    if ($values['cents'] === null) {
        $errors[] = 'Please enter the price, from $0.00 to $'.number_format(ITEM_PRICE_MAX, 2).'.';
    }
    foreach (['quantity' => 'Total Available', 'max' => 'Most Per Registration'] as $key => $label) {
        if ($text($key) === '') {
            continue;
        }
        $number = filter_var($text($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ITEM_QUANTITY_MAX]]);
        if ($number === false) {
            $errors[] = $label.' must be a whole number of 1 or more, or blank for no limit.';
        } else {
            $values[$key] = $number;
        }
    }
    if ($text('last_date') !== '') {
        $date = DateTime::createFromFormat('!Y-m-d', $text('last_date'));
        if (!$date || $date->format('Y-m-d') !== $text('last_date')) {
            $errors[] = 'Last Day to Order isn\'t a valid date.';
        } else {
            $values['last_date'] = $text('last_date');
        }
    }
    return [$values, $errors];
}

/* ************************************************************************ */
/* Function:    ItemPostedOptions                                           */
/* Description: Validates the posted options: a JSON list, in order, of     */
/*              {id, type, label, required, price, choices: [{key, text,    */
/*              price}]}. An option or choice that was already there keeps  */
/*              its id or key; anything else gets a new one.                */
/* Inputs:      $current - the item's options now (ItemOptions).            */
/* Returns:     [options, errors]                                           */
/* ************************************************************************ */
function ItemPostedOptions(array $current) {
    $posted = json_decode(is_string($_POST['options'] ?? null) ? $_POST['options'] : '[]', true);
    if (!is_array($posted)) {
        return [[], ['The options could not be read. Please try again.']];
    }
    if (count($posted) > ITEM_OPTIONS_MAX) {
        return [[], ['An item can have at most '.ITEM_OPTIONS_MAX.' options.']];
    }
    $text = function ($value) { return is_scalar($value) ? trim((string)$value) : ''; };
    $current = array_column($current, null, 'id');
    $options = [];
    $errors = [];
    $labels = [];
    foreach (array_values($posted) as $i => $option) {
        $option = is_array($option) ? $option : [];
        $id = (int)$text($option['id'] ?? '');
        $type = $text($option['type'] ?? '');
        $label = $text($option['label'] ?? '');
        $name = ($label !== '') ? '"'.$label.'"' : 'Option '.($i + 1);

        if ($label === '') {
            $errors[] = 'Option '.($i + 1).' needs a label.';
        } elseif (mb_strlen($label) > ITEM_NAME_MAX) {
            $errors[] = 'Option '.($i + 1).'\'s label must be '.ITEM_NAME_MAX.' characters or fewer.';
        } elseif (in_array(mb_strtolower($label), $labels, true)) {
            $errors[] = 'There is more than one option called '.$name.'.';
        }
        $labels[] = mb_strtolower($label);
        if (!isset(ITEM_OPTION_TYPES[$type])) {
            $errors[] = 'Please choose the type of '.$name.'.';
            continue;
        }

        $cents = 0;
        if ($type === 'CHECKBOX' && $text($option['price'] ?? '') !== '') {
            $cents = ItemCents($option['price']);
            if ($cents === null) {
                $errors[] = 'The amount '.$name.' adds must be from $0.00 to $'.number_format(ITEM_PRICE_MAX, 2).'.';
            }
        }

        $known = isset($current[$id]);
        $choices = [];
        if (ITEM_OPTION_TYPES[$type]['choices']) {
            $current_keys = $known ? array_column($current[$id]['choices'], 'key') : [];
            $seen = [];
            foreach (is_array($option['choices'] ?? null) ? $option['choices'] : [] as $choice) {
                $choice = is_array($choice) ? $choice : [];
                $choice_text = $text($choice['text'] ?? '');
                $choice_price = $text($choice['price'] ?? '');
                if ($choice_text === '') {
                    if ($choice_price !== '') {
                        $errors[] = $name.' has an amount beside a blank choice.';
                    }
                    continue;
                }
                $choice_cents = ($choice_price === '') ? 0 : ItemCents($choice_price);
                if (mb_strlen($choice_text) > ITEM_CHOICE_TEXT_MAX) {
                    $errors[] = 'Each choice for '.$name.' must be '.ITEM_CHOICE_TEXT_MAX.' characters or fewer.';
                } elseif (in_array(mb_strtolower($choice_text), $seen, true)) {
                    $errors[] = $name.' lists "'.$choice_text.'" more than once.';
                } elseif ($choice_cents === null) {
                    $errors[] = 'The amount "'.$choice_text.'" adds must be from $0.00 to $'.number_format(ITEM_PRICE_MAX, 2).'.';
                }
                $seen[] = mb_strtolower($choice_text);
                $key = $text($choice['key'] ?? '');
                if (!in_array($key, $current_keys, true) || in_array($key, array_column($choices, 'key'), true)) {
                    $key = 'c'.bin2hex(random_bytes(4));
                }
                $choices[] = ['key' => $key, 'text' => $choice_text, 'cents' => (int)$choice_cents];
            }
            $needed = ($type === 'CHECKBOXES') ? 1 : 2;
            if (count($choices) < $needed) {
                $errors[] = $name.' needs at least '.($needed === 1 ? 'one choice.' : 'two choices.');
            } elseif (count($choices) > ITEM_CHOICES_MAX) {
                $errors[] = $name.' can have at most '.ITEM_CHOICES_MAX.' choices.';
            }
        }
        $options[] = ['id' => $known ? $id : 0, 'type' => $type, 'label' => $label, 'required' => empty($option['required']) ? 0 : 1,
                      'cents' => (int)$cents, 'choices' => $choices];
        unset($current[$id]);  // so an id can't be used twice
    }
    return [$options, $errors];
}

/* ************************************************************************ */
/* Function:    ItemPostedPictures                                          */
/* Description: Reads the posted pictures: a JSON list, main picture first, */
/*              of the item's current picture paths and the names of new    */
/*              uploads (picture_0, picture_1...). Checks the uploads and   */
/*              makes sure the event's items folder exists. Ends the        */
/*              request with a 'Fail' response if anything isn't usable.    */
/* Inputs:      $event, $current - the item's picture paths now.            */
/* Returns:     ['dir' => site-relative folder, 'list' => of a path         */
/*              (string) or an upload (CheckFrontpageImageUpload)]          */
/* ************************************************************************ */
function ItemPostedPictures(array $event, array $current) {
    $posted = json_decode(is_string($_POST['pictures'] ?? null) ? $_POST['pictures'] : '[]', true);
    $posted = array_values(array_unique(array_filter(is_array($posted) ? $posted : [], 'is_string')));
    if (count($posted) > ITEM_IMAGES_MAX) {
        EventAdminRespond('Fail', ['An item can have at most '.ITEM_IMAGES_MAX.' pictures.']);
    }

    $dir = EventItemImageDirectory($event['EVENT_Directory']);
    $list = [];
    $uploads = false;
    foreach ($posted as $picture) {
        if (in_array($picture, $current, true)) {
            $list[] = $picture;
        } elseif (preg_match('/^picture_\d$/', $picture)) {
            $upload = CheckFrontpageImageUpload($_FILES[$picture] ?? null);
            if ($upload['error'] !== '') {
                EventAdminRespond('Fail', [$upload['error']]);
            }
            $list[] = $upload;
            $uploads = true;
        } else {
            EventAdminRespond('Fail', ['One of the pictures is no longer there. Reload the page and try again.']);
        }
    }
    if ($uploads) {
        if (!function_exists('imagecreatetruecolor')) {
            error_log('ItemPostedPictures: the GD extension is not available, so pictures cannot be resized');
            EventAdminRespond('Fail', ['Picture uploads are not available on this server (the PHP GD extension is missing).']);
        }
        if ($dir === '' || !is_dir(__DIR__.'/events/'.$event['EVENT_Directory'])) {
            EventAdminRespond('Fail', ['This event\'s folder (events/'.$event['EVENT_Directory'].'/) could not be found, so the pictures have nowhere to go.']);
        }
        if (!is_dir(__DIR__.'/'.$dir) && !mkdir(__DIR__.'/'.$dir, 0755, true)) {
            error_log('ItemPostedPictures: could not create '.$dir);
            EventAdminRespond('Fail', ['The pictures could not be saved. Please try again.']);
        }
    }
    return ['dir' => $dir, 'list' => $list];
}

/* ************************************************************************ */
/* Function:    SaveItemPictures                                            */
/* Description: Saves the new uploads in $pictures (ItemPostedPictures) as  */
/*              item_<id>_<date>_<time>_<random>. Throws if one can't be    */
/*              saved.                                                      */
/* Inputs:      $saved - gets the paths of the files written, so they can   */
/*              be deleted if the rest of the save fails.                   */
/* Returns:     array - all the item's picture paths, in order              */
/* ************************************************************************ */
function SaveItemPictures(array $pictures, $item_id, array &$saved) {
    $paths = [];
    foreach ($pictures['list'] as $picture) {
        if (is_array($picture)) {
            $filename = SaveFrontpageImage($picture['tmp'], $picture['type'], __DIR__.'/'.$pictures['dir'],
                                           'item_'.(int)$item_id.'_'.date('Ymd_His').'_'.bin2hex(random_bytes(3)), ITEM_IMAGE_MAX_SIZE, ITEM_IMAGE_MAX_SIZE);
            if ($filename === '') {
                throw new RuntimeException('saving a picture failed');
            }
            $picture = $pictures['dir'].'/'.$filename;
            $saved[] = $picture;
        }
        $paths[] = $picture;
    }
    return $paths;
}

/* ************************************************************************ */
/* Function:    DeleteItemPictures                                          */
/* Description: Deletes picture files uploaded by this tool for the item.   */
/* ************************************************************************ */
function DeleteItemPictures(array $paths, $item_id) {
    foreach ($paths as $path) {
        if (preg_match('#^events/[A-Za-z0-9_-]+/images/items/item_'.(int)$item_id.'_[0-9]{8}_[0-9]{6}_[0-9a-f]{6}\.(jpg|png)$#', $path) && is_file(__DIR__.'/'.$path)) {
            unlink(__DIR__.'/'.$path);
        }
    }
}

/* ************************************************************************ */
/* Function:    SaveItemOptions                                             */
/* Description: Makes the item's options match $options (ItemPostedOptions) */
/*              - changing, adding and deleting rows as needed.             */
/* ************************************************************************ */
function SaveItemOptions(PDO $pdo, $item_id, array $options) {
    $keep = array_filter(array_column($options, 'id'));
    $not_kept = $keep ? ' AND OPTION_ID NOT IN ('.implode(',', array_fill(0, count($keep), '?')).')' : '';
    $pdo->prepare('DELETE FROM nsx_meetup_addon_item_options WHERE ITEM_ID = ?'.$not_kept)->execute(array_merge([$item_id], array_values($keep)));

    $update = $pdo->prepare('UPDATE nsx_meetup_addon_item_options SET OPTION_Order_Number = ?, OPTION_Type = ?, OPTION_Label = ?, OPTION_Required = ?, OPTION_Choices = ?, OPTION_Price_Cents = ? WHERE ITEM_ID = ? AND OPTION_ID = ?');
    $insert = $pdo->prepare('INSERT INTO nsx_meetup_addon_item_options (OPTION_Order_Number, OPTION_Type, OPTION_Label, OPTION_Required, OPTION_Choices, OPTION_Price_Cents, ITEM_ID) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($options as $i => $option) {
        $values = [$i + 1, $option['type'], $option['label'], $option['required'],
                   $option['choices'] ? json_encode($option['choices'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null, $option['cents'], $item_id];
        if ($option['id']) {
            $update->execute(array_merge($values, [$option['id']]));
        } else {
            $insert->execute($values);
        }
    }
}

/* ************************************************************************ */
/* Function:    StoreItem                                                   */
/* Description: Adds or saves the posted item with its options and          */
/*              pictures, all or nothing, and deletes the files of pictures */
/*              that were taken off it. Ends the request.                   */
/* Inputs:      $row - the item being edited, or null for a new one, which  */
/*              goes at the end of the list.                                */
/* Returns:     JSON ['Pass', list HTML] or ['Fail', [messages]]            */
/* ************************************************************************ */
function StoreItem(PDO $pdo, array $event, $row) {
    $event_id = (int)$event['EVENT_ID'];
    $item_id = $row ? (int)$row['ITEM_ID'] : 0;
    $current_pictures = $row ? ItemImages($row['ITEM_Images']) : [];
    list($values, $errors) = ItemPostedValues();
    list($options, $option_errors) = ItemPostedOptions($row ? (ItemOptions($pdo, $event_id)[$item_id] ?? []) : []);
    $errors = array_merge($errors, $option_errors);
    if ($errors) {
        EventAdminRespond('Fail', $errors);
    }
    $pictures = ItemPostedPictures($event, $current_pictures);
    $active = (($_POST['active'] ?? '1') === '0') ? 0 : 1;

    $saved = [];
    try {
        $pdo->beginTransaction();
        $columns = [$active, $values['name'], $values['description'], $values['cents'], $values['quantity'], $values['max'], $values['last_date']];
        if ($row) {
            $pdo->prepare('UPDATE nsx_meetup_addon_items SET ITEM_Active = ?, ITEM_Name = ?, ITEM_Description = ?, ITEM_Price_Cents = ?, ITEM_Quantity_Available = ?, ITEM_Max_Per_Registration = ?, ITEM_Last_Order_Date = ? WHERE ITEM_ID = ? AND EVENT_ID = ?')
                ->execute(array_merge($columns, [$item_id, $event_id]));
        } else {
            $stmt = $pdo->prepare('SELECT COALESCE(MAX(ITEM_Order_Number), 0) + 1 FROM nsx_meetup_addon_items WHERE EVENT_ID = ?');
            $stmt->execute([$event_id]);
            $order = (int)$stmt->fetchColumn();
            $pdo->prepare('INSERT INTO nsx_meetup_addon_items (ITEM_Active, ITEM_Name, ITEM_Description, ITEM_Price_Cents, ITEM_Quantity_Available, ITEM_Max_Per_Registration, ITEM_Last_Order_Date, EVENT_ID, ITEM_Order_Number) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge($columns, [$event_id, $order]));
            $item_id = (int)$pdo->lastInsertId();
        }
        SaveItemOptions($pdo, $item_id, $options);
        $paths = SaveItemPictures($pictures, $item_id, $saved);
        $pdo->prepare('UPDATE nsx_meetup_addon_items SET ITEM_Images = ? WHERE ITEM_ID = ? AND EVENT_ID = ?')
            ->execute([$paths ? json_encode($paths, JSON_UNESCAPED_SLASHES) : null, $item_id, $event_id]);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        DeleteItemPictures($saved, $item_id);
        error_log('StoreItem failed for event '.$event_id.', item '.$item_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The item could not be saved. Please try again.']);
    }
    DeleteItemPictures(array_diff($current_pictures, $paths), $item_id);

    EventAdminRespond('Pass', RenderItemList($pdo, $event_id));
}

/* ************************************************************************ */
/* Function:    RenderItemForm                                              */
/* Description: The Add / Edit Item box. items.js fills it in, and adds the */
/*              pictures and options from the templates at the end.         */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderItemForm() {
    $field = function ($cols, $key, $label, $input, $help = '') {
        return '<div class="'.$cols.'"><label for="item_'.$key.'">'.$label.'</label>'.$input
              .($help !== '' ? '<p class="experience_field_help">'.$help.'</p>' : '').'</div>';
    };
    $type_options = '';
    foreach (ITEM_OPTION_TYPES as $type => $info) {
        $type_options .= '<option value="'.$type.'" has_choices="'.($info['choices'] ? '1' : '0').'">'.$info['name'].'</option>';
    }

    $output_html  = '<div id="item_modal" class="modal regtype_modal" role="dialog" aria-modal="true" aria-labelledby="item_modal_title">';
    $output_html .= '<div class="modal-content">';
    $output_html .= '<span class="modal-close item_cancel_button" title="Close">&times;</span>';
    $output_html .= '<h3 id="item_modal_title">Add an Item</h3>';
    $output_html .= '<div id="item_form" class="regtype_item" item_id="">';
    $output_html .= '<div class="row gtr-25 gtr-uniform">';
    $output_html .= $field('col-8 col-12-small', 'name', 'Name', '<input type="text" id="item_name" item_field="name" maxlength="'.ITEM_NAME_MAX.'" placeholder="e.g. Event T-Shirt" />');
    $output_html .= $field('col-4 col-12-small', 'price', 'Price ($)', '<input type="text" id="item_price" item_field="price" class="item_amount" inputmode="decimal" placeholder="e.g. 25.00" />');
    $output_html .= $field('col-12', 'description', 'Description', '<textarea id="item_description" item_field="description" rows="4" maxlength="'.ITEM_DESCRIPTION_MAX.'" placeholder="What it is and anything buyers should know."></textarea>');

    $output_html .= '<div class="col-12"><label for="item_picture_file">Pictures</label>';
    $output_html .= '<div id="item_pictures"></div>';
    $output_html .= '<input type="file" id="item_picture_file" accept="image/jpeg,image/png,image/webp" multiple />';
    $output_html .= '<p class="experience_field_help">Up to '.ITEM_IMAGES_MAX.'. JPEG, PNG or WebP, under '.(FRONTPAGE_IMAGE_MAX_BYTES / 1048576).' MB each. The first one is the main picture.</p></div>';

    $output_html .= $field('col-4 col-12-small', 'quantity', 'Total Available', '<input type="text" id="item_quantity" item_field="quantity" inputmode="numeric" placeholder="No limit" />');
    $output_html .= $field('col-4 col-12-small', 'max', 'Most Per Registration', '<input type="text" id="item_max" item_field="max" inputmode="numeric" placeholder="No limit" />');
    $output_html .= $field('col-4 col-12-small', 'last_date', 'Last Day to Order', '<input type="date" id="item_last_date" item_field="last_date" />');

    $output_html .= '<div class="col-12"><label>Options</label>';
    $output_html .= '<p class="experience_field_help">What the buyer picks or fills in for this item, such as a size, a color or a name to print.</p>';
    $output_html .= '<div id="item_options"></div>';
    $output_html .= '<a href="#" id="item_add_option_button" class="button small">Add Option</a></div>';

    $output_html .= '<div class="col-12"><input type="checkbox" id="item_active" item_field="active" /><label for="item_active">Offer this item for sale</label></div>';
    $output_html .= '</div>';
    $output_html .= '<div class="regtype_messages"></div>';
    $output_html .= '<div class="row gtr-25 gtr-uniform">';
    $output_html .= '<div class="col-6 col-12-small"><a href="#" id="item_save_button" class="button primary small fit">Save</a></div>';
    $output_html .= '<div class="col-6 col-12-small"><a href="#" class="button small fit item_cancel_button">Cancel</a></div>';
    $output_html .= '</div></div></div></div>';

    /* One option; items.js gives each copy's inputs their own ids */
    $output_html .= '<template id="item_option_template"><div class="item_option" option_id="">';
    $output_html .= '<div class="row gtr-25 gtr-uniform">';
    $output_html .= '<div class="col-6 col-12-small"><label>Label</label><input type="text" class="item_option_label" maxlength="'.ITEM_NAME_MAX.'" placeholder="e.g. Size" /></div>';
    $output_html .= '<div class="col-6 col-12-small"><label>Type</label><select class="item_option_type">'.$type_options.'</select></div>';
    $output_html .= '<div class="col-12 item_option_choices_section"><label>Choices</label><div class="item_option_choices"></div>';
    $output_html .= '<a href="#" class="button small item_add_choice_button">Add Choice</a>';
    $output_html .= '<p class="experience_field_help">"Adds $" is for choices that cost more, such as 3.00 for a 2XL. Leave it blank otherwise.</p></div>';
    $output_html .= '<div class="col-6 col-12-small item_option_price_section"><label>Adds $ When Ticked</label><input type="text" class="item_option_price item_amount" inputmode="decimal" placeholder="0.00" /></div>';
    $output_html .= '<div class="col-12 item_option_footer"><span><input type="checkbox" class="item_option_required" /><label>Required</label></span>';
    $output_html .= '<span><a href="#" class="button small item_option_up_button" title="Move this option up">&uarr;</a> <a href="#" class="button small item_remove_option_button">Remove Option</a></span></div>';
    $output_html .= '</div></div></template>';
    $output_html .= '<template id="item_choice_template"><div class="item_choice question_choice_row" choice_key="">';
    $output_html .= '<input type="text" class="item_choice_text" maxlength="'.ITEM_CHOICE_TEXT_MAX.'" placeholder="Choice" aria-label="Choice" />';
    $output_html .= '<input type="text" class="item_choice_price item_amount" inputmode="decimal" placeholder="Adds $" aria-label="Amount this choice adds to the price" />';
    $output_html .= '<a href="#" class="button small item_remove_choice_button" title="Remove this choice">Remove</a>';
    $output_html .= '</div></template>';
    return $output_html;
}

/* ************************************************************************ */
/* Function:    RenderItemList                                              */
/* Description: The event's items as a table in shop order: up/down         */
/*              buttons, a For Sale checkbox (saved as soon as it's         */
/*              changed), picture, name, options, price, how many are       */
/*              ordered, and Edit / Delete. Each row carries its full       */
/*              values as JSON (item_data) for the Edit box.                */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderItemList(PDO $pdo, $event_id) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_addon_items WHERE EVENT_ID = ? ORDER BY ITEM_Order_Number, ITEM_ID');
    $stmt->execute([$event_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) {
        return '<p>This event has no add-on items yet.</p>';
    }
    $all_options = ItemOptions($pdo, $event_id);
    $ordered_counts = ItemOrderedCounts($pdo, $event_id);
    $amount = function ($cents) { return $cents ? number_format($cents / 100, 2, '.', '') : ''; };
    $last = count($items) - 1;

    $output_html  = '<div class="table-wrapper"><table class="regtype_table">';
    $output_html .= '<thead><tr><th>Order</th><th>For Sale</th><th></th><th>Item</th><th>Price</th><th>Ordered</th><th></th></tr></thead><tbody>';
    foreach ($items as $i => $row) {
        $id = (int)$row['ITEM_ID'];
        $options = $all_options[$id] ?? [];
        $ordered = $ordered_counts[$id] ?? 0;
        $pictures = array_map(function ($path) { return ['path' => $path, 'url' => ItemImageURL($path)]; }, ItemImages($row['ITEM_Images']));

        $data = ['name' => $row['ITEM_Name'], 'description' => (string)$row['ITEM_Description'], 'price' => number_format($row['ITEM_Price_Cents'] / 100, 2, '.', ''),
                 'quantity' => (string)$row['ITEM_Quantity_Available'], 'max' => (string)$row['ITEM_Max_Per_Registration'], 'last_date' => (string)$row['ITEM_Last_Order_Date'],
                 'pictures' => $pictures, 'options' => []];
        foreach ($options as $option) {
            $option['price'] = $amount($option['cents']);
            foreach ($option['choices'] as &$choice) {
                $choice['price'] = $amount($choice['cents']);
            }
            unset($choice);
            $data['options'][] = $option;
        }

        $description = trim(preg_replace('/\s+/u', ' ', (string)$row['ITEM_Description']));
        if (mb_strlen($description) > ITEM_PREVIEW) {
            $description = mb_substr($description, 0, ITEM_PREVIEW - 3).'...';
        }
        $details = [];
        if ($options) {
            $details[] = 'Options: '.implode(', ', array_column($options, 'label'));
        }
        if ($row['ITEM_Max_Per_Registration'] !== null) {
            $details[] = 'Up to '.(int)$row['ITEM_Max_Per_Registration'].' per registration';
        }
        if ($row['ITEM_Last_Order_Date'] !== null) {
            $details[] = ($row['ITEM_Last_Order_Date'] < date('Y-m-d') ? 'Ordering ended ' : 'Order by ').date('M j, Y', strtotime($row['ITEM_Last_Order_Date']));
        }

        $output_html .= '<tr class="item_row" item_id="'.$id.'" item_data="'.$h(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)).'">';
        $output_html .= '<td class="question_order_buttons">'
                       .($i > 0 ? '<a href="#" class="button small item_move_button" direction="up" title="Move up">&uarr;</a>' : '')
                       .($i < $last ? '<a href="#" class="button small item_move_button" direction="down" title="Move down">&darr;</a>' : '').'</td>';
        $output_html .= '<td><input type="checkbox" id="item_'.$id.'_active" class="item_active_checkbox"'.(!empty($row['ITEM_Active']) ? ' checked' : '').' />'
                       .'<label for="item_'.$id.'_active" class="regtype_checkbox_label" title="Offer this item for sale"></label></td>';
        $output_html .= '<td>'.($pictures ? '<img class="item_thumbnail" src="'.$h($pictures[0]['url']).'" alt="" />' : '').'</td>';
        $output_html .= '<td><strong>'.$h($row['ITEM_Name']).'</strong>'
                       .($description !== '' ? '<br /><span class="question_preview">'.$h($description).'</span>' : '')
                       .($details ? '<br /><span class="question_preview">'.$h(implode(' | ', $details)).'</span>' : '').'</td>';
        $output_html .= '<td>'.ItemMoney($row['ITEM_Price_Cents']).'</td>';
        $output_html .= '<td>'.$ordered.($row['ITEM_Quantity_Available'] !== null ? ' of '.(int)$row['ITEM_Quantity_Available'] : '').'</td>';
        $output_html .= '<td class="regtype_actions"><a href="#" class="button small item_edit_button">Edit</a>'
                       .($ordered > 0 ? '' : ' <a href="#" class="button small item_delete_button">Delete</a>').'</td>';
        $output_html .= '</tr>';
    }
    $output_html .= '</tbody></table></div>';
    $output_html .= '<p class="experience_field_help">An item that has been ordered can\'t be deleted - untick For Sale to stop selling it. Changing an item doesn\'t change orders already placed.</p>';
    return $output_html;
}

/* ************************************************************************ */
/* Function:    RenderItemsForSale                                          */
/* Description: Returns the Add-On Items tool for the posted event: the     */
/*              list of items and the Add / Edit box.                       */
/* Returns:     JSON ['Pass', HTML] or ['Fail', [messages]]                 */
/* ************************************************************************ */
function RenderItemsForSale() {
    list($pdo, $event) = ItemLoadEvent(false);
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };

    $output_html  = '<h2>'.$h($event['EVENT_Name']).' Add-On Items</h2>';
    $output_html .= '<p>Extras people can buy when they register, such as shirts or experiences. For something every registrant should answer, use Form Questions instead.</p>';
    // Take this line out when the registration form's shop is built
    $output_html .= '<p><strong>The shop isn\'t on the registration form yet.</strong> Items you set up here will be ready for it.</p>';
    if (empty($event['EVENT_Collect_Payments'])) {
        $output_html .= '<p>This event doesn\'t collect payments. Turn payments on in Payment Options before selling items.</p>';
    }
    $output_html .= '<div id="item_tool" event_id="'.(int)$event['EVENT_ID'].'" csrf_token="'.$h(app_csrf_token()).'" max_pictures="'.ITEM_IMAGES_MAX.'">';
    $output_html .= '<p><a href="#" id="item_add_button" class="button primary small">Add an Item</a></p>';
    $output_html .= '<div id="item_list_messages" class="regtype_messages"></div>';
    $output_html .= '<div id="item_list">'.RenderItemList($pdo, $event['EVENT_ID']).'</div>';
    $output_html .= RenderItemForm();
    $output_html .= '</div>';

    EventAdminRespond('Pass', $output_html);
}

/* ************************************************************************ */
/* Function:    AddItemForSale / SaveItemForSale                            */
/* Description: Adds an item to the posted event, or saves changes to one   */
/*              (StoreItem).                                                */
/* Returns:     JSON ['Pass', list HTML] or ['Fail', [messages]]            */
/* ************************************************************************ */
function AddItemForSale() {
    list($pdo, $event) = ItemLoadEvent(true);
    StoreItem($pdo, $event, null);
}

function SaveItemForSale() {
    list($pdo, $event) = ItemLoadEvent(true);
    StoreItem($pdo, $event, ItemPosted($pdo, $event['EVENT_ID']));
}

/* ************************************************************************ */
/* Function:    SetItemForSaleActive                                        */
/* Description: Starts or stops selling one of the posted event's items     */
/*              (posted active = '1' or '0').                               */
/* Returns:     JSON ['Pass', message] or ['Fail', [messages]]              */
/* ************************************************************************ */
function SetItemForSaleActive() {
    list($pdo, $event) = ItemLoadEvent(true);
    $row = ItemPosted($pdo, $event['EVENT_ID']);
    $active = (($_POST['active'] ?? '') === '1') ? 1 : 0;

    try {
        $pdo->prepare('UPDATE nsx_meetup_addon_items SET ITEM_Active = ? WHERE ITEM_ID = ? AND EVENT_ID = ?')->execute([$active, (int)$row['ITEM_ID'], $event['EVENT_ID']]);
    } catch (PDOException $e) {
        error_log('SetItemForSaleActive failed for item '.$row['ITEM_ID'].': '.$e->getMessage());
        EventAdminRespond('Fail', ['The change could not be saved. Please try again.']);
    }
    EventAdminRespond('Pass', $row['ITEM_Name'].($active ? ' is now for sale.' : ' is no longer for sale.'));
}

/* ************************************************************************ */
/* Function:    MoveItemForSale                                             */
/* Description: Moves one of the posted event's items up or down one place  */
/*              (posted direction = 'up' or 'down'), renumbering the        */
/*              event's items 1, 2, 3... in their new order.                */
/* Returns:     JSON ['Pass', list HTML] or ['Fail', [messages]]            */
/* ************************************************************************ */
function MoveItemForSale() {
    list($pdo, $event) = ItemLoadEvent(true);
    $row = ItemPosted($pdo, $event['EVENT_ID']);
    $direction = $_POST['direction'] ?? '';
    if ($direction !== 'up' && $direction !== 'down') {
        EventAdminRespond('Fail', ['Please choose up or down.']);
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT ITEM_ID FROM nsx_meetup_addon_items WHERE EVENT_ID = ? ORDER BY ITEM_Order_Number, ITEM_ID');
        $stmt->execute([$event['EVENT_ID']]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $at = array_search((int)$row['ITEM_ID'], $ids, true);
        $to = ($direction === 'up') ? $at - 1 : $at + 1;
        if ($at !== false && $to >= 0 && $to < count($ids)) {
            list($ids[$at], $ids[$to]) = [$ids[$to], $ids[$at]];
        }
        $update = $pdo->prepare('UPDATE nsx_meetup_addon_items SET ITEM_Order_Number = ? WHERE ITEM_ID = ? AND EVENT_ID = ?');
        foreach ($ids as $i => $item_id) {
            $update->execute([$i + 1, $item_id, $event['EVENT_ID']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('MoveItemForSale failed for item '.$row['ITEM_ID'].': '.$e->getMessage());
        EventAdminRespond('Fail', ['The item could not be moved. Please try again.']);
    }
    EventAdminRespond('Pass', RenderItemList($pdo, $event['EVENT_ID']));
}

/* ************************************************************************ */
/* Function:    DeleteItemForSale                                           */
/* Description: Deletes one of the posted event's items, with its options   */
/*              and picture files - only if nobody has ordered it.          */
/* Returns:     JSON ['Pass', list HTML] or ['Fail', [messages]]            */
/* ************************************************************************ */
function DeleteItemForSale() {
    list($pdo, $event) = ItemLoadEvent(true);
    $row = ItemPosted($pdo, $event['EVENT_ID']);
    $item_id = (int)$row['ITEM_ID'];

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('DELETE FROM nsx_meetup_addon_items WHERE ITEM_ID = ? AND EVENT_ID = ? AND NOT EXISTS (SELECT 1 FROM nsx_meetup_addon_item_orders o WHERE o.ITEM_ID = ?)');
        $stmt->execute([$item_id, $event['EVENT_ID'], $item_id]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $pdo->prepare('DELETE FROM nsx_meetup_addon_item_options WHERE ITEM_ID = ?')->execute([$item_id]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('DeleteItemForSale failed for item '.$item_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The item could not be deleted. Please try again.']);
    }
    if (!$deleted) {
        EventAdminRespond('Fail', [$row['ITEM_Name'].' can\'t be deleted because it has been ordered. Untick For Sale to stop selling it instead.']);
    }
    DeleteItemPictures(ItemImages($row['ITEM_Images']), $item_id);

    EventAdminRespond('Pass', RenderItemList($pdo, $event['EVENT_ID']));
}

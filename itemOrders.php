<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  ADD-ON ITEM ORDERS                                         */
/*                                                             */
/*  The add-on items shop on the registration form, and what   */
/*  registrants order from it (nsx_meetup_addon_item_orders).  */
/*  Only functions - the pages that use them include this      */
/*  file. Admins set the items up in ITEMManagement.php.       */
/*                                                             */
/*  A registration has one order: it belongs to the main       */
/*  registrant (driver one), and is saved together with them   */
/*  by EnterDriverInformation (GENERALFunctions.php). Prices,  */
/*  limits and answers are always checked here, against the    */
/*  database - never taken from the browser. What's owed for   */
/*  items is kept apart from Participant_Balance_Due.          */
/*                                                             */
/*  Until the tables have been created                         */
/*  (migrations/2026-12-30_items_for_sale.sql) there is no     */
/*  shop, and no orders.                                       */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/databaseFunctions.php';
require_once __DIR__ . '/eventImages.php';  // ItemImages(), ItemImageURL()

/* Option types: 'choices' - the admin lists choices to pick from. (items.js reads these from the form) */
const ITEM_OPTION_TYPES = [
    'SELECT'     => ['name' => 'Drop-down list',              'choices' => true],
    'RADIO'      => ['name' => 'Buttons - pick one',          'choices' => true],
    'CHECKBOXES' => ['name' => 'Checkboxes - pick any',       'choices' => true],
    'CHECKBOX'   => ['name' => 'Single checkbox',             'choices' => false],
    'TEXT'       => ['name' => 'Text box - one line',         'choices' => false],
    'TEXTAREA'   => ['name' => 'Text box - several lines',    'choices' => false],
];
const ITEM_ORDER_MAX    = 99;    // most of one item on a registration, when the item has no lower limit
const ITEM_LINES_MAX    = 100;   // lines on one order
const ITEM_TEXT_MAX     = 200;   // a one-line text answer
const ITEM_TEXTAREA_MAX = 2000;  // a several-line text answer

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
/* Function:    ItemMoney                                                   */
/* Description: Cents as dollars, e.g. $25.00.                              */
/* ************************************************************************ */
function ItemMoney($cents) {
    return '$'.number_format($cents / 100, 2);
}

/* ************************************************************************ */
/* Function:    ItemTablesReady                                             */
/* Description: Whether the add-on item tables have been created.          */
/* Returns:     bool                                                        */
/* ************************************************************************ */
function ItemTablesReady(PDO $pdo) {
    static $ready = null;
    if ($ready === null) {
        try {
            foreach (['nsx_meetup_addon_items', 'nsx_meetup_addon_item_options', 'nsx_meetup_addon_item_orders'] as $table) {
                $pdo->query('SELECT 1 FROM '.$table.' LIMIT 1')->closeCursor();
            }
            $ready = true;
        } catch (PDOException $e) {
            $ready = false;
        }
    }
    return $ready;
}

/* ************************************************************************ */
/* Function:    ItemShopOpen                                                */
/* Description: Whether the event's registration form sells items: its      */
/*              Add-On Sales setting is on (Event Settings), it collects    */
/*              payments, and it isn't taking a waiting list.               */
/* Returns:     bool                                                        */
/* ************************************************************************ */
function ItemShopOpen(array $event) {
    return !empty($event['EVENT_Enable_Addon_Sales']) && !empty($event['EVENT_Collect_Payments']) && empty($event['EVENT_Sold_Out']);
}

/* ************************************************************************ */
/* Function:    ItemShopItems                                               */
/* Description: The event's items that can be ordered today, in shop order: */
/*              active, and not past their last day to order. Each row also */
/*              gets 'left' (how many remain, null for no limit) and        */
/*              'limit' (the most one registration can order now).          */
/* Inputs:      $lock - true inside a transaction that saves an order: no   */
/*              other order can be saved until it ends, so two people can't */
/*              both buy the last one.                                      */
/* Returns:     array - ITEM_ID => row                                      */
/* ************************************************************************ */
function ItemShopItems(PDO $pdo, $event_id, $lock = false) {
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_addon_items WHERE EVENT_ID = ? ORDER BY ITEM_Order_Number, ITEM_ID'.($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([(int)$event_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $ordered = $rows ? ItemOrderedCounts($pdo, (int)$event_id) : [];
    $items = [];
    foreach ($rows as $row) {
        if (empty($row['ITEM_Active']) || ($row['ITEM_Last_Order_Date'] !== null && $row['ITEM_Last_Order_Date'] < date('Y-m-d'))) {
            continue;
        }
        $id = (int)$row['ITEM_ID'];
        $row['left'] = ($row['ITEM_Quantity_Available'] === null) ? null : max(0, (int)$row['ITEM_Quantity_Available'] - ($ordered[$id] ?? 0));
        $row['limit'] = min(ITEM_ORDER_MAX, $row['left'] ?? ITEM_ORDER_MAX, $row['ITEM_Max_Per_Registration'] === null ? ITEM_ORDER_MAX : (int)$row['ITEM_Max_Per_Registration']);
        $items[$id] = $row;
    }
    return $items;
}

/* ************************************************************************ */
/* Function:    RenderItemShop                                              */
/* Description: The Add-On Items section of the registration form: a card   */
/*              for each item. Each card has a <template> of one order line */
/*              (the item's options and a quantity), which itemshop.js      */
/*              copies each time the item is added.                         */
/* Returns:     HTML, or '' when there is nothing to sell                   */
/* ************************************************************************ */
function RenderItemShop(array $event) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    if (!ItemShopOpen($event)) {
        return '';
    }
    $pdo = Create_SQL_PHP_DataObject(DB_NAME);
    $items = ItemTablesReady($pdo) ? ItemShopItems($pdo, $event['EVENT_ID']) : [];
    if (!$items) {
        return '';
    }
    $options = ItemOptions($pdo, $event['EVENT_ID']);

    $output_html  = '<div id="item_shop" class="event_registration_sub_container active">';
    $output_html .= '<div class="event_registration_sub_container_header"><div class="row gtr-uniform">';
    $output_html .= '<div class="col-3 col-12-xsmall">Add-On Items</div>';
    $output_html .= '<div class="col-9 col-12-xsmall"><p style="font-size:0.85em;">These are optional. Add anything you\'d like to buy, and it will be included in the total for your registration.</p></div>';
    $output_html .= '</div></div>';

    foreach ($items as $id => $item) {
        $pictures = array_map('ItemImageURL', ItemImages($item['ITEM_Images']));
        $output_html .= '<div class="shop_item" item_id="'.$id.'" cents="'.(int)$item['ITEM_Price_Cents'].'" limit="'.(int)$item['limit'].'">';
        $output_html .= '<div class="shop_item_details">';
        if ($pictures) {
            $output_html .= '<div class="shop_item_pictures"><img class="shop_item_picture" src="'.$h($pictures[0]).'" alt="'.$h($item['ITEM_Name']).'" />';
            if (count($pictures) > 1) {
                $output_html .= '<div class="shop_item_thumbnails">';
                foreach ($pictures as $n => $picture) {
                    $output_html .= '<button type="button" class="shop_item_thumbnail'.($n === 0 ? ' selected' : '').'" aria-label="Show picture '.($n + 1).' of '.$h($item['ITEM_Name']).'"><img src="'.$h($picture).'" alt="" /></button>';
                }
                $output_html .= '</div>';
            }
            $output_html .= '</div>';
        }
        $output_html .= '<div class="shop_item_text"><h4>'.$h($item['ITEM_Name']).' <span class="shop_item_price">'.ItemMoney($item['ITEM_Price_Cents']).'</span></h4>';
        if (trim((string)$item['ITEM_Description']) !== '') {
            $output_html .= '<p>'.nl2br($h($item['ITEM_Description'])).'</p>';
        }
        $notes = [];
        if ($item['left'] !== null && $item['left'] > 0) {
            $notes[] = $item['left'].' left';
        }
        if ($item['ITEM_Max_Per_Registration'] !== null) {
            $notes[] = 'up to '.(int)$item['ITEM_Max_Per_Registration'].' per registration';
        }
        if ($item['ITEM_Last_Order_Date'] !== null) {
            $notes[] = 'order by '.date('F j, Y', strtotime($item['ITEM_Last_Order_Date']));
        }
        if ($notes && $item['limit'] > 0) {
            $output_html .= '<p class="shop_item_notes">'.$h(ucfirst(implode(', ', $notes))).'</p>';
        }
        $output_html .= '</div></div>';
        if ($item['limit'] > 0) {
            $output_html .= '<div class="shop_lines"></div>';
            $output_html .= '<button type="button" class="button small shop_add_button" add_text="Add '.$h($item['ITEM_Name']).'">Add '.$h($item['ITEM_Name']).'</button>';
            $output_html .= '<template>'.RenderItemShopLine($options[$id] ?? [], (int)$item['limit']).'</template>';
        } else {
            $output_html .= '<p class="shop_sold_out">Sold out</p>';
        }
        $output_html .= '</div>';
    }
    $output_html .= '<p class="shop_total">Add-On Items Total: <span id="item_shop_total">$0.00</span></p>';
    $output_html .= '</div>';
    return $output_html;
}

/* ************************************************************************ */
/* Function:    RenderItemShopLine                                          */
/* Description: One order line: a field for each of the item's options, and */
/*              the quantity. itemshop.js gives each copy its own ids.      */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderItemShopLine(array $options, $limit) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    $adds = function ($cents) { return $cents > 0 ? ' (+'.ItemMoney($cents).')' : ''; };
    $output_html = '<div class="shop_line"><div class="row gtr-25 gtr-uniform">';
    foreach ($options as $option) {
        $type = $option['type'];
        if (!isset(ITEM_OPTION_TYPES[$type])) {
            continue;
        }
        $wide = in_array($type, ['TEXTAREA', 'CHECKBOXES', 'RADIO'], true);
        $label = $h($option['label']).($option['required'] ? ' <span class="shop_required">(required)</span>' : '');
        $output_html .= '<div class="'.($wide ? 'col-12' : 'col-6 col-12-small').' shop_option" option_id="'.(int)$option['id'].'" option_type="'.$type.'" required_option="'.($option['required'] ? '1' : '0').'">';
        if ($type === 'CHECKBOX') {
            $output_html .= '<input type="checkbox" cents="'.(int)$option['cents'].'" /><label>'.$h($option['label']).$adds($option['cents']).($option['required'] ? ' <span class="shop_required">(required)</span>' : '').'</label>';
        } elseif ($type === 'SELECT') {
            $output_html .= '<label class="shop_label">'.$label.'</label><select><option value="" cents="0">- Select -</option>';
            foreach ($option['choices'] as $choice) {
                $output_html .= '<option value="'.$h($choice['key']).'" cents="'.(int)$choice['cents'].'">'.$h($choice['text']).$adds((int)$choice['cents']).'</option>';
            }
            $output_html .= '</select>';
        } elseif ($type === 'RADIO' || $type === 'CHECKBOXES') {
            $input = ($type === 'RADIO') ? 'radio' : 'checkbox';
            $output_html .= '<span class="shop_label">'.$label.'</span><div class="shop_choices">';
            if ($type === 'RADIO' && !$option['required']) {
                $output_html .= '<span><input type="radio" value="" cents="0" checked /><label>None</label></span>';
            }
            foreach ($option['choices'] as $choice) {
                $output_html .= '<span><input type="'.$input.'" value="'.$h($choice['key']).'" cents="'.(int)$choice['cents'].'" /><label>'.$h($choice['text']).$adds((int)$choice['cents']).'</label></span>';
            }
            $output_html .= '</div>';
        } elseif ($type === 'TEXTAREA') {
            $output_html .= '<label class="shop_label">'.$label.'</label><textarea rows="3" maxlength="'.ITEM_TEXTAREA_MAX.'"></textarea>';
        } else {
            $output_html .= '<label class="shop_label">'.$label.'</label><input type="text" maxlength="'.ITEM_TEXT_MAX.'" />';
        }
        $output_html .= '</div>';
    }
    $output_html .= '</div><div class="shop_line_footer"><span class="shop_quantity_field"><label class="shop_label">Quantity</label><select class="shop_quantity">';
    for ($n = 1; $n <= $limit; $n++) {
        $output_html .= '<option value="'.$n.'">'.$n.'</option>';
    }
    $output_html .= '</select></span><span class="shop_line_total"></span><button type="button" class="button small shop_remove_button">Remove</button></div></div>';
    return $output_html;
}

/* ************************************************************************ */
/* Function:    ItemCheckOrder                                              */
/* Description: Checks a posted order against the event's items, and works  */
/*              out each line's price. Call it in the transaction that      */
/*              saves the order, before anything else is read - it locks    */
/*              the event's items (ItemShopItems), and an earlier read in   */
/*              the transaction would make MySQL count from an old copy.    */
/*              So call ItemTablesReady() before the transaction starts.    */
/* Inputs:      $posted - JSON list of {item_id, quantity, answers:         */
/*              {option id: a choice's key, a list of keys, true / false,   */
/*              or text}}.                                                  */
/* Returns:     [lines, errors] - lines for StoreItemOrder                  */
/* ************************************************************************ */
function ItemCheckOrder(PDO $pdo, array $event, $posted) {
    $posted = is_string($posted) && trim($posted) !== '' ? json_decode($posted, true) : [];
    if (!is_array($posted) || count($posted) > ITEM_LINES_MAX) {
        return [[], ['Your add-on items could not be read. Please reload the page and try again.']];
    }
    if (!$posted) {
        return [[], []];
    }
    if (!ItemShopOpen($event) || !ItemTablesReady($pdo)) {
        return [[], ['Add-on items can\'t be ordered for this event right now. Please remove them and try again.']];
    }
    $items = ItemShopItems($pdo, $event['EVENT_ID'], true);
    $options = ItemOptions($pdo, $event['EVENT_ID']);
    $lines = [];
    $errors = [];
    $totals = [];
    foreach ($posted as $line) {
        $line = is_array($line) ? $line : [];
        $id = is_scalar($line['item_id'] ?? null) ? (int)$line['item_id'] : 0;
        if (!isset($items[$id])) {
            $errors[] = 'One of the add-on items is no longer for sale. Please reload the page and choose again.';
            continue;
        }
        $item = $items[$id];
        $name = $item['ITEM_Name'];
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ITEM_ORDER_MAX]]);
        if ($quantity === false) {
            $errors[] = $name.': please choose a quantity.';
            continue;
        }
        $totals[$id] = ($totals[$id] ?? 0) + $quantity;

        $cents = (int)$item['ITEM_Price_Cents'];
        $answers = [];
        $given = is_array($line['answers'] ?? null) ? $line['answers'] : [];
        foreach ($options[$id] ?? [] as $option) {
            $value = $given[$option['id']] ?? null;
            $added = 0;
            $text = '';
            if ($option['type'] === 'CHECKBOX') {
                if ($value === true) {
                    $text = 'Yes';
                    $added = $option['cents'];
                }
            } elseif (!empty(ITEM_OPTION_TYPES[$option['type']]['choices'])) {
                $keys = array_values(array_unique(array_filter(is_array($value) ? $value : [$value], function ($key) { return is_string($key) && $key !== ''; })));
                $picked = array_filter($option['choices'], function ($choice) use ($keys) { return in_array($choice['key'], $keys, true); });
                if (count($picked) !== count($keys) || ($option['type'] !== 'CHECKBOXES' && count($keys) > 1)) {
                    $errors[] = $name.': the choices for "'.$option['label'].'" have changed. Please reload the page and choose again.';
                    continue;
                }
                $text = implode(', ', array_column($picked, 'text'));
                $added = array_sum(array_column($picked, 'cents'));
            } else {
                $text = is_string($value) ? trim($value) : '';
                $max = ($option['type'] === 'TEXTAREA') ? ITEM_TEXTAREA_MAX : ITEM_TEXT_MAX;
                if (mb_strlen($text) > $max) {
                    $errors[] = $name.': "'.$option['label'].'" must be '.number_format($max).' characters or fewer.';
                }
            }
            if ($text === '') {
                if ($option['required']) {
                    $errors[] = $name.': please fill in "'.$option['label'].'".';
                }
                continue;
            }
            $cents += (int)$added;
            $answers[] = ['option_id' => $option['id'], 'label' => $option['label'], 'value' => $text, 'cents' => (int)$added];
        }
        $lines[] = ['item_id' => $id, 'name' => $name, 'quantity' => $quantity, 'cents' => $cents, 'answers' => $answers];
    }
    foreach ($totals as $id => $quantity) {
        $item = $items[$id];
        if ($item['left'] === 0) {
            $errors[] = 'Sorry, '.$item['ITEM_Name'].' has just sold out. Please remove it to continue.';
        } elseif ($quantity > $item['limit']) {
            $errors[] = ($item['left'] !== null && $item['left'] === $item['limit'])
                ? 'Sorry, there '.($item['left'] === 1 ? 'is only 1 ' : 'are only '.$item['left'].' ').$item['ITEM_Name'].' left. Please change your quantity.'
                : 'You can order at most '.$item['limit'].' of '.$item['ITEM_Name'].'.';
        }
    }
    return [$lines, array_values(array_unique($errors))];
}

/* ************************************************************************ */
/* Function:    StoreItemOrder                                              */
/* Description: Saves the lines from ItemCheckOrder as the participant's    */
/*              order, with copies of the names, prices and answers.        */
/* ************************************************************************ */
function StoreItemOrder(PDO $pdo, $event_id, $participant_id, array $lines) {
    $stmt = $pdo->prepare('INSERT INTO nsx_meetup_addon_item_orders (EVENT_ID, Participant_ID, ITEM_ID, ORDER_Item_Name, ORDER_Quantity, ORDER_Unit_Price_Cents, ORDER_Answers) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($lines as $line) {
        $stmt->execute([(int)$event_id, (int)$participant_id, $line['item_id'], $line['name'], $line['quantity'], $line['cents'],
                        json_encode($line['answers'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }
}

/* ************************************************************************ */
/* Function:    ItemOrders                                                  */
/* Description: What the participants ordered.                              */
/* Returns:     array of ['id', 'participant_id', 'description' (text, e.g. */
/*              "2 x Event T-Shirt (Size: Large)"), 'cents' (the line's     */
/*              total), 'paid', 'method']                                   */
/* ************************************************************************ */
function ItemOrders(PDO $pdo, $event_id, array $participant_ids) {
    $ids = array_values(array_unique(array_filter(array_map('intval', $participant_ids))));
    if (!$ids || !ItemTablesReady($pdo)) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_addon_item_orders WHERE EVENT_ID = ? AND Participant_ID IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY ORDER_ID');
    $stmt->execute(array_merge([(int)$event_id], $ids));
    $orders = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $answers = [];
        foreach (json_decode((string)$row['ORDER_Answers'], true) ?: [] as $answer) {
            $answers[] = $answer['label'].': '.trim(preg_replace('/\s+/u', ' ', $answer['value']));
        }
        $orders[] = [
            'id'             => (int)$row['ORDER_ID'],
            'participant_id' => (int)$row['Participant_ID'],
            'description'    => (int)$row['ORDER_Quantity'].' x '.$row['ORDER_Item_Name'].($answers ? ' ('.implode('; ', $answers).')' : ''),
            'cents'          => (int)$row['ORDER_Quantity'] * (int)$row['ORDER_Unit_Price_Cents'],
            'paid'           => !empty($row['ORDER_Paid']),
            'method'         => (string)$row['ORDER_Payment_Method'],
        ];
    }
    return $orders;
}

/* The total in cents of the lines from ItemOrders() that are paid, or that aren't */
function ItemOrdersCents(array $orders, $paid = false) {
    return array_sum(array_map(function ($order) use ($paid) { return $order['paid'] === $paid ? $order['cents'] : 0; }, $orders));
}

/* ************************************************************************ */
/* Function:    DeleteItemOrders                                            */
/* Description: Deletes the participants' orders - when they're deleted, so */
/*              the items can be sold to someone else.                      */
/* ************************************************************************ */
function DeleteItemOrders(PDO $pdo, $event_id, array $participant_ids) {
    $ids = array_values(array_map('intval', $participant_ids));
    if ($ids && ItemTablesReady($pdo)) {
        $pdo->prepare('DELETE FROM nsx_meetup_addon_item_orders WHERE EVENT_ID = ? AND Participant_ID IN ('.implode(',', array_fill(0, count($ids), '?')).')')
            ->execute(array_merge([(int)$event_id], $ids));
    }
}

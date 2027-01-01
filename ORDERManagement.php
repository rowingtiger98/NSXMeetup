<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  ADD-ON ITEM ORDER MANAGEMENT                               */
/*                                                             */
/*  Admin tool for what registrants ordered from an event's    */
/*  add-on items (nsx_meetup_addon_item_orders): totals, how   */
/*  many of each choice to have made, and each registration's  */
/*  order with whether it's paid and what's been picked up.    */
/*  Every request must come from a logged-in admin of the      */
/*  event (or an overlord), and changes must carry the         */
/*  session's CSRF token. Only the methods listed below can be */
/*  called.                                                    */
/*                                                             */
/*  Ticking or unticking Received on the registrant list marks */
/*  the registrant's items too (SetRegistrantPaid in           */
/*  REGISTRANTManagement.php). Paid here changes only the      */
/*  items. The amounts don't include the processing fee.       */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/eventAdmin.php';
require_once __DIR__ . '/itemOrders.php';         // ItemTablesReady(), ItemOptions(), ItemMoney(), ITEM_OPTION_TYPES
require_once __DIR__ . '/stripePayments.php';  // EndStripePayments()
require_once __DIR__ . '/paymentMethods.php';     // PAYMENT_METHODS
require_once __DIR__ . '/registrantHistory.php';  // AppendRegistrantHistory()

app_session_start();

const ORDER_METHODS = ['RenderAddonOrders', 'SetAddonOrderPaid', 'SetAddonItemPickedUp', 'DownloadAddonOrders'];

if (isset($_POST['method']) && in_array($_POST['method'], ORDER_METHODS, true)) {
    $_POST['method']();
}

/* ************************************************************************ */
/* Function:    OrderLoadEvent                                              */
/* Description: Loads and authorizes the posted event, checks the CSRF      */
/*              token for changes, and makes sure the tables exist.         */
/* Returns:     [PDO, array]                                                */
/* ************************************************************************ */
function OrderLoadEvent($is_change) {
    list($pdo, $event) = EventAdminLoadEvent();
    if ($is_change && !app_csrf_valid($_POST['csrf_token'] ?? null)) {
        EventAdminRespond('Fail', ['This page has expired. Reload the page and try again.']);
    }
    if (!ItemTablesReady($pdo)) {
        EventAdminRespond('Fail', ['Add-On Items aren\'t set up yet: their database tables are missing (migrations/2026-12-30_items_for_sale.sql).']);
    }
    return [$pdo, $event];
}

/* ************************************************************************ */
/* Function:    AddonOrders                                                 */
/* Description: The event's orders, by registrant name. One per             */
/*              registration, each with its lines.                          */
/* Returns:     list of ['participant_id', 'name', 'email', 'cell',         */
/*              'method', 'registration_paid', 'cents', 'paid_cents',       */
/*              'paid' (all of it), 'lines' => list of ['id', 'item_id',    */
/*              'name', 'quantity', 'cents' (each), 'answers', 'picked_up', */
/*              'paid', 'created']]                                         */
/* ************************************************************************ */
function AddonOrders(PDO $pdo, $event_id) {
    $stmt = $pdo->prepare('SELECT o.*, p.Participant_Name, p.Participant_Email, p.Participant_Cell, p.Participant_Balance_Due, p.Participant_Balance_Paid
                           FROM nsx_meetup_addon_item_orders o
                           LEFT JOIN nsx_meetup_participants p ON p.Participant_ID = o.Participant_ID
                           WHERE o.EVENT_ID = ? ORDER BY o.ORDER_ID');
    $stmt->execute([(int)$event_id]);
    $orders = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['Participant_ID'];
        if (!isset($orders[$id])) {
            $orders[$id] = ['participant_id' => $id, 'name' => ($row['Participant_Name'] === null) ? '(deleted registrant)' : str_replace("\\'", "'", $row['Participant_Name']),
                            'email' => (string)$row['Participant_Email'], 'cell' => (string)$row['Participant_Cell'], 'method' => '',
                            'registration_paid' => !empty($row['Participant_Balance_Paid']) || (int)$row['Participant_Balance_Due'] <= 0,
                            'cents' => 0, 'paid_cents' => 0, 'paid' => true, 'lines' => []];
        }
        $answers = json_decode((string)$row['ORDER_Answers'], true);
        $line = ['id' => (int)$row['ORDER_ID'], 'item_id' => (int)$row['ITEM_ID'], 'name' => $row['ORDER_Item_Name'], 'quantity' => (int)$row['ORDER_Quantity'],
                 'cents' => (int)$row['ORDER_Unit_Price_Cents'], 'answers' => is_array($answers) ? $answers : [], 'picked_up' => !empty($row['ORDER_Picked_Up']),
                 'paid' => !empty($row['ORDER_Paid']), 'created' => (string)$row['ORDER_Created']];
        $orders[$id]['lines'][] = $line;
        $orders[$id]['cents'] += $line['quantity'] * $line['cents'];
        $orders[$id]['paid_cents'] += $line['paid'] ? $line['quantity'] * $line['cents'] : 0;
        $orders[$id]['paid'] = $orders[$id]['paid'] && $line['paid'];
        $orders[$id]['method'] = $orders[$id]['method'] ?: (string)$row['ORDER_Payment_Method'];
    }
    usort($orders, function ($a, $b) { return strcasecmp($a['name'], $b['name']) ?: $a['participant_id'] - $b['participant_id']; });
    return $orders;
}

/* "Size: Large; Name to print: Bob" */
function AddonAnswersText(array $answers) {
    return implode('; ', array_map(function ($answer) {
        return $answer['label'].': '.trim(preg_replace('/\s+/u', ' ', (string)$answer['value']));
    }, $answers));
}

/* ************************************************************************ */
/* Function:    RenderAddonSummary                                          */
/* Description: The money totals, and how many of each item were ordered,   */
/*              split by the choices made (sizes, colors...) - what to have */
/*              made or bought. Typed-in answers (a name to print) aren't   */
/*              split out; they're on the orders.                           */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderAddonSummary(PDO $pdo, $event_id, array $orders) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    $typed = [];  // option ids answered by typing
    foreach (ItemOptions($pdo, $event_id) as $options) {
        foreach ($options as $option) {
            if (in_array($option['type'], ['TEXT', 'TEXTAREA'], true)) {
                $typed[$option['id']] = true;
            }
        }
    }
    $stmt = $pdo->prepare('SELECT ITEM_ID, ITEM_Name FROM nsx_meetup_addon_items WHERE EVENT_ID = ? ORDER BY ITEM_Order_Number, ITEM_ID');
    $stmt->execute([(int)$event_id]);
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $name) {
        $items[$id] = ['name' => $name, 'quantity' => 0, 'paid' => 0, 'picked_up' => 0, 'cents' => 0, 'versions' => []];
    }
    $total = 0;
    $received = 0;
    foreach ($orders as $order) {
        $total += $order['cents'];
        $received += $order['paid_cents'];
        foreach ($order['lines'] as $line) {
            $id = $line['item_id'];
            $items[$id] = $items[$id] ?? ['name' => $line['name'], 'quantity' => 0, 'paid' => 0, 'picked_up' => 0, 'cents' => 0, 'versions' => []];
            $items[$id]['quantity'] += $line['quantity'];
            $items[$id]['paid'] += $line['paid'] ? $line['quantity'] : 0;
            $items[$id]['picked_up'] += $line['picked_up'] ? $line['quantity'] : 0;
            $items[$id]['cents'] += $line['quantity'] * $line['cents'];
            $version = AddonAnswersText(array_filter($line['answers'], function ($answer) use ($typed) { return !isset($typed[$answer['option_id'] ?? 0]); }));
            $items[$id]['versions'][$version] = ($items[$id]['versions'][$version] ?? 0) + $line['quantity'];
        }
    }

    $output_html  = '<div class="addon_totals">';
    foreach (['Ordered' => $total, 'Received' => $received, 'Still Due' => $total - $received] as $label => $cents) {
        $output_html .= '<div><span>'.$label.'</span><strong>'.ItemMoney($cents).'</strong></div>';
    }
    $output_html .= '</div>';
    $output_html .= '<div class="table-wrapper"><table class="alt registrant_table"><thead><tr><th>Item</th><th class="registrant_center">Ordered</th><th class="registrant_center">Paid</th><th class="registrant_center">Picked Up</th><th class="addon_money">Total</th></tr></thead><tbody>';
    foreach ($items as $item) {
        if ($item['quantity'] === 0) {
            continue;
        }
        $output_html .= '<tr><td><strong>'.$h($item['name']).'</strong>';
        ksort($item['versions'], SORT_NATURAL | SORT_FLAG_CASE);
        if (array_keys($item['versions']) !== ['']) {
            $output_html .= '<ul class="addon_versions">';
            foreach ($item['versions'] as $version => $quantity) {
                $output_html .= '<li>'.$quantity.' x '.($version !== '' ? $h($version) : 'No choices made').'</li>';
            }
            $output_html .= '</ul>';
        }
        $output_html .= '</td><td class="registrant_center">'.$item['quantity'].'</td><td class="registrant_center">'.$item['paid'].'</td><td class="registrant_center">'.$item['picked_up'].'</td><td class="addon_money">'.ItemMoney($item['cents']).'</td></tr>';
    }
    $output_html .= '</tbody></table></div>';
    return $output_html;
}

/* ************************************************************************ */
/* Function:    RenderAddonOrders                                           */
/* Description: The Add-On Orders tool for the posted event.               */
/* Returns:     JSON ['Pass', HTML] or ['Fail', [messages]]                 */
/* ************************************************************************ */
function RenderAddonOrders() {
    list($pdo, $event) = OrderLoadEvent(false);
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    $orders = AddonOrders($pdo, $event['EVENT_ID']);

    $output_html = '<h2>'.$h($event['EVENT_Name']).' Add-On Orders</h2>';
    if (!$orders) {
        EventAdminRespond('Pass', $output_html.'<p>No one has ordered any add-on items for this event yet.</p>');
    }
    $output_html .= '<div id="addon_orders" event_id="'.(int)$event['EVENT_ID'].'" csrf_token="'.$h(app_csrf_token()).'">';
    $output_html .= '<div id="addon_summary">'.RenderAddonSummary($pdo, $event['EVENT_ID'], $orders).'</div>';

    $output_html .= '<h3>Orders</h3>';
    $output_html .= '<p>Paid and Picked Up are saved as soon as you tick them. Ticking Received on the Registrants page marks that person\'s items paid too. Use Paid here when the items are paid for separately - it doesn\'t change their registration.'
                   .((float)$event['EVENT_Processing_Percentage'] > 0 ? ' Amounts don\'t include the '.$h(FormatPercent($event['EVENT_Processing_Percentage'])).' processing fee.' : '').'</p>';
    $output_html .= '<div class="row gtr-25 gtr-uniform addon_controls">';
    $output_html .= '<div class="col-5 col-12-small"><input type="text" id="addon_order_search" placeholder="Search by name or item" aria-label="Search the orders" /></div>';
    $output_html .= '<div class="col-4 col-12-small"><select id="addon_order_filter" aria-label="Which orders to show"><option value="">All orders</option><option value="unpaid">Not paid</option><option value="pickup">Not picked up</option></select></div>';
    $output_html .= '<div class="col-3 col-12-small"><button type="button" id="addon_download_button" class="fit">Download CSV</button></div>';
    $output_html .= '</div>';
    $output_html .= '<div id="addon_order_messages" class="regtype_messages" role="status"></div>';

    $output_html .= '<div class="table-wrapper"><table class="alt registrant_table"><thead><tr><th>Registrant</th><th>Items</th><th>Paying With</th><th class="addon_money">Total</th><th class="registrant_center">Paid</th></tr></thead><tbody>';
    foreach ($orders as $order) {
        $id = $order['participant_id'];
        $output_html .= '<tr class="addon_order" participant_id="'.$id.'"><td><strong>'.$h($order['name']).'</strong>'
                       .($order['email'] !== '' ? '<br /><span class="question_preview">'.$h($order['email']).'</span>' : '')
                       .'<br /><span class="question_preview">Registration '.($order['registration_paid'] ? 'paid' : 'not paid').'</span></td><td>';
        foreach ($order['lines'] as $line) {
            $answers = AddonAnswersText($line['answers']);
            $output_html .= '<div class="addon_line"><span>'.$line['quantity'].' x '.$h($line['name']).($answers !== '' ? '<br /><span class="question_preview">'.$h($answers).'</span>' : '').'</span>';
            $output_html .= '<span class="addon_picked"><input type="checkbox" id="addon_picked_'.$line['id'].'" class="addon_picked_checkbox" order_id="'.$line['id'].'"'.($line['picked_up'] ? ' checked' : '').' />'
                           .'<label for="addon_picked_'.$line['id'].'">Picked up</label></span></div>';
        }
        $output_html .= '</td><td>'.(isset(PAYMENT_METHODS[$order['method']]) ? $h(PAYMENT_METHODS[$order['method']]['name']) : '<span class="registrant_none">-</span>').'</td>';
        $output_html .= '<td class="addon_money">'.ItemMoney($order['cents']).'</td>';
        $output_html .= '<td class="registrant_center"><input type="checkbox" id="addon_paid_'.$id.'" class="addon_paid_checkbox"'.($order['paid'] ? ' checked' : '').' /><label for="addon_paid_'.$id.'" title="Payment for these items received"></label></td></tr>';
    }
    $output_html .= '</tbody></table></div><p id="addon_no_matches" style="display:none;">No orders match.</p></div>';
    EventAdminRespond('Pass', $output_html);
}

/* ************************************************************************ */
/* Function:    SetAddonOrderPaid                                           */
/* Description: Marks a registration's whole order paid (posted paid = '1') */
/*              or not, noting it in the registrant's history.              */
/* Returns:     JSON ['Pass', {message, summary}] or ['Fail', [messages]]   */
/* ************************************************************************ */
function SetAddonOrderPaid() {
    list($pdo, $event) = OrderLoadEvent(true);
    $participant_id = (int)(is_scalar($_POST['participant_id'] ?? null) ? $_POST['participant_id'] : 0);
    $paid = (($_POST['paid'] ?? '') === '1') ? 1 : 0;
    $order = array_column(AddonOrders($pdo, $event['EVENT_ID']), null, 'participant_id')[$participant_id] ?? null;
    if (!$order) {
        EventAdminRespond('Fail', ['That order could not be found. Reload the page and try again.']);
    }
    if ($paid && EndStripePayments($pdo, $event['EVENT_ID'], [$participant_id]) === 'paid') {  // so they can't pay twice
        EventAdminRespond('Fail', ['They just paid by card, and it has been recorded. Reload the page to see it.']);
    }
    try {
        $pdo->prepare('UPDATE nsx_meetup_addon_item_orders SET ORDER_Paid = ? WHERE EVENT_ID = ? AND Participant_ID = ?')->execute([$paid, (int)$event['EVENT_ID'], $participant_id]);
    } catch (PDOException $e) {
        error_log('SetAddonOrderPaid failed for participant '.$participant_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The change could not be saved. Please try again.']);
    }
    if ($order['paid'] !== (bool)$paid) {
        AppendRegistrantHistory($pdo, $participant_id, 'Add-on items ('.ItemMoney($order['cents']).') marked '.($paid ? 'paid' : 'not paid'));
    }
    EventAdminRespond('Pass', ['message' => $order['name'].'\'s items are marked '.($paid ? 'paid.' : 'not paid.'),
                               'summary' => RenderAddonSummary($pdo, $event['EVENT_ID'], AddonOrders($pdo, $event['EVENT_ID']))]);
}

/* ************************************************************************ */
/* Function:    SetAddonItemPickedUp                                        */
/* Description: Marks one line of an order picked up (posted picked_up =    */
/*              '1') or not.                                                */
/* Returns:     JSON ['Pass', {message, summary}] or ['Fail', [messages]]   */
/* ************************************************************************ */
function SetAddonItemPickedUp() {
    list($pdo, $event) = OrderLoadEvent(true);
    $order_id = (int)(is_scalar($_POST['order_id'] ?? null) ? $_POST['order_id'] : 0);
    $picked_up = (($_POST['picked_up'] ?? '') === '1') ? 1 : 0;
    $stmt = $pdo->prepare('SELECT ORDER_Item_Name FROM nsx_meetup_addon_item_orders WHERE ORDER_ID = ? AND EVENT_ID = ?');
    $stmt->execute([$order_id, (int)$event['EVENT_ID']]);
    $name = $stmt->fetchColumn();
    if ($name === false) {
        EventAdminRespond('Fail', ['That order could not be found. Reload the page and try again.']);
    }
    try {
        $pdo->prepare('UPDATE nsx_meetup_addon_item_orders SET ORDER_Picked_Up = ? WHERE ORDER_ID = ? AND EVENT_ID = ?')->execute([$picked_up, $order_id, (int)$event['EVENT_ID']]);
    } catch (PDOException $e) {
        error_log('SetAddonItemPickedUp failed for order '.$order_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The change could not be saved. Please try again.']);
    }
    EventAdminRespond('Pass', ['message' => $name.' is marked '.($picked_up ? 'picked up.' : 'not picked up.'),
                               'summary' => RenderAddonSummary($pdo, $event['EVENT_ID'], AddonOrders($pdo, $event['EVENT_ID']))]);
}

/* ************************************************************************ */
/* Function:    DownloadAddonOrders                                         */
/* Description: Every order line as a spreadsheet (CSV), which orders.js    */
/*              saves as a file.                                            */
/* Returns:     JSON ['Pass', CSV text] or ['Fail', [messages]]             */
/* ************************************************************************ */
function DownloadAddonOrders() {
    list($pdo, $event) = OrderLoadEvent(false);
    // Text starting with one of these would be run as a formula when the file is opened
    $safe = function ($value) { return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value; };
    $dollars = function ($cents) { return number_format($cents / 100, 2, '.', ''); };
    $file = fopen('php://temp', 'r+');
    fputcsv($file, ['Registrant', 'Email', 'Cell', 'Item', 'Options', 'Quantity', 'Price Each', 'Total', 'Paying With', 'Items Paid', 'Picked Up', 'Ordered'], ',', '"', '');
    foreach (AddonOrders($pdo, $event['EVENT_ID']) as $order) {
        foreach ($order['lines'] as $line) {
            fputcsv($file, array_map($safe, [$order['name'], $order['email'], $order['cell'], $line['name'], AddonAnswersText($line['answers']), $line['quantity'],
                                             $dollars($line['cents']), $dollars($line['quantity'] * $line['cents']), PAYMENT_METHODS[$order['method']]['name'] ?? '',
                                             $line['paid'] ? 'Yes' : 'No', $line['picked_up'] ? 'Yes' : 'No', $line['created']]), ',', '"', '');
        }
    }
    rewind($file);
    EventAdminRespond('Pass', stream_get_contents($file));
}

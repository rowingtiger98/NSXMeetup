<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  STRIPE PAYMENTS                                            */
/*                                                             */
/*  Paying by card on the checkout page (event_checkout.php).  */
/*  The registrant pays on Stripe's own page, straight to the  */
/*  Stripe account the event's admin connected                 */
/*  (stripeAccounts.php). Each payment page opened is a row in */
/*  nsx_meetup_stripe_payments: 'open' until it's 'paid' or    */
/*  'expired', then 'part_refunded' or 'refunded' if the admin */
/*  refunds it in their Stripe dashboard.                      */
/*                                                             */
/*  A payment is recorded when Stripe tells the site about it  */
/*  (stripeWebhook.php) or when the registrant comes back,     */
/*  whichever is first, and only once.                         */
/*                                                             */
/*  Only functions - the pages that use them include this file.*/
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/stripeAccounts.php';
require_once __DIR__ . '/paymentMethods.php';     // EventContactEmails(), SendNoReplyEmail()
require_once __DIR__ . '/registrantHistory.php';
require_once __DIR__ . '/itemOrders.php';

const STRIPE_PAGE_SECONDS = 35 * 60;   // how long a payment page stays open (Stripe allows 30 minutes to 24 hours)
const STRIPE_MINIMUM_CENTS = 50;       // Stripe's smallest charge

/* The secret that proves a message to stripeWebhook.php is from Stripe (config.php), or '' */
function StripeWebhookSecret() {
    $secret = defined('STRIPE_WEBHOOK_SECRET') ? trim((string)STRIPE_WEBHOOK_SECRET) : '';
    return strpos($secret, 'whsec_') === 0 ? $secret : '';
}

/* ************************************************************************ */
/* Function:    StripePaymentsProblem                                       */
/* Description: What still has to be set up on the server before anyone can */
/*              pay by card.                                                */
/* Returns:     string, or '' when it's all there                           */
/* ************************************************************************ */
function StripePaymentsProblem(PDO $pdo, array $event) {
    $problem = StripeSetupProblem($pdo, $event);
    if ($problem !== '') {
        return $problem;
    }
    if (!StripePaymentsTableReady($pdo)) {
        return 'the payments table is missing (migrations/2026-12-31_stripe_payments.sql)';
    }
    return StripeWebhookSecret() !== '' ? '' : 'Stripe\'s webhook secret hasn\'t been added to config.php (STRIPE_WEBHOOK_SECRET)';
}

function StripePaymentsTableReady(PDO $pdo) {
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query('SELECT 1 FROM nsx_meetup_stripe_payments LIMIT 1')->closeCursor();
            $ready = true;
        } catch (PDOException $e) {
            $ready = false;
        }
    }
    return $ready;
}

/* ************************************************************************ */
/* Function:    StripeCheckoutReady                                         */
/* Description: Whether the checkout page can offer card payments for the   */
/*              event: everything is set up, and its account was ready when */
/*              Stripe last told us (StartStripePayment asks again).        */
/* ************************************************************************ */
function StripeCheckoutReady(PDO $pdo, array $event) {
    if (StripePaymentsProblem($pdo, $event) !== '') {
        return false;
    }
    $row = StripeAccountRow($pdo, $event);
    return $row && $row['STRIPE_Status'] === 'ready';
}

/* ************************************************************************ */
/* Function:    StartStripePayment                                          */
/* Description: Opens a payment page on Stripe for what's still owed. Any   */
/*              page opened before must be ended first (EndStripePayments). */
/* Inputs:      $registrants, $item_orders - as event_checkout.php loads    */
/*              them; $fee, $total - cents, worked out there too.           */
/* Returns:     string - the page's address, or null if it couldn't         */
/* ************************************************************************ */
function StartStripePayment(PDO $pdo, array $event, array $registrants, array $item_orders, $fee, $total) {
    $account = StripeAccountRow($pdo, $event);
    if (!$account || $total < STRIPE_MINIMUM_CENTS) {
        return null;
    }
    $account = RefreshStripeAccount($pdo, $account);
    if (!$account['checked'] || $account['STRIPE_Status'] !== 'ready') {
        return null;
    }

    $participants = $items = $lines = $names = [];
    $email = '';
    foreach ($registrants as $registrant) {
        $names[] = $registrant['Participant_Name'];
        $email = $email ?: trim((string)$registrant['Participant_Email']);
        if (empty($registrant['Participant_Balance_Paid'])) {
            $participants[(int)$registrant['Participant_ID']] = (int)$registrant['Participant_Balance_Due'];
            $lines[] = ['Registration - '.$registrant['Participant_Name'].($registrant['REGTYPE_Name'] !== null ? ' ('.$registrant['REGTYPE_Name'].')' : ''), (int)$registrant['Participant_Balance_Due']];
        }
    }
    foreach ($item_orders as $order) {
        if (!$order['paid']) {
            $items[$order['id']] = $order['cents'];
            $lines[] = [$order['description'], $order['cents']];
        }
    }
    $lines[] = ['Processing Fee', (int)$fee];
    $lines = array_values(array_filter($lines, function ($line) { return $line[1] > 0; }));
    if (array_sum(array_column($lines, 1)) !== (int)$total) {
        error_log('StartStripePayment: the lines don\'t add up to '.$total.' for event '.$event['EVENT_ID']);
        return null;
    }
    if (count($lines) > 90) {  // Stripe allows 100
        $lines = [[$event['EVENT_Name'].' - registration and add-on items', (int)$total]];
    }

    $page = AbsoluteSiteURL('event_checkout.php').'?event_id='.(int)$event['EVENT_ID'];
    $description = mb_substr($event['EVENT_Name'].' - '.implode(', ', $names), 0, 250);
    $expires = time() + STRIPE_PAGE_SECONDS;
    $params = [
        'mode'                 => 'payment',
        'payment_method_types' => ['card'],
        'line_items'           => array_map(function ($line) {
            return ['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => $line[1], 'product_data' => ['name' => mb_substr($line[0], 0, 250)]]];
        }, $lines),
        'payment_intent_data'  => ['description' => $description, 'metadata' => ['event_id' => (string)$event['EVENT_ID'], 'registrations' => implode(',', array_keys($participants))]],
        'success_url'          => $page.'&card=done',
        'cancel_url'           => $page,
        'expires_at'           => $expires,
    ];
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $params['customer_email'] = $email;
    }
    $on_account = ['stripe_account' => $account['STRIPE_Account_ID']];
    try {
        $session = StripeSiteClient()->checkout->sessions->create($params, $on_account);
    } catch (\Stripe\Exception\ApiErrorException $e) {
        error_log('StartStripePayment failed for event '.$event['EVENT_ID'].': '.$e->getMessage());
        return null;
    }
    try {
        $pdo->prepare('INSERT INTO nsx_meetup_stripe_payments (EVENT_ID, STRIPE_Session_ID, STRIPE_Account_ID, PAYMENT_Livemode, PAYMENT_Participants, PAYMENT_Items, PAYMENT_Cents, PAYMENT_Expires) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$event['EVENT_ID'], $session->id, $account['STRIPE_Account_ID'], StripeLivemode(), json_encode((object)$participants), json_encode((object)$items), (int)$total, $expires]);
    } catch (PDOException $e) {
        error_log('StartStripePayment could not save '.$session->id.': '.$e->getMessage());  // never sent to the registrant, so it can't be paid
        return null;
    }
    return $session->url;
}

/* ************************************************************************ */
/* Function:    CheckStripePayments                                         */
/* Description: Asks Stripe about the payment pages still open for these    */
/*              registrants, and records any that have been paid.           */
/* Inputs:      $end - also close the ones that haven't been, so they can't */
/*              be paid any more.                                           */
/* Returns:     'paid'    - one had been paid, and is now recorded          */
/*              'unknown' - Stripe couldn't say, and one may still be open  */
/*              'none'    - nothing was paid (and with $end, nothing is     */
/*                          open)                                           */
/* ************************************************************************ */
function CheckStripePayments(PDO $pdo, $event_id, array $participant_ids, $end = false) {
    if (!$participant_ids || !StripePaymentsTableReady($pdo)) {
        return 'none';
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_stripe_payments WHERE EVENT_ID = ? AND PAYMENT_Status = \'open\' ORDER BY PAYMENT_ID');
    $stmt->execute([(int)$event_id]);
    $result = 'none';
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        if (!array_intersect(StripePaymentPeople($pdo, $payment), array_map('intval', $participant_ids))) {
            continue;
        }
        $state = CheckStripePayment($pdo, $payment, $end);
        if ($state === 'paid' || ($state === 'unknown' && $result === 'none')) {
            $result = $state;
        }
    }
    return $result;
}

/* Closes them - before anything that changes what's owed, or how it's paid */
function EndStripePayments(PDO $pdo, $event_id, array $participant_ids) {
    return CheckStripePayments($pdo, $event_id, $participant_ids, true);
}

/* One payment page, for CheckStripePayments() */
function CheckStripePayment(PDO $pdo, array $payment, $end) {
    $still_open = time() < (int)$payment['PAYMENT_Expires'] + 60;
    if (!is_file(STRIPE_LIBRARY) || StripeSecretKey() === '' || (int)$payment['PAYMENT_Livemode'] !== StripeLivemode()) {
        return $still_open ? 'unknown' : 'none';
    }
    $on_account = ['stripe_account' => $payment['STRIPE_Account_ID']];
    try {
        $sessions = StripeSiteClient()->checkout->sessions;
        $session = $sessions->retrieve($payment['STRIPE_Session_ID'], [], $on_account);
        if ($session->status === 'open' && $end) {
            try {
                $session = $sessions->expire($payment['STRIPE_Session_ID'], [], $on_account);
            } catch (\Stripe\Exception\InvalidRequestException $e) {  // paid, or ran out, just now
                $session = $sessions->retrieve($payment['STRIPE_Session_ID'], [], $on_account);
            }
        }
    } catch (\Stripe\Exception\ApiErrorException $e) {
        error_log('CheckStripePayment: '.$payment['STRIPE_Session_ID'].': '.$e->getMessage());
        return $still_open ? 'unknown' : 'none';
    }
    if ($session->status === 'complete') {
        if ($session->payment_status !== 'paid') {
            return 'unknown';
        }
        RecordStripePayment($pdo, $payment, $session->toArray());
        return 'paid';
    }
    if ($session->status === 'expired') {
        ExpireStripePayment($pdo, $payment);
        return 'none';
    }
    return $end ? 'unknown' : 'none';
}

function ExpireStripePayment(PDO $pdo, array $payment) {
    $pdo->prepare('UPDATE nsx_meetup_stripe_payments SET PAYMENT_Status = \'expired\' WHERE PAYMENT_ID = ? AND PAYMENT_Status = \'open\'')->execute([(int)$payment['PAYMENT_ID']]);
}

/* A payment by one of Stripe's ids, on the account it belongs to - or null */
function StripePaymentRow(PDO $pdo, $column, $id, $account_id) {
    if (!in_array($column, ['STRIPE_Session_ID', 'STRIPE_Payment_Intent'], true) || !StripePaymentsTableReady($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_stripe_payments WHERE '.$column.' = ? AND STRIPE_Account_ID = ?');
    $stmt->execute([(string)$id, (string)$account_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* Everyone a payment is for, in order: the registrants, and whoever ordered the items */
function StripePaymentPeople(PDO $pdo, array $payment) {
    $people = array_keys(json_decode((string)$payment['PAYMENT_Participants'], true) ?: []);
    $items = array_map('intval', array_keys(json_decode((string)$payment['PAYMENT_Items'], true) ?: []));
    if ($items) {
        $stmt = $pdo->prepare('SELECT DISTINCT Participant_ID FROM nsx_meetup_addon_item_orders WHERE ORDER_ID IN ('.implode(',', $items).')');
        $stmt->execute();
        $people = array_merge($people, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $people = array_values(array_unique(array_map('intval', $people)));
    sort($people);
    return $people;
}

/* ************************************************************************ */
/* Function:    StripePaidCents                                             */
/* Description: What these registrants have paid by card for the event,     */
/*              with any processing fee, less refunds.                      */
/* ************************************************************************ */
function StripePaidCents(PDO $pdo, $event_id, array $participant_ids) {
    if (!StripePaymentsTableReady($pdo)) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_stripe_payments WHERE EVENT_ID = ? AND PAYMENT_Status IN (\'paid\', \'part_refunded\')');
    $stmt->execute([(int)$event_id]);
    $cents = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        if (array_intersect(StripePaymentPeople($pdo, $payment), array_map('intval', $participant_ids))) {
            $cents += (int)$payment['PAYMENT_Cents'] - (int)$payment['PAYMENT_Refunded_Cents'];
        }
    }
    return $cents;
}

/* ************************************************************************ */
/* Function:    RecordStripePayment                                         */
/* Description: Marks what a payment was for as paid, notes it in the       */
/*              registrants' history and emails the confirmation. Only the  */
/*              first call for a payment does anything. If some of it had   */
/*              already been paid, or deleted, or its price has changed,    */
/*              the organizers are emailed to sort it out.                  */
/* Inputs:      $payment - its row, $session - Stripe's Checkout Session,   */
/*              paid.                                                       */
/* Returns:     bool - whether this call recorded it. Throws PDOException   */
/*              if it couldn't be saved.                                    */
/* ************************************************************************ */
function RecordStripePayment(PDO $pdo, array $payment, array $session) {
    if ((int)($session['amount_total'] ?? 0) !== (int)$payment['PAYMENT_Cents']) {
        error_log('RecordStripePayment: '.$payment['STRIPE_Session_ID'].' was for '.$payment['PAYMENT_Cents'].' but Stripe says '.json_encode($session['amount_total'] ?? null));
    }
    $people = StripePaymentPeople($pdo, $payment);
    $participants = $items = $problems = [];
    try {
        $pdo->beginTransaction();
        // Whoever changes the status records the payment; anyone else waits here, then finds nothing to change
        $claim = $pdo->prepare('UPDATE nsx_meetup_stripe_payments SET PAYMENT_Status = \'paid\', STRIPE_Payment_Intent = ?, PAYMENT_Paid = CURRENT_TIMESTAMP WHERE PAYMENT_ID = ? AND PAYMENT_Status IN (\'open\', \'expired\')');
        $claim->execute([is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null, (int)$payment['PAYMENT_ID']]);
        if (!$claim->rowCount()) {
            $pdo->rollBack();
            return false;
        }
        $find = $pdo->prepare('SELECT Participant_Name, Participant_Balance_Due, Participant_Balance_Paid FROM nsx_meetup_participants WHERE Participant_ID = ? AND Event_ID = ?');
        $mark = $pdo->prepare('UPDATE nsx_meetup_participants SET Participant_Balance_Paid = 1, Participant_Payment_Method = \'stripe\' WHERE Participant_ID = ? AND COALESCE(Participant_Balance_Paid, 0) = 0');
        foreach (json_decode((string)$payment['PAYMENT_Participants'], true) ?: [] as $id => $cents) {
            $find->execute([(int)$id, (int)$payment['EVENT_ID']]);
            $person = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();
            if (!$person) {
                $problems[] = 'Registration #'.$id.' ('.ItemMoney($cents).') had been deleted.';
                continue;
            }
            $mark->execute([(int)$id]);
            if ($mark->rowCount()) {
                $participants[$id] = $cents;
            } elseif ($cents > 0) {
                $problems[] = $person['Participant_Name'].'\'s registration ('.ItemMoney($cents).') was already marked paid.';
            }
            if ((int)$person['Participant_Balance_Due'] !== (int)$cents) {
                $problems[] = $person['Participant_Name'].' paid '.ItemMoney($cents).', but their registration is now '.ItemMoney($person['Participant_Balance_Due']).'.';
            }
        }
        $ordered = json_decode((string)$payment['PAYMENT_Items'], true) ?: [];
        if ($ordered) {
            $mark = $pdo->prepare('UPDATE nsx_meetup_addon_item_orders SET ORDER_Paid = 1, ORDER_Payment_Method = \'stripe\' WHERE ORDER_ID = ? AND EVENT_ID = ? AND ORDER_Paid = 0');
            foreach ($ordered as $id => $cents) {
                $mark->execute([(int)$id, (int)$payment['EVENT_ID']]);
                if ($mark->rowCount()) {
                    $items[$id] = $cents;
                } elseif ($cents > 0) {
                    $problems[] = 'An add-on item ('.ItemMoney($cents).') had been deleted or was already marked paid.';
                }
            }
        }
        // Keep only what this payment paid for, so refunding it only undoes that
        $pdo->prepare('UPDATE nsx_meetup_stripe_payments SET PAYMENT_Participants = ?, PAYMENT_Items = ? WHERE PAYMENT_ID = ?')
            ->execute([json_encode((object)$participants), json_encode((object)$items), (int)$payment['PAYMENT_ID']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $total = ItemMoney($payment['PAYMENT_Cents']);
    foreach ($people as $id) {
        AppendRegistrantHistory($pdo, $id, 'Paid by card ('.$total.($items ? ' with add-on items' : '').(count($people) > 1 ? ', for everyone on the registration' : '').')', [], 'Stripe');
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_events WHERE EVENT_ID = ?');
    $stmt->execute([(int)$payment['EVENT_ID']]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($event && $problems) {
        SendStripeProblemEmail($event, $payment, $problems);
    }
    // The registration confirmation. A failure here mustn't lose the payment.
    try {
        $stmt = $pdo->prepare('SELECT Participant_ID FROM nsx_meetup_participants WHERE Participant_ID IN ('.implode(',', $people ?: [0]).') ORDER BY Participant_ID');
        $stmt->execute();
        $here = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($here) {
            require_once __DIR__ . '/GENERALFunctions.php';
            BuildConfirmationPage($here[0], $here[1] ?? '', (int)$payment['EVENT_ID'], 'yes', 'no', 'no', true);
        }
    } catch (Throwable $e) {
        error_log('RecordStripePayment: the confirmation for '.$payment['STRIPE_Session_ID'].' failed: '.$e->getMessage());
    }
    return true;
}

/* ************************************************************************ */
/* Function:    SendStripeProblemEmail                                      */
/* Description: Tells the event's contacts about a card payment that didn't */
/*              match what was owed, so they can refund it if need be.      */
/* ************************************************************************ */
function SendStripeProblemEmail(array $event, array $payment, array $problems) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    error_log('Stripe payment '.$payment['STRIPE_Session_ID'].' needs a look: '.implode(' ', $problems));
    $body  = '<html><body style="font-family:Arial,Helvetica,sans-serif;color:#222;max-width:700px;">';
    $body .= '<p>A card payment of <b>'.$h(ItemMoney($payment['PAYMENT_Cents'])).'</b> for '.$h($event['EVENT_Name']).' arrived, but it doesn\'t match what was owed:</p>';
    $body .= '<ul><li>'.implode('</li><li>', array_map($h, $problems)).'</li></ul>';
    $body .= '<p>If some of it should go back to them, refund it in your Stripe dashboard. You can find the payment there by its amount and the event\'s name.</p>';
    $body .= '<p style="font-size:12px;color:#777;margin-top:24px;">This is an automated message from NSXMeetup.com.</p></body></html>';
    foreach (EventContactEmails($event) as $email) {
        SendNoReplyEmail($email, $event['EVENT_Name'].' - a card payment needs a look', $body);
    }
}

/* ************************************************************************ */
/* Function:    RecordStripeRefund                                          */
/* Description: A payment was refunded in the admin's Stripe dashboard. All */
/*              of it: what it paid for is marked not paid again. Part of   */
/*              it: only noted in the history.                              */
/* Inputs:      $charge - Stripe's Charge, $account_id - whose it is.       */
/* ************************************************************************ */
function RecordStripeRefund(PDO $pdo, array $charge, $account_id) {
    $payment = is_string($charge['payment_intent'] ?? null) ? StripePaymentRow($pdo, 'STRIPE_Payment_Intent', $charge['payment_intent'], $account_id) : null;
    if (!$payment) {
        return;  // not one of ours - the admin can use their Stripe account for other things too
    }
    $refunded = (int)($charge['amount_refunded'] ?? 0);
    $all = !empty($charge['refunded']);
    $people = StripePaymentPeople($pdo, $payment);
    try {
        $pdo->beginTransaction();
        $claim = $pdo->prepare('UPDATE nsx_meetup_stripe_payments SET PAYMENT_Refunded_Cents = ?, PAYMENT_Status = ? WHERE PAYMENT_ID = ? AND PAYMENT_Refunded_Cents < ?');
        $claim->execute([$refunded, $all ? 'refunded' : 'part_refunded', (int)$payment['PAYMENT_ID'], $refunded]);
        if (!$claim->rowCount()) {
            $pdo->rollBack();
            return;  // already recorded
        }
        if ($all) {
            foreach (array_keys(json_decode((string)$payment['PAYMENT_Participants'], true) ?: []) as $id) {
                $pdo->prepare('UPDATE nsx_meetup_participants SET Participant_Balance_Paid = 0 WHERE Participant_ID = ?')->execute([(int)$id]);
            }
            foreach (array_keys(json_decode((string)$payment['PAYMENT_Items'], true) ?: []) as $id) {
                $pdo->prepare('UPDATE nsx_meetup_addon_item_orders SET ORDER_Paid = 0 WHERE ORDER_ID = ?')->execute([(int)$id]);
            }
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    foreach ($people as $id) {
        AppendRegistrantHistory($pdo, $id, $all ? 'Card payment refunded ('.ItemMoney($refunded).') - marked not paid'
                                                 : 'Card payment partly refunded ('.ItemMoney($refunded).' of '.ItemMoney($payment['PAYMENT_Cents']).')', [], 'Stripe');
    }
}

/* ************************************************************************ */
/* Function:    RenderStripePayment                                         */
/* Description: Pay with Card on the checkout page.                         */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderStripePayment(array $event, $total) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
    if ($total < STRIPE_MINIMUM_CENTS) {
        return '<p>Card payments start at '.$h(ItemMoney(STRIPE_MINIMUM_CENTS)).'. Please contact the event organizers about paying '.$h(ItemMoney($total)).'.</p>';
    }
    return '<form method="post" action="event_checkout.php?event_id='.(int)$event['EVENT_ID'].'">'
          .'<input type="hidden" name="action" value="pay_by_card" />'
          .'<input type="hidden" name="csrf_token" value="'.$h(app_csrf_token()).'" />'
          .'<p class="checkout_agreement">You\'ll enter your card on Stripe\'s secure payment page, then come back here. The payment goes to the event organizers. '
          .'Your registration is complete once you\'ve paid.</p>'
          .'<button type="submit" class="button primary fit">Pay '.$h(ItemMoney($total)).' by Card</button></form>';
}

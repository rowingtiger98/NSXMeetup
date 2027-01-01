<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  REGISTRANT MANAGEMENT                                      */
/*                                                             */
/*  Changes to an event's registrants from the Find / Edit /   */
/*  Delete Registrations tool. Every request must come from a  */
/*  logged-in admin of the event (or an overlord) and carry    */
/*  the session's CSRF token. Only the methods listed below    */
/*  can be called.                                             */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/eventAdmin.php';
require_once __DIR__ . '/paymentMethods.php';  // PrepayOptions() / ChosenPrepayOptions() for the balance
require_once __DIR__ . '/registrantHistory.php';  // AppendRegistrantHistory() - Participant_Reg_History
require_once __DIR__ . '/itemOrders.php';         // ItemOrders() / DeleteItemOrders() - add-on items
require_once __DIR__ . '/stripePayments.php';     // EndStripePayments()
require_once __DIR__ . '/registrantEdit.php';     // RegistrantApplyEdit() / RegistrantStoreEdit(), US_STATES

app_session_start();

const REGISTRANT_METHODS = ['DeleteRegistrant', 'SaveRegistrant', 'SetRegistrantPaid'];


if (isset($_POST['method']) && in_array($_POST['method'], REGISTRANT_METHODS, true)) {
    $_POST['method']();
}

/* ************************************************************************ */
/* Function:    RegistrantCheckCSRF                                         */
/* Description: Ends the request unless it carries the session's CSRF       */
/*              token, logging why (none sent / none in the session /       */
/*              different) to help track down a failure.                    */
/* ************************************************************************ */
function RegistrantCheckCSRF() {
    $posted = $_POST['csrf_token'] ?? null;
    if (app_csrf_valid(is_string($posted) ? $posted : null)) {
        return;
    }
    $reason = (!is_string($posted) || $posted === '') ? 'no token was sent' : (empty($_SESSION['csrf_token']) ? 'the session has no token' : 'the token does not match the session');
    error_log('REGISTRANTManagement '.($_POST['method'] ?? '').': CSRF check failed - '.$reason.' (user '.($_SESSION['login_user'] ?? '?').')');
    EventAdminRespond('Fail', ['This page has expired. Reload the page and try again.']);
}

/* ************************************************************************ */
/* Function:    RegistrantPostedParticipant                                 */
/* Description: The posted participant_id if they're one of the event's     */
/*              registrants (on its participant list - older registrations  */
/*              have no Event_ID). Ends the request otherwise.              */
/* ************************************************************************ */
function RegistrantPostedParticipant(array $event) {
    $participant_id = filter_var($_POST['participant_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $listed = array_map('intval', array_filter(array_map('trim', explode(',', (string)$event['EVENT_Participants'])), 'strlen'));
    if ($participant_id === false || !in_array($participant_id, $listed, true)) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }
    return $participant_id;
}

/* ************************************************************************ */
/* Function:    RegistrantParty                                             */
/* Description: Who a registrant was registered with, among the event's    */
/*              registrants: the driver who registered them, or the second  */
/*              person they registered. Uses Participant_Registered_With    */
/*              when it's set (AddPassenger.php / newer registrations);     */
/*              older pairs were saved one after the other, with driver     */
/*              one's Traveling_With reading "<second person> as a          */
/*              passenger".                                                 */
/* Returns:     ['driver' => row|null, 'second' => row|null]                */
/* ************************************************************************ */
function RegistrantParty(PDO $pdo, array $event, array $row) {
    $listed = array_map('intval', array_filter(array_map('trim', explode(',', (string)$event['EVENT_Participants'])), 'strlen'));
    $fetch = function ($id) use ($pdo, $listed) {
        if (!in_array((int)$id, $listed, true)) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_participants WHERE Participant_ID = ?');
        $stmt->execute([(int)$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    // Names were once saved with ' as \' - compare without that
    $names_second = function ($driver, $second) {
        return strcasecmp(stripslashes(trim((string)$driver['Participant_Traveling_With'])), stripslashes(trim((string)$second['Participant_Name'])).' as a passenger') === 0;
    };
    $id = (int)$row['Participant_ID'];
    $linked = ParticipantsHaveColumn($pdo, 'Participant_Registered_With');

    /* The driver who registered them */
    $driver = null;
    if ($linked && !empty($row['Participant_Registered_With'])) {
        $driver = $fetch($row['Participant_Registered_With']);
    } elseif (($previous = $fetch($id - 1)) && $names_second($previous, $row)) {
        $driver = $previous;
    }

    /* The second person they registered */
    $second = null;
    if (!$driver) {
        if ($linked) {
            $stmt = $pdo->prepare('SELECT Participant_ID FROM nsx_meetup_participants WHERE Participant_Registered_With = ? ORDER BY Participant_ID LIMIT 1');
            $stmt->execute([$id]);
            $second_id = $stmt->fetchColumn();
            $second = $second_id !== false ? $fetch($second_id) : null;
        }
        if (!$second && ($next = $fetch($id + 1)) && empty($next['Participant_Registered_With']) && $names_second($row, $next)) {
            $second = $next;
        }
    }
    return ['driver' => $driver, 'second' => $second];
}

/* ************************************************************************ */
/* Function:    DeleteRegistrant                                            */
/* Description: Deletes one of the posted event's registrants and takes     */
/*              them off the event's participant list (EVENT_Participants). */
/*              - A passenger (or child): their driver's Traveling_With     */
/*                becomes N/A, and the driver's history notes the removal   */
/*                and the change to what's due (or the refund owed, if the  */
/*                passenger had paid).                                      */
/*              - A driver with a passenger (or child): the passenger is    */
/*                deleted too, but only once the admin has confirmed it -   */
/*                without confirm_passenger = the passenger's ID the        */
/*                answer is 'Confirm', naming them. A second person driving */
/*                their own car isn't deleted, just unlinked.               */
/* Returns:     JSON ['Pass', {message, removed: [ids], unlinked: id|null}],*/
/*              ['Confirm', {message, passenger_id}] or ['Fail', [messages]]*/
/* ************************************************************************ */
function DeleteRegistrant() {
    list($pdo, $event) = EventAdminLoadEvent();
    RegistrantCheckCSRF();

    $participant_id = RegistrantPostedParticipant($event);
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_participants WHERE Participant_ID = ?');
    $stmt->execute([$participant_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }
    $party = RegistrantParty($pdo, $event, $row);
    $driver = $party['driver'];   // set when deleting a second person
    $second = $party['second'];   // set when deleting the person who registered them
    $passenger = ($second && in_array($second['Participant_Role'], ['riding', 'child'], true)) ? $second : null;
    $collect = !empty($event['EVENT_Collect_Payments']);
    $money = function ($cents) { return '$'.number_format((int)$cents / 100, 2); };
    $unpaid = function ($person) { return empty($person['Participant_Balance_Paid']) ? (int)$person['Participant_Balance_Due'] : 0; };

    /* Deleting a driver deletes their passenger too - only once the admin has confirmed it */
    if ($passenger && (int)($_POST['confirm_passenger'] ?? 0) !== (int)$passenger['Participant_ID']) {
        $paid_note = ($collect && !empty($passenger['Participant_Balance_Paid']) && (int)$passenger['Participant_Balance_Due'] > 0)
            ? ' '.$passenger['Participant_Name'].' has paid '.$money($passenger['Participant_Balance_Due']).', which would need refunding.' : '';
        EventAdminRespond('Confirm', [
            'message'      => $row['Participant_Name'].' has a '.($passenger['Participant_Role'] === 'child' ? 'child' : 'passenger').' on their registration, '.$passenger['Participant_Name']
                             .'. Deleting '.$row['Participant_Name'].' also deletes '.$passenger['Participant_Name'].'.'.$paid_note,
            'passenger_id' => (int)$passenger['Participant_ID'],
        ]);
    }
    $delete_ids = $passenger ? [$participant_id, (int)$passenger['Participant_ID']] : [$participant_id];

    // They could be on Stripe's payment page right now
    $card = EndStripePayments($pdo, $event['EVENT_ID'], $delete_ids);
    if ($card !== 'none') {
        EventAdminRespond('Fail', [$card === 'paid' ? 'They just paid by card, so nothing was deleted. Reload the page to see the payment.'
                                                    : 'They may be paying by card right now, and Stripe couldn\'t be reached to stop it. Please try again in a few minutes.']);
    }

    $item_orders = ItemOrders($pdo, $event['EVENT_ID'], $delete_ids);

    try {
        $pdo->beginTransaction();
        $placeholders = implode(',', array_fill(0, count($delete_ids), '?'));
        $pdo->prepare('DELETE FROM nsx_meetup_participants WHERE Participant_ID IN ('.$placeholders.')')->execute($delete_ids);
        DeleteItemOrders($pdo, $event['EVENT_ID'], $delete_ids);

        // Re-read the list inside the transaction, so a registration made meanwhile isn't lost
        $stmt = $pdo->prepare('SELECT EVENT_Participants FROM nsx_meetup_events WHERE EVENT_ID = ?');
        $stmt->execute([$event['EVENT_ID']]);
        $remaining = array_filter(array_map('trim', explode(',', (string)$stmt->fetchColumn())), function ($id) use ($delete_ids) {
            return $id !== '' && !in_array((int)$id, $delete_ids, true);
        });
        $pdo->prepare('UPDATE nsx_meetup_events SET EVENT_Participants = ? WHERE EVENT_ID = ?')->execute([implode(',', $remaining), $event['EVENT_ID']]);

        if ($driver) {  // their driver no longer has anyone with them
            $pdo->prepare("UPDATE nsx_meetup_participants SET Participant_Traveling_With = 'N/A' WHERE Participant_ID = ?")->execute([(int)$driver['Participant_ID']]);
        }
        if ($second && !$passenger && ParticipantsHaveColumn($pdo, 'Participant_Registered_With')) {  // a second driver, kept on their own
            $pdo->prepare('UPDATE nsx_meetup_participants SET Participant_Registered_With = NULL WHERE Participant_ID = ?')->execute([(int)$second['Participant_ID']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('DeleteRegistrant failed for participant '.$participant_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The registration could not be deleted. Please try again.']);
    }

    $messages = [$passenger ? $row['Participant_Name'].' and '.$passenger['Participant_Name'].' have been deleted.' : $row['Participant_Name'].' has been deleted.'];
    if ($item_orders) {
        $messages[] = 'Their add-on items were deleted too: '.implode(', ', array_column($item_orders, 'description')).'.';
        if (ItemOrdersCents($item_orders, true) > 0) {
            $messages[] = $money(ItemOrdersCents($item_orders, true)).' had been paid for items - that needs refunding.';
        }
    }
    if ($driver) {
        /* The driver's history: who was removed, and what that does to what's owed */
        $changes = [
            RegistrantHistoryChange('Traveling With', $driver['Participant_Traveling_With'], 'N/A'),
            RegistrantHistoryChange(ucfirst($row['Participant_Role'] === 'child' ? 'child' : ($row['Participant_Role'] === 'driving' ? 'second driver' : 'passenger')), $row['Participant_Name'], '(removed)'),
        ];
        if ($collect) {
            $before = $unpaid($driver) + $unpaid($row);
            $after = $unpaid($driver);
            $changes[] = RegistrantHistoryChange('Registration Still Due (before processing fee)', $money($before), $money($after));
            if ($before !== $after) {
                $messages[] = $driver['Participant_Name'].'\'s registration now has '.$money($after).' still due (was '.$money($before).').';
            }
            if (!empty($row['Participant_Balance_Paid']) && (int)$row['Participant_Balance_Due'] > 0) {
                $changes[] = RegistrantHistoryChange('Refund Due', '', $money($row['Participant_Balance_Due']).' ('.$row['Participant_Name'].' had paid)');
                $messages[] = $row['Participant_Name'].' had paid '.$money($row['Participant_Balance_Due']).' - that needs refunding.';
            }
        }
        AppendRegistrantHistory($pdo, (int)$driver['Participant_ID'], 'Passenger removed', array_values(array_filter($changes)));
        $messages[] = $driver['Participant_Name'].'\'s Traveling With is now N/A.';
    }
    if ($passenger && $collect) {
        foreach ([$row, $passenger] as $person) {
            if (!empty($person['Participant_Balance_Paid']) && (int)$person['Participant_Balance_Due'] > 0) {
                $messages[] = $person['Participant_Name'].' had paid '.$money($person['Participant_Balance_Due']).' - that needs refunding.';
            }
        }
    }
    if ($second && !$passenger) {
        AppendRegistrantHistory($pdo, (int)$second['Participant_ID'], 'Registered-with driver deleted', [
            RegistrantHistoryChange('Registered With', $row['Participant_Name'], '(deleted - now on their own)'),
        ]);
        $messages[] = $second['Participant_Name'].' was driving their own car, so they weren\'t deleted - they\'re now on their own.';
    }

    EventAdminRespond('Pass', ['message' => implode(' ', $messages), 'removed' => $delete_ids, 'unlinked' => $driver ? (int)$driver['Participant_ID'] : null]);
}

/* ************************************************************************ */
/* Function:    SaveRegistrant                                              */
/* Description: Saves an admin's changes to one registrant (the Edit        */
/*              Information page): contact details, car, answers to the     */
/*              event's questions and registration type. The car info and   */
/*              image are built here as at registration. When the           */
/*              registrant has a registration type, the balance is worked   */
/*              out again - type cost plus the checked pre-pay options, as  */
/*              at registration; without one (older registrations) it's     */
/*              left alone. A paid registrant stays paid - the response     */
/*              tells the admin when their balance changed.                 */
/* Returns:     JSON ['Pass', [messages]] or ['Fail', [messages]]           */
/* ************************************************************************ */
function SaveRegistrant() {
    list($pdo, $event) = EventAdminLoadEvent();
    RegistrantCheckCSRF();
    $participant_id = RegistrantPostedParticipant($event);

    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_participants WHERE Participant_ID = ?');
    $stmt->execute([$participant_id]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }

    $edit = RegistrantApplyEdit($pdo, $event, $current, $_POST, true);
    if ($edit['errors']) {
        EventAdminRespond('Fail', $edit['errors']);
    }
    if (RegistrantStoreEdit($pdo, $participant_id, $current, $edit, 'Edited') === false) {
        EventAdminRespond('Fail', ['The registration could not be saved. Please try again.']);
    }
    $values = $edit['values'];
    $old_balance = $edit['old_balance'];
    $new_balance = $edit['new_balance'];

    $messages = [$values['Participant_Name'].'\'s registration has been saved.'];
    if ($new_balance !== $old_balance) {
        $change = 'Balance changed from $'.number_format($old_balance / 100, 2).' to $'.number_format($new_balance / 100, 2).'.';
        if (!empty($current['Participant_Balance_Paid'])) {
            $difference = $new_balance - $old_balance;
            $change .= ' This registrant is marked paid - '.($difference > 0 ? 'collect the extra $'.number_format($difference / 100, 2) : 'refund $'.number_format(-$difference / 100, 2))
                      .', and untick Received if they now owe more.';
        }
        $messages[] = $change;
    }
    EventAdminRespond('Pass', $messages);
}

/* ************************************************************************ */
/* Function:    SetRegistrantPaid                                           */
/* Description: The Received checkbox on the registrant list: marks one of  */
/*              the posted event's registrants paid (posted paid = '1') or  */
/*              not - and any add-on items they ordered with it, since one  */
/*              payment usually covers both (Add-On Orders can still change */
/*              the items alone). Saved first; when they become paid,       */
/*              they're then emailed that their payment was received        */
/*              (SendPaymentReceivedEmail).                                 */
/* Returns:     JSON ['Pass', message] or ['Fail', [messages]]              */
/* ************************************************************************ */
function SetRegistrantPaid() {
    list($pdo, $event) = EventAdminLoadEvent();
    RegistrantCheckCSRF();
    $participant_id = RegistrantPostedParticipant($event);
    $paid = (($_POST['paid'] ?? '') === '1') ? 1 : 0;
    if ($paid && EndStripePayments($pdo, $event['EVENT_ID'], [$participant_id]) === 'paid') {  // so they can't pay twice
        EventAdminRespond('Fail', ['They just paid by card, and it has been recorded. Reload the page to see it.']);
    }

    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_participants WHERE Participant_ID = ?');
    $stmt->execute([$participant_id]);
    $participant = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$participant) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }

    $item_orders = ItemOrders($pdo, $event['EVENT_ID'], [$participant_id]);
    $items_changed = ItemOrdersCents($item_orders, !$paid);  // cents of items this marks paid / not paid
    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE nsx_meetup_participants SET Participant_Balance_Paid = ? WHERE Participant_ID = ?')->execute([$paid, $participant_id]);
        if ($item_orders) {
            $pdo->prepare('UPDATE nsx_meetup_addon_item_orders SET ORDER_Paid = ? WHERE EVENT_ID = ? AND Participant_ID = ?')->execute([$paid, (int)$event['EVENT_ID'], $participant_id]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SetRegistrantPaid failed for participant '.$participant_id.': '.$e->getMessage());
        EventAdminRespond('Fail', ['The change could not be saved. Please try again.']);
    }

    if ($paid !== (int)!empty($participant['Participant_Balance_Paid'])) {
        AppendRegistrantHistory($pdo, $participant_id, $paid ? 'Payment marked received' : 'Payment marked not received');
    }

    $items_note = '';
    if ($items_changed > 0) {
        $items_total = '$'.number_format($items_changed / 100, 2);
        AppendRegistrantHistory($pdo, $participant_id, 'Add-on items ('.$items_total.') marked '.($paid ? 'paid' : 'not paid').' with the registration');
        $items_note = ' Their add-on items ('.$items_total.') are now marked '.($paid ? 'paid' : 'not paid').' too.';
    }

    if (!$paid) {
        EventAdminRespond('Pass', $participant['Participant_Name'].' is marked as not paid.'.$items_note);
    }
    if (!empty($participant['Participant_Balance_Paid'])) {
        EventAdminRespond('Pass', $participant['Participant_Name'].' is marked paid.'.$items_note); // already was - no second email
    }
    $message = $participant['Participant_Name'].' is marked paid.'.$items_note.' ';
    $message .= SendPaymentReceivedEmail($pdo, $event, $participant, $item_orders)
        ? 'A payment received email was sent to '.$participant['Participant_Email'].'.'
        : 'The payment received email could not be sent to '.($participant['Participant_Email'] ?: 'them').'.';
    EventAdminRespond('Pass', $message);
}

/* ************************************************************************ */
/* Function:    SendPaymentReceivedEmail                                    */
/* Description: Emails a registrant (from no-reply@nsxmeetup.com) that the  */
/*              organizers received their payment and they're fully         */
/*              registered - with the event's name, dates, their            */
/*              registration type and a link to the event's home page.      */
/* Returns:     bool - whether the email was sent                           */
/* ************************************************************************ */
function SendPaymentReceivedEmail(PDO $pdo, array $event, array $participant, array $item_orders = []) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
    $event_name = (string)$event['EVENT_Name'];
    $dates = RegistrantEventDates($event['EVENT_Start_Date'] ?? null, $event['EVENT_End_Date'] ?? null);

    $regtype = '';
    if (!empty($participant['Participant_Registration_Type'])) {
        $stmt = $pdo->prepare('SELECT REGTYPE_Name FROM nsx_meetup_registration_types WHERE REGTYPE_ID = ?');
        $stmt->execute([$participant['Participant_Registration_Type']]);
        $regtype = (string)$stmt->fetchColumn();
    }

    $body  = '<html><body style="font-family:Arial,Helvetica,sans-serif;color:#222;max-width:700px;">';
    $body .= '<p>Hello '.$h($participant['Participant_Name']).',</p>';
    $body .= '<p>This email confirms that the organizers have received your payment for <b>'.$h($event_name).'</b>'.($dates !== '' ? ' ('.$h($dates).')' : '')
            .', and you are now fully registered.</p>';
    if ($regtype !== '') {
        $body .= '<p>Registration: <b>'.$h($regtype).'</b></p>';
    }
    if ($item_orders) {
        $body .= '<p>Add-on items:<br>'.implode('<br>', array_map(function ($order) use ($h) { return '<b>'.$h($order['description']).'</b>'; }, $item_orders)).'</p>';
    }
    $body .= '<p>We look forward to seeing you there!</p>';
    $directory = (string)$event['EVENT_Directory'];
    if (preg_match('/^[A-Za-z0-9_-]+$/', $directory)) {
        $body .= '<p><a href="'.$h(AbsoluteSiteURL('events/'.$directory.'/')).'">Visit the '.$h($event_name).' home page</a> for the schedule and event information.</p>';
    }
    $body .= '<p>Regards,<br>The '.$h($event_name).' organizers</p>';
    $body .= '<p style="font-size:12px;color:#777;margin-top:24px;">This is an automated message from NSXMeetup.com. Please don\'t reply to this email - '
            .'contact general.information@nsxmeetup.com with any questions.</p>';
    $body .= '</body></html>';

    return SendNoReplyEmail(trim((string)$participant['Participant_Email']), $event_name.' - Payment Received', $body);
}

/* ************************************************************************ */
/* Function:    RegistrantEventDates                                        */
/* Description: An event's dates for an email, e.g. "May 28-31, 2026",      */
/*              "May 30 - June 2, 2026", or just the one date.              */
/* Returns:     string, or '' without a start date                          */
/* ************************************************************************ */
function RegistrantEventDates($start, $end) {
    $from = $start ? DateTime::createFromFormat('!Y-m-d', substr((string)$start, 0, 10)) : false;
    $to = $end ? DateTime::createFromFormat('!Y-m-d', substr((string)$end, 0, 10)) : false;
    if (!$from) {
        return '';
    }
    if (!$to || $to <= $from) {
        return $from->format('F j, Y');
    }
    if ($from->format('Y-m') === $to->format('Y-m')) {
        return $from->format('F j').'-'.$to->format('j, Y');
    }
    if ($from->format('Y') === $to->format('Y')) {
        return $from->format('F j').' - '.$to->format('F j, Y');
    }
    return $from->format('F j, Y').' - '.$to->format('F j, Y');
}

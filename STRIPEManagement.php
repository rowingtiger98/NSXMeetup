<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  STRIPE ACCOUNT MANAGEMENT                                  */
/*                                                             */
/*  Connecting an event to its admin's own Stripe account      */
/*  (Payment Options > Stripe; stripeAccounts.php draws it).   */
/*  Every request must come from a logged-in admin of the      */
/*  event (or an overlord) and carry the session's CSRF token. */
/*  Only the methods listed below can be called.               */
/*                                                             */
/*  The browser never says which Stripe account to pay except  */
/*  by picking one of the logged-in user's own accounts.       */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/eventAdmin.php';
require_once __DIR__ . '/stripeAccounts.php';

app_session_start();

const STRIPE_METHODS = ['ConnectStripeAccount', 'ContinueStripeSignUp', 'UseStripeAccount', 'DisconnectStripeAccount'];

if (isset($_POST['method']) && in_array($_POST['method'], STRIPE_METHODS, true)) {
    $_POST['method']();
}

/* ************************************************************************ */
/* Function:    StripeLoadEvent                                             */
/* Description: Loads and authorizes the posted event, and checks the CSRF  */
/*              token and that Stripe is set up on the server.              */
/* Returns:     [PDO, event row, the logged-in user's row]                  */
/* ************************************************************************ */
function StripeLoadEvent() {
    list($pdo, $event) = EventAdminLoadEvent();
    if (!app_csrf_valid($_POST['csrf_token'] ?? null)) {
        EventAdminRespond('Fail', ['This page has expired. Reload the page and try again.']);
    }
    $problem = StripeSetupProblem($pdo, $event);
    if ($problem !== '') {
        EventAdminRespond('Fail', ['Card payments aren\'t set up on this site yet: '.$problem.'.']);
    }
    $stmt = $pdo->prepare('SELECT NSX_User_ID, NSX_User_Role, NSX_Email_Address FROM nsx_meetup_user_accounts WHERE NSX_Username = ?');
    $stmt->execute([$_SESSION['login_user']]);
    return [$pdo, $event, $stmt->fetch(PDO::FETCH_ASSOC)];
}

/* Ends the request after a Stripe error. Only overlords see Stripe's own words, which are about the site's setup. */
function StripeFail(array $user, $where, Throwable $e) {
    error_log($where.' failed: '.get_class($e).': '.$e->getMessage());
    EventAdminRespond('Fail', ['Stripe couldn\'t do that just now. Please try again in a few minutes.'
        .($user['NSX_User_Role'] === 'overlord' ? ' Stripe said: '.$e->getMessage() : '')]);
}

/* ************************************************************************ */
/* Function:    StripeSignUpLink                                            */
/* Description: Ends the request with the address of Stripe's sign-up page  */
/*              for an account. It works once, for a few minutes. Stripe    */
/*              sends the admin back to Payment Options either way:         */
/*              finished or not (stripe=back), or if the link had expired   */
/*              (stripe=expired).                                           */
/* Returns:     JSON ['Pass', {url}] or ['Fail', [messages]]                */
/* ************************************************************************ */
function StripeSignUpLink(array $event, array $user, $account_id) {
    $page = AbsoluteSiteURL('MyAccountInfo.php').'?stripe_event='.(int)$event['EVENT_ID'].'&stripe=';
    try {
        $link = StripeSiteClient()->accountLinks->create([
            'account'            => $account_id,
            'type'               => 'account_onboarding',
            'refresh_url'        => $page.'expired',
            'return_url'         => $page.'back',
            'collection_options' => ['fields' => 'eventually_due'],  // everything at once, so Stripe doesn't come back for more later
        ]);
    } catch (\Stripe\Exception\ApiErrorException $e) {
        StripeFail($user, 'StripeSignUpLink for '.$account_id, $e);
    }
    EventAdminRespond('Pass', ['url' => $link->url]);
}

/* Points the event's card payments at an account, and turns Stripe on (the button is in its drawer) */
function SetEventStripeAccount(PDO $pdo, array $event, array $user, $account_id) {
    $pdo->prepare('UPDATE nsx_meetup_events SET EVENT_Stripe_Account = ?, EVENT_Enable_Stripe_Processing = 1 WHERE EVENT_ID = ?')->execute([$account_id, (int)$event['EVENT_ID']]);
    error_log('Stripe: event '.(int)$event['EVENT_ID'].' now uses '.$account_id.' (user '.(int)$user['NSX_User_ID'].')');
}

/* ************************************************************************ */
/* Function:    ConnectStripeAccount                                        */
/* Description: Starts a new Stripe account for the logged-in admin,        */
/*              connects the event to it, and sends them to Stripe to sign  */
/*              up. One they started but didn't finish is carried on with   */
/*              instead of starting another.                                */
/* Returns:     JSON ['Pass', {url}] or ['Fail', [messages]]                */
/* ************************************************************************ */
function ConnectStripeAccount() {
    list($pdo, $event, $user) = StripeLoadEvent();
    if (StripeAccountRow($pdo, $event)) {
        EventAdminRespond('Fail', ['This event already has a Stripe account connected. Reload the page to see it.']);
    }
    $user_id = (int)$user['NSX_User_ID'];
    $stmt = $pdo->prepare('SELECT STRIPE_Account_ID, STRIPE_Status FROM nsx_meetup_stripe_accounts WHERE NSX_User_ID = ? AND STRIPE_Livemode = ? ORDER BY STRIPE_Created, STRIPE_Account_ID');
    $stmt->execute([$user_id, StripeLivemode()]);
    $own = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $account_id = array_search('started', $own, true);

    if ($account_id === false) {
        $params = ['controller' => STRIPE_ACCOUNT_SETTINGS, 'metadata' => ['nsxmeetup_user_id' => (string)$user_id]];
        if (filter_var($user['NSX_Email_Address'], FILTER_VALIDATE_EMAIL)) {
            $params['email'] = $user['NSX_Email_Address'];
        }
        try {
            // The key makes a double click give the same account back, instead of a second one. It changes every
            // 10 minutes, because Stripe can also repeat an error it gave for the same key.
            $account = StripeSiteClient()->accounts->create($params, ['idempotency_key' => 'nsxmeetup-account-'.sha1(json_encode([$params, array_keys($own), DB_NAME, intdiv(time(), 600)]))])->toArray();
        } catch (\Stripe\Exception\ApiErrorException $e) {
            StripeFail($user, 'ConnectStripeAccount for user '.$user_id, $e);
        }
        $account_id = $account['id'];
        $status = StripeAccountStatus($account);
        try {
            $pdo->prepare('INSERT INTO nsx_meetup_stripe_accounts (STRIPE_Account_ID, NSX_User_ID, STRIPE_Livemode, STRIPE_Name, STRIPE_Status) VALUES (?, ?, ?, ?, ?)')
                ->execute([$account_id, $user_id, StripeLivemode(), StripeAccountName($account), $status]);
        } catch (PDOException $e) {
            $stmt = $pdo->prepare('SELECT 1 FROM nsx_meetup_stripe_accounts WHERE STRIPE_Account_ID = ? AND NSX_User_ID = ?');
            $stmt->execute([$account_id, $user_id]);
            if (!$stmt->fetchColumn()) {  // not just the other half of a double click
                error_log('ConnectStripeAccount could not save '.$account_id.': '.$e->getMessage());
                EventAdminRespond('Fail', ['The account could not be saved. Please try again.']);
            }
        }
        if ($status === 'refused') {
            error_log('ConnectStripeAccount: '.$account_id.' does not have the settings asked for: '.json_encode($account['controller'] ?? null));
            EventAdminRespond('Fail', ['Stripe set this account up in a way NSX Meetup can\'t use, so it wasn\'t connected. Please let the site\'s owner know.']);
        }
    }
    SetEventStripeAccount($pdo, $event, $user, $account_id);
    StripeSignUpLink($event, $user, $account_id);
}

/* ************************************************************************ */
/* Function:    ContinueStripeSignUp                                        */
/* Description: Sends the admin who connected the event's account back to   */
/*              Stripe to finish it.                                        */
/* Returns:     JSON ['Pass', {url}] or ['Fail', [messages]]                */
/* ************************************************************************ */
function ContinueStripeSignUp() {
    list($pdo, $event, $user) = StripeLoadEvent();
    $row = StripeAccountRow($pdo, $event);
    if (!$row || (int)$row['NSX_User_ID'] !== (int)$user['NSX_User_ID']) {
        EventAdminRespond('Fail', ['Only the admin who connected this account can finish it.']);
    }
    StripeSignUpLink($event, $user, $row['STRIPE_Account_ID']);
}

/* ************************************************************************ */
/* Function:    UseStripeAccount                                            */
/* Description: Connects the event to an account the logged-in admin        */
/*              connected before (for another event).                       */
/* Returns:     JSON ['Pass', {}] or ['Fail', [messages]]                   */
/* ************************************************************************ */
function UseStripeAccount() {
    list($pdo, $event, $user) = StripeLoadEvent();
    if (StripeAccountRow($pdo, $event)) {
        EventAdminRespond('Fail', ['This event already has a Stripe account connected. Reload the page to see it.']);
    }
    $account_id = is_string($_POST['stripe_account'] ?? null) ? $_POST['stripe_account'] : '';
    $stmt = $pdo->prepare('SELECT STRIPE_Account_ID FROM nsx_meetup_stripe_accounts WHERE STRIPE_Account_ID = ? AND NSX_User_ID = ? AND STRIPE_Livemode = ? AND STRIPE_Status <> \'refused\'');
    $stmt->execute([$account_id, (int)$user['NSX_User_ID'], StripeLivemode()]);
    if (!$stmt->fetchColumn()) {
        EventAdminRespond('Fail', ['That Stripe account could not be found. Reload the page and try again.']);
    }
    SetEventStripeAccount($pdo, $event, $user, $account_id);
    EventAdminRespond('Pass', new stdClass());
}

/* ************************************************************************ */
/* Function:    DisconnectStripeAccount                                     */
/* Description: Stops the event from using its Stripe account. The account  */
/*              stays the admin's, and can be used again.                   */
/* Returns:     JSON ['Pass', {}] or ['Fail', [messages]]                   */
/* ************************************************************************ */
function DisconnectStripeAccount() {
    list($pdo, $event, $user) = StripeLoadEvent();
    $pdo->prepare('UPDATE nsx_meetup_events SET EVENT_Stripe_Account = NULL WHERE EVENT_ID = ?')->execute([(int)$event['EVENT_ID']]);
    error_log('Stripe: event '.(int)$event['EVENT_ID'].' disconnected from '.($event['EVENT_Stripe_Account'] ?: 'nothing').' (user '.(int)$user['NSX_User_ID'].')');
    EventAdminRespond('Pass', new stdClass());
}

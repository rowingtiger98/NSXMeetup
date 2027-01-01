<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  STRIPE ACCOUNTS (STRIPE CONNECT)                           */
/*                                                             */
/*  Card payments go to the event admin's own Stripe account,  */
/*  which they connect in Payment Options                      */
/*  (STRIPEManagement.php). They sign up and enter their bank  */
/*  details on Stripe's site; only the account's ID is kept    */
/*  here (nsx_meetup_stripe_accounts), never a key.            */
/*                                                             */
/*  The site has one secret key of its own: STRIPE_SECRET_KEY  */
/*  in config.php, or the STRPSECKEY environment variable.     */
/*  A test key (sk_test_) and a live key (sk_live_) each have  */
/*  their own accounts, so ones connected with a test key have */
/*  to be connected again when the site goes live.             */
/*                                                             */
/*  Only functions - the pages that use them include this file.*/
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/databaseFunctions.php';

const STRIPE_LIBRARY = __DIR__.'/vendor/autoload.php';  // not in the repo - it's installed on the server

/* What every connected account must have: the admin pays Stripe's fees, Stripe covers a negative
   balance (not NSX Meetup), and the admin has their own full Stripe dashboard. */
const STRIPE_ACCOUNT_SETTINGS = [
    'fees'                   => ['payer' => 'account'],
    'losses'                 => ['payments' => 'stripe'],
    'requirement_collection' => 'stripe',
    'stripe_dashboard'       => ['type' => 'full'],
];

/* ************************************************************************ */
/* Function:    StripeSecretKey                                             */
/* Description: The site's own Stripe secret key, or '' if it isn't set.    */
/* ************************************************************************ */
function StripeSecretKey() {
    $key = defined('STRIPE_SECRET_KEY') ? trim((string)STRIPE_SECRET_KEY) : '';
    if ($key === '') {
        $key = trim((string)getenv('STRPSECKEY'));
    }
    return preg_match('/^(sk|rk)_(test|live)_/', $key) ? $key : '';
}

/* Whether the site is using its live key (1) or a test key (0) */
function StripeLivemode() {
    return preg_match('/^(sk|rk)_live_/', StripeSecretKey()) ? 1 : 0;
}

/* ************************************************************************ */
/* Function:    StripeSetupProblem                                          */
/* Description: What still has to be set up on the server before anyone can */
/*              connect an account.                                         */
/* Returns:     string, or '' when it's all there                           */
/* ************************************************************************ */
function StripeSetupProblem(PDO $pdo, array $event) {
    if (!is_file(STRIPE_LIBRARY)) {
        return 'the Stripe library is missing from the server (vendor/autoload.php)';
    }
    if (StripeSecretKey() === '') {
        return 'the site\'s Stripe key hasn\'t been added to config.php (STRIPE_SECRET_KEY)';
    }
    try {
        $pdo->query('SELECT 1 FROM nsx_meetup_stripe_accounts LIMIT 1')->closeCursor();
    } catch (PDOException $e) {
        return 'its database table is missing (migrations/2026-12-31_stripe_connect.sql)';
    }
    return array_key_exists('EVENT_Stripe_Account', $event) ? '' : 'its database column is missing (migrations/2026-12-31_stripe_connect.sql)';
}

/* ************************************************************************ */
/* Function:    StripeSiteClient                                            */
/* Description: Stripe's library, ready to use with the site's key. Gives   */
/*              up after a few seconds, so a page never hangs on Stripe.    */
/* Returns:     \Stripe\StripeClient                                        */
/* ************************************************************************ */
function StripeSiteClient() {
    require_once STRIPE_LIBRARY;
    $curl = new \Stripe\HttpClient\CurlClient();
    $curl->setConnectTimeout(5);
    $curl->setTimeout(15);
    \Stripe\ApiRequestor::setHttpClient($curl);
    return new \Stripe\StripeClient(['api_key' => StripeSecretKey()]);
}

/* ************************************************************************ */
/* Function:    StripeAccountStatus                                         */
/* Description: Where an account stands, from what Stripe says about it:    */
/*              'ready'   - can take card payments                          */
/*              'started' - the admin hasn't finished signing up            */
/*              'needs'   - Stripe needs something more from the admin      */
/*              'review'  - Stripe is checking what they entered            */
/*              'refused' - not set up as STRIPE_ACCOUNT_SETTINGS says, or  */
/*                          turned down by Stripe                           */
/* Inputs:      $account - from Stripe, as an array.                        */
/* ************************************************************************ */
function StripeAccountStatus(array $account) {
    $controller = $account['controller'] ?? [];
    foreach (STRIPE_ACCOUNT_SETTINGS as $setting => $wanted) {
        $has = $controller[$setting] ?? null;
        if (is_array($wanted) ? (!is_array($has) || array_diff_assoc($wanted, $has)) : $has !== $wanted) {
            return 'refused';
        }
    }
    $requirements = $account['requirements'] ?? [];
    $disabled = (string)($requirements['disabled_reason'] ?? '');
    if (strpos($disabled, 'rejected') === 0) {
        return 'refused';
    }
    if (!empty($account['charges_enabled']) && ($account['capabilities']['card_payments'] ?? '') === 'active') {
        return 'ready';
    }
    if (empty($account['details_submitted'])) {
        return 'started';
    }
    return !empty($requirements['currently_due']) || !empty($requirements['past_due']) ? 'needs' : 'review';
}

/* A name for the account that the admin will recognize */
function StripeAccountName(array $account) {
    foreach ([$account['business_profile']['name'] ?? '', $account['settings']['dashboard']['display_name'] ?? '', $account['email'] ?? ''] as $name) {
        if (trim((string)$name) !== '') {
            return mb_substr(trim((string)$name), 0, 255);
        }
    }
    return '';
}

/* ************************************************************************ */
/* Function:    StripeAccountRow                                            */
/* Description: The event's connected account, if it was connected with the */
/*              kind of key (test or live) the site is using now.           */
/* Returns:     array - its nsx_meetup_stripe_accounts row, or null         */
/* ************************************************************************ */
function StripeAccountRow(PDO $pdo, array $event) {
    if (empty($event['EVENT_Stripe_Account'])) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_stripe_accounts WHERE STRIPE_Account_ID = ? AND STRIPE_Livemode = ?');
    $stmt->execute([$event['EVENT_Stripe_Account'], StripeLivemode()]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* ************************************************************************ */
/* Function:    RefreshStripeAccount                                        */
/* Description: Asks Stripe where an account stands, and saves the answer.  */
/*              If Stripe can't be reached, the last answer is kept.        */
/* Returns:     array - the row, with 'checked' => whether Stripe answered  */
/* ************************************************************************ */
function RefreshStripeAccount(PDO $pdo, array $row) {
    try {
        $account = StripeSiteClient()->accounts->retrieve($row['STRIPE_Account_ID'])->toArray();
        $status = StripeAccountStatus($account);
        $name = StripeAccountName($account);
    } catch (\Stripe\Exception\RateLimitException $e) {  // a kind of InvalidRequestException, but says nothing about the account
        error_log('RefreshStripeAccount: '.$row['STRIPE_Account_ID'].': '.$e->getMessage());
        return $row + ['checked' => false];
    } catch (\Stripe\Exception\PermissionException | \Stripe\Exception\InvalidRequestException $e) {
        error_log('RefreshStripeAccount: '.$row['STRIPE_Account_ID'].': '.$e->getMessage());
        $status = 'refused';  // closed, or no longer connected to NSX Meetup
        $name = (string)$row['STRIPE_Name'];
    } catch (\Stripe\Exception\ApiErrorException $e) {
        error_log('RefreshStripeAccount: '.$row['STRIPE_Account_ID'].': '.$e->getMessage());
        return $row + ['checked' => false];
    }
    $pdo->prepare('UPDATE nsx_meetup_stripe_accounts SET STRIPE_Status = ?, STRIPE_Name = ?, STRIPE_Checked = CURRENT_TIMESTAMP WHERE STRIPE_Account_ID = ?')
        ->execute([$status, $name, $row['STRIPE_Account_ID']]);
    return ['STRIPE_Status' => $status, 'STRIPE_Name' => $name, 'checked' => true] + $row;
}

/* ************************************************************************ */
/* Function:    RenderStripeConnect                                         */
/* Description: The Stripe drawer in Payment Options: the event's connected */
/*              account and where it stands, or the ways to connect one.    */
/*              Only the admin who connected an account can carry on its    */
/*              sign-up, since Stripe shows what they've entered so far.    */
/* Inputs:      $user_id - the logged-in admin's NSX_User_ID.               */
/* Returns:     HTML                                                        */
/* ************************************************************************ */
function RenderStripeConnect(PDO $pdo, array $event, $user_id) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE); };
    $problem = StripeSetupProblem($pdo, $event);
    if ($problem !== '') {
        return '<p>Card payments aren\'t set up on this site yet: '.$h($problem).'.</p>';
    }
    $output_html = StripeLivemode() ? '' : '<p class="stripe_test_mode"><strong>Test mode.</strong> The site is using a Stripe test key, so no real money moves.</p>';

    $row = StripeAccountRow($pdo, $event);
    if ($row) {
        $row = RefreshStripeAccount($pdo, $row);
        $mine = ((int)$row['NSX_User_ID'] === (int)$user_id);
        list($label, $class, $text) = [
            'ready'   => ['Ready', 'status_paid', 'Card payments for this event go straight to this account. To refund one, use your Stripe dashboard - a full refund marks the registration not paid here.'],
            'started' => ['Not finished', 'status_awaiting', 'The Stripe sign-up hasn\'t been finished.'],
            'needs'   => ['Needs more information', 'status_no_method', 'Stripe needs something more before this account can take payments.'],
            'review'  => ['Being checked', 'status_awaiting', 'Stripe is checking the details that were entered. This is often quick, but can take a few days.'],
            'refused' => ['Can\'t be used', 'status_no_method', 'This account can\'t take payments for NSX Meetup. Disconnect it and connect another, or contact Stripe about it.'],
        ][$row['STRIPE_Status']] ?? ['Unknown', 'status_no_method', ''];
        $output_html .= '<p><strong>'.$h($row['STRIPE_Name'] !== null && $row['STRIPE_Name'] !== '' ? $row['STRIPE_Name'] : 'Stripe account').'</strong> '
                       .'<span class="registrant_status '.$class.'" id="stripe_account_status" status="'.$h($row['STRIPE_Status']).'">'.$h($label).'</span></p>';
        $output_html .= '<p>'.$h($text).(!$row['checked'] ? ' (Stripe couldn\'t be reached just now, so this may be out of date.)' : '').'</p>';
        if (in_array($row['STRIPE_Status'], ['started', 'needs'], true)) {
            $output_html .= $mine
                ? '<p><button type="button" class="primary small stripe_connect_button" stripe_method="ContinueStripeSignUp">Continue on Stripe</button></p>'
                : '<p>The admin who connected it needs to log in here and finish it.</p>';
        }
        $output_html .= '<p>'.($row['STRIPE_Status'] === 'ready' ? '<a href="https://dashboard.stripe.com/" target="_blank" rel="noopener" class="button small">Open Stripe</a> ' : '')
                       .'<button type="button" class="small stripe_disconnect_button">Disconnect</button></p>';
        $output_html .= '<p class="payment_method_field_help">Disconnecting only stops this event from using the account. The Stripe account itself isn\'t closed.</p>';
    } else {
        if (!empty($event['EVENT_Stripe_Account'])) {
            $output_html .= '<p>The account connected before was for '.(StripeLivemode() ? 'testing' : 'real payments').', so it needs to be connected again.</p>';
        }
        $output_html .= '<p>Connect a Stripe account to take card payments. The money goes straight to that account - NSX Meetup never holds it and takes no cut. Stripe takes its own fee from each payment.</p>';
        $stmt = $pdo->prepare('SELECT STRIPE_Account_ID, STRIPE_Name, STRIPE_Status FROM nsx_meetup_stripe_accounts WHERE NSX_User_ID = ? AND STRIPE_Livemode = ? AND STRIPE_Status <> \'refused\' ORDER BY STRIPE_Created, STRIPE_Account_ID');
        $stmt->execute([(int)$user_id, StripeLivemode()]);
        $unfinished = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $own) {
            $unfinished = $unfinished || $own['STRIPE_Status'] === 'started';
            $name = ((string)$own['STRIPE_Name'] !== '') ? $own['STRIPE_Name'] : 'your Stripe account';
            $output_html .= '<p><button type="button" class="primary small stripe_connect_button" stripe_method="UseStripeAccount" stripe_account="'.$h($own['STRIPE_Account_ID']).'">Use '.$h($name).($own['STRIPE_Status'] === 'started' ? ' (not finished)' : '').'</button></p>';
        }
        if (!$unfinished) {
            $output_html .= '<p><button type="button" class="primary small stripe_connect_button" stripe_method="ConnectStripeAccount">Connect with Stripe</button></p>';
        }
        $output_html .= '<p class="payment_method_field_help">You\'ll go to Stripe\'s site to sign up, and enter your bank and identity details there. NSX Meetup never sees them. '
                       .'It takes about 10 minutes. If you\'ve been logged out of NSX Meetup when you come back, log in and open Payment Options again.</p>';
    }
    require_once __DIR__ . '/stripePayments.php';
    $problem = StripePaymentsProblem($pdo, $event);
    if ($problem !== '') {
        $output_html .= '<p><strong>Card payments aren\'t on the checkout page yet:</strong> '.$h($problem).'.</p>';
    }
    return $output_html.'<div id="stripe_messages" role="status"></div>';
}

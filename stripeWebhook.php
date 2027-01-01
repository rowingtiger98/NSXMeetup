<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  STRIPE WEBHOOK                                             */
/*                                                             */
/*  Stripe calls this page when something happens on an        */
/*  admin's connected account. Set up in the site's own Stripe */
/*  dashboard, with events from "Connected accounts":          */
/*    checkout.session.completed, checkout.session.expired,    */
/*    checkout.session.async_payment_succeeded,                */
/*    charge.refunded, account.updated                         */
/*  Its signing secret goes in config.php                      */
/*  (STRIPE_WEBHOOK_SECRET); anything not signed with it is    */
/*  refused. Stripe tries again later unless the answer is     */
/*  200, and may send the same thing twice.                    */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/SessionBootstrap.php';  // config.php, AbsoluteSiteURL()
require_once __DIR__ . '/stripePayments.php';

function StripeWebhookAnswer($code, $text) {
    http_response_code($code);
    header('Content-Type: text/plain');
    echo $text;
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    StripeWebhookAnswer(405, 'This page is only for Stripe.');
}
if (!is_file(STRIPE_LIBRARY) || StripeWebhookSecret() === '') {
    error_log('stripeWebhook: STRIPE_WEBHOOK_SECRET or the Stripe library is missing');
    StripeWebhookAnswer(503, 'Not set up.');
}
require_once STRIPE_LIBRARY;
try {
    $stripe_event = \Stripe\Webhook::constructEvent((string)file_get_contents('php://input'), (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), StripeWebhookSecret())->toArray();
} catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
    error_log('stripeWebhook refused a message: '.$e->getMessage());
    StripeWebhookAnswer(400, 'Not signed by Stripe.');
}

$account_id = (string)($stripe_event['account'] ?? '');
$object = $stripe_event['data']['object'] ?? [];
if ($account_id === '' || (int)!empty($stripe_event['livemode']) !== StripeLivemode()) {
    StripeWebhookAnswer(200, 'Ignored.');  // not a connected account's, or test news on the live site
}

try {
    $pdo = Create_SQL_PHP_DataObject(DB_NAME);
    switch ($stripe_event['type'] ?? '') {
        case 'checkout.session.completed':
        case 'checkout.session.async_payment_succeeded':
            $payment = StripePaymentRow($pdo, 'STRIPE_Session_ID', $object['id'] ?? '', $account_id);
            if ($payment && ($object['payment_status'] ?? '') === 'paid') {
                RecordStripePayment($pdo, $payment, $object);
            }
            break;
        case 'checkout.session.expired':
            $payment = StripePaymentRow($pdo, 'STRIPE_Session_ID', $object['id'] ?? '', $account_id);
            if ($payment) {
                ExpireStripePayment($pdo, $payment);
            }
            break;
        case 'charge.refunded':
            RecordStripeRefund($pdo, $object, $account_id);
            break;
        case 'account.updated':
            $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_stripe_accounts WHERE STRIPE_Account_ID = ? AND STRIPE_Livemode = ?');
            $stmt->execute([$account_id, StripeLivemode()]);
            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                RefreshStripeAccount($pdo, $row);  // asks, since these can arrive out of order
            }
            break;
    }
} catch (Throwable $e) {
    error_log('stripeWebhook: '.($stripe_event['type'] ?? '').' '.($stripe_event['id'] ?? '').' failed: '.$e->getMessage());
    StripeWebhookAnswer(500, 'Please try again.');
}
StripeWebhookAnswer(200, 'OK');

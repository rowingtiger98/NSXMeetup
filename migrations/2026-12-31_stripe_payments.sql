-- -------------------------------------------------------------------------------------
-- Stripe card payments: one row for each payment page opened from the checkout page
--
-- Run after 2026-12-31_stripe_connect.sql. Can be re-run safely. No card details are
-- kept, only Stripe's ids and what the payment was for.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS nsx_meetup_stripe_payments (
  PAYMENT_ID             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  EVENT_ID               INT NOT NULL,
  STRIPE_Session_ID      VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  STRIPE_Account_ID      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  STRIPE_Payment_Intent  VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  PAYMENT_Livemode       TINYINT(1) NOT NULL DEFAULT 0,
  PAYMENT_Participants   TEXT NOT NULL,
  PAYMENT_Items          TEXT NOT NULL,
  PAYMENT_Cents          INT UNSIGNED NOT NULL,
  PAYMENT_Refunded_Cents INT UNSIGNED NOT NULL DEFAULT 0,
  PAYMENT_Status         VARCHAR(16) NOT NULL DEFAULT 'open',
  PAYMENT_Expires        INT UNSIGNED NOT NULL,
  PAYMENT_Created        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PAYMENT_Paid           DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (PAYMENT_ID),
  UNIQUE KEY idx_payment_session (STRIPE_Session_ID),
  KEY idx_payment_event (EVENT_ID),
  KEY idx_payment_intent (STRIPE_Payment_Intent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

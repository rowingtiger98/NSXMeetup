-- -------------------------------------------------------------------------------------
-- Stripe Connect: event admins' own Stripe accounts
--
-- Card payments go straight to the Stripe account an event's admin connects in Payment
-- Options. Only the account's ID is kept here - never a key, and it can't be used
-- without the site's own key (config.php).
--
-- Run both statements once. The first can be re-run safely; running the second again
-- does no harm - it stops with "Duplicate column name".
-- -------------------------------------------------------------------------------------

-- 1. The connected accounts, and who connected each one. The status columns are what
--    Stripe last said about it.
CREATE TABLE IF NOT EXISTS nsx_meetup_stripe_accounts (
  STRIPE_Account_ID     VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  NSX_User_ID           INT NOT NULL,
  STRIPE_Livemode       TINYINT(1) NOT NULL DEFAULT 0,
  STRIPE_Name           VARCHAR(255) NULL DEFAULT NULL,
  STRIPE_Status         VARCHAR(16) NOT NULL DEFAULT 'started',
  STRIPE_Checked        DATETIME NULL DEFAULT NULL,
  STRIPE_Created        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (STRIPE_Account_ID),
  KEY idx_stripe_user (NSX_User_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. The account each event's card payments go to.
ALTER TABLE nsx_meetup_events
  ADD COLUMN EVENT_Stripe_Account VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL;

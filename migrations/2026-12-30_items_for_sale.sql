-- -------------------------------------------------------------------------------------
-- Add-On Items (ITEMManagement.php)
--
-- Things an event sells during registration (shirts, experiences, ...). These are
-- separate from the registration form questions (nsx_meetup_event_questions), which
-- every registrant answers.
--
-- Run all three statements once. They only create new tables, and can be re-run safely.
-- Prices are in cents, as Participant_Balance_Due is.
-- -------------------------------------------------------------------------------------

-- 1. The items. ITEM_Images is a JSON list of up to 3 site-relative paths, main picture
--    first. A NULL quantity, maximum or date means no limit.
CREATE TABLE IF NOT EXISTS nsx_meetup_addon_items (
  ITEM_ID                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  EVENT_ID                  INT NOT NULL,
  ITEM_Active               TINYINT(1) NOT NULL DEFAULT 1,
  ITEM_Order_Number         INT NOT NULL DEFAULT 0,
  ITEM_Name                 VARCHAR(100) NOT NULL,
  ITEM_Description          TEXT NULL,
  ITEM_Price_Cents          INT UNSIGNED NOT NULL DEFAULT 0,
  ITEM_Images               TEXT NULL,
  ITEM_Quantity_Available   INT UNSIGNED NULL DEFAULT NULL,
  ITEM_Max_Per_Registration INT UNSIGNED NULL DEFAULT NULL,
  ITEM_Last_Order_Date      DATE NULL DEFAULT NULL,
  PRIMARY KEY (ITEM_ID),
  KEY idx_item_event (EVENT_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. The questions a buyer answers about an item (size, color, name to print, ...).
--    OPTION_Type is SELECT, RADIO, CHECKBOX, CHECKBOXES, TEXT or TEXTAREA.
--    OPTION_Choices is a JSON list of {"key", "text", "cents"} for the types with choices;
--    cents is added to the item's price. OPTION_Price_Cents is what ticking a CHECKBOX adds.
CREATE TABLE IF NOT EXISTS nsx_meetup_addon_item_options (
  OPTION_ID           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ITEM_ID             INT UNSIGNED NOT NULL,
  OPTION_Order_Number INT NOT NULL DEFAULT 0,
  OPTION_Type         VARCHAR(16) NOT NULL,
  OPTION_Label        VARCHAR(100) NOT NULL,
  OPTION_Required     TINYINT(1) NOT NULL DEFAULT 0,
  OPTION_Choices      TEXT NULL,
  OPTION_Price_Cents  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (OPTION_ID),
  KEY idx_option_item (ITEM_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. What was ordered: one row per line of an order, belonging to the registration's
--    driver. The name, price and answers are copied from the item when it's ordered, so
--    changing the item later doesn't change past orders. Filled in once the registration
--    form's shop is built; until then it stays empty.
CREATE TABLE IF NOT EXISTS nsx_meetup_addon_item_orders (
  ORDER_ID               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  EVENT_ID               INT NOT NULL,
  Participant_ID         INT NOT NULL,
  ITEM_ID                INT UNSIGNED NOT NULL,
  ORDER_Item_Name        VARCHAR(100) NOT NULL,
  ORDER_Quantity         INT UNSIGNED NOT NULL DEFAULT 1,
  ORDER_Unit_Price_Cents INT UNSIGNED NOT NULL DEFAULT 0,
  ORDER_Answers          TEXT NULL,
  ORDER_Paid             TINYINT(1) NOT NULL DEFAULT 0,
  ORDER_Payment_Method   VARCHAR(32) NULL DEFAULT NULL,
  ORDER_Picked_Up        TINYINT(1) NOT NULL DEFAULT 0,
  ORDER_Created          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ORDER_ID),
  KEY idx_order_event (EVENT_ID),
  KEY idx_order_participant (Participant_ID),
  KEY idx_order_item (ITEM_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

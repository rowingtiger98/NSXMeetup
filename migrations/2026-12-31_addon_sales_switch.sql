-- -------------------------------------------------------------------------------------
-- Add-On Sales on / off switch (Event Settings)
--
-- EVENT_Enable_Addon_Sales is whether an event's registration form offers its Add-On
-- Items. It starts off for every event. Until the column exists, the switch isn't shown
-- in Event Settings and no event sells items.
--
-- Run once. (Running it again does no harm - it stops with "Duplicate column name".)
-- -------------------------------------------------------------------------------------
ALTER TABLE nsx_meetup_events
  ADD COLUMN EVENT_Enable_Addon_Sales TINYINT(1) NOT NULL DEFAULT 0;

-- -------------------------------------------------------------------------------------
-- Keeps the two people on a registration together
--
-- Participant_Registered_With holds, on the second person of a registration (a passenger,
-- child or second driver), the Participant_ID of the person who registered them. The
-- registrant list sorts each second person straight after their driver, and My Account
-- groups them by it. A passenger an admin adds later (AddPassenger.php) gets a new,
-- higher Participant_ID, so this is what keeps them together. New registrations fill it
-- in automatically once the column exists.
--
-- Run step 1 first. Step 3 is optional and can be re-run safely.
-- -------------------------------------------------------------------------------------

-- 1. The column (until it exists the site carries on as before: registration order only)
ALTER TABLE nsx_meetup_participants
  ADD COLUMN Participant_Registered_With INT(6) NULL DEFAULT NULL,
  ADD INDEX idx_participant_registered_with (Participant_Registered_With);


-- 2. PREVIEW: earlier registrations' second people. Each was saved straight after the
--    person who registered them, whose Traveling_With then reads "<name> as a passenger".
SELECT g.Participant_ID, g.Participant_Name, g.Participant_Role, g.Participant_Traveling_With,
       d.Participant_ID AS registered_with_id, d.Participant_Name AS registered_by, d.Participant_Traveling_With AS driver_traveling_with
FROM nsx_meetup_participants g
JOIN nsx_meetup_participants d ON g.Participant_ID = d.Participant_ID + 1
WHERE g.Participant_Registered_With IS NULL
  AND d.Participant_Traveling_With LIKE '% as a passenger'
  AND COALESCE(g.Event_ID, 0) = COALESCE(d.Event_ID, 0)
ORDER BY d.Participant_ID;


-- 3. Link them.
UPDATE nsx_meetup_participants g
JOIN nsx_meetup_participants d ON g.Participant_ID = d.Participant_ID + 1
SET g.Participant_Registered_With = d.Participant_ID
WHERE g.Participant_Registered_With IS NULL
  AND d.Participant_Traveling_With LIKE '% as a passenger'
  AND COALESCE(g.Event_ID, 0) = COALESCE(d.Event_ID, 0);

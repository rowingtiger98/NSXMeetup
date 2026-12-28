<?php
/*-------------------------------------------------------------*/
/*                                                             */
/*  ADD PASSENGER                                              */
/*                                                             */
/*  Find / Edit / Delete Registrations: an event admin adds a  */
/*  passenger (or the event's child option) to a driver who    */
/*  registered alone. The passenger answers the event's        */
/*  questions as they would at registration and is priced on   */
/*  the server (RegistrantApplyEdit). Saving:                  */
/*    - adds the passenger's registration, "Riding with        */
/*      <driver>", linked to the driver                        */
/*      (Participant_Registered_With) so they're listed        */
/*      together, with the driver's wait list status, payment  */
/*      method and managing account;                           */
/*    - sets the driver's Traveling_With to "<passenger> as a  */
/*      passenger" and adds the passenger to the event's       */
/*      participant list;                                      */
/*    - notes it in both people's history, and emails the      */
/*      driver an updated confirmation with the new billing.   */
/*                                                             */
/*  Event admins (or overlords) only; the save must carry the  */
/*  session's CSRF token.                                      */
/*                                                             */
/*-------------------------------------------------------------*/
require_once __DIR__ . '/GENERALFunctions.php';   // BuildConfirmationPage()
require_once __DIR__ . '/registrantEdit.php';     // RegistrantApplyEdit(), the registration type and question widgets

/* As the registration form saves a second person's choices (driver2_container.php). Defined before
   EndpointDispatch() below runs the posted method - a const later in the file doesn't exist yet then. */
const ADD_PASSENGER_SOCIAL = ['nsxprime' => '', 'facebook' => '', 'instagram' => '', 'tiktok' => '', 'twitter' => ''];
const ADD_PASSENGER_SHARED = ['vehicle' => 'yes', 'state' => 'yes', 'email' => 'no', 'facebook' => 'no', 'instagram' => 'no', 'tiktok' => 'no', 'twitter' => 'no', 'nsxprime' => 'no'];

require_once __DIR__ . '/endpointGuard.php';  // EndpointDispatch() - only the methods below, each for the callers it names
const ADD_PASSENGER_METHODS = [
    'RenderAddPassengerButton' => 'event_admin',
    'RenderAddPassenger'       => 'event_admin',
    'SaveAddPassenger'         => 'event_admin',
];
EndpointDispatch(__FILE__, ADD_PASSENGER_METHODS, ['SaveAddPassenger']);

/* ************************************************************************ */
/* Function:    AddPassengerDriver                                          */
/* Description: The posted participant_id if they're one of the event's     */
/*              registrants (on its participant list).                      */
/* Returns:     the driver's row, or ends the request                       */
/* ************************************************************************ */
function AddPassengerDriver(PDO $pdo, array $event) {
    $participant_id = filter_var($_POST['participant_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $listed = array_map('intval', array_filter(array_map('trim', explode(',', (string)$event['EVENT_Participants'])), 'strlen'));
    if ($participant_id === false || !in_array($participant_id, $listed, true)) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }
    $stmt = $pdo->prepare('SELECT * FROM nsx_meetup_participants WHERE Participant_ID = ?');
    $stmt->execute([$participant_id]);
    $driver = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$driver) {
        EventAdminRespond('Fail', ['That registration could not be found. Reload the page and try again.']);
    }
    return $driver;
}

/* ************************************************************************ */
/* Function:    AddPassengerProblem                                         */
/* Description: Why a passenger can't be added to this registrant, or ''.   */
/*              Only someone driving, who doesn't already have a second     */
/*              person (the registration form allows one).                  */
/* Returns:     string                                                      */
/* ************************************************************************ */
function AddPassengerProblem(PDO $pdo, array $driver) {
    if ($driver['Participant_Role'] !== 'driving') {
        return 'Only someone registered as driving can have a passenger added.';
    }
    if (preg_match('/\S as a passenger$/i', trim((string)$driver['Participant_Traveling_With']))) {
        return $driver['Participant_Name'].' already has a second person on their registration ('.trim($driver['Participant_Traveling_With']).').';
    }
    if (ParticipantsHaveColumn($pdo, 'Participant_Registered_With')) {
        $stmt = $pdo->prepare('SELECT Participant_Name FROM nsx_meetup_participants WHERE Participant_Registered_With = ?');
        $stmt->execute([(int)$driver['Participant_ID']]);
        $name = $stmt->fetchColumn();
        if ($name !== false) {
            return $driver['Participant_Name'].' already has a second person on their registration ('.$name.').';
        }
    }
    return '';
}

/* ************************************************************************ */
/* Function:    AddPassengerRoles                                           */
/* Description: What the person being added can be: a passenger, and the    */
/*              event's child option when it has one - as on the            */
/*              registration form (driver2_container.php).                  */
/* Returns:     array - role => label                                       */
/* ************************************************************************ */
function AddPassengerRoles(array $event) {
    $roles = ['riding' => 'Passenger'];
    if (!empty($event['EVENT_Enable_Child_Discount'])) {
        $roles['child'] = trim(strip_tags((string)($event['EVENT_Child_Checkbox_Text'] ?? ''))) ?: 'Child';
    }
    return $roles;
}

/* ************************************************************************ */
/* Function:    RenderAddPassengerButton                                    */
/* Description: The Add Passenger button for the registrant's page, when a  */
/*              passenger can be added to them (nothing otherwise).         */
/* Returns:     JSON ['Pass', HTML]                                         */
/* ************************************************************************ */
function RenderAddPassengerButton() {
    list($pdo, $event) = EventAdminLoadEvent();
    $driver = AddPassengerDriver($pdo, $event);
    if (AddPassengerProblem($pdo, $driver) !== '') {
        EventAdminRespond('Pass', '');
    }
    EventAdminRespond('Pass', '<button class="fit" id="add_passenger_button" event_id="'.(int)$event['EVENT_ID'].'" participant_id="'.(int)$driver['Participant_ID'].'" style="margin-top:1.0em;">Add Passenger</button>');
}

/* ************************************************************************ */
/* Function:    RenderAddPassenger                                          */
/* Description: The Add Passenger form: who they are (passenger, or the     */
/*              event's child option), contact details (with "same address  */
/*              as the driver"), registration type and the event's          */
/*              questions. Saved by SaveAddPassenger.                       */
/* Returns:     JSON ['Pass', HTML] or ['Fail', [messages]]                 */
/* ************************************************************************ */
function RenderAddPassenger() {
    list($pdo, $event) = EventAdminLoadEvent();
    $driver = AddPassengerDriver($pdo, $event);
    $problem = AddPassengerProblem($pdo, $driver);
    if ($problem !== '') {
        EventAdminRespond('Fail', [$problem]);
    }
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
    $label_style = 'text-transform:uppercase;font-size: 1.1em;padding-right: 0.25em;color: #FFCC00;';

    $output_html  = '<h2>Add a Passenger for '.$h($driver['Participant_Name']).'</h2>';
    $output_html .= '<p>The passenger is added to '.$h($driver['Participant_Name']).'\'s registration'
                   .(!empty($driver['Participant_Wait_Listed']) ? ' (on the wait list, like them)' : '')
                   .', and '.$h($driver['Participant_Name']).' is emailed an updated confirmation with the new total.</p>';
    $output_html .= '<form id="add_passenger_form" class="event_settings_form" event_id="'.(int)$event['EVENT_ID'].'" participant_id="'.(int)$driver['Participant_ID'].'" onsubmit="return false;">';

    /* Passenger or child */
    $output_html .= '<div class="row gtr-25 gtr-uniform"><div class="col-12">';
    $first = true;
    foreach (AddPassengerRoles($event) as $role => $label) {
        $output_html .= '<input type="radio" id="add_passenger_role_'.$role.'" name="add_passenger_role" value="'.$role.'"'.($first ? ' checked' : '').'>';
        $output_html .= '<label for="add_passenger_role_'.$role.'">'.$h($label).'</label> ';
        $first = false;
    }
    $output_html .= '</div></div>';

    /* Contact details */
    $output_html .= '<div class="row gtr-25 gtr-uniform">';
    foreach (['name' => ['Name', 'col-4', ''], 'email' => ['Email Address', 'col-4', 'Blank uses '.$driver['Participant_Email']], 'cell' => ['Cell Phone Number', 'col-4', '']] as $key => list($label, $width, $placeholder)) {
        $output_html .= '<div class="'.$width.' col-12-xsmall"><label for="add_passenger_'.$key.'" style="margin:0 0 0.25em 0;"><span style="'.$label_style.'">'.$label.'</span>'.($key === 'name' ? ' *' : '').'</label>';
        $output_html .= '<input type="text" id="add_passenger_'.$key.'" class="add_passenger_field" key="'.$key.'" value="" placeholder="'.$h($placeholder).'" /></div>';
    }
    $output_html .= '<div class="col-12"><input type="checkbox" id="add_passenger_same_address" street="'.$h($driver['Participant_Address']).'" city="'.$h($driver['Participant_City']).'" state="'.$h($driver['Participant_State']).'" zip="'.$h($driver['Participant_Zip']).'">';
    $output_html .= '<label for="add_passenger_same_address">Same address as '.$h($driver['Participant_Name']).'</label></div>';
    foreach (['street' => ['Street Address', 'col-5'], 'city' => ['City', 'col-3']] as $key => list($label, $width)) {
        $output_html .= '<div class="'.$width.' col-12-xsmall"><label for="add_passenger_'.$key.'" style="margin:0 0 0.25em 0;"><span style="'.$label_style.'">'.$label.'</span></label>';
        $output_html .= '<input type="text" id="add_passenger_'.$key.'" class="add_passenger_field add_passenger_address" key="'.$key.'" value="" /></div>';
    }
    $output_html .= '<div class="col-2 col-12-xsmall"><label for="add_passenger_state" style="margin:0 0 0.25em 0;"><span style="'.$label_style.'">State</span></label>';
    $output_html .= '<select id="add_passenger_state" class="add_passenger_field add_passenger_address" key="state"><option value="" selected>None</option>';
    foreach (['State' => US_STATES, 'Province' => CA_PROVINCES] as $group => $codes) {
        $output_html .= '<optgroup label="'.$group.'">';
        foreach ($codes as $code) {
            $output_html .= '<option value="'.$code.'">'.$code.'</option>';
        }
        $output_html .= '</optgroup>';
    }
    $output_html .= '</select></div>';
    $output_html .= '<div class="col-2 col-12-xsmall"><label for="add_passenger_zip" style="margin:0 0 0.25em 0;"><span style="'.$label_style.'">Zip</span></label>';
    $output_html .= '<input type="text" id="add_passenger_zip" class="add_passenger_field add_passenger_address" key="zip" value="" /></div>';
    $output_html .= '</div>';

    /* Registration type (when the event collects payments) and the event's questions, as for an edit */
    $output_html .= RenderEditRegistrationType((int)$event['EVENT_ID'], ['Participant_Registration_Type' => '', 'Participant_Balance_Due' => 0], false,
                                               'The passenger\'s balance is the registration type\'s cost plus the checked pre-pay options below. It\'s added to '
                                               .$driver['Participant_Name'].'\'s registration as unpaid.');
    $output_html .= RenderParticipantQuestionsAndAnswers((int)$event['EVENT_ID'], []);

    $output_html .= '<div id="edit_participant_messages"></div>';
    $output_html .= '<div class="row gtr-25" style="margin-top:1em;">';
    $output_html .= '<div class="col-6 col-12-small"><a href="#" id="save_add_passenger_button" class="button primary fit">Add Passenger</a></div>';
    $output_html .= '<div class="col-6 col-12-small"><a href="#" id="cancel_add_passenger_button" class="button fit">Cancel</a></div>';
    $output_html .= '</div>';
    $output_html .= '</form>';
    EventAdminRespond('Pass', $output_html);
}

/* ************************************************************************ */
/* Function:    SaveAddPassenger                                            */
/* Description: Adds the passenger to the driver's registration - see the   */
/*              top of this file for everything it does.                    */
/* Returns:     JSON ['Pass', [messages]] or ['Fail', [messages]]           */
/* ************************************************************************ */
function SaveAddPassenger() {
    list($pdo, $event) = EventAdminLoadEvent();
    $driver = AddPassengerDriver($pdo, $event);
    $problem = AddPassengerProblem($pdo, $driver);
    if ($problem !== '') {
        EventAdminRespond('Fail', [$problem]);
    }

    $roles = AddPassengerRoles($event);
    $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
    if (!isset($roles[$role])) {
        EventAdminRespond('Fail', ['Choose who is being added.']);
    }
    $input = $_POST;
    if (trim((string)($input['email'] ?? '')) === '') {
        $input['email'] = $driver['Participant_Email'];  // often the same household
    }

    /* Checked and priced like any edit - starting from an empty registration for this role */
    $blank = ['Participant_Role' => $role, 'Participant_Events_Attending' => '{}', 'Participant_Balance_Due' => 0, 'Participant_Registration_Type' => null,
              'Participant_Car_Info' => '', 'Participant_Name' => '', 'Participant_Email' => '', 'Participant_Cell' => '', 'Participant_Address' => '',
              'Participant_City' => '', 'Participant_State' => '', 'Participant_Zip' => ''];
    $edit = RegistrantApplyEdit($pdo, $event, $blank, $input, true);
    $errors = $edit['errors'];
    if (!empty($event['EVENT_Collect_Payments']) && trim((string)($input['registration_type'] ?? '')) === '') {
        $errors[] = 'Choose the passenger\'s registration type.';
    }
    $values = $edit['values'];
    if (!$errors) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM nsx_meetup_participants WHERE Event_ID = ? AND Participant_Name = ? AND Participant_Email = ?');
        $stmt->execute([(int)$event['EVENT_ID'], $values['Participant_Name'], $values['Participant_Email']]);
        if ($stmt->fetchColumn() > 0) {
            $errors[] = $values['Participant_Name'].' is already registered for this event with '.$values['Participant_Email'].'.';
        }
    }
    if ($errors) {
        EventAdminRespond('Fail', $errors);
    }

    $balance = (int)($values['Participant_Balance_Due'] ?? 0);
    $columns = [
        'Event_ID'                        => (int)$event['EVENT_ID'],
        'Participant_Name'                => $values['Participant_Name'],
        'Participant_Display_Name'        => $values['Participant_Name'],  // the registration form's default (Full Name)
        'Participant_Confirmation_Number' => random_int(1000, 9999),
        'Participant_Address'             => $values['Participant_Address'],
        'Participant_City'                => $values['Participant_City'],
        'Participant_State'               => $values['Participant_State'],
        'Participant_Zip'                 => $values['Participant_Zip'],
        'Participant_Email'               => $values['Participant_Email'],
        'Participant_Cell'                => $values['Participant_Cell'],
        'Participant_Is_NSX'              => 0,
        'Participant_Role'                => $role,
        'Participant_Events_Attending'    => $values['Participant_Events_Attending'],
        'Participant_Car_Info'            => '{}',
        'Participant_Traveling_With'      => 'Riding with '.$driver['Participant_Name'],
        'Participant_Display_Attending'   => 1,
        'Participant_Car_Image'           => 'passenger.png',
        'Participant_Shared_Information'  => json_encode(ADD_PASSENGER_SHARED),
        'Participant_Social_Information'  => json_encode(ADD_PASSENGER_SOCIAL),
        'Participant_Balance_Due'         => $balance,
        'Participant_Wait_Listed'         => !empty($driver['Participant_Wait_Listed']) ? 1 : 0,
        'Participant_Registration_Type'   => $values['Participant_Registration_Type'],
    ];
    if ((string)($driver['Participant_Payment_Method'] ?? '') !== '') {
        $columns['Participant_Payment_Method'] = $driver['Participant_Payment_Method'];  // they pay the same way as the driver
    }
    if (ParticipantsHaveColumn($pdo, 'Participant_User_ID') && !empty($driver['Participant_User_ID'])) {
        $columns['Participant_User_ID'] = (int)$driver['Participant_User_ID'];  // shows on the driver's My Account
    }
    if (ParticipantsHaveColumn($pdo, 'Participant_Registered_With')) {
        $columns['Participant_Registered_With'] = (int)$driver['Participant_ID'];  // listed right after the driver
    }

    /* Column names come from this function, never from the request. */
    $sql = 'INSERT INTO nsx_meetup_participants (`'.implode('`, `', array_keys($columns)).'`) VALUES (:'.implode(', :', array_keys($columns)).')';
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare($sql);
        foreach ($columns as $column => $value) {
            $stmt->bindValue(':'.$column, $value, $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
        }
        $stmt->execute();
        $passenger_id = (int)$pdo->lastInsertId();

        $pdo->prepare('UPDATE nsx_meetup_participants SET Participant_Traveling_With = ? WHERE Participant_ID = ?')
            ->execute([$values['Participant_Name'].' as a passenger', (int)$driver['Participant_ID']]);

        // The event's participant list - read again inside the transaction so a registration saved meanwhile isn't lost
        $stmt = $pdo->prepare('SELECT EVENT_Participants FROM nsx_meetup_events WHERE EVENT_ID = ? FOR UPDATE');
        $stmt->execute([(int)$event['EVENT_ID']]);
        $listed = array_filter(array_map('trim', explode(',', (string)$stmt->fetchColumn())), 'strlen');
        $listed[] = (string)$passenger_id;
        $pdo->prepare('UPDATE nsx_meetup_events SET EVENT_Participants = ? WHERE EVENT_ID = ?')->execute([implode(',', $listed), (int)$event['EVENT_ID']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('SaveAddPassenger failed for participant '.$driver['Participant_ID'].': '.$e->getMessage());
        EventAdminRespond('Fail', ['The passenger could not be added. Please try again.']);
    }

    $money = function ($cents) { return '$'.number_format((int)$cents / 100, 2); };
    $type_name = '';
    if (!empty($values['Participant_Registration_Type'])) {
        $stmt = $pdo->prepare('SELECT REGTYPE_Name FROM nsx_meetup_registration_types WHERE REGTYPE_ID = ?');
        $stmt->execute([(int)$values['Participant_Registration_Type']]);
        $type_name = (string)$stmt->fetchColumn();
    }
    AppendRegistrantHistory($pdo, (int)$driver['Participant_ID'], 'Passenger added', [
        RegistrantHistoryChange('Traveling With', $driver['Participant_Traveling_With'], $values['Participant_Name'].' as a passenger'),
    ]);
    AppendRegistrantHistory($pdo, $passenger_id, 'Added as '.$driver['Participant_Name'].'\'s '.strtolower($roles[$role]), array_values(array_filter([
        RegistrantHistoryChange('Registration Type', '', $type_name),
        !empty($event['EVENT_Collect_Payments']) ? RegistrantHistoryChange('Balance', '', $money($balance)) : null,
    ])));

    /* The driver's updated confirmation - both people and the billing - shown on screen and emailed */
    BuildConfirmationPage((int)$driver['Participant_ID'], $passenger_id, (int)$event['EVENT_ID'],
                          !empty($event['EVENT_Collect_Payments']) ? 'yes' : 'no', 'yes',
                          !empty($driver['Participant_Wait_Listed']) ? 'yes' : 'no', true, true);

    $messages = [$values['Participant_Name'].' has been added as '.$driver['Participant_Name'].'\'s '.strtolower($roles[$role]).'.'];
    if (!empty($event['EVENT_Collect_Payments'])) {
        $messages[] = $values['Participant_Name'].'\'s balance is '.$money($balance).' (unpaid'.(!empty($columns['Participant_Payment_Method']) ? ', paying the same way as '.$driver['Participant_Name'] : '').').'
                     .(!empty($driver['Participant_Balance_Paid']) ? ' '.$driver['Participant_Name'].' has already paid for themselves.' : '');
    }
    $messages[] = 'An updated confirmation was emailed to '.$driver['Participant_Email'].'.';
    EventAdminRespond('Pass', $messages);
}

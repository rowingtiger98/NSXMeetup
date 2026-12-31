<?php
include('session.php');

$admin_rights =  $login_user_role;

if ($admin_rights == 'NOT SET') {
	$panel_name = 'LOGOUT Panel';
} else if ($admin_rights == 'admin' || $admin_rights == 'overlord') {
  $panel_name = 'Administrative Panel';
} else {
  $panel_name = 'Account Panel';
}

?>
<!DOCTYPE html>
<html>
	<head>
		<title>NSX Meetup Account Information.</title>
		<meta charset="utf-8" />
		<meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no" />
		<meta name="csrf-token" content="<?php echo htmlspecialchars(app_csrf_token(), ENT_QUOTES); ?>" />  <!-- read by assets/js/csrf.js -->
		<meta name="description" content="" />
		<meta name="keywords" content="" />
		<link rel="stylesheet" href="assets/css/main.css" />
		<link rel="stylesheet" href="assets/css/nsxmeetup.css?v=<?php echo filemtime(__DIR__.'/assets/css/nsxmeetup.css'); ?>" />
        <link rel="stylesheet" href="assets/css/admintools.css?v=<?php echo filemtime(__DIR__.'/assets/css/admintools.css'); ?>" />
		<script src='https://www.google.com/recaptcha/api.js'></script>
	</head>
	<body class="is-preload">

	<!-- Header -->
			<header id="header">
				<?php include 'header3.php'; ?>
			</header>
			
			

		<!-- Main -->
			<input type="hidden" id="session_information" info_one="<?php echo $login_userid; ?>" info_two="<?php echo $login_username; ?>" />	
			<input type="hidden" id="csrf_token_field" value="<?php echo htmlspecialchars(app_csrf_token()); ?>" />
			<div id="main" user_role="<?php echo $login_userid; ?>" class="wrapper" style="padding:2rem 0 2rem 0;">
				<section class="wrapper" style="padding:2rem 0 2rem 0;">
					<div id="admin_shell" class="inner">
						<!-- Events You Manage and Overlord Tools: the tools menu, filled in and shown by assets/js/adminmenu.js -->
						<button type="button" id="admin_menu_toggle" class="small" aria-expanded="false" aria-controls="admin_menu"><span class="icon solid fa-bars"></span> Tools</button>
						<div id="admin_menu_shade"></div>
						<nav id="admin_menu" aria-label="Tools"><div id="admin_menu_content"></div></nav>
						<div id="main_content_container"></div>
					</div>
				</section>
			</div>

		<!-- Footer -->
			<section id="footer">

			</section>

		<!-- Scripts -->
			<script src="assets/js/jquery.min.js"></script>
			<script src="assets/js/csrf.js?v=<?php echo filemtime(__DIR__.'/assets/js/csrf.js'); ?>"></script>
			<script src="assets/js/browser.min.js"></script>
			<script src="assets/js/breakpoints.min.js"></script>
			<script src="assets/js/jquery.dropotron.min.js"></script>
			<script src="assets/js/util.js"></script>
			<script src="assets/js/main.js"></script>
			<script src="assets/js/mailer.js"></script>
			<script src="assets/js/register.js"></script>
			<script src="assets/js/account.js?v=<?php echo filemtime(__DIR__.'/assets/js/account.js'); ?>"></script>
			<script src="assets/js/adminmenu.js?v=<?php echo filemtime(__DIR__.'/assets/js/adminmenu.js'); ?>"></script>
            <script src="assets/js/render.js"></script>
			<script src="assets/js/stupidtable.js"></script>
            <script src="assets/js/sponsormanagement.js?v=<?php echo filemtime(__DIR__.'/assets/js/sponsormanagement.js'); ?>"></script>
            <script src="assets/js/imports.js?v=<?php echo filemtime(__DIR__.'/assets/js/imports.js'); ?>"></script>
            <script src="assets/js/database_actions.js"></script>
            <script src="assets/js/backbuttonfunctions.js?v=<?php echo filemtime(__DIR__.'/assets/js/backbuttonfunctions.js'); ?>"></script>
            <script src="assets/js/eventsettings.js?v=<?php echo filemtime(__DIR__.'/assets/js/eventsettings.js'); ?>"></script>
            <script src="assets/js/regtypes.js?v=<?php echo filemtime(__DIR__.'/assets/js/regtypes.js'); ?>"></script>
            <script src="assets/js/experiences.js?v=<?php echo filemtime(__DIR__.'/assets/js/experiences.js'); ?>"></script>
            <script src="assets/js/questions.js?v=<?php echo filemtime(__DIR__.'/assets/js/questions.js'); ?>"></script>
            <script src="assets/js/items.js?v=<?php echo filemtime(__DIR__.'/assets/js/items.js'); ?>"></script>
            <script src="assets/js/orders.js?v=<?php echo filemtime(__DIR__.'/assets/js/orders.js'); ?>"></script>
            <script src="https://cdn.jsdelivr.net/npm/tinymce@6.8.5/tinymce.min.js" referrerpolicy="origin"></script>            

		<script>
		  $( document ).ready(function() {
		    var user_role = $("#main").attr('user_role');

			var elms = document.querySelectorAll('[id*="myaccount_link_"]');
			console.log(elms.length);
				for (i = 0; i < elms.length; i++) {
					elms[i].onclick = HandleMyAccountButtonActionClick;
			}
            
            // Coming back from Stripe's sign-up page opens Payment Options (adminmenu.js)
            if (!OpenStripeReturn()) {
                RenderMyAccountInformation();
            }
            console.log('user role = ' + user_role);
			if (user_role == 'admin') {
			  document.querySelector('[id="find_edit_registration"]').onclick = RenderFindEditRegistration;
            //   document.querySelector('[id="registration_statistics_information"]').onclick = RenderRegistrationStatistics;
			  document.querySelector('[id="display_email_address"]').onclick = RenderEmailList;
			  document.querySelector('[id="edit_news_container_textarea"]').onclick = RenderEditNewsContainer;
			//   document.querySelector('[id="download_labels_csv"]').onclick = Download_Labels_CSV;
			  document.querySelector('[id="download_photonumber_csv"]').onclick = Download_Photo_Number_CSV;
			  document.querySelector('[id="photo_numbers"]').onclick = WorkOnPhotoLables;
              
			}
		  });
		</script>
		

			
			<?php echo app_idle_timer_script(); ?>
	</body>
</html>
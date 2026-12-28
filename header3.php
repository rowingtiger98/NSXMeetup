				<nav>
					<ul class="nav">
						<li><a href="index.php">Home</a></li>
						<li><a href="#" id="myaccount_link_information" class="myaccount_link_active" action="information">Account Information</a></li>
						<li><a href="#" id="myaccount_link_attending" action="attending">Events You've Registered For</a></li>
						<li><a href="#" id="myaccount_link_managing" action="managing">Events You Manage</a></li>
<?php if ($login_user_role === 'overlord') { ?>
						<li><a href="#" id="myaccount_link_overlord" action="overlord">Overlord Tools</a></li>
<?php } ?>
						<li><a href="logout.php">Log Out</a></li>
					</ul>
				</nav>

<?php require_once __DIR__ . '/SessionBootstrap.php'; // for app_url(), app_home_url() ?>
				<nav>
					<ul class="nav">
						<li><a href="<?php echo htmlspecialchars(app_home_url()); ?>">Home</a></li>  <!-- the event's page from an event's pages, otherwise the main site -->
						<li><a id="flipable_link" href="#details">Information</a></li>
						<!-- <li><a href="#photosection">Photos</a></li> -->
                        <!-- <li><a href="pictures.php">Pictures</a></li> -->
					</ul>
				</nav>
				<div id="logo">
					<a href="<?php echo htmlspecialchars(app_url('index.php')); ?>">  <!-- always the main site -->
						<span class="image fit"><img src="<?php echo htmlspecialchars(app_url('assets/images/NSXMeetup-Logo-white.png')); ?>" alt="" /></span>
					</a>
				</div>
				<nav>
					<ul class="nav">
						<!-- <li><a href="pictures.php">Pictures</a></li> -->
						<li><a href="#contact">Contact</a></li>
						<li><a id="login" href="#loginPanel">Log in</a></li>
					</ul>
				</nav>
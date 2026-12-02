<?php
// Public entry point: visitors arriving at the project root land on the public website.
header('Location: public/website.php', true, 302);
exit;

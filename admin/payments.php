<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_staff('bookings');
redirect('bookings.php');

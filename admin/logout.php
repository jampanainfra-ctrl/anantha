<?php
require_once __DIR__ . '/../includes/admin_auth.php';
$staff = require_staff();
$employee = isset($staff['permissions']);
$home = $employee ? 'employee-profile.php' : 'dashboard.php';
if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST')redirect($home);
try{require_referral_csrf();}catch(RuntimeException $e){$_SESSION['flash']=['type'=>'error','message'=>$e->getMessage()];redirect($home);}
session_destroy();
redirect($employee ? 'employee-login.php' : 'login.php');

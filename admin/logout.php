<?php
/**
 * Sweet Choice - Admin Logout
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/lang.php';

logoutUser();
setFlash('info', adminT('Logged out of Admin Portal.', '管理ポータルからログアウトしました。'));
header("Location: login.php");
exit;

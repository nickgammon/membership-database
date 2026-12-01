<?php
/**
 * Front door: straight to the member list, or to the login page.
 */
require_once __DIR__ . '/include/bootstrap.php';

redirect(Auth::isLoggedIn() ? 'members.php' : 'login.php');

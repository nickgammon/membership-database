<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Log out.  POST only, so a stray link or an image tag cannot log somebody out.
 *
 * "This browser" removes just this browser's session; "everywhere" removes
 * them all, which is what you want if a laptop has gone missing.
 */
require_once __DIR__ . '/include/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('members.php');
}

requireCsrf();

if (Auth::isLoggedIn()) {
    if (postStr('everywhere') !== '') {
        Auth::logoutEverywhere();
        redirect('login.php?loggedout=1');
    }
    Auth::logout();
}

redirect('login.php?loggedout=1');

<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Front door: straight to the member list, or to the login page.
 */
require_once __DIR__ . '/include/bootstrap.php';

redirect(Auth::isLoggedIn() ? 'members.php' : 'login.php');

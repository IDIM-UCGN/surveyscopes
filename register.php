<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('register');

// Placeholder: open registration with e-mail verification (decision 10 in
// docs/roles-and-invitations.md) follows in its own pull request.
render('register', ['pageTitle' => tr('register.title'), 'noIndex' => true, 'noFollow' => true]);

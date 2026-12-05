<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

use PW\Auth;

// POST + CSRF : une simple image ou un lien externe ne peut pas déconnecter l'administrateur.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf($_POST['csrf'] ?? null)) {
    Auth::logout();
}
header('Location: login.php');

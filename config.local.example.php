<?php
// Copiez ce fichier en config.local.php (ignoré par Git, interdit d'accès web) puis adaptez.
return [
    // RECOMMANDÉ : dossier de données HORS de public_html (SQLite + clés Ed25519).
    // Exemple cPanel : '/home/VOTRE_COMPTE/protection_data'
    // 'DATA_DIR' => '/home/VOTRE_COMPTE/protection_data',

    // Fuseau utilisé pour les dates saisies et affichées (Mali = UTC+0).
    'TIMEZONE' => 'Africa/Bamako',
];

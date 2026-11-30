<?php

return [
    'auth' => [
        'failed' => "Nom d'utilisateur ou code PIN incorrect.",
        'locked' => 'Ce compte est bloqué. Réessayez dans :minutes minute(s) ou demandez à un responsable de le débloquer.',
        'wrong_current_pin' => 'Votre code PIN actuel est incorrect.',
    ],
    'errors' => [
        'forbidden' => "Vous n'avez pas l'autorisation de faire ceci. Demandez à quelqu'un qui l'a.",
        'session_ended' => 'Votre session est terminée. Veuillez vous reconnecter.',
        'already_setup' => 'La configuration est déjà terminée.',
        'owner_protected' => 'Seul le Propriétaire peut modifier le compte Propriétaire.',
        'self_access_change' => 'Vous ne pouvez pas modifier votre propre rôle, vos autorisations ou votre statut.',
        'cannot_grant_unheld' => 'Vous ne pouvez donner ou retirer que les autorisations que vous avez vous-même : :keys.',
        'role_in_use' => "Ce rôle est encore attribué à des utilisateurs. Changez-les d'abord de rôle.",
        'in_use' => 'Ceci est encore utilisé ailleurs et ne peut pas être supprimé. Désactivez-le plutôt.',
        'reorder_mismatch' => 'La liste a changé pendant la modification. Rechargez et réessayez.',
    ],
    'validation' => [
        'pin_format' => 'Le code PIN doit contenir 4 à 6 chiffres.',
        'pin_weak' => 'Ce code PIN est trop facile à deviner. Évitez les chiffres répétés ou qui se suivent.',
        'printer_address_taken' => 'Une autre imprimante utilise déjà cette adresse et ce port.',
        'fallback_self' => 'Une imprimante ne peut pas être sa propre imprimante de secours.',
        'bulk_too_many' => 'Ajoutez au maximum :max tables à la fois.',
        'tables_exist' => 'Ces tables existent déjà : :names.',
        'logo_unreadable' => 'Cette image est illisible. Utilisez un fichier PNG, JPG ou WebP.',
    ],
];

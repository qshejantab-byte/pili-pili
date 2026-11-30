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
    ],
    'validation' => [
        'pin_format' => 'Le code PIN doit contenir 4 à 6 chiffres.',
        'pin_weak' => 'Ce code PIN est trop facile à deviner. Évitez les chiffres répétés ou qui se suivent.',
    ],
];

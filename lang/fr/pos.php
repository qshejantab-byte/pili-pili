<?php

return [
    'auth' => [
        'failed' => "Nom d'utilisateur ou code PIN incorrect.",
        'locked' => 'Ce compte est bloqué. Réessayez dans :minutes minute(s) ou demandez à un responsable de le débloquer.',
        'wrong_current_pin' => 'Votre code PIN actuel est incorrect.',
    ],
    'errors' => [
        'not_your_table' => 'Cette table est servie par quelqu\'un d\'autre. Demandez à un responsable de vous l\'attribuer.',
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
    'conflict' => [
        'lease_lost' => 'Ce bon a été confié à une autre livraison ou modifié entre-temps.',
        'job_not_retryable' => 'Seuls les bons en échec ou en attente peuvent être relancés, déplacés ou annulés.',
        'already_on_printer' => 'Cette imprimante a déjà ce bon.',
        'duplicate_request' => 'Cette demande a déjà servi pour autre chose. Rechargez et réessayez.',
        'try_again' => 'Un autre appareil a modifié ceci au même moment. Réessayez.',
        'table_inactive' => 'Cette table est désactivée.',
        'order_not_open' => 'Cette commande ne peut plus être modifiée ici. Rechargez-la.',
        'nothing_to_send' => 'Il n\'y a rien de nouveau à envoyer.',
        'line_already_sent' => 'Cet article a déjà été envoyé en cuisine ou au bar. Seule une personne autorisée peut annuler un article envoyé.',
        'line_void' => 'Cet article a déjà été retiré.',
        'order_has_sent_items' => 'Des articles ont déjà été envoyés : cette commande ne peut pas être annulée ici.',
    ],
    'printing' => [
        'printer_off' => 'Cette imprimante est désactivée. Activez-la d\'abord.',
    ],
    'orders' => [
        'item_unavailable' => 'Cet article n\'est pas en vente pour le moment.',
        'no_printer' => 'Rien n\'a été envoyé : aucune imprimante en service pour :departments. Demandez à un responsable de vérifier les imprimantes.',
        'printer_unavailable' => 'L\'imprimante :printer et son imprimante de secours sont désactivées.',
        'not_a_waiter' => 'Cet utilisateur ne peut pas prendre de commandes ni voir des tables attribuées.',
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

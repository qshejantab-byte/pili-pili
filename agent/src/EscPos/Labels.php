<?php

namespace PiliAgent\EscPos;

/** Ticket wording in the venue's ticket language (POS_REBUILD_PLAN.md §5.1). Short and plain. */
final class Labels
{
    private const TEXT = [
        'en' => [
            'table' => 'TABLE', 'order' => 'Order', 'waiter' => 'Waiter', 'sent' => 'Sent', 'send_no' => 'send',
            'copy' => 'COPY', 'retry' => 'RETRY - CHECK FOR A DUPLICATE', 'items' => 'Items',
            'rerouted' => 'PRINTED HERE INSTEAD OF', 'test' => 'TEST PRINT', 'printer' => 'Printer',
            'address' => 'Address', 'paper' => 'Paper', 'chars' => 'Characters per line', 'charset' => 'Character set',
            'fit' => 'The ruler below must fill exactly one line.', 'accents' => 'Accents', 'requested' => 'Requested by',
            'ok' => 'If you can read this, the printer works.',
        ],
        'fr' => [
            'table' => 'TABLE', 'order' => 'Commande', 'waiter' => 'Serveur', 'sent' => 'Envoyé', 'send_no' => 'envoi',
            'copy' => 'COPIE', 'retry' => 'NOUVEL ESSAI - VERIFIEZ LES DOUBLONS', 'items' => 'Articles',
            'rerouted' => 'IMPRIME ICI A LA PLACE DE', 'test' => 'IMPRESSION TEST', 'printer' => 'Imprimante',
            'address' => 'Adresse', 'paper' => 'Papier', 'chars' => 'Caractères par ligne', 'charset' => 'Jeu de caractères',
            'fit' => 'La règle ci-dessous doit remplir exactement une ligne.', 'accents' => 'Accents', 'requested' => 'Demandé par',
            'ok' => "Si vous lisez ceci, l'imprimante fonctionne.",
        ],
    ];

    public static function get(string $locale, string $key): string
    {
        return self::TEXT[$locale][$key] ?? self::TEXT['en'][$key];
    }
}

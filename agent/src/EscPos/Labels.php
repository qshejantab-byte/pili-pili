<?php

namespace PiliAgent\EscPos;

/** Ticket wording in the venue's ticket language (POS_REBUILD_PLAN.md §5.1). Short and plain. */
final class Labels
{
    private const TEXT = [
        'en' => [
            'table' => 'TABLE', 'order' => 'Order', 'waiter' => 'Waiter', 'sent' => 'Sent', 'send_no' => 'send', 'note' => 'NOTE',
            'copy' => 'COPY', 'reprint' => 'REPRINT', 'retry' => 'RETRY - CHECK FOR A DUPLICATE', 'items' => 'Items',
            'rerouted' => 'PRINTED HERE INSTEAD OF', 'test' => 'TEST PRINT', 'printer' => 'Printer',
            'address' => 'Address', 'paper' => 'Paper', 'chars' => 'Characters per line', 'charset' => 'Character set',
            'fit' => 'The ruler below must fill exactly one line.', 'accents' => 'Accents', 'requested' => 'Requested by',
            'ok' => 'If you can read this, the printer works.',
            'bill_title' => 'BILL', 'receipt_title' => 'RECEIPT', 'bill_no' => 'Bill', 'split' => 'Split bill',
            'subtotal' => 'Subtotal', 'discount' => 'Discount', 'service' => 'Service charge', 'total' => 'TOTAL',
            'paid' => 'Already paid', 'balance' => 'TO PAY', 'not_receipt' => 'This is not a receipt.',
            'cash' => 'Cash', 'momo' => 'MTN MoMo', 'card' => 'Card', 'received' => 'Received', 'change' => 'CHANGE',
            'tip' => 'Tip', 'cashier' => 'Cashier', 'thanks' => 'Thank you!',
            'void_title' => 'CANCEL - DO NOT MAKE', 'reason' => 'Reason', 'by' => 'By',
            'amended' => 'AMENDED - replaces the earlier receipt', 'refund' => 'Refund', 'refund_due' => 'to refund',
            'offline' => 'OFFLINE - internet was down',
        ],
        'fr' => [
            'table' => 'TABLE', 'order' => 'Commande', 'waiter' => 'Serveur', 'sent' => 'Envoyé', 'send_no' => 'envoi', 'note' => 'NOTE',
            'copy' => 'COPIE', 'reprint' => 'REIMPRESSION', 'retry' => 'NOUVEL ESSAI - VERIFIEZ LES DOUBLONS', 'items' => 'Articles',
            'rerouted' => 'IMPRIME ICI A LA PLACE DE', 'test' => 'IMPRESSION TEST', 'printer' => 'Imprimante',
            'address' => 'Adresse', 'paper' => 'Papier', 'chars' => 'Caractères par ligne', 'charset' => 'Jeu de caractères',
            'fit' => 'La règle ci-dessous doit remplir exactement une ligne.', 'accents' => 'Accents', 'requested' => 'Demandé par',
            'ok' => "Si vous lisez ceci, l'imprimante fonctionne.",
            'bill_title' => 'ADDITION', 'receipt_title' => 'REÇU', 'bill_no' => 'Addition', 'split' => 'Addition partagée',
            'subtotal' => 'Sous-total', 'discount' => 'Remise', 'service' => 'Service', 'total' => 'TOTAL',
            'paid' => 'Déjà payé', 'balance' => 'À PAYER', 'not_receipt' => "Ceci n'est pas un reçu.",
            'cash' => 'Espèces', 'momo' => 'MTN MoMo', 'card' => 'Carte', 'received' => 'Reçu', 'change' => 'MONNAIE',
            'tip' => 'Pourboire', 'cashier' => 'Caissier', 'thanks' => 'Merci !',
            'void_title' => 'ANNULÉ - NE PAS PRÉPARER', 'reason' => 'Motif', 'by' => 'Par',
            'amended' => 'MODIFIÉ - remplace le reçu précédent', 'refund' => 'Remboursement', 'refund_due' => 'à rembourser',
            'offline' => 'HORS LIGNE - internet coupé',
        ],
    ];

    public static function get(string $locale, string $key): string
    {
        return self::TEXT[$locale][$key] ?? self::TEXT['en'][$key];
    }
}

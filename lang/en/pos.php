<?php

return [
    'auth' => [
        'failed' => 'Wrong username or PIN.',
        'locked' => 'This account is locked. Try again in :minutes minute(s) or ask a manager to unlock it.',
        'wrong_current_pin' => 'Your current PIN is wrong.',
    ],
    'errors' => [
        'not_your_table' => 'This table is served by someone else. Ask a manager to give it to you.',
        'forbidden' => 'You do not have permission to do this. Ask someone who has it.',
        'session_ended' => 'Your session has ended. Please log in again.',
        'already_setup' => 'Setup is already complete.',
        'owner_protected' => 'Only the Owner can change the Owner account.',
        'self_access_change' => 'You cannot change your own role, permissions or status.',
        'cannot_grant_unheld' => 'You can only give or remove permissions you have yourself: :keys.',
        'role_in_use' => 'This role is still given to users. Move them to another role first.',
        'in_use' => 'This is still used elsewhere, so it cannot be deleted. Turn it off instead.',
        'reorder_mismatch' => 'The list changed while you were editing. Reload and try again.',
    ],
    'conflict' => [
        'lease_lost' => 'This print job was handed to another delivery or changed meanwhile.',
        'job_not_retryable' => 'Only failed or waiting tickets can be retried, moved or cancelled.',
        'already_on_printer' => 'That printer already has this ticket.',
        'duplicate_request' => 'This request was already used for something else. Reload and try again.',
        'try_again' => 'Another device changed this at the same moment. Try again.',
        'table_inactive' => 'This table is turned off.',
        'order_not_open' => 'This order can no longer be changed here. Reload it.',
        'nothing_to_send' => 'There is nothing new to send.',
        'line_already_sent' => 'This item was already sent to the kitchen or bar. It can only be cancelled by someone allowed to cancel sent items.',
        'line_void' => 'This item was already removed.',
        'order_has_sent_items' => 'Items were already sent, so this order cannot be cancelled here.',
    ],
    'printing' => [
        'printer_off' => 'This printer is turned off. Turn it on first.',
    ],
    'orders' => [
        'item_unavailable' => 'This item is not on sale right now.',
        'no_printer' => 'Nothing was sent: no working printer for :departments. Ask a manager to check the printers.',
        'printer_unavailable' => 'The printer :printer and its backup are turned off.',
        'not_a_waiter' => 'This user cannot take orders or see assigned tables.',
    ],
    'validation' => [
        'pin_format' => 'The PIN must be 4 to 6 digits.',
        'pin_weak' => 'This PIN is too easy to guess. Avoid repeated or consecutive digits.',
        'printer_address_taken' => 'Another printer already uses this address and port.',
        'fallback_self' => 'A printer cannot be its own backup.',
        'bulk_too_many' => 'Add at most :max tables at a time.',
        'tables_exist' => 'These tables already exist: :names.',
        'logo_unreadable' => 'This image cannot be read. Use a PNG, JPG or WebP file.',
    ],
];

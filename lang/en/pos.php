<?php

return [
    'auth' => [
        'failed' => 'Wrong username or PIN.',
        'locked' => 'This account is locked. Try again in :minutes minute(s) or ask a manager to unlock it.',
        'wrong_current_pin' => 'Your current PIN is wrong.',
    ],
    'errors' => [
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

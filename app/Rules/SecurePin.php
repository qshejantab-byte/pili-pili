<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** 4-6 digits, not all the same digit, not a straight run (1234, 6543…). */
class SecurePin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^\d{4,6}$/', $value) !== 1) {
            $fail(__('pos.validation.pin_format'));

            return;
        }

        if (preg_match('/^(\d)\1+$/', $value) === 1
            || str_contains('0123456789', $value)
            || str_contains('9876543210', $value)) {
            $fail(__('pos.validation.pin_weak'));
        }
    }
}

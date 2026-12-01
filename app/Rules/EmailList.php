<?php

namespace App\Rules;

use App\Models\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * One or more email addresses in a single field, separated by commas, semicolons or spaces
 * (e.g. "accounts@acme.com, owner@acme.com"). Every address must be valid.
 */
class EmailList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!filled($value)) {
            return;
        }

        $addresses = Customer::splitEmails((string) $value);

        if (!$addresses) {
            $fail('Enter at least one email address.');
            return;
        }

        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $fail("\"{$address}\" is not a valid email address. Separate several addresses with commas.");
                return;
            }
        }
    }
}

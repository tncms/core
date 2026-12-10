<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Validation\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use TheNguyen\CMS\Security\Identity\CanonicalEmail;
use TheNguyen\CMS\Security\Identity\IdentityLookup;

/**
 * A new or changed account identity e-mail
 * must be an ASCII address (punycode for international domains) whose canonical
 * form is not used by another account. The database unique index on
 * `users.email_canonical` remains the final arbiter under concurrency.
 */
final class IdentityEmail implements ValidationRule
{
    /** @param bool $unique false only where no users table is reachable yet (the web installer's admin step) */
    public function __construct(private readonly ?int $ignoreUserId = null, private readonly bool $unique = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! CanonicalEmail::isValidIdentity($value)) {
            $fail(__('Use an e-mail address written with plain ASCII characters (international domains in their xn-- form).'));

            return;
        }

        if ($this->unique && IdentityLookup::taken($value, $this->ignoreUserId)) {
            $fail('validation.unique')->translate(['attribute' => $attribute]);
        }
    }
}

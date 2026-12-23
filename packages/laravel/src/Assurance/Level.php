<?php

namespace Lanyard\Laravel\Assurance;

use Lanyard\Laravel\Category;

/**
 * The assurance levels a host can declare, weakest first, judged by
 * Keyring's rules (its Requirement and Assurance, after NIST SP
 * 800-63B-4): AAL1 takes one factor; AAL2 two factors of different
 * categories, one of them something the person has (a passkey the person
 * was verified on is both); AAL3 the same from a phishing-resistant key
 * that can't leave its device and that its maker vouched for, beside that
 * key's own verification or the password. A step that isn't a factor, such
 * as a code sent by email, counts toward none.
 *
 * @internal
 */
enum Level: string
{
    case AAL1 = 'aal1';
    case AAL2 = 'aal2';
    case AAL3 = 'aal3';

    /** @param  list<Verification>  $verifications */
    public function isMetBy(array $verifications): bool
    {
        $categories = Verification::categoriesIn($this->counted($verifications));

        if ($this === self::AAL1) {
            return $categories !== [];
        }

        return count($categories) >= 2 && in_array(Category::Possession->value, $categories, true);
    }

    /**
     * The verifications this level stands on: factors only, and at AAL3
     * nothing that can be copied off a device but the attested key itself,
     * so a synced passkey or an authenticator app doesn't count there.
     *
     * @param  list<Verification>  $verifications
     * @return list<Verification>
     */
    public function counted(array $verifications): array
    {
        return array_values(array_filter($verifications, fn (Verification $verification) => $verification->proof->isFactor()
            && ($this !== self::AAL3 || $verification->proof->isAttestedKey() || ! $verification->proof->has(Category::Possession))));
    }
}

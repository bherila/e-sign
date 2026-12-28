<?php

declare(strict_types=1);

namespace App\Domain\Identity\Auth;

use App\Domain\Identity\Models\IdentityBinding;
use BWH\Auth\OAuth\Login\RelyingPartyAccounts;

/**
 * Tells the auth package where this application keeps an identity-provider subject, for following
 * accounts merged there: a binding row, not columns on the user.
 *
 * Not set as `bherila-auth.oauth_login.accounts`: the package's other readers of that setting,
 * such as the emergency sign-in link, need the user row.
 */
final class IdentityBindingAccounts extends RelyingPartyAccounts
{
    public function model(): string
    {
        return IdentityBinding::class;
    }

    public function providerColumn(): string
    {
        return 'issuer';
    }

    public function subjectColumn(): string
    {
        return 'subject';
    }
}

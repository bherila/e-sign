<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Models\User;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who may hold an agent's OAuth credentials: a person who can still sign in.
 *
 * The auth package asks this when every authorization code, access token and refresh token is
 * issued, exchanged, refreshed and used, so an account an operator disables stops its agents
 * on their next request, and re-enabling it does not need new consent to have been withheld in
 * between — the tokens were never revoked, only refused. The same rule as
 * App\Domain\Identity\Auth\EsignUserPolicy::canLogin(), deliberately: an agent never outlives
 * its person's own access.
 */
final class EsignCredentialOwnerPolicy implements CredentialOwnerPolicy
{
    public function mayHoldCredentials(Authenticatable $owner): bool
    {
        return $owner instanceof User && ! $owner->isDisabled();
    }
}

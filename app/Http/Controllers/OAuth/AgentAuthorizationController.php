<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;

/**
 * Passport's authorization endpoint, with the consent screen shown every time.
 *
 * Passport approves silently when the person already holds a live token with the requested
 * scopes for this client. Here that would skip the one decision an agent grant needs a person
 * for — which workspace it acts in — and issue a code with no workspace, which the
 * authorization server then refuses (App\Domain\Identity\OAuth\OAuthWorkspaceBinding). Asking
 * again also lets a person connect the same client to a second workspace deliberately.
 */
class AgentAuthorizationController extends AuthorizationController
{
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}

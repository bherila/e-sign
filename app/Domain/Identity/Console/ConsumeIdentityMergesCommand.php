<?php

declare(strict_types=1);

namespace App\Domain\Identity\Console;

use App\Domain\Identity\Auth\IdentityBindingAccounts;
use Illuminate\Console\Command;

/**
 * The auth package's merge consumer, run against `identity_bindings`
 * (docs/operations/provider-identity.md).
 */
final class ConsumeIdentityMergesCommand extends Command
{
    protected $signature = 'esign:identity:consume-merges';

    protected $description = 'Move bindings of accounts merged at the identity provider to the current subject.';

    public function handle(): int
    {
        $configured = config('bherila-auth.oauth_login.accounts');
        config(['bherila-auth.oauth_login.accounts' => IdentityBindingAccounts::class]);

        try {
            return $this->call('bherila-auth:consume-identity-merges');
        } finally {
            config(['bherila-auth.oauth_login.accounts' => $configured]);
        }
    }
}

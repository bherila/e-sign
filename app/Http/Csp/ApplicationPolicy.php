<?php

namespace App\Http\Csp;

use App\Domain\Identity\Enums\AuthMode;
use App\Http\Middleware\OAuth\PrepareAgentAuthorization;
use Spatie\Csp\Directive;
use Spatie\Csp\Keyword;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;

/**
 * The Content Security Policy for the application's ordinary pages.
 *
 * `config/csp.php` names this class instead of listing directives, because the
 * directives are enum cases and a cached configuration has to hold plain data
 * only: an enum case serializes into `bootstrap/cache/config.php` as executable
 * code, which the deployment's cached-configuration audit refuses. The reasoning
 * for each directive is in `config/csp.php`.
 */
final class ApplicationPolicy implements Preset
{
    public function configure(Policy $policy): void
    {
        $policy
            ->add(Directive::DEFAULT, [Keyword::SELF])
            ->add(Directive::SCRIPT, [Keyword::SELF])
            ->add(Directive::STYLE, [Keyword::SELF, Keyword::UNSAFE_INLINE])
            ->add(Directive::IMG, [Keyword::SELF, 'data:', 'blob:'])
            ->add(Directive::FONT, [Keyword::SELF, 'data:'])
            ->add(Directive::CONNECT, [Keyword::SELF])
            ->add(Directive::WORKER, [Keyword::SELF, 'blob:'])
            ->add(Directive::OBJECT, [Keyword::NONE])
            ->add(Directive::BASE, [Keyword::NONE])
            ->add(Directive::FRAME_ANCESTORS, [Keyword::NONE])
            ->add(Directive::FORM_ACTION, [Keyword::SELF, ...$this->signOutHandOff(), ...$this->agentConsentRedirect()]);
    }

    /**
     * On the OAuth consent page only, the origin of the connecting client's registered
     * redirect URI: approving or cancelling posts to this application, which answers with a
     * redirect to the client, and `form-action` governs that hop too (see
     * {@see signOutHandOff()}). App\Http\Middleware\OAuth\PrepareAgentAuthorization decides
     * the value, and only from a redirect URI the client registered.
     *
     * @return list<string>
     */
    private function agentConsentRedirect(): array
    {
        $request = app()->bound('request') ? app('request') : null;
        $source = $request?->attributes->get(PrepareAgentAuthorization::FORM_ACTION_ATTRIBUTE);

        return is_string($source) && $source !== '' ? [$source] : [];
    }

    /**
     * The identity provider's origin, in SSO mode only.
     *
     * `form-action` governs every redirect a form submission follows, not just its `action`.
     * The sign-out form posts to this origin, and the response is a redirect to the provider's
     * end-session endpoint. With `form-action 'self'` alone the browser refuses that hop
     * without a word: the local session is already gone, but the page stays where it was,
     * signed-in chrome and all, until it is reloaded. So the provider is admitted here, and
     * only here; nothing else on the page may reach it.
     *
     * Derived from the same `base_url` the end-session URL is built from, so the two cannot
     * drift apart. Standalone mode has no provider hop and keeps `form-action 'self'`.
     *
     * @return list<string>
     */
    private function signOutHandOff(): array
    {
        if (! AuthMode::current()->isSso()) {
            return [];
        }

        $parts = parse_url((string) config('bherila-auth.oauth_client.base_url'));

        if (! is_array($parts)) {
            return [];
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        // A source expression is spliced into the header verbatim, so only a plain host name
        // gets in: anything that could carry `;`, a quote or whitespace is refused, not escaped.
        if (! in_array($scheme, ['http', 'https'], true) || preg_match('/\A[a-z0-9.-]+\z/', $host) !== 1) {
            return [];
        }

        return [$scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '')];
    }
}

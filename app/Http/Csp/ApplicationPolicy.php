<?php

namespace App\Http\Csp;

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
            ->add(Directive::FORM_ACTION, [Keyword::SELF, ...$this->agentConsentRedirect()]);
    }

    /**
     * On the OAuth consent page only, the origin of the connecting client's registered
     * redirect URI: approving or cancelling posts to this application, which answers with a
     * redirect to the client, and `form-action` governs that hop too.
     * App\Http\Middleware\OAuth\PrepareAgentAuthorization decides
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
}

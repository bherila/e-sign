<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Identity\Branding\BrandingService;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * PUT /workspaces/{workspace}/settings/branding.
 *
 * Plain text only. Every value is shown to recipients escaped, never as markup, so nothing here
 * tries to sanitize HTML; it bounds lengths and refuses control characters, which have no
 * business in a name or a contact line and could split a mail header.
 */
class UpdateBrandingRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::Update;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $singleLine = 'not_regex:/[\x00-\x1F\x7F]/';

        return [
            'display_name' => ['present', 'nullable', 'string', 'max:'.BrandingService::TEXT_FIELDS['display_name'], $singleLine],
            'email_from_name' => ['present', 'nullable', 'string', 'max:'.BrandingService::TEXT_FIELDS['email_from_name'], $singleLine],
            'email_reply_to' => ['present', 'nullable', 'string', 'email:strict', 'max:'.BrandingService::TEXT_FIELDS['email_reply_to'], $singleLine],
            // Line breaks are allowed in the support text and nothing else below 0x20.
            'support_text' => ['present', 'nullable', 'string', 'max:'.BrandingService::TEXT_FIELDS['support_text'], 'not_regex:/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            '*.not_regex' => 'Use plain text without control characters.',
            'email_reply_to.email' => 'Enter an email address recipients can reply to, or leave it empty.',
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public function values(): array
    {
        /** @var array<string, string|null> $validated */
        $validated = $this->safe()->only(array_keys(BrandingService::TEXT_FIELDS));

        return $validated;
    }
}

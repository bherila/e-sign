<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

use App\Domain\Identity\Models\Workspace;

/**
 * The one place a brand is decided: the workspace's override where it set one, the
 * deployment's value where it did not.
 *
 * | Property | Workspace override | Fallback |
 * |---|---|---|
 * | name | `display_name` | the workspace's own name; the product name when there is no workspace |
 * | logo | the uploaded logo | none |
 * | support text | `support_text` | `config('esign.branding.support_text')` |
 * | mail From name | `email_from_name` | the name recipients see |
 * | mail Reply-To | `email_reply_to` | none (the deployment's mail config decides) |
 *
 * A page that must not reveal which workspace a link belongs to — every guest refusal page —
 * asks for {@see deployment()}, never for a workspace's brand: telling an invalid link from a
 * valid one by its logo would be the same oracle the refusal wording avoids.
 */
final class BrandResolver
{
    /** @var array<int, Brand> */
    private array $resolved = [];

    public function deployment(): Brand
    {
        $product = $this->productName();

        return new Brand(
            name: $product,
            productName: $product,
            supportText: $this->deploymentSupportText(),
        );
    }

    public function forWorkspace(?Workspace $workspace): Brand
    {
        if (! $workspace instanceof Workspace || ! $workspace->exists) {
            return $this->deployment();
        }

        $key = (int) $workspace->getKey();

        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $branding = WorkspaceBranding::query()->where('workspace_id', $key)->first();
        $name = $this->clean($branding?->display_name) ?? $this->clean($workspace->name) ?? $this->productName();
        $hasLogo = $branding instanceof WorkspaceBranding && $branding->hasLogo();

        return $this->resolved[$key] = new Brand(
            name: $name,
            productName: $this->productName(),
            logoUrl: $hasLogo ? LogoStore::urlFor((string) $branding->logo_sha256, (string) $branding->logo_mime_type) : null,
            logoSha256: $hasLogo ? $branding->logo_sha256 : null,
            logoMimeType: $hasLogo ? $branding->logo_mime_type : null,
            logoStorageKey: $hasLogo ? $branding->logo_storage_key : null,
            supportText: $this->clean($branding?->support_text) ?? $this->deploymentSupportText(),
            emailFromName: $this->clean($branding?->email_from_name) ?? $name,
            emailReplyTo: $this->clean($branding?->email_reply_to),
        );
    }

    /** Forget what was resolved, after a workspace's branding changed in this request. */
    public function forget(Workspace $workspace): void
    {
        unset($this->resolved[(int) $workspace->getKey()]);
    }

    public function productName(): string
    {
        return $this->clean((string) config('app.name')) ?? 'eSign';
    }

    private function deploymentSupportText(): ?string
    {
        return $this->clean((string) config('esign.branding.support_text', ''));
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

/**
 * How one page, message or report presents itself, already resolved.
 *
 * `name` is what a recipient reads as "who this is from": the workspace's display name when it
 * set one, the workspace's own name for a page that belongs to a workspace, and the product
 * name otherwise. `productName` is always the deployment's, because the service that seals the
 * PDF is the deployment, never a workspace (docs/assurance.md).
 *
 * Every string is plain text. Views escape it; nothing here is markup.
 */
final readonly class Brand
{
    public function __construct(
        public string $name,
        public string $productName,
        public ?string $logoUrl = null,
        public ?string $logoSha256 = null,
        public ?string $logoMimeType = null,
        public ?string $logoStorageKey = null,
        public ?string $supportText = null,
        public ?string $emailFromName = null,
        public ?string $emailReplyTo = null,
    ) {}

    public function hasLogo(): bool
    {
        return $this->logoUrl !== null;
    }

    /** True when the name shown is not simply the product's. */
    public function isWorkspaceBrand(): bool
    {
        return $this->name !== $this->productName;
    }

    /**
     * @return array{name: string, productName: string, logoUrl: string|null, supportText: string|null}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'productName' => $this->productName,
            'logoUrl' => $this->logoUrl,
            'supportText' => $this->supportText,
        ];
    }
}

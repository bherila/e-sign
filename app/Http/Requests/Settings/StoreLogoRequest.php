<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * POST /workspaces/{workspace}/settings/branding/logo.
 *
 * The allowlist here is a first gate on the declared type and size; the real check is
 * App\Domain\Identity\Branding\LogoStore, which decides the type from the bytes, reads the
 * dimensions before decoding, and re-encodes what it keeps.
 */
class StoreLogoRequest extends WorkspaceScopedRequest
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
        $maxKilobytes = (int) ceil(((int) config('esign.branding.logo_max_bytes', 524_288)) / 1024);

        return [
            'logo' => ['required', 'file', 'mimetypes:image/png,image/jpeg', 'max:'.$maxKilobytes],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'logo.mimetypes' => 'A logo must be a PNG or JPEG image.',
            'logo.max' => 'The logo is too large. Export a smaller PNG or JPEG.',
        ];
    }
}

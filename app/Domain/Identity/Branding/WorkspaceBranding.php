<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

use App\Domain\Identity\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A workspace's presentation overrides. Every column null means "the deployment's value".
 *
 * Read through {@see BrandResolver}, never directly by a view: the resolver is what applies
 * the deployment fallback, so a view that read this row would show an empty name where the
 * product name belongs.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string|null $display_name
 * @property string|null $logo_storage_key
 * @property string|null $logo_sha256
 * @property string|null $logo_mime_type
 * @property int|null $logo_width
 * @property int|null $logo_height
 * @property string|null $email_from_name
 * @property string|null $email_reply_to
 * @property string|null $support_text
 * @property int|null $updated_by
 */
class WorkspaceBranding extends Model
{
    protected $table = 'workspace_brandings';

    protected $fillable = [
        'workspace_id',
        'display_name',
        'logo_storage_key',
        'logo_sha256',
        'logo_mime_type',
        'logo_width',
        'logo_height',
        'email_from_name',
        'email_reply_to',
        'support_text',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'logo_width' => 'integer',
            'logo_height' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function hasLogo(): bool
    {
        return $this->logo_storage_key !== null && $this->logo_sha256 !== null && $this->logo_mime_type !== null;
    }
}

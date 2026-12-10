<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Step one of an upload-first import: a document the caller will PUT and then name by
 * `document_id` in an import or a manifest line.
 *
 * Once the bytes arrive they are already stored under the imported record's own content-addressed
 * key, so the import that uses the upload copies nothing. An upload is used by one import
 * (`consumed_at`); an unused one expires, and is deleted with its file after a grace period
 * (`Import\UnusedUploadPruner`).
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int|null $service_credential_id
 * @property string $file_name
 * @property int $declared_bytes
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $sha256
 * @property int|null $bytes
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $uploaded_at
 * @property CarbonImmutable|null $consumed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ContractImportUpload extends Model
{
    protected $table = 'contract_import_uploads';

    protected $fillable = [
        'workspace_id',
        'service_credential_id',
        'file_name',
        'declared_bytes',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'declared_bytes' => 'integer',
            'bytes' => 'integer',
            'expires_at' => 'immutable_datetime',
            'uploaded_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $upload): void {
            if (($upload->public_id ?? '') === '') {
                $upload->public_id = (string) Str::ulid();
            }
        });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInWorkspace(Builder $query, Workspace $workspace): Builder
    {
        return $query->where('workspace_id', $workspace->getKey());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function hasBytes(): bool
    {
        return $this->uploaded_at !== null && $this->sha256 !== null && $this->path !== null && $this->disk !== null;
    }
}

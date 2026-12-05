<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting\Models;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftVariables;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A saved draft in one workspace: a name, a format, and a source with placeholders.
 *
 * Only the source. A document rendered from it is a Document of its own, made through intake,
 * and editing or deleting the draft afterwards changes nothing about that document.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property string $name
 * @property DraftFormat $format
 * @property string $source
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class DocumentDraft extends Model
{
    use SoftDeletes;

    protected $fillable = ['workspace_id', 'name', 'format', 'source', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['format' => DraftFormat::class];
    }

    protected static function booted(): void
    {
        static::creating(function (self $draft): void {
            if (($draft->public_id ?? '') === '') {
                $draft->public_id = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInWorkspace(Builder $query, Workspace $workspace): Builder
    {
        return $query->where('workspace_id', $workspace->getKey());
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * The variables the source names, in order of first use.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        return DraftVariables::names($this->source);
    }
}

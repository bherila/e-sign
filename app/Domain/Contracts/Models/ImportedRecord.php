<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Models;

use App\Domain\Contracts\Enums\SourceVerification;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * An agreement executed somewhere else, kept byte for byte (docs/contracts/README.md, "Importing").
 *
 * Never parsed, rendered, sealed, or given a completion certificate: what this application can
 * say about it is its own digest over the bytes, where the caller says it came from, whether the
 * source's own digest matches, and who imported it when. Its embedded signatures are
 * {@see self::EMBEDDED_SIGNATURES} — reported, never validated. Wherever it appears it is labelled
 * {@see self::LABEL}.
 *
 * Immutable once written, like an artifact: correcting an import means importing again under a
 * new source id, never rewriting the record of what was received. The one column that may change,
 * once, is `bytes_purged_at`: retention removed the bytes (`Retention\ImportedRecordRetention`),
 * and the row stays as the record of what there was.
 *
 * `disk` and `path` never appear in an HTTP response; downloads stream through the application.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property string $disk
 * @property string $path
 * @property string $sha256
 * @property int $bytes
 * @property string|null $file_name
 * @property string $source_system
 * @property string $source_id
 * @property string|null $source_hash
 * @property string|null $source_hash_algorithm
 * @property SourceVerification $verification
 * @property string|null $note
 * @property array<string, mixed> $fingerprint
 * @property string|null $upload_id
 * @property string $imported_by_type
 * @property string|null $imported_by_id
 * @property string|null $imported_by_label
 * @property CarbonImmutable $imported_at
 * @property CarbonImmutable|null $bytes_purged_at
 * @property CarbonImmutable|null $created_at
 */
class ImportedRecord extends Model
{
    /** Shown beside every imported document, on every surface. */
    public const LABEL = 'Imported — not executed here';

    /** What is known about the signatures inside an imported PDF: nothing; they are not checked. */
    public const EMBEDDED_SIGNATURES = 'not_validated';

    /** Written once; there is no updated_at column. */
    public const UPDATED_AT = null;

    protected $table = 'contract_imported_records';

    protected $fillable = [
        'workspace_id',
        'disk',
        'path',
        'sha256',
        'bytes',
        'file_name',
        'source_system',
        'source_id',
        'source_hash',
        'source_hash_algorithm',
        'verification',
        'note',
        'fingerprint',
        'upload_id',
        'imported_by_type',
        'imported_by_id',
        'imported_by_label',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'verification' => SourceVerification::class,
            'fingerprint' => 'array',
            'imported_at' => 'immutable_datetime',
            'bytes_purged_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $record): void {
            if (($record->public_id ?? '') === '') {
                $record->public_id = (string) Str::ulid();
            }
        });

        static::updating(static function (self $record): void {
            $changed = array_keys($record->getDirty());

            if ($changed === ['bytes_purged_at'] && $record->getOriginal('bytes_purged_at') === null) {
                return;
            }

            throw new RuntimeException(
                'An imported record is immutable: it is the record of what was received. Import the '
                .'document again under a new source id to correct it.',
            );
        });

        static::deleting(static function (): never {
            throw new RuntimeException(
                'An imported record cannot be deleted. It is executed evidence, kept like any other.',
            );
        });
    }

    /** Whether retention has removed the bytes. The row, and its digest, remain. */
    public function bytesPurged(): bool
    {
        return $this->bytes_purged_at !== null;
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * The instrument this record is.
     *
     * @return HasOne<ContractInstrument, $this>
     */
    public function instrument(): HasOne
    {
        return $this->hasOne(ContractInstrument::class, 'imported_record_id');
    }

    /**
     * A filename safe to put in a Content-Disposition header: an ASCII slug of the contract title,
     * the kind, and a digest prefix. Never the uploaded file name, which a caller chose.
     */
    public function downloadFilename(string $title): string
    {
        $slug = Str::slug(Str::limit($title, 80, ''));

        return sprintf('%s-imported-%s.pdf', $slug === '' ? 'agreement' : $slug, substr($this->sha256, 0, 12));
    }
}

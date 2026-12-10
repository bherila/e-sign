<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One recorded run of `esign:artifacts:verify`.
 *
 * A row is written when the run starts and completed when it finishes, so a verification
 * that was killed half way through leaves a row with a null `finished_at` rather than no
 * trace — which is the difference between "the check is failing" and "the check stopped
 * running", and the readiness probe has to be able to tell those apart.
 *
 * Nothing overwrites a previous run. The history is the point: "it has been failing since
 * Tuesday" is only visible if Tuesday's row is still there.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $workspace_public_id
 * @property CarbonImmutable|null $published_since
 * @property string|null $seal_key_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int $artifacts_checked
 * @property int $digest_mismatches
 * @property int $missing_objects
 * @property int $invalid_signatures
 * @property int $unresolvable_keys
 * @property bool|null $passed
 * @property list<array<string, mixed>>|null $findings
 * @property CarbonImmutable|null $created_at
 */
class ArtifactVerificationRun extends Model
{
    /** Written once, then completed once. There is no updated_at column. */
    public const UPDATED_AT = null;

    /**
     * What to do about a missing or changed artifact of a soft-deleted envelope with no purge
     * decision. Both commands print it; docs/operations/backups.md has the long form.
     */
    public const SOFT_DELETED_FINDING_ADVICE = 'A finding above belongs to a soft-deleted envelope whose purge was never '
        .'decided. Soft deletion is reversible and does not mean its bytes were meant to be gone: either they '
        .'were lost, or a purge removed them that this database does not record (a database snapshot older '
        .'than the object store, or a purge from before decisions were recorded). Nothing has been inferred or '
        .'changed. Recover the objects from a matching or versioned object backup, or reconcile against the '
        .'retention.artifact_blobs.purged audit events; see docs/operations/backups.md.';

    /**
     * Artifacts the run did not read, by {@see Inventory\RetentionExemption} value: a decided
     * purge, or a row never published ({@see Inventory\PublishedArtifactRule}).
     *
     * Set by {@see ArtifactIntegrityVerifier} on the run it returns, for the command that ran it
     * to report. Not a column: a run read back from the database reports none, which is why
     * the readiness probe speaks only of what was checked.
     *
     * @var array<string, int>
     */
    public array $exemptions = [];

    /**
     * Of `artifacts_checked`, how many belong to a soft-deleted envelope whose purge has not been
     * decided: checked because their bytes are still promised. Set like {@see $exemptions}.
     */
    public int $softDeletedChecked = 0;

    protected $fillable = [
        'workspace_public_id',
        'published_since',
        'seal_key_id',
        'started_at',
        'finished_at',
        'artifacts_checked',
        'digest_mismatches',
        'missing_objects',
        'invalid_signatures',
        'unresolvable_keys',
        'passed',
        'findings',
    ];

    protected function casts(): array
    {
        return [
            'published_since' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'artifacts_checked' => 'integer',
            'digest_mismatches' => 'integer',
            'missing_objects' => 'integer',
            'invalid_signatures' => 'integer',
            'unresolvable_keys' => 'integer',
            'passed' => 'boolean',
            'findings' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $run): void {
            if (($run->public_id ?? '') === '') {
                $run->public_id = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Everything that did not match, across the four failure kinds.
     *
     * `unresolvable_keys` counts here on purpose. An artifact whose `seal_key_id` this
     * deployment can no longer resolve to a certificate is an evidence gap, not a
     * housekeeping note: the bytes are intact and nobody here can say who sealed them.
     * Leaving it out of the total would let a rotation that dropped the outgoing key out of
     * ESIGN_SEAL_RETIRED_KEYS pass a green verification run.
     */
    public function problemCount(): int
    {
        return $this->digest_mismatches
            + $this->missing_objects
            + $this->invalid_signatures
            + $this->unresolvable_keys;
    }

    /**
     * One finding as a console line: what failed, where, and the envelope's state when it
     * changes what the operator should conclude (soft-deleted with no purge decided, held).
     *
     * A document kept outside `artifacts` (an imported contract document) names the contract it
     * belongs to instead of an envelope.
     *
     * @param  array<string, mixed>  $finding
     */
    public static function describeFinding(array $finding): string
    {
        if (isset($finding['document'])) {
            return sprintf(
                '%s document %s of contract %s: %s',
                (string) ($finding['kind'] ?? 'unknown'),
                (string) $finding['document'],
                (string) ($finding['contract'] ?? 'unknown'),
                (string) ($finding['detail'] ?? (string) ($finding['problem'] ?? 'unspecified')),
            );
        }

        $state = $finding['envelope_state'] ?? null;

        return sprintf(
            '%s artifact %s of envelope %s: %s%s',
            (string) ($finding['kind'] ?? 'unknown'),
            (string) ($finding['artifact'] ?? 'unknown'),
            (string) ($finding['envelope'] ?? 'unknown'),
            (string) ($finding['detail'] ?? (string) ($finding['problem'] ?? 'unspecified')),
            is_string($state) && $state !== '' ? ' ['.$state.']' : '',
        );
    }

    /** Whether any recorded finding is on an envelope that was soft-deleted without a purge decision. */
    public function hasSoftDeletedFinding(): bool
    {
        foreach ($this->findings ?? [] as $finding) {
            if (($finding['envelope_soft_deleted'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The exemptions as one phrase, e.g. "3 envelope artifacts purged or being purged", or
     * "none" when every artifact in scope was read.
     */
    public function exemptionSummary(): string
    {
        $parts = [];

        foreach ($this->exemptions as $reason => $count) {
            $parts[] = sprintf('%d %s', $count, Inventory\RetentionExemption::tryFrom($reason)?->describe() ?? $reason);
        }

        return $parts === [] ? 'none' : implode(', ', $parts);
    }

    /** The most recent run that ran to completion, or null if none ever has. */
    public static function lastCompleted(): ?self
    {
        return self::query()
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->first();
    }
}

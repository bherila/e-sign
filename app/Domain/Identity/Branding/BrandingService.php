<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Changing a workspace's branding. Authorization is the caller's (the `update` workspace
 * permission, checked by the Form Request); this records what changed and by whom.
 *
 * Every change is audited with the values it set, so "who renamed us to that" has an answer.
 * A logo is audited by its digest, never its bytes.
 */
final readonly class BrandingService
{
    /** The text settings a workspace may override, and their maximum lengths. */
    public const TEXT_FIELDS = [
        'display_name' => 120,
        'email_from_name' => 120,
        'email_reply_to' => 191,
        'support_text' => 1000,
    ];

    public function __construct(
        private LogoStore $logos,
        private AuditRecorder $audit,
        private BrandResolver $resolver,
    ) {}

    public function current(Workspace $workspace): ?WorkspaceBranding
    {
        return WorkspaceBranding::query()->where('workspace_id', $workspace->getKey())->first();
    }

    /**
     * Replace the text settings. A blank value clears the override, so the deployment's value
     * applies again.
     *
     * @param  array<string, string|null>  $values  Keys from {@see TEXT_FIELDS}; others are ignored.
     */
    public function update(Workspace $workspace, User $user, array $values): WorkspaceBranding
    {
        return DB::transaction(function () use ($workspace, $user, $values): WorkspaceBranding {
            $branding = $this->rowFor($workspace);
            $changes = [];

            foreach (array_keys(self::TEXT_FIELDS) as $field) {
                if (! array_key_exists($field, $values)) {
                    continue;
                }

                $value = $values[$field] === null ? null : trim((string) $values[$field]);
                $value = $value === '' ? null : $value;

                if ($branding->getAttribute($field) !== $value) {
                    $changes[$field] = $value;
                    $branding->setAttribute($field, $value);
                }
            }

            if ($changes === []) {
                return $branding;
            }

            $branding->updated_by = $user->getKey();
            $branding->save();

            $this->audit->record(AuditActor::user($user), 'identity.workspace_branding_updated', $workspace, [
                'workspace' => $workspace->public_id,
                'changes' => $changes,
            ]);

            $this->resolver->forget($workspace);

            return $branding;
        });
    }

    /**
     * @throws LogoRejected
     */
    public function replaceLogo(Workspace $workspace, User $user, string $bytes): WorkspaceBranding
    {
        $stored = $this->logos->store($workspace, $bytes);

        return DB::transaction(function () use ($workspace, $user, $stored): WorkspaceBranding {
            $branding = $this->rowFor($workspace);
            $previous = $branding->logo_storage_key;

            $branding->fill([
                'logo_storage_key' => $stored['storage_key'],
                'logo_sha256' => $stored['sha256'],
                'logo_mime_type' => $stored['mime_type'],
                'logo_width' => $stored['width'],
                'logo_height' => $stored['height'],
                'updated_by' => $user->getKey(),
            ])->save();

            $this->audit->record(AuditActor::user($user), 'identity.workspace_logo_replaced', $workspace, [
                'workspace' => $workspace->public_id,
                'logo_sha256' => $stored['sha256'],
                'mime_type' => $stored['mime_type'],
                'width' => $stored['width'],
                'height' => $stored['height'],
            ]);

            if ($previous !== null && $previous !== $stored['storage_key']) {
                DB::afterCommit(fn () => $this->logos->delete($previous));
            }

            $this->resolver->forget($workspace);

            return $branding;
        });
    }

    public function removeLogo(Workspace $workspace, User $user): ?WorkspaceBranding
    {
        return DB::transaction(function () use ($workspace, $user): ?WorkspaceBranding {
            $branding = $this->current($workspace);

            if (! $branding instanceof WorkspaceBranding || ! $branding->hasLogo()) {
                return $branding;
            }

            $previous = (string) $branding->logo_storage_key;
            $digest = $branding->logo_sha256;

            $branding->fill([
                'logo_storage_key' => null,
                'logo_sha256' => null,
                'logo_mime_type' => null,
                'logo_width' => null,
                'logo_height' => null,
                'updated_by' => $user->getKey(),
            ])->save();

            $this->audit->record(AuditActor::user($user), 'identity.workspace_logo_removed', $workspace, [
                'workspace' => $workspace->public_id,
                'logo_sha256' => $digest,
            ]);

            DB::afterCommit(fn () => $this->logos->delete($previous));

            $this->resolver->forget($workspace);

            return $branding;
        });
    }

    private function rowFor(Workspace $workspace): WorkspaceBranding
    {
        return WorkspaceBranding::query()->firstOrNew(['workspace_id' => $workspace->getKey()]);
    }
}

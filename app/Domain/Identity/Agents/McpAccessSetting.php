<?php

declare(strict_types=1);

namespace App\Domain\Identity\Agents;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "MCP access": the workspace's own kill switch for the MCP endpoint (docs/api/mcp-v1.md,
 * "Switching it off").
 *
 * Off, `/api/v1/mcp` answers 404 to every caller whose service credential or OAuth connection
 * belongs to this workspace, exactly as when the whole endpoint is switched off for the instance
 * (`ESIGN_MCP_ENABLED`): no tool is listed and none runs (App\Http\Middleware\Api\
 * EnsureWorkspaceMcpEnabled). Nothing is revoked, so turning it back on restores every
 * connection as it was. It governs the MCP endpoint only: the REST API, an OAuth connection made
 * for the REST API, and the compatibility facade are unaffected.
 *
 * On by default, and on for every workspace that existed before it: nothing reaches the endpoint
 * without a credential holding `mcp:use` or a person's consented connection anyway.
 *
 * Authorization is the caller's (the `update` workspace permission, held by owners and
 * administrators, checked by the Form Request). Every change is audited with the value before
 * and after.
 */
final readonly class McpAccessSetting
{
    public const AUDIT_ACTION = 'identity.workspace_mcp_access_changed';

    public function __construct(private AuditRecorder $audit) {}

    /**
     * Read from the row, not from a model that may have been loaded before a change.
     *
     * @param  Workspace|int  $workspace  The workspace, or its key.
     */
    public function allows(Workspace|int $workspace): bool
    {
        $key = $workspace instanceof Workspace ? $workspace->getKey() : $workspace;

        // A workspace that is gone has nothing to allow: closed, not open.
        return (bool) Workspace::query()->whereKey($key)->value('mcp_enabled');
    }

    public function change(Workspace $workspace, User $user, bool $enabled): bool
    {
        return DB::transaction(function () use ($workspace, $user, $enabled): bool {
            /** @var Workspace $locked */
            $locked = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();
            $before = (bool) $locked->mcp_enabled;

            if ($before === $enabled) {
                return $enabled;
            }

            $locked->mcp_enabled = $enabled;
            $locked->save();
            $workspace->setAttribute('mcp_enabled', $enabled);

            $this->audit->record(AuditActor::user($user), self::AUDIT_ACTION, $locked, [
                'workspace' => $locked->public_id,
                'from' => $before,
                'to' => $enabled,
            ]);

            return $enabled;
        });
    }
}

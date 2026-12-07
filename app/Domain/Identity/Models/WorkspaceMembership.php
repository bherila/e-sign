<?php

declare(strict_types=1);

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Agents\MemberAgentPermissions;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Support\Str;

/**
 * One person's role in one workspace.
 *
 * Deleting this row removes access and nothing else. See the migration for the full
 * no-cascade rule; the short version is that nothing in the schema references a membership
 * id, so revoking access can never reach an envelope, an artifact, or an audit event.
 *
 * @property int $id
 * @property string|null $public_id
 * @property int $workspace_id
 * @property int $user_id
 * @property WorkspaceRole $role
 * @property bool $agent_connect_ceiling Set by an owner or administrator ({@see MemberAgentPermissions}).
 * @property bool $agent_connect_choice The person's own choice; never widens the ceiling.
 * @property bool $agent_send_ceiling Set by an owner or administrator.
 * @property bool $agent_send_choice The person's own choice; never widens the ceiling.
 */
class WorkspaceMembership extends Model
{
    // Lets Workspace::members() hand back this class, with its role cast,
    // instead of a generic Pivot. Both key-setting overrides AsPivot brings
    // take the ordinary path whenever the primary key is set, which it always
    // is for a persisted row, so the model keeps behaving as a normal model.
    use AsPivot;

    // Explicit because AsPivot::getTable() would otherwise derive the singular
    // 'workspace_membership' from the class name and every query would miss.
    protected $table = 'workspace_memberships';

    protected $fillable = [
        'workspace_id',
        'user_id',
        'role',
    ];

    /**
     * The schema's defaults for a new member (database/migrations/
     * 2026_12_16_000001_move_agent_permissions_to_memberships_and_credentials.php), so a model
     * created in this request already knows them: connecting agents allowed, sending not, and
     * the person's own choices not narrowing either.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'agent_connect_ceiling' => true,
        'agent_connect_choice' => true,
        'agent_send_ceiling' => false,
        'agent_send_choice' => true,
    ];

    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'agent_connect_ceiling' => 'boolean',
            'agent_connect_choice' => 'boolean',
            'agent_send_ceiling' => 'boolean',
            'agent_send_choice' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // The members page addresses a membership by this, never by its autoincrement id.
        static::creating(function (self $membership): void {
            $membership->public_id ??= (string) Str::ulid();
        });
    }

    /**
     * What this person may do with agents here: the ceilings an owner or administrator set and
     * the person's own choices, as stored on this row.
     */
    public function agentPermissions(): MemberAgentPermissions
    {
        return MemberAgentPermissions::of($this);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

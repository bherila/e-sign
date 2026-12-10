<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * What the console knows about one OAuth connection: a person, the client they connected and the
 * workspace they chose on the consent screen, when it was made and when it was last used.
 *
 * Mostly bookkeeping: whether the connection is live is decided by its Passport tokens, and what
 * it may do by the token's scopes and the person's role, every call ({@see AgentConnections},
 * App\Http\Middleware\AuthenticateApiCaller). The one thing it decides is `generation`, the
 * barrier that makes an end durable: every credential records the generation it was issued
 * under, and is issued, renewed and accepted only while that is still this row's. A disconnect,
 * the person's removal from the workspace and their agent permissions turning connect off each
 * advance it, and nothing lowers it, so the row is kept through all three.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string|null $resource The latest token's protected resource: activity bookkeeping, not what the connection may do.
 * @property list<string>|null $scopes The latest token's scopes: activity bookkeeping, not what the connection may do.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $disconnected_at Set by a disconnect, a removal or connect turning off; cleared only by a fresh consent. Display only.
 * @property int $generation How many times this connection has been ended; only ever advanced.
 * @property-read Workspace|null $workspace
 * @property-read User|null $user
 */
class AgentConnection extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'agent_connections';

    protected $fillable = [
        'workspace_id',
        'user_id',
        'client_id',
        'resource',
        'scopes',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'created_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
            'generation' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $connection): void {
            $connection->public_id ??= (string) Str::ulid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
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

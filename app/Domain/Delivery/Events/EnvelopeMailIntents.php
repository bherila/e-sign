<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Events;

use App\Domain\Delivery\Events\Models\EnvelopeMailIntent;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Runs one {@see EnvelopeMailIntent}: writes the messages its event implies, exactly once.
 *
 * Shared by the fast path (`Jobs\ScheduleEnvelopeMail`) and the relay
 * (`esign:delivery:relay`), which may both reach the same intent. Everything happens in one
 * transaction that begins by claiming the intent:
 *
 * - **The claim is a compare-and-swap on `scheduled_at`.** A second runner blocks on the row
 *   until the first commits, then finds it set and writes nothing. That is what stops a
 *   completion notice going out twice when the relay and a late job overlap. The invitation
 *   path has its own per-recipient claim; the other notices do not.
 * - **The messages commit with the claim.** A crash halfway through a list of recipients
 *   rolls every message back with the claim, so a retry writes the whole list rather than
 *   the second half twice or the first half never. Each message's send job is dispatched
 *   after that commit by `MailOutbox`.
 */
final readonly class EnvelopeMailIntents
{
    public function __construct(private EnvelopeMailScheduler $scheduler) {}

    /**
     * @return bool Whether this call ran the intent; false if it had already been run.
     */
    public function run(int $intentId): bool
    {
        return DB::transaction(function () use ($intentId): bool {
            $claimed = EnvelopeMailIntent::query()
                ->whereKey($intentId)
                ->whereNull('scheduled_at')
                ->toBase()
                ->update(['scheduled_at' => CarbonImmutable::now()]);

            if ($claimed !== 1) {
                return false;
            }

            $intent = EnvelopeMailIntent::query()->findOrFail($intentId);
            $event = EnvelopeEvent::tryFrom($intent->event_name);

            $envelope = Envelope::query()
                ->with(['workspace', 'creator'])
                ->where('public_id', $intent->envelope_public_id)
                ->first();

            // An envelope that is gone, or an event name a later release removed, has nothing
            // to say. Marked as run all the same: retrying it forever would change nothing.
            if ($envelope !== null && $event !== null) {
                $this->scheduler->schedule($envelope, $event);
            }

            return true;
        });
    }
}

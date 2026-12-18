<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Results;

use RaceProof\Laravel\Data\RacePlan;

/**
 * The coordination line of the failure report and the report models: how many
 * participants became ready, and how many reached each checkpoint and whether
 * it was released.
 *
 * @internal
 */
final class CoordinationSummary
{
    public static function of(RaceTimeline $timeline, int $expectedParticipants): string
    {
        $ready = [];
        $checkpoints = [];
        $holdingWrites = false;

        foreach ($timeline->events as $event) {
            if ($event->type === 'run.created' && isset($event->data['write_hold_wait_ms'])) {
                $holdingWrites = true;
            }

            if ($event->type === 'participant.ready' && $event->participantId !== null) {
                $ready[$event->participantId] = true;
            }

            if ($event->checkpoint === null) {
                continue;
            }

            // The entry keeps the name: as an array key, a name such as "123" becomes an int.
            $checkpoints[$event->checkpoint] ??= [$event->checkpoint, [], 'blocked'];

            if ($event->type === 'checkpoint.reached' && $event->participantId !== null) {
                $checkpoints[$event->checkpoint][1][$event->participantId] = true;
            }

            if ($event->type === 'checkpoint.released') {
                $checkpoints[$event->checkpoint][2] = ($event->data['reason'] ?? null) === 'wait_ended'
                    ? 'released when no other participant came'
                    : 'released';
            }
        }

        $summary = ['ready '.count($ready).'/'.$expectedParticipants];
        $heldWrite = false;

        foreach ($checkpoints as [$checkpoint, $participants, $state]) {
            $summary[] = sprintf('%s %d/%d %s', $checkpoint, count($participants), $expectedParticipants, $state);
            $heldWrite = $heldWrite || str_starts_with($checkpoint, RacePlan::WRITE_HOLD_PREFIX);
        }

        if ($holdingWrites && ! $heldWrite) {
            $summary[] = 'no write to a table read before was held';
        }

        return implode('; ', $summary);
    }
}

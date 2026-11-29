<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Steps 3 and 4 of docs/five-minute-guide.md, executed inside a fresh
 * laravel/laravel skeleton by `composer skeleton:check`.
 */
final class OversellingRaceTest extends TestCase
{
    public function test_the_broken_endpoint_oversells_the_final_unit(): void
    {
        $this->seedFinalUnit();

        $result = race()
            ->participants(2)
            ->postJson('/api/oversell/broken')
            ->releaseWhenAllReach('oversell-read')
            ->run();

        $result
            ->assertAllFinished()
            ->assertNoTimeouts()
            ->assertNoWorkerFailures()
            ->assertStatusCount(201, 2)
            ->assertInvariant(
                fn () => DB::table('orders')->count() === 2
                    && (int) DB::table('products')->where('id', 1)->value('stock') === -1,
                'The controlled schedule must expose the oversell.',
            );
    }

    public function test_the_atomic_claim_prevents_overselling(): void
    {
        $this->seedFinalUnit();

        $result = race()
            ->participants(2)
            ->postJson('/api/oversell/fixed')
            ->releaseWhenAllReach('oversell-claim')
            ->run();

        $result
            ->assertAllFinished()
            ->assertStatusCount(201, 1)
            ->assertStatusCount(409, 1)
            ->assertInvariant(
                fn () => DB::table('orders')->count() === 1
                    && (int) DB::table('products')->where('id', 1)->value('stock') === 0,
                'Exactly one order may claim the final unit.',
            );
    }

    private function seedFinalUnit(): void
    {
        DB::table('orders')->delete();
        DB::table('products')->where('id', 1)->delete();
        DB::table('products')->insert(['id' => 1, 'stock' => 1]);
    }
}

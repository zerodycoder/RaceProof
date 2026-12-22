<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ParticipantRequestRaceTest extends TestCase
{
    public function test_participants_race_different_requests_and_every_method_reaches_the_application(): void
    {
        $script = __DIR__.'/../Fixtures/overselling-app/run-participant-requests.php';
        $process = new Process([PHP_BINARY, $script], dirname(__DIR__, 2), timeout: 120);
        $process->mustRun();

        /** @var array<string, mixed> $evidence */
        $evidence = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $context = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertCount(5, $evidence['broken'], $context);

        // Paying and cancelling are different endpoints that write the same
        // table, so both are held at the same write and both succeed.
        foreach ($evidence['broken'] as $run) {
            self::assertSame(['200' => 2], $run['statuses'], $context);
            self::assertSame(['p1' => ['paid' => true], 'p2' => ['cancelled' => true]], $run['bodies'], $context);
            self::assertSame(1, $run['payments'], $context);
            self::assertSame(1, $run['cancellations'], $context);
            self::assertSame([[
                'checkpoint' => 'write.orders.1',
                'reason' => 'all_reached',
                'reached' => 2,
                'expected' => 2,
            ]], $run['releases'], $context);
        }

        // Either action may win, but only one of them.
        self::assertSame(['200' => 1, '409' => 1], $evidence['fixed']['statuses'], $context);
        self::assertSame(1, $evidence['fixed']['payments'] + $evidence['fixed']['cancellations'], $context);

        // Its own request replaces the default payload and keeps the headers.
        self::assertSame([
            'p1' => $this->echoed('POST', 'post', ['from' => 'default'], 'shared'),
            'p2' => $this->echoed('GET', 'get', ['page' => '2'], 'shared'),
            'p3' => $this->echoed('PUT', 'put', ['from' => 'p3'], 'shared'),
            'p4' => $this->echoed('PATCH', 'patch', ['from' => 'p4'], 'shared'),
            'p5' => $this->echoed('DELETE', 'delete', [], 'shared'),
        ], $evidence['per_participant'], $context);

        foreach (['get' => ['page' => '2'], 'put' => null, 'patch' => null, 'delete' => null] as $method => $input) {
            $expected = $this->echoed(strtoupper($method), $method, $input ?? ['from' => 'race'], null);

            self::assertSame(['p1' => $expected, 'p2' => $expected], $evidence['shared'][$method], $context);
        }
    }

    /**
     * @param  array<string, string>  $input
     * @return array<string, mixed>
     */
    private function echoed(string $method, string $path, array $input, ?string $header): array
    {
        return ['method' => $method, 'path' => 'api/echo/'.$path, 'input' => $input, 'header' => $header];
    }
}

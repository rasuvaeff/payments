<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests;

use Nyholm\Psr7\Request;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\Psr18Transport;
use Rasuvaeff\Payments\ServerException;
use Rasuvaeff\Payments\Tests\Support\Sim\ClientFailure;
use Rasuvaeff\Payments\Tests\Support\Sim\FaultyResponseClient;
use Rasuvaeff\Payments\TransportException;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

/**
 * The connection to the provider breaks at every point of one exchange: the
 * request, the rewind of the body, the read of it. The caller sees a
 * `PaymentException` each time, and an error status keeps its own type.
 */
#[Test]
#[Covers(JsonResponseDecoder::class)]
#[Covers(Psr18Transport::class)]
final class ProviderAnswerFaultSweepTest
{
    #[DataSet([200, TransportException::class], 'a successful answer')]
    #[DataSet([503, ServerException::class], 'a server error')]
    public function aBrokenConnectionIsAPaymentException(int $status, string $whenTheBodyBreaks): void
    {
        $sweep = new FaultSweep(failures: [
            'connection lost' => static fn(string $operation): \RuntimeException => $operation === 'client.send'
                ? new ClientFailure('Connection lost')
                : new \RuntimeException('Connection lost'),
        ]);

        $report = $sweep->run(static function (Faults $faults) use ($status, $whenTheBodyBreaks): void {
            $client = new FaultyResponseClient(faults: $faults, status: $status, body: '{"id":"pay_1"}');
            $thrown = null;
            $payload = null;

            try {
                $payload = (new JsonResponseDecoder())->decode(
                    response: (new Psr18Transport(client: $client))->send(request: new Request('POST', 'https://api.example.test/payments')),
                );
            } catch (TransportException|ServerException $exception) {
                $thrown = $exception::class;
            }

            $expected = match (true) {
                \in_array('client.send', $faults->fired(), strict: true) => TransportException::class,
                $faults->fired() !== [] => $whenTheBodyBreaks,
                default => $status === 200 ? null : ServerException::class,
            };

            Assert::same($thrown, $expected);
            Assert::same($payload, $expected === null ? ['id' => 'pay_1'] : null);
        });

        Assert::same($report->operations, ['client.send', 'body.rewind', 'body.read']);
    }
}

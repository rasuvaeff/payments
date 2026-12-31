<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\Payments\QueuedWebhookEventAcceptance;
use Rasuvaeff\Payments\Tests\Support\Sim\LeasedWebhookEventStore;
use Rasuvaeff\Payments\Tests\Support\Sim\SimWebhookAdapter;
use Rasuvaeff\Payments\WebhookController;
use Rasuvaeff\Payments\WebhookProcessor;
use Rasuvaeff\Payments\WebhookProcessorRegistration;
use Rasuvaeff\Payments\WebhookProcessorRegistry;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Every call to the claim store and the queue fails in turn, and every pair
 * of them. A provider redelivers until its first 2xx, so an acknowledged
 * event must be in the queue, and each extra copy there needs a fault that
 * explains it.
 */
#[Test]
#[Covers(WebhookProcessor::class)]
#[Covers(WebhookController::class)]
#[Covers(QueuedWebhookEventAcceptance::class)]
final class WebhookFaultSweepTest
{
    private const int LEASE_SECONDS = 60;

    private const int REDELIVERIES = 5;

    public function anAcknowledgedEventIsQueued(): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults): void {
            $clock = new SimClock();
            $queued = new EffectLedger();
            $adapter = new SimWebhookAdapter(faults: $faults, queued: $queued);
            $factory = new Psr17Factory();
            $controller = new WebhookController(
                registry: new WebhookProcessorRegistry(processors: [new WebhookProcessorRegistration(
                    provider: SimWebhookAdapter::simProvider(),
                    processor: new WebhookProcessor(
                        validator: $adapter,
                        eventTypeExtractor: $adapter,
                        eventRecognizer: $adapter,
                        payloadMapper: $adapter,
                        eventStore: new LeasedWebhookEventStore(clock: $clock, faults: $faults, leaseSeconds: self::LEASE_SECONDS),
                        eventAcceptance: new QueuedWebhookEventAcceptance(queue: $adapter),
                    ),
                )]),
                responseFactory: $factory,
            );

            // The mapper is down for the first delivery, so release() is called too.
            foreach (['transient', ...array_fill(0, self::REDELIVERIES, 'ok')] as $mode) {
                $status = $controller->handle(
                    request: new ServerRequest('POST', '/webhooks/sim', [], 'evt_1|' . $mode),
                    provider: 'sim',
                )->getStatusCode();

                if ($status < 300) {
                    break;
                }

                Assert::same($status, 503);
                // The first redelivery comes at once and may meet an unfinished claim.
                $clock->advance($mode === 'transient' ? 0 : self::LEASE_SECONDS + 1);
            }

            Assert::same($status, 204);
            Assert::true($queued->count('evt_1') >= 1, 'an acknowledged event is in the queue');
            $explained = array_intersect($faults->fired(), ['enqueue', 'complete']);
            Assert::true($queued->count('evt_1') <= 1 + \count($explained), 'a copy needs a lost enqueue or complete to explain it');
        });

        Assert::same($report->operations, ['claim', 'release', 'enqueue', 'complete']);
    }
}

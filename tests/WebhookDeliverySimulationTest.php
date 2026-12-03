<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests;

use Rasuvaeff\Payments\Tests\Support\Sim\WebhookDeliveryMachine;
use Rasuvaeff\Payments\WebhookProcessor;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Deterministic simulation of a provider, HTTP workers and a leased claim
 * store around `WebhookProcessor` (rasuvaeff/property-testing-sim): see
 * `WebhookDeliveryMachine` for the model and the guarantee.
 */
#[Test]
#[Covers(WebhookProcessor::class)]
final class WebhookDeliverySimulationTest
{
    #[Property(runs: 300)]
    public function everyAcknowledgedEventIsQueued(RuleSequence $sequence): void
    {
        $machine = null;
        $sequence->run(static function () use (&$machine): WebhookDeliveryMachine {
            return $machine = new WebhookDeliveryMachine(
                respectLease: getenv('SIM_IGNORE_LEASE') === false,
                timeouts: getenv('SIM_NO_TIMEOUTS') === false,
                crashes: getenv('SIM_NO_CRASHES') === false,
                releaseFaults: getenv('SIM_NO_RELEASE_FAULTS') === false,
            );
        });
        \assert($machine instanceof WebhookDeliveryMachine);
        $machine->drain();
        Assert::true(actual: true);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function everyAcknowledgedEventIsQueuedGenerators(): array
    {
        return ['sequence' => Gen::rules(WebhookDeliveryMachine::class, minLength: 0, maxLength: (int) (getenv('SIM_MAX_LENGTH') ?: 30))];
    }
}

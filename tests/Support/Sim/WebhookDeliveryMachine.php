<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Rasuvaeff\Payments\InFlightWebhookEvent;
use Rasuvaeff\Payments\QueuedWebhookEventAcceptance;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookProcessor;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Sim\Completion;
use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\InFlight;
use Rasuvaeff\PropertyTesting\Sim\RetryingClient;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Precondition;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;

/**
 * A provider sending webhook events to a pool of HTTP workers that run
 * `WebhookProcessor` against a leased claim store.
 *
 * The provider is modelled, not the processor: it keeps redelivering an
 * event until one of the deliveries it is still waiting on answers 2xx, and
 * it stops for good on the first 2xx. A delivery is in flight while its
 * mapper runs (paused in `InFlight`); it then finishes, the provider times out
 * on it (and may redeliver while it still runs), or the worker dies.
 *
 * The guarantee checked after the drain: every event the provider saw
 * acknowledged was durably queued. Duplicates are allowed — the queue is
 * at-least-once by contract.
 *
 * `respectLease` keeps every in-flight delivery shorter than the lease (the
 * deployment rule "the lease outlives the slowest processing"); the provider
 * timeout is always shorter than the lease.
 */
final class WebhookDeliveryMachine
{
    public const int LEASE_SECONDS = 60;
    public const int PROVIDER_TIMEOUT_SECONDS = 10;

    private const array EVENTS = ['evt_1', 'evt_2'];

    public readonly Trace $trace;
    private readonly SimClock $clock;
    private readonly Faults $faults;
    private readonly EffectLedger $queued;
    private readonly WebhookProcessor $processor;

    /** @var array<string, true> */
    private array $sent = [];

    private readonly InFlight $inFlight;
    private readonly RetryingClient $provider;

    private int $deliveries = 0;

    public function __construct(
        private readonly bool $respectLease = true,
        private readonly bool $timeouts = true,
        private readonly bool $crashes = true,
        private readonly bool $releaseFaults = true,
    ) {
        $this->trace = new Trace();
        $this->clock = new SimClock(startSeconds: 0);
        $this->faults = new Faults();
        $this->queued = new EffectLedger();
        $this->inFlight = new InFlight();
        $this->provider = new RetryingClient(trace: $this->trace);
        $adapter = new SimWebhookAdapter(faults: $this->faults, queued: $this->queued);
        $this->processor = new WebhookProcessor(
            validator: $adapter,
            eventTypeExtractor: $adapter,
            eventRecognizer: $adapter,
            payloadMapper: $adapter,
            eventStore: new LeasedWebhookEventStore(clock: $this->clock, faults: $this->faults, leaseSeconds: self::LEASE_SECONDS),
            eventAcceptance: new QueuedWebhookEventAcceptance(queue: $adapter),
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function deliverGenerators(): array
    {
        return [
            'event' => Gen::intBetween(0, \count(self::EVENTS) - 1),
            'transient' => Gen::bool(),
        ];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function finishGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function timeOutGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function crashGenerators(): array
    {
        return ['n' => Gen::intBetween(0, 3)];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function advanceGenerators(): array
    {
        return ['seconds' => Gen::intBetween(1, 90)];
    }

    /**
     * The provider sends the event: the first time, or again while it has
     * no answer it is still waiting for and has seen no 2xx.
     */
    #[Rule]
    public function deliver(int $event, bool $transient): void
    {
        $id = self::EVENTS[$event];

        if (!$this->provider->wants($id, $this->inFlight)) {
            return;
        }

        $this->start($id, $transient ? 'transient' : 'ok');
    }

    #[Rule]
    #[Precondition('hasInFlight')]
    public function finish(int $n): void
    {
        $done = $this->inFlight->finish($n);
        \assert($done instanceof Completion);
        $this->answer($done);
    }

    /**
     * The provider stops waiting for a delivery that runs longer than its
     * timeout; the worker keeps running it.
     */
    #[Rule]
    #[Precondition('hasAwaited')]
    public function timeOut(int $n): void
    {
        if (!$this->timeouts) {
            return;
        }

        $abandoned = $this->inFlight->timeOut($n, now: $this->clock->seconds(), after: self::PROVIDER_TIMEOUT_SECONDS);

        if ($abandoned instanceof \Rasuvaeff\PropertyTesting\Sim\InFlightCall) {
            $this->trace->add(\sprintf('provider times out on %s', $abandoned->label));
        }
    }

    /**
     * The worker dies mid-request (SIGKILL, OOM, pod restart): no release,
     * the provider sees a reset connection.
     */
    #[Rule]
    #[Precondition('hasInFlight')]
    public function crash(int $n): void
    {
        if (!$this->crashes) {
            return;
        }

        $this->trace->add(\sprintf('worker running %s dies', $this->inFlight->crash($n)->label));
    }

    #[Rule]
    public function advance(int $seconds): void
    {
        $deadlines = $this->inFlight->deadlines(self::LEASE_SECONDS);
        $before = $this->clock->seconds();
        $this->respectLease ? $this->clock->advanceBefore($seconds, $deadlines) : $this->clock->advance($seconds);
        $this->trace->add(\sprintf('advance %ds (t=%d)', $this->clock->seconds() - $before, $this->clock->seconds()));
    }

    #[Rule]
    public function claimFails(): void
    {
        $this->arm('claim', FaultMode::Fail);
    }

    #[Rule]
    public function completeFails(): void
    {
        $this->arm('complete', FaultMode::Fail);
    }

    #[Rule]
    public function completeReplyLost(): void
    {
        $this->arm('complete', FaultMode::FailAfterWrite);
    }

    #[Rule]
    public function releaseFails(): void
    {
        if (!$this->releaseFaults) {
            return;
        }

        $this->arm('release', FaultMode::Fail);
    }

    #[Rule]
    public function enqueueFails(): void
    {
        $this->arm('enqueue', FaultMode::Fail);
    }

    #[Rule]
    public function enqueueReplyLost(): void
    {
        $this->arm('enqueue', FaultMode::FailAfterWrite);
    }

    public function hasInFlight(): bool
    {
        return !$this->inFlight->isEmpty();
    }

    public function hasAwaited(): bool
    {
        return $this->inFlight->hasAwaited();
    }

    /**
     * Faults off, every running request finishes, and the provider keeps
     * redelivering (healthy deliveries, leases run out in between) until it
     * has a 2xx for everything it sent. Then: was each acknowledged event
     * queued?
     */
    public function drain(): void
    {
        $this->faults->disarm();
        $this->trace->add('drain');

        (new Drain(maxRounds: 8))->run(
            settled: fn(): bool => $this->inFlight->isEmpty() && $this->provider->unanswered(array_keys($this->sent)) === [],
            step: function (): void {
                while (!$this->inFlight->isEmpty()) {
                    $this->finish(0);
                }

                $this->clock->advance(self::LEASE_SECONDS);

                foreach ($this->provider->unanswered(array_keys($this->sent)) as $id) {
                    $this->start($id, 'ok');

                    if (!$this->inFlight->isEmpty()) {
                        $this->finish($this->inFlight->count() - 1);
                    }
                }
            },
            trace: $this->trace,
        );

        $lost = $this->queued->missing(array_column($this->provider->answers(), 'key'));

        if ($lost !== []) {
            throw new SimulationViolation(
                \sprintf('Acknowledged to the provider but never queued: %s', implode(', ', $lost)),
                $this->trace,
            );
        }
    }

    /**
     * @param non-empty-string $id
     */
    private function start(string $id, string $mode): void
    {
        $this->sent[$id] = true;
        $label = \sprintf('#%d %s (%s)', ++$this->deliveries, $id, $mode);
        $done = $this->inFlight->start($id, fn(): object => $this->processor->process(new WebhookInput(
            rawBody: $id . '|' . $mode,
            provider: SimWebhookAdapter::simProvider(),
        )), now: $this->clock->seconds(), label: $label);

        if (!$done instanceof \Rasuvaeff\PropertyTesting\Sim\Completion) {
            $this->trace->add(\sprintf('deliver %s, in flight', $label));

            return;
        }

        $this->trace->add(\sprintf('deliver %s%s', $label, match (true) {
            $done->failed() => '',
            $done->value instanceof InFlightWebhookEvent => ' → in flight elsewhere',
            default => ' → replayed',
        }));
        $this->answer($done);
    }

    /**
     * The status `WebhookController` gives the outcome: every outcome the
     * processor returns here is a 204 except an event still in flight
     * elsewhere, which stays retryable (WebhookControllerTest pins the map),
     * and an exception, which is a 503.
     */
    private function answer(Completion $done): void
    {
        $status = $done->failed() || $done->value instanceof InFlightWebhookEvent ? 503 : 204;
        $this->trace->add(\sprintf('%s %d %s', $done->call->label, $status, $done->call->awaited ? 'provider sees' : 'nobody waits for'));
        $this->provider->receive($done, final: $status === 204, answer: (string) $status);
    }

    private function arm(string $operation, FaultMode $mode): void
    {
        $this->faults->arm($operation, $mode);
        $this->trace->add(\sprintf('next %s %s', $operation, $mode === FaultMode::Fail ? 'fails' : 'loses its reply'));
    }
}

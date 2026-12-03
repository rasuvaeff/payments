<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\WebhookEventQueueInterface;
use Rasuvaeff\Payments\WebhookEventRecognizerInterface;
use Rasuvaeff\Payments\WebhookEventTypeExtractorInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookPayloadMapperInterface;
use Rasuvaeff\Payments\WebhookValidatorInterface;
use Rasuvaeff\Payments\ValidWebhook;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * A stateless provider adapter for the delivery simulation: the body is
 * `<event id>|<mode>`, `ok` or `transient` (the mapper fails). Mapping is
 * where a delivery is "in flight": inside a Fiber the mapper suspends, and
 * the machine decides when the request finishes, times out or dies. The
 * queue records into an effect ledger behind the `enqueue` fault point.
 */
final readonly class SimWebhookAdapter implements WebhookValidatorInterface, WebhookEventTypeExtractorInterface, WebhookEventRecognizerInterface, WebhookPayloadMapperInterface, WebhookEventQueueInterface
{
    public function __construct(
        private Faults $faults,
        private EffectLedger $queued,
    ) {}

    public static function simProvider(): PaymentProvider
    {
        return new PaymentProvider(value: 'sim');
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return self::simProvider();
    }

    #[\Override]
    public function validate(WebhookInput $input): ValidWebhook|InvalidWebhook
    {
        [$id] = explode('|', $input->rawBody, 2);
        \assert($id !== '');

        return new ValidWebhook(providerEventId: $id);
    }

    #[\Override]
    public function extract(WebhookInput $input): string
    {
        return 'payment.succeeded';
    }

    #[\Override]
    public function recognize(string $providerEventType): ProviderEventType
    {
        return new ProviderEventType(provider: self::simProvider(), name: $providerEventType);
    }

    #[\Override]
    public function map(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        [$id, $mode] = explode('|', $input->rawBody, 2);
        \assert($id !== '');

        if (\Fiber::getCurrent() instanceof \Fiber) {
            \Fiber::suspend();
        }

        if ($mode === 'transient') {
            throw new \RuntimeException('Mapper unavailable');
        }

        return new ObservedPaymentEvent(
            providerEventId: $id,
            type: $type,
            payment: new PaymentReference(provider: self::simProvider(), id: 'pay_' . $id),
            state: PaymentState::Succeeded,
            rawStatus: 'succeeded',
            occurredAt: new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );
    }

    #[\Override]
    public function enqueue(ObservedPaymentEvent $event): void
    {
        $this->faults->around('enqueue', function () use ($event): void {
            $this->queued->record($event->providerEventId);
        });
    }
}

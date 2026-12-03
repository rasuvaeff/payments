<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments;

use Rasuvaeff\Payments\Internal\Utf8Text;
use Rasuvaeff\Payments\Internal\WebhookLimits;

/**
 * Validates, claims, maps and durably accepts provider webhook events.
 *
 * Every outcome of `process()` is final for the claimed event id and completes
 * the claim — including the ones that ignore the event (unknown, unsupported,
 * rejected), because repeating them would produce the same verdict. Only a
 * thrown exception releases the claim, which is what makes the delivery
 * retryable. The two outcomes that never held the claim — a replay of a
 * completed event and an event another attempt is still processing — touch
 * the store no further; only the replay is an acknowledgement.
 *
 * The claim token returned by the store is threaded unchanged to both
 * finalisers, so a claim revoked by lease expiry cannot be finalised by the
 * stalled worker that lost it.
 *
 * @api
 */
final readonly class WebhookProcessor implements WebhookProcessorInterface
{
    public function __construct(
        private WebhookValidatorInterface $validator,
        private WebhookEventTypeExtractorInterface $eventTypeExtractor,
        private WebhookEventRecognizerInterface $eventRecognizer,
        private WebhookPayloadMapperInterface $payloadMapper,
        private WebhookEventStoreInterface $eventStore,
        private WebhookEventAcceptanceInterface $eventAcceptance,
    ) {}

    #[\Override]
    public function process(
        WebhookInput $input,
    ): ProcessedWebhook|WebhookValidationFailed|UnknownWebhookEvent|UnsupportedWebhookEvent|RejectedWebhookEvent|ReplayedWebhookEvent|InFlightWebhookEvent {
        if ($this->validator->provider()->value !== $input->provider->value) {
            return new WebhookValidationFailed(
                reason: 'Webhook validator does not support the requested provider',
            );
        }

        $validation = $this->validator->validate(input: $input);

        if ($validation instanceof InvalidWebhook) {
            return new WebhookValidationFailed(reason: $validation->reason);
        }

        $providerEventId = $validation->providerEventId;

        $token = $this->eventStore->claim(provider: $input->provider, providerEventId: $providerEventId);

        if ($token === WebhookClaimState::Completed) {
            return new ReplayedWebhookEvent(providerEventId: $providerEventId);
        }

        // Not ours and not finished: neither complete nor release it, and do
        // not acknowledge — the attempt holding it may still lose the event.
        if ($token === WebhookClaimState::InFlight) {
            return new InFlightWebhookEvent(providerEventId: $providerEventId);
        }

        try {
            $result = $this->processClaimed(input: $input, providerEventId: $providerEventId);
        } catch (\Throwable $exception) {
            try {
                $this->eventStore->release(provider: $input->provider, providerEventId: $providerEventId, token: $token);
            } catch (\Throwable $releaseFailure) {
                // The store failure is the secondary fault: losing the original
                // one would hide why processing failed from both the log and
                // the controller's HTTP mapping.
                throw new \RuntimeException(
                    'Releasing the webhook claim failed: ' . $releaseFailure->getMessage(),
                    (int) $exception->getCode(),
                    previous: $exception,
                );
            }

            throw $exception;
        }

        $this->eventStore->complete(provider: $input->provider, providerEventId: $providerEventId, token: $token);

        return $result;
    }

    /**
     * @param non-empty-string $providerEventId
     */
    private function processClaimed(
        WebhookInput $input,
        string $providerEventId,
    ): ProcessedWebhook|UnknownWebhookEvent|UnsupportedWebhookEvent|RejectedWebhookEvent {
        $rawEventType = $this->eventTypeExtractor->extract(input: $input);

        if ($rawEventType === null || trim($rawEventType) === '') {
            return new UnknownWebhookEvent(providerEventId: $providerEventId);
        }

        if (strlen($rawEventType) > WebhookLimits::PROVIDER_EVENT_TYPE) {
            return new UnknownWebhookEvent(providerEventId: $providerEventId);
        }

        $eventType = $this->eventRecognizer->recognize(providerEventType: $rawEventType);

        if (!$eventType instanceof ProviderEventType) {
            return new UnknownWebhookEvent(
                providerEventId: $providerEventId,
                providerEventType: $rawEventType,
            );
        }

        if ($eventType->provider->value !== $input->provider->value) {
            // Deliberately an exception, not a RejectedWebhookEvent: a provider
            // mismatch is a wiring fault of the adapter, identical on every
            // redelivery. Answering 204 would let a mis-wired adapter drop live
            // events in silence, so the delivery is left retryable and loud.
            throw new \LogicException('Recognized webhook event type uses another provider');
        }

        try {
            $event = $this->payloadMapper->map(input: $input, type: $eventType);
        } catch (UnsupportedWebhookEventException $exception) {
            return new UnsupportedWebhookEvent(
                providerEventId: $providerEventId,
                type: $eventType,
                reason: $this->reason(message: $exception->getMessage(), fallback: 'Webhook event is unsupported'),
            );
        } catch (MalformedResponseException $exception) {
            return new RejectedWebhookEvent(
                providerEventId: $providerEventId,
                reason: $this->reason(message: $exception->getMessage(), fallback: 'Webhook payload cannot be mapped'),
                type: $eventType,
            );
        }

        $this->assertMappedEvent(event: $event, eventType: $eventType, providerEventId: $providerEventId);
        $this->eventAcceptance->accept(event: $event);

        return new ProcessedWebhook(
            event: $event,
            acknowledgementPolicy: $this->eventAcceptance->policy(),
        );
    }

    /**
     * The message is the mapper's, and a mapper may echo payload text into
     * it. The outcome constructors refuse a blank reason and one over the
     * byte cap; letting either through would turn a terminal verdict into an
     * exception — the claim released, the delivery answered 503 and the same
     * payload redelivered forever.
     */
    private function reason(string $message, string $fallback): string
    {
        $reason = Utf8Text::truncate(value: $message, maximumBytes: WebhookLimits::REASON);

        return trim($reason) !== '' ? $reason : $fallback;
    }

    /**
     * @param non-empty-string $providerEventId
     */
    private function assertMappedEvent(
        ObservedPaymentEvent $event,
        ProviderEventType $eventType,
        string $providerEventId,
    ): void {
        if ($event->providerEventId !== $providerEventId) {
            throw new \LogicException('Mapped webhook event id does not match validated event id');
        }

        if ($event->type->provider->value !== $eventType->provider->value || $event->type->name !== $eventType->name) {
            throw new \LogicException('Mapped webhook event type does not match recognized event type');
        }
    }
}

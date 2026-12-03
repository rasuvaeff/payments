<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\WebhookClaimState;
use Rasuvaeff\Payments\WebhookClaimToken;
use Rasuvaeff\Payments\WebhookEventStoreInterface;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\SimClock;

/**
 * The store the README and the cookbook describe: a claim per event id with
 * a lease on virtual time and a fresh token per claim, finalisers fenced by
 * that token, a completed claim never handed out again. Every call passes a
 * one-shot fault point named after it.
 */
final class LeasedWebhookEventStore implements WebhookEventStoreInterface
{
    /** @var array<string, array{token: WebhookClaimToken, expiresAt: int}> */
    public array $claims = [];

    /** @var array<string, true> */
    public array $completed = [];

    public function __construct(
        private readonly SimClock $clock,
        private readonly Faults $faults,
        private readonly int $leaseSeconds,
    ) {}

    #[\Override]
    public function claim(PaymentProvider $provider, string $providerEventId): WebhookClaimToken|WebhookClaimState
    {
        return $this->faults->around('claim', function () use ($providerEventId): WebhookClaimToken|WebhookClaimState {
            $live = $this->claims[$providerEventId] ?? null;

            if (isset($this->completed[$providerEventId])) {
                return WebhookClaimState::Completed;
            }

            if ($live !== null && $this->clock->seconds() < $live['expiresAt']) {
                return WebhookClaimState::InFlight;
            }

            $token = WebhookClaimToken::generate();
            $this->claims[$providerEventId] = ['token' => $token, 'expiresAt' => $this->clock->seconds() + $this->leaseSeconds];

            return $token;
        });
    }

    #[\Override]
    public function complete(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $this->faults->around('complete', function () use ($providerEventId, $token): void {
            if ($this->owns($providerEventId, $token)) {
                unset($this->claims[$providerEventId]);
                $this->completed[$providerEventId] = true;
            }
        });
    }

    #[\Override]
    public function release(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $this->faults->around('release', function () use ($providerEventId, $token): void {
            if ($this->owns($providerEventId, $token)) {
                unset($this->claims[$providerEventId]);
            }
        });
    }

    private function owns(string $providerEventId, WebhookClaimToken $token): bool
    {
        return isset($this->claims[$providerEventId]) && $this->claims[$providerEventId]['token']->equals($token);
    }
}

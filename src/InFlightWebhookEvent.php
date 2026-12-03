<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments;

use Rasuvaeff\Payments\Internal\Assert;
use Rasuvaeff\Payments\Internal\WebhookLimits;

/**
 * Another attempt holds a live, unfinished claim on this event.
 *
 * Not an acknowledgement: that attempt may still fail or die, and only a
 * retry after it completes (a replay) or after its lease expires (a fresh
 * claim) settles the event. `WebhookController` answers it with 503.
 *
 * @api
 */
final readonly class InFlightWebhookEvent implements WebhookProcessingResult
{
    /** @var non-empty-string */
    public string $providerEventId;

    public function __construct(string $providerEventId)
    {
        Assert::nonBlank(
            value: $providerEventId,
            name: 'Provider event id',
            maximumLength: WebhookLimits::PROVIDER_EVENT_ID,
        );

        $this->providerEventId = $providerEventId;
    }
}

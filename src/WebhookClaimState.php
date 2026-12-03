<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments;

/**
 * Why `WebhookEventStoreInterface::claim()` handed out no token.
 *
 * The two answers ask the provider for opposite things. `Completed` means the
 * event was durably accepted, so the delivery is acknowledged and the provider
 * stops. `InFlight` means another attempt holds a live claim that has not
 * completed: that attempt may still fail, release, or die without a trace, so
 * the delivery must stay retryable until it either completes or its lease runs
 * out and the event can be claimed again.
 *
 * The costs are not symmetric. A wrong `InFlight` costs the provider one more
 * retry; a wrong `Completed` loses the event for good. A store answers
 * `Completed` only when it knows the claim was completed, and `InFlight` in
 * every other case — including a failed insert followed by a re-read that no
 * longer finds the row.
 *
 * @api
 */
enum WebhookClaimState
{
    case Completed;
    case InFlight;
}

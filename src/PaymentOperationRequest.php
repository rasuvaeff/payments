<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments;

use Rasuvaeff\Payments\Internal\Assert;

/**
 * Request for confirm or cancel operations.
 *
 * `returnUrl` matters for a confirmation only: a payment confirmed on the
 * server may answer with a redirect (3-D Secure), and this is where the
 * provider sends the customer back. A cancellation ignores it.
 *
 * @api
 */
final readonly class PaymentOperationRequest
{
    private const int IDEMPOTENCY_KEY_MAXIMUM_LENGTH = 255;
    private const int URL_MAXIMUM_LENGTH = 2048;

    /** @var non-empty-string|null */
    public ?string $idempotencyKey;

    /** @var non-empty-string|null */
    public ?string $returnUrl;

    public function __construct(
        public OperationId $operationId,
        public PaymentReference $payment,
        ?string $idempotencyKey = null,
        ?string $returnUrl = null,
    ) {
        if ($idempotencyKey !== null) {
            Assert::headerToken(value: $idempotencyKey, name: 'Idempotency key', maximumLength: self::IDEMPOTENCY_KEY_MAXIMUM_LENGTH);
        }

        if ($returnUrl !== null) {
            Assert::absoluteUrl(value: $returnUrl, name: 'Return URL', maximumLength: self::URL_MAXIMUM_LENGTH);
        }

        $this->idempotencyKey = $idempotencyKey;
        $this->returnUrl = $returnUrl;
    }
}

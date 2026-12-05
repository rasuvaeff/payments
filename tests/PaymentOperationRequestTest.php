<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests;

use Rasuvaeff\Payments\PaymentOperationRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(PaymentOperationRequest::class)]
final class PaymentOperationRequestTest
{
    public function carriesStableAttemptKey(): void
    {
        $request = new PaymentOperationRequest(
            operationId: Fixtures::operation(),
            payment: Fixtures::payment(),
            idempotencyKey: 'cancel-checkout-123-stripe-1',
        );

        Assert::same($request->idempotencyKey, 'cancel-checkout-123-stripe-1');
    }

    public function carriesNoReturnUrlByDefault(): void
    {
        $request = new PaymentOperationRequest(operationId: Fixtures::operation(), payment: Fixtures::payment());

        Assert::null($request->returnUrl);
        Assert::null($request->idempotencyKey);
    }

    public function keepsTheReturnUrlVerbatim(): void
    {
        $request = new PaymentOperationRequest(
            operationId: Fixtures::operation(),
            payment: Fixtures::payment(),
            returnUrl: 'https://shop.test/orders/42/return?step=3ds',
        );

        Assert::same($request->returnUrl, 'https://shop.test/orders/42/return?step=3ds');
    }

    public function acceptsAReturnUrlOfExactlyTheMaximumLength(): void
    {
        $url = 'https://shop.test/' . str_repeat('a', 2030);

        Assert::same(
            (new PaymentOperationRequest(operationId: Fixtures::operation(), payment: Fixtures::payment(), returnUrl: $url))->returnUrl,
            $url,
        );
    }

    #[DataProvider('invalidReturnUrlProvider')]
    public function rejectsAnInvalidReturnUrl(string $url): void
    {
        try {
            new PaymentOperationRequest(operationId: Fixtures::operation(), payment: Fixtures::payment(), returnUrl: $url);
        } catch (\InvalidArgumentException $e) {
            Assert::same(
                $e->getMessage(),
                'Return URL must be an absolute URL of at most 2048 bytes without control characters or spaces',
            );

            return;
        }

        Assert::fail('an exception was expected');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidReturnUrlProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['/orders/42/return'];
        yield 'trailing newline' => ["https://shop.test/return\n"];
        yield 'one byte over the maximum' => ['https://shop.test/' . str_repeat('a', 2031)];
    }

    public function rejectsEmptyIdempotencyKey(): void
    {
        Expect::exception(\InvalidArgumentException::class);
        new PaymentOperationRequest(operationId: Fixtures::operation(), payment: Fixtures::payment(), idempotencyKey: '');
    }

    /**
     * The key is forwarded verbatim into an `Idempotency-Key` header. A value
     * carrying a line break or a control byte is refused here, at the boundary
     * that owns it, instead of surfacing later as a PSR-7 transport error that
     * names neither the field nor the request.
     *
     * @param non-empty-string $key
     */
    #[DataProvider('headerUnsafeKeyProvider')]
    public function rejectsHeaderUnsafeIdempotencyKeys(string $key): void
    {
        Expect::exception(\InvalidArgumentException::class);
        new PaymentOperationRequest(operationId: Fixtures::operation(), payment: Fixtures::payment(), idempotencyKey: $key);
    }

    /** @return iterable<string, array{string}> */
    public static function headerUnsafeKeyProvider(): iterable
    {
        yield 'carriage return' => ["key\r\nX-Injected: 1"];
        yield 'newline' => ["key\nvalue"];
        yield 'null byte' => ["key\0value"];
        yield 'space' => ['key value'];
        yield 'delete byte' => ["key\x7Fvalue"];
    }

}

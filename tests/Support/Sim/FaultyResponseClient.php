<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * An HTTP client that hands the answer out before its body has arrived, the
 * way a streaming PSR-18 client does: the request and the reads of the body
 * are separate fault points.
 */
final readonly class FaultyResponseClient implements ClientInterface
{
    public function __construct(
        private Faults $faults,
        private int $status,
        private string $body,
    ) {}

    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->faults->around(
            'client.send',
            fn(): ResponseInterface => new Response($this->status, [], new FaultyStream(inner: Stream::create($this->body), faults: $this->faults)),
        );
    }
}

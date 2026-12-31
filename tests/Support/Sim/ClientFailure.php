<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Psr\Http\Client\ClientExceptionInterface;

final class ClientFailure extends \RuntimeException implements ClientExceptionInterface {}

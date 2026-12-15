<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Support;

use FChubCustomerPortal\FluentCart\RestResult;
use FChubCustomerPortal\FluentCart\RestTransport;

/** Records every call and answers from a route → result table. */
final class FakeTransport implements RestTransport
{
    /** @var list<array{string, array<string, scalar>}> */
    public array $calls = [];

    /** @param array<string, RestResult> $answers */
    public function __construct(private array $answers)
    {
    }

    public function get(string $route, array $query): RestResult
    {
        $this->calls[] = [$route, $query];

        return $this->answers[$route] ?? new RestResult(404, ['message' => 'No route']);
    }
}

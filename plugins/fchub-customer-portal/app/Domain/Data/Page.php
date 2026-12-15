<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/**
 * One page of a FluentCart list endpoint.
 *
 * @template T
 */
final readonly class Page
{
    /** @param list<T> $items */
    private function __construct(public array $items, public int $total, public int $currentPage, public int $lastPage)
    {
    }

    /**
     * @template U
     * @param callable(Fields): U $map
     * @return self<U>
     */
    public static function fromApi(Fields $f, callable $map): self
    {
        return new self(
            array_map($map, $f->list('data')),
            $f->int('total'),
            max(1, $f->int('current_page')),
            max(1, $f->int('last_page')), // downloads answers 0 when empty
        );
    }

    public function hasNext(): bool
    {
        return $this->currentPage < $this->lastPage;
    }

    public function hasPrevious(): bool
    {
        return $this->currentPage > 1;
    }
}

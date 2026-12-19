<?php

declare(strict_types=1);

namespace FchubThankYou\Tests\Unit\Domain\Services;

use FchubThankYou\Domain\Services\OrderProductResolver;
use PHPUnit\Framework\TestCase;

final class OrderProductResolverTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (! class_exists(\FluentCart\App\Models\OrderTransaction::class)) {
            eval(<<<'PHP'
                namespace FluentCart\App\Models;

                final class OrderTransaction
                {
                    public static ?object $nextTransaction = null;

                    public static function query(): object
                    {
                        return new class () {
                            public function where(string $column, mixed $value): self
                            {
                                return $this;
                            }

                            public function with(string $relation): self
                            {
                                return $this;
                            }

                            public function first(): ?object
                            {
                                return OrderTransaction::$nextTransaction;
                            }
                        };
                    }
                }
            PHP);
        }
    }

    protected function tearDown(): void
    {
        \FluentCart\App\Models\OrderTransaction::$nextTransaction = null;
    }

    public function testCastsPluckedStringPostIdsToUniqueIntList(): void
    {
        \FluentCart\App\Models\OrderTransaction::$nextTransaction = (object) [
            'order' => (object) [
                'order_items' => new class (['42', 42, '7', '0', 0, '-5', '', '105']) {
                    /** @param list<int|string> $ids */
                    public function __construct(private array $ids)
                    {
                    }

                    public function pluck(string $key): self
                    {
                        return $this;
                    }

                    public function unique(): self
                    {
                        return $this;
                    }

                    public function values(): self
                    {
                        return $this;
                    }

                    /** @return list<int|string> */
                    public function toArray(): array
                    {
                        return $this->ids;
                    }
                },
            ],
        ];

        $resolver = new OrderProductResolver();

        self::assertSame([42, 7, 105], $resolver->fromTransactionHash('tx-uuid-1'));
    }

    public function testReturnsEmptyListWhenTransactionOrOrderMissing(): void
    {
        $resolver = new OrderProductResolver();

        \FluentCart\App\Models\OrderTransaction::$nextTransaction = null;
        self::assertSame([], $resolver->fromTransactionHash('missing'));

        \FluentCart\App\Models\OrderTransaction::$nextTransaction = (object) ['order' => null];
        self::assertSame([], $resolver->fromTransactionHash('no-order'));
    }
}

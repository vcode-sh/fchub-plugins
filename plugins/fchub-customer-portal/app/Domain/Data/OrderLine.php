<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class OrderLine
{
    /** @param list<array{label: string, value: string}> $metaLines */
    private function __construct(
        public string $title,
        public string $variationTitle,
        public int $quantity,
        public Money $unitPrice,
        public Money $lineTotal,
        public string $image,
        public string $url,
        public array $metaLines,
    ) {
    }

    public static function fromApi(Fields $f, string $currency): self
    {
        $isFee = $f->optionalString('payment_type') === 'fee';
        $title = $f->string('post_title');

        return new self(
            $isFee && $title === '' ? $f->string('title') : $title,
            $f->optionalString('variation_display_title'),
            $f->int('quantity'),
            new Money($f->int('unit_price'), $currency),
            new Money($f->int($isFee ? 'subtotal' : 'line_total'), $currency),
            $f->optionalString('image'),
            $f->optionalString('url'),
            array_map(
                static fn (Fields $meta): array => ['label' => $meta->string('label'), 'value' => $meta->string('value')],
                $f->list('meta_lines'),
            ),
        );
    }
}

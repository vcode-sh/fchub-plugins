<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

final readonly class Download
{
    private function __construct(public string $title, public string $fileSize, public string $url)
    {
    }

    public static function fromApi(Fields $f): self
    {
        return new self($f->string('title'), $f->optionalString('file_size'), $f->string('download_url'));
    }
}

<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

interface RedsysSettingsSelfCheckHttpClientInterface
{
    /**
     * @param array<string, mixed> $args
     */
    public function get(string $url, array $args = []): RedsysSettingsSelfCheckHttpResponse;
}

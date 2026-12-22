<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysGatewayFields
{
    /**
     * @param string|array<string, mixed> $listenerUrlOrDiagnostics
     * @param array<string, mixed> $diagnostics
     * @return array<string, array<string, mixed>>
     */
    public static function build(string|array $listenerUrlOrDiagnostics, array $diagnostics = []): array
    {
        return array_merge(
            RedsysGatewayNoticeFieldSection::build($listenerUrlOrDiagnostics, $diagnostics),
            RedsysGatewayCredentialFieldSection::build($listenerUrlOrDiagnostics, $diagnostics),
            RedsysGatewayCheckoutFieldSection::build(),
            RedsysGatewayNoticeFieldSection::buildDiagnosticsOnly($listenerUrlOrDiagnostics, $diagnostics)
        );
    }
}

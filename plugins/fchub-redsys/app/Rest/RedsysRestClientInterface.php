<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

interface RedsysRestClientInterface
{
    public function send(RedsysRestRequest $request): RedsysRestHttpResponse;
}

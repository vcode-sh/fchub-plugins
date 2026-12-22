<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRefundResponseVerifier
{
    public function __construct(
        private readonly RedsysRestConfiguration $configuration,
        private readonly RedsysRestSigner $signer = new RedsysRestSigner(),
        private readonly RedsysRefundResponseEnvelopeReader $envelopeReader = new RedsysRefundResponseEnvelopeReader(),
        private readonly RedsysRefundResponsePayloadReader $payloadReader = new RedsysRefundResponsePayloadReader()
    ) {
    }

    public function verify(RedsysRefundRequest $request, RedsysRestHttpResponse $response): RedsysRefundResult
    {
        $envelope = $this->envelopeReader->read($response);
        if ($envelope->signatureVersion !== $this->configuration->signatureVersion()) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new RedsysRestResponseException(
                sprintf('Unexpected Redsys REST signature version: %s.', $envelope->signatureVersion)
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        try {
            $signatureIsValid = $this->signer->verify(
                $this->configuration->signatureKey(),
                $envelope->merchantParameters,
                $envelope->signature
            );
        } catch (\InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestResponseException('Invalid Redsys REST merchant parameters.', 0, $exception);
        }

        if (!$signatureIsValid) {
            throw new RedsysRestResponseException('Redsys REST response signature validation failed.');
        }

        $payload = $this->payloadReader->read($envelope->merchantParameters);
        $this->assertHttpStatusSuccessful($response);
        $this->assertTransactionTypeIfPresent($payload);
        (new RedsysRefundResponseMatcher($this->configuration))->assertMatches($request, $payload);

        return new RedsysRefundResult(
            $response->statusCode(),
            $payload->orderReference,
            $payload->amount,
            $payload->currency,
            $payload->responseCode,
            $payload->merchantCode,
            $payload->terminal,
            $payload->authorisationCode,
            $payload->payload
        );
    }

    private function assertHttpStatusSuccessful(RedsysRestHttpResponse $response): void
    {
        if ($response->statusCode() >= 200 && $response->statusCode() < 300) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
        throw new RedsysRestResponseException(
            sprintf('Redsys REST response returned HTTP status %d.', $response->statusCode())
        );
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    private function assertTransactionTypeIfPresent(RedsysRefundResponsePayload $payload): void
    {
        foreach (['Ds_TransactionType', 'DS_TRANSACTIONTYPE'] as $key) {
            if (!array_key_exists($key, $payload->payload)) {
                continue;
            }

            $value = $payload->payload[$key];
            if ($value === null) {
                continue;
            }

            if (!is_scalar($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
                throw new RedsysRestResponseException('Invalid Redsys response field: ' . $key . '.');
            }

            if (trim((string) $value) !== '3') {
                throw new RedsysRestResponseException('Redsys refund response transaction type does not match the request.');
            }

            return;
        }
    }
}

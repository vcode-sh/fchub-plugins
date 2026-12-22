<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

final class RedsysResponseCodes
{
    public static function isPaymentAuthorised(string $responseCode): bool
    {
        $normalized = self::normalize($responseCode);

        return $normalized >= 0 && $normalized <= 99;
    }

    public static function isRefundAuthorised(string $responseCode): bool
    {
        return self::normalize($responseCode) === 900;
    }

    public static function isCancellationAuthorised(string $responseCode): bool
    {
        return self::normalize($responseCode) === 400;
    }

    /**
     * Soft declines where a scheduled MIT retry with a fresh Ds_Order can legitimately succeed.
     */
    public static function isRecoverableDecline(string $responseCode): bool
    {
        return in_array(self::normalize($responseCode), [116, 909, 912, 9912, 9997], true);
    }

    public static function normalize(string $responseCode): int
    {
        $responseCode = trim($responseCode);

        if ($responseCode === '' || preg_match('/\A\d{1,4}\z/', $responseCode) !== 1) {
            return -1;
        }

        return (int) ltrim($responseCode, '0');
    }

    public static function describe(string $responseCode): string
    {
        $responseCode = strtoupper(trim($responseCode));

        if ($responseCode === '') {
            return __('No Redsys response code has been recorded yet.', 'fchub-redsys');
        }

        if (self::isPaymentAuthorised($responseCode)) {
            return __('Payment authorised by Redsys.', 'fchub-redsys');
        }

        $normalized = self::normalize($responseCode);
        $lookupKey = $normalized >= 0
            ? str_pad((string) $normalized, 4, '0', STR_PAD_LEFT)
            : $responseCode;

        /* translators: %s: Redsys response code. */
        $unknown = __('Redsys declined or rejected the operation (code %s).', 'fchub-redsys');

        return self::explanations()[$lookupKey] ?? sprintf($unknown, $responseCode);
    }

    /**
     * Looked up on every call, never stored, so the text follows the language of the request.
     *
     * @return array<int|string, string>
     */
    private static function explanations(): array
    {
        return [
            '0101' => __('Card expired. Please use a valid card or another payment method.', 'fchub-redsys'),
            '0102' => __('Card is temporarily blocked or suspected of fraud by the issuing bank.', 'fchub-redsys'),
            '0104' => __('Operation not permitted for this card. Please try another card or payment method.', 'fchub-redsys'),
            '0106' => __('PIN attempt limit exceeded.', 'fchub-redsys'),
            '0116' => __('Insufficient funds on the card.', 'fchub-redsys'),
            '0118' => __('Card is not registered or not valid.', 'fchub-redsys'),
            '0125' => __('Card is not active or not effective yet.', 'fchub-redsys'),
            '0129' => __('Incorrect security code (CVV2/CVC2) or PIN.', 'fchub-redsys'),
            '0180' => __('Card is not supported by this payment terminal.', 'fchub-redsys'),
            '0184' => __('Cardholder authentication (3D Secure) failed.', 'fchub-redsys'),
            '0190' => __('Payment declined by the issuing bank without a specific reason.', 'fchub-redsys'),
            '0191' => __('Incorrect card expiry date.', 'fchub-redsys'),
            '0195' => __('Strong Customer Authentication (3D Secure) is required for this payment.', 'fchub-redsys'),
            '0202' => __('Card is temporarily blocked by the issuing bank.', 'fchub-redsys'),
            '0400' => __('Cancellation authorised by Redsys.', 'fchub-redsys'),
            '0900' => __('Refund or confirmation authorised by Redsys.', 'fchub-redsys'),
            '0904' => __('Merchant configuration is not valid for this operation.', 'fchub-redsys'),
            '0909' => __('Redsys system error. Please try again in a moment.', 'fchub-redsys'),
            '0912' => __('Issuing bank is unavailable. Please try again shortly.', 'fchub-redsys'),
            '0913' => __('Duplicate order reference received by Redsys. Please retry checkout.', 'fchub-redsys'),
            '0950' => __('Refund operation is not permitted for this transaction or terminal.', 'fchub-redsys'),
            '9064' => __('Invalid card number length.', 'fchub-redsys'),
            '9078' => __('This payment method is not available for the card or terminal.', 'fchub-redsys'),
            '9093' => __('Card does not exist or card number is invalid.', 'fchub-redsys'),
            '9094' => __('Payment rejected by international card networks.', 'fchub-redsys'),
            '9104' => __('Merchant requires 3D Secure, but this card is not enrolled for secure online purchases.', 'fchub-redsys'),
            '9218' => __('Secure online payments are not enabled on this Redsys terminal.', 'fchub-redsys'),
            '9253' => __('Card check digit is invalid.', 'fchub-redsys'),
            '9256' => __('Pre-authorisations are not allowed on this terminal.', 'fchub-redsys'),
            '9257' => __('Card does not support pre-authorisations.', 'fchub-redsys'),
            '9261' => __('Transaction exceeded the terminal security limit.', 'fchub-redsys'),
            '9593' => __('Authentication failed or the cardholder challenge was rejected.', 'fchub-redsys'),
            '9912' => __('Issuing bank is unavailable. Please try again shortly.', 'fchub-redsys'),
            '9913' => __('Error in confirmation sent by the merchant to Redsys.', 'fchub-redsys'),
            '9914' => __('Merchant returned a negative confirmation to Redsys.', 'fchub-redsys'),
            '9915' => __('The payment was cancelled on the Redsys checkout page.', 'fchub-redsys'),
            '9928' => __('Deferred authorisation was cancelled automatically by Redsys.', 'fchub-redsys'),
            '9929' => __('Deferred authorisation was cancelled by the merchant.', 'fchub-redsys'),
            '9997' => __('Another transaction with the same card is already being processed by Redsys. Please try again.', 'fchub-redsys'),
            '9998' => __('Payment is waiting for the cardholder to enter card details.', 'fchub-redsys'),
            '9999' => __('Payment was redirected to the issuing bank for 3D Secure authentication and did not complete.', 'fchub-redsys'),
            'SIS0014' => __('Invalid order reference format sent to Redsys (SIS0014).', 'fchub-redsys'),
            'SIS0015' => __('Missing or invalid currency code sent to Redsys (SIS0015).', 'fchub-redsys'),
            'SIS0018' => __('Missing or invalid amount sent to Redsys (SIS0018).', 'fchub-redsys'),
            'SIS0020' => __('Missing merchant signature sent to Redsys (SIS0020).', 'fchub-redsys'),
            'SIS0021' => __('Empty merchant signature sent to Redsys (SIS0021).', 'fchub-redsys'),
            'SIS0022' => __('Invalid transaction type sent to Redsys (SIS0022).', 'fchub-redsys'),
            'SIS0023' => __('Unknown transaction type sent to Redsys (SIS0023).', 'fchub-redsys'),
            'SIS0028' => __('Merchant or terminal is deactivated or cancelled in Redsys (SIS0028).', 'fchub-redsys'),
            'SIS0029' => __('Invalid request message structure sent to Redsys (SIS0029).', 'fchub-redsys'),
            'SIS0030' => __('Invalid transaction type received by Redsys (SIS0030).', 'fchub-redsys'),
            'SIS0032' => __('Invalid refund request parameters sent to Redsys (SIS0032).', 'fchub-redsys'),
            'SIS0042' => __('Signature verification failed (SIS0042). Check the Redsys signature key for this mode.', 'fchub-redsys'),
            'SIS0043' => __('Generic request processing or signature error in Redsys (SIS0043).', 'fchub-redsys'),
            'SIS0051' => __('Duplicate order reference (SIS0051). Please retry checkout to generate a fresh payment reference.', 'fchub-redsys'),
            'SIS0054' => __('No original authorised operation found in Redsys for this refund (SIS0054).', 'fchub-redsys'),
            'SIS0056' => __('The original Redsys operation is not authorised and cannot be refunded (SIS0056).', 'fchub-redsys'),
            'SIS0057' => __('Refund amount exceeds the remaining refundable amount in Redsys (SIS0057).', 'fchub-redsys'),
            'SIS0077' => __('Order reference does not meet Redsys format rules (SIS0077).', 'fchub-redsys'),
            'SIS0078' => __('Selected payment method is not enabled on this Redsys terminal (SIS0078).', 'fchub-redsys'),
            'SIS0112' => __('Transaction type is not enabled on this Redsys terminal (SIS0112).', 'fchub-redsys'),
            'SIS0214' => __('This Redsys terminal does not have refunds enabled (SIS0214).', 'fchub-redsys'),
            'SIS0218' => __('Terminal only allows 3D Secure operations and rejected a non-secure direct request (SIS0218).', 'fchub-redsys'),
            'SIS0252' => __('Card cannot be tokenised for recurring payments on this terminal (SIS0252).', 'fchub-redsys'),
            'SIS0253' => __('Card number failed check-digit validation (SIS0253).', 'fchub-redsys'),
            'SIS0270' => __('This Redsys terminal is not enabled for deferred pre-authorisations (SIS0270).', 'fchub-redsys'),
            'SIS0429' => __('Invalid or missing Ds_SignatureVersion sent to Redsys (SIS0429).', 'fchub-redsys'),
            'SIS0430' => __('Redsys could not Base64-decode Ds_MerchantParameters (SIS0430).', 'fchub-redsys'),
            'SIS0431' => __('Invalid JSON object inside Ds_MerchantParameters (SIS0431).', 'fchub-redsys'),
            'SIS0432' => __('Invalid Redsys merchant code (FUC) sent in request (SIS0432).', 'fchub-redsys'),
            'SIS0433' => __('Invalid Redsys terminal number sent in request (SIS0433).', 'fchub-redsys'),
            'SIS0434' => __('Missing order reference (Ds_Merchant_Order) in Redsys request (SIS0434).', 'fchub-redsys'),
            'SIS0435' => __('Signature validation failed on Redsys REST request (SIS0435).', 'fchub-redsys'),
            'SIS0617' => __('MIT exemption sent without valid COF or stored card reference (SIS0617).', 'fchub-redsys'),
        ];
    }
}

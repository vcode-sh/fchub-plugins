<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Http\Controllers\Pub;

use FChubMultiCurrency\Domain\Services\ExchangeRateService;
use FChubMultiCurrency\Domain\ValueObjects\SelectableCurrencyCodes;
use FChubMultiCurrency\Storage\ExchangeRateRepository;
use FChubMultiCurrency\Storage\OptionStore;
use FChubMultiCurrency\Storage\RatesCacheStore;

defined('ABSPATH') || exit;

final class RatesController
{
    public function index(\WP_REST_Request $request): \WP_REST_Response
    {
        $optionStore = new OptionStore();
        $settings = $optionStore->all();
        $baseCurrency = $settings['base_currency'] ?? 'USD';

        $rateService = new ExchangeRateService(new ExchangeRateRepository(), new RatesCacheStore());
        $rates = $rateService->getAllLatest($baseCurrency);
        $quoteCurrencies = SelectableCurrencyCodes::fromSettings($settings)->quoteCurrencies();

        $formatted = [];

        foreach ($rates as $rate) {
            if (!in_array($rate->quoteCurrency, $quoteCurrencies, true)) {
                continue;
            }

            $formatted[] = [
                'base_currency'  => $rate->baseCurrency,
                'quote_currency' => $rate->quoteCurrency,
                'rate'           => $rate->rate,
                'fetched_at'     => $rate->fetchedAt,
            ];
        }

        $response = new \WP_REST_Response([
            'data' => [
                'base_currency' => $baseCurrency,
                'rates'         => $formatted,
            ],
        ]);
        $response->header('Cache-Control', 'public, max-age=300');

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

final class MerchantTextResolver
{
    public function resolve(PlanConfig $config, string $field, string $requestedLocale): MerchantTextSelection
    {
        $locale = str_replace('-', '_', trim($requestedLocale));
        $variants = $config->textVariants($field);

        if (($variants[$locale] ?? '') !== '') {
            return new MerchantTextSelection($field, $locale, $locale, $variants[$locale]);
        }

        $language = strtok($locale, '_') ?: $locale;

        foreach ($variants as $sourceLocale => $text) {
            if (strtok($sourceLocale, '_') === $language) {
                return new MerchantTextSelection($field, $locale, $sourceLocale, $text);
            }
        }

        $defaultLocale = $config->defaultLocale();

        return new MerchantTextSelection($field, $locale, $defaultLocale, $variants[$defaultLocale] ?? '');
    }
}

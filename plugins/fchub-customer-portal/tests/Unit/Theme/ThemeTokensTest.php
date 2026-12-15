<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Theme;

use FChubCustomerPortal\Theme\ThemeTokens;
use PHPUnit\Framework\TestCase;

final class ThemeTokensTest extends TestCase
{
    public function testNativePresetAndButtonPrecedenceAndStructuredSpacing(): void
    {
        $tokens = ThemeTokens::resolve([
            'textColor' => 'contrast', 'backgroundColor' => 'base',
            'style' => [
                'color' => ['text' => 'red', 'background' => 'blue'],
                'elements' => ['button' => ['color' => ['text' => 'var:preset|color|base', 'background' => '#123456']]],
                'border' => ['radius' => ['topLeft' => '1px', 'topRight' => '2px', 'bottomRight' => '3px', 'bottomLeft' => '4px']],
                'spacing' => ['blockGap' => ['top' => 'var:preset|spacing|20', 'left' => '2rem']],
            ],
        ], ['color' => ['text' => 'green']]);
        self::assertSame('var(--wp--preset--color--contrast)', $tokens['--fcp-text']);
        self::assertSame('var(--wp--preset--color--base)', $tokens['--fcp-surface']);
        self::assertSame('#123456', $tokens['--fcp-accent']);
        self::assertSame('var(--wp--preset--color--base)', $tokens['--fcp-on-accent']);
        self::assertSame('1px 2px 3px 4px', $tokens['--fcp-radius']);
        self::assertSame('var(--wp--preset--spacing--20) 2rem', $tokens['--fcp-gap']);
    }

    public function testCustomValuesAndPartialNativeShapesRemainUsable(): void
    {
        $tokens = ThemeTokens::resolve(['style' => [
            'color' => ['text' => 'var(--theme-ink)', 'background' => '#fafafa'],
            'border' => ['radius' => ['topLeft' => '2rem']],
            'spacing' => ['blockGap' => ['left' => '3rem']],
        ]], ['color' => ['text' => 'root']]);
        self::assertSame('var(--theme-ink)', $tokens['--fcp-text']);
        self::assertSame('#fafafa', $tokens['--fcp-surface']);
        self::assertSame('2rem 0 0 0', $tokens['--fcp-radius']);
        self::assertSame('0 3rem', $tokens['--fcp-gap']);
        self::assertSame('Canvas', $tokens['--fcp-on-accent']);
    }

    public function testGlobalBlockOverridesRootAndMalformedValuesFallBack(): void
    {
        $tokens = ThemeTokens::resolve([], [
            'color' => ['text' => 'root', 'background' => 'Canvas'],
            'elements' => ['button' => ['color' => ['background' => 'root-accent', 'text' => 'root-label']]],
            'blocks' => ['fchub-customer-portal/dashboard' => [
                'color' => ['text' => 'block'],
                'elements' => ['button' => ['color' => ['background' => 'block-accent']]],
                'spacing' => ['blockGap' => ['bad' => []]],
            ]],
        ]);
        self::assertSame('block', $tokens['--fcp-text']);
        self::assertSame('block-accent', $tokens['--fcp-accent']);
        self::assertSame('root-label', $tokens['--fcp-on-accent']);
        self::assertSame('var(--wp--style--block-gap, 1.5rem)', $tokens['--fcp-gap']);
        $fallback = ThemeTokens::resolve(['style' => ['color' => ['text' => []]]], []);
        self::assertSame('CanvasText', $fallback['--fcp-text']);
        self::assertSame('CanvasText', $fallback['--fcp-accent']);
        self::assertSame('Canvas', $fallback['--fcp-on-accent']);
        self::assertSame('Canvas', $fallback['--fcp-surface']);
        self::assertSame('0.5rem', $fallback['--fcp-radius']);
        self::assertStringContainsString('--fcp-text:CanvasText;', ThemeTokens::inlineStyle($fallback));
    }
}

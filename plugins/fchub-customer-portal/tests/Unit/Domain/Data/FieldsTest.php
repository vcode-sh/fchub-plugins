<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Domain\Data;

use FChubCustomerPortal\Domain\Data\Fields;
use FChubCustomerPortal\Domain\Data\PortalDataError;
use PHPUnit\Framework\TestCase;

final class FieldsTest extends TestCase
{
    public function testRejectsNonArrayRoots(): void
    {
        $this->expectException(PortalDataError::class);
        $this->expectExceptionMessage('order: expected object');

        Fields::of('nope', 'order');
    }

    public function testStringAcceptsScalarsAndRejectsMissingOrNull(): void
    {
        $f = Fields::of(['a' => 'x', 'n' => 12, 'z' => null], 'ctx');

        self::assertSame('x', $f->string('a'));
        self::assertSame('12', $f->string('n'));

        $this->expectExceptionMessage('ctx.z: expected string');
        $f->string('z');
    }

    public function testMissingKeyNamesThePath(): void
    {
        $this->expectExceptionMessage('ctx.inner.gone: missing');

        Fields::of(['inner' => []], 'ctx')->fields('inner')->string('gone');
    }

    public function testOptionalStringTreatsNullAndMissingAsEmpty(): void
    {
        $f = Fields::of(['z' => null], 'ctx');

        self::assertSame('', $f->optionalString('z'));
        self::assertSame('', $f->optionalString('missing'));
    }

    public function testIntAcceptsIntegersAndNumericStringsOnly(): void
    {
        $f = Fields::of(['i' => 5, 's' => '1999', 'neg' => '-3', 'f' => '1.5', 'w' => 'abc'], 'ctx');

        self::assertSame(5, $f->int('i'));
        self::assertSame(1999, $f->int('s'));
        self::assertSame(-3, $f->int('neg'));

        try {
            $f->int('f');
            self::fail('A fractional string must not be truncated into an int.');
        } catch (PortalDataError $e) {
            self::assertStringContainsString('ctx.f: expected integer', $e->getMessage());
        }

        $this->expectException(PortalDataError::class);
        $f->int('w');
    }

    public function testFlagAcceptsFluentCartStyleBooleans(): void
    {
        $f = Fields::of(['a' => '1', 'b' => '0', 'c' => true, 'd' => 0, 'e' => 'yes'], 'ctx');

        self::assertTrue($f->flag('a'));
        self::assertFalse($f->flag('b'));
        self::assertTrue($f->flag('c'));
        self::assertFalse($f->flag('d'));

        $this->expectException(PortalDataError::class);
        $f->flag('e');
    }

    public function testBoolIsStrict(): void
    {
        $this->expectExceptionMessage('ctx.b: expected boolean');

        Fields::of(['b' => '1'], 'ctx')->bool('b');
    }

    public function testListRequiresAListOfObjects(): void
    {
        $f = Fields::of(['ok' => [['a' => 1]], 'empty' => [], 'map' => ['k' => ['a' => 1]], 'scalars' => [1, 2]], 'ctx');

        self::assertCount(1, $f->list('ok'));
        self::assertSame([], $f->list('empty'));
        self::assertSame('ctx.ok[0]', $f->list('ok')[0]->context());

        try {
            $f->list('map');
            self::fail('A keyed map is not a list.');
        } catch (PortalDataError) {
        }

        $this->expectException(PortalDataError::class);
        $f->list('scalars');
    }

    public function testHtmlPartsKeepsStringsAndToleratesAbsence(): void
    {
        $f = Fields::of(['parts' => ['a' => '<p>x</p>', 'b' => '', 'c' => 3]], 'ctx');

        self::assertSame(['a' => '<p>x</p>', 'b' => ''], $f->htmlParts('parts'));
        self::assertSame([], $f->htmlParts('absent'));
    }
}

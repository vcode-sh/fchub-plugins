<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Blocks;

use FChubCustomerPortal\Blocks\HomeContent;
use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, RouteContext};
use FChubCustomerPortal\FluentCart\PortalApi;
use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class HomeContentTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_blocks']);
    }

    private function context(): WidgetContext
    {
        return new WidgetContext(new PortalContext(new PortalLocation(42, 'https://example.test/account', '', '', true),
            new CustomerIdentity('Member', 'member@example.test', '', false), new RouteContext(false, false, false, [])),
            new PortalApi(new FakeTransport([])));
    }

    private function tree(array $context): \WP_Block
    {
        return new \WP_Block([
            'innerContent' => ["Freeform before\n", null, '<p>Saved after</p>'],
            'innerBlocks' => [[
                'blockName' => 'core/group', 'innerContent' => ['<div class="group">', null, '</div>'],
                'innerBlocks' => [[
                    'blockName' => 'core/columns', 'innerContent' => ['<div class="columns">', null, '</div>'],
                    'innerBlocks' => [['blockName' => 'test/private', 'innerContent' => []]],
                ]],
            ]],
        ], $context);
    }

    public function testNestedLayoutsPreserveOriginalChunksAndRenderEachChildWithTypedContextOnce(): void
    {
        $context = $this->context();
        $calls = 0;
        register_block_type('test/private', ['render_callback' => static function ($attributes, $content, $block) use ($context, &$calls): string {
            ++$calls;
            self::assertSame($context, $block->context[WidgetContext::KEY]);
            return '<p>Private child</p>';
        }]);
        $root = $this->tree(['other' => 'retained']);
        $root->inner_content[0] = "Original freeform\n";
        $originalChildren = $root->inner_blocks;
        self::assertSame("Original freeform\n<div class=\"group\"><div class=\"columns\"><p>Private child</p></div></div><p>Saved after</p>",
            HomeContent::render($root, $context));
        self::assertSame(1, $calls);
        self::assertSame(['other' => 'retained'], $root->context);
        self::assertSame($originalChildren, $root->inner_blocks);
        self::assertSame(['other' => 'retained'], $root->inner_blocks[0]->context);
        $root->refresh_context_dependents();
        self::assertSame(['other' => 'retained'], $root->inner_blocks[0]->context, 'The original available-context cache must not retain admission.');
    }

    public function testFailureLeavesOriginalTypedContextAndDescendantsUntouched(): void
    {
        $original = $this->context();
        $replacement = $this->context();
        register_block_type('test/private', ['render_callback' => static function ($attributes, $content, $block) use ($replacement): string {
            self::assertSame($replacement, $block->context[WidgetContext::KEY]);
            throw new \LogicException('Child failure');
        }]);
        $root = $this->tree([WidgetContext::KEY => $original]);
        $originalChildren = $root->inner_blocks;
        try {
            HomeContent::render($root, $replacement);
            self::fail('The child failure must propagate.');
        } catch (\LogicException $error) {
            self::assertSame('Child failure', $error->getMessage());
        }
        self::assertSame($original, $root->context[WidgetContext::KEY]);
        self::assertSame($originalChildren, $root->inner_blocks);
        $root->refresh_context_dependents();
        self::assertSame($original, $root->inner_blocks[0]->context[WidgetContext::KEY]);
    }
}

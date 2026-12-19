<?php

declare(strict_types=1);

namespace FChubWishlist\Tests\Unit\Email;

use FChubWishlist\Email\WishlistReminderEmail;
use FChubWishlist\Support\Constants;
use FChubWishlist\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

class WishlistReminderEmailTest extends TestCase
{
    #[Test]
    public function testGetDefaultTemplateContainsExpectedSmartCodes(): void
    {
        $template = WishlistReminderEmail::getDefaultTemplate();

        $this->assertStringContainsString('{user_name}', $template);
        $this->assertStringContainsString('{item_list}', $template);
        $this->assertStringContainsString('{wishlist_url}', $template);
    }

    #[Test]
    public function testGetTemplateReturnsCustomConfiguredTemplate(): void
    {
        $this->setOption(Constants::OPTION_SETTINGS, [
            'email_templates' => [
                'wishlist_reminder' => '<p>Custom reminder template</p>',
            ],
        ]);

        $email = new WishlistReminderEmail();

        $this->assertSame('<p>Custom reminder template</p>', $email->getTemplate());
    }

    #[Test]
    public function testSendPendingRemindersNoopsWhenFeatureDisabled(): void
    {
        $this->setOption(Constants::OPTION_SETTINGS, [
            'email_reminder_enabled' => 'no',
        ]);

        $email = new WishlistReminderEmail();
        $email->sendPendingReminders();

        $this->assertSame([], $GLOBALS['wpdb']->queries);
    }

    #[Test]
    public function testSendPendingRemindersOrdersDeterministicallyLimitsItemsAndEscapesHtml(): void
    {
        $this->setOption(Constants::OPTION_SETTINGS, [
            'email_reminder_enabled' => 'yes',
            'email_reminder_days'    => 7,
        ]);
        $GLOBALS['wp_mock_bloginfo']['name'] = 'Shop <script>x</script>';
        $this->setMockUser(42, 'buyer@example.com', [
            'display_name' => '<b>Alice</b>',
        ]);

        // Use a custom call-sequence aware results list: first get_results returns 1 wishlist,
        // second returns the paginated items (up to 6).
        $this->setWpdbMockVar('8');
        $this->setWpdbMockResults([
            [
                'id'            => '1',
                'wishlist_id'   => '1',
                'user_id'       => '42',
                'item_count'    => '8',
                'product_id'    => '100',
                'variant_id'    => '200',
                'price_at_addition' => '2999',
                'product_title' => 'Widget <img src=x>',
                'product_status' => 'publish',
                'product_slug'  => 'widget',
                'variant_title' => 'Red',
                'current_price' => '2999',
                'variant_status' => 'active',
                'variant_sku'   => 'W-1',
            ],
        ]);

        $email = new WishlistReminderEmail();
        $email->sendPendingReminders();

        $allSql = implode(' ', $GLOBALS['wpdb']->queries);
        $this->assertStringContainsString('ORDER BY id ASC', $allSql);
        $this->assertStringContainsString('LIMIT 5 OFFSET 0', $allSql);
        $this->assertNotEmpty($GLOBALS['wp_mock_mails']);
        $body = $GLOBALS['wp_mock_mails'][0]['message'];
        $this->assertStringNotContainsString('<b>Alice</b>', $body);
        $this->assertStringContainsString('&lt;b&gt;Alice&lt;/b&gt;', $body);
        $this->assertStringNotContainsString('<script>x</script>', $body);
    }
}


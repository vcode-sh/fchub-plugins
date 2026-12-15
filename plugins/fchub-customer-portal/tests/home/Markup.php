<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Home;

/** Saved native containers deliberately cross two context-inheritance boundaries. */
final class Markup
{
    public static function widgets(): string
    {
        return '<!-- wp:group --><div class="wp-block-group">'
            . '<p data-home-freeform="before">Saved before widgets</p>'
            . '<!-- wp:fchub-customer-portal/greeting /-->'
            . '<!-- wp:columns --><div class="wp-block-columns">'
            . '<!-- wp:column --><div class="wp-block-column">'
            . '<!-- wp:fchub-customer-portal/active-subscriptions /-->'
            . '</div><!-- /wp:column -->'
            . '<!-- wp:column --><div class="wp-block-column">'
            . '<!-- wp:fchub-customer-portal/recent-orders {"count":1} /-->'
            . '<!-- wp:fchub-customer-portal/downloads {"count":1} /-->'
            . '</div><!-- /wp:column --></div><!-- /wp:columns -->'
            . '<p data-home-freeform="after">Saved after widgets</p>'
            . '</div><!-- /wp:group -->';
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverStripe\Core\Extension;

/**
 * Marks a {@link \SilverShop\Courses\Page\CourseProduct} as not-shippable, so when silvershop-suite/shippability is
 * installed the checkout skips the shipping address and charges no shipping for a course — online or on-location,
 * nothing is ever posted.
 *
 * The {@see updateShippable()} hook is only ever called by silvershop-suite/shippability's shippability resolver, so
 * this is guarded by nature: without that module the method is simply never invoked, and courses carries no hard
 * dependency on it.
 *
 * @extends Extension<\SilverShop\Courses\Page\CourseProduct>
 */
class CourseShippabilityExtension extends Extension
{
    /**
     * @param bool   $shippable passed by reference by the shippability resolver
     * @param string $reason    passed by reference; a short human reason shown to staff
     */
    public function updateShippable(bool &$shippable, string &$reason): void
    {
        $shippable = false;
        $reason = _t(self::class . '.NotShippable', 'Course — nothing to ship.');
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Courses\Model\ClassSession;
use SilverStripe\Core\Extension;

/**
 * Applied to {@link ClassSession}. Answers silvershop/stock's question whether something is in stock with the seats of
 * the session, so everything that asks it (stock-alerts' waitlist, the "In stock" filter of the search module) sees a
 * full session as sold out and one with a seat left as available. Never asked without silvershop/stock.
 *
 * @extends Extension<ClassSession>
 */
class SessionSeatsExtension extends Extension
{
    /**
     * @param bool|null $available null: stock decides (a session without seats of its own)
     * @param int $require
     */
    public function updateHasAvailableStock(&$available, $require = 1): void
    {
        $session = $this->getOwner();
        if (!$session->isUpcoming()) {
            $available = false;

            return;
        }

        $left = $session->seatsLeft();
        if ($left !== null) {
            $available = $left >= max(1, (int) $require);
        }
    }
}

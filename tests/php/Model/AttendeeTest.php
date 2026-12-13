<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Model;

use SilverShop\Admin\OrdersAdmin;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Member;

/**
 * Attendees are written by the checkout; in the CMS only staff with access to the orders may add or see one.
 */
class AttendeeTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        // SapphireTest logs in as an administrator
        $this->logOut();
    }

    public function testOnlyOrderStaffMayCreate(): void
    {
        $attendee = Attendee::singleton();

        $this->assertFalse($attendee->canCreate(null), 'not a visitor');
        $this->assertFalse($attendee->canCreate($this->member()), 'not a customer');
        $this->assertTrue($attendee->canCreate($this->member('CMS_ACCESS_' . OrdersAdmin::class)), 'order staff');
        $this->assertTrue($attendee->canCreate($this->member('ADMIN')));
    }

    public function testOnALineTheLineDecides(): void
    {
        $order = Order::create();
        $order->write();
        $item = ProductOrderItem::create(['OrderID' => $order->ID, 'Quantity' => 1]);
        $item->write();
        $staff = $this->member('CMS_ACCESS_' . OrdersAdmin::class);

        // core's order lines can only be edited by administrators
        $this->assertSame((bool) $item->canEdit($staff), Attendee::singleton()->canCreate($staff, ['Parent' => $item]));
        $this->assertTrue(Attendee::singleton()->canCreate($this->member('ADMIN'), ['Parent' => $item]));
        $this->assertFalse(Attendee::singleton()->canCreate($this->member(), ['Parent' => $item]));
    }

    public function testAnAttendeeWithoutALineIsForStaffOnly(): void
    {
        $attendee = Attendee::create(['Name' => 'Alice']);
        $attendee->write();

        $this->assertFalse($attendee->canView($this->member()), 'not any logged-in customer');
        $this->assertFalse($attendee->canEdit($this->member()));
        $this->assertTrue($attendee->canView($this->member('CMS_ACCESS_' . OrdersAdmin::class)));
    }

    public function testTheCheckoutWritesWithoutAsking(): void
    {
        $attendee = Attendee::create(['Name' => 'Alice', 'Seat' => 1]);

        $this->assertGreaterThan(0, $attendee->write());
    }

    private function member(?string $permission = null): Member
    {
        if ($permission !== null) {
            return $this->createMemberWithPermission($permission);
        }
        $member = Member::create(['FirstName' => 'Sam', 'Email' => 'sam' . uniqid() . '@example.com']);
        $member->write();

        return $member;
    }
}

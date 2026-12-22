<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Model;

use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Model\CourseLocation;
use SilverShop\Courses\Page\CourseProduct;
use SilverStripe\Dev\SapphireTest;

class ClassSessionTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function makeCourse(): CourseProduct
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->write();

        return $course;
    }

    public function testTitleReadsAsSchedule(): void
    {
        $course = $this->makeCourse();
        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2026-11-12 19:00:00';
        $session->EndDateTime = '2026-11-12 21:00:00';
        $session->Price = 45;
        $session->write();

        $label = $session->getSessionLabel();
        $this->assertStringContainsString('19:00', $label);
        // Same calendar day: the end shows as just its time, joined with an en dash.
        $this->assertStringContainsString('–21:00', $label);
        // The title is the schedule label (not an attribute tuple).
        $this->assertSame($label, $session->getTitle());
    }

    public function testCrossDaySessionShowsFullEndLabel(): void
    {
        $course = $this->makeCourse();
        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2026-11-12 19:00:00';
        $session->EndDateTime = '2026-11-13 12:00:00';
        $session->write();

        $label = $session->getSessionLabel();
        $this->assertStringContainsString('–', $label);
        $this->assertStringContainsString('12:00', $label);
        // A multi-day label carries the month twice (start and end dates both spelled out).
        $this->assertStringContainsString('13', $label);
    }

    public function testTitleFallsBackWhenNoDate(): void
    {
        $session = ClassSession::create();
        $this->assertSame('', $session->getSessionLabel());
        $this->assertNotSame('', $session->getTitle());
    }

    public function testFormatLabelOnline(): void
    {
        $session = ClassSession::create();
        $session->IsOnline = true;
        $this->assertSame('Online', $session->getFormatLabel());
    }

    public function testFormatLabelUsesVenueTitle(): void
    {
        $venue = CourseLocation::create();
        $venue->Title = 'The Clay Studio';
        $venue->write();

        $session = ClassSession::create();
        $session->LocationID = $venue->ID;
        $this->assertSame('The Clay Studio', $session->getFormatLabel());
    }

    /**
     * It ends up on order lines and pages that also somebody who hasn't paid can see.
     */
    public function testLocationSummaryKeepsTheJoinLinkOut(): void
    {
        $session = ClassSession::create();
        $session->IsOnline = true;
        $session->JoinLink = 'https://zoom.example/abc';
        $this->assertSame('Online', $session->getLocationSummary());
    }

    public function testIsUpcoming(): void
    {
        $past = ClassSession::create();
        $past->StartDateTime = '2000-01-01 10:00:00';
        $this->assertFalse($past->isUpcoming());

        $future = ClassSession::create();
        $future->StartDateTime = '2099-01-01 10:00:00';
        $this->assertTrue($future->isUpcoming());
    }

    public function testAutoInternalItemId(): void
    {
        $course = $this->makeCourse();
        $course->InternalItemID = 'POT';
        $course->write();

        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2026-11-12 19:00:00';
        $session->write();
        // onBeforeWrite fills the code once the row has an ID; re-save to apply.
        $session->write();

        $this->assertStringStartsWith('POT-', (string) $session->InternalItemID);
    }

    private function bookable(int $seats, string $start = '2099-01-01 10:00:00'): ClassSession
    {
        $course = $this->makeCourse();
        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = $start;
        $session->Price = 45;
        $session->Seats = $seats;
        $session->write();

        return $session;
    }

    private function book(ClassSession $session, int $quantity, string $status): void
    {
        $order = \SilverShop\Model\Order::create();
        $order->write();
        $item = \SilverShop\Model\Variation\OrderItem::create();
        $item->ProductID = $session->ProductID;
        $item->ProductVariationID = $session->ID;
        $item->Quantity = $quantity;
        $item->OrderID = $order->ID;
        $item->write();
        \SilverStripe\ORM\DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?',
            [$status, $order->ID]
        );
    }

    /**
     * A session that already started can't be booked, also not by a crafted request: the cart asks canPurchase().
     */
    public function testPastSessionCanNotBeBooked(): void
    {
        $this->assertTrue($this->bookable(10)->canPurchase());
        $this->assertFalse($this->bookable(10, '2000-01-01 10:00:00')->canPurchase());
    }

    /**
     * Seats of placed orders count; a cart or a cancelled order doesn't.
     */
    public function testSeatsLimitTheBooking(): void
    {
        $session = $this->bookable(3);
        $this->book($session, 2, 'Paid');
        $this->book($session, 5, 'Cart');
        $this->book($session, 5, 'AdminCancelled');

        $this->assertSame(2, $session->bookedSeats());
        $this->assertSame(1, $session->seatsLeft());
        $this->assertTrue($session->canPurchase(null, 1));
        $this->assertFalse($session->canPurchase(null, 2));
    }

    /**
     * Without seats (and without stock of silvershop/stock) nobody can book it, instead of everybody.
     */
    public function testWithoutSeatsNobodyCanBook(): void
    {
        $session = $this->bookable(0);
        $this->assertNull($session->seatsLeft());
        $this->assertFalse($session->canPurchase());
    }
}

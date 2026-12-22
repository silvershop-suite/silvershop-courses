<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Extension;

use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Courses\Service\IcsGenerator;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

class OrderItemCoursesExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function makeSession(): ClassSession
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->write();

        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2026-11-12 19:00:00';
        $session->EndDateTime = '2026-11-12 21:00:00';
        $session->IsOnline = true;
        $session->JoinLink = 'https://zoom.example/abc';
        $session->Price = 45;
        $session->write();

        return $session;
    }

    private function makeCourseItem(ClassSession $session, int $qty = 1): VariationOrderItem
    {
        $item = VariationOrderItem::create();
        $item->ProductID = $session->ProductID;
        $item->ProductVariationID = $session->ID;
        $item->Quantity = $qty;
        $item->write();

        return $item;
    }

    public function testGetCourseSessionAndIsCourseLine(): void
    {
        $session = $this->makeSession();
        $item = $this->makeCourseItem($session);

        $this->assertInstanceOf(ClassSession::class, $item->getCourseSession());
        $this->assertTrue($item->getIsCourseLine());
    }

    public function testPlainProductLineIsNotACourseLine(): void
    {
        $item = ProductOrderItem::create();
        $item->Quantity = 1;
        $item->write();

        $this->assertNull($item->getCourseSession());
        $this->assertFalse($item->getIsCourseLine());
    }

    public function testOnPlacementFreezesSnapshotAndMintsToken(): void
    {
        $session = $this->makeSession();
        $item = $this->makeCourseItem($session);

        $item->onPlacement();

        $this->assertStringContainsString('19:00', (string) $item->SessionTitle);
        $this->assertStringContainsString('2026-11-12', (string) $item->SessionStartsAt);
        $this->assertStringContainsString('2026-11-12', (string) $item->SessionEndsAt);
        $this->assertTrue((bool) $item->SessionIsOnline);
        $this->assertSame('https://zoom.example/abc', (string) $item->SessionJoinLink);
        $this->assertNotSame('', (string) $item->CalendarToken);
    }

    public function testSnapshotKeepsLineReadingAsCourseLineAfterSessionGone(): void
    {
        $session = $this->makeSession();
        $item = $this->makeCourseItem($session);
        $item->onPlacement();
        $item->write();

        // Session removed: the frozen snapshot still marks the line a course booking.
        $item->ProductVariationID = 0;
        $this->assertNull($item->getCourseSession());
        $this->assertTrue($item->getIsCourseLine());
    }

    public function testAttendeeListAndCmsSummary(): void
    {
        $session = $this->makeSession();
        $item = $this->makeCourseItem($session, 2);

        $a1 = Attendee::create();
        $a1->OrderItemID = $item->ID;
        $a1->Seat = 2;
        $a1->Name = 'Bob';
        $a1->Email = 'bob@example.com';
        $a1->write();

        $a2 = Attendee::create();
        $a2->OrderItemID = $item->ID;
        $a2->Seat = 1;
        $a2->Name = 'Alice';
        $a2->Email = 'alice@example.com';
        $a2->write();

        $list = $item->AttendeeList();
        $this->assertCount(2, $list);
        // Sorted by seat.
        $this->assertSame('Alice', $list->first()->Name);
        $this->assertStringContainsString('Alice <alice@example.com>', $item->getCourseAttendeesCMSSummary());
        $this->assertStringContainsString('Bob <bob@example.com>', $item->getCourseAttendeesCMSSummary());
    }

    /**
     * Asked by storefront-components: nothing to deliver for a booking or a self-paced course.
     */
    public function testNothingToDeliver(): void
    {
        $session = $this->makeSession();
        $needsDelivery = static function (OrderItem $item): bool {
            $needed = true;
            $item->extend('updateNeedsDelivery', $needed);

            return $needed;
        };
        $this->assertFalse($needsDelivery($this->makeCourseItem($session)));

        $course = CourseProduct::create(['Title' => 'At home', 'IsSelfPaced' => true]);
        $course->write();
        $course->publishRecursive();
        $item = ProductOrderItem::create(['ProductID' => $course->ID, 'Quantity' => 1]);
        $item->write();
        $this->assertFalse($needsDelivery($item));

        $item = ProductOrderItem::create(['Quantity' => 1]);
        $item->write();
        $this->assertTrue($needsDelivery($item));
    }

    /**
     * The join link is for who has paid, on the line and in the calendar file, and it is the session's link of today.
     */
    public function testTheJoinLinkIsForWhoHasPaid(): void
    {
        $session = $this->makeSession();
        $session->Product()->publishRecursive();
        $order = Order::create();
        $order->write();
        $item = $this->makeCourseItem($session);
        $item->OrderID = $order->ID;
        $item->onPlacement();
        $item->write();
        $line = static fn (): VariationOrderItem => VariationOrderItem::get()->byID($item->ID);
        $file = static function () use ($line): string {
            return str_replace("\r\n ", '', (string) IcsGenerator::create()->forOrderItem($line()));
        };
        $setStatus = static fn (string $status) => DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "Status" = ?, "Paid" = ? WHERE "ID" = ?',
            [$status, $status === 'Unpaid' ? null : '2026-10-01 10:00:00', $order->ID]
        );

        $setStatus('Unpaid');
        $this->assertSame('', $line()->PaidJoinLink());
        $this->assertSame('Online', $line()->SessionVenue);
        $this->assertStringNotContainsString('zoom.example', $file());
        $this->assertStringContainsString('LOCATION:Online', $file());
        $this->assertStringContainsString('SUMMARY:Pottery', $file(), 'the course, not the date');

        $setStatus('Paid');
        $this->assertSame('https://zoom.example/abc', $line()->PaidJoinLink());
        $this->assertStringContainsString('LOCATION:https://zoom.example/abc', $file());

        $session->JoinLink = 'https://zoom.example/new';
        $session->write();
        $this->assertSame('https://zoom.example/new', $line()->PaidJoinLink());

        $setStatus('AdminCancelled');
        $this->assertSame('', $line()->PaidJoinLink(), 'not for a booking that was cancelled');
    }

    public function testAddToCalendarLinkAfterPlacement(): void
    {
        $session = $this->makeSession();
        $item = $this->makeCourseItem($session);
        $this->assertSame('', $item->AddToCalendarLink());

        $item->onPlacement();
        $item->write();

        $link = $item->AddToCalendarLink();
        $this->assertStringContainsString('course-calendar/ics/' . $item->ID . '/', $link);
    }
}

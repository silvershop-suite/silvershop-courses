<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Extension;

use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverStripe\Dev\SapphireTest;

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

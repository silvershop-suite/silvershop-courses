<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Page;

use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverStripe\Dev\SapphireTest;

class CourseProductTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function makeCourse(bool $selfPaced = false): CourseProduct
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->BasePrice = 50;
        $course->AllowPurchase = true;
        $course->IsSelfPaced = $selfPaced;
        $course->write();

        return $course;
    }

    private function addSession(CourseProduct $course, string $start, float $price = 45): ClassSession
    {
        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = $start;
        $session->Price = $price;
        $session->Seats = 10;
        $session->write();

        return $session;
    }

    public function testSessionsRelationHoldsClassSessions(): void
    {
        $course = $this->makeCourse();
        $this->addSession($course, '2099-01-01 19:00:00');

        $this->assertCount(1, $course->Sessions());
        $this->assertInstanceOf(ClassSession::class, $course->Sessions()->first());
        // The same rows are visible through the core Variations relation (they are Variation subclasses).
        $this->assertSame(1, (int) $course->Variations()->count());
    }

    public function testHasBookableSessions(): void
    {
        $course = $this->makeCourse();
        $this->assertFalse($course->hasBookableSessions());

        $this->addSession($course, '2099-01-01 19:00:00');
        $course = CourseProduct::get()->byID($course->ID);
        $this->assertTrue($course->hasBookableSessions());
    }

    public function testSelfPacedIsNeverBookable(): void
    {
        $course = $this->makeCourse(true);
        $this->addSession($course, '2099-01-01 19:00:00');
        $course = CourseProduct::get()->byID($course->ID);

        $this->assertFalse($course->hasBookableSessions());
    }

    public function testUpcomingSessionsExcludesPastAndSorts(): void
    {
        $course = $this->makeCourse();
        $this->addSession($course, '2000-01-01 19:00:00');
        $this->addSession($course, '2099-06-01 19:00:00');
        $this->addSession($course, '2099-01-01 19:00:00');

        $upcoming = $course->UpcomingSessions()->toArray();
        $this->assertCount(2, $upcoming);
        // Soonest first.
        $this->assertStringContainsString('2099-01-01', (string) $upcoming[0]->StartDateTime);
        $this->assertStringContainsString('2099-06-01', (string) $upcoming[1]->StartDateTime);
    }

    public function testSelfPacedCourseWithPriceIsPurchasable(): void
    {
        $course = $this->makeCourse(true);
        $this->assertTrue($course->canPurchase());
    }

    public function testCourseWithPricedSessionIsPurchasable(): void
    {
        $course = $this->makeCourse();
        $this->addSession($course, '2099-01-01 19:00:00', 45);
        $course = CourseProduct::get()->byID($course->ID);

        $this->assertTrue($course->canPurchase());
    }

    public function testFormatNice(): void
    {
        $course = $this->makeCourse();
        $course->Format = 'Online';
        $this->assertSame('Online', $course->getFormatNice());
    }
}

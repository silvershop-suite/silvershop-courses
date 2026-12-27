<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Service;

use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem;
use SilverShop\StockAlerts\Job\NotifyBackInStockJob;
use SilverShop\StockAlerts\Model\StockAlert;
use SilverShop\StockAlerts\Service\StockAlertService;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;

/**
 * The waitlist of a full session, with the real silvershop-suite/stock-alerts: who waits gets one email when a seat is
 * free again.
 */
class WaitlistTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const WAITING = 'waiting@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(StockAlertService::class)) {
            $this->markTestSkipped('Needs silvershop-suite/stock-alerts.');
        }
        Order::config()->set('send_receipt', false);
    }

    /**
     * A published course with one session, all its seats taken by one paid order.
     *
     * @return array{0: ClassSession, 1: Order}
     */
    private function fullSession(string $start = '2099-01-01 10:00:00'): array
    {
        $course = CourseProduct::create(['Title' => 'Pottery', 'URLSegment' => 'pottery']);
        $course->write();
        $session = ClassSession::create([
            'ProductID' => $course->ID,
            'StartDateTime' => $start,
            'Price' => 45,
            'Seats' => 2,
        ]);
        $session->write();
        $course->publishRecursive();

        return [$session, $this->book($session, 2)];
    }

    private function book(ClassSession $session, int $seats): Order
    {
        $order = Order::create();
        $order->write();
        $item = OrderItem::create([
            'ProductID' => $session->ProductID,
            'ProductVariationID' => $session->ID,
            // As a placed order has it: the line keeps the session as it was then.
            'ProductVersion' => $session->Product()->Version,
            'ProductVariationVersion' => $session->Version,
            'Quantity' => $seats,
            'OrderID' => $order->ID,
        ]);
        $item->write();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', ['Unpaid', $order->ID]);

        return Order::get()->byID($order->ID);
    }

    private function wait(ClassSession $session): StockAlert
    {
        return StockAlertService::create()->subscribe($session, self::WAITING, ['Consent' => true]);
    }

    private function jobs(): int
    {
        return QueuedJobDescriptor::get()->filter('Implementation', NotifyBackInStockJob::class)->count();
    }

    /**
     * What the queue does with the job.
     */
    private function runJob(ClassSession $session): void
    {
        $job = new NotifyBackInStockJob($session->ClassName, (int) $session->ID);
        $job->process();
    }

    public function testACancelledBookingTellsWhoWaits(): void
    {
        [$session, $order] = $this->fullSession();
        $alert = $this->wait($session);
        $this->assertSame(StockAlert::STATUS_VERIFIED, $alert->Status);
        $this->assertFalse($session->canPurchase());

        $order->Status = 'AdminCancelled';
        $order->write();

        $this->assertSame(1, $this->jobs());
        $this->runJob($session);
        $this->assertEmailSent(self::WAITING);
        $this->assertSame(StockAlert::STATUS_NOTIFIED, StockAlert::get()->byID($alert->ID)->Status);

        // Saving the cancelled order again is not another free seat.
        $this->wait($session);
        $order->Notes = 'Refunded';
        $order->write();
        $this->assertSame(1, $this->jobs());
    }

    public function testNobodyIsToldWithoutAFreeSeat(): void
    {
        [$session, $order] = $this->fullSession();
        $this->wait($session);

        // Another status that keeps the seats.
        $order->Status = 'Processing';
        $order->write();
        $this->assertSame(0, $this->jobs());

        // Taken again before the queue came to it: they keep waiting.
        $this->runJob($session);
        $this->assertNull($this->findEmail(self::WAITING));
        $this->assertSame(1, StockAlert::get()->filter('Status', StockAlert::STATUS_VERIFIED)->count());
    }

    public function testMoreSeatsTellWhoWaits(): void
    {
        [$session] = $this->fullSession();
        $this->wait($session);

        $session->Seats = 1;
        $session->write();
        $this->assertSame(0, $this->jobs(), 'fewer seats');

        $session->Seats = 3;
        $session->write();
        $this->assertSame(1, $this->jobs());
    }

    public function testOpeningAClosedSessionTellsWhoWaits(): void
    {
        [$session, $order] = $this->fullSession();
        $session->Seats = 3;
        $session->IsClosed = true;
        $session->write();
        $this->wait($session);
        $before = $this->jobs();

        $session->IsClosed = false;
        $session->write();
        $this->assertSame($before + 1, $this->jobs());
    }

    public function testNobodyIsToldAboutASessionThatHasStarted(): void
    {
        [$session, $order] = $this->fullSession('2020-01-01 10:00:00');
        $this->wait($session);

        $order->Status = 'MemberCancelled';
        $order->write();

        $this->assertSame(0, $this->jobs());
        StockAlertService::create()->scanAndNotify();
        $this->assertNull($this->findEmail(self::WAITING));
    }

    /**
     * The line of an order keeps the session as it was. What counts is the session of today: with fewer seats now, one
     * booking less frees none.
     */
    public function testTheSessionOfTodayCounts(): void
    {
        [$session, $order] = $this->fullSession();
        $session->Seats = 4;
        $session->write();
        $this->book($session, 2);
        $this->wait($session);
        $session->Seats = 2;
        $session->write();

        $order->Status = 'AdminCancelled';
        $order->write();

        $this->assertSame(0, $this->jobs());
    }

    /**
     * An order that is deleted has no status change: the scan of stock-alerts finds the seat, because the seats are
     * what silvershop/stock says is there.
     */
    public function testTheScanFindsAFreeSeat(): void
    {
        [$session, $order] = $this->fullSession();
        $this->wait($session);

        StockAlertService::create()->scanAndNotify();
        $this->assertNull($this->findEmail(self::WAITING), 'still full');

        $order->delete();
        Versioned::set_stage(Versioned::DRAFT);
        StockAlertService::create()->scanAndNotify();
        $this->assertEmailSent(self::WAITING);
    }

    public function testSeatsAreTheStock(): void
    {
        [$session] = $this->fullSession();
        if (!$session->hasMethod('hasAvailableStock')) {
            $this->markTestSkipped('Needs silvershop/stock.');
        }
        $this->assertFalse($session->hasAvailableStock());
        $this->assertFalse($session->Product()->hasAvailableStock());

        $session->Seats = 3;
        $session->write();
        $this->assertTrue($session->hasAvailableStock());
        $this->assertFalse($session->hasAvailableStock(2));
        $this->assertTrue($session->Product()->hasAvailableStock());
    }
}

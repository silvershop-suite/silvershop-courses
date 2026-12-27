<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Forms;

use SilverShop\Cart\CartItemModificationContext;
use SilverShop\Cart\CartItemModificationOutcome;
use SilverShop\Courses\Forms\CourseAddProductForm;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * What the customer reads: the note per date, and why a date can't be added.
 */
class CourseAddProductFormTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function session(int $seats, string $start = '2099-01-01 10:00:00'): ClassSession
    {
        $course = CourseProduct::create(['Title' => 'Pottery']);
        $course->write();
        $session = ClassSession::create([
            'ProductID' => $course->ID,
            'StartDateTime' => $start,
            'Price' => 45,
            'Seats' => $seats,
        ]);
        $session->write();

        return $session;
    }

    private function book(ClassSession $session, int $quantity): void
    {
        $order = Order::create();
        $order->write();
        OrderItem::create([
            'ProductID' => $session->ProductID,
            'ProductVariationID' => $session->ID,
            'Quantity' => $quantity,
            'OrderID' => $order->ID,
        ])->write();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', ['Paid', $order->ID]);
    }

    private function call(string $method, mixed ...$args): mixed
    {
        $form = (new \ReflectionClass(CourseAddProductForm::class))->newInstanceWithoutConstructor();
        $reflection = new \ReflectionMethod(CourseAddProductForm::class, $method);

        return $reflection->invoke($form, ...$args);
    }

    public function testWhyADateCanNotBeAdded(): void
    {
        $session = $this->session(3);
        $this->assertNull($session->refusal(3));

        $this->book($session, 2);
        $this->assertSame('Only 1 seat left on this date.', $session->refusal(2));

        $this->book($session, 1);
        $this->assertSame('This date is full.', $session->refusal(1));

        $this->assertSame('This date has passed.', $this->session(3, '2000-01-01 10:00:00')->refusal(1));
    }

    /**
     * The cart says it, also when the form is sent without reloading the page and from the cart page.
     */
    public function testTheCartSaysWhyNotCoresSentence(): void
    {
        $session = $this->session(1);
        $this->book($session, 1);
        $order = Order::create();
        $order->write();

        $add = CartItemModificationContext::OP_ADD;
        $context = new CartItemModificationContext($add, $order, null, $session, [], 1, 1);
        $outcome = new CartItemModificationOutcome();
        $order->extend('updateCartItemModification', $context, $outcome);

        $this->assertTrue($outcome->abort);
        $this->assertSame('This date is full.', $outcome->message);
        $this->assertSame('bad', $outcome->messageType);

        $other = $this->session(5);
        $context = new CartItemModificationContext($add, $order, null, $other, [], 2, 2);
        $outcome = new CartItemModificationOutcome();
        $order->extend('updateCartItemModification', $context, $outcome);
        $this->assertFalse($outcome->abort, 'seats enough');
    }

    public function testTheDateOptionSaysWhatMatters(): void
    {
        ClassSession::config()->set('few_seats_left', 3);
        $session = $this->session(3);
        $this->assertStringEndsWith('On location · 3 seats left', $this->call('sessionOptionLabel', $session));

        $this->book($session, 3);
        $this->assertStringEndsWith('On location · full', $this->call('sessionOptionLabel', $session));
        $this->assertStringNotContainsString('—', $this->call('sessionOptionLabel', $session));
    }
}

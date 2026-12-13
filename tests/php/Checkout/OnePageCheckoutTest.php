<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\Page\Product;

/**
 * The attendees in core's one-page checkout (still there next to the stepped checkout): a fieldset per seat, each error
 * at its field, the typed values kept after a refusal, and the attendees booked with the order.
 */
class OnePageCheckoutTest extends CourseCheckoutTestCase
{
    public function testEverySeatIsAskedAndBookedWithTheOrder(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 2);

        $page = $this->get('checkout');
        $this->assertSame(200, $page->getStatusCode());
        foreach ([1, 2] as $seat) {
            $input = $this->inputs($this->field($item, $seat, 'Name'));
            $this->assertCount(1, $input, "seat $seat is asked");
            $this->assertSame('required', $input[0]['required'] ?? null);
        }
        $this->assertStringContainsString('attendee 2 of 2', implode(' | ', $this->legends()));

        $this->sendOnePage($this->attendees($item, [1 => 'Alice', 2 => 'Bob']));

        $this->assertFalse($this->reload($order)->IsCart(), 'placed');
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names($item));
    }

    public function testAMissingNameIsRefusedAtItsField(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 2);
        $this->get('checkout');

        $data = $this->attendees($item, [1 => 'Alice', 2 => 'Bob']);
        $data[$this->field($item, 2, 'Name')] = '';
        $this->sendOnePage($data);

        $this->assertTrue($this->reload($order)->IsCart(), 'not placed');
        $this->assertStringContainsString('Please enter a name for attendee 2 of Pottery', $this->refusal());

        $this->get('checkout');
        $this->assertStringContainsString(
            'Please enter a name for attendee 2 of Pottery',
            $this->fieldMessage($this->field($item, 2, 'Name'))
        );
        $this->assertSame('Alice', $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null);
        $this->assertSame('bob@example.com', $this->inputs($this->field($item, 2, 'Email'))[0]['value'] ?? null);
    }

    /**
     * Core's plain one-page form: the attendees come before the terms, not after them.
     */
    public function testTheAttendeesComeBeforeTheTerms(): void
    {
        $this->terms();
        [, $item] = $this->cart($this->classSession(), 1);

        $html = (string) $this->get('checkout')->getBody();
        $attendee = strpos($html, 'name="' . $this->field($item, 1, 'Name') . '"');
        $terms = strpos($html, 'ReadTermsAndConditions');

        $this->assertNotFalse($attendee);
        $this->assertNotFalse($terms, 'the form has terms');
        $this->assertLessThan($terms, $attendee);
    }

    public function testACartWithoutCoursesIsUnchanged(): void
    {
        $product = Product::create();
        $product->Title = 'Mug';
        $product->BasePrice = 0;
        $product->write();
        $product->publishSingle();
        ShoppingCart::singleton()->add($product);
        $order = ShoppingCart::curr();
        $this->assertInstanceOf(Order::class, $order);

        $page = $this->get('checkout');
        $this->assertSame(200, $page->getStatusCode());
        $body = (string) $page->getBody();
        $this->assertStringContainsString('SilverShop-Checkout-Component-CustomerDetails_Email', $body);
        $this->assertStringNotContainsString('course-attendees', (string) $page->getBody());

        $this->sendOnePage();
        $this->assertFalse($this->reload($order)->IsCart(), 'placed');
    }
}

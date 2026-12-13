<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Step\Address as AddressStep;
use SilverShop\Checkout\Step\ContactDetails;
use SilverShop\Checkout\Step\Summary;
use SilverShop\Courses\Extension\SteppedCheckoutExtension as CoursesSteppedCheckout;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverStripe\Core\Config\Config;

/**
 * The attendees in core's stepped checkout, for a guest and a logged-in customer: asked on the contact details step,
 * each error at its field, kept when the customer comes back to the step, asked again by the summary when a seat has
 * nobody, and booked with the order.
 */
class SteppedCheckoutTest extends CourseCheckoutTestCase
{
    // added for this class only (setupSteps() would leave the step methods on the controller for later tests)
    protected static $required_extensions = [
        CheckoutPageController::class => [
            SteppedCheckoutExtension::class,
            ContactDetails::class,
            AddressStep::class,
            Summary::class,
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $steps = [
            'contactdetails' => ContactDetails::class,
            'shippingaddress' => AddressStep::class,
            'billingaddress' => AddressStep::class,
            'summary' => Summary::class,
        ];
        Config::modify()->set(CheckoutPage::class, 'steps', $steps);
        Config::modify()->set(CheckoutPage::class, 'first_step', 'contactdetails');
    }

    public function testAGuestNamesEverySeatOnTheContactStep(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 2);

        $page = $this->get('checkout/contactdetails');
        $this->assertSame(200, $page->getStatusCode());
        foreach ([1, 2] as $seat) {
            foreach (['Name', 'Email'] as $suffix) {
                $input = $this->inputs($this->field($item, $seat, $suffix));
                $this->assertCount(1, $input, "seat $seat $suffix is asked");
                $this->assertSame('required', $input[0]['required'] ?? null);
                $this->assertSame('true', $input[0]['aria-required'] ?? null);
            }
        }
        $legends = implode(' | ', $this->legends());
        $this->assertStringContainsString('attendee 1 of 2', $legends, 'each seat is a fieldset named after it');
        $this->assertStringContainsString('attendee 2 of 2', $legends);
        $this->assertStringContainsString('Who is attending?', (string) $page->getBody());

        $response = $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [
            1 => 'Alice',
            2 => 'Bob',
        ]) + ['action_checkoutSubmit' => 1]);

        $this->assertSame(302, $response->getStatusCode());
        $next = (string) $response->getHeader('Location');
        $this->assertStringContainsString('shippingaddress', $next, 'on to the next step');
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names($item));
        $this->assertSame('Mila', (string) $this->reload($order)->FirstName, 'the contact details are saved too');
    }

    public function testAnErrorIsAtItsFieldAndTheTypedValuesStay(): void
    {
        [, $item] = $this->cart($this->classSession(), 2);
        $this->get('checkout/contactdetails');

        $data = $this->attendees($item, [1 => 'Alice', 2 => 'Bob']);
        $data[$this->field($item, 2, 'Email')] = '';
        $this->post('checkout/ContactDetailsForm', $this->customer() + $data + ['action_checkoutSubmit' => 1]);

        $this->assertStringContainsString('Please enter an email for attendee 2 of Pottery', $this->refusal());
        $this->assertSame([], $this->names($item), 'nothing saved');

        $page = $this->get('checkout/contactdetails');
        $body = (string) $page->getBody();
        $message = $this->fieldMessage($this->field($item, 2, 'Email'));
        $this->assertStringContainsString('Please enter an email for attendee 2 of Pottery', $message, 'at the field');
        $this->assertSame(1, substr_count($body, 'Please enter an email for attendee 2'), 'not also on the form');
        $this->assertSame('', $this->fieldMessage($this->field($item, 1, 'Email')));
        $alice = $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null;
        $this->assertSame('Alice', $alice, 'typed values stay');
        $this->assertSame('Bob', $this->inputs($this->field($item, 2, 'Name'))[0]['value'] ?? null);
        $this->assertSame('alice@example.com', $this->inputs($this->field($item, 1, 'Email'))[0]['value'] ?? null);
    }

    public function testComingBackToTheStepShowsTheAttendees(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 2);
        $this->get('checkout/contactdetails');
        $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [
            1 => 'Alice',
            2 => 'Bob',
        ]) + ['action_checkoutSubmit' => 1]);
        $this->withDetails($order);

        $this->assertSame(200, $this->get('checkout/summary')->getStatusCode(), 'nothing missing');
        $this->get('checkout/contactdetails');

        $this->assertSame('Alice', $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null);
        $this->assertSame('bob@example.com', $this->inputs($this->field($item, 2, 'Email'))[0]['value'] ?? null);
    }

    public function testTheSummaryAsksForASeatAddedInTheCart(): void
    {
        $session = $this->classSession();
        [$order, $item] = $this->cart($session, 1);
        $this->get('checkout/contactdetails');
        $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [1 => 'Alice'])
            + ['action_checkoutSubmit' => 1]);
        $this->withDetails($order);
        $this->assertSame(200, $this->get('checkout/summary')->getStatusCode());

        ShoppingCart::singleton()->setQuantity($session, 2);

        $summary = $this->get('checkout/summary');
        $this->assertSame(302, $summary->getStatusCode());
        $this->assertStringContainsString('contactdetails', (string) $summary->getHeader('Location'));
        $this->get('checkout/contactdetails');
        $this->assertSame('Alice', $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null);
        $this->assertSame('', $this->inputs($this->field($item, 2, 'Name'))[0]['value'] ?? '', 'the new seat is empty');
    }

    public function testTheOrderIsPlacedWithItsAttendees(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 2);
        $this->get('checkout/contactdetails');
        $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [
            1 => 'Alice',
            2 => 'Bob',
        ]) + ['action_checkoutSubmit' => 1]);
        $this->withDetails($order);
        $this->get('checkout/summary');

        $this->post('checkout/ConfirmationForm', [
            'Notes' => '',
            'ReadTermsAndConditions' => 1,
            'action_checkoutSubmit' => 1,
        ]);

        $this->assertFalse($this->reload($order)->IsCart(), 'placed');
        $this->assertSame([1 => 'Alice', 2 => 'Bob'], $this->names($item));
    }

    public function testALoggedInCustomerIsAskedAndComesBackToTheirAttendees(): void
    {
        $member = $this->member();
        $this->logInAs($member);
        [$order, $item] = $this->cart($this->classSession(), 1);

        $this->get('checkout/contactdetails');
        $this->assertCount(1, $this->inputs($this->field($item, 1, 'Name')));
        $name = $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? '';
        $this->assertSame('', $name, 'not the member\'s name');

        $this->post('checkout/ContactDetailsForm', [
            'SilverShop-Checkout-Component-CustomerDetails_FirstName' => 'Mila',
            'SilverShop-Checkout-Component-CustomerDetails_Surname' => 'Jansen',
            'SilverShop-Checkout-Component-CustomerDetails_Email' => $member->Email,
        ] + $this->attendees($item, [1 => 'Sam']) + ['action_checkoutSubmit' => 1]);
        $this->assertSame([1 => 'Sam'], $this->names($item));

        $this->get('checkout/contactdetails');
        $this->assertSame('Sam', $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null);

        $this->withDetails($order);
        $this->get('checkout/summary');
        $this->post('checkout/ConfirmationForm', [
            'Notes' => '',
            'ReadTermsAndConditions' => 1,
            'action_checkoutSubmit' => 1,
        ]);
        $this->assertFalse($this->reload($order)->IsCart(), 'placed');
    }

    /**
     * A session that filled up (or started) after it went in the cart: core takes the line out of the cart when it
     * loads it, so nothing is booked and no attendee is saved for it.
     */
    public function testASessionThatFilledUpIsNotBooked(): void
    {
        $session = $this->classSession(2);
        [$order, $item] = $this->cart($session, 2);
        $this->get('checkout/contactdetails');

        // someone else books one of the two seats
        $other = Order::create(['Status' => 'Paid', 'Placed' => '2026-12-13 11:00:00']);
        $other->write();
        $line = VariationOrderItem::create();
        $line->ProductID = $session->ProductID;
        $line->ProductVariationID = $session->ID;
        $line->Quantity = 1;
        $line->OrderID = $other->ID;
        $line->write();

        $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [
            1 => 'Alice',
            2 => 'Bob',
        ]) + ['action_checkoutSubmit' => 1]);

        $this->assertSame(0, $this->reload($order)->Items()->count(), 'the line left the cart');
        $this->assertSame(0, Attendee::get()->filter('OrderItemID', $item->ID)->count());
    }

    public function testTheLastStepAsksWhenTheShopChoosesIt(): void
    {
        Config::modify()->set(CoursesSteppedCheckout::class, 'step', 'summary');
        [$order, $item] = $this->withDetailsCart();

        $this->get('checkout/contactdetails');
        $this->assertSame([], $this->inputs($this->field($item, 1, 'Name')), 'not on the contact step');

        $this->assertSame(200, $this->get('checkout/summary')->getStatusCode());
        $this->assertCount(1, $this->inputs($this->field($item, 1, 'Name', '')), 'on the last step');
        $body = (string) $this->content();
        $input = strpos($body, 'name="' . $this->field($item, 1, 'Name', '') . '"');
        $this->assertLessThan(strpos($body, 'name="Notes"'), $input, 'before the order notes');

        $this->post('checkout/ConfirmationForm', [
            'Notes' => '',
            'ReadTermsAndConditions' => 1,
            'action_checkoutSubmit' => 1,
        ]);
        $this->assertStringContainsString('Please enter a name for attendee 1 of Pottery', $this->refusal());
        $this->assertTrue($this->reload($order)->IsCart());

        $this->post('checkout/ConfirmationForm', $this->attendees($item, [1 => 'Alice'], '') + [
            'Notes' => '',
            'ReadTermsAndConditions' => 1,
            'action_checkoutSubmit' => 1,
        ]);
        $this->assertFalse($this->reload($order)->IsCart(), 'placed');
        $this->assertSame([1 => 'Alice'], $this->names($item));
    }

    /**
     * @return array{0: Order, 1: \SilverShop\Model\OrderItem}
     */
    private function withDetailsCart(): array
    {
        [$order, $item] = $this->cart($this->classSession(), 1);

        return [$this->withDetails($order), $item];
    }
}

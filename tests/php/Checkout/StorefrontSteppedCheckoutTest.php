<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverShop\Checkout\Step\Address as AddressStep;
use SilverShop\Checkout\Step\ContactDetails;
use SilverShop\Checkout\Step\Summary;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverStripe\Core\Config\Config;
use SilverStripe\View\SSViewer;

/**
 * The attendees on the contact details step of the stepped checkout inside the checkout part of
 * silvershop-suite/storefront-components (A4): later steps wait for them, each error at its field. Runs only where
 * storefront-components is installed (gate.sh A4=1).
 */
class StorefrontSteppedCheckoutTest extends CourseCheckoutTestCase
{
    private const PART = 'SilverShop\\StorefrontComponents\\Checkout\\CheckoutPart';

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
        if (!class_exists(self::PART)) {
            $this->markTestSkipped('silvershop-suite/storefront-components is not installed');
        }
        Config::modify()->set(self::PART, 'enabled', true);
        Config::modify()->set(self::PART, 'js', false);
        SSViewer::set_themes([
            'silvershop-suite/storefront-components:/parts/checkout',
            '/tests/php/themes/coursetest',
            SSViewer::DEFAULT_THEME,
        ]);
        Config::modify()->set(CheckoutPage::class, 'steps', [
            'contactdetails' => ContactDetails::class,
            'shippingaddress' => AddressStep::class,
            'billingaddress' => AddressStep::class,
            'summary' => Summary::class,
        ]);
        Config::modify()->set(CheckoutPage::class, 'first_step', 'contactdetails');
    }

    public function testTheContactStepAsksAndLaterStepsWait(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 1);
        $this->withDetails($order);

        $this->get('checkout/contactdetails');
        $this->assertStringContainsString('data-silvershop-checkout', (string) $this->content(), 'the part is on');
        $this->assertCount(1, $this->inputs($this->field($item, 1, 'Name')));

        $later = $this->get('checkout/shippingaddress');
        $this->assertSame(302, $later->getStatusCode(), 'a later step waits for the attendees');
        $this->assertStringContainsString('contactdetails', (string) $later->getHeader('Location'));

        $this->post('checkout/ContactDetailsForm', $this->customer() + [$this->field($item, 1, 'Name') => 'Alice']
            + ['action_checkoutSubmit' => 1]);
        $this->get('checkout/contactdetails');
        $this->assertSame('true', $this->inputs($this->field($item, 1, 'Email'))[0]['aria-invalid'] ?? null);
        $this->assertStringContainsString('Please enter an email for attendee 1 of Pottery', $this->fieldMessage(
            $this->field($item, 1, 'Email')
        ));

        $this->post('checkout/ContactDetailsForm', $this->customer() + $this->attendees($item, [1 => 'Alice'])
            + ['action_checkoutSubmit' => 1]);
        $this->assertSame(200, $this->get('checkout/shippingaddress')->getStatusCode());
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverStripe\Core\Config\Config;
use SilverStripe\View\SSViewer;

/**
 * The attendees inside the checkout part of silvershop-suite/storefront-components (A4): one block in a section of
 * the one-page form, before the terms, each error at its field and listed at the top. Runs only where
 * storefront-components is installed (gate.sh A4=1).
 */
class StorefrontCheckoutTest extends CourseCheckoutTestCase
{
    private const PART = 'SilverShop\\StorefrontComponents\\Checkout\\CheckoutPart';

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
    }

    public function testTheBlockIsOneSectionOfTheOnePageFormBeforeTheTerms(): void
    {
        [, $item] = $this->cart($this->classSession(), 2);

        $body = (string) $this->get('checkout')->getBody();

        $this->assertStringContainsString('data-silvershop-checkout', $body, 'the part is on');
        $this->assertCount(1, $this->inputs($this->field($item, 2, 'Email')));
        $section = (int) strpos($body, 'silvershop-checkout-section--extra');
        $heading = (int) strpos($body, 'Who is attending?');
        $seat = (int) strpos($body, 'attendee 1 of 2');
        $input = (int) strpos($body, 'name="' . $this->field($item, 1, 'Name') . '"');
        $terms = (int) strpos($body, 'ReadTermsAndConditions');
        $this->assertGreaterThan(0, $section);
        $this->assertGreaterThan($section, $heading, 'the heading is in the section');
        $this->assertGreaterThan($heading, $seat, 'the seat legends too');
        $this->assertGreaterThan($seat, $input);
        $this->assertLessThan($terms, $input, 'before the terms');
    }

    public function testAnErrorIsAtItsFieldAndListedAtTheTop(): void
    {
        [$order, $item] = $this->cart($this->classSession(), 1);
        $this->get('checkout');

        $this->sendOnePage([$this->field($item, 1, 'Name') => 'Alice']);

        $this->assertTrue($this->reload($order)->IsCart(), 'not placed');
        $this->get('checkout');
        $email = $this->inputs($this->field($item, 1, 'Email'));
        $this->assertSame('true', $email[0]['aria-invalid'] ?? null);
        $this->assertStringContainsString('Please enter an email for attendee 1 of Pottery', $this->fieldMessage(
            $this->field($item, 1, 'Email')
        ));
        $this->assertStringContainsString(
            'data-silvershop-checkout-error="' . $email[0]['id'] . '"',
            (string) $this->content(),
            'listed at the top with a link to the field'
        );
        $this->assertSame('Alice', $this->inputs($this->field($item, 1, 'Name'))[0]['value'] ?? null);
    }
}

<?php

declare(strict_types=1);

namespace SilverShop\Courses\Service;

use Psr\Log\LoggerInterface;
use SilverShop\Model\Order;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\ArrayData;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Sends the booking-confirmation email for an order with course lines (paid, or placed to pay on the day), with the
 * .ics calendar invite attached and an "add to calendar" link per session.
 *
 * Self-contained: it does not depend on silvershop-suite/order-notifications and uses its own sender resolution, so it works on a bare core install. Every step is guarded; a failure here never
 * disturbs the settled payment.
 */
class BookingConfirmationSender
{
    use Injectable;
    use Configurable;

    private static string $from_email = '';

    /**
     * Send the confirmation. Returns false (without throwing) on any failure or when there is nothing to send.
     */
    public function send(Order $order): bool
    {
        $recipient = $this->recipient($order);
        if ($recipient === '') {
            return false;
        }

        $courseItems = $order->hasMethod('getCourseItems') ? $order->getCourseItems() : null;
        if ($courseItems === null || !$courseItems->exists()) {
            return false;
        }

        try {
            $email = Email::create()
                ->setHTMLTemplate('SilverShop/Courses/Email/BookingConfirmationEmail')
                ->setPlainTemplate('SilverShop/Courses/Email/BookingConfirmationEmailPlain')
                ->setData($this->emailData($order, $courseItems))
                ->setTo($recipient)
                ->setFrom($this->senderEmail(), $this->senderName())
                ->setSubject(_t(
                    self::class . '.Subject',
                    'Your booking confirmation ({reference})',
                    ['reference' => (string) $order->getField('Reference') ?: (string) $order->ID]
                ));

            $ics = Injector::inst()->get(IcsGenerator::class)->forOrder($order);
            if ($ics !== null && $ics !== '') {
                $email->addAttachmentFromData($ics, 'booking.ics', 'text/calendar; charset=utf-8');
            }

            $email->send();

            return true;
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Courses, order %d: the booking confirmation could not be sent', $order->ID),
                ['exception' => $e]
            );

            return false;
        }
    }

    /**
     * @param iterable<\SilverShop\Model\OrderItem> $courseItems
     */
    protected function emailData(Order $order, iterable $courseItems): ArrayData
    {
        return ArrayData::create([
            'Order' => $order,
            'CourseItems' => $courseItems,
            'PaysOnTheDay' => $order->hasMethod('getPaysOnTheDay') && $order->getPaysOnTheDay(),
            'SiteConfig' => SiteConfig::current_site_config(),
        ]);
    }

    /**
     * Best-effort recipient resolution: the order's latest email, else the member's email.
     */
    protected function recipient(Order $order): string
    {
        if ($order->hasMethod('getLatestEmail') && $email = $order->getLatestEmail()) {
            return (string) $email;
        }
        if ($field = (string) $order->getField('Email')) {
            return $field;
        }
        $member = $order->hasMethod('Member') ? $order->Member() : null;
        if ($member && $member->exists() && $member->Email) {
            return (string) $member->Email;
        }

        return '';
    }

    public function senderEmail(): string
    {
        $configured = (string) static::config()->get('from_email');
        if ($configured !== '') {
            return $configured;
        }

        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasField('ContactEmail') && $siteConfig->ContactEmail) {
            return (string) $siteConfig->ContactEmail;
        }

        $admin = Email::config()->get('admin_email');
        if (is_array($admin)) {
            $admin = array_key_first($admin) ?: '';
        }

        return $admin ?: ('no-reply@' . (parse_url(Director::absoluteBaseURL(), PHP_URL_HOST) ?: 'example.com'));
    }

    public function senderName(): string
    {
        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasMethod('StoreProfileName') && $name = $siteConfig->StoreProfileName()) {
            return (string) $name;
        }

        return (string) $siteConfig->Title;
    }
}

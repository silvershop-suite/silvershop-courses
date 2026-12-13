<?php

declare(strict_types=1);

namespace SilverShop\Courses\Checkout;

use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Model\Order;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\EmailField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\Forms\TextField;

/**
 * Captures a name (and email) for every seat of every course line in the cart, at checkout — the event-ticketing
 * "register step" analogue. A qty-3 booking collects three distinct attendees, which a per-line identity hash
 * could not express, which is why attendees are a per-line {@link Attendee} has_many rather than add-to-cart data.
 *
 * It is a strict no-op when the cart has no course lines (the fields list is empty), so it can sit unconditionally
 * in the checkout config. Injected via silvershop/core's checkout config (see _config/courses.yml).
 */
class CourseAttendeesCheckoutComponent extends CheckoutComponent
{
    /**
     * Require a name for each attendee.
     */
    private static bool $require_name = true;

    /**
     * Require an email for each attendee (needed for the per-attendee reminder/.ics in v2; the booking
     * confirmation already goes to the buyer regardless).
     */
    private static bool $require_email = true;

    /**
     * Offer a free-text note field per attendee (dietary needs, accessibility, etc.).
     */
    private static bool $collect_notes = false;

    public function getFormFields(Order $order): FieldList
    {
        $fieldList = FieldList::create();
        $items = $this->courseItems($order);

        if ($items === []) {
            return $fieldList;
        }

        $fieldList->push(LiteralField::create(
            'CourseAttendeesHeading',
            '<h3 class="course-attendees__heading">'
            . _t(self::class . '.Heading', 'Who is attending?')
            . '</h3>'
        ));

        foreach ($items as $item) {
            $sessionLabel = $this->itemLabel($item);
            $quantity = max(1, (int) $item->Quantity);

            for ($seat = 1; $seat <= $quantity; $seat++) {
                $caption = $quantity > 1
                    ? _t(self::class . '.SeatCaption', '{session} — attendee {seat} of {total}', [
                        'session' => $sessionLabel,
                        'seat' => $seat,
                        'total' => $quantity,
                    ])
                    : $sessionLabel;

                $fieldList->push(LiteralField::create(
                    $this->fieldName($item->ID, $seat, 'Heading'),
                    '<p class="course-attendees__seat"><strong>'
                    . htmlspecialchars($caption, ENT_QUOTES)
                    . '</strong></p>'
                ));
                $fieldList->push(TextField::create(
                    $this->fieldName($item->ID, $seat, 'Name'),
                    _t(self::class . '.Name', 'Name')
                ));
                $fieldList->push(EmailField::create(
                    $this->fieldName($item->ID, $seat, 'Email'),
                    _t(self::class . '.Email', 'Email')
                ));

                if ((bool) static::config()->get('collect_notes')) {
                    $fieldList->push(TextareaField::create(
                        $this->fieldName($item->ID, $seat, 'Notes'),
                        _t(self::class . '.Notes', 'Notes (optional)')
                    )->setRows(2));
                }
            }
        }

        return $fieldList;
    }

    public function validateData(Order $order, array $data): bool
    {
        $result = ValidationResult::create();
        $requireName = (bool) static::config()->get('require_name');
        $requireEmail = (bool) static::config()->get('require_email');

        foreach ($this->courseItems($order) as $item) {
            $quantity = max(1, (int) $item->Quantity);
            $sessionLabel = $this->itemLabel($item);
            $session = $item->hasMethod('getCourseSession') ? $item->getCourseSession() : null;
            // Seats can go to someone else between the cart and the checkout, and a session can start meanwhile.
            if ($session && !$session->canPurchase(null, $quantity)) {
                $left = $session->isUpcoming() ? $session->seatsLeft() : null;
                $result->addError($left === null
                    ? _t(self::class . '.SessionUnavailable', '{session} can\'t be booked any more.', ['session' => $sessionLabel])
                    : _t(
                        self::class . '.SessionFull',
                        '{session} has {left} seat(s) left. Change the number in your cart.',
                        ['session' => $sessionLabel, 'left' => $left]
                    ));
            }

            for ($seat = 1; $seat <= $quantity; $seat++) {
                $name = trim((string) ($data[$this->fieldName($item->ID, $seat, 'Name')] ?? ''));
                $email = trim((string) ($data[$this->fieldName($item->ID, $seat, 'Email')] ?? ''));

                if ($requireName && $name === '') {
                    $result->addError(_t(
                        self::class . '.NameRequired',
                        'Please enter a name for attendee {seat} of {session}.',
                        ['seat' => $seat, 'session' => $sessionLabel]
                    ));
                }
                if ($requireEmail && $email === '') {
                    $result->addError(_t(
                        self::class . '.EmailRequired',
                        'Please enter an email for attendee {seat} of {session}.',
                        ['seat' => $seat, 'session' => $sessionLabel]
                    ));
                } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $result->addError(_t(
                        self::class . '.EmailInvalid',
                        'Please enter a valid email for attendee {seat} of {session}.',
                        ['seat' => $seat, 'session' => $sessionLabel]
                    ));
                }
            }
        }

        if (!$result->isValid()) {
            throw ValidationException::create($result);
        }

        return true;
    }

    public function getData(Order $order): array
    {
        $data = [];
        foreach ($this->courseItems($order) as $item) {
            foreach ($item->Attendees()->sort('Seat') as $attendee) {
                $seat = max(1, (int) $attendee->Seat);
                $data[$this->fieldName($item->ID, $seat, 'Name')] = $attendee->Name;
                $data[$this->fieldName($item->ID, $seat, 'Email')] = $attendee->Email;
                $data[$this->fieldName($item->ID, $seat, 'Notes')] = $attendee->Notes;
            }
        }

        return $data;
    }

    public function setData(Order $order, array $data): Order
    {
        foreach ($this->courseItems($order) as $item) {
            $quantity = max(1, (int) $item->Quantity);

            for ($seat = 1; $seat <= $quantity; $seat++) {
                $name = trim((string) ($data[$this->fieldName($item->ID, $seat, 'Name')] ?? ''));
                $email = trim((string) ($data[$this->fieldName($item->ID, $seat, 'Email')] ?? ''));
                $notes = trim((string) ($data[$this->fieldName($item->ID, $seat, 'Notes')] ?? ''));

                if ($name === '' && $email === '' && $notes === '') {
                    continue;
                }

                $attendee = Attendee::get()->filter([
                    'OrderItemID' => $item->ID,
                    'Seat' => $seat,
                ])->first();

                if (!$attendee) {
                    $attendee = Attendee::create();
                    $attendee->OrderItemID = $item->ID;
                    $attendee->Seat = $seat;
                }

                $attendee->Name = $name;
                $attendee->Email = $email;
                $attendee->Notes = $notes;
                $attendee->write();
            }
        }

        return $order;
    }

    /**
     * The order's course lines (lines whose buyable is a session). Empty on a cart without courses, which makes
     * the whole component a no-op.
     *
     * @return array<int, \SilverShop\Model\OrderItem>
     */
    protected function courseItems(Order $order): array
    {
        $items = [];
        foreach ($order->Items() as $item) {
            if ($item->hasMethod('getIsCourseLine') && $item->getIsCourseLine()) {
                $items[] = $item;
            }
        }

        return $items;
    }

    protected function itemLabel($item): string
    {
        if ($item->hasMethod('getCourseSession') && ($session = $item->getCourseSession())) {
            $product = $item->Product();
            $productTitle = ($product && $product->exists()) ? $product->Title . ' — ' : '';

            return $productTitle . $session->getTitle();
        }

        return (string) $item->Title;
    }

    protected function fieldName(int $itemID, int $seat, string $suffix): string
    {
        return sprintf('Attendee_%d_%d_%s', $itemID, $seat, $suffix);
    }
}

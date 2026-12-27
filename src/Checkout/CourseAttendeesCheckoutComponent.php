<?php

declare(strict_types=1);

namespace SilverShop\Courses\Checkout;

use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\CompositeField;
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
 * in the checkout config. The one-page checkout gets it from silvershop/core's checkout config (see
 * _config/courses.yml), the stepped checkout from {@see \SilverShop\Courses\Extension\SteppedCheckoutExtension}.
 *
 * The fields come as one block: a heading, then a fieldset per seat (its legend names the session and the seat).
 * A layout that sorts fields into sections (storefront-components) keeps the block together. Each error is about one
 * field; a session that can't be booked any more is said about the form.
 */
class CourseAttendeesCheckoutComponent extends CheckoutComponent
{
    /**
     * The name of the block that holds all attendee fields.
     */
    public const BLOCK = 'CourseAttendees';

    /**
     * Require a name for each attendee.
     */
    private static bool $require_name = true;

    /**
     * Require an email for each attendee, for the organiser to reach them. The booking confirmation goes to the buyer.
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

        $block = FieldList::create(LiteralField::create(
            'CourseAttendeesHeading',
            '<h3 class="course-attendees__heading">'
            . htmlspecialchars(_t(self::class . '.Heading', 'Who is attending?'), ENT_QUOTES)
            . '</h3>'
        ));

        foreach ($items as $item) {
            $sessionLabel = $this->itemLabel($item);
            $quantity = $this->quantity($item);

            for ($seat = 1; $seat <= $quantity; $seat++) {
                $caption = $quantity > 1
                    ? _t(self::class . '.SeatCaption', '{session} — attendee {seat} of {total}', [
                        'session' => $sessionLabel,
                        'seat' => $seat,
                        'total' => $quantity,
                    ])
                    : $sessionLabel;

                $seatFields = [
                    'Name' => TextField::create(
                        $this->fieldName((int) $item->ID, $seat, 'Name'),
                        _t(self::class . '.Name', 'Name')
                    ),
                    'Email' => EmailField::create(
                        $this->fieldName((int) $item->ID, $seat, 'Email'),
                        _t(self::class . '.Email', 'Email')
                    ),
                ];
                if ((bool) static::config()->get('collect_notes')) {
                    $seatFields['Notes'] = TextareaField::create(
                        $this->fieldName((int) $item->ID, $seat, 'Notes'),
                        _t(self::class . '.Notes', 'Notes (optional)')
                    )->setRows(2);
                }
                // The required message names the seat: the same label appears once per seat.
                foreach ($this->requiredSuffixes() as $suffix) {
                    $seatFields[$suffix]->setCustomValidationMessage(
                        $this->requiredMessage($suffix, $seat, $sessionLabel)
                    );
                }

                $block->push(
                    CompositeField::create(array_values($seatFields))
                        ->setName(sprintf('Attendee-%d-%d', $item->ID, $seat))
                        ->setTag('fieldset')
                        ->setLegend($caption)
                        ->addExtraClass('course-attendees__seat')
                );
            }
        }

        $fieldList->push(
            CompositeField::create($block)->setName(self::BLOCK)->addExtraClass('course-attendees')
        );

        return $fieldList;
    }

    /**
     * The name (and email) of every seat, as the config asks. The form marks them required; the message names the
     * seat ({@see getFormFields()}).
     *
     * @return array<int, string>
     */
    public function getRequiredFields(Order $order): array
    {
        $required = [];
        foreach ($this->courseItems($order) as $item) {
            for ($seat = 1; $seat <= $this->quantity($item); $seat++) {
                foreach ($this->requiredSuffixes() as $suffix) {
                    $required[] = $this->fieldName((int) $item->ID, $seat, $suffix);
                }
            }
        }

        return $required;
    }

    public function validateData(Order $order, array $data): bool
    {
        $result = ValidationResult::create();

        foreach ($this->courseItems($order) as $item) {
            $quantity = $this->quantity($item);
            $sessionLabel = $this->itemLabel($item);
            $session = $item->hasMethod('getCourseSession') ? $item->getCourseSession() : null;
            // Seats can go to someone else between the cart and the checkout, and a session can start meanwhile.
            if ($session && !$session->canPurchase(null, $quantity)) {
                $left = $session->isUpcoming() ? $session->seatsLeft() : null;
                $result->addError($left === null
                    ? _t(
                        self::class . '.SessionUnavailable',
                        '{session} can\'t be booked any more.',
                        ['session' => $sessionLabel]
                    )
                    : _t(
                        self::class . '.SessionFull',
                        '{session} has {left} seat(s) left. Change the number in your cart.',
                        ['session' => $sessionLabel, 'left' => $left]
                    ));
            }
        }

        foreach ($this->fieldErrors($order, $data) as $field => $message) {
            $result->addFieldError($field, $message);
        }

        if (!$result->isValid()) {
            throw ValidationException::create($result);
        }

        return true;
    }

    /**
     * Every seat of every course line has the details the config asks for (the saved attendees). The stepped
     * checkout asks again when it doesn't, for example after a seat was added in the cart.
     */
    public function isComplete(Order $order): bool
    {
        return $this->fieldErrors($order, $this->getData($order)) === [];
    }

    /**
     * Whether the order has a course line, so whether there is anything to ask.
     */
    public function hasCourseLines(Order $order): bool
    {
        return $this->courseItems($order) !== [];
    }

    /**
     * The saved attendees, one entry per field of every seat (empty for a seat nobody was named for yet).
     */
    public function getData(Order $order): array
    {
        $data = [];
        $notes = (bool) static::config()->get('collect_notes');
        foreach ($this->courseItems($order) as $item) {
            $attendees = [];
            foreach ($item->Attendees() as $attendee) {
                $attendees[(int) $attendee->Seat] = $attendee;
            }
            for ($seat = 1; $seat <= $this->quantity($item); $seat++) {
                $attendee = $attendees[$seat] ?? null;
                $data[$this->fieldName((int) $item->ID, $seat, 'Name')] = (string) $attendee?->Name;
                $data[$this->fieldName((int) $item->ID, $seat, 'Email')] = (string) $attendee?->Email;
                if ($notes) {
                    $data[$this->fieldName((int) $item->ID, $seat, 'Notes')] = (string) $attendee?->Notes;
                }
            }
        }

        return $data;
    }

    /**
     * One attendee per seat. A seat left empty, or one the cart no longer has (fewer seats), loses its attendee.
     */
    public function setData(Order $order, array $data): Order
    {
        foreach ($this->courseItems($order) as $item) {
            $quantity = $this->quantity($item);
            $attendees = [];
            foreach ($item->Attendees() as $attendee) {
                $seat = (int) $attendee->Seat;
                if ($seat < 1 || $seat > $quantity || isset($attendees[$seat])) {
                    $attendee->delete();
                    continue;
                }
                $attendees[$seat] = $attendee;
            }

            for ($seat = 1; $seat <= $quantity; $seat++) {
                $name = trim((string) ($data[$this->fieldName((int) $item->ID, $seat, 'Name')] ?? ''));
                $email = trim((string) ($data[$this->fieldName((int) $item->ID, $seat, 'Email')] ?? ''));
                $notes = trim((string) ($data[$this->fieldName((int) $item->ID, $seat, 'Notes')] ?? ''));
                $attendee = $attendees[$seat] ?? null;

                if ($name === '' && $email === '' && $notes === '') {
                    $attendee?->delete();
                    continue;
                }

                if (!$attendee) {
                    $attendee = Attendee::create();
                    $attendee->OrderItemID = (int) $item->ID;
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
     * A missing or invalid name/email per field, as field name => message.
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    protected function fieldErrors(Order $order, array $data): array
    {
        $errors = [];
        $requireName = (bool) static::config()->get('require_name');
        $requireEmail = (bool) static::config()->get('require_email');

        foreach ($this->courseItems($order) as $item) {
            $sessionLabel = $this->itemLabel($item);

            for ($seat = 1; $seat <= $this->quantity($item); $seat++) {
                $nameField = $this->fieldName((int) $item->ID, $seat, 'Name');
                $emailField = $this->fieldName((int) $item->ID, $seat, 'Email');
                $name = trim((string) ($data[$nameField] ?? ''));
                $email = trim((string) ($data[$emailField] ?? ''));

                if ($requireName && $name === '') {
                    $errors[$nameField] = $this->requiredMessage('Name', $seat, $sessionLabel);
                }
                if ($requireEmail && $email === '') {
                    $errors[$emailField] = $this->requiredMessage('Email', $seat, $sessionLabel);
                } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[$emailField] = _t(
                        self::class . '.EmailInvalid',
                        'Please enter a valid email for attendee {seat} of {session}.',
                        ['seat' => $seat, 'session' => $sessionLabel]
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * The order's course lines (lines whose buyable is a session). Empty on a cart without courses, which makes
     * the whole component a no-op.
     *
     * @return array<int, OrderItem>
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

    protected function quantity(OrderItem $item): int
    {
        return max(1, (int) $item->Quantity);
    }

    protected function itemLabel($item): string
    {
        if ($item->hasMethod('getCourseSession') && ($session = $item->getCourseSession())) {
            $product = $item->Product();
            if (!$product || !$product->exists()) {
                return $session->getTitle();
            }

            return _t(
                __CLASS__ . '.ItemLabel',
                '{course} — {session}',
                ['course' => (string) $product->Title, 'session' => $session->getTitle()]
            );
        }

        return (string) $item->Title;
    }

    /**
     * A field of one seat, e.g. "Attendee-12-1-Name". No underscore, so a namespaced name reads
     * "<component>_<field>" with one separator.
     */
    protected function fieldName(int $itemID, int $seat, string $suffix): string
    {
        return sprintf('Attendee-%d-%d-%s', $itemID, $seat, $suffix);
    }

    /**
     * The fields of a seat the config makes required.
     *
     * @return array<int, string>
     */
    private function requiredSuffixes(): array
    {
        return array_keys(array_filter([
            'Name' => (bool) static::config()->get('require_name'),
            'Email' => (bool) static::config()->get('require_email'),
        ]));
    }

    private function requiredMessage(string $suffix, int $seat, string $sessionLabel): string
    {
        return $suffix === 'Email'
            ? _t(
                self::class . '.EmailRequired',
                'Please enter an email for attendee {seat} of {session}.',
                ['seat' => $seat, 'session' => $sessionLabel]
            )
            : _t(
                self::class . '.NameRequired',
                'Please enter a name for attendee {seat} of {session}.',
                ['seat' => $seat, 'session' => $sessionLabel]
            );
    }
}

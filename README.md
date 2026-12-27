# SilverShop Courses

Sell **courses, classes and workshops** with [SilverShop](https://github.com/silvershop/silvershop-core) — online or
on location. A course is a product, so it reuses the whole commerce stack (cart, payment, VAT, invoice, order
history) with no new machinery. What this module adds is the *booking* layer:

- **Scheduled, seat-limited sessions** — a course has one or more dated sessions (online or on-location), each with
  its own price and seat capacity.
- **Seats** — a number per session. Placed orders count, cancelled ones don't. A full session, and one that has
  started, can't be booked. A session can be closed by hand, and the date choice says "full", "goes ahead" or how
  few seats are left.
- **Minimum** — "goes ahead from 8": customers see when a session goes ahead, staff see how many it still needs.
- **Pay on the day** — optional, for a cart with nothing but courses: the booking is placed unpaid, holds its seats and
  gets its confirmation at once.
- **Waitlist** — customers can ask for an email when a full session has a seat again, with
  [`silvershop-suite/stock-alerts`](https://github.com/silvershop-suite/silvershop-stock-alerts).
- **Per-seat attendee capture at checkout** — a name/email per booked seat, so a qty-3 booking names three people.
- **Booking confirmation email + `.ics`** — a calendar invite is generated and attached, with a tokenised
  "Add to calendar" link. It goes once per order.
- **Attendees on the order screen** of [`silvershop-suite/order-admin`](https://github.com/silvershop-suite/silvershop-order-admin),
  under the booked line.
- **Course materials** — gated downloadable files via
  [`silvershop-suite/downloads`](https://github.com/silvershop-suite/silvershop-downloads).

## This module is NOT a Learning Management System

By design, it owns only the **commerce + seated-booking** half, exactly as WooCommerce (core + Bookings) and Shopify
(commerce + a courses app) split it. It has **no** lessons, drip/scheduled release, quizzes, progress tracking,
completion or certificates, and no student portal. If you need those, use a dedicated LMS (LearnDash, Teachable,
Thinkific, Kajabi, Moodle) and connect it through the access-granted seam below. In-module content tops out at
**gated materials** (files), not lessons.

## Requirements

- PHP 8.3+
- `silverstripe/framework` ^6, `silverstripe/cms` ^6
- `silvershop/core` ^6.4

Everything below is **optional** (`suggest`) and consumed guarded, so courses works with or without each:

| Module | What it adds to a course |
|---|---|
| `silvershop/stock` | Stock as the limit, for a session without a number of seats. See [Seats](#seats) |
| `silvershop-suite/stock-alerts` | The [waitlist](#waitlist) of a full session |
| `silvershop-suite/downloads` | Course materials (paid-grant gated files) |
| `silvershop-suite/order-notifications` | Your own email per order status, next to the booking confirmation |
| `silvershop-suite/storefront-components` | The dates as choices, the waitlist form, and a checkout without delivery |
| `silvershop-suite/order-admin` (1.0.2+) | The attendees under the line on the order screen |
| `omnipay/manual` | [Pay on the day](#pay-on-the-day) |

## Modelling

A **session is a `Variation` subtype** (`ClassSession extends SilverShop\Model\Variation\Variation`). This is the
maximum-reuse choice: a variation already *is* a buyable, so cart lines split per session automatically, each session
carries its own price and `canPurchase()`, and modules that work with variations work with sessions. The
attribute-matrix CMS UI a
variation normally gets is replaced by a session schedule grid, and the session carries real date/online/venue
fields.

### Seats

Fill in **Seats** for every session, in the course's Sessions tab or on the session itself. Empty means that nobody can
book it; the course shows a warning. With `silvershop/stock` you can keep stock for a session instead and leave Seats
empty. When a session has both, the seats count.

The Sessions tab shows per session how many seats are **booked** ("10 of 12") and its **status**: open, goes ahead,
needs 3 more, full, closed or past.

**Closed for booking** stops all bookings, for instance when a session is full through bookings made by phone.
Customers see it as full; opening it again tells who is on the waitlist.

**Goes ahead from** is the minimum. The seats that count are the same as above: placed orders (also unpaid ones that
pay on the day), not carts or cancelled ones. Once it is reached the date choice says "goes ahead". Nothing is
cancelled by itself: staff see "needs 3 more" and decide.

The date choice of `CourseAddProductForm` adds to each date what a customer should know (`ClassSession::
getAvailabilityNote()`): "full", "goes ahead", and "2 seats left" once `ClassSession.few_seats_left` (3) or fewer are
left. Adding more seats than there are says so ("This date is full.", "Only 1 seat left on this date."), in the cart's
own check, so also when a theme adds to the cart without reloading the page and on the cart page.

### The last seat goes once

Two customers can't both book the last seat:

- **While a customer pays online, the seats of the cart are held** for `OrderCoursesExtension.seat_hold_minutes` (15):
  from the moment the payment starts, nobody else can take them. A payment that comes back within that time finds
  them free; one that is given up frees them once the time is over.
- **When a checkout form is sent with courses in the cart, the sessions are locked** (a database lock per session, on
  MySQL through Silverstripe's `Database::getLock()`) and the cart is checked again. A customer who sends at the same
  moment as another waits for the other one and then finds the seat taken: core takes the line out and says so.

Held seats count as taken for whoever else wants them, not for the minimum ("goes ahead") and not as "booked" in the
CMS: only placed orders are bookings.

### A course without dates

A course that isn't self-paced is booked per session. Without upcoming sessions it can't be bought, and its page shows
"There are no dates to book at the moment." instead of the form (no quantity, no button), so it is never sold as a
plain product without a date.

### Waitlist

With `silvershop-suite/stock-alerts` a customer can leave an email address at a full session. The form comes with
`silvershop-suite/storefront-components`; without that, post to stock-alerts' own `stock-alert/subscribe`. Everybody on
the list gets one email as soon as a seat is free, because:

- a booking is cancelled, by the customer or by the shop;
- the shop adds seats;
- stock-alerts' own scan finds a free seat (an order that was deleted, for example).

Whoever books first has the seat: the list doesn't keep it for anybody. Nobody is told about a session that has started.
The emails go through the job queue, see the README of stock-alerts.

### Delivery

A course is never delivered. With only courses in the cart, the checkout of `silvershop-suite/storefront-components`
(1.0.4 or later) asks one address, for the invoice, and no delivery method. With silvershop/shipping 3.3 or later such an
order needs no shipping method, also without that module. An order with something else in it is delivered as usual.

### Online sessions

The **join link** of an online session is for customers who have paid: it is in the booking email, in the calendar file
and, with `$PaidJoinLink`, on the order line. Until then those only say that the session is online. A link you fill in
or change later is the one they see from then on.

A **self-paced course** (`IsSelfPaced`) has no sessions — buying it is a plain product purchase that grants immediate
access to the materials.

### Pay on the day

```yaml
SilverShop\Courses\Extension\OrderCoursesExtension:
  pay_on_the_day: true
```

With a cart that holds nothing but courses, the checkout then offers **pay on the day** next to the shop's other
payment methods; with anything else in the cart it doesn't. It is omnipay's Manual gateway under the name
`PayOnTheDay` (configured by this module), so `omnipay/manual` must be installed (not only for development). Its label
is a translation: `Gateway.PayOnTheDay` ("Pay on the day"), to change in the project's own lang files.

Such a booking is placed unpaid and holds its seats. The booking email goes when it is placed, with "You pay on the
day."; when staff mark the order as paid it doesn't go again. A booking paid online gets it when the payment is in.

## The LMS integration seam

On a paid order, for each line with a course the module fires an extension hook on the `Order` (`$session` is null for a
self-paced course):

```php
public function onCourseAccessGranted($member, $courseProduct, $session, $orderItem): void
{
    // enrol $member in your LMS for $courseProduct / $session
}
```

Add an `Order` extension that implements it, as the bridge to your LMS. There is none in this module. This is
the single, documented content-delivery boundary — mirroring the WooCommerce→Sensei bridge and Shopify Flow's "grant
access on purchase". A no-op when nothing implements it.

## Configuration

```yaml
# Turn off the built-in booking confirmation (e.g. to let order-notifications own it)
SilverShop\Courses\Extension\OrderCoursesExtension:
  send_booking_confirmation: false
  # Offer "pay on the day" for a cart with only courses (needs omnipay/manual)
  pay_on_the_day: false
  # Minutes the seats of a cart stay held once its payment has started (0: not held)
  seat_hold_minutes: 15

# Show "2 seats left" in the date choice once this many or fewer are left (0: never)
SilverShop\Courses\Model\ClassSession:
  few_seats_left: 3

# Attendee capture
SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent:
  require_name: true
  require_email: true
  collect_notes: false

# .ics PRODID
SilverShop\Courses\Service\IcsGenerator:
  prodid: '-//Your Shop//Courses//EN'
```

### Attendees at checkout

The checkout asks a name (and email, per the config above) for every seat of every course line: a fieldset per seat,
named after the session and the seat. Each error is shown at its field. A cart without a course line shows nothing.

- **One-page checkout:** the block comes with core's checkout form (an Injector `calls:` entry in
  `_config/courses.yml`).
- **Stepped checkout:** `SteppedCheckoutExtension` puts the block on the contact details step when the checkout has
  one, else on the delivery address step, else on the last step (before the order notes). Core validates and saves it
  with that step; the summary sends the customer back to it while a seat has nobody (a seat added in the cart, for
  example). Choose another step, or none:

```yaml
SilverShop\Courses\Extension\SteppedCheckoutExtension:
  # 'auto' (default), 'contactdetails', 'shippingaddress', 'summary' or '' (none)
  step: 'summary'
```

A session that started, or has fewer seats left than the cart holds, can't be booked: core takes the line out of the
cart when the checkout loads it, and the attendee step (one-page or stepped) refuses it too, with the seats left.

The block sits in its own wrapper (`CourseAttendeesCheckoutComponent::BLOCK`), so a layout that sorts the checkout
fields into sections (silvershop-suite/storefront-components) keeps the heading and the seats together.

## Credits

Developed by Remy Vaartjes with the SilverShop-Suite Contributors. Licensed under BSD-3-Clause.

# SilverShop Courses

Sell **courses, classes and workshops** with [SilverShop](https://github.com/silvershop/silvershop-core) — online or
on location. A course is a product, so it reuses the whole commerce stack (cart, payment, VAT, invoice, order
history) with no new machinery. What this module adds is the *booking* layer:

- **Scheduled, seat-limited sessions** — a course has one or more dated sessions (online or on-location), each with
  its own price and seat capacity.
- **Seats = stock** — seat capacity and overbooking prevention ride [`silvershop/stock`](https://github.com/silvershop-suite/silvershop-stock).
- **Waitlist** — a full session's "join the waitlist" rides the back-in-stock engine in
  [`silvershop-suite/stock-alerts`](https://github.com/silvershop-suite/silvershop-stock-alerts).
- **Per-seat attendee capture at checkout** — a name/email per booked seat, so a qty-3 booking names three people.
- **Booking confirmation email + `.ics`** — a calendar invite is generated and attached, with a tokenised
  "Add to calendar" link.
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
| `silvershop/stock` | Seat capacity per session + overbooking guard ("N seats left" / "sold out") |
| `silvershop-suite/stock-alerts` | Waitlist (back-in-stock, relabelled "join the waitlist") |
| `silvershop-suite/personalisation` | Shares the per-line order-item display idiom used for the attendee roster |
| `silvershop-suite/downloads` | Course materials (paid-grant gated files) |
| `silvershop-suite/shippability` | Marks a course not-shippable so checkout skips the shipping address |
| `silvershop-suite/order-notifications` | Session reminders (T-24h) on top of the built-in confirmation (v2) |
| `silvershop-suite/product-status` | Registration lead-time / "closes in N days" |

## Modelling

A **session is a `Variation` subtype** (`ClassSession extends SilverShop\Model\Variation\Variation`). This is the
maximum-reuse choice: a variation already *is* a buyable, so cart lines split per session automatically, each session
carries its own price and `canPurchase()`, and — decisively — `silvershop/stock` and `silvershop-suite/stock-alerts`
already apply to variations, so **seats and the waitlist need no new plumbing**. The attribute-matrix CMS UI a
variation normally gets is replaced by a session schedule grid, and the session carries real date/online/venue
fields.

A **self-paced course** (`IsSelfPaced`) has no sessions — buying it is a plain product purchase that grants immediate
access to the materials.

## The LMS integration seam

On a paid order, for each course line the module fires an extension hook on the `Order`:

```php
public function onCourseAccessGranted($member, $courseProduct, $session, $orderItem): void
{
    // enrol $member in your LMS for $courseProduct / $session
}
```

Add an `Order` extension implementing it (e.g. a `silvershop/courses-lms` companion or a third-party bridge). This is
the single, documented content-delivery boundary — mirroring the WooCommerce→Sensei bridge and Shopify Flow's "grant
access on purchase". A no-op when nothing implements it.

## Configuration

```yaml
# Turn off the built-in booking confirmation (e.g. to let order-notifications own it)
SilverShop\Courses\Extension\OrderCoursesExtension:
  send_booking_confirmation: false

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

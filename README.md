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
- `silvershop/core` ^6.2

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

## Credits

Developed by Remy Vaartjes with the SilverShop-Suite Contributors. Licensed under BSD-3-Clause.

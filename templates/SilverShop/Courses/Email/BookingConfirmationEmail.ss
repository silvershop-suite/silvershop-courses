<!DOCTYPE html>
<html lang="$ContentLocale.ATT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><%t SilverShop\Courses\Service\BookingConfirmationSender.Title 'Your booking confirmation' %></title>
</head>
<body>
    <h1><%t SilverShop\Courses\Service\BookingConfirmationSender.EmailHeading 'Your booking is confirmed' %></h1>

    <% if $Order %>
        <p><%t SilverShop\Courses\Service\BookingConfirmationSender.Reference 'Order reference: {ref}' ref=$Order.Reference %></p>
    <% end_if %>

    <% loop $CourseItems %>
        <div class="course-booking">
            <h2>$Product.Title</h2>
            <p><strong><%t SilverShop\Courses\Model\ClassSession.WhenColumn 'When' %>:</strong> $SessionTitle</p>
            <% if $SessionVenue %>
                <p><strong><%t SilverShop\Courses\Model\ClassSession.Location 'Venue' %>:</strong> $SessionVenue</p>
            <% end_if %>
            <% if $SessionJoinLink %>
                <p><strong><%t SilverShop\Courses\Model\ClassSession.JoinLink 'Online join link' %>:</strong>
                    <a href="$SessionJoinLink">$SessionJoinLink</a></p>
            <% end_if %>

            <% if $AttendeeList %>
                <p><strong><%t SilverShop\Courses\Extension\OrderItemCoursesExtension.Attendees 'Attendees' %>:</strong></p>
                <ul>
                    <% loop $AttendeeList %>
                        <li>$Seat. $Summary</li>
                    <% end_loop %>
                </ul>
            <% end_if %>

            <% if $AddToCalendarLink %>
                <p><a href="$AddToCalendarLink"><%t SilverShop\Courses\Service\BookingConfirmationSender.AddToCalendar 'Add to calendar' %></a></p>
            <% end_if %>
        </div>
    <% end_loop %>

    <p><%t SilverShop\Courses\Service\BookingConfirmationSender.Attached 'A calendar invite (.ics) is attached to this email.' %></p>
</body>
</html>

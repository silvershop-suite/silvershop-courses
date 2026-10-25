<%t SilverShop\Courses\Service\BookingConfirmationSender.EmailHeading 'Your booking is confirmed' %>
<% if $Order %>
<%t SilverShop\Courses\Service\BookingConfirmationSender.Reference 'Order reference: {ref}' ref=$Order.Reference %>
<% end_if %>
<% loop $CourseItems %>
----------------------------------------
$Product.Title
<%t SilverShop\Courses\Model\ClassSession.WhenColumn 'When' %>: $SessionTitle
<% if $SessionVenue %><%t SilverShop\Courses\Model\ClassSession.Location 'Venue' %>: $SessionVenue
<% end_if %><% if $SessionJoinLink %><%t SilverShop\Courses\Model\ClassSession.JoinLink 'Online join link' %>: $SessionJoinLink
<% end_if %><% if $AttendeeList %><%t SilverShop\Courses\Extension\OrderItemCoursesExtension.Attendees 'Attendees' %>:
<% loop $AttendeeList %>  $Seat. $Summary
<% end_loop %><% end_if %><% if $AddToCalendarLink %><%t SilverShop\Courses\Service\BookingConfirmationSender.AddToCalendar 'Add to calendar' %>: $AddToCalendarLink
<% end_if %><% end_loop %>

<%t SilverShop\Courses\Service\BookingConfirmationSender.Attached 'A calendar invite (.ics) is attached to this email.' %>

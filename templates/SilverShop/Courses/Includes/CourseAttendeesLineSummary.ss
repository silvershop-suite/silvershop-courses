<% if $IsCourseLine %>
    <div class="course-line-summary">
        <% if $SessionTitle %>
            <p class="course-line-summary__session">$SessionTitle<% if $SessionVenue %> · $SessionVenue<% end_if %></p>
        <% end_if %>
        <% if $PaidJoinLink %>
            <p class="course-line-summary__join"><%t SilverShop\Courses\Service\BookingConfirmationSender.JoinLink 'Join link' %>: <a href="$PaidJoinLink">$PaidJoinLink</a></p>
        <% end_if %>
        <% if $AttendeeList %>
            <ul class="course-line-summary__attendees">
                <% loop $AttendeeList %>
                    <li>$Summary</li>
                <% end_loop %>
            </ul>
        <% end_if %>
        <% if $AddToCalendarLink %>
            <a class="course-line-summary__ics" href="$AddToCalendarLink"><%t SilverShop\Courses\Service\BookingConfirmationSender.AddToCalendar 'Add to calendar' %></a>
        <% end_if %>
    </div>
<% end_if %>

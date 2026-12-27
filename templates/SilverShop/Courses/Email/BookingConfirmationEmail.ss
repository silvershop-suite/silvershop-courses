<%-- Confirms a course booking, with the sessions and attendees; a calendar invite is attached.
     Rides core's shared shop-email shell (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the
     same header, footer and look as the other shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="course-booking" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title"><%t SilverShop\Courses\Service\BookingConfirmationSender.EmailHeading 'Your booking is confirmed' %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <% if $Order %><p><%t SilverShop\Courses\Service\BookingConfirmationSender.Reference 'Order reference: {ref}' ref=$Order.Reference %></p><% end_if %>
                                <% if $PaysOnTheDay %><p><%t SilverShop\Courses\Service\BookingConfirmationSender.PayOnTheDay 'You pay on the day.' %></p><% end_if %>
                                <% loop $CourseItems %>
                                    <div style="margin:14px 0;padding:12px 14px;border:1px solid #e5e5e5;background:#f8f8f8;">
                                        <p style="margin:0 0 6px;"><strong>$Product.Title</strong></p>
                                        <p style="margin:0;"><%t SilverShop\Courses\Model\ClassSession.WhenColumn 'When' %>: $SessionTitle</p>
                                        <% if $SessionVenue %><p style="margin:0;"><%t SilverShop\Courses\Service\BookingConfirmationSender.Where 'Where' %>: $SessionVenue</p><% end_if %>
                                        <% if $CurrentJoinLink %><p style="margin:0;"><%t SilverShop\Courses\Service\BookingConfirmationSender.JoinLink 'Join link' %>: <a href="$CurrentJoinLink">$CurrentJoinLink</a></p><% end_if %>
                                        <% if $AttendeeList %>
                                            <p style="margin:8px 0 0;"><%t SilverShop\Courses\Extension\OrderItemCoursesExtension.Attendees 'Attendees' %>:</p>
                                            <ol style="margin:4px 0 0;padding-left:18px;"><% loop $AttendeeList %><li>$Summary</li><% end_loop %></ol>
                                        <% end_if %>
                                        <% if $AddToCalendarLink %><p style="margin:10px 0 0;"><a class="silvershop-email__btn" href="$AddToCalendarLink"><%t SilverShop\Courses\Service\BookingConfirmationSender.AddToCalendar 'Add to calendar' %></a></p><% end_if %>
                                    </div>
                                <% end_loop %>
                                <p style="margin:18px 0 0;color:#888888;font-size:12px;"><%t SilverShop\Courses\Service\BookingConfirmationSender.Attached 'A calendar invite (.ics) is attached to this email.' %></p>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>

# Login Monitor

The Login Monitor module provides comprehensive tracking and monitoring of user
login activities on your Drupal site. It logs successful logins, failed login
attempts, and logout events, while offering configurable email notifications
and periodic statistical reports to help administrators monitor site security
and user activity patterns.


## Table of contents

- Requirements
- Installation
- Configuration
- Features
- CLI commands
- Security
- Troubleshooting
- FAQ
- Similar modules
- Support
- Maintainers


## Requirements

This module requires Drupal 11.4+ or Drupal 12 and the following modules:

- [Token](https://www.drupal.org/project/token)
- Core Options, User, and Views modules


## Installation

Install as you would normally install a contributed Drupal module.
For further information, see [Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-modules).

```bash
composer require drupal/login_monitor
drush en login_monitor
```

New installations enable login logging and email notifications by default. When
no email recipient is configured, notifications are sent to the site email
address.


## Configuration

1. Enable the module at Administration » Extend.
1. Navigate to Administration » Configuration » People » Login monitor settings
   (`/admin/config/people/login-monitor`) to configure the module.
1. Configure the following settings:
   - **Enable login logging**: Toggle logging of login events
   - **Send email notifications**: Enable email notifications for login events
   - **Delivery timing**: Choose when notifications are dispatched:
     - **After the response (recommended)**: Default on new sites. Queues the
       notification and attempts delivery after the response; cron handles
       remaining items and retries failed deliveries
     - **Immediate**: Sends the email during the login request
     - **Delayed (via cron)**: Queues notifications for delivery on the next
       cron run
   - **Notification rate limit**: Limit notification emails per IP address and
     event type per hour (defaults to 10; set to 0 to disable)
   - **Tracked user roles**: Select which user roles should be monitored (leave
     empty to monitor all roles; failed attempts for unknown usernames are
     always tracked)
   - **Email recipient**: Email address to receive notifications (defaults to
     the site email address if left empty)
   - **Email content**: Customize the notification email template using tokens
   - **Enable log cleanup**: Automatically remove old log entries during cron
     (disabled by default)
   - **Log retention days**: Number of days to retain login logs (defaults to
     365; allow more days than your report period plus cron delays when email
     reports are enabled)
   - **Enable email reports**: Send periodic statistical reports
   - **Report frequency**: Choose daily, weekly (starting Monday), or monthly
     (starting on the 1st) reports
   - **Report recipient**: Email address to receive statistical reports
     (defaults to the site email address if left empty)
1. Set permissions at Administration » People » Permissions:
   - **Administer Login Monitor settings**: Allows users to configure module
     settings
   - **View login log entities**: Allows users to view login logs
   - **Administer login log entities**: Allows full access to login log
     entities including deletion

All three permissions expose sensitive audit data or control notification
recipients and are marked as restricted permissions. Grant them only to trusted
operational or security roles.


## Features

### Login Activity Logging
- Tracks successful logins (including one-time login links)
- Logs failed login attempts (invalid users, valid users, blocked users)
- Records logout events
- Stores IP addresses, user agents, concurrent session counts, and timestamps

### Email Notifications
- After-the-response (deferred), immediate, or cron-queued email notifications
- Configurable email templates with token support
- Per-IP and event-type notification rate limiting
- Role-based filtering for notifications
- Customizable recipient addresses

### Statistical Reports
- Periodic email reports for complete calendar periods (daily, weekly starting
  Monday, monthly starting on the 1st)
- Sends the most recent complete period once if cron runs late, skipping older
  missed periods
- Flags partial reports when log cleanup has removed records from the period
- Login activity summaries, failed login attempt analysis, and user activity
  patterns

### Administrative Interface
- Login log viewer at Administration » Reports » Login Log
  (`/admin/reports/logins`)
- Filterable and sortable login event listings
- Detailed event information including IP addresses and user agents

### Data Management
- Configurable log retention periods
- Automatic cleanup of old log entries during cron
- Automatic deletion of logs linked to deleted user accounts
- Bulk operations for log management


## CLI commands

The module provides a command for manually processing statistical reports:

```bash
drush login-monitor:send-reports
```

The command runs the same report schedule checks as cron. It is useful for
testing report processing or manually processing a report that is due without
forcing an early report.

On Drupal 11.4 or later, the command is also available through Drupal core's
CLI:

```bash
vendor/bin/dr login-monitor:send-reports
```


## Security

### Input validation

Login Monitor records data from three trust boundaries:

- **Typed username**: Read from Drupal's login form state after the form
  validation pipeline has run. The module trims the value and truncates it to
  255 characters before account lookup, logging, tokens, or email.
- **IP address**: Read from Symfony's `Request::getClientIp()`. The stored
  field is limited to 39 characters for IPv4 and IPv6 values. If the site is
  behind a reverse proxy, configure Drupal's trusted proxy settings so
  `X-Forwarded-For` is trusted only from known proxy addresses.
- **User-Agent header**: Read from the current request headers. Control
  characters are removed and the value is truncated to 512 characters before
  storage.

Stored login records include usernames, IP addresses, user agents, event types,
timestamps, and user identifiers. Treat the login log as sensitive security and
personal data, and protect any custom Views or exports accordingly.

### Brute force

This module does not replace Drupal core authentication protections. Drupal core
flood control limits login attempts before this module records the allowed
attempts. Operators should verify the site's `user.flood` settings, including
IP-based limits (`ip_limit`, `ip_window`) and per-user limits (`user_limit`,
`user_window`).

Login Monitor adds its own email notification flood guard. By default, it sends
at most 10 notification emails per IP address and event type per hour. Attempts
over that limit are still handled by Drupal, but the notification email is
suppressed and a warning is written to the `login_monitor` log channel.


## Troubleshooting

### Email notifications are not being sent

Check the following:

- Verify that "Send email notifications" is enabled in the module settings
- Ensure a valid email recipient or site email address is configured
- Check that the user's role is included in the "Tracked user roles" setting
- Check the "Delivery timing" setting and verify that cron is running if using
  delayed or deferred delivery
- Check whether notifications are being suppressed by the notification rate
  limit in the `login_monitor` log channel
- Verify your site's email configuration is working correctly

### Login events are not being logged

Check the following:

- Verify that "Enable login logging" is enabled in the module settings
- Ensure the user's role is included in the "Tracked user roles" setting
- Verify that the site uses Drupal's standard login form (custom login forms or
  external identity providers may bypass standard form hooks)
- Review site logs for any database-related errors

### Reports are not being sent automatically

Check the following:

- Verify that "Enable email reports" is enabled
- Ensure cron is running regularly on your site
- Check that a valid report recipient or site email address is configured


## FAQ

**Q: Can I monitor login attempts for specific user roles only?**

**A:** Yes, use the "Tracked user roles" setting to specify which roles should
be monitored. Leave empty to monitor all users.

**Q: How do I customize the email notification content?**

**A:** Edit the "Email content" field in the module settings. You can use
tokens like `[login_monitor:event_type]`, `[login_monitor:event_type_label]`,
`[login_monitor:username]`, `[login_monitor:ip_address]`,
`[login_monitor:user_agent]`, and standard user tokens.

**Q: Can I export login data for analysis?**

**A:** Yes, the login log uses Views, so you can create custom Views to export
data in various formats (CSV, XML, etc.) or integrate with other modules.

**Q: What happens to old login logs?**

**A:** If log cleanup is enabled, logs older than the configured retention
period will be automatically deleted during cron runs. Otherwise, logs are
retained indefinitely. Deleting a user account also removes login logs linked
to that user.

**Q: Can I disable logging for certain login methods?**

**A:** The module logs all login events on Drupal's login forms and provides
role-based filtering to exclude specific user roles from monitoring.


## Similar modules

- [ECA: Event - Condition - Action](https://www.drupal.org/project/eca): A
  comprehensive event-driven automation framework that can handle user login
  events among many other Drupal events. While ECA is more powerful and
  flexible, it requires significant configuration and technical knowledge to
  set up login monitoring workflows. ECA is ideal for complex automation needs
  but overkill if you only need login monitoring.
- [Events Log Track](https://www.drupal.org/project/events_log_track): Logs
  more event types than just user logins. No email notifications or statistical
  reports.
- [Login History](https://www.drupal.org/project/login_history): Does not log
  failed login attempts and lacks role-based tracking, email notifications, and
  statistical reports. Provides a block with information about the user's last
  login.
- [User Update Notify](https://www.drupal.org/project/user_update_notify): Does
  not save logs. Focuses on user profile updates rather than login events and
  sends email notifications.


## Support

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/login_monitor).


## Maintainers

- Piotr Ramotowski - [ramotowski](https://www.drupal.org/u/ramotowski)

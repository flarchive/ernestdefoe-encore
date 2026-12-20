# Encore

[![Floxum code review](https://floxum.com/extension/ernestdefoe/encore/badge/review)](https://floxum.com/extension/ernestdefoe/encore#code-review)

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/ernestdefoe/encore.svg)](https://packagist.org/packages/ernestdefoe/encore)

A [Flarum 2](https://flarum.org) extension: discussions that post themselves on a schedule. The weekly "What are you working on?" thread, a daily check-in, a monthly sale thread, or a one-off announcement at 9:00 on Friday, posted as a moderator or a bot account.

![Schedules and the run log](screenshots/schedules.png)

## What it does

- **Schedules.** Moderators keep them on the Scheduled discussions page (`/encore`, linked in the sidebar). Each has a title and first post, tags, the account it posts as, and a repeat rule: once, every day, every week on chosen days, every month on a day, or every few days, at a time in its own timezone. It can start and end on dates or stop after a number of posts.
- **Placeholders.** `{date}`, `{weekday}`, `{day}`, `{month}`, `{year}`, `{week}`, `{time}` and `{count}` fill in with each post's date, in the forum's language; `{date:MMM D}` takes any [Carbon format](https://carbon.nesbot.com/docs/#api-localization). `{date+N}` and `{date-N}` (with or without a format) give the date N days later or earlier, up to 366, counted in the schedule's timezone so a daylight-saving change can't shift it: a weekly title `SOTD {day}-{date+6:D MMMM}` reads "SOTD 6-12 December", and `{date:D MMMM}-{date+6:D MMMM}` covers a week that crosses months ("27 December-2 January"). The form shows a live preview of the next post and the dates after it.
- **Normal discussions.** Each post goes through Flarum's own discussion endpoint as its author, so approval, tag permissions, mentions, follows, notifications and search all work as if the author had posted it.
- **Sticky and lock.** Optionally make the new discussion sticky or locked, and unsticky or lock the previous one when the next is posted (with Sticky and Lock enabled). The moderator who set up the schedule needs those permissions; if they don't have them, the discussion is still posted and the run log says why. Encore sets the sticky and locked flags on the discussion itself instead of through the Sticky and Lock extensions' actions, so a brand-new thread doesn't open with a "stickied" or "locked" event post under it.
- **Your words stay yours.** A schedule that posts as a moderator can only be reworded by that moderator or an admin. Schedules that post as the admin's accounts are shared by the whole team.
- **Normal limits apply.** The posting account is held to the forum's usual rules (approval, flood limits, Trust Levels' daily caps). If a post is refused, the run fails with the forum's own reason on the schedule and in the log, and the next post goes out on time. Give a bot account a group those limits skip.
- **Run log.** Every post (or failed attempt, with the reason) is logged, with a link to the discussion. Schedules can be paused, resumed, edited or posted right away with **Post now**.
- **Posted once.** Each slot is claimed before its discussion is started, so two overlapping scheduler runs or a restart mid-run never post it twice. If the scheduler was down, only the latest missed post goes out, and the log says how many were skipped.

![The schedule form with its live preview](screenshots/form.png)

<img src="screenshots/phone-dark.png" width="300" alt="Schedules on a phone, dark mode"> <img src="screenshots/phone.png" width="300" alt="The form's options and preview on a phone">

## Install

```sh
composer require ernestdefoe/encore
php flarum extension:enable ernestdefoe-encore
php flarum cache:clear
```

Enabling runs Encore's migrations; you can enable it in the admin panel under Extensions instead of with the command. Posts go out from Flarum's scheduler, so the server needs its cron entry:

```
* * * * * cd /path/to/flarum && php flarum schedule:run >> /dev/null 2>&1
```

## Update

```sh
composer update ernestdefoe/encore
php flarum migrate
php flarum cache:clear
```

## Settings

![The settings](screenshots/admin.png)

- **Accounts moderators can post as**: usernames (a bot account, say). Moderators can always post as themselves.
- **Forum timezone**: the timezone new schedules start in. Empty: each moderator's own.
- **Keep the run log for (days)**: how many days of run log to keep (365 by default, 7 to 3650).
- **Permissions**: who can manage schedules ("Manage scheduled discussions", Moderators by default), on the Permissions page. The account a schedule posts as needs permission to start discussions in its tags.

## Links

- [Support](https://ernestdefoe.online)
- [Packagist](https://packagist.org/packages/ernestdefoe/encore)
- [Buy me a coffee](https://buymeacoffee.com/ernestdefoe)

# Site Failure Alerts — for any PHP site

One file. PHP 7.4 or newer. No framework, no Composer, no dependencies. For the custom-built shop,
the in-house CRM, the ten-year-old PHP site nobody dares to touch.

The failures that cost the most make no noise. The site opens, uptime is green — and the nightly
import stopped on Friday, the checkout button vanished after a deploy, or the database has refused
connections since 3 a.m. Site Failure Alerts e-mails you when:

- **A page breaks** — error status, no answer, a blank page, or a piece of text that must be there
  (the "Place order" button, the price table) is gone.
- **One of your jobs stops** — each job ends with `php site-failure-alerts.php beat <name>`; you say
  how many hours may pass between two beats.
- **Nothing new happens** — a query you give returns the time of the latest order, message or sign-up;
  you say how many hours of silence is too much.
- **The database stops answering.**
- **PHP fatal errors appear** in the error log (only new lines are read, and only counted).
- **The mail server stops answering** (it connects and reads the greeting; it logs in to nothing).

One e-mail when something goes wrong, one when it is back to normal. Alerts can go through SMTP
directly, so a broken `mail()` does not also break the alert. Everything is also written to
`site-failure-alerts-data/alerts.log`.

## Install

1. Copy `site-failure-alerts.php` to the server, outside the web root if you can.
2. Copy `site-failure-alerts.config.example.php` to `site-failure-alerts.config.php` next to it and fill in what applies.
3. Add to the crontab:

   ```cron
   */15 * * * * php /path/to/site-failure-alerts.php check
   ```

4. `php site-failure-alerts.php test-mail` — does the alert arrive?
   `php site-failure-alerts.php status` — what each check reads right now.

**And if cron itself stops?** Then nothing run by cron can notice. Add one line at the top of the
site's `index.php`: `require '/path/to/site-failure-alerts.php';` — when cron has not run the
checks for 30 minutes, the next page visit runs them after the response has been sent, and tells
you once that cron is not doing it.

## Privacy

It counts and reads dates only — never the rows themselves, never the text of a log line. Its
only requests are to your own pages, your own database and your own mail server. Its files (state,
beats, lock, log) stay in `site-failure-alerts-data/`, which is closed to the web.

## What it does not do

It watches one site with fixed thresholds you choose. It does not learn what is normal for each
site, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client sites?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after — custom PHP, WordPress, Laravel, Drupal, Magento and more — against its own normal, and
gives your team one prioritised list: what needs a person now, what can wait, and what can be left alone.

## License

MIT.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [A blank page that returns 200: why uptime stays green while the site is broken](https://www.ark-manager.com/php-site-blank-page-no-error/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)

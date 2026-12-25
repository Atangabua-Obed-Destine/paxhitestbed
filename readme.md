<p align="center"><img src="https://laravel.com/assets/img/components/logo-laravel.svg"></p>

<p align="center">
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/laravel/framework.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/d/total.svg" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/v/stable.svg" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/license.svg" alt="License"></a>
</p>

## Reports to the EdutrustPay console

The body that owns this institute has a console, EdutrustPay. This system sends
it the institute's figures every night, signed, over outbound HTTPS. Nothing
reaches in from outside, and sending changes nothing in the books here: it reads
them and writes only to its own table, `edutrustpay_outbox`.

The connection is set under **Settings, EdutrustPay Reporting**. The same page
says whether it is sending, how the last night went, and has **Send reports now**.

### What is sent

| Document | What it holds |
|---|---|
| Monthly report | Income and spending by account class, cash, what is owed, fees of the school year, salaries, counts of students and staff, how the books were kept |
| Daybook | Every movement of cash and bank in the month, line by line, with names |
| Budget sheet | Each budget line: budget, this month, so far this year |
| Check-in | That the system is alive, and what could not be prepared or delivered |

How the figures are counted:

- **What students owe** is counted once, fee by fee, on the last day of the
  month: the fee less discounts, plus fines, less what was paid. The age of a
  debt runs from the date it was due. Other customers come from the ledger. When
  the ledger and the fees do not say the same, the fees are sent and the
  difference is shown on the settings page.
- **Cash**: money in less money out in the daybook is the change in cash in the
  report. An entry and its reversal in the same month are both left out. A later
  reversal is a line with a minus.
- **Way of paying** is the one recorded with the payment. It is never guessed.
- **Share of fees in cash** is of the money whose way of paying is known. When
  more than a fifth of it is not (`EDUTRUSTPAY_CASH_SHARE_MAX_UNKNOWN`), that part
  of the report is left out.
- **Staff cost** is the salaries paid for the month, with the employer's share and
  before loan repayments are taken off. **Taxes and social insurance** is what was
  kept back and not yet paid over on the last day of the month.
- **Budget sheet**: money on no budget line is shown as "Not on a budget line".
  With the part "Other", the sheet adds up to the daybook.

What this system cannot work out is left out, and the console says it is not
sent. It is never sent as zero.

### Which months go

Every night each job looks at every month already sent, at this school year and
the last, and at the month in progress. A month goes again only when something in
it changed, so a payment dated back into March reaches the console the night
after. Unchanged months are not sent.

A month that held money and has no entry left in the accounts is not sent over
the good one: the settings page says so. If it is right that it is empty, run the
job for that month with `--allow-empty`.

### The jobs

| When | Command |
|---|---|
| 03:00 | `php artisan edutrustpay:report --months=3 --to-date` |
| 03:15 | `php artisan edutrustpay:daybook --months=3 --to-date` |
| 03:30 | `php artisan edutrustpay:budget-sheet --months=3 --to-date` |
| every hour | `php artisan edutrustpay:flush` (delivers what is waiting) |
| 05:30 | `php artisan edutrustpay:heartbeat` (check-in) |

They are in `app/Console/Kernel.php` and run when the scheduler runs. A computer
that starts these commands one by one from the Windows Task Scheduler works too:
give its tasks the same options. **Without `--to-date` the month in progress is
not sent.**

- `edutrustpay:report 2026-03 2026-04` does only those months; so do the other two.
- `--dry-run` shows the figures and sends nothing.
- A month whose accounting period is closed is sent as final, and one still open as
  open. A month with no accounting period counts as final ten days after it ended.
- `edutrustpay:flush --retry-failed` sends again what the console refused, once the
  cause is put right.
- `edutrustpay:doctor` checks the installation, the connection and one month.

A month that could not be prepared is tried again by the hourly delivery, up to
six times a day, and so is a night the computer was off. Until it works, the
settings page and the check-in say which months are missing.

### After an update of this system

```
composer reinstall edutrustpay/reporting-contract
php artisan migrate
php artisan config:clear
php artisan edutrustpay:doctor
```

The first line is needed even after `composer install`: the contract is a package
inside this repository and keeps its version, so Composer does not see that it
changed. `edutrustpay:doctor` says when it was forgotten.

When an update changes how figures are counted, every month sent before goes once
more the first night, and the console may ask about old months that changed.

### Tests

```
php scripts/edutrustpay_daybook_test.php
php scripts/edutrustpay_report_test.php
php scripts/edutrustpay_budget_sheet_test.php
php scripts/edutrustpay_jobs_test.php
```

They run on the database in `.env`, make up their own school inside a transaction,
take it back at the end, and send nothing.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 1400 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[British Software Development](https://www.britishsoftware.co)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- [UserInsights](https://userinsights.com)
- [Fragrantica](https://www.fragrantica.com)
- [SOFTonSOFA](https://softonsofa.com/)
- [User10](https://user10.com)
- [Soumettre.fr](https://soumettre.fr/)
- [CodeBrisk](https://codebrisk.com)
- [1Forge](https://1forge.com)
- [TECPRESSO](https://tecpresso.co.jp/)
- [Runtime Converter](http://runtimeconverter.com/)
- [WebL'Agence](https://weblagence.com/)
- [Invoice Ninja](https://www.invoiceninja.com)
- [iMi digital](https://www.imi-digital.de/)
- [Earthlink](https://www.earthlink.ro/)
- [Steadfast Collective](https://steadfastcollective.com/)
- [We Are The Robots Inc.](https://watr.mx/)
- [Understand.io](https://www.understand.io/)
- [Abdel Elrafa](https://abdelelrafa.com)
- [Hyper Host](https://hyper.host)

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-source software licensed under the [MIT license](https://opensource.org/licenses/MIT).

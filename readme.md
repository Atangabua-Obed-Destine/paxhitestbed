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
  month: the fee less discounts, plus fines, less what was paid. It is what the
  Fees Report of this system says is outstanding. The age of a debt runs from the
  date it was due. Other customers come from the ledger. When the ledger and the
  fees do not say the same, the fees are sent and the difference is shown on the
  settings page.
- **Cash**: money in less money out in the daybook is the change in cash in the
  report. An entry and its reversal in the same month are both left out. A later
  reversal is a line with a minus.
- **Way of paying** is the one recorded with the payment. It is never guessed: a
  fee paid in two ways has a line for each in the daybook, and a payment no
  receipt speaks for has none. Of a payment without a receipt the way is known only
  while it is the last one on its fee.
- **Entries reversed** counts a correction in the month it was made in, once. An entry
  taken back in a later month leaves the count of its own month alone, also among the
  entries added after that month had ended.
- **Staff cost** is the salaries paid for the month, with the employer's share and
  before loan repayments are taken off. **Taxes and social insurance** is what was
  kept back and not yet paid over on the last day of the month.
- **Budget sheet**: money on no budget line is shown as "Not on a budget line".
  With the part "Other", the sheet adds up to the daybook.

What the fee figures mean, the same in every system that reports to EdutrustPay:

- `collected`: all money received for fees and kept, up to the end of the month:
  money set against fees, money held as credit or paid ahead, and money paid
  before the school began to use the system (it was received). Using a credit is
  not receiving money again. A refund takes the money off on the day of the
  refund.
- `collection_rate`: the part of what was billed that has been paid: (expected
  less owed) divided by expected, between 0 and 1. Money paid ahead does not
  raise it.
- `cash_share`: of the money received with a known way of paying, the part in
  notes and coins; credit used and money from before the system are not in it.
- So collected less (expected less owed) is what was received and is set against
  no fee; the console shows exactly that. In the fee position of the year
  (`operational.fees`), expected less collected stays equal to owed less overpaid.
- When nothing was billed by the end of the month, these figures and the fee
  position of the year are left out and the settings page says why. They are never
  sent as zeros.

In this system:

- An applicant's admission fee is in `collected` from the day it was paid. It is
  billed, and no longer set against no fee, once the applicant is enrolled.
- A closed month stays as it was closed, as in the ledger. A payment cancelled
  after its month was closed counts until the day it was cancelled, and one typed
  with a day in a closed month counts from the day it was typed. So a payment
  cancelled, and then typed again with a day in a closed month, is never counted
  twice. While the month is open, a payment counts on its own day, and one cancelled
  was never there.
- When a payment of a closed month is typed again with a day in a month still open,
  the ledger has both until the day of the cancellation. A payment typed on the same
  fee within seven days after a cancellation is taken for the one that replaces it, and
  the first then counts only until the day of the new one. Typed before the
  cancellation, more than seven days after it, or on another fee, it is a payment of
  its own, and both count until the day of the cancellation.
- The budget sheet does not keep to that: it follows the school's own budget page,
  which counts a fee payment on its own day whether the month is closed or not. When a
  payment of a closed month is cancelled, typed again or typed late, the budget sheets
  from that month on change and go again. The report and the daybook of the closed
  month do not. The last row of the sheet takes the difference off.
- Money from before the system is typed here with its own day and way of paying,
  so it cannot be told from other payments and is in `cash_share` too.
- When more than a fifth of the money has no known way of paying
  (`EDUTRUSTPAY_CASH_SHARE_MAX_UNKNOWN`), `cash_share` would be a guess. The
  contract does not take the others without it, so all of them are left out. The
  same when no fee has been received yet.

What this system cannot work out is left out, and the console says it is not
sent. It is never sent as zero. The settings page says for which months a part is
left out, and why.

### Which months go

Every night each job looks at every month already sent, at this school year and
the last, and at the month in progress. A month goes again only when something in
it changed, so a payment dated back into March, while March is open, reaches the
console the night after. Unchanged months are not sent, but for one case: a month
sent while it was still running goes once more after it has ended, because what was
owed was as at the day it was written.

A month that held money and has no entry left in the accounts is not sent over
the good one: the settings page says so. If it is right that it is empty, run the
job for that month with `--allow-empty`. The same for a daybook or a budget sheet that
could still be made from receipts and payments: it would lack what only the accounts
have. Once `edutrustpay:report` has gone with `--allow-empty` for the months the page
names, the others follow the next night.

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
not sent**, and the settings page and `edutrustpay:doctor` say so.

The settings page says **Running** a minute or two after the scheduler was set up, and
where the commands are started one by one after the second hourly delivery. A command
run once by hand does not count: the page then says **Not known yet**.

- `edutrustpay:report 2026-03 2026-04` does only those months; so do the other two.
- `--dry-run` shows the figures and sends nothing.
- A month whose accounting period is closed is sent as final, and one still open as
  open. A month with no accounting period counts as final ten days after it ended.
- `edutrustpay:flush --retry-failed` sends again what the console refused, once the
  cause is put right.
- `edutrustpay:doctor` checks the installation, the connection and one month.

"Test connection" on the settings page says the name of the school the key belongs
to, and whether the reference is that school's: copy both from the same page of the
console. An older console gives no name, and then the test says so.

Only the console's own word counts as delivered, and as refused. Without internet,
when something else answers, such as the sign-in page of a hotspot, or when the school
is switched off on the console, everything waits here, however long, and goes when that
is over: with the first hourly delivery after. Such a try is never counted. What
the console refused for another reason, or failed on twelve times itself, is shown on
the settings page, and prepared and sent again the next night.

A month that could not be prepared is tried again by the hourly delivery, up to
six times a day, and so is a night the computer was off. Until it works, the
settings page and the check-in say which months are missing. Where the computer is off
at 05:30, the first hourly delivery from 06:00 on makes the check-in of the day.

### After an update of this system

```
composer install
php artisan migrate
php artisan config:clear
php artisan edutrustpay:doctor
```

The contract with the console is a package inside this repository, and what runs is
the copy of it in `vendor`. The first line renews that copy;
`composer reinstall edutrustpay/reporting-contract` renews it whatever Composer
thinks is there. When that or the migration was forgotten, reports still go, by the
older rules, and the jobs do not count as failed. The settings page, the jobs and
`edutrustpay:doctor` say what is left to run.

On Windows, look at the tasks too. Where the Task Scheduler starts the jobs one by
one, the tasks for `edutrustpay:report`, `edutrustpay:daybook` and
`edutrustpay:budget-sheet` need `--to-date` at the end; tasks made before 25 December
2026 do not have it. The script `scripts/windows/install-tasks.ps1` that comes with the
EdutrustPay console, not with this system, makes these tasks anew and adds it: run it
again with `-Schools` and the folder of this system. Older copies of the script do not
add it. Tasks that start `schedule:run` need nothing.

Whoever changes the package raises the version in its `composer.json` and in
`composer.lock`. Otherwise `composer install` does not see that it changed.

When an update changes how figures are counted, every month sent before goes once
more the first night, and the console may ask about old months that changed.

### Tests

```
php scripts/edutrustpay_daybook_test.php
php scripts/edutrustpay_report_test.php
php scripts/edutrustpay_fees_test.php
php scripts/edutrustpay_closed_months_test.php
php scripts/edutrustpay_budget_sheet_test.php
php scripts/edutrustpay_jobs_test.php
```

They run on the database in `.env`, make up their own school inside a transaction,
take it back at the end, and send nothing. The contract has a test of its own, the
same as on the console:

```
php vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php packages/reporting-contract/tests/ContractTest.php
```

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

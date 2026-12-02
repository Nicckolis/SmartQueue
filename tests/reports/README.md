## Reporting backend tests

From the repository root, run `composer install` and start MySQL.
Enable the PHP `pdo_mysql`, `mbstring`, and `dom` extensions.
Set `QUEUESMART_DB_USER` and `QUEUESMART_DB_PASSWORD` for a local MySQL
account that can create and drop temporary databases.

The database tests load `database/schema.sql` and test data into a temporary
database. You do not need to import the schema manually or set
`QUEUESMART_DB_NAME`. Your application database is not changed.

The tests cover administrator access, date and service filters, report totals,
average wait times, empty results, and PDF exports.

Run the reporting PHPUnit tests:

```sh
vendor/bin/phpunit -c phpunit.xml tests/reports --testdox
```

To include line coverage, enable Xdebug in CLI PHP and run:

```sh
XDEBUG_MODE=coverage vendor/bin/phpunit -c phpunit.xml tests/reports --coverage-text
```

To check login, permissions, filters, and PDF downloads over HTTP, run the
separate smoke test:

```sh
php tests/reports/report-http-smoke.php
```

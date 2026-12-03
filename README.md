# QueueSmart System

When viewing/testing admin pages use the default admin login
Default Admin Account:
email: adminDefault@gmail.com
password: 12345

## Local backend setup

Use MySQL 8.4, Composer, and PHP 8.3+ with `pdo_mysql`, `mbstring`, `dom`, and `xmlwriter` enabled.

Start MySQL and open a Bash or zsh terminal in the project folder containing `composer.json`. If you’ve already set up the project, skip to [Start the app](#start-the-app).

### First-time setup

**1. Install the PHP dependencies.** Run this once per checkout and again if `composer.lock` changes.

```sh
composer install
```

**2. Create the database.** Skip this step if you already have a QueueSmart database with the schema loaded.

Open the MySQL client using your local MySQL username. This example uses `root`.

```sh
mysql -h 127.0.0.1 -u root -p
```

Enter your MySQL password. At the `mysql>` prompt, run:

```sql
CREATE DATABASE queuesmart_dev CHARACTER SET utf8mb4;
USE queuesmart_dev;
SOURCE database/schema.sql
SHOW FULL TABLES;
```

You should see six tables and the `combined_waiting_line` view. Type `exit` to return to your terminal.

### Start the app

**1. Set your database name and MySQL username.**

```sh
export QUEUESMART_DB_NAME=queuesmart_dev
export QUEUESMART_DB_USER=root
```

**2. Run this line by itself.** Then type your MySQL password and press Return. The password stays hidden as you type.

```sh
read -rs QUEUESMART_DB_PASSWORD
```

**3. Start PHP in the same terminal.**

```sh
export QUEUESMART_DB_PASSWORD
php -S localhost:8000
```

Keep the terminal open and visit [QueueSmart Login](http://localhost:8000/LogIn/queue-login.html). If you change the port, use the same port in the browser URL.

### Stop and restart

- **Stop PHP** by pressing `Ctrl+C` in the server terminal.
- **Restart in the same terminal** by running `php -S localhost:8000` again.
- **Restart in a new terminal** by repeating [Start the app](#start-the-app). Your database stays saved.

## Administrator reports

Choose **Reports** in the admin navigation to review users and their queue
history, service activity, and queue usage statistics. Filter by join date or
service, then export summary, users, services, or history as PDF. Only signed-in
administrators can access report data and exports. See the
[reporting guide](tests/reports/README.md) for metric definitions, API details,
and testing instructions.

## Smart feature — Suggest a Quieter Time

On **Join Queue**, select an open service and click **Suggest a less busy time** before joining.

Each time someone joins, QueueSmart records how many people were ahead of them. The PHP backend compares the past 12 weeks of MySQL records for that service, grouped by weekday and hour. It suggests the time with the shortest line on average and shows how it compares with the busiest time.

A comparison needs at least two time slots, each with at least three recorded visits across two or more dates. If all qualifying times have the same average, it reports that no hour stands out.
# Local MySQL and Laravel Herd

## Project and migration

The backend uses PHP 8.4, Laravel 12, Blade, Eloquent, and Sanctum. The mobile
client uses TypeScript, React Native, and Expo 54. The application now runs
against MySQL 8 on `127.0.0.1:3306` with the `project_db` schema. The local
MySQL instance requires the existing root password, stored in Laravel's
ignored `.env`. The example configuration leaves the password blank.

Expo sends JSON and multipart requests to Laravel. Laravel checks active
accounts, roles, and record ownership. The web app uses Laravel session login,
CSRF protection, and its existing password reset broker. Administrators create
accounts through User Management. Existing bcrypt hashes and the linked mobile
account UUID were preserved. Native Expo stores its new Laravel token in
SecureStore. Users sign in again when switching from the old Expo build.

The restore reused Laravel's MySQL-compatible migrations and reconstructed four
source indexes from the database inventory. MySQL ENUMs provide the source
status restrictions. SQL inserts use bound parameters and keep primary keys,
timestamps, migration history, and all source application records. The old
PostgreSQL RPCs and password synchronization trigger are replaced by Laravel
controllers and one account store. Supabase Auth and Storage metadata and
provider-only identities are retained in the PostgreSQL backup.

Private evidence is served by expiring signed Laravel URLs. Existing local
public uploads remain in `storage/app/public`, and downloaded objects are in
`storage/app/private/evidence`. The restore maps cloud references to local paths
with checksums. Two accident image rows (IDs 4 and 7) refer to unavailable files.
Row 7 already referred to a missing accident (ID 9) in PostgreSQL. Both records
were retained. All declared foreign keys passed the orphan check.

## Run the application

Open `http://matanao-disaster-ai.test/login` on the PC. The project is linked
in Herd. To link another checkout on Windows, run `herd link matanao-disaster-ai`
in the Laravel directory with Herd running. Use PHP 8.4 with PDO MySQL.

Run `npm run start:full` from `disaster-reporting-expo` for a phone on the same
network. The Expo `.env` points at the PC's LAN endpoint. MySQL credentials
belong in Laravel's `.env` only. See the [Expo README](../../disaster-reporting-expo/README.md)
for emulator and APK settings.

For a new checkout install Composer dependencies and run `npm ci` and
`npm run build` in the Laravel folder. Use the application's existing
`APP_KEY` when restoring the same environment. Run `php artisan storage:link`
when `public/storage` is absent and `php artisan config:clear` after changing
the environment.

## Files and recovery

- `database.sql` at the project root contains the MySQL schema and records.
  In HeidiSQL, Workbench, or phpMyAdmin, select a new empty MySQL database
  using utf8mb4 and import the file. The file contains no DROP TABLE commands.
- `.migration-backups/source-20261217/source.pg.dump` is the native PostgreSQL
  dump. The same folder contains a row and schema snapshot, an archive of
  local uploads, all 17 downloaded objects, SHA-256 checksums, and the source
  configuration used for the backup.
- To recover files on another machine, extract `local-uploads.tar` into
  Laravel's `storage` folder and place the backup's `evidence` directory in
  `storage/app/private`. Check for existing files before copying.
- Keep the SQL dump and backup directory private. They contain application
  records, password hashes, and evidence.

Run the following from the repository root with PHP, Composer dependencies,
`pg_dump` 17 or newer for the native PostgreSQL archive, and MySQL's
`mysqldump` on PATH. The source and destination environment files contain
their respective database credentials. The source file also contains the
media service credentials.

```powershell
php matanao-disaster/scripts/database/migrate-mysql.php backup .migration-backups/new-source path/to/source.env pg_dump
php matanao-disaster/scripts/database/migrate-mysql.php restore .migration-backups/new-source path/to/mysql.env new_project_db database.sql
php matanao-disaster/scripts/database/verify-mysql.php path/to/mysql.env .migration-backups/new-source/postgres-snapshot.json new_project_db
```

Use absolute paths for the backup and SQL output when invoking from elsewhere.
Restore creates a new destination and verifies row counts and values before
committing. A schema-only interrupted restore can resume with `--resume`
using its recorded target.

## Validation

All 27 application tables and 171 original records were migrated. One new
migration tracking row was added. MySQL preserved the indexes and 16 declared
foreign keys. A separate database imported `database.sql` successfully. Laravel
feature tests cover account creation, authentication, reports, accidents,
permissions, review, audit, and recommendations. The full suite runs with
SQLite by default. For a MySQL run, create an empty local
`project_db_tests_<digits>` schema, set `MATANAO_MYSQL_TESTS=1` and the test
database connection in the process environment, and run `php vendor/bin/phpunit`
from Laravel.

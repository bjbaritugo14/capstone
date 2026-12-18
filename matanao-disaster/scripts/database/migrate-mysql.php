<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

const APP = __DIR__.'/../..';
const REMOTE_PREFIX = 'supabase://mobile-evidence/';
const PRIVATE_PREFIX = 'evidence/';

require APP.'/vendor/autoload.php';

function requireThat(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function identifiers(string $name, string $quote): string
{
    return $quote.str_replace($quote, $quote.$quote, $name).$quote;
}

function jsonFile(string $path, mixed $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    requireThat(file_put_contents($path, $json, LOCK_EX) === strlen($json), 'Could not write '.basename($path));
}

function readEnv(string $path): array
{
    $contents = file_get_contents($path);

    return Dotenv::parse(str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
}

function process(array $command, array $env = []): void
{
    $process = new Process($command, APP, $env, null, null);
    $process->run();
    requireThat($process->isSuccessful(), basename($command[0]).' failed: '.trim($process->getErrorOutput()));
}

function absolutePath(string $path): string
{
    return preg_match('~^(?:[a-z]:[\\\\/]|[\\\\/])~i', $path) ? $path : getcwd().DIRECTORY_SEPARATOR.$path;
}

function localEvidence(string $object): string
{
    requireThat($object !== '' && ! preg_match('~(^|/)[.]{1,2}(/|$)|[\\\\\x00-\x1f]~', $object), 'Invalid evidence object path.');

    return PRIVATE_PREFIX.hash('sha256', $object).'.'.(preg_match('/^[a-z0-9]{1,8}$/i', pathinfo($object, PATHINFO_EXTENSION))
        ? strtolower(pathinfo($object, PATHINFO_EXTENSION)) : 'bin');
}

function downloadEvidence(array $env, array $objects, string $dir): array
{
    if ($objects === []) {
        return [];
    }

    requireThat(! empty($env['SUPABASE_MEDIA_EMAIL']) && ! empty($env['SUPABASE_MEDIA_PASSWORD']), 'Missing source evidence credentials.');
    $base = rtrim($env['SUPABASE_URL'], '/');
    $http = new Illuminate\Http\Client\Factory;
    $client = $http->timeout(45)->withOptions(['verify' => ($env['SUPABASE_CA_BUNDLE'] ?? '') ?: true])
        ->withHeaders(['apikey' => $env['SUPABASE_ANON_KEY']]);
    $token = (clone $client)->post($base.'/auth/v1/token?grant_type=password', [
        'email' => $env['SUPABASE_MEDIA_EMAIL'], 'password' => $env['SUPABASE_MEDIA_PASSWORD'],
    ])->throw()->json('access_token');
    requireThat(is_string($token) && $token !== '', 'Source evidence login did not return a token.');

    $map = [];
    foreach ($objects as $object) {
        $path = localEvidence($object['name']);
        $encoded = implode('/', array_map('rawurlencode', explode('/', $object['name'])));
        $bytes = (clone $client)->withToken($token)
            ->get($base.'/storage/v1/object/authenticated/mobile-evidence/'.$encoded)->throw()->body();
        requireThat(strlen($bytes) === (int) $object['size'], 'Storage object size mismatch.');
        requireThat(file_put_contents($dir.'/'.$path, $bytes) === strlen($bytes), 'Could not back up a storage object.');
        $map[REMOTE_PREFIX.$object['name']] = ['path' => $path, 'sha256' => hash('sha256', $bytes)];
    }

    return $map;
}

function backup(string $directory, string $envFile, ?string $pgDump): void
{
    requireThat(! file_exists($directory), 'Choose a new backup directory.');
    $env = readEnv($envFile);
    requireThat(($env['DB_CONNECTION'] ?? null) === 'pgsql', 'Use the PostgreSQL environment for backups.');
    mkdir($directory, 0700, true);
    mkdir($directory.'/'.PRIVATE_PREFIX, 0700);

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s;connect_timeout=15',
        $env['DB_HOST'], $env['DB_PORT'], $env['DB_DATABASE'], $env['DB_SSLMODE'] ?? 'require');
    $pg = new PDO($dsn, $env['DB_USERNAME'], $env['DB_PASSWORD']);
    $pg->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $pg->exec("SET LOCAL TIME ZONE 'UTC'");
    if ($pgDump !== null) {
        $snapshot = $pg->query('SELECT pg_export_snapshot()')->fetchColumn();
        process([$pgDump, '--format=custom', '--no-owner', '--no-privileges',
            '--schema=public', '--schema=mobile_private', '--schema=auth', '--schema=storage',
            '--snapshot='.$snapshot, '--file='.$directory.'/source.pg.dump'], [
            'PGHOST' => $env['DB_HOST'], 'PGPORT' => $env['DB_PORT'], 'PGDATABASE' => $env['DB_DATABASE'],
            'PGUSER' => $env['DB_USERNAME'], 'PGPASSWORD' => $env['DB_PASSWORD'], 'PGSSLMODE' => $env['DB_SSLMODE'] ?? 'require',
        ]);
    }

    $snapshot = ['tables' => [], 'sequences' => []];
    $schemas = "'public','mobile_private','auth','storage'";
    $tables = $pg->query("SELECT table_schema,table_name FROM information_schema.tables
        WHERE table_schema IN ($schemas) AND table_type='BASE TABLE' ORDER BY 1,2")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tables as $table) {
        $schema = $table['table_schema'];
        $name = $table['table_name'];
        $key = "$schema.$name";
        $qualified = identifiers($schema, '"').'.'.identifiers($name, '"');
        $columns = $pg->query("SELECT column_name,data_type,column_default,is_nullable,datetime_precision
            FROM information_schema.columns WHERE table_schema=".$pg->quote($schema).' AND table_name='.$pg->quote($name).
            ' ORDER BY ordinal_position')->fetchAll(PDO::FETCH_ASSOC);
        $select = implode(',', array_map(fn ($column) => ($id = identifiers($column['column_name'], '"')).'::text AS '.$id, $columns));
        $snapshot['tables'][$key] = ['columns' => $columns, 'rows' => $pg->query("SELECT $select FROM $qualified")->fetchAll(PDO::FETCH_ASSOC)];
    }
    $snapshot['sequences'] = $pg->query("SELECT sequencename,last_value,increment_by FROM pg_sequences WHERE schemaname='public'")
        ->fetchAll(PDO::FETCH_ASSOC);
    $snapshot['constraints'] = $pg->query("SELECT n.nspname AS schema,c.relname AS table,k.conname AS name,k.contype AS type,
        pg_get_constraintdef(k.oid) AS definition FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid
        JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname IN ($schemas)")->fetchAll(PDO::FETCH_ASSOC);
    $snapshot['indexes'] = $pg->query("SELECT * FROM pg_indexes WHERE schemaname IN ($schemas)")->fetchAll(PDO::FETCH_ASSOC);
    $snapshot['policies'] = $pg->query("SELECT * FROM pg_policies WHERE schemaname IN ($schemas)")->fetchAll(PDO::FETCH_ASSOC);
    $snapshot['triggers'] = $pg->query("SELECT trigger_schema,event_object_table,trigger_name,event_manipulation,action_statement
        FROM information_schema.triggers WHERE trigger_schema IN ($schemas)")->fetchAll(PDO::FETCH_ASSOC);
    $snapshot['functions'] = $pg->query("SELECT n.nspname,p.proname,pg_get_functiondef(p.oid) AS definition FROM pg_proc p
        JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname IN ($schemas) AND p.prokind IN ('f','p')")
        ->fetchAll(PDO::FETCH_ASSOC);
    $objects = $pg->query("SELECT name,metadata->>'size' AS size FROM storage.objects WHERE bucket_id='mobile-evidence' ORDER BY name")
        ->fetchAll(PDO::FETCH_ASSOC);
    $pg->exec('COMMIT');

    jsonFile($directory.'/postgres-snapshot.json', $snapshot);
    process(['tar', '-cf', $directory.'/local-uploads.tar', '-C', APP.'/storage', 'app']);
    $snapshot['media'] = downloadEvidence($env, $objects, $directory);
    jsonFile($directory.'/media.json', $snapshot['media']);
    printf("Backup complete: %d tables across four schemas, %d private objects, and local uploads.\n",
        count($snapshot['tables']), count($snapshot['media']));
}

function signatures(array $rows, array $columns, array $jsonColumns): array
{
    $hashes = [];
    foreach ($rows as $row) {
        $values = array_map(function ($field) use ($row, $jsonColumns) {
            if ($row[$field] === null) {
                return null;
            }

            return in_array($field, $jsonColumns, true)
                ? normalizeJson(json_decode($row[$field], false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING))
                : (string) $row[$field];
        }, $columns);
        $hashes[] = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
    sort($hashes);

    return $hashes;
}

function normalizeJson(mixed $value): mixed
{
    if (is_object($value)) {
        $fields = (array) $value;
        ksort($fields);

        return (object) array_map(normalizeJson(...), $fields);
    }

    return is_array($value) ? array_map(normalizeJson(...), $value) : $value;
}

function restore(string $directory, string $envFile, string $database, string $output, bool $resume): void
{
    requireThat(! file_exists($output), 'Choose a new SQL output file.');
    requireThat(preg_match('/\A[a-z][a-z0-9_]{0,63}\z/i', $database) === 1, 'Invalid destination database name.');
    $snapshot = json_decode(file_get_contents($directory.'/postgres-snapshot.json'), true, flags: JSON_THROW_ON_ERROR);
    $media = json_decode(file_get_contents($directory.'/media.json'), true, flags: JSON_THROW_ON_ERROR);
    $env = readEnv($envFile);
    $host = $env['DB_HOST'];
    $port = $env['DB_PORT'];
    requireThat(in_array($host, ['127.0.0.1', 'localhost', '::1'], true), 'The destination must be local.');
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $env['DB_USERNAME'], $env['DB_PASSWORD']);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $exists->execute([$database]);
    $alreadyExists = (bool) $exists->fetchColumn();
    $marker = $directory.'/restore-target.json';
    requireThat(! $alreadyExists || ($resume && is_file($marker)
        && json_decode(file_get_contents($marker), true, flags: JSON_THROW_ON_ERROR) === [$host, $port, $database]),
        'Destination exists. Specify a fresh database.');

    $rows = [];
    foreach ($snapshot['tables'] as $key => $table) {
        if (str_starts_with($key, 'public.')) {
            $rows[substr($key, 7)] = $table['rows'];
        }
    }
    $authIds = array_column($snapshot['tables']['mobile_private.accounts']['rows'], 'auth_id', 'user_id');
    $auth = array_column($snapshot['tables']['auth.users']['rows'], null, 'id');
    foreach ($rows['users'] as &$user) {
        $uuid = $user['supabase_auth_id'] = $authIds[$user['user_id']] ?? null;
        if ($uuid !== null) {
            requireThat(isset($auth[$uuid]) && str_replace('$2y$', '$2b$', $user['password']) === $auth[$uuid]['encrypted_password'],
                'Linked password hashes differ. Determine the current account password before restoring.');
        }
    }
    unset($user);

    $legacyPaths = array_column($snapshot['tables']['mobile_private.legacy_media']['rows'], 'storage_reference', 'original_path');
    $missing = [];
    foreach (['report_images', 'accident_images'] as $table) {
        foreach ($rows[$table] as &$image) {
            $source = $image['image_path'];
            $reference = $media[$source] ?? $media[$legacyPaths[$source] ?? ''] ?? null;
            if ($reference !== null) {
                $image['image_path'] = $reference['path'];
            } elseif (str_starts_with((string) $source, REMOTE_PREFIX) || ! is_file(APP.'/storage/app/public/'.ltrim((string) $source, '/'))) {
                $missing[] = ['table' => $table, 'id' => $image['image_id'], 'reference' => $source];
            }
        }
        unset($image);
    }
    foreach ($media as $object) {
        $path = $object['path'];
        $from = $directory.'/'.$path;
        $to = APP.'/storage/app/private/'.$path;
        requireThat(preg_match('~\Aevidence/[a-f0-9]{64}\.[a-z0-9]{1,8}\z~', $path) === 1, 'Invalid backup evidence path.');
        requireThat(hash_file('sha256', $from) === $object['sha256'], 'Backup evidence checksum mismatch.');
        if (! is_dir(dirname($to))) {
            mkdir(dirname($to), 0700, true);
        }
        if (! is_file($to)) {
            requireThat(copy($from, $to), 'Could not copy restored evidence.');
        }
        requireThat(hash_file('sha256', $to) === $object['sha256'], 'Local evidence checksum mismatch.');
    }

    if (! $alreadyExists) {
        $pdo->exec('CREATE DATABASE '.identifiers($database, '`').' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        jsonFile($marker, [$host, $port, $database]);
    }
    $pdo->exec('USE '.identifiers($database, '`'));
    $pdo->exec("SET time_zone = '+00:00'");
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        requireThat(isset($rows[$table]), 'Unexpected existing table: '.$table);
        requireThat($table === 'migrations' || (int) $pdo->query('SELECT COUNT(*) FROM '.identifiers($table, '`'))->fetchColumn() === 0,
            'Destination contains application rows: '.$table);
    }
    $app = require APP.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $app['config']->set('database.connections.mysql', array_replace($app['config']->get('database.connections.mysql'), [
        'url' => null, 'host' => $host, 'port' => $port, 'database' => $database,
        'username' => $env['DB_USERNAME'], 'password' => $env['DB_PASSWORD'], 'unix_socket' => '',
    ]));
    $app['db']->setDefaultConnection('mysql');
    $exit = $kernel->call('migrate', ['--database' => 'mysql', '--force' => true]);
    echo $kernel->output();
    requireThat($exit === 0, 'Could not build the MySQL schema.');

    $mysqlTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    requireThat(! array_diff($mysqlTables, array_keys($rows)) && ! array_diff(array_keys($rows), $mysqlTables), 'Source and destination tables differ.');
    $foreignKeys = $pdo->query("SELECT table_name, referenced_table_name FROM information_schema.key_column_usage
        WHERE table_schema=DATABASE() AND referenced_table_schema=DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
    $stored = [];
    $pdo->beginTransaction();
    try {
        foreach ($mysqlTables as $table) {
            if ($table === 'migrations') {
                // The schema has already run these migrations. Preserve their source IDs and batch assignments.
                $existing = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
                requireThat(! array_diff(array_column($rows[$table], 'migration'), $existing), 'Source has unknown Laravel migrations.');
                $additions = array_diff($existing, array_column($rows[$table], 'migration'));
                $nextId = max(array_column($rows[$table], 'id'));
                $batch = max(array_column($rows[$table], 'batch')) + 1;
                foreach ($additions as $migration) {
                    $rows[$table][] = ['id' => ++$nextId, 'migration' => $migration, 'batch' => $batch];
                }
                $ids = $pdo->query('SELECT id FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
                $update = $pdo->prepare('UPDATE migrations SET id=?, batch=? WHERE migration=?');
                $shift = $pdo->prepare('UPDATE migrations SET id=? WHERE id=?');
                $temp = max($nextId, ...$ids);
                foreach ($ids as $id) {
                    $shift->execute([++$temp, $id]);
                }
                foreach ($rows[$table] as $row) {
                    $update->execute([$row['id'], $row['batch'], $row['migration']]);
                }
                $stored[$table] = true;
            }
        }
        while (count($stored) < count($rows)) {
            $previous = count($stored);
            foreach ($rows as $table => $records) {
                if (isset($stored[$table])) {
                    continue;
                }
                foreach ($foreignKeys as $fk) {
                    if ($fk['TABLE_NAME'] === $table && ! isset($stored[$fk['REFERENCED_TABLE_NAME']])) {
                        continue 2;
                    }
                }
                $columns = $pdo->query('SHOW COLUMNS FROM '.identifiers($table, '`'))->fetchAll(PDO::FETCH_COLUMN);
                $sourceColumns = array_column($snapshot['tables']['public.'.$table]['columns'], 'column_name');
                if ($table === 'users') {
                    $sourceColumns[] = 'supabase_auth_id';
                }
                requireThat(! array_diff($columns, $sourceColumns) && ! array_diff($sourceColumns, $columns), "Column mismatch: $table");
                $names = implode(',', array_map(fn ($column) => identifiers($column, '`'), $columns));
                $params = implode(',', array_fill(0, count($columns), '?'));
                $insert = $pdo->prepare('INSERT INTO '.identifiers($table, '`')." ($names) VALUES ($params)");
                foreach ($records as $row) {
                    $insert->execute(array_map(fn ($column) => $row[$column], $columns));
                }
                $stored[$table] = true;
            }
            requireThat(count($stored) > $previous, 'Unexpected cyclic foreign keys in the destination.');
        }
        foreach ($rows as $table => $expected) {
            $actual = $pdo->query('SELECT * FROM '.identifiers($table, '`'))->fetchAll(PDO::FETCH_ASSOC);
            $columns = array_keys($expected[0] ?? []);
            $jsonColumns = array_column(array_filter($snapshot['tables']['public.'.$table]['columns'],
                fn ($column) => in_array($column['data_type'], ['json', 'jsonb'], true)), 'column_name');
            requireThat(count($actual) === count($expected) && signatures($actual, $columns, $jsonColumns) === signatures($expected, $columns, $jsonColumns),
                "Record verification failed: $table");
            printf("%s: %d verified\n", $table, count($actual));
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    foreach ($snapshot['sequences'] as $sequence) {
        if ($sequence['last_value'] === null) {
            continue;
        }
        foreach ($snapshot['tables'] as $key => $table) {
            if (! str_starts_with($key, 'public.')) {
                continue;
            }
            foreach ($table['columns'] as $column) {
                if (str_contains($column['column_default'] ?? '', "'".$sequence['sequencename']."'::regclass")) {
                    $name = substr($key, 7);
                    $next = (int) $sequence['last_value'] + (int) $sequence['increment_by'];
                    $pdo->exec('ALTER TABLE '.identifiers($name, '`').' AUTO_INCREMENT = '.$next);
                }
            }
        }
    }

    process(['mysqldump', '--no-defaults', '--single-transaction', '--no-tablespaces', '--set-gtid-purged=OFF',
        '--skip-add-drop-table', '--hex-blob', '--default-character-set=utf8mb4', '--host='.$host, '--port='.$port,
        '--user='.$env['DB_USERNAME'], '--result-file='.$output, $database], ['MYSQL_PWD' => $env['DB_PASSWORD']]);
    jsonFile($directory.'/mysql-verification.json', [
        'database' => $database, 'counts' => array_map('count', $rows), 'missing_evidence' => $missing, 'sql_sha256' => hash_file('sha256', $output),
    ]);
    echo count($missing)." evidence references missing from available files. See mysql-verification.json.\n";
}

try {
    switch ($argv[1] ?? '') {
        case 'backup':
            requireThat(isset($argv[2], $argv[3]), 'Usage: php migrate-mysql.php backup BACKUP_DIR SOURCE_ENV [PG_DUMP]');
            backup(absolutePath($argv[2]), $argv[3], $argv[4] ?? null);
            break;
        case 'restore':
            requireThat(isset($argv[2], $argv[3], $argv[4], $argv[5]), 'Usage: php migrate-mysql.php restore BACKUP_DIR MYSQL_ENV DATABASE SQL_OUTPUT');
            restore(absolutePath($argv[2]), $argv[3], $argv[4], absolutePath($argv[5]), ($argv[6] ?? null) === '--resume');
            break;
        default:
            throw new RuntimeException('Choose backup or restore.');
    }
} catch (Throwable $exception) {
    if ($exception instanceof PDOException || $exception instanceof Illuminate\Database\QueryException
        || $exception instanceof Illuminate\Http\Client\RequestException) {
        fwrite(STDERR, 'Database or storage operation failed ('.$exception->getCode().'). Review credentials, connectivity and schema.\n');
    } else {
        fwrite(STDERR, $exception->getMessage().PHP_EOL);
    }
    exit(1);
}

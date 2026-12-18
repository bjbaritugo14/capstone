<?php

use Dotenv\Dotenv;

require __DIR__.'/../../vendor/autoload.php';

if ($argc !== 4 || ! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/i', $argv[3])) {
    exit("Usage: php verify-mysql.php MYSQL_ENV SNAPSHOT_JSON DATABASE\n");
}

$env = Dotenv::parse(ltrim(file_get_contents($argv[1]), "\xEF\xBB\xBF"));
$snapshot = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
$host = $env['DB_HOST'];
$port = $env['DB_PORT'];
$db = new PDO("mysql:host=$host;port=$port;dbname={$argv[3]};charset=utf8mb4", $env['DB_USERNAME'], $env['DB_PASSWORD']);

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$indexes = [];
foreach ($db->query("SELECT table_name,index_name,non_unique,GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_csv
    FROM information_schema.statistics WHERE table_schema=DATABASE() GROUP BY 1,2,3")->fetchAll(PDO::FETCH_ASSOC) as $index) {
    $indexes[$index['TABLE_NAME']][$index['INDEX_NAME']] = [(int) $index['NON_UNIQUE'], $index['columns_csv']];
}
foreach ($snapshot['indexes'] as $index) {
    if ($index['schemaname'] !== 'public') {
        continue;
    }
    $table = $index['tablename'];
    $definition = $index['indexdef'];
    verify(preg_match('/USING btree \(([^)]+)\)$/', $definition, $match) === 1, "Unsupported source index on $table");
    $columns = str_replace(['"', ' '], '', $match[1]);
    $name = str_ends_with($index['indexname'], '_pkey') ? 'PRIMARY' : $index['indexname'];
    verify(($indexes[$table][$name] ?? null) === [(int) ! str_contains($definition, ' UNIQUE '), $columns], "Index mismatch on $table.$name");
}

$foreignKeys = [];
foreach ($db->query("SELECT constraint_name,table_name,referenced_table_name,update_rule,delete_rule FROM information_schema.referential_constraints
    WHERE constraint_schema=DATABASE()")->fetchAll(PDO::FETCH_ASSOC) as $key) {
    $foreignKeys[$key['CONSTRAINT_NAME']] = $key;
}
$checked = 0;
foreach ($snapshot['constraints'] as $constraint) {
    if ($constraint['schema'] !== 'public' || $constraint['type'] !== 'f') {
        continue;
    }
    $name = $constraint['name'];
    verify(isset($foreignKeys[$name]), "Missing foreign key $name");
    $key = $foreignKeys[$name];
    $definition = $constraint['definition'];
    verify(preg_match('/FOREIGN KEY \((\w+)\) REFERENCES (\w+)\((\w+)\)/', $definition, $parts) === 1, "Unsupported foreign key $name");
    [, $column, $parent, $target] = $parts;
    $table = $constraint['table'];
    verify($key['TABLE_NAME'] === $table && $key['REFERENCED_TABLE_NAME'] === $parent, "Foreign key mismatch: $name");
    foreach (['UPDATE', 'DELETE'] as $action) {
        preg_match('/ON '.$action.' (CASCADE|RESTRICT|SET NULL|NO ACTION)/', $definition, $rule);
        $expected = $rule[1] ?? 'NO ACTION';
        $actual = $key[$action.'_RULE'];
        verify($expected === $actual || in_array($expected, ['NO ACTION', 'RESTRICT'], true)
            && in_array($actual, ['NO ACTION', 'RESTRICT'], true), "Foreign key action mismatch: $name");
    }
    verify((int) $db->query("SELECT COUNT(*) FROM `$table` c LEFT JOIN `$parent` p ON c.`$column`=p.`$target`
        WHERE c.`$column` IS NOT NULL AND p.`$target` IS NULL")->fetchColumn() === 0, "Broken reference: $name");
    $checked++;
}

$total = 0;
foreach ($snapshot['tables'] as $name => $table) {
    if (! str_starts_with($name, 'public.')) {
        continue;
    }
    $name = substr($name, 7);
    $count = count($table['rows']);
    $actual = (int) $db->query("SELECT COUNT(*) FROM `$name`")->fetchColumn();
    if ($name === 'migrations') {
        $actual = count(array_intersect(array_column($table['rows'], 'migration'), $db->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN)));
    }
    verify($actual === $count, "Count mismatch: $name");
    $total += $count;
}
printf("Verified %d original rows, source indexes, and %d foreign keys with no orphaned rows.\n", $total, $checked);

$sourceAccidents = array_column($snapshot['tables']['public.vehicular_accidents']['rows'], 'accident_id');
$sourceOrphans = array_column(array_filter($snapshot['tables']['public.accident_images']['rows'],
    fn ($image) => $image['accident_id'] !== null && ! in_array($image['accident_id'], $sourceAccidents, true)), 'image_id');
$localOrphans = $db->query('SELECT i.image_id FROM accident_images i LEFT JOIN vehicular_accidents a ON i.accident_id=a.accident_id
    WHERE i.accident_id IS NOT NULL AND a.accident_id IS NULL')->fetchAll(PDO::FETCH_COLUMN);
$localOrphans = array_map('strval', $localOrphans);
sort($localOrphans);
sort($sourceOrphans);
verify($localOrphans === $sourceOrphans, 'Accident image orphan set changed during migration.');
printf("Preserved %d pre-existing orphaned accident image references.\n", count($localOrphans));

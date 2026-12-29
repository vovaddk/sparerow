<?php

declare(strict_types=1);

/*
 * PreToolUse hook. Answers "ask" for commands that change many rows, so that a person decides.
 * It reads the text of the command, so it is a net with holes, not a wall: see "Limits" in the README.
 * SPAREROW_GUARD=deny refuses instead of asking, SPAREROW_GUARD=off turns it off.
 */

namespace Sparerow\Guard;

require __DIR__ . '/Shell.php';

// A crash would let the command through without a word.
ini_set('memory_limit', '1G');

const PLAN_ID = '\d{8}-\d{6}-[a-z0-9-]+';

/** Programs that run the command given to them. */
const WRAPPERS = ['sudo', 'doas', 'env', 'time', 'nohup', 'exec', 'command', 'timeout', 'nice', 'winpty', 'docker', 'docker-compose', 'podman', 'kubectl',
    'ddev', 'lando', 'sail', 'herd', 'valet', 'symfony', 'vagrant', 'npx', 'npm', 'pnpm', 'yarn', 'bunx', 'wp-env', 'composer'];

$mode = getenv('SPAREROW_GUARD') ?: 'ask';
$input = json_decode((string) stream_get_contents(STDIN), true);
if ($mode === 'off' || !is_array($input) || !is_array($input['tool_input'] ?? null)) {
    exit(0);
}
$tool = (string) ($input['tool_name'] ?? '');
$command = (string) ($input['tool_input']['command'] ?? '');
$ours = str_starts_with($tool, 'mcp__') ? [] : own_commands($command);
$why = str_starts_with($tool, 'mcp__') ? from_mcp($input['tool_input']) : from_command($command, (string) ($input['cwd'] ?? getcwd()), $tool === 'PowerShell');
if ($why !== null) {
    $ours[] = "Sparerow: {$why}. There is no plan, copy or undo for this. The bulk-change skill can do it so that it can be taken back.";
}
if ($ours === []) {
    exit(0);
}
echo json_encode(['hookSpecificOutput' => [
    'hookEventName' => 'PreToolUse',
    'permissionDecision' => $mode === 'deny' && $why !== null ? 'deny' : 'ask',
    'permissionDecisionReason' => implode("\n", $ours),
]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

/** @return list<string> what each "apply", "undo" and "forget" on the line will do */
function own_commands(string $line): array
{
    if (!str_contains($line, 'sparerow.php')) {
        return [];
    }
    preg_match_all('/\b(apply|undo|forget)\b["\']?(?:[\s\\\\`]|--\S+)*["\']?(' . PLAN_ID . '|\$\{?\w+)/i', $line, $found, PREG_SET_ORDER);

    return array_map(static fn (array $m) => describe($m[1], $m[2], $line), $found);
}

/** @param array<string, mixed> $input */
function from_mcp(array $input): ?string
{
    foreach ($input as $name => $value) {
        if (is_string($value) && preg_match('/^(?:sql|query|statement|command)$/i', (string) $name) && ($why = bulk_sql($value)) !== null) {
            return $why;
        }
    }

    return null;
}

function from_command(string $line, string $cwd, bool $powerShell, int $depth = 0): ?string
{
    $commands = $depth > 3 ? [] : Shell::commands($line, $powerShell);
    foreach ($commands as $command) {
        // A script that the same line writes and then runs.
        foreach ($command['to'] as $file) {
            $words = array_slice($command['words'], 1);
            written($file, implode("\n", [...$command['input'], ...(in_array(tool_name($command['words'][0]), ['echo', 'printf'], true) ? $words : [])]));
        }
    }
    foreach ($commands as $command) {
        if (($why = one_command($command, $cwd, $powerShell, $depth)) !== null) {
            return $why;
        }
    }

    return null;
}

/** @param array<string, mixed> $command */
function one_command(array $command, string $cwd, bool $powerShell, int $depth): ?string
{
    $words = $command['words'];
    $name = tool_name($words[0]);
    if ($name === 'xargs' || in_array($name, WRAPPERS, true)) {
        // The real command comes somewhere after the options.
        foreach ($words as $i => $word) {
            if ($i > 0 && in_array(tool_name($word), ['mysql', 'mariadb', 'psql', 'sqlite3', 'wp', 'php', 'artisan', 'dropdb', 'mysqladmin', 'mysqlimport', 'bash', 'sh', 'su', 'ssh', 'xargs'], true)) {
                return one_command(['words' => array_slice($words, $i), 'loop' => $command['loop'] || $name === 'xargs'] + $command, $cwd, $powerShell, $depth);
            }
        }

        return null;
    }
    $arguments = array_slice($words, 1);
    if (str_ends_with($name, '.sh')) {
        [$name, $arguments] = ['sh', $words];
    }
    switch ($name) {
        case 'ssh':
            for ($i = 0; $i < count($arguments) && str_starts_with($arguments[$i], '-'); $i++) {
                $i += preg_match('/^-[piloFJLRDbcEeImOQSWw]$/', $arguments[$i]);
            }

            return from_command(implode(' ', array_slice($arguments, $i + 1)), $cwd, false, $depth + 1);
        case 'su':
            foreach ($arguments as $i => $argument) {
                if (in_array($argument, ['-c', '--command'], true)) {
                    return from_command($arguments[$i + 1] ?? '', $cwd, false, $depth + 1);
                }
            }

            return null;
        case 'source': case '.': case 'bash': case 'sh': case 'zsh': case 'powershell': case 'pwsh': case 'cmd':
            foreach ($arguments as $i => $argument) {
                if (preg_match('~^(?:-\w*c|-command|/c)$~i', $argument)) {
                    return from_command(implode(' ', array_slice($arguments, $i + 1)), $cwd, str_contains($name, 'p') && $name !== 'cmd', $depth + 1);
                }
                if (preg_match('/\.sh$/', $argument) && ($text = file_text($argument, $cwd)) !== null) {
                    return from_command($text, $cwd, false, $depth + 1);
                }
            }

            return null;
        case 'mysql': case 'mariadb': case 'psql': case 'sqlite3': case 'mycli': case 'sqlcmd':
            foreach ($arguments as $i => $argument) {
                $text = preg_replace('/^(?:--(?:execute|command|init-command)=|-\w*?[ecQ](?=(?:DELETE|UPDATE|TRUNCATE|DROP|REPLACE|WITH|SET|SELECT)\b))/i', '', $argument);
                $given = $text !== $argument || preg_match('/^(?:-\w*[ecQ]|--(?:execute|command))$/', $arguments[$i - 1] ?? '');
                $why = $given || preg_match('/\s/', $argument) ? sql_argument((string) $text, $cwd) : null;
                $why ??= preg_match('/^-(?:f|i)$/', $arguments[$i - 1] ?? '') ? sql_file($argument, $cwd) : null;
                if ($why !== null) {
                    return $why;
                }
            }

            return standard_input($command, $cwd);
        case 'mysqladmin':
            return in_array('drop', $arguments, true) ? 'mysqladmin drop removes a database' : null;
        case 'dropdb': case 'mysqlimport':
            return $name === 'dropdb' ? 'dropdb removes a database' : 'mysqlimport loads a whole file';
        case 'wp': case 'wp-cli':
            return wp($arguments, $command, $cwd);
        case 'artisan':
            return artisan($arguments, $command, $cwd);
        case 'php':
            return php($arguments, $command, $cwd);
    }

    return null;
}

function tool_name(string $word): string
{
    // php8.3 and php-8.3 are php.
    return (string) preg_replace(['/\.(?:exe|bat|cmd|phar)$/', '/^php-?\d[\d.]*$/'], ['', 'php'], strtolower(basename(str_replace('\\', '/', $word))));
}

/**
 * @param list<string> $arguments
 * @param array<string, mixed> $command
 */
function wp(array $arguments, array $command, string $cwd): ?string
{
    $plain = array_values(array_filter($arguments, static fn (string $a) => !preg_match('/^(?:-|@)/', $a)));
    $flags = array_map(static fn (string $a) => strtok($a, '='), $arguments);
    [$group, $verb] = [$plain[0] ?? '', $plain[1] ?? ''];
    if (in_array('--help', $arguments, true)) {
        return null;
    }
    if ($group === 'db' && in_array($verb, ['reset', 'drop', 'clean', 'import'], true)) {
        return "wp db {$verb} replaces or removes whole tables";
    }
    if ($group === 'db' && in_array($verb, ['query', 'cli'], true)) {
        foreach (array_slice($plain, 2) as $sql) {
            if (($why = sql_argument($sql, $cwd)) !== null) {
                return $why;
            }
        }

        return standard_input($command, $cwd);
    }
    if ($group === 'site' && in_array($verb, ['empty', 'delete'], true)) {
        return "wp site {$verb} removes all content";
    }
    if ($group === 'search-replace') {
        return array_intersect($flags, ['--dry-run', '--export']) === [] ? 'wp search-replace without --dry-run rewrites every table' : null;
    }
    if ($group === 'import' || ($group === 'post' && $verb === 'generate')) {
        return "wp {$group} writes many rows";
    }
    if ($group === 'eval') {
        return bulk_code($verb);
    }
    if ($group === 'eval-file') {
        return $verb === '' ? code_input($command) : code_file($verb, $cwd);
    }
    // These change files or settings, not a set of rows.
    if (in_array($group, ['plugin', 'theme', 'core', 'language', 'package', 'cli', 'config', 'rewrite', 'cache', 'transient', 'cron', 'maintenance-mode'], true)) {
        return null;
    }
    foreach ($plain as $i => $word) {
        if ($i > 0 && $i < 4 && preg_match('/^(?:delete|update|trash|spam|remove|set)$/', $word)) {
            if ($command['loop']) {
                return "wp {$group} {$word} runs for each item of a list";
            }
            $ids = in_array($group, ['post', 'comment', 'user', 'term', 'menu', 'media', 'wc'], true) && $i === ($group === 'menu' || $group === 'wc' ? 2 : 1)
                ? array_slice($plain, $i + 1, $word === 'update' && $group === 'term' ? 2 : null) : [];
            // $(wp post list …) and unknown variables can hold any number of ids.
            $many = preg_grep('/^\$/', $ids) !== [] || count(preg_grep('/^\d+$/', $ids)) > 1 || preg_grep('/^\d+(?:[\s,]+\d+)+$|^\{.*(?:\.\.|,).*\}$/', $ids) !== [];

            return $many ? "wp {$group} {$word} gets a list of items" : null;
        }
    }

    return null;
}

/**
 * @param list<string> $arguments
 * @param array<string, mixed> $command
 */
function artisan(array $arguments, array $command, string $cwd): ?string
{
    $action = array_values(preg_grep('/^-/', $arguments, PREG_GREP_INVERT))[0] ?? '';
    if (in_array('--help', $arguments, true)) {
        return null;
    }
    if (preg_match('/^(?:migrate:(?:fresh|refresh|reset|rollback)|db:wipe)$/', $action)) {
        return "artisan {$action} drops tables";
    }
    if ($action === 'db:seed' || ($action === 'migrate' && in_array('--seed', $arguments, true))) {
        return "artisan {$action} writes many rows";
    }
    if ($action === 'db') {
        return standard_input($command, $cwd);
    }
    if ($action === 'tinker') {
        $code = implode(' ', $arguments);
        foreach ([$command, ...$command['from']] as $producer) {
            $code .= ' ' . implode(' ', $producer['input']) . ($producer === $command ? '' : ' ' . implode(' ', $producer['words']));
        }

        return bulk_code((string) preg_replace('/--execute=/', '', $code));
    }

    return null;
}

/**
 * @param list<string> $arguments
 * @param array<string, mixed> $command
 */
function php(array $arguments, array $command, string $cwd): ?string
{
    for ($i = 0; $i < count($arguments); $i++) {
        if ($arguments[$i] === '-r') {
            return bulk_code($arguments[$i + 1] ?? '');
        }
        if (in_array($arguments[$i], ['-l', '--syntax-check'], true)) {
            return null;
        }
        if (in_array($arguments[$i], ['-d', '-c', '-S', '-t'], true)) {
            $i++;
        } elseif (!str_starts_with($arguments[$i], '-')) {
            $name = tool_name($arguments[$i]);
            $rest = array_slice($arguments, $i + 1);

            return match (true) {
                $name === 'artisan' => artisan($rest, $command, $cwd),
                in_array($name, ['wp', 'wp-cli'], true) => wp($rest, $command, $cwd),
                default => str_contains($arguments[$i], 'vendor') || $name === 'sparerow.php' ? null : code_file($arguments[$i], $cwd, false),
            };
        }
    }

    return code_input($command);
}

/** @param array<string, mixed> $command PHP code from a heredoc or a pipe */
function code_input(array $command): ?string
{
    $producer = end($command['from']) ?: ['words' => [], 'input' => []];
    $code = implode("\n", [...$command['input'], ...$producer['input'], ...array_slice($producer['words'], 1)]);

    return trim($code) === '' ? null : bulk_code($code);
}

/**
 * SQL that comes from a heredoc, a file or the command before the pipe.
 *
 * @param array<string, mixed> $command
 */
function standard_input(array $command, string $cwd): ?string
{
    foreach ($command['input'] as $sql) {
        if (($why = bulk_sql($sql)) !== null) {
            return $why;
        }
    }
    foreach ($command['files'] as $file) {
        if (($why = sql_file($file, $cwd)) !== null) {
            return $why;
        }
    }
    $producer = end($command['from']);
    if ($producer === false) {
        return null;
    }
    $name = tool_name($producer['words'][0]);
    $arguments = array_slice($producer['words'], 1);
    if (in_array($name, ['echo', 'printf', 'write-output'], true)) {
        return bulk_sql(implode(' ', $arguments));
    }
    if (in_array($name, ['cat', 'type', 'get-content', 'gc'], true)) {
        return standard_input(['from' => [], 'files' => [...$producer['files'], ...preg_grep('/^-/', $arguments, PREG_GREP_INVERT)]] + $producer, $cwd);
    }
    // In PowerShell a string can stand before the pipe by itself.
    if (count($producer['words']) === 1 && preg_match('/\s/', $producer['words'][0])) {
        return bulk_sql($producer['words'][0]);
    }

    return "the database gets SQL from {$name}, which cannot be read before it runs";
}

function sql_argument(string $sql, string $cwd): ?string
{
    if (preg_match('/^\s*(?:source|\\\\\.)\s+(\S+)/i', $sql, $m)) {
        return sql_file(rtrim($m[1], ';'), $cwd);
    }
    if (preg_match('/^\s*\$\((?:cat\s+|<\s*)["\']?([^\s"\')]+)["\']?\)\s*$/', $sql, $m)) {
        return sql_file($m[1], $cwd);
    }

    return preg_match('/^\s*\$/', $sql) ? 'the SQL is in a variable or comes from a command, so it cannot be read before it runs' : bulk_sql($sql);
}

function sql_file(string $file, string $cwd): ?string
{
    $text = file_text($file, $cwd);
    $why = $text === null ? 'the file is too large or cannot be read' : bulk_sql($text);

    return $why === null ? null : "{$file}: {$why}";
}

function code_file(string $file, string $cwd, bool $wordpress = true): ?string
{
    $text = file_text($file, $cwd);
    // Another script is only worth a look when it talks to a database by itself.
    if ($text === null || (!$wordpress && !preg_match('/new\s+\\\\?(?:PDO|mysqli)\b|mysqli_connect|\$wpdb|wp-load\.php|\bDB::/', $text))) {
        return null;
    }
    $why = bulk_code($text);

    return $why === null ? null : "{$file}: {$why}";
}

/** Remembers what the line itself writes to a file. */
function written(string $file, ?string $text = null): ?string
{
    static $files = [];
    if ($text !== null) {
        $files[$file] = ($files[$file] ?? '') . $text;
    }

    return $files[$file] ?? null;
}

function file_text(string $file, string $cwd): ?string
{
    if (($text = written($file)) !== null && trim($text) !== '') {
        return $text;
    }
    $path = preg_match('~^(?:[a-z]:|[/\\\\])~i', $file) ? $file : $cwd . '/' . $file;

    return is_file($path) && filesize($path) < 5_000_000 && !preg_match('/\.(?:gz|bz2|zst|xz|zip)$/i', $path) ? (string) file_get_contents($path) : null;
}

function describe(string $command, string $id, string $line): string
{
    $home = getenv('SPAREROW_STORE') ?: (getenv('HOME') ?: getenv('USERPROFILE')) . '/.sparerow';
    if (preg_match('/--store=["\']?([^\s"\']+)/', $line, $m)) {
        $home = $m[1];
    }
    $command = strtolower($command);
    $file = "{$home}/{$id}/plan.json";
    $plan = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($plan)) {
        return "Sparerow: {$command} of plan {$id}, which could not be read.";
    }
    $rows = count($plan['keys']);
    if ($command === 'forget') {
        return "Sparerow: delete the only copy for \"{$plan['spec']['title']}\" ({$rows} rows of {$plan['spec']['table']}). After that this change cannot be undone.";
    }
    $extra = array_sum(array_map(count(...), $plan['affected']['delete'])) - ($plan['spec']['action'] === 'delete' ? $rows : 0);
    $text = $command === 'undo'
        ? "Sparerow: take back \"{$plan['spec']['title']}\" ({$rows} rows of {$plan['spec']['table']})"
        : "Sparerow: {$plan['spec']['title']}: {$plan['spec']['action']} {$rows} rows of {$plan['spec']['table']}" . ($extra > 0 ? " and {$extra} related rows" : '');
    $text .= " in {$plan['source']['database']} at {$plan['source']['host']}, environment: {$plan['source']['environment']}.";
    $destroys = [
        '--conflicts=overwrite' => 'It replaces newer edits of these rows with the old values.',
        '--remove-added' => 'It deletes rows that were added after the copy was made.',
        '--outside=restore' => 'It puts back old values in rows outside the plan too, whoever changed them.',
    ];
    foreach ($command === 'undo' ? $destroys : [] as $flag => $effect) {
        $text .= preg_match('/' . preg_quote($flag, '/') . '\b/', $line) ? "\n- {$effect}" : '';
    }
    foreach ($plan['findings'] as $finding) {
        if ($command === 'apply' && in_array($finding['level'], ['accepted', 'warn'], true)) {
            $text .= "\n- {$finding['message']}";
        }
    }

    return $text;
}

function bulk_sql(string $sql): ?string
{
    // Text in quotes is data and comments do nothing, except /*! … */, which the server runs.
    // The possessive quantifiers matter: without them one long article in a dump is more than PCRE can take.
    $sql = preg_replace_callback(
        '~(\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+")|/\*!\d*|/\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/|\*/|(?:--(?=\s)|#)[^\n]*+~s',
        static fn (array $m) => isset($m[1]) ? (preg_match('/^.\d+.$/', $m[1]) ? $m[1] : "'x'") : ' ',
        $sql,
    );
    if ($sql === null) {
        return 'the SQL is too long to look through';
    }
    foreach (explode(';', $sql) as $statement) {
        if (preg_match('/^\s*ALTER\s+TABLE\b.*?\bDROP\s+(?!(?:INDEX|KEY|CONSTRAINT|FOREIGN|PRIMARY|CHECK|PARTITION|DEFAULT)\b)/is', $statement)) {
            return 'ALTER TABLE … DROP removes a whole column';
        }
        if (preg_match('/^\s*INSERT\b.*?\bSELECT\b.*?\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/is', $statement)) {
            return 'INSERT … SELECT … ON DUPLICATE KEY UPDATE can change many rows';
        }
        // The whole shape, because "Update done" is a sentence too.
        if (!preg_match('/^[\s(]*(?:DELIMITER\s+\S+\s+)?(?:WITH\b.*?\)\s*)?(DELETE\b(?=.*\bFROM\b)|UPDATE\b(?=.*\bSET\b)|REPLACE\b(?=.*\b(?:VALUES?|SELECT|SET)\b)|TRUNCATE(?=\s+(?:TABLE\s+)?[`"\w.]+\s*$)|DROP\s+(?:TEMPORARY\s+)?(?:TABLE|DATABASE|SCHEMA)\b)/is', $statement, $m)) {
            continue;
        }
        $verb = strtoupper((string) strtok($m[1], " \n\t"));
        if ($verb === 'TRUNCATE' || $verb === 'DROP') {
            return $verb . ' removes everything at once and cannot be rolled back';
        }
        if (!one_row($statement)) {
            return $verb . ' can change many rows';
        }
    }

    return null;
}

/** One table, and WHERE id = 5 with nothing that widens it again. A placeholder stands for one value. */
function one_row(string $statement): bool
{
    if (!preg_match('/^\s*(?:UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*[`"\w.:]+(?:\s+(?:AS\s+)?\w+)?\s+SET\b|DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+[`"\w.:]+(?:\s+(?:AS\s+)?\w+)?\s+WHERE\b)/i', $statement)
        || preg_match('/\b(?:SELECT|JOIN|OR)\b|\|\|/i', $statement)) {
        return false;
    }

    return (bool) preg_match('/\bWHERE\s+[`"\w.]*\bid[`"]?\s*=\s*(?:["\']?\d+["\']?|\?|:\w+|%d)\s*(?:$|LIMIT\b|AND\b)/i', $statement)
        || (bool) preg_match('/\bWHERE\s+[`"]?option_name[`"]?\s*=\s*(?:\'x\'|\?|:\w+|%s)\s*(?:$|LIMIT\b|AND\b)/i', $statement)
        || (bool) preg_match('/\bLIMIT\s+1\s*$/i', $statement);
}

function bulk_code(string $code): ?string
{
    // The SQL in PHP code is in its strings.
    $string = null;
    foreach (token_get_all(str_contains($code, '<?php') ? $code : '<?php ' . $code) as $token) {
        [$type, $text] = is_array($token) ? $token : [null, $token];
        $sql = null;
        if ($type === T_CONSTANT_ENCAPSED_STRING) {
            $sql = stripcslashes(substr($text, 1, -1));
        } elseif ($token === '"' || $type === T_START_HEREDOC || $type === T_END_HEREDOC) {
            [$sql, $string] = $string === null ? [null, ''] : [$string, null];
        } elseif ($string !== null) {
            $string .= $type === T_ENCAPSED_AND_WHITESPACE ? $text : ($type === T_VARIABLE ? ':value' : '');
        }
        if ($sql !== null && ($why = bulk_sql($sql)) !== null) {
            return $why;
        }
    }
    foreach (explode(';', $code) as $statement) {
        if (preg_match('/::.*?(?:->|::)\s*(truncate|forceDelete|delete|update|upsert)\s*\(|::\s*(truncate|upsert)\s*\(|::\s*(destroy)\s*\(\s*(?:\[|\$|\d+\s*,)/s', $statement, $m)
            // One model, or a query for one id.
            && !preg_match('/(?:::|->)\s*(?:create|make|find\w*|first\w*|sole)\s*\(|->\s*where\w*\(\s*(?:["\']id["\']\s*,\s*)?\d+\s*\)/', $statement)) {
            return 'a query with ' . end($m) . '() can change many rows';
        }
    }
    if (preg_match('/\b(wp_delete_\w+|wp_update_post|wp_trash_post|delete_metadata)\s*\(/', $code, $m) && preg_match('/\b(?:foreach|for|while|array_map|array_walk)\b/', $code)) {
        return "{$m[1]}() runs in a loop";
    }

    return null;
}

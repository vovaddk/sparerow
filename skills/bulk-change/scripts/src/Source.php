<?php

declare(strict_types=1);

namespace Sparerow;

/** Where the connection settings come from. The password is never stored or printed. */
final class Source
{
    public const OPTIONS = ['wp', 'env', 'database', 'host', 'port', 'user', 'prefix'];

    private function __construct(
        public readonly string $kind,
        public readonly ?string $path,
        public readonly string $host,
        public readonly int $port,
        public readonly ?string $socket,
        public readonly string $user,
        public readonly string $database,
        public readonly ?string $prefix,
        public readonly string $environment,
        #[\SensitiveParameter] private readonly string $password,
    ) {
    }

    /** @param array<string, string|bool> $options */
    public static function fromOptions(array $options, string $cwd): self
    {
        if (isset($options['wp'])) {
            return self::wordpress(self::file((string) $options['wp'], 'wp-config.php'));
        }
        if (isset($options['env'])) {
            return self::dotenv(self::file((string) $options['env'], '.env'));
        }
        if (isset($options['database'])) {
            return new self(
                'flags',
                null,
                (string) ($options['host'] ?? '127.0.0.1'),
                (int) ($options['port'] ?? 3306),
                null,
                (string) ($options['user'] ?? 'root'),
                (string) $options['database'],
                isset($options['prefix']) ? (string) $options['prefix'] : null,
                'unknown',
                (string) getenv('SPAREROW_PASSWORD'),
            );
        }
        // WordPress also allows wp-config.php one level above the site folder.
        foreach ([$cwd . '/wp-config.php', dirname($cwd) . '/wp-config.php'] as $candidate) {
            if (is_file($candidate)) {
                return self::wordpress($candidate);
            }
        }
        if (is_file($cwd . '/.env')) {
            return self::dotenv($cwd . '/.env');
        }
        throw Fail::error('No connection found. Run this in the project folder, or pass --wp=PATH, --env=PATH, '
            . 'or --database=NAME with --host, --port, --user and the SPAREROW_PASSWORD variable.');
    }

    /**
     * @param array<string, mixed> $saved
     * @param array<string, string|bool> $options where the same database is now, when it has moved
     */
    public static function fromPlan(array $saved, array $options = []): self
    {
        if (isset($options['wp']) || isset($options['env'])) {
            return self::fromOptions($options, '');
        }
        if (array_intersect(array_keys($options), self::OPTIONS) !== []) {
            return self::fromOptions($options + array_intersect_key(array_map(strval(...), array_filter($saved, static fn ($v) => $v !== null)), array_flip(self::OPTIONS)), '');
        }

        return match ($saved['kind']) {
            'wordpress' => self::wordpress(self::file((string) $saved['path'], 'wp-config.php')),
            'dotenv' => self::dotenv(self::file((string) $saved['path'], '.env')),
            default => new self(
                'flags',
                null,
                (string) $saved['host'],
                (int) $saved['port'],
                null,
                (string) $saved['user'],
                (string) $saved['database'],
                $saved['prefix'],
                (string) $saved['environment'],
                (string) getenv('SPAREROW_PASSWORD'),
            ),
        };
    }

    /** @return array<string, mixed> */
    public function toPlan(): array
    {
        return [
            'kind' => $this->kind,
            'path' => $this->path,
            'host' => $this->host,
            'port' => $this->port,
            'user' => $this->user,
            'database' => $this->database,
            'prefix' => $this->prefix,
            'environment' => $this->environment,
        ];
    }

    public function open(): \PDO
    {
        if (!extension_loaded('pdo_mysql')) {
            throw Fail::error('PHP has no pdo_mysql extension here. Enable it in php.ini, or run: php -d extension=pdo_mysql ...');
        }
        $where = $this->socket !== null ? "unix_socket={$this->socket}" : "host={$this->host};port={$this->port}";
        // PHP 8.5 deprecates the PDO::MYSQL_* names, and 8.1 to 8.3 do not have the new ones.
        $names = class_exists('Pdo\Mysql') ? 'Pdo\Mysql::ATTR_' : 'PDO::MYSQL_ATTR_';
        try {
            return new \PDO("mysql:{$where};dbname={$this->database};charset=utf8mb4", $this->user, $this->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_STRINGIFY_FETCHES => true,
                \PDO::ATTR_TIMEOUT => 10,
                constant($names . 'FOUND_ROWS') => true,
                constant($names . 'MULTI_STATEMENTS') => false,
            ]);
        } catch (\PDOException $e) {
            throw Fail::error("Could not connect to {$this->database} at {$this->host}:{$this->port}: " . $e->getMessage());
        }
    }

    private static function file(string $path, string $name): string
    {
        $path = is_dir($path) ? rtrim($path, '/\\') . '/' . $name : $path;
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw Fail::error("File not found: {$path}");
        }

        return $real;
    }

    private static function wordpress(string $path): self
    {
        // Read by token, not by include: including wp-config.php would start WordPress.
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($path)),
            static fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $constants = $unclear = [];
        $prefix = null;
        $depth = $loaded = 0;
        $alternative = array_filter($tokens, static fn ($t) => is_array($t) && in_array($t[0], [T_ENDIF, T_ENDSWITCH, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH], true)) !== [];
        // Only a statement of its own always runs: not "defined('X') || define(…)", not "if (…) define(…)".
        $always = static function (int $at) use ($tokens, &$depth, &$loaded, $alternative): bool {
            $before = $tokens[$at - 1] ?? null;

            return $depth === 0 && $loaded === 0 && !$alternative && (in_array($before, [';', '}'], true) || (is_array($before) && $before[0] === T_OPEN_TAG));
        };
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                $depth += ['{' => 1, '}' => -1][$token] ?? 0;
                continue;
            }
            // Another file can set the same constants first.
            $loaded += in_array($token[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true) ? 1 : 0;
            $depth += in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) ? 1 : 0;
            $value = static fn (int $at): ?string => is_array($tokens[$at] ?? null) && $tokens[$at][0] === T_CONSTANT_ENCAPSED_STRING
                ? self::unquote($tokens[$at][1])
                : null;
            if ($token[0] === T_STRING && strtolower($token[1]) === 'define' && ($name = $value($i + 2)) !== null && ($tokens[$i + 5] ?? null) === ')') {
                if (!$always($i) || array_key_exists($name, $constants)) {
                    $unclear[$name] = true;
                }
                $constants[$name] ??= $value($i + 4);
            }
            if ($token[0] === T_VARIABLE && $token[1] === '$table_prefix' && ($tokens[$i + 1] ?? null) === '=') {
                if (!$always($i) || $prefix !== null || $value($i + 2) === null) {
                    $unclear['$table_prefix'] = true;
                }
                $prefix = $value($i + 2) ?? $prefix;
            }
        }
        $prefix ??= 'wp_';
        if (isset($unclear['WP_ENVIRONMENT_TYPE'])) {
            $constants['WP_ENVIRONMENT_TYPE'] = 'unclear, wp-config.php decides it while it runs';
        }
        $unclear = array_intersect(array_keys($unclear), ['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', '$table_prefix']);
        if ($unclear !== []) {
            throw Fail::error(implode(', ', $unclear) . " in {$path} depends on a condition or another file, or is set twice, so only WordPress knows which value counts. "
                . 'Find out which database the site uses, then pass --database, --host, --user, --prefix and the SPAREROW_PASSWORD variable.');
        }
        foreach (['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST'] as $name) {
            if (!isset($constants[$name])) {
                throw Fail::error("{$name} in {$path} is missing or is not a plain string. "
                    . 'Pass --database, --host, --user, --prefix and the SPAREROW_PASSWORD variable instead.');
            }
        }
        $host = $constants['DB_HOST'];
        $port = 3306;
        $socket = null;
        if (preg_match('~^(\[[^\]]+\]|[^:]*):(.+)$~', $host, $m)) {
            $host = $m[1] === '' ? 'localhost' : $m[1];
            if (ctype_digit($m[2])) {
                $port = (int) $m[2];
            } else {
                $socket = preg_replace('~^\d+:~', '', $m[2]);
            }
        }

        return new self('wordpress', $path, $host, $port, $socket, $constants['DB_USER'], $constants['DB_NAME'], $prefix, $constants['WP_ENVIRONMENT_TYPE'] ?? 'not set (WordPress treats this as production)', $constants['DB_PASSWORD']);
    }

    private static function dotenv(string $path): self
    {
        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) {
                continue;
            }
            $raw = $m[2];
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $raw, $q)) {
                $raw = stripcslashes($q[1]);
            } elseif (preg_match("/^'([^']*)'/", $raw, $q)) {
                $raw = $q[1];
            } else {
                $raw = rtrim((string) preg_replace('/\s+#.*$/', '', $raw));
            }
            $values[$m[1]] = $raw;
        }
        $driver = $values['DB_CONNECTION'] ?? 'mysql';
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            throw Fail::error("{$path} uses DB_CONNECTION={$driver}. Only MySQL and MariaDB are supported.");
        }
        if (($values['DB_DATABASE'] ?? '') === '') {
            throw Fail::error("DB_DATABASE is missing in {$path}.");
        }
        if (($values['DB_URL'] ?? $values['DATABASE_URL'] ?? '') !== '') {
            throw Fail::error("{$path} sets a database URL, which overrides DB_HOST and the rest. Pass --database, --host, --user and SPAREROW_PASSWORD instead.");
        }

        return new self('dotenv', $path, $values['DB_HOST'] ?? '127.0.0.1', (int) ($values['DB_PORT'] ?? 3306), ($values['DB_SOCKET'] ?? '') !== '' ? $values['DB_SOCKET'] : null, $values['DB_USERNAME'] ?? 'root', $values['DB_DATABASE'], $values['DB_PREFIX'] ?? '', $values['APP_ENV'] ?? 'not set', $values['DB_PASSWORD'] ?? '');
    }

    private static function unquote(string $literal): string
    {
        $body = substr($literal, 1, -1);

        return $literal[0] === "'" ? strtr($body, ["\\'" => "'", '\\\\' => '\\']) : stripcslashes($body);
    }
}

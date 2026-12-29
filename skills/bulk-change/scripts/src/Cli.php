<?php

declare(strict_types=1);

namespace Sparerow;

final class Cli
{
    private const HELP = <<<'TEXT'
        Sparerow: bulk changes in MySQL and MariaDB that can be taken back.

          plan SPEC.json     work out what would change and what could go wrong (only reads)
          snapshot ID        copy the rows, then do the change and its undo inside a transaction
                             that is rolled back (locks the rows for a moment)
          apply ID           make the change in one transaction, proven before COMMIT
          check ID           compare the database with the plan
          undo ID            put the rows back
          show ID            print a plan again
          list               all plans
          forget ID          delete a plan and its copies of the rows

        Connection (plan): found in ./wp-config.php or ./.env, or given with
          --wp=PATH | --env=PATH | --database=NAME [--host= --port= --user= --prefix=] and SPAREROW_PASSWORD

        Options
          --max-rows=20000      rows in one transaction (plan)
          --max-watched=300000  rows of whole tables to copy for "external" (plan)
          --conflicts=stop      stop, skip or overwrite rows that somebody changed later (undo)
          --remove-added        also delete rows that appeared during an external change (undo)
          --outside=stop        stop, restore or leave rows outside the plan that changed during an external change (undo)
          --recheck             the outside command ran again, so what is there now is its work (check)
          --same-data           the same database has moved to a new server (check, undo); say where with the connection options
          --store=PATH          where plans are kept, ~/.sparerow by default (or SPAREROW_STORE)
          --json                print the raw result

        Exit codes: 0 done, 1 error, 2 the plan has open questions, 3 stopped because something is not as expected.

        TEXT;

    private const OPTIONS = ['wp', 'env', 'database', 'host', 'port', 'user', 'prefix', 'max-rows', 'max-watched', 'conflicts', 'remove-added', 'outside', 'same-data', 'recheck', 'store', 'json', 'help'];

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $options = $arguments = [];
        try {
            foreach (array_slice($argv, 1) as $argument) {
                if (str_starts_with($argument, '--')) {
                    [$name, $value] = [...explode('=', substr($argument, 2), 2), true];
                    if (!in_array($name, self::OPTIONS, true)) {
                        throw Fail::error("Unknown option --{$name}. Values are written as --name=value.");
                    }
                    $options[$name] = $value;
                } else {
                    $arguments[] = $argument;
                }
            }
            if ($arguments === [] || isset($options['help']) || $arguments[0] === 'help') {
                echo self::HELP;

                return 0;
            }

            return (new self($options, Store::fromOptions($options)))->run($arguments[0], $arguments[1] ?? null);
        } catch (Fail $e) {
            $code = $e->getCode();
            $message = $e->getMessage();
        } catch (\PDOException $e) {
            $code = Fail::ERROR;
            $message = 'The database answered with an error, and nothing was kept: ' . $e->getMessage();
        } catch (\JsonException $e) {
            $code = Fail::ERROR;
            $message = 'Invalid JSON: ' . $e->getMessage();
        }
        fwrite(STDERR, (isset($options['json']) ? json_encode(['error' => $message, 'code' => $code]) : ($code === Fail::STOPPED ? 'STOPPED: ' : 'ERROR: ') . $message) . "\n");

        return $code;
    }

    /** @param array<string, string|bool> $options */
    private function __construct(private readonly array $options, private readonly Store $store)
    {
    }

    private function run(string $command, ?string $argument): int
    {
        if ($command === 'list') {
            foreach ($this->store->all() as $plan) {
                printf("%s  %-12s %s (%s)\n", $plan['id'], $plan['state'], $plan['spec']['title'], $plan['source']['database']);
            }

            return 0;
        }
        if (!in_array($command, ['plan', 'snapshot', 'apply', 'check', 'undo', 'show', 'forget'], true)) {
            throw Fail::error("Unknown command {$command}. Run with --help.");
        }
        if ($argument === null) {
            throw Fail::error($command === 'plan' ? 'Which spec file? plan SPEC.json' : "Which plan? {$command} ID");
        }

        return $command === 'plan' ? $this->plan($argument) : $this->withPlan($command, $argument);
    }

    private function plan(string $file): int
    {
        if (!is_file($file)) {
            throw Fail::error("File not found: {$file}");
        }
        $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        $spec = Spec::from(is_array($data) ? $data : throw Fail::error('The spec must be a JSON object.'));
        $source = Source::fromOptions($this->options, str_replace('\\', '/', (string) getcwd()));
        $db = new Database($source);
        $plan = (new Planner($db, $spec, $this->number('max-rows', 20000)))->plan();
        $id = $this->store->create($spec->title);
        $plan = [
            'id' => $id,
            'state' => 'planned',
            'createdAt' => gmdate('c'),
            'source' => $source->toPlan(),
            'identity' => $db->identity(),
            'spec' => $spec->toArray(),
            'maxWatched' => $this->number('max-watched', 300000),
        ] + $plan;
        $this->store->write($id, $plan);
        $this->output($plan, fn () => $this->describe($plan));

        return array_filter($plan['findings'], static fn (array $f) => in_array($f['level'], ['stop', 'block', 'decide'], true)) === [] ? 0 : Fail::BLOCKED;
    }

    private function withPlan(string $command, string $id): int
    {
        $plan = $this->store->read($id);
        if ($command === 'show') {
            $this->output($plan, fn () => $this->describe($plan));

            return 0;
        }
        if ($command === 'forget') {
            $this->store->forget($id);
            echo "Deleted {$id} and its copies. This change can no longer be undone by Sparerow.\n";

            return 0;
        }
        $policy = (string) ($this->options['conflicts'] ?? 'stop');
        if (!in_array($policy, ['stop', 'skip', 'overwrite'], true)) {
            throw Fail::error('--conflicts must be stop, skip or overwrite.');
        }
        $outside = (string) ($this->options['outside'] ?? 'stop');
        if (!in_array($outside, ['stop', 'restore', 'leave'], true)) {
            throw Fail::error('--outside must be stop, restore or leave.');
        }
        $sameData = isset($this->options['same-data']) && in_array($command, ['check', 'undo'], true);
        $connection = array_intersect_key($this->options, array_flip(Source::OPTIONS));
        if ($connection !== [] && !$sameData) {
            throw Fail::error('The connection is saved in the plan. For the same data on a new server, use "check" or "undo" with --same-data.');
        }
        $source = Source::fromPlan($plan['source'], $connection);
        $runner = new Runner(new Database($source), $this->store, $plan, $sameData);
        $where = "{$source->database} at {$source->host}:{$source->port}";
        switch ($command) {
            case 'snapshot':
                $plan = $runner->snapshot();
                $this->output($plan, function () use ($plan, $id): void {
                    foreach ($plan['files'] as $name => $file) {
                        echo "Copied {$file['rows']} rows of {$name}\n";
                    }
                    echo isset($plan['rehearsal'])
                        ? "Rehearsed on the real tables and rolled back: change and undo of {$plan['rehearsal']['rows']} rows, {$plan['rehearsal']['seconds']} s\nNext: apply {$id}\n"
                        : "Undo was not rehearsed, because another command makes this change.\nNext: run that command, then: check {$id}\n";
                });

                return 0;
            case 'apply':
                $plan = $runner->apply();
                $this->output($plan['proof'], function () use ($plan, $id, $where): void {
                    echo "Done: {$plan['proof']['rows']} rows in {$where}\n";
                    foreach ($plan['proof']['untouched'] as $name => $rows) {
                        echo "Proven untouched: the other {$rows} rows of {$name}\n";
                    }
                    echo "To take it back: undo {$id}\n";
                });

                return 0;
            case 'check':
                return $plan['spec']['action'] === 'external' ? $this->compare($runner, $id) : $this->check($runner);
            default:
                $result = $runner->undo($policy, isset($this->options['remove-added']), $outside);
                $this->output($result, function () use ($result, $where): void {
                    echo "Restored {$result['restored']} rows in {$where}\n";
                    echo $result['removed'] > 0 ? "Deleted new rows: {$result['removed']}\n" : '';
                    echo $result['already'] > 0 ? "Already as before: {$result['already']}\n" : '';
                    foreach ($result['kept'] as $line) {
                        echo "Kept: {$line}.\n";
                    }
                    foreach (array_slice($result['overwritten'], 0, 20) as $line) {
                        echo "Overwritten: {$line}\n";
                    }
                    foreach (array_slice($result['conflicts'], 0, 20) as $line) {
                        echo "NOT restored: {$line}\n";
                    }
                    echo $result['conflicts'] !== [] ? count($result['conflicts']) . " rows are not back. When the cause is gone, run undo again.\n" : '';
                });

                return $result['conflicts'] === [] ? 0 : Fail::STOPPED;
        }
    }

    private function check(Runner $runner): int
    {
        $result = $runner->check();
        $this->output($result, function () use ($result): void {
            echo "As planned: {$result['asPlanned']} rows\n";
            echo $result['asBefore'] > 0 ? "As before the change: {$result['asBefore']} rows\n" : '';
            foreach (array_slice($result['different'], 0, 20) as $row) {
                echo "Different now: {$row}\n";
            }
        });

        $other = $result['state'] === 'applied' ? $result['asBefore'] : $result['asPlanned'];

        return $result['different'] === [] && $other === 0 ? 0 : Fail::STOPPED;
    }

    private function compare(Runner $runner, string $id): int
    {
        $report = $runner->compare(isset($this->options['recheck']));
        $this->output($report, function () use ($report, $id): void {
            foreach ($report['tables'] as $name => $n) {
                echo "{$name}: {$n['removed']} removed, {$n['changed']} changed, {$n['added']} added" . ($n['outside'] > 0 ? ", {$n['outside']} OUTSIDE THE PLAN" : '') . "\n";
            }
            foreach ($report['outside'] as $row) {
                echo "  outside the plan: {$row}\n";
            }
            foreach (array_slice($report['since'], 0, 20) as $row) {
                echo 'Changed after the first check' . ($report['settled'] ? ', now counts as the work of your command' : '') . ": {$row}\n";
            }
            foreach (['since', 'disputed'] as $list) {
                echo count($report[$list]) > 20 ? 'Only 20 of ' . count($report[$list]) . ($list === 'since' ? ' changed rows are listed here' : ' rows that changed again are listed below') . ". --json gives them all.\n" : '';
            }
            foreach (array_slice($report['disputed'], 0, 20) as $row) {
                echo "Changed AGAIN after the first check: {$row}\n";
            }
            if ($report['disputed'] !== []) {
                echo count($report['disputed']) . " rows changed again, by your command or by a person. \"undo\" will stop at them. Look at them before you use --conflicts=overwrite.\n";
            }
            if ($report['since'] !== [] && !$report['settled']) {
                echo count($report['since']) . " rows are different from the first check. \"undo\" treats them as somebody else's work. If your command ran again, use: check {$id} --recheck\n";
            }
            if (array_sum(array_merge(...array_map(array_values(...), array_values($report['tables'])))) === 0) {
                echo "Nothing is different from the copy. Run your command first, then check again.\n";
            }
            if ($report['missed'] > 0) {
                echo "Planned rows that did not change: {$report['missed']}\n";
            }
            foreach (array_slice($report['broken'], 0, 20) as $value) {
                echo "BROKEN, could be read before and cannot be read now: {$value}\n";
            }
            foreach ($report['otherTables'] as $name => $difference) {
                echo sprintf("Not copied, but its row count changed: %s (%+d)\n", $name, $difference);
            }
            echo "To take it back: undo {$id}" . ($report['outsideCount'] > 0 ? ' with --outside=restore (the rows outside the plan too) or --outside=leave' : '') . "\n";
        });

        return ($report['since'] !== [] && !$report['settled']) || $report['disputed'] !== [] || $report['outsideCount'] > 0 || $report['missed'] > 0 || $report['broken'] !== [] ? Fail::STOPPED : 0;
    }

    /** @param array<string, mixed> $plan */
    private function describe(array $plan): void
    {
        $source = $plan['source'];
        $n = $plan['counts'];
        echo "{$plan['spec']['title']}\n";
        echo "Plan:     {$plan['id']} ({$plan['state']})\n";
        echo "Database: {$source['database']} at {$source['host']}:{$source['port']}, environment: {$source['environment']}\n";
        echo "Action:   {$plan['spec']['action']} " . count($plan['keys']) . " of {$n['table']} rows in {$plan['spec']['table']}"
            . ($n['unchanged'] > 0 ? " ({$n['unchanged']} more match but already have the new value)" : '') . "\n";
        if ($plan['dedupe'] !== null) {
            echo "Groups:   {$plan['dedupe']['groups']} groups of duplicates, the {$plan['dedupe']['keep']} key of each stays\n";
        }
        echo $plan['clock'] !== null ? "Clock:    {$plan['clock']}, used for the condition and for NOW()\n" : '';
        foreach ($plan['breakdown'] as $column => $counts) {
            echo "  {$column}: " . implode(', ', array_map(static fn (string|int $v, int $c) => "{$v} {$c}", array_keys($counts), $counts)) . "\n";
        }
        if ($plan['affected']['related'] !== []) {
            echo "Related rows\n";
            foreach ($plan['affected']['related'] as $r) {
                $choice = match ($r['choice']) {
                    'delete' => $plan['spec']['action'] === 'external' ? 'belong to these rows' : 'deleted too',
                    'null' => 'the link is set to NULL',
                    'keep' => 'kept',
                    'linked' => 'linked',
                    default => 'NOT DECIDED',
                };
                echo "  {$r['id']}: {$r['rows']} rows, {$choice} ({$r['source']})\n";
            }
        }
        foreach ($plan['watched'] as $name => $keys) {
            echo "Watched:  {$name}" . ($keys === null ? '' : ', ' . count($keys) . ' rows should change') . "\n";
        }
        if ($plan['samples'] !== []) {
            echo "Examples\n";
            foreach ($plan['samples'] as $sample) {
                echo isset($sample['before'])
                    ? "  {$sample['key']} {$sample['column']}: \"{$sample['before']}\" -> \"{$sample['after']}\"\n"
                    : '  ' . implode(', ', array_map(static fn (string $k, string $v) => $k === 'key' ? $v : "{$k}=\"{$v}\"", array_keys($sample), $sample)) . "\n";
            }
        }
        foreach (['stop' => 'STOP', 'block' => 'ANSWER NEEDED', 'decide' => 'DECISION NEEDED', 'accepted' => 'ACCEPTED', 'warn' => 'NOTE'] as $level => $label) {
            foreach ($plan['findings'] as $finding) {
                if ($finding['level'] === $level) {
                    echo "{$label} [{$finding['id']}] {$finding['message']}\n";
                }
            }
        }
        if ($plan['state'] === 'planned') {
            $open = array_column($plan['findings'], 'level');
            echo array_intersect(['stop', 'block', 'decide'], $open) === []
                ? "Next: show this to the person who asked, then: snapshot {$plan['id']}\n"
                : "This plan cannot run yet. Change the spec and plan again.\n";
        }
    }

    /** @param array<string, mixed> $data */
    private function output(array $data, callable $text): void
    {
        if (isset($this->options['json'])) {
            echo json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        } else {
            $text();
        }
    }

    private function number(string $option, int $default): int
    {
        $value = $this->options[$option] ?? $default;
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value) || (int) $value < 1)) {
            throw Fail::error("--{$option} must be a whole number.");
        }

        return (int) $value;
    }
}

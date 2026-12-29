<?php

declare(strict_types=1);

namespace Sparerow\Guard;

/**
 * Splits a Bash or PowerShell line into the commands it runs. It knows quotes, pipes, loops, heredocs and
 * simple variables. It is not a full parser: what it does not understand, it passes on as text.
 *
 * Each command: its words, the text and the files it reads, the files it writes, whether it runs in a loop,
 * the variables it gets from this line, and the command before the pipe.
 *
 * @phpstan-type Command array{words: list<string>, input: list<string>, files: list<string>, to: list<string>, env: array<string, string>, loop: bool, from: list<mixed>}
 */
final class Shell
{
    private int $at = 0;

    /** @var array<string, string> */
    private array $variables = [];

    /** @var array<string, string> the variables that programs started later can see */
    private array $exported = [];

    /** @var list<array{string, bool}> heredocs whose text starts on the next line: end word, tabs allowed */
    private array $waiting = [];

    /** @var Command */
    private array $command = self::NOTHING;

    /** @var list<Command> commands of the current pipeline */
    private array $pipeline = [];

    /** @var list<Command> */
    private array $all = [];

    private int $loops = 0;

    /** Open if, case and loops, and open parentheses: what is set inside may never happen, or ends with them. */
    private int $blocks = 0;

    private int $parentheses = 0;

    /** The command stands after && or ||, so it may not run. */
    private bool $maybe = false;

    /** PowerShell: a loop has started and its { has not come yet. */
    private bool $loopAhead = false;

    /** @var list<bool> open PowerShell braces, true for the body of a loop */
    private array $braces = [];

    private const NOTHING = ['words' => [], 'input' => [], 'files' => [], 'to' => [], 'env' => [], 'loop' => false, 'from' => []];

    private function __construct(private readonly string $text, private readonly bool $powerShell)
    {
    }

    /** @return list<Command> */
    public static function commands(string $text, bool $powerShell): array
    {
        return (new self(str_replace("\r\n", "\n", $text), $powerShell))->parse();
    }

    /** @return list<Command> */
    private function parse(): array
    {
        $length = strlen($this->text);
        while ($this->at < $length) {
            $c = $this->text[$this->at];
            $two = substr($this->text, $this->at, 2);
            if ($two === ($this->powerShell ? "`\n" : "\\\n")) {
                $this->at += 2;
            } elseif ($c === "\n") {
                $this->at++;
                $this->end(false);
                $this->heredocs();
            } elseif (ctype_space($c)) {
                $this->at++;
            } elseif ($c === '#') {
                $this->at += strcspn($this->text, "\n", $this->at);
            } elseif ($two === '||' || $two === '&&') {
                $this->at += 2;
                $this->end(false);
                $this->maybe = true;
            } elseif ($c === '&' && $this->powerShell && $this->command['words'] === []) {
                // The call operator: & "C:\path\mysql.exe"
                $this->at++;
            } elseif ($c === '|') {
                $this->at++;
                $this->end(true);
            } elseif (($c === '&' && ($this->text[$this->at + 1] ?? '') !== '>') || str_contains(';()', $c) || $this->brace($c)) {
                $this->at++;
                $this->end(false);
                $this->parentheses = max(0, $this->parentheses + (['(' => 1, ')' => -1][$c] ?? 0));
                if ($this->powerShell && $c === '{') {
                    $this->braces[] = $this->loopAhead;
                    $this->loops += $this->loopAhead ? 1 : 0;
                    $this->loopAhead = false;
                } elseif ($this->powerShell && $c === '}') {
                    $this->loops -= array_pop($this->braces) ? 1 : 0;
                }
            } elseif ($c === '<' && !$this->powerShell && $two !== '<(') {
                $this->redirectIn();
            } elseif ($c === '>' || $two === '&>') {
                $this->at += strspn($this->text, '&>|', $this->at);
                $this->blank();
                $this->command['to'][] = $this->word();
            } else {
                $quoted = str_contains('"\'', $c);
                $word = $this->word();
                // The 2 in "2>&1" is not a word of the command.
                if ($quoted || !ctype_digit($word) || !str_contains('<>', $this->text[$this->at] ?? ' ')) {
                    $this->add($word);
                }
            }
        }
        $this->end(false);

        return $this->all;
    }

    /** In Bash "{" is only special as a word of its own: {1..9} and {} belong to the word around them. */
    private function brace(string $c): bool
    {
        return ($c === '{' || $c === '}') && ($this->powerShell
            || ($this->command['words'] === [] && ($c === '}' || ctype_space($this->text[$this->at + 1] ?? ' '))));
    }

    private function add(string $word): void
    {
        if ($this->command['words'] === []) {
            if (preg_match($this->powerShell ? '/^\$(?:env:)?(\w+)$/i' : '/^(\w+)=(.*)$/s', $word, $m)) {
                if (!$this->powerShell) {
                    // V=1 command sets V for that command only: end() decides.
                    $this->command['env'][$m[1]] = $m[2];
                } elseif (preg_match('/\G\s*=\s*/', $this->text, $equals, 0, $this->at)) {
                    $this->at += strlen($equals[0]);
                    $this->set($m[1], $this->word(), str_contains($word, ':'));
                }

                return;
            }
            $lower = strtolower($word);
            $this->blocks = max(0, $this->blocks + (['if' => 1, 'case' => 1, 'for' => 1, 'while' => 1, 'until' => 1, 'fi' => -1, 'esac' => -1, 'done' => -1][$lower] ?? 0));
            if (in_array($lower, ['for', 'while', 'until', 'foreach', 'foreach-object', '%'], true)) {
                $this->loops += $this->powerShell ? 0 : 1;
                $this->loopAhead = $this->powerShell;
            } elseif ($lower === 'done') {
                $this->loops = max(0, $this->loops - 1);
            }
            // These come before a command and are not one.
            if (in_array($lower, ['do', 'then', 'else', 'elif', 'if', 'while', 'until', 'done', 'fi', '!', 'foreach-object', '%'], true)) {
                return;
            }
        }
        $this->command['words'][] = $word;
        $first = $this->command['words'][0];
        if ($first === 'export' && preg_match('/^(\w+)(?:=(.*))?$/s', $word, $m)) {
            $value = $m[2] ?? $this->variables[$m[1]] ?? null;
            if ($value !== null) {
                $this->set($m[1], $value, true);
            }
        } elseif (in_array($first, ['for', 'read', 'unset', 'local', 'declare', 'typeset', 'readonly', 'mapfile', 'readarray'], true)
            && preg_match('/^(\w+)(?:=.*)?$/s', $word, $m) || preg_match('/^(\w+)\+=/', $first, $m)) {
            // The value comes from somewhere else.
            $this->variables[$m[1]] = '$' . $m[1];
        }
    }

    /** A second value that may or may not be there makes the variable unknown. */
    private function set(string $name, string $value, bool $export): void
    {
        $sure = !$this->maybe && $this->blocks === 0 && $this->parentheses === 0 && $this->braces === [];
        $value = $sure || ($this->variables[$name] ?? $value) === $value ? $value : '$' . $name;
        $this->variables[$name] = $value;
        if ($export || isset($this->exported[$name]) || getenv($name) !== false) {
            $this->exported[$name] = $value;
        }
    }

    private function end(bool $pipe): void
    {
        if ($this->command['words'] !== []) {
            $this->command['loop'] = $this->loops > 0;
            $this->command['env'] += $this->exported;
            $this->command['from'] = $this->pipeline;
            // One step back is enough, and copies of the whole chain would grow with its square.
            $this->pipeline = [['from' => []] + $this->command];
            $this->all[] = $this->command;
        } else {
            foreach ($this->command['env'] as $name => $value) {
                $this->set($name, $value, false);
            }
        }
        $this->maybe = false;
        // A heredoc can start before the line ends, so remember where its text belongs.
        foreach ($this->waiting as $i => $heredoc) {
            $this->waiting[$i][2] ??= count($this->all) - 1;
        }
        $this->command = self::NOTHING;
        if (!$pipe) {
            $this->pipeline = [];
        }
    }

    private function redirectIn(): void
    {
        if (preg_match('/\G<<(-?)\s*(["\']?)([\w.-]+)\2/', $this->text, $m, 0, $this->at)) {
            $this->at += strlen($m[0]);
            $this->waiting[] = [$m[3], $m[1] === '-'];

            return;
        }
        $string = substr($this->text, $this->at, 3) === '<<<';
        $this->at += $string ? 3 : 1;
        $this->blank();
        $this->command[$string ? 'input' : 'files'][] = $this->word();
    }

    private function heredocs(): void
    {
        foreach ($this->waiting as $heredoc) {
            $text = '';
            while ($this->at < strlen($this->text)) {
                $line = substr($this->text, $this->at, strcspn($this->text, "\n", $this->at));
                $this->at = min(strlen($this->text), $this->at + strlen($line) + 1);
                if (($heredoc[1] ? ltrim($line, "\t") : $line) === $heredoc[0]) {
                    break;
                }
                $text .= $line . "\n";
            }
            if (isset($this->all[$heredoc[2] ?? -1])) {
                $this->all[$heredoc[2]]['input'][] = $text;
                // The commands after it in the pipeline already hold a copy of this one.
                for ($i = $heredoc[2] + 1; $i < count($this->all); $i++) {
                    foreach ($this->all[$i]['from'] as $j => $producer) {
                        if ($producer['words'] === $this->all[$heredoc[2]]['words']) {
                            $this->all[$i]['from'][$j]['input'][] = $text;
                        }
                    }
                }
            }
        }
        $this->waiting = [];
    }

    private function blank(): void
    {
        $this->at += strspn($this->text, " \t", $this->at);
    }

    private function word(): string
    {
        $word = '';
        $start = $this->at;
        $escape = $this->powerShell ? '`' : '\\';
        while ($this->at < strlen($this->text)) {
            $c = $this->text[$this->at];
            if ($this->powerShell && preg_match('/\G@(["\'])[ \t]*\n(.*?)\n\1@/s', $this->text, $m, 0, $this->at)) {
                $this->at += strlen($m[0]);
                $word .= $m[2];
            } elseif ($c === "'") {
                $end = strpos($this->text, "'", $this->at + 1);
                $end = $end === false ? strlen($this->text) : $end;
                $word .= substr($this->text, $this->at + 1, $end - $this->at - 1);
                $this->at = $end + 1;
            } elseif ($c === '"') {
                $word .= $this->quoted($escape);
            } elseif ($c === $escape) {
                $word .= $this->text[$this->at + 1] ?? '';
                $this->at += 2;
            } elseif ($c === '$' || $c === '`') {
                $word .= $this->expansion();
            } elseif (ctype_space($c) || str_contains($this->powerShell ? '|&;<>(){}' : '|&;<>()', $c)) {
                break;
            } else {
                $word .= $c;
                $this->at++;
            }
        }
        // Never stand still, whatever the text is.
        if ($this->at === $start) {
            $this->at++;
        }

        return $word;
    }

    private function quoted(string $escape): string
    {
        $word = '';
        $this->at++;
        while ($this->at < strlen($this->text) && $this->text[$this->at] !== '"') {
            $c = $this->text[$this->at];
            $next = $this->text[$this->at + 1] ?? '';
            if ($c === $escape && ($this->powerShell || str_contains("\"\\$`\n", $next))) {
                $word .= $next === "\n" ? '' : $next;
                $this->at += 2;
            } elseif ($c === '$' || ($c === '`' && !$this->powerShell)) {
                $word .= $this->expansion();
            } else {
                $word .= $c;
                $this->at++;
            }
        }
        $this->at++;

        return $word;
    }

    /** $NAME with its value when this line sets it, and $(command) as it is written. Both are kept when unknown. */
    private function expansion(): string
    {
        if (preg_match('/\G\$(?:\{(\w+)\}|(\w+))/', $this->text, $m, 0, $this->at)) {
            $this->at += strlen($m[0]);

            return $this->variables[$m[2] ?? $m[1]] ?? $m[0];
        }
        if (preg_match('/\G(?:\$(\((?:[^()]|(?1))*\))|`([^`]*)`)/', $this->text, $m, 0, $this->at)) {
            $this->at += strlen($m[0]);
            $inside = $m[2] ?? substr($m[1], 1, -1);
            // What runs inside is a command of its own.
            array_push($this->all, ...self::commands($inside, $this->powerShell));

            return '$(' . $inside . ')';
        }

        return $this->text[$this->at++];
    }
}

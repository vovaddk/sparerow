<?php

declare(strict_types=1);

namespace Sparerow;

/** Plans and row copies on disk. Kept in the home folder, because a site folder can be public. */
final class Store
{
    public function __construct(public readonly string $root)
    {
    }

    /** @param array<string, string|bool> $options */
    public static function fromOptions(array $options): self
    {
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $root = $options['store'] ?? (getenv('SPAREROW_STORE') ?: ($home ? $home . '/.sparerow' : null));
        if (!is_string($root)) {
            throw Fail::error('No home folder found. Pass --store=PATH, outside any folder a web server shows.');
        }

        return new self(rtrim(str_replace('\\', '/', $root), '/'));
    }

    public function create(string $title): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
        $id = gmdate('Ymd-His') . '-' . ($slug === '' ? 'change' : rtrim(substr($slug, 0, 30), '-')) . '-' . bin2hex(random_bytes(2));
        if (!is_dir("{$this->root}/{$id}") && !@mkdir("{$this->root}/{$id}", 0700, true)) {
            throw Fail::error("Could not create {$this->root}/{$id}.");
        }

        return $id;
    }

    public function path(string $id, string $file = ''): string
    {
        // The id comes from the command line and becomes part of a path that "forget" deletes.
        if (!preg_match('/^\d{8}-\d{6}-[a-z0-9-]+$/', $id) || !is_dir("{$this->root}/{$id}")) {
            throw Fail::error("There is no plan {$id} in {$this->root}. The command \"list\" shows them.");
        }

        return "{$this->root}/{$id}" . ($file === '' ? '' : '/' . $file);
    }

    /** @return array<string, mixed> */
    public function read(string $id, string $file = 'plan.json'): array
    {
        $path = $this->path($id, $file);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;

        return is_array($data) ? $data : throw Fail::error("{$path} is missing or damaged.");
    }

    /** @param array<string, mixed> $data */
    public function write(string $id, array $data, string $file = 'plan.json'): void
    {
        // Written next to the old file and then renamed, so a crash leaves one of the two whole.
        $path = $this->path($id, $file);
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($path . '.new', $json) !== strlen($json) || !rename($path . '.new', $path)) {
            throw Fail::error("Could not write {$path}. Is the disk full?");
        }
    }

    /** @return list<array<string, mixed>> newest first */
    public function all(): array
    {
        $plans = [];
        foreach (glob($this->root . '/*/plan.json') ?: [] as $path) {
            $plans[] = $this->read(basename(dirname($path)));
        }

        return array_reverse($plans);
    }

    public function forget(string $id): void
    {
        $folder = $this->path($id);
        foreach (glob($folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($folder);
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Skills as files: one folder per skill under a root, holding SKILL.md with YAML front matter
 * (name, description, agents, keywords, types, enabled) and the skill text as the body.
 * The same format the Claude and Codex CLIs use, so a skill can be copied between them.
 */
class SkillFiles
{
    public function __construct(private string $root) {}

    public function root(): string
    {
        return $this->root;
    }

    /** @return list<array> */
    public function all(): array
    {
        if (! File::isDirectory($this->root)) {
            return [];
        }

        return collect(File::directories($this->root))
            ->map(fn (string $dir) => $this->find(basename($dir)))
            ->filter()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    public function find(string $slug): ?array
    {
        $file = $this->file($slug);
        if (! self::validSlug($slug) || ! File::isFile($file)) {
            return null;
        }

        return self::parse($slug, (string) File::get($file));
    }

    public function exists(string $slug): bool
    {
        return $this->find($slug) !== null;
    }

    /** Create (no $slug: one is made from the name) or update. Fields left out keep their value. */
    public function save(array $data, ?string $slug = null): array
    {
        $old = $slug ? $this->find($slug) : null;
        $slug ??= $this->freeSlug((string) ($data['name'] ?? 'skill'));
        $list = fn (string $key) => array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $data[$key] ?? $old[$key] ?? []), 'strlen')));
        $meta = [
            'name' => trim((string) ($data['name'] ?? $old['name'] ?? $slug)),
            'description' => trim((string) ($data['description'] ?? $old['description'] ?? '')),
            'agents' => $list('agents'),
            'keywords' => $list('keywords'),
            'types' => $list('types'),
            'enabled' => (bool) ($data['enabled'] ?? $old['enabled'] ?? true),
        ];
        $body = trim((string) ($data['body'] ?? $old['body'] ?? ''))."\n";

        File::ensureDirectoryExists(dirname($this->file($slug)));
        File::put($this->file($slug), "---\n".Yaml::dump($meta, 2, 2)."---\n\n".$body);

        return $this->find($slug);
    }

    /** Write a skill under a given slug, replacing what is there (copies between roots). */
    public function put(array $skill): array
    {
        return $this->save($skill, $skill['slug']);
    }

    public function delete(string $slug): bool
    {
        return self::validSlug($slug) && File::deleteDirectory($this->root.'/'.$slug);
    }

    public static function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $slug);
    }

    /** One SKILL.md: front matter and body. Unknown or broken front matter falls back to defaults. */
    public static function parse(string $slug, string $text): array
    {
        $meta = [];
        $body = $text;
        if (preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n?(.*)\z/s', $text, $m)) {
            try {
                $meta = (array) Yaml::parse($m[1]);
            } catch (Throwable) {
                $meta = [];
            }
            $body = $m[2];
        }
        $list = fn (string $key) => array_values(array_map('strval', array_filter((array) ($meta[$key] ?? []), 'is_scalar')));

        return [
            'slug' => $slug,
            'name' => (string) ($meta['name'] ?? $slug),
            'description' => (string) ($meta['description'] ?? ''),
            'agents' => $list('agents'),
            'keywords' => $list('keywords'),
            'types' => $list('types'),
            'enabled' => (bool) ($meta['enabled'] ?? true),
            'body' => trim($body),
        ];
    }

    private function file(string $slug): string
    {
        return $this->root."/$slug/SKILL.md";
    }

    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'skill', 56, '');
        $slug = $base;
        for ($i = 2; File::exists($this->root."/$slug"); $i++) {
            $slug = "$base-$i";
        }

        return $slug;
    }
}

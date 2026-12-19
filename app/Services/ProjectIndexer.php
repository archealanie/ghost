<?php

namespace App\Services;

use App\Models\Project;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Cheap, local brownfield index: a structure map and a symbol index in .aiw/index/.
 * The architect reads these instead of crawling the whole repo.
 */
class ProjectIndexer
{
    public const SKIP = ['.git', '.aiw', 'vendor', 'node_modules', '.idea', '.vscode', 'storage', 'dist', 'build', 'public/build', 'coverage', '.next', '.nuxt'];

    private const CODE = ['php', 'js', 'ts', 'vue', 'jsx', 'tsx', 'py', 'go', 'rb', 'java', 'kt', 'cs', 'rs'];

    private const MAX_FILES = 5000;

    /** @return array{files: int, symbols: int} */
    public function index(Project $project): array
    {
        $root = rtrim($project->path, '/');
        $dirs = [];
        $exts = [];
        $symbols = [];
        $files = 0;

        foreach ($this->walk($root) as $file) {
            if (++$files > self::MAX_FILES) {
                break;
            }
            $rel = substr($file->getPathname(), strlen($root) + 1);
            $dir = dirname($rel) === '.' ? '/' : dirname($rel);
            $dirs[$dir] = ($dirs[$dir] ?? 0) + 1;
            $ext = strtolower($file->getExtension());
            $exts[$ext ?: '(none)'] = ($exts[$ext ?: '(none)'] ?? 0) + 1;

            if (in_array($ext, self::CODE, true) && $file->getSize() < 300_000) {
                foreach ($this->symbolsIn(File::get($file->getPathname()), $ext) as $symbol) {
                    $symbols[] = "- `$symbol` — $rel";
                }
            }
        }

        ksort($dirs);
        arsort($exts);

        $structure = "---\ntitle: Structure map\ntype: index\nupdated: ".now(config('ghost.timezone'))->toDateString()."\n---\n\n# Structure map\n\n$files files indexed.\n\n## File types\n"
            .collect($exts)->take(12)->map(fn ($n, $e) => "- .$e: $n")->implode("\n")
            ."\n\n## Folders (files per folder)\n"
            .collect($dirs)->filter(fn ($n, $d) => substr_count($d, '/') < 4)->map(fn ($n, $d) => "- $d ($n)")->take(400)->implode("\n")."\n";

        File::ensureDirectoryExists($project->memoryPath('index'));
        File::put($project->memoryPath('index/structure.md'), $structure);
        File::put($project->memoryPath('index/symbols.md'), "---\ntitle: Symbol index\ntype: index\nupdated: ".now(config('ghost.timezone'))->toDateString()."\n---\n\n# Symbol index\n\n".implode("\n", array_slice($symbols, 0, 4000))."\n");

        return ['files' => min($files, self::MAX_FILES), 'symbols' => count($symbols)];
    }

    /** @return list<string> */
    private function symbolsIn(string $code, string $ext): array
    {
        $patterns = match ($ext) {
            'php' => ['/^\s*(?:final\s+|abstract\s+|readonly\s+)*(class|interface|trait|enum)\s+(\w+)/m', '/^\s*(?:public|protected)\s+(?:static\s+)?function\s+(\w+)/m'],
            'py' => ['/^(class)\s+(\w+)/m', '/^def\s+(\w+)/m'],
            'go' => ['/^type\s+(\w+)\s+(struct|interface)/m', '/^func\s+(?:\([^)]*\)\s*)?(\w+)/m'],
            default => ['/^\s*export\s+(?:default\s+)?(?:async\s+)?(class|function|const|interface|type)\s+(\w+)/m'],
        };

        $out = [];
        foreach ($patterns as $i => $re) {
            preg_match_all($re, $code, $m, PREG_SET_ORDER);
            foreach ($m as $match) {
                $out[] = $i === 0 && isset($match[2]) && ! in_array($match[2], ['struct', 'interface'], true)
                    ? $match[1].' '.$match[2]
                    : (isset($match[2]) && in_array($match[2], ['struct', 'interface'], true) ? $match[2].' '.$match[1] : $match[1].'()');
            }
        }

        return array_slice(array_values(array_unique($out)), 0, 60);
    }

    /** @return iterable<SplFileInfo> */
    private function walk(string $root): iterable
    {
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $f) => ! ($f->isDir() && in_array($f->getFilename(), self::SKIP, true)) && ! str_starts_with($f->getFilename(), '.'),
        ));
        foreach ($it as $file) {
            if ($file->isFile()) {
                yield $file;
            }
        }
    }
}

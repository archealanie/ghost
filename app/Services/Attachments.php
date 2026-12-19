<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Files you attach to a request: reference images and documents (Markdown, text, JSON, PDF, Word).
 * They live in the project's own .aiw/attachments/, so every agent can open them from its working
 * folder (and .aiw/ stays out of diffs and commits). A Word file also gets a Markdown copy beside it,
 * because the agents read text, not .docx.
 */
class Attachments
{
    public const DIR = '.aiw/attachments';

    public const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,160}$/';

    public const IMAGES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    public const DOCUMENTS = ['md', 'markdown', 'txt', 'json', 'pdf', 'docx'];

    public function __construct(private DocTemplates $templates) {}

    public static function extensions(): array
    {
        return [...self::IMAGES, ...self::DOCUMENTS];
    }

    public static function isImage(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGES, true);
    }

    /** @return array{path: string, name: string, original: string, size: int, kind: string, text: string|null} */
    public function store(Project $project, UploadedFile $file): array
    {
        File::ensureDirectoryExists($this->dir($project));
        $ext = strtolower($file->getClientOriginalExtension() ?: ($file->extension() ?: 'png'));
        $original = $file->getClientOriginalName() ?: "pasted.$ext";
        $slug = Str::limit(Str::slug(pathinfo($original, PATHINFO_FILENAME)), 60, '');
        $name = now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).($slug !== '' ? "-$slug" : '').".$ext";
        $file->move($this->dir($project), $name);

        $text = null;
        if ($ext === 'docx') {
            try {
                File::put($this->dir($project)."/$name.md", $this->templates->docxToMarkdown($this->dir($project)."/$name"));
                $text = self::DIR."/$name.md";
            } catch (Throwable) {
                // Not a readable Word file: the agents still get the .docx path.
            }
        }

        return [
            'path' => self::DIR."/$name",
            'name' => $name,
            'original' => $original,
            'size' => (int) filesize($this->dir($project)."/$name"),
            'kind' => self::isImage($name) ? 'image' : 'document',
            'text' => $text,
        ];
    }

    /** Absolute path of one attachment, or null when the name is not one of ours. */
    public function file(Project $project, string $name): ?string
    {
        $full = $this->dir($project)."/$name";

        return preg_match(self::NAME, $name) && ! str_contains($name, '..') && is_file($full) ? $full : null;
    }

    /** Keeps only paths that are attachments of this project and exist (relative, ".aiw/attachments/x.png"). */
    public function valid(Project $project, array $paths): array
    {
        return array_values(array_filter($paths, fn ($p) => is_string($p) && str_starts_with($p, self::DIR.'/') && $this->file($project, substr($p, strlen(self::DIR) + 1))));
    }

    /** The prompt section listing a request's attachments, or '' when there are none. */
    public function promptSection(Project $project, array $paths): string
    {
        $images = array_values(array_filter($paths, [self::class, 'isImage']));
        $docs = array_values(array_diff($paths, $images));
        $parts = [];
        if ($images) {
            $parts[] = "## Reference images\nThe user attached these images as reference. Open each one (image files in the project folder) and use them:\n"
                .implode("\n", array_map(fn ($p) => "- $p", $images));
        }
        if ($docs) {
            $lines = array_map(function ($p) use ($project) {
                $md = "$p.md";
                $copy = str_ends_with(strtolower($p), '.docx') && $this->file($project, basename($md)) ? " (Word file; read its text in $md)" : '';
                $pdf = str_ends_with(strtolower($p), '.pdf') ? ' (PDF; open it with your file reader, and say so if you cannot read it)' : '';

                return "- $p$copy$pdf";
            }, $docs);
            $parts[] = "## Attached files\nThe user attached these files as reference (requirements, specs, data or notes). Read each one before you start and follow what applies to your step:\n"
                .implode("\n", $lines);
        }

        return implode("\n\n", $parts);
    }

    private function dir(Project $project): string
    {
        return rtrim($project->path, '/').'/'.self::DIR;
    }
}

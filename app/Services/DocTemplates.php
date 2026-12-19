<?php

namespace App\Services;

use App\Models\DocTemplate;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Templates the agents follow. Document templates (BRD, FSD...) shape the steps that write documents.
 * UI design templates (a style guide, mockups) are optional: one applies to a project only when you chose
 * it (Ghost asks when a new project starts) or when a request names it ("restyle with MOSAIC").
 */
class DocTemplates
{
    /** Steps that write a document, as the template editor offers them. */
    public const STEPS = [
        'plan' => 'Plan (Product Manager, new project)',
        'prd' => 'PRD and stories (Business Analyst, new project)',
        'brief' => 'Feature brief (Business Analyst, feature)',
        'spec' => 'Change spec (adjustment)',
        'architecture' => 'Architecture (Architect)',
        'docs' => 'Docs and release notes (Tech Writer)',
    ];

    /** Where a UI design template applies. */
    public const DESIGN_TARGETS = [
        'frontend' => 'Frontend work (Frontend Developer builds to it)',
        'review' => 'Code review (UI changes are checked against it)',
    ];

    public const IMAGE_NAME = '/^[a-z0-9]{24}\.(png|jpe?g|webp|gif)$/';

    /** Steps that lay the UI foundation and so also get the project's chosen design. */
    private const DESIGN_FOUNDATION = ['architecture', 'scaffold'];

    /** Who gets a template the request names, by kind. */
    private const NAMED_FOR = [
        'document' => ['pm', 'ba', 'architect', 'writer'],
        'design' => ['frontend', 'reviewer', 'architect'],
    ];

    /** In the project folder, where a design template's images are copied for the agents to open. */
    public const PROJECT_DIR = '.aiw/templates';

    private const MAX_CHARS = 15000;

    /** Templates for a project: its own, plus shared ones it does not override (same code). */
    public function forProject(?Project $project): Collection
    {
        $all = DocTemplate::query()
            ->where(fn ($q) => $q->whereNull('project_id')->when($project, fn ($q) => $q->orWhere('project_id', $project->id)))
            ->orderBy('code')
            ->get();

        return $all->groupBy(fn ($t) => Str::upper($t->code))
            ->map(fn ($group) => $group->firstWhere('project_id', '!=', null) ?? $group->first())
            ->values();
    }

    /**
     * Templates for one step, each with why it applies. $step['agent_key'] is the agent that runs it
     * (the developer step resolves to backend or frontend).
     *
     * @return list<array{template: DocTemplate, assigned: bool}>
     */
    public function forStep(WorkRequest $request, array $step): array
    {
        $stepId = $step['id'] ?? '';
        $agent = $step['agent_key'] ?? $step['agent'] ?? '';
        $text = $request->title."\n".$request->body;
        $chosen = $request->project?->ui_template;
        $out = [];
        foreach ($this->forProject($request->project) as $t) {
            $kind = $t->kind ?? 'document';
            $uses = (array) $t->use_for;
            // A UI design applies only to a project that chose it; its ticks say where.
            $assigned = $kind === 'design'
                ? $chosen !== null && strcasecmp($chosen, $t->code) === 0
                    && ((in_array('frontend', $uses, true) && $agent === 'frontend') || (in_array('review', $uses, true) && $stepId === 'review') || in_array($stepId, self::DESIGN_FOUNDATION, true))
                : in_array($stepId, $uses, true);
            $asked = ! $assigned && (in_array($agent, self::NAMED_FOR[$kind] ?? [], true) || $stepId === 'answer') && $this->mentions($text, $t);
            if ($assigned || $asked) {
                $out[] = ['template' => $t, 'assigned' => $assigned];
            }
        }

        return $out;
    }

    /** @return Collection<int, DocTemplate> the UI design templates a project can choose from */
    public function designs(?Project $project): Collection
    {
        return $this->forProject($project)->filter(fn ($t) => ($t->kind ?? 'document') === 'design')->values();
    }

    public function design(?Project $project, ?string $code): ?DocTemplate
    {
        return $code ? $this->designs($project)->first(fn ($t) => strcasecmp($t->code, $code) === 0) : null;
    }

    /** The first UI design template the request names, if any. */
    public function namedDesign(WorkRequest $request): ?DocTemplate
    {
        return $this->designs($request->project)->first(fn ($t) => $this->mentions($request->title."\n".$request->body, $t));
    }

    /** What the design question offers: every UI design template, with a preview. */
    public function designOptions(Project $project): array
    {
        return $this->designs($project)->map(fn ($t) => [
            'code' => $t->code,
            'name' => $t->name,
            'scope' => $t->project_id ? 'project' : 'all',
            'excerpt' => Str::limit(trim(preg_replace('/```.*?```/s', '', (string) $t->body)), 400),
            'images' => array_values((array) $t->images),
        ])->all();
    }

    /** The prompt section for one step, or '' when no template applies. */
    public function promptSection(WorkRequest $request, array $step): string
    {
        $writesFiles = in_array($step['mode'] ?? 'read', ['docs', 'edit'], true);
        $parts = [];
        $agent = $step['agent_key'] ?? $step['agent'] ?? '';
        if ($request->project?->ui_template === 'auto' && ($agent === 'frontend' || in_array($step['id'] ?? '', self::DESIGN_FOUNDATION, true))) {
            $parts[] = "## UI design\nThe user chose no saved UI template for this project: design it yourself. Pick one coherent, modern visual style that suits the product, "
                .'define its tokens once (colours with light and dark values, type scale, spacing, radius, shadows) in the theme, and use them on every screen. '
                .'Once the project has a design system, keep to it.';
        }
        foreach ($this->forStep($request, $step) as ['template' => $t, 'assigned' => $assigned]) {
            $body = trim((string) $t->body);
            $images = $this->projectImages($request->project, $t);
            if (($t->kind ?? 'document') === 'design') {
                $how = match (true) {
                    ($step['id'] ?? '') === 'review' => 'Where this change touches the UI, check it against this design reference: layout, spacing, colours, typography and components. A clear mismatch is a finding.',
                    in_array($step['id'] ?? '', self::DESIGN_FOUNDATION, true) && $agent !== 'frontend' => 'The user chose this UI design for the project. Plan or set up its foundation (fonts, theme tokens, light and dark mode) so every screen can follow it; the Frontend Developer builds the screens.',
                    default => 'Build the UI to this design reference: match its layout, spacing, colours, typography and components. Follow it for every screen you add or change; keep the rest of the app as it is unless the request says otherwise.',
                };
                $parts[] = "## UI design template: {$t->code} ({$t->name})\n$how"
                    .($body !== '' ? "\n\n<design>\n".Str::limit($body, self::MAX_CHARS)."\n</design>" : '')
                    .($images ? "\n\nDesign reference images (open each one):\n".implode("\n", array_map(fn ($p) => "- $p", $images)) : '');

                continue;
            }
            $how = $assigned
                ? "Write this step's document in the structure of this template"
                : "The request asks for the {$t->code}. Where this step produces it, write it in the structure of this template";
            $where = ! $assigned && $writesFiles ? ' Save it as docs/'.Str::upper($t->code).'.md unless the request names another place.' : '';
            $parts[] = "## Document template: {$t->code} ({$t->name})\n"
                ."$how: keep its headings and their order, fill every section, and write \"N/A\" with a one-line reason where a section does not apply. "
                .'Replace placeholder and instruction text; do not copy it. Keep any markers your task asks for (story headings, COMPLEXITY, verdict lines).'.$where
                ."\n\n<template>\n".Str::limit($body, self::MAX_CHARS)."\n</template>"
                .($images ? "\n\nImages that belong to this template (open each one):\n".implode("\n", array_map(fn ($p) => "- $p", $images)) : '');
        }

        return implode("\n\n", $parts);
    }

    /** Project-relative paths of the template images this step's agent should open (for engines that take image files). */
    public function imagesFor(WorkRequest $request, array $step): array
    {
        return array_merge(...array_map(fn ($x) => $this->projectImages($request->project, $x['template']), $this->forStep($request, $step)) ?: [[]]);
    }

    /** Copies a template's images into the project's .aiw/templates/<CODE>/ (agents work inside the project folder). */
    public function projectImages(Project $project, DocTemplate $t): array
    {
        $paths = [];
        $dir = self::PROJECT_DIR.'/'.preg_replace('/[^A-Za-z0-9_-]/', '', $t->code);
        foreach ((array) $t->images as $name) {
            $src = $this->imagePath($name);
            if (! $src) {
                continue;
            }
            $dest = rtrim($project->path, '/')."/$dir/$name";
            if (! is_file($dest)) {
                File::ensureDirectoryExists(dirname($dest));
                File::copy($src, $dest);
            }
            $paths[] = "$dir/$name";
        }

        return $paths;
    }

    public function storeImage(UploadedFile $file): string
    {
        File::ensureDirectoryExists($this->imageDir());
        $name = Str::lower(Str::random(24)).'.'.strtolower($file->extension() ?: 'png');
        $file->move($this->imageDir(), $name);

        return $name;
    }

    public function imagePath(string $name): ?string
    {
        $file = $this->imageDir()."/$name";

        return preg_match(self::IMAGE_NAME, $name) && is_file($file) ? $file : null;
    }

    public function deleteImages(array $names): void
    {
        foreach ($names as $name) {
            if ($file = $this->imagePath($name)) {
                File::delete($file);
            }
        }
    }

    private function imageDir(): string
    {
        return storage_path('app/doc-templates');
    }

    /** "FSD" as a word (any case), or the full name. */
    public function mentions(string $text, DocTemplate $t): bool
    {
        return (bool) preg_match('/(?<![\w-])'.preg_quote($t->code, '/').'s?(?![\w-])/i', $text)
            || Str::contains($text, $t->name, ignoreCase: true);
    }

    /** Text of an uploaded template: markdown or text as is, Word (.docx) converted to markdown. */
    public function import(UploadedFile $file): array
    {
        $ext = Str::lower($file->getClientOriginalExtension());
        $body = $ext === 'docx' ? $this->docxToMarkdown($file->getRealPath()) : (string) file_get_contents($file->getRealPath());
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') {
            throw new RuntimeException('The file has no text Ghost can read.');
        }
        $name = Str::of(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))->replace(['_', '-'], ' ')->squish()->toString();

        return ['name' => Str::limit($name, 120, ''), 'body' => $body, 'source' => $file->getClientOriginalName()];
    }

    /** Headings (Heading 1-6, Title), list items and tables from word/document.xml; layout is dropped. */
    public function docxToMarkdown(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true || ($xml = $zip->getFromName('word/document.xml')) === false) {
            throw new RuntimeException('This is not a Word (.docx) file Ghost can read.');
        }
        $zip->close();

        $doc = new \DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $x = new \DOMXPath($doc);
        $x->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $lines = [];
        $body = $x->query('//w:body')->item(0);
        foreach ($body?->childNodes ?? [] as $node) {
            if ($node->localName === 'p') {
                $lines[] = $this->paragraph($x, $node);
            } elseif ($node->localName === 'tbl') {
                $rows = [];
                foreach ($x->query('./w:tr', $node) as $tr) {
                    $cells = [];
                    foreach ($x->query('./w:tc', $tr) as $tc) {
                        $cells[] = str_replace('|', '\|', trim(implode(' ', array_map(fn ($p) => $this->text($x, $p), iterator_to_array($x->query('.//w:p', $tc))))));
                    }
                    $rows[] = '| '.implode(' | ', $cells).' |';
                    if (count($rows) === 1) {
                        $rows[] = '|'.str_repeat(' --- |', count($cells));
                    }
                }
                $lines[] = implode("\n", $rows);
            }
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n\n", array_filter($lines, fn ($l) => $l !== ''))));
    }

    private function paragraph(\DOMXPath $x, \DOMNode $p): string
    {
        $text = $this->text($x, $p);
        if ($text === '') {
            return '';
        }
        $style = (string) $x->query('./w:pPr/w:pStyle/@w:val', $p)->item(0)?->nodeValue;
        if (preg_match('/^(?:Heading|heading)\s*([1-6])$/', $style, $m)) {
            return str_repeat('#', (int) $m[1]).' '.$text;
        }
        if ($style === 'Title') {
            return '# '.$text;
        }
        if ($x->query('./w:pPr/w:numPr', $p)->length || Str::startsWith($style, 'List')) {
            return '- '.$text;
        }

        return $text;
    }

    private function text(\DOMXPath $x, \DOMNode $p): string
    {
        $out = '';
        foreach ($x->query('.//w:t|.//w:tab|.//w:br', $p) as $n) {
            $out .= $n->localName === 't' ? $n->nodeValue : ($n->localName === 'tab' ? "\t" : "\n");
        }

        return trim($out);
    }
}

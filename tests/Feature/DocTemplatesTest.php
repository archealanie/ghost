<?php

namespace Tests\Feature;

use App\Models\DocTemplate;
use App\Models\Project;
use App\Models\WorkRequest;
use Illuminate\Http\UploadedFile;
use Tests\Support\WorkflowTestCase;
use ZipArchive;

/** BRD, FSD, DFS...: templates the agents follow when they write documents. */
class DocTemplatesTest extends WorkflowTestCase
{
    private const BRD = "# Business Requirements Document\n## 1. Executive summary\n## 2. Business objectives\n## 3. Stakeholders";

    private function prompt(int $id, string $step): string
    {
        return (string) WorkRequest::find($id)->runs()->where('step', $step)->value('prompt');
    }

    public function test_you_can_add_edit_and_delete_templates(): void
    {
        $id = $this->postJson('/api/templates', ['code' => 'brd', 'name' => 'Business Requirements Document', 'use_for' => ['brief'], 'body' => self::BRD])
            ->assertCreated()
            ->assertJsonPath('data.code', 'BRD')
            ->json('data.id');

        // Same code twice in the same place is refused; a project may have its own.
        $this->postJson('/api/templates', ['code' => 'BRD', 'name' => 'Again', 'use_for' => [], 'body' => self::BRD])->assertJsonValidationErrors(['code']);
        $this->postJson('/api/templates', ['project_id' => $this->project->id, 'code' => 'BRD', 'name' => 'Our BRD', 'use_for' => [], 'body' => self::BRD])->assertCreated();
        $this->postJson('/api/templates', ['code' => 'no spaces', 'name' => 'x', 'use_for' => ['deploy'], 'body' => 'short'])->assertJsonValidationErrors(['code', 'name', 'use_for.0', 'body']);

        $this->putJson("/api/templates/$id", ['code' => 'BRD', 'name' => 'BRD v2', 'use_for' => ['brief', 'docs'], 'body' => self::BRD])->assertOk()->assertJsonPath('data.use_for', ['brief', 'docs']);
        $this->getJson("/api/templates?project_id={$this->project->id}")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('steps.prd', 'PRD and stories (Business Analyst, new project)');
        $this->getJson('/api/templates')->assertJsonCount(1, 'data');

        $this->deleteJson("/api/templates/$id")->assertNoContent();
        $this->assertSame(1, DocTemplate::count());
    }

    public function test_an_assigned_template_shapes_that_step_only(): void
    {
        DocTemplate::create(['code' => 'BRD', 'name' => 'Business Requirements Document', 'use_for' => ['brief'], 'body' => self::BRD]);
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add CSV export of orders', 'type' => 'feature', 'phases' => ['brief', 'implement']])->json('data.id');
        $this->approve('plan');

        $this->assertStringContainsString('## Document template: BRD (Business Requirements Document)', $this->prompt($id, 'brief'));
        $this->assertStringContainsString('## 2. Business objectives', $this->prompt($id, 'brief'));
        $this->assertStringNotContainsString('Document template', $this->prompt($id, 'implement'));
    }

    public function test_a_request_that_names_a_template_gets_it_and_a_project_template_wins(): void
    {
        DocTemplate::create(['code' => 'FSD', 'name' => 'Functional Specification', 'use_for' => [], 'body' => "# Shared FSD\n## Scope\n## Functions"]);
        DocTemplate::create(['project_id' => $this->project->id, 'code' => 'FSD', 'name' => 'Functional Specification', 'use_for' => [], 'body' => "# ETAP FSD\n## Scope\n## Screens"]);
        DocTemplate::create(['project_id' => Project::create(['name' => 'other', 'path' => $this->dir.'-x'])->id, 'code' => 'DFS', 'name' => 'Detailed Functional Spec', 'use_for' => ['brief'], 'body' => "# Other project only\n## A\n## B"]);
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Add CSV export and write the fsd for it', 'type' => 'feature', 'phases' => ['brief', 'implement']])->json('data.id');
        $this->approve('plan');

        $brief = $this->prompt($id, 'brief');
        $this->assertStringContainsString('The request asks for the FSD', $brief);
        $this->assertStringContainsString('# ETAP FSD', $brief);
        $this->assertStringNotContainsString('# Shared FSD', $brief);
        $this->assertStringNotContainsString('Other project only', $brief);
        // The developer does not write documents.
        $this->assertStringNotContainsString('Document template', $this->prompt($id, 'implement'));
    }

    public function test_a_word_template_is_read_as_markdown(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Functional Spec</w:t></w:r></w:p>'
            .'<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr><w:r><w:t>1. Scope</w:t></w:r></w:p>'
            .'<w:p><w:r><w:t xml:space="preserve">Describe the </w:t></w:r><w:r><w:t>scope.</w:t></w:r></w:p>'
            .'<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/></w:numPr></w:pPr><w:r><w:t>In scope</w:t></w:r></w:p>'
            .'<w:tbl><w:tr><w:tc><w:p><w:r><w:t>ID</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Requirement</w:t></w:r></w:p></w:tc></w:tr>'
            .'<w:tr><w:tc><w:p><w:r><w:t>FR-1</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>...</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            .'</w:body></w:document>';
        $path = $this->dir.'/FSD_template.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        $this->post('/api/templates/import', ['file' => new UploadedFile($path, 'FSD_template.docx', null, null, true)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.name', 'FSD template')
            ->assertJsonPath('data.body', "# Functional Spec\n\n## 1. Scope\n\nDescribe the scope.\n\n- In scope\n\n| ID | Requirement |\n| --- | --- |\n| FR-1 | ... |");

        $this->post('/api/templates/import', ['file' => UploadedFile::fake()->create('spec.pdf', 10)], ['Accept' => 'application/json'])->assertJsonValidationErrors(['file']);
    }

    public function test_a_ui_design_template_guides_frontend_work_and_review_with_its_images(): void
    {
        $name = $this->post('/api/templates/images', ['image' => UploadedFile::fake()->createWithContent('dashboard.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.name');
        $this->get("/api/templates/images/$name")->assertOk();

        $this->postJson('/api/templates', ['kind' => 'design', 'code' => 'ui-kit', 'name' => 'ETAP UI kit', 'use_for' => ['frontend', 'review'], 'body' => null, 'images' => [$name]])
            ->assertCreated()->assertJsonPath('data.kind', 'design')->assertJsonPath('data.images', [$name]);
        // Design targets are not document steps, and the reverse.
        $this->postJson('/api/templates', ['kind' => 'design', 'code' => 'X', 'name' => 'Bad', 'use_for' => ['prd'], 'body' => 'Colours: blue and white only.'])->assertJsonValidationErrors(['use_for.0']);
        $this->postJson('/api/templates', ['code' => 'Y', 'name' => 'Bad', 'use_for' => ['frontend'], 'body' => 'Colours: blue and white only.'])->assertJsonValidationErrors(['use_for.0']);
        $this->postJson('/api/templates', ['kind' => 'design', 'code' => 'Z', 'name' => 'Bad', 'use_for' => [], 'images' => ['nope.png']])->assertJsonValidationErrors(['images.0']);

        $this->fakeAgents();
        $this->project->update(['suggest_git' => false]); // no handoff card: each request completes and frees the project
        $this->project->update(['ui_template' => 'UI-KIT']); // saved UI designs apply only to a project that chose one
        $ui = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Restyle the orders page header', 'type' => 'adjustment', 'phases' => ['implement', 'review']])->json('data.id');
        $api = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Speed up the orders query', 'type' => 'adjustment', 'phases' => ['implement']])->json('data.id');

        $implement = $this->prompt($ui, 'implement');
        $this->assertStringContainsString('## UI design template: UI-KIT (ETAP UI kit)', $implement);
        $this->assertStringContainsString("- .aiw/templates/UI-KIT/$name", $implement);
        $this->assertFileExists($this->dir."/.aiw/templates/UI-KIT/$name");
        $this->assertStringContainsString('check it against this design reference', $this->prompt($ui, 'review'));
        $this->assertStringNotContainsString('UI design template', $this->prompt($api, 'implement'));

        // Deleting the template deletes its stored image.
        $this->deleteJson('/api/templates/'.DocTemplate::firstWhere('code', 'UI-KIT')->id)->assertNoContent();
        $this->get("/api/templates/images/$name")->assertNotFound();
    }
}

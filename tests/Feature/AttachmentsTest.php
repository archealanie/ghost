<?php

namespace Tests\Feature;

use App\Models\WorkRequest;
use Illuminate\Http\UploadedFile;
use Tests\Support\WorkflowTestCase;

/** Reference images pasted into a request: stored in the project, opened by every agent. */
class AttachmentsTest extends WorkflowTestCase
{
    private function png(string $name = 'ref.png'): UploadedFile
    {
        // A real 1x1 PNG, so the type check looks at actual image bytes.
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function upload(): string
    {
        return $this->post("/api/projects/{$this->project->id}/attachments", ['image' => $this->png()], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.path');
    }

    public function test_an_image_is_stored_in_the_project_and_can_be_shown(): void
    {
        $path = $this->upload();

        $this->assertMatchesRegularExpression('#^\.aiw/attachments/\d{8}-\d{6}-[a-z0-9]{6}-ref\.png$#', $path);
        $this->assertFileExists("{$this->dir}/$path");
        $this->get("/api/projects/{$this->project->id}/attachments/".basename($path))->assertOk();
        $this->get("/api/projects/{$this->project->id}/attachments/..%2F..%2F.env")->assertNotFound();
    }

    public function test_the_old_image_field_still_takes_only_images(): void
    {
        $this->post("/api/projects/{$this->project->id}/attachments", ['image' => UploadedFile::fake()->createWithContent('notes.txt', 'hello')], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('image');
    }

    public function test_documents_are_accepted_and_a_word_file_gets_a_markdown_copy(): void
    {
        $url = "/api/projects/{$this->project->id}/attachments";
        foreach (['spec.md' => "# Spec\n- one", 'notes.txt' => 'plain notes', 'data.json' => '{"a": 1}', 'brief.pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"] as $name => $body) {
            $this->post($url, ['file' => UploadedFile::fake()->createWithContent($name, $body)], ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('data.kind', 'document')->assertJsonPath('data.original', $name);
        }

        $docx = $this->dir.'/Requirements v2.docx';
        $zip = new \ZipArchive;
        $zip->open($docx, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Login</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $res = $this->post($url, ['file' => new UploadedFile($docx, 'Requirements v2.docx', null, null, true)], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringEndsWith('-requirements-v2.docx', $res->json('data.path'));
        $this->assertSame('# Login', file_get_contents("{$this->dir}/".$res->json('data.text')));

        // Wrong type, or content that does not match the name.
        $this->post($url, ['file' => UploadedFile::fake()->createWithContent('run.sh', 'echo hi')], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
        // Real files, so the type is read from the content (a fake upload guesses it from the name).
        file_put_contents($fake = $this->dir.'/fake.pdf', 'not a pdf');
        $this->post($url, ['file' => new UploadedFile($fake, 'fake.pdf', null, null, true)], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
        file_put_contents($photo = $this->dir.'/photo.json', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->post($url, ['file' => new UploadedFile($photo, 'photo.json', null, null, true)], ['Accept' => 'application/json'])->assertJsonValidationErrors('file');
    }

    public function test_agents_are_told_to_read_attached_documents_and_only_images_go_to_codex_as_images(): void
    {
        $url = "/api/projects/{$this->project->id}/attachments";
        $spec = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('spec.md', '# Spec')], ['Accept' => 'application/json'])->json('data.path');
        $image = $this->upload();
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Build what the spec says', 'type' => 'adjustment', 'phases' => ['implement', 'review'], 'attachments' => [$spec, $image]])
            ->assertCreated()->json('data.id');

        $prompt = WorkRequest::find($id)->runs()->where('step', 'implement')->value('prompt');
        $this->assertStringContainsString("## Attached files\nThe user attached these files as reference", $prompt);
        $this->assertStringContainsString("- $spec", $prompt);
        $this->assertStringContainsString('## Reference images', $prompt);
        $codex = collect($this->calls)->firstWhere('bin', 'codex')['cmd'];
        $this->assertContains("--image={$this->dir}/$image", $codex);
        $this->assertNotContains("--image={$this->dir}/$spec", $codex);
    }

    public function test_every_agent_is_told_to_open_the_images_and_codex_gets_them_as_files(): void
    {
        $path = $this->upload();
        $this->fakeAgents();

        $id = $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Make the list look like this', 'type' => 'adjustment', 'phases' => ['implement', 'review'], 'attachments' => [$path]])
            ->assertCreated()->assertJsonPath('data.attachments', [$path])->json('data.id');

        foreach (WorkRequest::find($id)->runs as $run) {
            $this->assertStringContainsString("## Reference images\nThe user attached these images as reference.", $run->prompt);
            $this->assertStringContainsString("- $path", $run->prompt);
        }
        $codex = collect($this->calls)->firstWhere('bin', 'codex')['cmd'];
        $this->assertContains("--image={$this->dir}/$path", $codex);
        $this->assertStringContainsString('Make the list look like this', end($codex)); // the prompt is still last
    }

    public function test_an_image_that_is_not_there_is_refused(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Like this', 'type' => 'adjustment', 'attachments' => ['.aiw/attachments/missing.png']])
            ->assertJsonValidationErrors('attachments');
        $this->postJson("/api/projects/{$this->project->id}/requests", ['body' => 'Like this', 'type' => 'adjustment', 'attachments' => ['../../etc/passwd']])
            ->assertJsonValidationErrors('attachments');
    }
}

<?php

namespace Tests\Feature\Tenders;

use App\Enums\DocumentHistoryEvent;
use App\Models\Attachment;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderFiles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tender documents (review §1.7): types and size checked on the server, ≤ 20 per tender, logged with name + size, a
 * final tender read-only except an admin delete with a reason, download only through the CRM route with the tender's
 * visibility, always as an attachment.
 */
class TenderFilesTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        Storage::fake('local');
    }

    private function files(): TenderFiles
    {
        return app(TenderFiles::class);
    }

    public function test_an_editor_uploads_allowed_types_to_the_private_disk_and_it_is_logged(): void
    {
        $tender = $this->newTender();

        $pdf = $this->files()->upload($tender, UploadedFile::fake()->create('Texnik topshiriq.pdf', 300, 'application/pdf'), $this->salesManager);
        $this->files()->upload($tender, UploadedFile::fake()->create('smeta.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), $this->salesManager);
        $this->files()->upload($tender, UploadedFile::fake()->create('hujjatlar.zip', 50, 'application/zip'), $this->salesManager);
        $this->files()->upload($tender, UploadedFile::fake()->image('skan.jpg'), $this->salesManager);

        $this->assertStringStartsWith('tenders/'.$tender->id.'/', $pdf->path);
        Storage::disk('local')->assertExists($pdf->path);
        $this->assertSame(4, $tender->attachments()->count());
        $added = $tender->statusHistory()->where('event', DocumentHistoryEvent::FileAdded)->first();
        $this->assertSame('Texnik topshiriq.pdf', $added->meta['name']);
        $this->assertSame(300 * 1024, $added->meta['size']);
    }

    public function test_wrong_types_a_mismatched_mime_big_files_and_the_21st_file_are_refused(): void
    {
        $tender = $this->newTender();

        $this->assertRefused(fn () => $this->files()->upload($tender, UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload'), $this->salesManager));
        $this->assertRefused(fn () => $this->files()->upload($tender, UploadedFile::fake()->create('fake.pdf', 10, 'text/html'), $this->salesManager));
        $this->assertRefused(fn () => $this->files()->upload($tender, UploadedFile::fake()->create('big.pdf', 20 * 1024 + 1, 'application/pdf'), $this->salesManager));

        for ($i = 0; $i < 20; $i++) {
            $this->files()->upload($tender, UploadedFile::fake()->create("f{$i}.pdf", 1, 'application/pdf'), $this->salesManager);
        }

        $this->assertRefused(fn () => $this->files()->upload($tender, UploadedFile::fake()->create('f21.pdf', 1, 'application/pdf'), $this->salesManager));
        $this->assertSame(20, $tender->attachments()->count());
        $this->assertCount(20, Storage::disk('local')->files('tenders/'.$tender->id));
    }

    public function test_delete_is_logged_with_name_and_size_and_removes_the_file(): void
    {
        $tender = $this->newTender();
        $file = $this->files()->upload($tender, UploadedFile::fake()->create('ariza.docx', 12, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), $this->salesManager);

        $this->files()->delete($tender, $file, $this->salesManager);

        $this->assertNull(Attachment::find($file->id));
        Storage::disk('local')->assertMissing($file->path);
        $this->assertEquals(['name' => 'ariza.docx', 'size' => 12 * 1024], $tender->statusHistory()->where('event', DocumentHistoryEvent::FileDeleted)->sole()->meta);
    }

    public function test_a_final_tender_is_read_only_except_an_admin_delete_with_a_reason(): void
    {
        $tender = $this->newTender();
        $file = $this->files()->upload($tender, UploadedFile::fake()->create('ariza.pdf', 12, 'application/pdf'), $this->salesManager);
        $this->tenders()->cancel($tender, $this->salesManager, 'Lot bekor qilindi');
        $tender = $tender->fresh();

        $this->assertRefused(fn () => $this->files()->upload($tender, UploadedFile::fake()->create('yangi.pdf', 1, 'application/pdf'), $this->salesManager));

        try {
            $this->files()->delete($tender, $file, $this->salesManager, 'xato');
            $this->fail('A sales manager deleted a file of a final tender.');
        } catch (AuthorizationException) {
        }

        $this->assertRefused(fn () => $this->files()->delete($tender, $file, $this->admin));
        $this->files()->delete($tender, $file, $this->admin, 'Notoʻgʻri fayl');
        $this->assertSame('Notoʻgʻri fayl', $tender->statusHistory()->where('event', DocumentHistoryEvent::FileDeleted)->sole()->comment);
    }

    public function test_download_is_an_attachment_behind_the_tenders_visibility(): void
    {
        $tender = $this->newTender();
        $file = $this->files()->upload($tender, UploadedFile::fake()->create('Texnik topshiriq.pdf', 3, 'application/pdf'), $this->salesManager);
        $url = route('crm.tenders.files.show', [$tender->id, $file->id]);

        $response = $this->actingAs($this->salesManager)->get($url);
        $response->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->actingAs($this->admin)->get($url)->assertOk();
        $this->actingAs($this->otherManager)->get($url)->assertNotFound();
        $this->actingAs($this->operator)->get($url)->assertNotFound();
        $this->actingAs($this->finance)->get($url)->assertNotFound();

        // Another tender's file through this tender's URL.
        $other = $this->newTender(['external_ref' => '1']);
        $this->actingAs($this->salesManager)->get(route('crm.tenders.files.show', [$other->id, $file->id]))->assertNotFound();
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (TransitionNotAllowed) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The action was not refused.');
    }
}

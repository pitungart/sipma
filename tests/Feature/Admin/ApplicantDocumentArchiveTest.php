<?php

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Enums\LoaStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\StudentResource\Pages\ListApplicants;
use App\Filament\Admin\Resources\StudentResource\Pages\ViewApplicant;
use App\Models\Student;
use App\Models\User;
use App\Support\ApplicantDocumentArchive;
use App\Workflow\StudentWorkflow;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Workflow\WorkflowTestCase;
use ZipArchive;

/**
 * Rapat KUI 1 Desember 2026: berkas pendaftar diunduh sekaligus sebagai ZIP (per pendaftar dan
 * massal dari daftar pendaftar).
 */
class ApplicantDocumentArchiveTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * Pendaftar dengan dua dokumen, bukti bayar, dan LOA.
     */
    private function withFiles(string $name = 'Mona Miha', ?string $registration = 'SIPMA/0001/XII/26'): Student
    {
        $student = $this->student();
        $student->forceFill(['full_name' => $name, 'registration_number' => $registration])->saveQuietly();

        $workflow = app(StudentWorkflow::class);
        $workflow->uploadDocument($student, DocumentType::Passport, $this->file(DocumentType::Passport));
        $workflow->uploadDocument($student, DocumentType::Photo, $this->file(DocumentType::Photo));

        Storage::disk('local')->put("proofs/{$student->id}.pdf", 'proof');
        $student->payment()->create(['items' => [], 'amount' => 1, 'status' => PaymentStatus::Pending, 'proof_file' => "proofs/{$student->id}.pdf"]);

        Storage::disk('local')->put("loas/{$student->id}.pdf", 'loa');
        $student->loa()->create(['loa_number' => 'B/'.uniqid().'/UN14.I/TM.00.09/2026', 'file_path' => "loas/{$student->id}.pdf", 'status' => LoaStatus::Uploaded, 'issued_at' => now()]);

        return $student->fresh();
    }

    /**
     * @return list<string>
     */
    private function zipEntries(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        // Di tes respons tidak benar-benar terkirim, jadi deleteFileAfterSend() tidak berjalan
        unlink($path);

        return $names;
    }

    public function test_entries_are_ordered_like_the_documents_tab_with_readable_names(): void
    {
        $this->actingAs($this->superAdmin());
        $student = $this->withFiles();

        $photo = sprintf('%02d %s.jpg', array_search(DocumentType::Photo, DocumentType::cases(), true) + 1, DocumentType::Photo->getLabel());
        $passport = sprintf('%02d %s.pdf', array_search(DocumentType::Passport, DocumentType::cases(), true) + 1, DocumentType::Passport->getLabel());

        $this->assertSame(
            [$photo, $passport, __('admin.applicant.archive.payment_proof').'.pdf', 'LOA.pdf'],
            array_keys(ApplicantDocumentArchive::entries($student->load(['documents', 'payment', 'loa'])))
        );

        // "/" di nomor pendaftaran tidak boleh membentuk folder di nama unduhan
        $this->assertSame('Dokumen-sipma-0001-xii-26-mona-miha.zip', ApplicantDocumentArchive::studentFilename($student));
    }

    public function test_super_admin_downloads_one_applicant_as_zip_and_the_link_is_single_use(): void
    {
        $admin = $this->superAdmin();
        $student = $this->withFiles();

        Livewire::actingAs($admin)
            ->test(ViewApplicant::class, ['record' => $student->getRouteKey()])
            ->assertActionVisible('downloadDocuments')
            ->callAction('downloadDocuments');

        $token = array_key_first(session('applicant_document_archives'));
        $url = route('files.applicant-documents', ['token' => $token]);

        $response = $this->actingAs($admin)->get($url);
        $response->assertOk()->assertDownload('Dokumen-sipma-0001-xii-26-mona-miha.zip');

        $entries = $this->zipEntries($response->baseResponse->getFile()->getPathname());
        $this->assertCount(4, $entries);
        $this->assertContains('LOA.pdf', $entries);
        $this->assertTrue(collect($entries)->every(fn (string $entry): bool => ! str_contains($entry, '/')));

        $this->actingAs($admin)->get($url)->assertNotFound();
    }

    public function test_bulk_download_puts_each_applicant_in_its_own_folder(): void
    {
        $admin = $this->superAdmin();
        $mona = $this->withFiles();
        $budi = $this->withFiles('Budi', 'SIPMA/0002/XII/26');
        $empty = $this->student();

        Livewire::actingAs($admin)
            ->test(ListApplicants::class)
            ->callTableBulkAction('downloadDocuments', [$mona, $budi, $empty]);

        $token = array_key_first(session('applicant_document_archives'));
        $response = $this->actingAs($admin)->get(route('files.applicant-documents', ['token' => $token]));
        $response->assertOk();

        $folders = collect($this->zipEntries($response->baseResponse->getFile()->getPathname()))
            ->map(fn (string $entry): string => strstr($entry, '/', true))
            ->unique()->sort()->values()->all();

        $this->assertSame(['SIPMA-0001-XII-26 - Mona Miha', 'SIPMA-0002-XII-26 - Budi'], $folders);
    }

    public function test_bulk_download_of_applicants_without_files_only_warns(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(ListApplicants::class)
            ->callTableBulkAction('downloadDocuments', [$this->student()])
            ->assertNotified(__('admin.applicant.archive.nothing'));

        $this->assertEmpty(session('applicant_document_archives', []));
    }

    public function test_faculty_admin_has_no_zip_and_cannot_use_a_link(): void
    {
        $student = $this->withFiles();
        $facultyAdmin = User::factory()->create(['role' => UserRole::Admin, 'faculty_id' => $student->program->faculty_id]);

        Livewire::actingAs($facultyAdmin)
            ->test(ListApplicants::class)
            ->assertTableBulkActionHidden('downloadDocuments');

        // Tautan yang dibuat di sesi Admin Fakultas sendiri tetap tidak berisi berkas yang tak boleh dibuka
        $this->actingAs($facultyAdmin);
        $url = ApplicantDocumentArchive::prepare([$student->id], folders: false, filename: 'x.zip');
        $this->get($url)->assertForbidden();
    }
}

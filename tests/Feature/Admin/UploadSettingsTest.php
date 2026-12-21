<?php

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Enums\UserRole;
use App\Filament\Admin\Pages\UploadSettings;
use App\Models\Faculty;
use App\Models\Setting;
use App\Models\User;
use App\Support\DocumentRules;
use App\Support\UploadLimits;
use App\Workflow\StudentWorkflow;
use App\Workflow\SubmissionChecklist;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Workflow\WorkflowTestCase;

/**
 * Sistem → Unggahan berkas: hanya Super Admin; batas per jenis dokumen (pilihan cepat atau Custom)
 * langsung dipakai validasi unggah.
 */
class UploadSettingsTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_only_super_admin_opens_and_saves_upload_limits(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']);
        $facultyAdmin = User::factory()->create(['role' => UserRole::Admin, 'faculty_id' => $faculty->id]);
        $this->actingAs($facultyAdmin)->get(UploadSettings::getUrl())->assertForbidden();

        $this->actingAs($this->superAdmin())->get(UploadSettings::getUrl())->assertOk()->assertSee(DocumentType::Transcript->getLabel());

        Livewire::test(UploadSettings::class)
            ->assertFormSet(['photo.preset' => '1024', 'payment_proof.preset' => '2048', 'mou.preset' => '5120'])
            ->fillForm(['photo' => ['preset' => 'custom', 'kb' => 50], 'mou' => ['preset' => 'custom', 'kb' => 99999]])
            ->call('save')
            ->assertHasFormErrors(['photo.kb' => 'min', 'mou.kb' => 'max']);
        $this->assertSame(1024, UploadLimits::document(DocumentType::Photo));

        // Pilihan cepat untuk satu jenis, Custom untuk jenis lain; isian Custom diabaikan bila tidak dipilih
        Livewire::test(UploadSettings::class)
            ->fillForm([
                'photo' => ['preset' => '300', 'kb' => 50],
                'passport' => ['preset' => 'custom', 'kb' => 1536],
                'payment_proof' => ['preset' => '5120'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(300, UploadLimits::document(DocumentType::Photo));
        $this->assertSame(1536, UploadLimits::document(DocumentType::Passport));
        $this->assertSame(1024, UploadLimits::document(DocumentType::Declaration));
        $this->assertSame(5120, UploadLimits::paymentProof());
        $this->assertStringContainsString('1.5 MB', DocumentType::Passport->hint());

        // Nilai di luar pilihan cepat tampil sebagai Custom saat halaman dibuka lagi
        Livewire::test(UploadSettings::class)
            ->assertFormSet(['photo.preset' => '300', 'passport.preset' => 'custom', 'passport.kb' => 1536]);
    }

    public function test_super_admin_sets_required_and_file_types_with_defaults_and_locks(): void
    {
        $this->actingAs($this->superAdmin());

        // Bawaan sama dengan aturan sebelumnya
        Livewire::test(UploadSettings::class)
            ->assertFormSet([
                'photo.required' => true, 'photo.formats' => ['jpg', 'png'],
                'declaration.required' => true, 'declaration.formats' => ['pdf', 'jpg', 'png'],
                'transcript.required' => false,
            ])
            ->fillForm([
                'declaration' => ['required' => false, 'formats' => ['pdf']],
                'transcript' => ['required' => true, 'formats' => ['pdf', 'png']],
                // Dikunci: Foto & Paspor tetap wajib, Foto tidak bisa PDF, "Dokumen lain" tetap opsional
                'photo' => ['required' => false, 'formats' => ['pdf', 'png']],
                'passport' => ['required' => false],
                'other' => ['required' => true],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(DocumentType::Declaration->isRequired());
        $this->assertSame(['pdf'], DocumentType::Declaration->extensions());
        $this->assertTrue(DocumentType::Transcript->isRequired());
        $this->assertSame(['pdf', 'png'], DocumentType::Transcript->extensions());
        $this->assertTrue(DocumentType::Photo->isRequired());
        $this->assertSame(['png'], DocumentType::Photo->extensions());
        $this->assertTrue(DocumentType::Passport->isRequired());
        $this->assertFalse(DocumentType::Other->isRequired());
        $this->assertContains(DocumentType::Transcript, DocumentType::required());
        $this->assertContains(DocumentType::Declaration, DocumentType::optional());
        $this->assertNotContains(DocumentType::Other, DocumentType::optional());
        $this->assertStringContainsString('PDF, PNG', DocumentType::Transcript->hint());

        // Minimal satu jenis berkas
        Livewire::test(UploadSettings::class)
            ->fillForm(['transcript' => ['formats' => []]])
            ->call('save')
            ->assertHasFormErrors(['transcript.formats' => 'required']);
    }

    public function test_rules_apply_to_the_submission_checklist_and_upload_validation(): void
    {
        $student = $this->student();
        $workflow = app(StudentWorkflow::class);

        DocumentRules::save([
            DocumentType::Transcript->value => ['required' => true, 'formats' => ['pdf']],
            DocumentType::Declaration->value => ['required' => false, 'formats' => ['pdf', 'jpg', 'png']],
        ]);

        $missing = SubmissionChecklist::for($student)->missing()->pluck('key');
        $this->assertContains('transcript', $missing);
        $this->assertNotContains('declaration', $missing);

        // Format yang tidak dipilih ditolak saat unggah
        $this->expectException(ValidationException::class);
        $workflow->uploadDocument($student, DocumentType::Transcript, UploadedFile::fake()->image('transcript.png'));
    }

    public function test_legacy_single_document_limit_applies_to_unset_document_types(): void
    {
        Setting::create(['key' => 'upload_max_kb.document', 'value' => '500']);
        UploadLimits::save([DocumentType::Photo->value => 300]);

        $this->assertSame(300, UploadLimits::document(DocumentType::Photo));
        $this->assertSame(500, UploadLimits::document(DocumentType::Declaration));
        $this->assertSame(UploadLimits::PAYMENT_PROOF_DEFAULT, UploadLimits::paymentProof());
    }
}

<?php

namespace App\Filament\Admin\Resources\StudentResource\Pages;

use App\Enums\AccountProvision;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\PaymentStatus;
use App\Enums\StudentStatus;
use App\Filament\Admin\Resources\AcademicStudentResource;
use App\Filament\Admin\Resources\StudentResource;
use App\Filament\Support\FilePreview;
use App\Filament\Support\FormModal;
use App\Filament\Support\TemplateDownload;
use App\Models\Document;
use App\Models\Payment;
use App\Models\Student;
use App\Support\ActivityDescriber;
use App\Support\ApplicantDetails;
use App\Support\ApplicantDocumentArchive;
use App\Support\FileTemplates;
use App\Support\Rupiah;
use App\Support\UploadLimits;
use App\Workflow\OfficialNumber;
use App\Workflow\StudentWorkflow;
use App\Workflow\WorkflowException;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;

/**
 * Detail pendaftar (halaman penuh): garis waktu + tab Profil · Dokumen · Pembayaran · Riwayat.
 * Aksi kepala mengikuti StudentWorkflow (UC-16–UC-18, UC-26); dokumen & pembayaran hanya untuk
 * pemegang ability `verify` — Admin Fakultas melihat data ringkas saja (keputusan 6 Oktober 2026).
 *
 * @property Student $record
 */
class ViewApplicant extends ViewRecord
{
    protected static string $resource = StudentResource::class;

    protected static string $view = 'filament.admin.applicants.view';

    public function getTitle(): string|Htmlable
    {
        return $this->record->full_name;
    }

    public function getSubheading(): ?string
    {
        return collect([$this->record->registration_number, $this->record->passport_number, $this->record->program?->name, $this->record->agent?->company_name ?? __('admin.dashboard.source_self')])
            ->filter()
            ->implode(' · ');
    }

    /**
     * @return array<int|string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            __('admin.groups.admissions'),
            StudentResource::getUrl() => StudentResource::getPluralModelLabel(),
            $this->record->full_name,
        ];
    }

    public function canVerify(): bool
    {
        return Gate::allows('verify', $this->record);
    }

    // ── Aksi status (kepala halaman) ─────────────────────────────────────────

    protected function getHeaderActions(): array
    {
        $visibleWhen = fn (StudentStatus ...$statuses): Closure => fn (): bool => $this->canVerify()
            && in_array($this->record->status, $statuses, true);

        return [
            // Sudah menerima LOA: tahap berikutnya (aktivasi, visa, KTM, rubrik) ada di Mahasiswa Asing
            Action::make('viewAcademic')
                ->label(__('admin.applicant.actions.view_academic'))
                ->icon('lucide-graduation-cap')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status->isAccepted() && AcademicStudentResource::canViewAny())
                ->url(fn (): string => AcademicStudentResource::getUrl('view', ['record' => $this->record])),

            // Atas nama pendaftar (keputusan #6): ubah data & ajukan selama draf / perlu revisi
            Action::make('editApplicant')
                ->label(__('admin.applicant.actions.edit'))
                ->icon('lucide-pencil')
                ->color('gray')
                ->visible(fn (): bool => StudentResource::canEdit($this->record))
                ->url(fn (): string => StudentResource::getUrl('edit', ['record' => $this->record])),

            // Setelah diajukan form ubah terkunci; periode masuk tetap bisa dikoreksi untuk pelaporan
            FormModal::apply(Action::make('editEnrollment'))
                ->label(__('admin.applicant.actions.edit_enrollment'))
                ->icon('lucide-calendar-days')
                ->color('gray')
                ->visible(fn (): bool => $this->canVerify() && ! $this->record->status->isEditable())
                ->modalHeading(__('admin.applicant.actions.edit_enrollment'))
                ->modalDescription(__('admin.applicant.enrollment_modal'))
                ->modalIcon('lucide-calendar-days')
                ->modalWidth(MaxWidth::Large)
                ->modalSubmitActionLabel(__('admin.master.save'))
                ->fillForm(fn (): array => $this->record->only(['enrollment_month', 'enrollment_year']))
                ->form(StudentResource::enrollmentFields(beforeSubmit: false))
                ->action(fn (array $data) => $this->run(fn () => $this->record->update($data), 'enrollment_updated')),

            Action::make('submit')
                ->label(__('admin.applicant.actions.submit'))
                ->icon('lucide-send')
                ->visible($visibleWhen(StudentStatus::Draft, StudentStatus::Revision))
                ->requiresConfirmation()
                ->modalHeading(__('admin.applicant.submit_heading', ['name' => $this->record->full_name]))
                ->modalDescription(fn (): string => $this->record->user_id === null && $this->record->agent_id === null
                    ? __('admin.applicant.submit_description').' '.__('admin.applicant.submit_invite', ['email' => $this->record->email ?: '—'])
                    : __('admin.applicant.submit_description'))
                ->modalIcon('lucide-send')
                ->modalSubmitActionLabel(__('admin.applicant.actions.submit'))
                // Pendaftar yang didaftarkan KUI langsung diundang ke portal (keputusan 30 November 2026)
                ->action(fn () => $this->run(function (StudentWorkflow $w): ?AccountProvision {
                    $w->submit($this->record);

                    return $w->inviteApplicant($this->record);
                }, 'submitted')),

            // Pendaftar KUI yang diajukan sebelum undangan otomatis ada, atau yang emailnya baru dibetulkan
            Action::make('inviteApplicant')
                ->label(__('admin.applicant.actions.invite'))
                ->icon('lucide-mail-plus')
                ->color('gray')
                ->visible(fn (): bool => $this->canVerify()
                    && $this->record->user_id === null
                    && $this->record->agent_id === null
                    && ! $this->record->status->isEditable())
                ->requiresConfirmation()
                ->modalHeading(__('admin.applicant.invite_heading', ['name' => $this->record->full_name]))
                ->modalDescription(fn (): string => __('admin.applicant.invite_description', ['email' => $this->record->email ?: '—']))
                ->modalIcon('lucide-mail-plus')
                ->modalSubmitActionLabel(__('admin.applicant.actions.invite_submit'))
                ->action(fn () => $this->run(fn (StudentWorkflow $w): ?AccountProvision => $w->inviteApplicant($this->record), 'invited')),

            Action::make('startReview')
                ->label(__('admin.applicant.actions.start_review'))
                ->icon('lucide-search-check')
                ->visible($visibleWhen(StudentStatus::Submitted))
                ->action(fn () => $this->run(fn (StudentWorkflow $w) => $w->startReview($this->record), 'started_review')),

            FormModal::apply(Action::make('requestRevision'))
                ->label(__('admin.applicant.actions.request_revision'))
                ->icon('lucide-undo-2')
                ->color('gray')
                ->visible($visibleWhen(StudentStatus::InReview))
                ->modalHeading(__('admin.applicant.actions.request_revision'))
                ->modalDescription(__('admin.applicant.revision_modal'))
                ->modalIcon('lucide-undo-2')
                ->modalIconColor('danger')
                ->modalWidth(MaxWidth::Large)
                ->modalSubmitActionLabel(__('admin.applicant.actions.send_revision'))
                ->form([
                    Textarea::make('note')
                        ->label(__('admin.applicant.fields.general_note'))
                        ->helperText(__('admin.applicant.general_note_hint'))
                        ->rows(3),
                ])
                ->action(fn (array $data) => $this->run(fn (StudentWorkflow $w) => $w->requestRevision($this->record, $data['note'] ?? null), 'revision_sent')),

            Action::make('approve')
                ->label(__('admin.applicant.actions.approve'))
                ->icon('lucide-circle-check')
                ->visible($visibleWhen(StudentStatus::InReview))
                ->disabled(fn (): bool => $this->approvalBlocker() !== null)
                ->tooltip(fn (): ?string => $this->approvalBlocker())
                ->requiresConfirmation()
                ->modalHeading(__('admin.applicant.approve_heading', ['name' => $this->record->full_name]))
                ->modalDescription(__('admin.applicant.approve_description'))
                ->modalIcon('lucide-circle-check')
                ->modalSubmitActionLabel(__('admin.applicant.actions.approve'))
                ->action(fn () => $this->run(fn (StudentWorkflow $w) => $w->approve($this->record), 'approved')),

            FormModal::apply(Action::make('issueLoa'))
                ->label(__('admin.applicant.actions.issue_loa'))
                ->icon('lucide-file-up')
                ->visible($visibleWhen(StudentStatus::Approved))
                ->disabled(fn (): bool => ! $this->isPaid())
                ->tooltip(fn (): ?string => $this->isPaid() ? null : __('workflow.errors.payments_outstanding'))
                ->modalHeading(__('admin.applicant.actions.issue_loa'))
                ->modalDescription(__('admin.applicant.loa_modal', ['name' => $this->record->full_name]))
                ->modalIcon('lucide-file-up')
                ->modalWidth(MaxWidth::Large)
                ->modalSubmitActionLabel(__('admin.applicant.actions.issue_loa_submit'))
                ->form([
                    FileUpload::make('file')
                        ->label(__('admin.applicant.fields.loa_file'))
                        ->acceptedFileTypes(['application/pdf'])
                        ->maxSize(5120)
                        ->storeFiles(false) // diteruskan ke StudentWorkflow yang menyimpannya di disk privat
                        ->required(),
                    // Nomor surat dinas universitas (ditandatangani WR4), bukan dibuat SIPMA
                    TextInput::make('loa_number')
                        ->label(__('admin.applicant.fields.loa_number'))
                        ->placeholder('B/xxxx/UN14.I/TM.00.09/YYYY')
                        ->helperText(__('admin.applicant.loa_number_hint'))
                        ->default(fn (): ?string => $this->record->loa?->loa_number)
                        ->maxLength(OfficialNumber::MAX_LENGTH)
                        ->unique('loas', 'loa_number', ignorable: fn () => $this->record->loa)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->run(
                    fn (StudentWorkflow $w) => $w->issueLoa($this->record, $data['file'], $data['loa_number']),
                    'loa_issued',
                )),
        ];
    }

    // ── Aksi per dokumen (tab Dokumen) ───────────────────────────────────────

    /**
     * Unggah / ganti dokumen atas nama pendaftar (draf atau perlu revisi). Ketentuan format
     * tampil sebelum kontrol unggah (R-3.8).
     */
    public function uploadDocumentAction(): Action
    {
        $type = fn (array $arguments): DocumentType => DocumentType::from($arguments['type'] ?? '');

        return FormModal::apply(Action::make('uploadDocument'))
            ->label(fn (array $arguments): string => $this->record->documents()->where('type', $type($arguments))->exists()
                ? __('admin.applicant.actions.replace_document')
                : __('admin.applicant.actions.upload_document'))
            // "Unggah" dan "Ganti" sama-sama primary solid; ganti berikon panah memutar
            ->icon(fn (array $arguments): string => $this->record->documents()->where('type', $type($arguments))->exists() ? 'lucide-refresh-cw' : 'lucide-upload')
            ->color('primary')
            ->size('sm')
            ->modalHeading(fn (array $arguments): string => __('admin.applicant.actions.upload_document').' · '.$type($arguments)->getLabel())
            ->modalDescription(fn (array $arguments): string|Htmlable => TemplateDownload::uploadHint($type($arguments)))
            ->modalIcon('lucide-upload')
            ->modalWidth(MaxWidth::Large)
            ->modalSubmitActionLabel(__('admin.master.save'))
            ->form(fn (array $arguments): array => [
                FileUpload::make('file')
                    ->label(__('admin.applicant.fields.document_file'))
                    ->acceptedFileTypes(collect($type($arguments)->extensions())
                        ->map(fn (string $ext): string => $ext === 'pdf' ? 'application/pdf' : 'image/'.($ext === 'jpg' ? 'jpeg' : $ext))
                        ->unique()->values()->all())
                    ->maxSize(UploadLimits::document($type($arguments)))
                    ->storeFiles(false) // StudentWorkflow menyimpannya di disk privat
                    ->required(),
            ])
            ->action(function (array $arguments, array $data) use ($type): void {
                abort_unless($this->canVerify(), 403);

                $this->run(fn (StudentWorkflow $w) => $w->uploadDocument($this->record, $type($arguments), $data['file']), 'document_uploaded');
            });
    }

    /**
     * Unduh template dokumen (hanya unduh; dikelola Super Admin di Sistem → Unggahan berkas).
     */
    public function downloadTemplateAction(): Action
    {
        // Tombol berlabel (ikon + "Unduh template"), abu-abu agar tidak bersaing dengan "Unggah"
        return TemplateDownload::action();
    }

    /**
     * Semua berkas pendaftar ini (dokumen, bukti bayar, LOA) dalam satu ZIP. Unduhannya lewat
     * tautan sekali pakai agar berkas besar tidak melewati Livewire.
     */
    public function downloadDocumentsAction(): Action
    {
        return Action::make('downloadDocuments')
            ->label(__('admin.applicant.archive.download'))
            ->icon('lucide-folder-down')
            ->color('gray')
            ->tooltip(__('admin.applicant.archive.download_tip'))
            ->visible(fn (): bool => $this->canVerify() && $this->archiveEntries() !== [])
            ->action(function (): void {
                abort_unless($this->canVerify(), 403);

                $this->js('window.location.href = '.Js::from(ApplicantDocumentArchive::prepare(
                    [$this->record->getKey()],
                    folders: false,
                    filename: ApplicantDocumentArchive::studentFilename($this->record),
                )));
            });
    }

    /**
     * @return array<string, string>
     */
    private function archiveEntries(): array
    {
        // Dimuat ulang: setelah unggah/verifikasi di permintaan yang sama, relasi lama sudah basi
        return ApplicantDocumentArchive::entries($this->record->load(['documents', 'payment', 'loa']));
    }

    public function previewDocumentAction(): Action
    {
        return FilePreview::action('previewDocument', fn (array $arguments): array => [
            'url' => route('files.document', $this->document($arguments)),
            'image' => str_starts_with((string) $this->document($arguments)->mime_type, 'image/'),
            'title' => $this->document($arguments)->type->getLabel(),
        ]);
    }

    public function approveDocumentAction(): Action
    {
        return Action::make('approveDocument')
            ->label(__('admin.applicant.actions.approve_document'))
            ->icon('lucide-check')
            ->color('success')
            ->size('sm')
            ->action(fn (array $arguments) => $this->run(
                fn (StudentWorkflow $w) => $w->reviewDocument($this->document($arguments), DocumentStatus::Approved),
                'document_approved',
            ));
    }

    public function reviseDocumentAction(): Action
    {
        return $this->documentNoteAction('reviseDocument', DocumentStatus::Revision, 'lucide-undo-2', 'warning');
    }

    public function rejectDocumentAction(): Action
    {
        return $this->documentNoteAction('rejectDocument', DocumentStatus::Rejected, 'lucide-x', 'danger');
    }

    private function documentNoteAction(string $name, DocumentStatus $status, string $icon, string $color): Action
    {
        $key = $status === DocumentStatus::Revision ? 'revise_document' : 'reject_document';

        return FormModal::apply(Action::make($name))
            ->label(__("admin.applicant.actions.{$key}"))
            ->icon($icon)
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (array $arguments): string => __("admin.applicant.actions.{$key}").' · '.$this->document($arguments)->type->getLabel())
            ->modalIcon($icon)
            ->modalIconColor($color)
            ->modalWidth(MaxWidth::Large)
            ->modalSubmitActionLabel(__('admin.master.save'))
            ->form([
                Textarea::make('note')
                    ->label(__('admin.applicant.fields.document_note'))
                    ->helperText(__('admin.applicant.document_note_hint'))
                    ->rows(3)
                    ->required(),
            ])
            ->action(fn (array $arguments, array $data) => $this->run(
                fn (StudentWorkflow $w) => $w->reviewDocument($this->document($arguments), $status, $data['note']),
                'document_marked',
            ));
    }

    // ── Aksi pembayaran (tab Pembayaran) ─────────────────────────────────────

    /**
     * KUI mengunggah bukti bayar atas nama pendaftar (keputusan 30 November 2026), mis. bukti
     * dikirim lewat email/WA atau pendaftar didaftarkan KUI. Bukti masuk "Menunggu verifikasi".
     */
    public function uploadPaymentAction(): Action
    {
        $hasProof = fn (): bool => (bool) $this->record->payment?->hasProof();

        return FormModal::apply(Action::make('uploadPayment'))
            ->label(fn (): string => $hasProof() ? __('agent.students.payments.replace') : __('agent.students.payments.upload'))
            ->icon(fn (): string => $hasProof() ? 'lucide-refresh-cw' : 'lucide-upload')
            ->color('primary')
            ->size('sm')
            ->tooltip(__('admin.payment.upload_tooltip'))
            // Selama tagihan belum lunas; disembunyikan = tidak bisa dipanggil lewat Livewire
            ->visible(fn (): bool => $this->canVerify()
                && $this->record->status === StudentStatus::Approved
                && $this->record->payment?->status !== PaymentStatus::Verified)
            ->modalHeading(fn (): string => __('agent.students.payments.upload').' · '.$this->record->full_name)
            ->modalDescription(fn (): string => __('admin.payment.upload_description', [
                'total' => ApplicantDetails::bill($this->record)['total'],
                'max' => UploadLimits::label(UploadLimits::paymentProof()),
            ]))
            ->modalIcon('lucide-receipt')
            ->modalWidth(MaxWidth::Large)
            ->modalSubmitActionLabel(__('agent.students.payments.send'))
            ->form([
                FileUpload::make('file')
                    ->label(__('agent.students.payments.proof'))
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->maxSize(fn (): int => UploadLimits::paymentProof())
                    ->storeFiles(false) // StudentWorkflow menyimpannya di disk privat
                    ->required(),
            ])
            ->action(fn (array $data) => $this->run(
                fn (StudentWorkflow $w) => $w->submitPayment($this->record, $data['file']),
                'payment_uploaded',
            ));
    }

    public function previewPaymentAction(): Action
    {
        return FilePreview::action('previewPayment', fn (array $arguments): array => [
            'url' => route('files.payment', $this->payment($arguments)),
            'image' => ! str_ends_with((string) $this->payment($arguments)->proof_file, '.pdf'),
            'title' => __('admin.payment.bill_title'),
        ]);
    }

    public function verifyPaymentAction(): Action
    {
        return Action::make('verifyPayment')
            ->label(__('admin.payment.actions.verify'))
            ->icon('lucide-check')
            ->color('success')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(__('admin.payment.verify_heading'))
            ->modalDescription(fn (array $arguments): string => __('admin.payment.verify_description', [
                'amount' => Rupiah::format($this->payment($arguments)->amount),
                'items' => $this->payment($arguments)->breakdown(),
            ]))
            ->modalIcon('lucide-check')
            ->modalIconColor('success')
            ->action(fn (array $arguments) => $this->run(fn (StudentWorkflow $w) => $w->verifyPayment($this->payment($arguments)), 'payment_verified'));
    }

    public function rejectPaymentAction(): Action
    {
        return FormModal::apply(Action::make('rejectPayment'))
            ->label(__('admin.payment.actions.reject'))
            ->icon('lucide-x')
            ->color('gray')
            ->size('sm')
            ->modalHeading(__('admin.payment.reject_heading'))
            ->modalIcon('lucide-x')
            ->modalIconColor('danger')
            ->modalWidth(MaxWidth::Large)
            ->modalSubmitActionLabel(__('admin.master.save'))
            ->form([
                Textarea::make('note')->label(__('admin.payment.fields.rejection_note'))->rows(3)->required(),
            ])
            ->action(fn (array $arguments, array $data) => $this->run(
                fn (StudentWorkflow $w) => $w->rejectPayment($this->payment($arguments), $data['note']),
                'payment_rejected',
            ));
    }

    // ── Data untuk view ──────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $student = $this->record->loadMissing(['program', 'nationality', 'homeUniversityCountry', 'agent', 'loa']);

        return [
            'canVerify' => $this->canVerify(),
            'archiveFiles' => $this->canVerify() ? count($this->archiveEntries()) : 0,
            'canReview' => $this->canVerify() && $student->status === StudentStatus::InReview,
            'canUpload' => $this->canVerify() && $student->status->isEditable(),
            'profile' => ApplicantDetails::profile($student, withEnrollment: true),
            'documents' => ApplicantDetails::documents($student),
            'templates' => FileTemplates::uploaded(),
            'bill' => ApplicantDetails::bill($student),
            'paymentsOpen' => $student->status === StudentStatus::Approved || $student->status->isAccepted(),
            'paymentSetupProblem' => $this->canVerify() && $student->status === StudentStatus::InReview ? $this->paymentSetupMessage() : null,
            'history' => ActivityDescriber::forStudent($student),
        ];
    }

    /**
     * Alasan tombol Setujui dinonaktifkan: dokumen wajib belum disetujui, atau biaya/VA program
     * belum siap (aturan yang sama dengan StudentWorkflow::approve()).
     */
    private function approvalBlocker(): ?string
    {
        if ($this->unapprovedRequired()->isNotEmpty()) {
            return __('workflow.errors.documents_not_approved', ['documents' => $this->unapprovedRequired()->map->getLabel()->implode(', ')]);
        }

        return $this->paymentSetupMessage();
    }

    private function paymentSetupMessage(): ?string
    {
        $problem = app(StudentWorkflow::class)->paymentSetupProblem($this->record);

        return $problem ? __("workflow.errors.{$problem[0]}", $problem[1]) : null;
    }

    /**
     * @return Collection<int, DocumentType>
     */
    private function unapprovedRequired(): Collection
    {
        $approved = $this->record->documents()->where('status', DocumentStatus::Approved)->pluck('type')->map->value;

        return collect(DocumentType::required())->reject(fn (DocumentType $t): bool => $approved->contains($t->value))->values();
    }

    private function isPaid(): bool
    {
        return app(StudentWorkflow::class)->isPaid($this->record);
    }

    // ── Pembantu ─────────────────────────────────────────────────────────────

    /**
     * Jalankan langkah alur; kesalahan alur tampil sebagai notifikasi merah, bukan halaman error.
     */
    private function run(Closure $step, string $successKey): void
    {
        abort_unless($this->canVerify(), 403);

        try {
            $result = app()->call($step);
        } catch (WorkflowException $e) {
            Notification::make()
                ->danger()
                ->title($e->getMessage())
                // Daftar butir yang kurang; body dirender sebagai HTML tersanitasi, jadi baris baru memakai <br>
                ->body($e->missing->isNotEmpty() ? $e->missing->pluck('label')->map(fn (string $l): string => '• '.e($l))->implode('<br>') : null)
                ->persistent($e->missing->isNotEmpty())
                ->send();

            return;
        }

        $this->record->refresh();

        $notification = Notification::make()->title(__("admin.applicant.done.{$successKey}"));

        // Undangan portal: berhasil (akun dibuat / dihubungkan) atau kenapa belum bisa
        if ($result instanceof AccountProvision) {
            $notification->body($result->getLabel())->status($result->hasAccount() ? 'success' : 'warning')->persistent(! $result->hasAccount());
        } else {
            $notification->success();
        }

        $notification->send();
    }

    /**
     * Argumen aksi datang dari browser: selalu dicari di dalam pendaftar ini, dan hanya untuk
     * pemegang ability `verify` — tombol yang disembunyikan tetap bisa dipanggil lewat Livewire.
     */
    private function document(array $arguments): Document
    {
        abort_unless($this->canVerify(), 403);

        return $this->record->documents()->findOrFail($arguments['document'] ?? null);
    }

    private function payment(array $arguments): Payment
    {
        abort_unless($this->canVerify(), 403);

        return $this->record->payment()->whereKey($arguments['payment'] ?? null)->firstOrFail();
    }
}

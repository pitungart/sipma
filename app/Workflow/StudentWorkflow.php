<?php

namespace App\Workflow;

use App\Enums\AccountProvision;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\LoaStatus;
use App\Enums\NumberType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\StudentStatus;
use App\Enums\UserRole;
use App\Models\Document;
use App\Models\Loa;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Notifications\ApplicationApproved;
use App\Notifications\ApplicationSubmitted;
use App\Notifications\LoaIssued;
use App\Notifications\PaymentRejected;
use App\Notifications\PaymentSubmitted;
use App\Notifications\RevisionRequested;
use App\Notifications\StudentAccountInvitation;
use App\Notifications\StudentEnrolled;
use App\Support\Numbering;
use App\Support\PrivateFiles;
use App\Support\StudentAccounts;
use App\Support\UploadLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

/**
 * Satu-satunya tempat yang mengubah status pendaftaran (keputusan 6 Oktober 2026):
 *
 *   draft ─submit→ submitted ─startReview→ in_review ─approve→ approved ─issueLoa→ loa_issued
 *                     ↑                        │
 *                     └──── submit ── revision ←┘ requestRevision
 *
 *   loa_issued ─enroll→ enrolled ─complete→ completed ─reopen→ enrolled      (pasca-LOA, TP-0)
 *
 * Pembayaran terjadi SETELAH disetujui (template), menyimpang dari BPMN to-be yang membayar
 * sebelum submit. LOA hanya bisa diterbitkan setelah semua biaya program (> Rp 0) terverifikasi.
 *
 * Service ini hanya menjaga keadaan; siapa yang boleh memanggilnya diperiksa Policy di layar.
 * Activity log terisi otomatis oleh model (causer = pengguna yang sedang masuk).
 */
final class StudentWorkflow
{
    // ── Pemilik (mahasiswa / agen) ───────────────────────────────────────────

    /**
     * UC-08 / UC-03: unggah atau unggah ulang satu dokumen. Satu berkas per jenis (kecuali
     * "lainnya"); versi lama yang belum disetujui diganti dan statusnya kembali "menunggu".
     */
    public function uploadDocument(Student $student, DocumentType $type, UploadedFile $file): Document
    {
        $this->expect($student, [StudentStatus::Draft, StudentStatus::Revision], 'upload_document');

        Validator::validate(['file' => $file], ['file' => $type->uploadRules()]);

        $existing = $type === DocumentType::Other
            ? null
            : $student->documents()->where('type', $type)->latest()->first();

        if ($existing?->status === DocumentStatus::Approved) {
            throw WorkflowException::because('document_locked', ['document' => $type->getLabel()]);
        }

        $stored = PrivateFiles::store($file, PrivateFiles::studentDirectory($student->getKey(), 'documents'));

        $attributes = [
            ...$stored,
            'type' => $type,
            'status' => DocumentStatus::Pending,
            'revision_note' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
        ];

        if ($existing) {
            $old = $existing->file_path;
            $existing->update($attributes);
            PrivateFiles::delete($old);

            return $existing;
        }

        return $student->documents()->create($attributes);
    }

    /**
     * UC-11: ajukan (atau ajukan ulang setelah revisi). Ditolak bila checklist belum lengkap.
     */
    public function submit(Student $student): Student
    {
        $this->expect($student, [StudentStatus::Draft, StudentStatus::Revision], 'submit');

        $checklist = SubmissionChecklist::for($student);

        if (! $checklist->isComplete()) {
            throw WorkflowException::incomplete($checklist->missing());
        }

        $resubmitted = $student->status === StudentStatus::Revision;

        $student->update([
            'status' => StudentStatus::Submitted,
            'submitted_at' => now(),
            // Nomor pendaftaran diberikan saat pertama kali diajukan; pengajuan ulang tetap memakainya
            'registration_number' => $student->registration_number ?? Numbering::next(NumberType::Application),
            // Bulan & tahun masuk diisi Student::booted dari submitted_at
        ]);

        Notification::send($this->kui(), new ApplicationSubmitted($student, $resubmitted));

        return $student;
    }

    /**
     * Pendaftar yang didaftarkan KUI (tanpa akun dan tanpa agen) dibuatkan akun portal dari email
     * pendaftarannya dan diundang membuat password (keputusan 30 November 2026), agar ia menerima
     * kabar status, bisa mengunggah bukti bayar, dan mengunduh LOA sendiri. Dipanggil panel admin
     * setelah KUI mengajukan pendaftaran (hanya di sana pendaftar tanpa akun/agen bisa diajukan),
     * atau dari tombol "Undang ke portal" untuk pendaftar yang sudah diajukan sebelumnya.
     *
     * Email kosong atau sudah dipakai akun lain tidak menggagalkan pengajuan; hasilnya dikembalikan
     * untuk ditampilkan ke admin. Null = bukan pendaftar KUI (punya akun atau dari agen).
     */
    public function inviteApplicant(Student $student): ?AccountProvision
    {
        if ($student->user_id !== null || $student->agent_id !== null) {
            return null;
        }

        $account = StudentAccounts::provision($student);

        if (in_array($account, [AccountProvision::Created, AccountProvision::Linked], true)) {
            $student->load(['user', 'program']);
            $student->user->notify(new StudentAccountInvitation($student, StudentAccountInvitation::REGISTERED));
        }

        return $account;
    }

    /**
     * UC-10: unggah / ganti bukti bayar, hanya setelah pendaftaran disetujui. Satu transaksi per
     * pendaftar (keputusan 30 November 2026): satu bukti untuk tagihan yang terbit saat disetujui
     * (rincian & VA tagihan tidak berubah). Bisa oleh pendaftar, agennya, atau KUI atas nama
     * pendaftar.
     */
    public function submitPayment(Student $student, UploadedFile $proof): Payment
    {
        $this->expect($student, [StudentStatus::Approved], 'pay');

        Validator::validate(['file' => $proof], ['file' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:'.UploadLimits::paymentProof()]]);

        $existing = $student->payment()->first();

        if ($existing?->status === PaymentStatus::Verified) {
            throw WorkflowException::because('payment_already_verified');
        }

        // Tagihan dari persetujuan; data lama tanpa tagihan dibuatkan sekarang
        $payment = $existing && filled($existing->items) ? $existing : $this->issueBill($student);
        $old = $payment->proof_file;

        $payment->update([
            'proof_file' => PrivateFiles::store($proof, PrivateFiles::studentDirectory($student->getKey(), 'payments'))['file_path'],
            'submitted_at' => now(),
            'status' => PaymentStatus::Pending,
            'rejection_note' => null,
            'verified_by' => null,
            'verified_at' => null,
        ]);

        PrivateFiles::delete($old);

        // Staf KUI yang mengunggah atas nama pendaftar tidak perlu dikabari unggahannya sendiri
        Notification::send(
            $this->kui()->reject(fn (User $user): bool => $user->getKey() === auth()->id()),
            new PaymentSubmitted($payment),
        );

        return $payment;
    }

    // ── Staf KUI (Super Admin) ───────────────────────────────────────────────

    /**
     * UC-18: mulai memeriksa pendaftaran yang masuk.
     */
    public function startReview(Student $student): Student
    {
        $this->expect($student, [StudentStatus::Submitted], 'start_review');

        $student->update(['status' => StudentStatus::InReview]);

        return $student;
    }

    /**
     * UC-16 / UC-17: tandai satu dokumen. Revisi & tolak wajib beralasan (R-3.9).
     */
    public function reviewDocument(Document $document, DocumentStatus $status, ?string $note = null): Document
    {
        $this->expect($document->student, [StudentStatus::InReview], 'review_document');

        if ($status === DocumentStatus::Pending) {
            throw WorkflowException::because('invalid_review');
        }

        if ($status !== DocumentStatus::Approved && blank($note)) {
            throw WorkflowException::because('note_required');
        }

        $document->update([
            'status' => $status,
            'revision_note' => $status === DocumentStatus::Approved ? null : $note,
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return $document;
    }

    /**
     * UC-17: kembalikan ke pemilik. Butuh minimal satu dokumen bertanda revisi/tolak atau catatan umum.
     */
    public function requestRevision(Student $student, ?string $note = null): Student
    {
        $this->expect($student, [StudentStatus::InReview], 'request_revision');

        $flagged = $student->documents()
            ->whereIn('status', [DocumentStatus::Revision, DocumentStatus::Rejected])
            ->exists();

        if (! $flagged && blank($note)) {
            throw WorkflowException::because('revision_reason_required');
        }

        $student->update(['status' => StudentStatus::Revision, 'revision_note' => $note]);

        $student->owner()?->notify(new RevisionRequested($student));

        return $student;
    }

    /**
     * UC-18: setujui. Semua dokumen wajib harus sudah disetujui per dokumen.
     */
    public function approve(Student $student): Student
    {
        $this->expect($student, [StudentStatus::InReview], 'approve');

        $approved = $student->documents()
            ->where('status', DocumentStatus::Approved)
            ->pluck('type')
            ->map(fn (DocumentType $type): string => $type->value);

        $pending = collect(DocumentType::required())
            ->reject(fn (DocumentType $type): bool => $approved->contains($type->value));

        if ($pending->isNotEmpty()) {
            throw WorkflowException::because('documents_not_approved', [
                'documents' => $pending->map->getLabel()->implode(', '),
            ]);
        }

        // Setelah disetujui pendaftar langsung diminta membayar: biaya & VA harus sudah siap
        if ($problem = $this->paymentSetupProblem($student)) {
            throw WorkflowException::because(...$problem);
        }

        DB::transaction(function () use ($student): void {
            $student->update(['status' => StudentStatus::Approved, 'revision_note' => null]);
            $this->issueBill($student);
        });

        $student->owner()?->notify(new ApplicationApproved($student));

        return $student;
    }

    /**
     * UC-20: verifikasi bukti bayar.
     */
    public function verifyPayment(Payment $payment): Payment
    {
        $this->expectPending($payment);

        $payment->update([
            'status' => PaymentStatus::Verified,
            'receipt_number' => $payment->receipt_number ?? Numbering::next(NumberType::Receipt),
            'rejection_note' => null,
            'verified_by' => auth()->id(),
            'verified_at' => now(),
        ]);

        return $payment;
    }

    public function rejectPayment(Payment $payment, string $note): Payment
    {
        $this->expectPending($payment);

        if (blank($note)) {
            throw WorkflowException::because('note_required');
        }

        $payment->update([
            'status' => PaymentStatus::Rejected,
            'rejection_note' => $note,
            'verified_by' => auth()->id(),
            'verified_at' => now(),
        ]);

        $payment->student->owner()?->notify(new PaymentRejected($payment));

        return $payment;
    }

    /**
     * UC-26: unggah LOA bertanda tangan. Hanya setelah disetujui dan pembayaran terverifikasi.
     *
     * Nomor LOA = nomor surat dinas universitas yang tertera di LOA bertanda tangan WR4
     * (mis. B/6314/UN14.I/TM.00.09/2026), wajib diketik staf. SIPMA tidak membuat nomor LOA
     * (30 November 2026).
     */
    public function issueLoa(Student $student, UploadedFile $file, string $loaNumber): Loa
    {
        $this->expect($student, [StudentStatus::Approved], 'issue_loa');

        if (! $this->isPaid($student)) {
            throw WorkflowException::because('payments_outstanding');
        }

        $loaNumber = OfficialNumber::clean($loaNumber, 'loa_number');

        if (Loa::query()->where('loa_number', $loaNumber)->where('student_id', '!=', $student->getKey())->exists()) {
            throw WorkflowException::because('loa_number_taken', ['number' => $loaNumber]);
        }

        Validator::validate(['file' => $file], ['file' => ['file', 'mimes:pdf', 'max:5120']]);

        return DB::transaction(function () use ($student, $file, $loaNumber): Loa {
            $old = $student->loa?->file_path;

            $loa = $student->loa()->updateOrCreate([], [
                'loa_number' => $loaNumber,
                'file_path' => PrivateFiles::store($file, PrivateFiles::studentDirectory($student->getKey(), 'loa'))['file_path'],
                'status' => LoaStatus::Uploaded,
                'issued_by' => auth()->id(),
                'issued_at' => now(),
                'downloaded_at' => null,
            ]);

            if ($old !== $loa->file_path) {
                PrivateFiles::delete($old);
            }

            $student->update(['status' => StudentStatus::LoaIssued]);

            DB::afterCommit(fn () => $student->owner()?->notify(new LoaIssued($student)));

            return $loa;
        });
    }

    // ── Pasca-LOA ────────────────────────────────────────────────────────────

    /**
     * Tandai mahasiswa Aktif: membuka fitur akademik (KTM, rubrik) di portal dan memasang paket MK
     * programnya. Mahasiswa yang didaftarkan agen dibuatkan akun portal + undangan; gagal menyiapkan akun (email kosong /
     * sudah dipakai) tidak membatalkan aktivasi — hasilnya dikembalikan untuk ditampilkan ke admin.
     */
    public function enroll(Student $student): AccountProvision
    {
        $this->expect($student, [StudentStatus::LoaIssued], 'enroll');

        return DB::transaction(function () use ($student): AccountProvision {
            $student->update([
                'status' => StudentStatus::Enrolled,
                'enrolled_at' => now(),
                'enrolled_by' => auth()->id(),
                'completed_at' => null,
            ]);

            $account = StudentAccounts::provision($student);

            app(AcademicRecordWorkflow::class)->applyPackage($student);

            DB::afterCommit(function () use ($student, $account): void {
                $student->load(['user', 'agent.user', 'program']);

                // Akun baru menerima undangan (yang sudah memuat kabar aktif), bukan dua email
                $recipients = collect([
                    $account === AccountProvision::Created ? null : $student->user,
                    $student->agent?->user,
                ])->filter()->unique(fn (User $user): string => $user->getKey());

                Notification::send($recipients, new StudentEnrolled($student));

                if ($account === AccountProvision::Created) {
                    $student->user->notify(new StudentAccountInvitation($student));
                }
            });

            return $account;
        });
    }

    /**
     * Program selesai; KTM & rubrik tetap bisa dilihat.
     */
    public function complete(Student $student): Student
    {
        $this->expect($student, [StudentStatus::Enrolled], 'complete');

        $student->update(['status' => StudentStatus::Completed, 'completed_at' => now()]);

        return $student;
    }

    /**
     * Koreksi "Selesai" yang keliru: kembali Aktif tanpa mengubah tanggal aktif.
     */
    public function reopen(Student $student): Student
    {
        $this->expect($student, [StudentStatus::Completed], 'reopen');

        $student->update(['status' => StudentStatus::Enrolled, 'completed_at' => null]);

        return $student;
    }

    // ── Pembayaran: aturan bersama ───────────────────────────────────────────

    /**
     * Rincian biaya yang ditagih dalam satu transaksi: selalu biaya pendaftaran & biaya kuliah
     * program. Biaya program tidak boleh Rp 0; approve() menolak bila belum ditetapkan.
     *
     * @return array<string, string> nilai PaymentType => nominal
     */
    public function feeItems(Student $student): array
    {
        return collect(PaymentType::cases())
            ->mapWithKeys(fn (PaymentType $type): array => [$type->value => $this->feeFor($student, $type)])
            ->all();
    }

    public function totalFee(Student $student): string
    {
        return number_format(array_sum(array_map('floatval', $this->feeItems($student))), 2, '.', '');
    }

    /**
     * Terbitkan tagihan program (status Belum dibayar): rincian biaya, total, dan rekening VA
     * dikunci saat ini. Tagihan yang sudah ada dilengkapi bila rinciannya kosong (data lama).
     */
    private function issueBill(Student $student): Payment
    {
        $account = PaymentAccount::bestFor($student->program_id);
        $bill = [
            'items' => $this->feeItems($student),
            'amount' => $this->totalFee($student),
            'payment_account_id' => $account?->getKey(),
            'va_number' => $account?->va_number, // salinan historis
        ];

        $payment = $student->payment()->first();

        if ($payment) {
            if (blank($payment->items)) {
                $payment->update($bill);
            }

            return $payment;
        }

        return $student->payment()->create([...$bill, 'status' => PaymentStatus::Unpaid]);
    }

    /**
     * Alasan pendaftar belum bisa disetujui dari sisi pembayaran: biaya program masih Rp 0, atau
     * belum ada rekening VA aktif untuk programnya. Null bila siap ditagih.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public function paymentSetupProblem(Student $student): ?array
    {
        $unpriced = collect(PaymentType::cases())->filter(fn (PaymentType $type): bool => (float) $this->feeFor($student, $type) <= 0);

        if ($unpriced->isNotEmpty()) {
            return ['fees_not_set', [
                'types' => $unpriced->map->getLabel()->implode(', '),
                'program' => (string) $student->program?->name,
            ]];
        }

        if (PaymentAccount::bestFor($student->program_id) === null) {
            return ['va_not_set', ['program' => (string) $student->program?->name]];
        }

        return null;
    }

    /**
     * Pembayaran program sudah terverifikasi (syarat LOA).
     */
    public function isPaid(Student $student): bool
    {
        return $student->payment()->where('status', PaymentStatus::Verified)->exists();
    }

    public function feeFor(Student $student, PaymentType $type): string
    {
        $program = $student->program;

        // Relasi yang dimuat sebagian (mis. with('program:id,name')) tidak membawa nominal biaya;
        // tanpa ini biaya terbaca Rp 0 dan pembayaran/LOA lolos tanpa diperiksa.
        if ($program !== null && ! array_key_exists($type->value, $program->getAttributes())) {
            $program = $student->program()->first();
        }

        return (string) ($program?->{$type->value} ?? '0');
    }

    // ── Pembantu ─────────────────────────────────────────────────────────────

    /**
     * @param  list<StudentStatus>  $allowed
     */
    private function expect(Student $student, array $allowed, string $action): void
    {
        if (! in_array($student->status, $allowed, true)) {
            throw WorkflowException::transition($student->status, $action);
        }
    }

    private function expectPending(Payment $payment): void
    {
        if ($payment->status !== PaymentStatus::Pending) {
            throw WorkflowException::because('payment_not_pending');
        }
    }

    /**
     * Penerima notifikasi sisi KUI: semua Super Admin aktif.
     *
     * @return Collection<int, User>
     */
    private function kui(): Collection
    {
        return User::query()->where('role', UserRole::SuperAdmin)->where('is_active', true)->get();
    }
}

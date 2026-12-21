<?php

namespace App\Support;

use App\Enums\DocumentType;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Document;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Student;
use App\Workflow\StudentWorkflow;
use Illuminate\Support\Collection;

/**
 * Isi halaman detail pendaftar yang dipakai bersama panel admin dan agen: baris data diri
 * dan daftar dokumen per jenis.
 */
final class ApplicantDetails
{
    /**
     * Periode masuk hanya untuk staf (pelaporan); agen & mahasiswa tidak melihatnya.
     *
     * @return list<array{label: string, value: ?string, mono?: bool}>
     */
    public static function profile(Student $s, bool $withSource = true, bool $withEnrollment = false): array
    {
        $date = fn ($value): ?string => $value?->translatedFormat('j F Y');

        return array_values(array_filter([
            ['label' => __('admin.applicant.fields.registration_number'), 'value' => $s->registration_number ?? __('admin.applicant.registration_number_pending'), 'mono' => filled($s->registration_number)],
            ['label' => __('workflow.fields.email'), 'value' => $s->email],
            ['label' => __('workflow.fields.phone_number'), 'value' => $s->phone_number],
            ['label' => __('workflow.fields.gender'), 'value' => $s->gender?->getLabel()],
            ['label' => __('admin.applicant.fields.birth'), 'value' => collect([$s->place_of_birth, $date($s->date_of_birth)])->filter()->implode(', ') ?: null],
            ['label' => __('workflow.fields.nationality_code'), 'value' => $s->nationality?->name],
            ['label' => __('admin.applicant.fields.religion'), 'value' => $s->religion?->getLabel()],
            ['label' => __('workflow.fields.permanent_address'), 'value' => collect([$s->permanent_address, $s->state, $s->post_code])->filter()->implode(', ') ?: null],
            ['label' => __('workflow.fields.home_university'), 'value' => collect([$s->home_university, $s->homeUniversityCountry?->name])->filter()->implode(' · ') ?: null],
            ['label' => __('workflow.fields.passport_number'), 'value' => $s->passport_number, 'mono' => true],
            ['label' => __('admin.applicant.fields.passport_validity'), 'value' => collect([$date($s->date_of_issued_passport), $date($s->date_of_passport_expiry)])->filter()->implode(' – ') ?: null],
            ['label' => __('admin.program.label'), 'value' => $s->program?->name],
            $withEnrollment ? ['label' => __('admin.applicant.fields.enrollment_period'), 'value' => EnrollmentPeriod::label($s) ?? ($s->status->isEditable() ? __('admin.applicant.enrollment_auto') : null)] : null,
            $withSource ? ['label' => __('admin.dashboard.source'), 'value' => $s->agent?->company_name ?? __('admin.dashboard.source_self')] : null,
            ['label' => __('admin.applicant.fields.submitted_at'), 'value' => $s->submitted_at?->translatedFormat('j F Y, H.i')],
        ]));
    }

    /**
     * Tagihan program (satu transaksi, keputusan 30 November 2026): rincian biaya pendaftaran +
     * biaya kuliah, total, rekening tujuan, dan bukti bayarnya. Setelah bukti diunggah, rincian
     * dan rekening diambil dari salinan di pembayaran agar tidak berubah bila program/VA diubah.
     *
     * @return array{items: list<array{type: PaymentType, label: string, amount: string}>, total: string, account: ?PaymentAccount, payment: ?Payment, status: ?PaymentStatus, open: bool}
     */
    public static function bill(Student $student): array
    {
        $workflow = app(StudentWorkflow::class);
        $payment = $student->payment()->with('paymentAccount')->first();

        $lines = $payment && filled($payment->items)
            ? $payment->lines()
            : collect($workflow->feeItems($student))->map(fn (string $amount, string $type): array => ['type' => PaymentType::from($type), 'amount' => $amount])->values();

        return [
            'items' => $lines->map(fn (array $line): array => [
                'type' => $line['type'],
                'label' => $line['type']->getLabel(),
                'amount' => Rupiah::format($line['amount']),
            ])->all(),
            'total' => Rupiah::format($payment?->amount ?? $workflow->totalFee($student)),
            'account' => $payment?->paymentAccount ?? PaymentAccount::bestFor($student->program_id),
            'payment' => $payment,
            'status' => $payment?->status,
            // Masih harus dibayar: tagihan belum dibayar (atau data lama tanpa tagihan), atau buktinya ditolak
            'open' => in_array($payment?->status, [null, PaymentStatus::Unpaid, PaymentStatus::Rejected], true),
        ];
    }

    /**
     * Semua jenis wajib dan opsional yang ditawarkan (termasuk yang belum diunggah), lalu jenis
     * lain hanya bila sudah diunggah. Sama untuk admin, agen, dan mahasiswa.
     *
     * @return Collection<int, array{type: DocumentType, document: ?Document}>
     */
    public static function documents(Student $student): Collection
    {
        $uploaded = $student->documents()->latest()->get();
        $shown = [...DocumentType::required(), ...DocumentType::optional()];

        $listed = collect($shown)->map(fn (DocumentType $type): array => [
            'type' => $type,
            'document' => $uploaded->first(fn (Document $d): bool => $d->type === $type),
        ]);

        $extra = $uploaded
            ->reject(fn (Document $d): bool => in_array($d->type, $shown, true))
            ->map(fn (Document $d): array => ['type' => $d->type, 'document' => $d]);

        return $listed->concat($extra)->values();
    }
}

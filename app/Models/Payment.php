<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Support\Rupiah;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Satu transaksi per pendaftar (keputusan 30 November 2026): biaya pendaftaran dan biaya kuliah
 * program adalah rincian (`items`) dari satu pembayaran; `amount` = totalnya. Satu VA, satu bukti,
 * satu verifikasi, satu kwitansi.
 *
 * Tagihan terbit saat pendaftaran disetujui (status Unpaid, rincian & VA dikunci saat itu);
 * bukti bayar menyusul (`proof_file`, `submitted_at`) dari pendaftar, agen, atau KUI.
 */
class Payment extends Model
{
    use HasUuids, LogsActivity;

    protected $attributes = [
        'status' => PaymentStatus::Pending->value,
    ];

    protected $fillable = [
        'student_id',
        'receipt_number',
        'items',
        'amount',
        'payment_account_id',
        'va_number',
        'proof_file',
        'submitted_at',
        'status',
        'rejection_note',
        'verified_by',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'amount' => 'decimal:2',
            'status' => PaymentStatus::class,
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function hasProof(): bool
    {
        return filled($this->proof_file);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    /**
     * Rincian biaya dalam urutan jenis biaya.
     *
     * @return Collection<int, array{type: PaymentType, amount: string}>
     */
    public function lines(): Collection
    {
        $items = $this->items ?? [];

        return collect(PaymentType::cases())
            ->filter(fn (PaymentType $type): bool => array_key_exists($type->value, $items))
            ->map(fn (PaymentType $type): array => ['type' => $type, 'amount' => (string) $items[$type->value]])
            ->values();
    }

    /**
     * Rincian dalam satu kalimat, mis. "Biaya pendaftaran Rp 500.000 + Biaya kuliah Rp 4.500.000".
     */
    public function breakdown(): string
    {
        return $this->lines()
            ->map(fn (array $line): string => $line['type']->getLabel().' '.Rupiah::format($line['amount']))
            ->implode(' + ');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Rekening tujuan dari master. va_number di baris ini adalah salinan historisnya.
     */
    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

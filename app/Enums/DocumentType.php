<?php

namespace App\Enums;

use App\Support\DocumentRules;
use App\Support\UploadLimits;
use Filament\Support\Contracts\HasLabel;

enum DocumentType: string implements HasLabel
{
    case Photo = 'photo';
    case GuarantorFinancial = 'guarantor_financial';
    case StudentFinancial = 'student_financial';
    case Declaration = 'declaration';
    case MedicalStatement = 'medical_statement';
    case Passport = 'passport';
    case Transcript = 'transcript';
    case Recommendation = 'recommendation';
    case Other = 'other';

    public function getLabel(): string
    {
        return __("enums.document_type.{$this->value}");
    }

    /**
     * Dokumen yang harus ada sebelum pendaftaran bisa diajukan dan sebelum LOA terbit.
     * Diatur Super Admin di Sistem → Unggahan berkas (DocumentRules); bawaan: 5 dokumen wajib
     * SOP KUI ditambah scan paspor (keputusan 6 Oktober 2026).
     *
     * @return list<self>
     */
    public static function required(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->isRequired()));
    }

    /**
     * Dokumen opsional yang selalu ditawarkan di daftar unggah (boleh dibiarkan kosong).
     * "Dokumen lain" tidak termasuk: hanya tampil bila memang diunggah.
     *
     * @return list<self>
     */
    public static function optional(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type !== self::Other && ! $type->isRequired()));
    }

    public function isRequired(): bool
    {
        return DocumentRules::isRequired($this);
    }

    /**
     * Ekstensi yang diterima, diatur di Sistem → Unggahan berkas. Foto selalu gambar.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        return DocumentRules::extensions($this);
    }

    /**
     * Aturan validasi unggahan, dipakai semua form (mahasiswa, agen) dan service penyimpanan.
     *
     * @return list<string>
     */
    public function uploadRules(): array
    {
        return ['file', 'mimes:'.implode(',', $this->extensions()), 'max:'.UploadLimits::document($this)];
    }

    /**
     * Ketentuan yang ditampilkan SEBELUM kontrol unggah (R-3.8), bukan sebagai error setelah gagal.
     */
    public function hint(): string
    {
        $base = __('workflow.documents.format', [
            'types' => mb_strtoupper(implode(', ', array_unique(array_map(
                fn (string $ext): string => $ext === 'jpeg' ? 'jpg' : $ext,
                $this->extensions(),
            )))),
            'max' => UploadLimits::label(UploadLimits::document($this)),
        ]);

        return $this === self::Photo ? __('workflow.documents.photo_rules').' '.$base : $base;
    }
}

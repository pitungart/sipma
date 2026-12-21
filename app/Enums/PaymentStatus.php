<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

/**
 * Warna mengikuti R-1.4 dan setiap status wajib punya label + ikon (R-1.5).
 *
 * Unpaid (30 November 2026): tagihan terbit saat pendaftaran disetujui, sebelum ada bukti bayar,
 * agar KUI melihat siapa yang belum membayar di menu Pembayaran.
 */
enum PaymentStatus: string implements HasColor, HasIcon, HasLabel
{
    case Unpaid = 'unpaid';
    case Pending = 'pending';
    case Verified = 'verified';
    case Rejected = 'rejected';

    public function getLabel(): string
    {
        return __("enums.payment_status.{$this->value}");
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Unpaid => 'gray', // menunggu pendaftar membayar, belum ada pekerjaan untuk KUI
            self::Pending => 'warning', // bukti masuk, menunggu verifikasi KUI
            self::Verified => 'success',
            self::Rejected => 'danger',
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Unpaid => 'lucide-wallet',
            self::Pending => 'lucide-clock',
            self::Verified => 'lucide-circle-check',
            self::Rejected => 'lucide-circle-x',
        };
    }
}

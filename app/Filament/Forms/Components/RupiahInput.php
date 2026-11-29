<?php

namespace App\Filament\Forms\Components;

use App\Support\Rupiah;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;

/**
 * Input nominal rupiah dengan pemisah ribuan saat mengetik: "4000000" tampil "4.000.000".
 *
 * Mask Alpine ($money) membuat state berupa teks bertitik, jadi input ini bukan type=number.
 * Validasi dan penyimpanan memakai angka yang titiknya sudah dibuang (lihat toAmount), sehingga
 * kolom decimal di database tetap menerima angka murni tanpa desimal.
 */
class RupiahInput extends TextInput
{
    /** Batas kolom decimal(12,2): 10 digit sebelum koma. */
    public const MAX_AMOUNT = 9_999_999_999;

    protected int|Closure $minAmount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix('Rp')
            ->inputMode('numeric')
            ->mask(RawJs::make("\$money(\$input, ',', '.', 0)"))
            ->formatStateUsing(fn (mixed $state): ?string => ($amount = static::toAmount($state)) === null
                ? null
                : number_format($amount, 0, ',', '.'))
            ->dehydrateStateUsing(fn (mixed $state): ?int => static::toAmount($state))
            ->rule(fn (RupiahInput $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                if (blank($value)) {
                    return;
                }

                $amount = static::toAmount($value);

                if ($amount === null) {
                    $fail(__('validation.numeric'));
                } elseif ($amount < $component->getMinAmount()) {
                    $fail(__('validation.min.numeric', ['min' => Rupiah::format($component->getMinAmount())]));
                } elseif ($amount > static::MAX_AMOUNT) {
                    $fail(__('validation.max.numeric', ['max' => Rupiah::format(static::MAX_AMOUNT)]));
                }
            });
    }

    public function minAmount(int|Closure $amount): static
    {
        $this->minAmount = $amount;

        return $this;
    }

    public function getMinAmount(): int
    {
        return (int) $this->evaluate($this->minAmount);
    }

    /**
     * Angka dari database (int/float/"200000.00") dipakai apa adanya; teks dari input yang sudah
     * dimask ("4.000.000") dibuang semua non-digitnya. null bila kosong atau tidak berisi angka.
     */
    public static function toAmount(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            return (int) round($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // Nilai mentah dari database/kode: "200000" atau "200000.00"
        if (preg_match('/^\d+(\.\d{1,2})?$/', $value) && ! preg_match('/^\d{1,3}(\.\d{3})+$/', $value)) {
            return (int) round((float) $value);
        }

        $digits = preg_replace('/\D/', '', $value);

        return $digits === '' ? null : (int) $digits;
    }
}

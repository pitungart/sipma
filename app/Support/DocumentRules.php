<?php

namespace App\Support;

use App\Enums\DocumentType;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Aturan per jenis dokumen pendaftar (Sistem → Unggahan berkas): wajib atau opsional, dan jenis
 * berkas yang diterima. Belum diatur = nilai bawaan (keputusan 6 Oktober 2026). Berlaku langsung
 * untuk semua pendaftaran (checklist pengajuan, syarat LOA, form unggah); dokumen yang sudah
 * diunggah tetap sah walau formatnya tidak lagi dipilih.
 *
 * Dikunci: Foto dan Paspor selalu wajib, Foto hanya gambar (dicetak di KTM), "Dokumen lain"
 * selalu opsional.
 */
final class DocumentRules
{
    /** Jenis berkas yang bisa dipilih; jpg juga menerima .jpeg */
    public const FORMATS = ['pdf', 'jpg', 'png'];

    public const IMAGE_FORMATS = ['jpg', 'png'];

    private const CACHE_KEY = 'settings.document_rules';

    private const KEY_PREFIX = 'document_rule.';

    /**
     * @return array{required: bool, formats: list<string>}
     */
    public static function defaults(DocumentType $type): array
    {
        return [
            'required' => in_array($type, [
                DocumentType::Photo,
                DocumentType::GuarantorFinancial,
                DocumentType::StudentFinancial,
                DocumentType::Declaration,
                DocumentType::MedicalStatement,
                DocumentType::Passport,
            ], true),
            'formats' => $type === DocumentType::Photo ? self::IMAGE_FORMATS : self::FORMATS,
        ];
    }

    /**
     * Wajib/opsional yang tidak bisa diubah: true/false terkunci, atau null bila bebas diatur.
     */
    public static function lockedRequired(DocumentType $type): ?bool
    {
        return match ($type) {
            DocumentType::Photo, DocumentType::Passport => true,
            DocumentType::Other => false,
            default => null,
        };
    }

    /**
     * Jenis berkas yang boleh dipilih untuk dokumen ini.
     *
     * @return list<string>
     */
    public static function selectableFormats(DocumentType $type): array
    {
        return $type === DocumentType::Photo ? self::IMAGE_FORMATS : self::FORMATS;
    }

    /**
     * @return array{required: bool, formats: list<string>}
     */
    public static function for(DocumentType $type): array
    {
        $saved = self::saved()[$type->value] ?? [];

        return self::normalize($type, [
            'required' => $saved['required'] ?? self::defaults($type)['required'],
            'formats' => $saved['formats'] ?? self::defaults($type)['formats'],
        ]);
    }

    public static function isRequired(DocumentType $type): bool
    {
        return self::for($type)['required'];
    }

    /**
     * @return list<string>
     */
    public static function formats(DocumentType $type): array
    {
        return self::for($type)['formats'];
    }

    /**
     * Ekstensi yang diterima validasi: jpg juga berarti jpeg.
     *
     * @return list<string>
     */
    public static function extensions(DocumentType $type): array
    {
        return collect(self::formats($type))
            ->flatMap(fn (string $format): array => $format === 'jpg' ? ['jpg', 'jpeg'] : [$format])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, array{required?: bool|string|int|null, formats?: list<string>|null}>  $rules  nilai DocumentType => aturan
     */
    public static function save(array $rules): void
    {
        foreach (DocumentType::cases() as $type) {
            if (! array_key_exists($type->value, $rules)) {
                continue;
            }

            $rule = self::normalize($type, [
                'required' => (bool) ($rules[$type->value]['required'] ?? false),
                'formats' => $rules[$type->value]['formats'] ?? [],
            ]);

            Setting::query()->updateOrCreate(
                ['key' => self::KEY_PREFIX.$type->value],
                ['value' => json_encode($rule)],
            );
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Kunci dan pilihan yang sah diterapkan; tanpa format yang sah, pakai bawaan.
     *
     * @param  array{required: mixed, formats: mixed}  $rule
     * @return array{required: bool, formats: list<string>}
     */
    private static function normalize(DocumentType $type, array $rule): array
    {
        $selectable = self::selectableFormats($type);
        // Urutan tetap seperti FORMATS, apa pun urutan pilihannya
        $formats = array_values(array_intersect($selectable, (array) $rule['formats']));

        return [
            'required' => self::lockedRequired($type) ?? (bool) $rule['required'],
            'formats' => $formats === [] ? self::defaults($type)['formats'] : $formats,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function saved(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()
            ->where('key', 'like', self::KEY_PREFIX.'%')
            ->pluck('value', 'key')
            ->mapWithKeys(fn (?string $value, string $key): array => [
                substr($key, strlen(self::KEY_PREFIX)) => json_decode((string) $value, true) ?: [],
            ])
            ->all());
    }
}

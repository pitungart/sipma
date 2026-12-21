<?php

namespace App\Support;

use App\Enums\DocumentType;
use App\Models\FileTemplate;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Template berkas (Sistem → Unggahan berkas, keputusan 26 Oktober 2026): Super Admin mengunggah,
 * mengganti, dan menghapus template per jenis dokumen pendaftar dan untuk MOU agen; peran lain
 * hanya mengunduh. Berkas di disk privat, diunduh lewat route files.template (wajib login).
 *
 * MOU selalu punya template: selama belum diunggah, berkas bawaan di resources/ yang dipakai.
 */
final class FileTemplates
{
    public const MOU = 'mou';

    /** PDF atau gambar saja agar template bisa dipratinjau langsung di peramban (30 November 2026) */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    public const MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
    ];

    public const MAX_KB = 5120;

    /** Template MOU sementara (dummy) — dipakai sampai Super Admin mengunggah template resmi KUI */
    public const MOU_FALLBACK = 'templates/mou-template.pdf';

    private const DIRECTORY = 'templates';

    /**
     * Nama yang boleh punya template: semua jenis dokumen, ditambah MOU.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return [...array_map(fn (DocumentType $type): string => $type->value, DocumentType::cases()), self::MOU];
    }

    /**
     * Nama unduhan baku (tanpa ekstensi), apa pun nama berkas yang diunggah:
     * "Template-Foto-3x4-KUI-Udayana". Mengikuti bahasa pengunduh.
     */
    public static function downloadBaseName(string $name): string
    {
        $label = $name === self::MOU ? 'MOU' : DocumentType::from($name)->getLabel();
        $words = preg_split('/[^A-Za-z0-9]+/', Str::ascii(str_replace('×', 'x', $label)), -1, PREG_SPLIT_NO_EMPTY);

        return implode('-', ['Template', ...array_map(fn (string $word): string => Str::ucfirst($word), $words), 'KUI', 'Udayana']);
    }

    /**
     * Nama unduhan lengkap; ekstensi selalu dari berkas tersimpan (bukan nama asli unggahan).
     */
    public static function downloadName(string $name, string $storedPath): string
    {
        $extension = pathinfo($storedPath, PATHINFO_EXTENSION);

        return self::downloadBaseName($name).($extension !== '' ? '.'.Str::lower($extension) : '');
    }

    public static function isValidName(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    /**
     * Template yang diunggah, per nama.
     *
     * @return array<string, FileTemplate>
     */
    public static function all(): array
    {
        return FileTemplate::query()->get()->keyBy('name')->all();
    }

    /**
     * Nama yang punya template unggahan (tanpa template bawaan MOU), untuk menampilkan tombol unduh.
     *
     * @return list<string>
     */
    public static function uploaded(): array
    {
        return FileTemplate::query()->pluck('name')->all();
    }

    public static function find(string $name): ?FileTemplate
    {
        return FileTemplate::query()->find($name);
    }

    /**
     * Ada template yang bisa diunduh (MOU selalu ada lewat berkas bawaan).
     */
    public static function has(string $name): bool
    {
        return $name === self::MOU || FileTemplate::query()->whereKey($name)->exists();
    }

    public static function store(string $name, UploadedFile $file, ?User $by = null): FileTemplate
    {
        abort_unless(self::isValidName($name), 404);

        Validator::validate(['file' => $file], ['file' => self::rules()]);

        $stored = PrivateFiles::store($file, self::DIRECTORY);
        $old = self::find($name)?->file_path;

        $template = DB::transaction(fn (): FileTemplate => FileTemplate::query()->updateOrCreate(
            ['name' => $name],
            [...$stored, 'uploaded_by' => $by?->getKey()],
        ));

        // Berkas lama dihapus setelah data baru tersimpan
        if ($old !== null && $old !== $stored['file_path']) {
            PrivateFiles::delete($old);
        }

        return $template;
    }

    public static function delete(string $name): void
    {
        $template = self::find($name);

        if ($template !== null) {
            $template->delete();
            PrivateFiles::delete($template->file_path);
        }
    }

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['file', 'mimes:'.implode(',', self::EXTENSIONS), 'extensions:'.implode(',', self::EXTENSIONS), 'max:'.self::MAX_KB];
    }

    public static function label(string $name): string
    {
        return DocumentType::tryFrom($name)?->getLabel() ?? __('admin.uploads.fields.mou');
    }

    public static function url(string $name): string
    {
        return route('files.template', ['name' => $name]);
    }
}

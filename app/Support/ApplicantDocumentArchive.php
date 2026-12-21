<?php

namespace App\Support;

use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Student;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Rapat KUI 1 Desember 2026: berkas pendaftar diunduh sekaligus sebagai ZIP, tidak satu per satu.
 * Isinya dokumen pendaftaran, bukti pembayaran, dan LOA, masing-masing hanya bila pengguna boleh
 * membukanya (Policy yang sama dengan tombol pratinjau). Satu pendaftar = berkas di akar ZIP;
 * unduhan massal = satu folder per pendaftar. Berkas ZIP sementara dan dihapus setelah terkirim.
 */
final class ApplicantDocumentArchive
{
    private const SESSION_KEY = 'applicant_document_archives';

    /**
     * Jumlah berkas sebelum ZIP ditutup dan dibuka lagi: addFile() menahan handle berkas sampai
     * close(), jadi ribuan berkas sekaligus bisa melewati batas berkas terbuka.
     */
    private const FLUSH_EVERY = 100;

    /** Sudah terkompresi; dikompres lagi hanya menambah waktu. */
    private const STORED = ['jpg', 'jpeg', 'png', 'webp', 'zip'];

    /**
     * Tautan unduh sekali pakai. Daftar pendaftar disimpan di session karena bisa terlalu panjang
     * untuk URL ("Pilih semua" pada hasil saringan).
     *
     * @param  array<int, string>  $studentIds
     */
    public static function prepare(array $studentIds, bool $folders, string $filename): string
    {
        $token = Str::random(32);

        session()->put(self::SESSION_KEY.'.'.$token, [
            'ids' => array_values($studentIds),
            'folders' => $folders,
            'filename' => $filename,
        ]);

        return route('files.applicant-documents', ['token' => $token]);
    }

    /**
     * @return array{ids: list<string>, folders: bool, filename: string}|null
     */
    public static function pull(string $token): ?array
    {
        return session()->pull(self::SESSION_KEY.'.'.$token);
    }

    public static function studentFilename(Student $student): string
    {
        return 'Dokumen-'.Str::slug(self::clean(self::folder($student))).'.zip';
    }

    public static function selectionFilename(): string
    {
        return 'Dokumen-pendaftar-'.now()->format('Y-m-d-His').'.zip';
    }

    /**
     * Berkas pendaftar yang boleh dibuka pengguna saat ini, urut seperti tab Dokumen:
     * nama di dalam ZIP => path di disk privat.
     *
     * @return array<string, string>
     */
    public static function entries(Student $student): array
    {
        $entries = [];
        $order = array_flip(array_map(fn (DocumentType $type): string => $type->value, DocumentType::cases()));

        $documents = $student->documents
            ->sortBy(fn (Document $document): string => sprintf('%02d-%s', $order[$document->type->value] ?? 99, $document->created_at))
            ->values();

        foreach ($documents as $document) {
            if (! Gate::allows('view', $document)) {
                continue;
            }

            $number = str_pad((string) (($order[$document->type->value] ?? 98) + 1), 2, '0', STR_PAD_LEFT);
            self::add($entries, "{$number} {$document->type->getLabel()}", $document->file_path);
        }

        $payment = $student->payment;

        if ($payment?->proof_file && Gate::allows('view', $payment)) {
            self::add($entries, __('admin.applicant.archive.payment_proof'), $payment->proof_file);
        }

        $loa = $student->loa;

        if ($loa?->file_path && Gate::allows('download', $loa)) {
            self::add($entries, 'LOA', $loa->file_path);
        }

        return $entries;
    }

    /**
     * @param  iterable<int, Student>  $students  dimuat dengan documents, payment, dan loa
     * @return array{path: string, files: int} path berkas ZIP sementara
     */
    public static function build(iterable $students, bool $folders): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sipma-docs-');
        $disk = Storage::disk(PrivateFiles::DISK);
        $folderNames = [];
        $files = 0;

        try {
            $zip = self::open($path, ZipArchive::OVERWRITE);

            foreach ($students as $student) {
                $entries = self::entries($student);

                if ($entries === []) {
                    continue;
                }

                $prefix = '';

                if ($folders) {
                    $prefix = self::unique($folderNames, self::clean(self::folder($student))).'/';
                }

                foreach ($entries as $entry => $file) {
                    $name = $prefix.$entry;
                    // Tanda UTF-8 agar "Pas Foto (3×4)" dan nama beraksen tampil benar di Windows/macOS
                    $zip->addFile($disk->path($file), $name, flags: ZipArchive::FL_ENC_UTF_8 | ZipArchive::FL_OVERWRITE);

                    if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::STORED, true)) {
                        $zip->setCompressionName($name, ZipArchive::CM_STORE);
                    }

                    if (++$files % self::FLUSH_EVERY === 0) {
                        $zip->close();
                        $zip = self::open($path);
                    }
                }
            }

            // ZIP tanpa isi tidak tertulis ke disk; pemanggil menolak unduhan kosong
            $zip->close();
        } catch (\Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return ['path' => $path, 'files' => $files];
    }

    /**
     * "SIPMA/0035/XII/26 - Mawar": nomor pendaftaran (atau paspor bila belum diajukan) + nama.
     */
    private static function folder(Student $student): string
    {
        return trim(($student->registration_number ?? $student->passport_number).' - '.$student->full_name, ' -');
    }

    /**
     * @param  array<string, string>  $entries
     */
    private static function add(array &$entries, string $name, string $file): void
    {
        if (! PrivateFiles::exists($file)) {
            return;
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $base = self::clean($name);
        $entry = $extension !== '' ? "{$base}.{$extension}" : $base;
        $counter = 2;

        // Jenis "Lainnya" bisa lebih dari satu berkas
        while (isset($entries[$entry])) {
            $entry = $extension !== '' ? "{$base} ({$counter}).{$extension}" : "{$base} ({$counter})";
            $counter++;
        }

        $entries[$entry] = $file;
    }

    /**
     * @param  array<string, true>  $used
     */
    private static function unique(array &$used, string $name): string
    {
        $candidate = $name;
        $counter = 2;

        while (isset($used[$candidate])) {
            $candidate = "{$name} ({$counter})";
            $counter++;
        }

        $used[$candidate] = true;

        return $candidate;
    }

    /**
     * Karakter yang tidak sah di nama berkas Windows/macOS (termasuk "/" pada nomor pendaftaran).
     */
    private static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $name)));

        return Str::limit($name, 120, '') ?: 'berkas';
    }

    private static function open(string $path, int $flags = 0): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($path, $flags) !== true) {
            throw new RuntimeException('ZIP dokumen pendaftar tidak bisa dibuat.');
        }

        return $zip;
    }
}

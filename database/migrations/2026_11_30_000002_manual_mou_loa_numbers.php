<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan 30 November 2026: nomor MOU dan LOA tidak lagi dibuat SIPMA. Keduanya lahir di
 * sistem penomoran surat universitas (MOU ditandatangani Rektor, mis. 25/UN14/HK.07.01/2024;
 * LOA ditandatangani WR4 via BSrE, mis. B/6314/UN14.I/TM.00.09/2026), jadi SIPMA hanya mencatat
 * nomor resminya. Penomoran otomatis tinggal untuk pendaftaran, kwitansi, dan KTM.
 *
 * - number_formats & number_sequences: baris `mou` dan `loa` dihapus.
 * - loas.loa_number: wajib (baris LOA hanya ada setelah diunggah bersama nomornya).
 * - mous.mou_number: tetap boleh kosong di database karena MOU yang menunggu/ditolak belum punya
 *   nomor; wajib diisi saat MOU disetujui (MouWorkflow::approve).
 * Nomor yang sudah tercatat tidak diubah.
 */
return new class extends Migration
{
    private const TYPES = ['mou', 'loa'];

    public function up(): void
    {
        DB::table('number_formats')->whereIn('type', self::TYPES)->delete();
        DB::table('number_sequences')->whereIn('type', self::TYPES)->delete();

        Schema::table('loas', function (Blueprint $table) {
            $table->string('loa_number', 100)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('loas', function (Blueprint $table) {
            $table->string('loa_number', 100)->nullable()->change();
        });

        // Susunan bawaan MOU/LOA tidak dikembalikan: NumberType tidak lagi mengenal kedua jenis ini.
    }
};

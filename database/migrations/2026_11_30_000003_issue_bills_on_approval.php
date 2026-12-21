<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Keputusan 30 November 2026: tagihan pembayaran terbit saat pendaftaran disetujui (status
 * `unpaid`), bukan saat bukti diunggah, agar pendaftar yang belum membayar tampil di menu
 * Pembayaran dan KUI bisa mengunggah bukti atas nama pendaftar.
 *
 * - payments.submitted_at: waktu bukti terakhir diunggah (kolom "Diunggah"); created_at kini =
 *   waktu tagihan terbit.
 * - Pendaftar berstatus disetujui yang belum punya pembayaran dibuatkan tagihannya (rincian dari
 *   biaya program, rekening VA terbaik untuk programnya).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('proof_file');
        });

        // Perkiraan untuk data lama: bukti yang menunggu verifikasi terakhir diganti pada updated_at
        DB::table('payments')->whereNotNull('proof_file')->where('status', 'pending')->update(['submitted_at' => DB::raw('updated_at')]);
        DB::table('payments')->whereNotNull('proof_file')->whereNull('submitted_at')->update(['submitted_at' => DB::raw('created_at')]);

        $students = DB::table('students')
            ->join('programs', 'programs.id', '=', 'students.program_id')
            ->where('students.status', 'approved')
            ->whereNull('students.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('payments')->whereColumn('payments.student_id', 'students.id'))
            ->get(['students.id', 'students.program_id', 'students.updated_at', 'programs.admission_fee', 'programs.tuition_fee']);

        foreach ($students as $student) {
            $account = DB::table('payment_accounts')
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('program_id')->orWhere('program_id', $student->program_id))
                ->orderByRaw('program_id is null')
                ->first(['id', 'va_number']);

            $items = [
                'admission_fee' => number_format((float) $student->admission_fee, 2, '.', ''),
                'tuition_fee' => number_format((float) $student->tuition_fee, 2, '.', ''),
            ];

            DB::table('payments')->insert([
                'id' => (string) Str::orderedUuid(),
                'student_id' => $student->id,
                'items' => json_encode($items),
                'amount' => number_format(array_sum(array_map('floatval', $items)), 2, '.', ''),
                'payment_account_id' => $account?->id,
                'va_number' => $account?->va_number,
                'status' => 'unpaid',
                'created_at' => $student->updated_at ?? now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('payments')->where('status', 'unpaid')->whereNull('proof_file')->delete();

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('submitted_at');
        });
    }
};

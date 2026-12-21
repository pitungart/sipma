<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan 30 November 2026: satu transaksi per pendaftar per program. Biaya pendaftaran dan
 * biaya kuliah tidak lagi dibayar terpisah, melainkan menjadi rincian (`items`) dari satu
 * pembayaran: satu VA, satu bukti, satu verifikasi, satu kwitansi. Rekening VA tidak lagi
 * dibedakan per jenis biaya.
 *
 * Pembayaran lama digabung per pendaftar:
 * - semua jenis biaya terverifikasi → satu pembayaran terverifikasi (kwitansi pertama dipakai);
 * - selain itu → menunggu verifikasi dengan bukti terakhir, atau ditolak bila satu-satunya bukti
 *   yang tersisa memang ditolak.
 * Berkas bukti dari baris yang digabung dibiarkan di disk (tidak dihapus otomatis).
 */
return new class extends Migration
{
    private const TYPES = ['admission_fee', 'tuition_fee'];

    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->json('items')->nullable()->after('student_id'); // {"admission_fee": "500000.00", ...}
        });

        $this->combine();

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('type');
            $table->unique('student_id');
        });

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('fee_type');
        });
    }

    public function down(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->string('fee_type', 20)->nullable()->after('va_number');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['student_id']);
            $table->string('type', 20)->default('admission_fee')->after('student_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('items');
        });
    }

    private function combine(): void
    {
        $rows = DB::table('payments')->orderBy('created_at')->get()->groupBy('student_id');

        foreach ($rows as $studentId => $payments) {
            $program = DB::table('students')
                ->join('programs', 'programs.id', '=', 'students.program_id')
                ->where('students.id', $studentId)
                ->first(['programs.admission_fee', 'programs.tuition_fee']);

            // Nominal dari bukti yang sudah ada; jenis yang belum pernah dibayar diambil dari program
            $items = [];
            foreach (self::TYPES as $type) {
                $paid = $payments->where('type', $type)->sortByDesc('updated_at')->first();
                $items[$type] = number_format((float) ($paid->amount ?? $program->{$type} ?? 0), 2, '.', '');
            }

            $verified = $payments->where('status', 'verified');
            $allVerified = collect(self::TYPES)->every(fn (string $type): bool => $verified->contains('type', $type));
            $latest = $payments->sortByDesc('updated_at')->first();
            $pending = $payments->where('status', 'pending')->sortByDesc('updated_at')->first();

            if ($allVerified) {
                $keep = $verified->sortBy('verified_at')->first();
                $lastVerified = $verified->sortByDesc('verified_at')->first();
                $attributes = [
                    'status' => 'verified',
                    'receipt_number' => $verified->whereNotNull('receipt_number')->sortBy('verified_at')->first()?->receipt_number,
                    'verified_by' => $lastVerified->verified_by,
                    'verified_at' => $lastVerified->verified_at,
                    'rejection_note' => null,
                ];
            } else {
                $keep = $pending ?? $latest;
                $rejected = $keep->status === 'rejected';
                $attributes = [
                    'status' => $rejected ? 'rejected' : 'pending',
                    'receipt_number' => null,
                    'verified_by' => $rejected ? $keep->verified_by : null,
                    'verified_at' => $rejected ? $keep->verified_at : null,
                    'rejection_note' => $rejected ? $keep->rejection_note : null,
                ];
            }

            DB::table('payments')->where('id', $keep->id)->update([
                ...$attributes,
                'items' => json_encode($items),
                'amount' => number_format(array_sum(array_map('floatval', $items)), 2, '.', ''),
            ]);

            DB::table('payments')->where('student_id', $studentId)->where('id', '!=', $keep->id)->delete();
        }
    }
};

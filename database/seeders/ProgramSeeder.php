<?php

namespace Database\Seeders;

use App\Models\Faculty;
use App\Models\Program;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Program short course internasional dari brosur KUI "International Short Course Program"
 * (diterima 22 Desember 2026): 14 program, 9 aktif sesuai lingkup SIPMA.
 *
 * - UISP dibuka satu jalur (Social Anthropology). Personal Trainer & Physiotherapy, Intercultural
 *   Communications, dan Tropical Coastal Ecology nonaktif; Super Admin bisa mengaktifkannya.
 * - Internship nonaktif: alur kerja samanya institusional, di luar lingkup pendaftaran SIPMA.
 *   "Exchange Program" di brosur tidak punya fakultas maupun nama program, jadi tidak dimasukkan.
 * - Dua program bernama "Internship"; fakultasnya ditulis di nama supaya bisa dibedakan.
 * - `replaces`: kode program contoh lama yang diganti di tempat, sehingga pendaftar, MOU, dan
 *   rekeningnya tetap terhubung.
 * - Brosur tidak memuat deskripsi, durasi, dan biaya. Deskripsi disusun dari nama program; biaya
 *   sengaja 0 sampai ada tarif resmi (SK Rektor). Biaya dan status aktif program yang sudah ada
 *   tidak ditimpa saat seeder dijalankan ulang. Semua nominal dalam Rupiah.
 */
class ProgramSeeder extends Seeder
{
    /**
     * @var list<array{code: string, name: string, faculty: string, description: string, replaces?: string, is_active?: bool}>
     */
    private const PROGRAMS = [
        ['code' => 'ND-BIPA', 'name' => 'Bahasa Indonesia bagi Penutur Asing (BIPA)', 'faculty' => 'FIB', 'description' => 'Kelas bahasa Indonesia untuk penutur asing.'],
        ['code' => 'ND-BIPAS', 'name' => 'Bali International Program on Asian Studies (BIPAS)', 'faculty' => 'FIB', 'description' => 'Studi Asia untuk mahasiswa asing.', 'replaces' => 'ND-BALI-STUDIES'],
        ['code' => 'ND-UISP-ANTHRO', 'name' => 'Udayana International Study Program - Social Anthropology', 'faculty' => 'FIB', 'description' => 'Antropologi sosial untuk mahasiswa asing.', 'replaces' => 'ND-SOCIAL'],
        ['code' => 'ND-IBSN', 'name' => 'International Business Study Network (IBSN)', 'faculty' => 'FEB', 'description' => 'Studi bisnis internasional untuk mahasiswa asing.', 'replaces' => 'ND-BUSINESS'],
        ['code' => 'ND-UISP-PTP', 'name' => 'Udayana International Study Program - Personal Trainer & Physiotherapy', 'faculty' => 'FK', 'description' => 'Pelatihan kebugaran dan fisioterapi untuk mahasiswa asing.', 'is_active' => false],
        ['code' => 'ND-SPORT-PHYSIO', 'name' => 'Sport and Physiotherapy', 'faculty' => 'FK', 'description' => 'Olahraga dan fisioterapi untuk mahasiswa asing.', 'replaces' => 'ND-MARINE'],
        ['code' => 'ND-ELECTIVE', 'name' => 'Elective Study', 'faculty' => 'FK', 'description' => 'Studi elektif bidang kedokteran untuk mahasiswa asing.', 'replaces' => 'ND-MED-ELECTIVE'],
        ['code' => 'ND-TROPICAL-ENG', 'name' => 'Tropical Engineering', 'faculty' => 'FT', 'description' => 'Bidang teknik di wilayah tropis.', 'replaces' => 'ND-ENG-EXCHANGE'],
        ['code' => 'ND-INTERNSHIP-FT', 'name' => 'Internship (Faculty of Engineering)', 'faculty' => 'FT', 'description' => 'Magang bidang teknik.', 'is_active' => false],
        ['code' => 'ND-GOBALI', 'name' => 'GoBali Study Program', 'faculty' => 'FPAR', 'description' => 'Studi pariwisata di Bali untuk mahasiswa asing.', 'replaces' => 'ND-TOURISM'],
        ['code' => 'ND-UPSKILL', 'name' => 'Upskill Program: Biodiversity Conservation and Ecotourism', 'faculty' => 'FMIPA', 'description' => 'Konservasi keanekaragaman hayati dan ekowisata.', 'replaces' => 'ND-TROPICAL-AGRI'],
        ['code' => 'ND-INTERCULTURAL', 'name' => 'Intercultural Communications in Multifaceted Globalization', 'faculty' => 'FISIP', 'description' => 'Komunikasi antarbudaya di era globalisasi.', 'is_active' => false],
        ['code' => 'ND-INTERNSHIP-FP', 'name' => 'Internship (Faculty of Agriculture)', 'faculty' => 'FP', 'description' => 'Magang bidang pertanian.', 'is_active' => false],
        ['code' => 'ND-TROPICAL-COASTAL', 'name' => 'Tropical Coastal Ecology and Community Based Management', 'faculty' => 'PASCA', 'description' => 'Ekologi pesisir tropis dan pengelolaan berbasis masyarakat.', 'is_active' => false],
    ];

    public function run(): void
    {
        $faculties = Faculty::query()->pluck('id', 'code');

        foreach (self::PROGRAMS as $data) {
            $facultyId = $faculties[$data['faculty']] ?? null;

            if ($facultyId === null) {
                $this->command?->warn("Fakultas {$data['faculty']} belum ada, program {$data['code']} dilewati.");

                continue;
            }

            $program = Program::query()->where('code', $data['code'])->first()
                ?? Program::query()->where('code', $data['replaces'] ?? null)->first()
                ?? new Program([
                    'admission_fee' => 0, // menunggu tarif resmi dari KUI
                    'tuition_fee' => 0,
                    'is_active' => $data['is_active'] ?? true,
                ]);

            $program->fill([
                'code' => $data['code'],
                'faculty_id' => $facultyId,
                'name' => $data['name'],
                'slug' => Str::slug($data['name']),
                'description' => $data['description'],
            ])->save();
        }

        $this->command?->info('Program non-degree: '.count(self::PROGRAMS).' baris.');
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Enums\PaymentType;
use App\Enums\StudentStatus;
use App\Enums\TeachingRole;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\CountryResource;
use App\Filament\Admin\Resources\FacultyResource;
use App\Filament\Admin\Resources\LecturerResource;
use App\Filament\Admin\Resources\PaymentAccountResource;
use App\Filament\Admin\Resources\ProgramResource;
use App\Filament\Admin\Resources\UserResource;
use App\Models\Country;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Lecturer;
use App\Models\PaymentAccount;
use App\Models\Program;
use App\Models\Student;
use App\Models\TeachingDecree;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MasterDataPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_super_admin_sees_every_master_data_resource(): void
    {
        $this->actingAs($this->superAdmin());

        foreach ($this->resources() as $resource) {
            $this->assertTrue($resource::canViewAny(), $resource.' should be visible to the super admin');
        }
    }

    public function test_faculty_admin_only_manages_programs(): void
    {
        $this->actingAs($this->facultyAdmin());

        $this->assertTrue(ProgramResource::canViewAny());

        $this->assertFalse(FacultyResource::canViewAny());
        $this->assertFalse(UserResource::canViewAny());
        $this->assertFalse(PaymentAccountResource::canViewAny());
        $this->assertFalse(CountryResource::canViewAny());
    }

    public function test_faculty_admin_only_sees_programs_of_their_own_faculty(): void
    {
        $admin = $this->facultyAdmin();
        $own = $this->program($admin->faculty, 'ND-OWN');
        $other = $this->program(Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']), 'ND-OTHER');

        Livewire::actingAs($admin)
            ->test(ProgramResource\Pages\ManagePrograms::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_faculty_admin_cannot_move_a_program_to_another_faculty(): void
    {
        $admin = $this->facultyAdmin();
        $otherFaculty = Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']);

        Livewire::actingAs($admin)
            ->test(ProgramResource\Pages\ManagePrograms::class)
            ->callAction(CreateAction::class, data: [
                'faculty_id' => $otherFaculty->id,
                'name' => 'Selundupan',
                'code' => 'ND-X',
            ])
            ->assertHasActionErrors(['faculty_id']);

        $this->assertDatabaseCount('programs', 0);
    }

    public function test_super_admin_creates_a_program_with_rupiah_fees(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']);

        Livewire::actingAs($this->superAdmin())
            ->test(ProgramResource\Pages\ManagePrograms::class)
            ->callAction(CreateAction::class, data: [
                'faculty_id' => $faculty->id,
                'name' => 'Indonesian Language for Foreign Speakers',
                'code' => 'nd-bipa',
                'admission_fee' => 500000,
                'tuition_fee' => 7500000,
            ])
            ->assertHasNoActionErrors();

        $program = Program::firstOrFail();

        $this->assertSame('ND-BIPA', $program->code); // kode selalu huruf besar
        $this->assertSame('indonesian-language-for-foreign-speakers', $program->slug);
        $this->assertSame('500000.00', $program->admission_fee);
    }

    public function test_administrator_list_leaves_out_students_and_agents(): void
    {
        $superAdmin = $this->superAdmin();
        $facultyAdmin = $this->facultyAdmin();
        $student = User::factory()->create(['role' => UserRole::Student]);
        $agent = User::factory()->create(['role' => UserRole::Agent]);

        Livewire::actingAs($superAdmin)
            ->test(UserResource\Pages\ManageUsers::class)
            ->assertCanSeeTableRecords([$superAdmin, $facultyAdmin])
            ->assertCanNotSeeTableRecords([$student, $agent]);
    }

    public function test_faculty_is_required_for_a_faculty_administrator(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(UserResource\Pages\ManageUsers::class)
            ->callAction(CreateAction::class, data: [
                'name' => 'Admin FIB',
                'email' => 'admin.fib@unud.test',
                'role' => UserRole::Admin->value,
                'password' => 'rahasia-sekali',
            ])
            ->assertHasActionErrors(['faculty_id']);
    }

    public function test_countries_are_read_only_in_the_panel(): void
    {
        $this->assertFalse(CountryResource::canCreate());
        $this->assertSame(['index'], array_keys(CountryResource::getPages()));
    }

    public function test_country_list_renders_and_can_be_switched_off(): void
    {
        $this->seed(CountrySeeder::class);

        $this->actingAs($this->superAdmin())
            ->get('/admin/countries')
            ->assertOk()
            ->assertSee('Andorra');

        $indonesia = Country::find('ID');

        Livewire::actingAs($this->superAdmin())
            ->test(CountryResource\Pages\ManageCountries::class)
            ->set('tableSearch', 'Indonesia')
            ->assertCanSeeTableRecords([$indonesia])
            ->call('updateTableColumnState', 'is_active', $indonesia->code, false);

        // Negara nonaktif hilang dari pilihan di formulir pendaftaran.
        $this->assertArrayNotHasKey('ID', Country::options());
    }

    public function test_admin_panel_is_in_english_by_default(): void
    {
        // Header kolom hanya dirender bila tabelnya berisi.
        $this->program(Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']), 'ND-BIPA');

        $html = $this->actingAs($this->superAdmin())
            ->get('/admin/programs')
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<html\s+lang="en"/', $html);
        $this->assertStringContainsString('Master data', $html);
        $this->assertStringContainsString('Admission fee', $html);
    }

    /**
     * Satu bahasa per test: Filament membangun label grup navigasi sekali per instance aplikasi
     * (binding scoped), sedangkan di produksi tiap request memakai instance baru.
     */
    public function test_admin_panel_follows_the_chosen_language(): void
    {
        // Header kolom hanya dirender bila tabelnya berisi.
        $this->program(Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']), 'ND-BIPA');

        $html = $this->actingAs($this->superAdmin())
            ->withCookie('locale', 'id')
            ->get('/admin/programs')
            ->assertOk()
            ->getContent();

        // Bukan sekadar lang="id": atribut itu juga ada pada tautan di pemilih bahasa.
        $this->assertMatchesRegularExpression('/<html\s+lang="id"/', $html);
        $this->assertStringContainsString('Data master', $html);
        $this->assertStringContainsString('Biaya pendaftaran', $html);
    }

    public function test_master_pages_show_entity_tabs_for_what_the_role_may_open(): void
    {
        // Admin Fakultas hanya punya Program dan Dosen, bukan Fakultas. Diperiksa lebih dulu karena
        // navigasi Filament tersimpan per instance aplikasi.
        $this->actingAs($this->facultyAdmin())
            ->get('/admin/programs')
            ->assertOk()
            ->assertSee('sipma-master-tabs', false)
            ->assertSee('/admin/lecturers', false)
            ->assertDontSee('/admin/faculties', false);

        $html = $this->actingAs($this->superAdmin())
            ->get('/admin/programs')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('sipma-master-tabs', $html);
        $this->assertStringContainsString('/admin/faculties', $html);
    }

    public function test_status_switch_saves_immediately(): void
    {
        $program = $this->program(Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']), 'ND-BIPA');

        Livewire::actingAs($this->superAdmin())
            ->test(ProgramResource\Pages\ManagePrograms::class)
            ->call('updateTableColumnState', 'is_active', $program->getKey(), false);

        $this->assertFalse($program->fresh()->is_active);
    }

    public function test_faculty_with_programs_cannot_be_deleted(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']);
        $empty = Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']);
        $this->program($faculty, 'ND-BIPA');

        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->assertTableActionHidden(DeleteAction::class, $faculty->getKey())
            ->assertTableActionVisible('deleteBlocked', $faculty->getKey())
            ->callTableAction(DeleteAction::class, $empty->getKey());

        $this->assertModelMissing($empty);
    }

    public function test_faculty_create_and_edit_from_the_table(): void
    {
        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->callAction(CreateAction::class, data: ['name' => 'Fakultas Teknik', 'code' => ' ft '])
            ->assertHasNoActionErrors();

        $faculty = Faculty::where('code', 'FT')->sole();

        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->callTableAction(EditAction::class, $faculty->getKey(), data: ['name' => 'Fakultas Teknik Sipil', 'code' => 'FTS'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(['Fakultas Teknik Sipil', 'FTS'], [$faculty->fresh()->name, $faculty->fresh()->code]);
    }

    public function test_saved_master_record_moves_to_the_top_until_reload(): void
    {
        $ekonomi = Faculty::create(['name' => 'Fakultas Ekonomi', 'code' => 'FEB']);
        $hukum = Faculty::create(['name' => 'Fakultas Hukum', 'code' => 'FH']);

        // Urut nama: "Zoologi" mestinya paling bawah, tapi setelah ditambah naik ke atas
        $page = Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->callAction(CreateAction::class, data: ['name' => 'Fakultas Zoologi', 'code' => 'FZ']);
        $zoologi = Faculty::where('code', 'FZ')->sole();

        $page->assertCanSeeTableRecords([$zoologi, $ekonomi, $hukum], inOrder: true)
            ->assertSeeHtml('sipma-row-pinned');

        // Setelah diubah, data yang diubah yang naik; sisanya tetap urut nama
        $page->callTableAction(EditAction::class, $hukum->getKey(), data: ['name' => 'Fakultas Hukum', 'code' => 'FHK'])
            ->assertCanSeeTableRecords([$hukum, $ekonomi, $zoologi], inOrder: true);

        // Muat ulang: kembali ke urutan biasa tanpa sorot
        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->assertCanSeeTableRecords([$ekonomi, $hukum, $zoologi], inOrder: true)
            ->assertDontSeeHtml('sipma-row-pinned');
    }

    public function test_faculty_used_by_lecturers_or_admins_cannot_be_deleted_and_says_why(): void
    {
        $withLecturer = Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']);
        Lecturer::create(['faculty_id' => $withLecturer->id, 'name' => 'Dr. Made', 'nip' => '198001012005011001']);
        $withAdmin = $this->facultyAdmin()->faculty;
        $unused = Faculty::create(['name' => 'Fakultas Hukum', 'code' => 'FH']);

        $this->app->setLocale('id');

        $this->assertSame('Tidak bisa dihapus: masih dipakai oleh 1 dosen.', FacultyResource::deleteBlockedReason($withLecturer));
        $this->assertSame('Tidak bisa dihapus: masih dipakai oleh 1 admin fakultas.', FacultyResource::deleteBlockedReason($withAdmin));
        $this->assertNull(FacultyResource::deleteBlockedReason($unused));

        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->assertTableActionHidden(DeleteAction::class, $withLecturer->getKey())
            ->assertTableActionHidden(DeleteAction::class, $withAdmin->getKey())
            ->assertTableActionHidden('deleteBlocked', $unused->getKey())
            ->assertSeeHtml('masih dipakai oleh 1 dosen')
            ->callTableAction(DeleteAction::class, $unused->getKey());

        $this->assertModelExists($withLecturer);
        $this->assertModelMissing($unused);
    }

    public function test_program_in_use_cannot_be_deleted_and_suggests_switching_off(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']);
        $withStudents = $this->program($faculty, 'ND-STU');
        $withCourse = $this->program($faculty, 'ND-CRS');
        $withAccount = $this->program($faculty, 'ND-ACC');
        $unused = $this->program($faculty, 'ND-NEW');

        // Mahasiswa yang diarsipkan tetap dihitung: datanya masih merujuk ke program ini
        $this->student($withStudents);
        $this->student($withStudents)->delete();
        Course::create(['program_id' => $withCourse->id, 'code' => 'BIPA-1', 'name' => 'Membaca', 'credits' => 2])->delete();
        PaymentAccount::create(['bank_name' => 'BNI', 'account_name' => 'KUI', 'va_number' => '988001', 'fee_type' => PaymentType::TuitionFee, 'program_id' => $withAccount->id]);

        $this->app->setLocale('id');

        $this->assertSame(
            'Tidak bisa dihapus: masih dipakai oleh 2 pendaftar/mahasiswa. Nonaktifkan saja agar tidak dipakai lagi.',
            ProgramResource::deleteBlockedReason($withStudents),
        );
        $this->assertStringContainsString('1 mata kuliah', ProgramResource::deleteBlockedReason($withCourse));
        $this->assertStringContainsString('1 rekening khusus program', ProgramResource::deleteBlockedReason($withAccount));
        $this->assertNull(ProgramResource::deleteBlockedReason($unused));

        $page = Livewire::actingAs($this->superAdmin())->test(ProgramResource\Pages\ManagePrograms::class);

        foreach ([$withStudents, $withCourse, $withAccount] as $program) {
            $page->assertTableActionHidden(DeleteAction::class, $program->getKey())
                ->assertTableActionVisible('deleteBlocked', $program->getKey());
        }

        $page->call('loadTable')
            ->assertSeeHtml('masih dipakai oleh 2 pendaftar')
            ->callTableAction(DeleteAction::class, $unused->getKey());

        $this->assertSoftDeleted($unused);
        $this->assertNotSoftDeleted($withStudents);
    }

    public function test_lecturer_listed_in_a_teaching_decree_cannot_be_deleted(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']);
        $program = $this->program($faculty, 'ND-BIPA');
        $reading = Course::create(['program_id' => $program->id, 'code' => 'BIPA-1', 'name' => 'Membaca', 'credits' => 2]);
        $writing = Course::create(['program_id' => $program->id, 'code' => 'BIPA-2', 'name' => 'Menulis', 'credits' => 2]);
        $assigned = Lecturer::create(['faculty_id' => $faculty->id, 'name' => 'Dr. Made', 'nip' => '198001012005011001']);
        $free = Lecturer::create(['faculty_id' => $faculty->id, 'name' => 'Dr. Ayu', 'nip' => '198001012005012002']);

        // Dua mata kuliah di SK yang sama tetap dihitung satu SK; SK yang diarsipkan ikut dihitung
        foreach ([['SK/1', false], ['SK/2', true]] as [$number, $archived]) {
            $decree = TeachingDecree::create(['faculty_id' => $faculty->id, 'decree_number' => $number, 'decree_date' => '2026-10-01', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31']);
            $decree->assignments()->create(['lecturer_id' => $assigned->id, 'course_id' => $reading->id, 'role' => TeachingRole::Lecturer]);
            $decree->assignments()->create(['lecturer_id' => $assigned->id, 'course_id' => $writing->id, 'role' => TeachingRole::Coordinator]);
            $archived && $decree->delete();
        }

        $this->app->setLocale('id');

        $this->assertSame(
            'Tidak bisa dihapus: masih dipakai oleh 2 SK Mengajar. Nonaktifkan saja agar tidak dipakai lagi.',
            LecturerResource::deleteBlockedReason($assigned),
        );
        $this->assertNull(LecturerResource::deleteBlockedReason($free));

        Livewire::actingAs($this->superAdmin())
            ->test(LecturerResource\Pages\ManageLecturers::class)
            ->assertTableActionHidden(DeleteAction::class, $assigned->getKey())
            ->assertTableActionVisible('deleteBlocked', $assigned->getKey())
            ->assertSeeHtml('masih dipakai oleh 2 SK Mengajar')
            ->callTableAction(DeleteAction::class, $free->getKey());

        $this->assertSoftDeleted($free);
        $this->assertNotSoftDeleted($assigned);
    }

    public function test_archived_lecturers_still_block_deleting_their_faculty(): void
    {
        $faculty = Faculty::create(['name' => 'Fakultas Teknik', 'code' => 'FT']);
        Lecturer::create(['faculty_id' => $faculty->id, 'name' => 'Dr. Made', 'nip' => '198001012005011001'])->delete();

        $this->assertNotNull(FacultyResource::deleteBlockedReason($faculty));

        Livewire::actingAs($this->superAdmin())
            ->test(FacultyResource\Pages\ManageFaculties::class)
            ->assertTableActionHidden(DeleteAction::class, $faculty->getKey());
    }

    public function test_every_master_table_shows_ten_rows_by_default(): void
    {
        $this->actingAs($this->superAdmin());

        $pages = [
            FacultyResource\Pages\ManageFaculties::class,
            ProgramResource\Pages\ManagePrograms::class,
            PaymentAccountResource\Pages\ManagePaymentAccounts::class,
            CountryResource\Pages\ManageCountries::class,
            UserResource\Pages\ManageUsers::class,
        ];

        foreach ($pages as $page) {
            $this->assertSame(10, Livewire::test($page)->instance()->getTableRecordsPerPage(), $page);
        }
    }

    public function test_faculty_admin_cannot_open_the_country_page(): void
    {
        $this->actingAs($this->facultyAdmin())
            ->get('/admin/countries')
            ->assertForbidden();
    }

    /**
     * @return list<class-string<\Filament\Resources\Resource>>
     */
    private function resources(): array
    {
        return [
            FacultyResource::class,
            ProgramResource::class,
            PaymentAccountResource::class,
            CountryResource::class,
            UserResource::class,
        ];
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::SuperAdmin]);
    }

    private function facultyAdmin(): User
    {
        $faculty = Faculty::create(['name' => 'Fakultas Ilmu Budaya', 'code' => 'FIB']);

        return User::factory()->create(['role' => UserRole::Admin, 'faculty_id' => $faculty->id]);
    }

    private function student(Program $program): Student
    {
        return Student::create([
            'program_id' => $program->id,
            'full_name' => 'Emma '.uniqid(),
            'email' => uniqid().'@example.test',
            'passport_number' => 'X'.random_int(100000, 999999),
            'status' => StudentStatus::Submitted,
        ]);
    }

    private function program(Faculty $faculty, string $code): Program
    {
        return Program::create([
            'faculty_id' => $faculty->id,
            'name' => 'Program '.$code,
            'code' => $code,
        ]);
    }
}

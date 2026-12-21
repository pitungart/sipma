<?php

namespace Tests\Feature\MasterData;

use App\Models\Country;
use App\Models\Faculty;
use App\Models\PaymentAccount;
use App\Models\Program;
use Database\Seeders\CountrySeeder;
use Database\Seeders\FacultySeeder;
use Database\Seeders\ProgramSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_country_seeder_fills_the_iso_list_and_can_be_rerun(): void
    {
        $this->seed(CountrySeeder::class);
        $count = Country::count();

        $this->seed(CountrySeeder::class);

        $this->assertSame($count, Country::count());
        $this->assertSame(250, $count); // 249 kode ISO 3166-1 + XK (Kosovo)
        $this->assertSame('Indonesia', Country::find('ID')->name_en);
        $this->assertSame('Belanda', Country::find('NL')->name_id);
    }

    public function test_country_name_and_options_follow_the_active_language(): void
    {
        Country::create(['code' => 'NL', 'name_en' => 'Netherlands', 'name_id' => 'Belanda']);
        Country::create(['code' => 'JP', 'name_en' => 'Japan', 'name_id' => 'Jepang']);

        $this->assertSame('Netherlands', Country::find('NL')->name);
        $this->assertSame(['JP' => 'Japan', 'NL' => 'Netherlands'], Country::options());

        app()->setLocale('id');

        $this->assertSame('Belanda', Country::find('NL')->name);
        $this->assertSame(['NL' => 'Belanda', 'JP' => 'Jepang'], Country::options());
    }

    public function test_inactive_country_is_not_offered(): void
    {
        Country::create(['code' => 'JP', 'name_en' => 'Japan', 'name_id' => 'Jepang', 'is_active' => false]);

        $this->assertSame([], Country::options());
    }

    public function test_faculty_and_program_seeders_are_idempotent(): void
    {
        $this->seed(FacultySeeder::class);
        $this->seed(ProgramSeeder::class);
        $this->seed(FacultySeeder::class);
        $this->seed(ProgramSeeder::class);

        $this->assertSame(14, Faculty::count());
        $this->assertSame(14, Program::count());
        $this->assertSame(9, Program::where('is_active', true)->count()); // sesuai lingkup SIPMA
        $this->assertNotNull(Program::where('code', 'ND-BIPA')->first()->faculty_id);
    }

    public function test_program_seeder_renames_sample_programs_and_keeps_fees(): void
    {
        $this->seed(FacultySeeder::class);
        $sample = $this->program('ND-MARINE');
        $sample->update(['admission_fee' => 500_000, 'is_active' => false]);

        $this->seed(ProgramSeeder::class);

        $sample->refresh();
        $this->assertSame('ND-SPORT-PHYSIO', $sample->code);
        $this->assertSame('FK', $sample->faculty->code);
        $this->assertSame('500000.00', $sample->admission_fee);
        $this->assertFalse($sample->is_active);
        $this->assertSame(14, Program::count());
    }

    public function test_every_active_program_is_open_for_registration(): void
    {
        $open = $this->program('ND-OPEN');
        $this->program('ND-OFF')->update(['is_active' => false]);

        $this->assertSame([$open->id], Program::openForRegistration()->pluck('id')->all());
    }

    public function test_payment_account_scope_matches_specific_and_general_accounts(): void
    {
        $program = $this->program();
        $other = $this->program('ND-OTHER');

        $general = PaymentAccount::create([
            'bank_name' => 'BNI', 'account_name' => 'Universitas Udayana',
            'va_number' => '8001000000001',
        ]);
        $programOnly = PaymentAccount::create([
            'bank_name' => 'BNI', 'account_name' => 'Universitas Udayana',
            'va_number' => '8001000000002', 'program_id' => $program->id,
        ]);
        PaymentAccount::create([
            'bank_name' => 'BNI', 'account_name' => 'Universitas Udayana',
            'va_number' => '8001000000003', 'program_id' => $other->id,
        ]);
        PaymentAccount::create([
            'bank_name' => 'BNI', 'account_name' => 'Universitas Udayana',
            'va_number' => '8001000000004', 'is_active' => false,
        ]);

        $matched = PaymentAccount::for($program->id)->pluck('id')->all();

        sort($matched);
        $expected = [$general->id, $programOnly->id];
        sort($expected);

        $this->assertSame($expected, $matched);
        $this->assertTrue(PaymentAccount::bestFor($program->id)->is($programOnly), 'the program account wins over the general one');
        $this->assertTrue(PaymentAccount::bestFor(null)->is($general));
    }

    private function program(string $code = 'ND-BIPA'): Program
    {
        $faculty = Faculty::firstOrCreate(['code' => 'FIB'], ['name' => 'Fakultas Ilmu Budaya']);

        return Program::create([
            'faculty_id' => $faculty->id,
            'name' => 'Program '.$code,
            'code' => $code,
        ]);
    }
}

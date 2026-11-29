<?php

namespace App\Filament\Admin\Resources\Concerns;

use App\Filament\Admin\Resources\Pages\ManageMasterData;
use Closure;
use Filament\Actions\CreateAction as PageCreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\CreateAction;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\RestoreAction;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Pola halaman master data dari template: satu halaman daftar, tambah/ubah lewat modal,
 * tab antar entitas di atas tabel, status sebagai sakelar langsung, aksi baris berupa ikon.
 *
 * @mixin Resource
 */
trait MasterData
{
    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.master_data');
    }

    /**
     * Sentence case (R-2.14): label navigasi tidak di-Title Case-kan Filament.
     */
    public static function getNavigationLabel(): string
    {
        return static::getPluralModelLabel();
    }

    /**
     * Satu kalimat di bawah judul halaman.
     */
    abstract public static function masterDescription(): string;

    /**
     * Lebar modal tambah/ubah; form yang panjang menimpanya.
     */
    public static function modalWidth(): MaxWidth
    {
        return MaxWidth::Large;
    }

    /**
     * Pengaturan bersama tabel: tab entitas di kepala kartu (bila lebih dari satu yang boleh dibuka,
     * mis. Admin Fakultas hanya punya Program dan Dosen) dan tombol tambah di empty state.
     */
    public static function masterTable(Table $table): Table
    {
        return $table
            ->header(fn () => ($tabs = static::masterTabs())->count() > 1 ? view('filament.admin.master-tabs', ['tabs' => $tabs]) : null)
            ->emptyStateIcon('lucide-database')
            ->emptyStateHeading(__('admin.master.empty_heading'))
            ->emptyStateDescription(static::canCreate() ? __('admin.master.empty_description') : __('admin.master.empty_description_readonly'))
            ->emptyStateActions(static::canCreate() ? [
                static::configureFormAction(CreateAction::make())
                    ->label(__('admin.master.add'))
                    ->color('gray'),
            ] : [])
            // Semua tabel master data mulai dari 10 baris per halaman
            ->paginationPageOptions([10, 25, 50, 100])
            ->defaultPaginationPageOption(10);
    }

    /**
     * Resource yang meminjam pola halaman ini tetapi bukan master data menimpanya dengan false.
     */
    public static function showsInMasterTabs(): bool
    {
        return true;
    }

    /**
     * Subjudul modal tambah/ubah.
     */
    public static function modalSubtitle(): string
    {
        return __('admin.master.modal_subtitle', ['entity' => static::getPluralModelLabel()]);
    }

    /**
     * Seluruh resource master data yang boleh dibuka pengguna, urut seperti sidebar.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function masterTabs(): Collection
    {
        return collect(Filament::getCurrentPanel()->getResources())
            ->filter(fn (string $resource): bool => in_array(MasterData::class, class_uses_recursive($resource), true)
                && $resource::showsInMasterTabs()
                && $resource::canViewAny())
            ->sortBy(fn (string $resource): int => $resource::getNavigationSort() ?? 0)
            ->map(fn (string $resource): array => [
                'label' => $resource::getPluralModelLabel(),
                'icon' => $resource::getNavigationIcon(),
                'url' => $resource::getUrl(),
                'count' => $resource::getEloquentQuery()->count(),
                'active' => $resource === static::class,
            ])
            ->values();
    }

    /**
     * Tombol "Tambah data" di kepala halaman.
     */
    public static function headerCreateAction(): PageCreateAction
    {
        return static::configureFormAction(PageCreateAction::make())
            ->label(__('admin.master.add'))
            ->icon('lucide-plus');
    }

    /**
     * Modal tambah/ubah ala template: tile ikon, judul, subjudul "Data master · <entitas>",
     * kepala & kaki menempel agar form panjang tetap bisa digulir.
     *
     * @template T of \Filament\Actions\CreateAction|\Filament\Tables\Actions\CreateAction|EditAction
     *
     * @param  T  $action
     * @return T
     */
    public static function configureFormAction($action)
    {
        $isEdit = $action instanceof EditAction;

        return $action
            ->modalHeading(__($isEdit ? 'admin.master.edit_heading' : 'admin.master.create_heading', [
                'label' => Str::lower(static::getModelLabel()),
            ]))
            ->modalDescription(static::modalSubtitle())
            ->modalIcon(static::getNavigationIcon())
            ->modalIconColor('primary')
            ->modalWidth(static::modalWidth())
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalFooterActionsAlignment(Alignment::End)
            ->modalSubmitActionLabel(__('admin.master.save'))
            ->modalCancelActionLabel(__('admin.master.cancel'))
            ->when(! $isEdit, fn ($action) => $action->createAnother(false))
            // Hasil simpan langsung terlihat: data naik ke baris paling atas (ManageMasterData)
            ->after(function (Model $record, $livewire): void {
                if ($livewire instanceof ManageMasterData) {
                    $livewire->pinRecord($record);
                }
            });
    }

    public static function editAction(): EditAction
    {
        return static::configureFormAction(EditAction::make())
            ->iconButton()
            ->icon('lucide-pencil')
            ->color('gray')
            ->tooltip(__('admin.master.edit'));
    }

    /**
     * Konfirmasi hapus kecil di tengah (template): ikon merah, "Hapus X?", Batal / Ya, hapus.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->iconButton()
            ->icon('lucide-trash-2')
            ->color('gray')
            ->extraAttributes(['class' => 'sipma-row-delete'])
            ->tooltip(__('admin.master.delete'))
            ->modalHeading(fn (Model $record): string => __('admin.master.delete_heading', [
                'name' => static::getRecordTitle($record),
            ]))
            ->modalDescription(__('admin.master.delete_description'))
            ->modalIcon('lucide-trash-2')
            ->modalIconColor('danger')
            ->modalSubmitAction(fn ($action) => $action->color('danger'))
            ->modalWidth(MaxWidth::Medium)
            ->modalSubmitActionLabel(__('admin.master.delete_confirm'))
            ->modalCancelActionLabel(__('admin.master.cancel'));
    }

    /**
     * Hapus untuk data yang mungkin masih dipakai. $blockedReason mengembalikan alasan (teks) bila
     * data tidak boleh dihapus, atau null bila boleh.
     *
     * Baris yang terblokir tidak memakai ->disabled(): tippy (tooltip Filament) menolak tampil pada
     * elemen ber-atribut disabled, jadi alasannya tidak pernah terbaca. Sebagai gantinya Hapus
     * disembunyikan (server ikut menolak) dan diganti tombol yang tampak mati, tidak memanggil
     * Livewire, dan tooltip-nya berisi alasan.
     *
     * @param  Closure(Model): ?string  $blockedReason
     * @return array{0: DeleteAction, 1: Action}
     */
    public static function guardedDeleteActions(Closure $blockedReason): array
    {
        return [
            static::deleteAction()
                ->hidden(fn (Model $record): bool => $blockedReason($record) !== null),

            Action::make('deleteBlocked')
                ->label(__('admin.master.delete'))
                ->iconButton()
                ->icon('lucide-trash-2')
                ->color('gray')
                // Baris yang sudah diarsipkan memakai Pulihkan, bukan Hapus
                ->visible(fn (Model $record): bool => ! (method_exists($record, 'trashed') && $record->trashed())
                    && $blockedReason($record) !== null)
                ->tooltip(fn (Model $record): ?string => $blockedReason($record))
                ->alpineClickHandler('$event.preventDefault()')
                ->extraAttributes(['class' => 'sipma-row-delete sipma-action-blocked', 'aria-disabled' => 'true']),
        ];
    }

    /**
     * Teks alasan Hapus dimatikan dari hitungan pemakaian, mis. "Tidak bisa dihapus: masih dipakai
     * oleh 12 mahasiswa dan 2 MOU agen." null bila semua hitungan 0.
     *
     * @param  array<string, int|string|null>  $counts  kunci admin.usage.items.* => jumlah
     * @param  bool  $suggestDeactivate  tambahkan saran menonaktifkan (untuk data yang punya status Aktif)
     */
    public static function usageBlockedReason(array $counts, bool $suggestDeactivate = false): ?string
    {
        $usage = collect($counts)
            ->map(fn ($count): int => (int) $count)
            ->filter(fn (int $count): bool => $count > 0)
            ->map(fn (int $count, string $key): string => trans_choice('admin.usage.items.'.$key, $count, ['count' => $count]));

        if ($usage->isEmpty()) {
            return null;
        }

        $reason = __('admin.usage.blocked', ['usage' => $usage->join(', ', ' '.__('admin.usage.and').' ')]);

        return $suggestDeactivate ? $reason.' '.__('admin.usage.deactivate') : $reason;
    }

    public static function restoreAction(): RestoreAction
    {
        return RestoreAction::make()
            ->iconButton()
            ->icon('lucide-undo-2')
            ->color('gray')
            ->tooltip(__('admin.master.restore'));
    }

    /**
     * Status aktif sebagai sakelar langsung di tabel; perubahan tersimpan seketika.
     */
    public static function activeColumn(string $name = 'is_active'): ToggleColumn
    {
        return ToggleColumn::make($name)
            ->label(__('admin.master.status'))
            ->onColor('primary')
            ->disabled(fn (Model $record): bool => ! static::canEdit($record))
            ->afterStateUpdated(fn (Model $record, bool $state) => Notification::make()
                ->success()
                ->title(__($state ? 'admin.master.activated' : 'admin.master.deactivated', [
                    'name' => static::getRecordTitle($record),
                ]))
                ->send());
    }

    /**
     * Sakelar "Aktif" di dalam modal: kartu bergaris dengan keterangan di bawah label.
     */
    public static function activeField(string $name = 'is_active'): Toggle
    {
        return Toggle::make($name)
            ->label(__('admin.common.is_active'))
            ->helperText(__('admin.master.active_hint'))
            ->default(true)
            ->columnSpanFull()
            ->extraFieldWrapperAttributes(['class' => 'sipma-toggle-card']);
    }
}

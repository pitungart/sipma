<?php

namespace App\Filament\Admin\Resources\Pages;

use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Halaman tunggal master data (template): breadcrumb "Data master / <entitas>", judul,
 * kalimat keterangan, tombol "Tambah data"; tambah/ubah berjalan di modal, dan data yang baru
 * disimpan naik ke baris paling atas (pinRecord).
 */
abstract class ManageMasterData extends ManageRecords
{
    /**
     * Data yang baru ditambah/diubah lewat modal: ditaruh di baris paling atas (urutan lain tetap)
     * dan disorot, supaya hasil simpan langsung terlihat. Sengaja bukan #[Url]: setelah halaman
     * dimuat ulang atau pindah menu, tabel kembali ke urutan biasa.
     */
    public ?string $pinnedRecordKey = null;

    public function pinRecord(Model $record): void
    {
        $this->pinnedRecordKey = (string) $record->getKey();
        $this->resetPage();
    }

    public function isPinned(Model $record): bool
    {
        return filled($this->pinnedRecordKey) && (string) $record->getKey() === $this->pinnedRecordKey;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordClasses(fn (Model $record): ?string => $this->isPinned($record) ? 'sipma-row-pinned' : null);
    }

    protected function applySortingToTableQuery(Builder $query): Builder
    {
        if (filled($this->pinnedRecordKey)) {
            $query->orderByRaw(
                'case when '.$query->getModel()->getQualifiedKeyName().' = ? then 0 else 1 end',
                [$this->pinnedRecordKey],
            );
        }

        return parent::applySortingToTableQuery($query);
    }

    /**
     * @return array<int|string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [__('admin.groups.master_data'), static::getResource()::getPluralModelLabel()];
    }

    /**
     * Sentence case (R-2.14): Filament membentuk judul dengan Str::headline().
     */
    public function getTitle(): string
    {
        return static::getResource()::getPluralModelLabel();
    }

    public function getSubheading(): ?string
    {
        return static::getResource()::masterDescription();
    }

    protected function getHeaderActions(): array
    {
        $resource = static::getResource();

        return $resource::canCreate() ? [$resource::headerCreateAction()] : [];
    }
}

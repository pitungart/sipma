<?php

namespace App\Filament\Admin\Pages;

use App\Enums\DocumentType;
use App\Filament\Support\FormModal;
use App\Models\FileTemplate;
use App\Support\DocumentRules;
use App\Support\FileTemplates;
use App\Support\UploadLimits;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Sistem → Unggahan berkas (keputusan 26 Oktober 2026): Super Admin mengatur batas ukuran
 * tiap jenis dokumen pendaftar, bukti pembayaran, dan berkas MOU agen tanpa mengubah kode.
 * Satu baris per berkas: pilihan cepat (UploadLimits::PRESETS) atau Custom dalam KB, lalu template
 * berkasnya (unggah / unduh / ganti / hapus, langsung tersimpan tanpa tombol Simpan). Bukti
 * pembayaran tidak punya template. Batas server PHP ditampilkan karena berkas di atasnya ditolak
 * server sebelum sampai ke aplikasi.
 *
 * @property Form $form
 */
class UploadSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'lucide-file-up';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'settings/uploads';

    protected static string $view = 'filament.admin.pages.upload-settings';

    private const CUSTOM = 'custom';

    /** @var array<string, array{preset: string, kb: int|string|null}> */
    public array $data = [];

    /** @var array<string, FileTemplate>|null Template tersimpan, dibaca sekali per request */
    private ?array $templates = null;

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.uploads.title');
    }

    /**
     * Hanya Super Admin — Admin Fakultas tidak melihat menu dan mendapat 403 lewat URL.
     */
    public static function canAccess(): bool
    {
        return Filament::auth()->user()?->isSuperAdmin() ?? false;
    }

    public function getTitle(): string
    {
        return __('admin.uploads.title');
    }

    public function getSubheading(): ?string
    {
        return __('admin.uploads.description');
    }

    /**
     * @return array<int|string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [__('admin.groups.system'), __('admin.uploads.title')];
    }

    public function mount(): void
    {
        // Nilai di luar pilihan cepat (mis. 1500 KB) tampil sebagai Custom
        $this->form->fill(collect(UploadLimits::all())->map(fn (int $kb, string $name): array => [
            'preset' => in_array($kb, UploadLimits::PRESETS, true) ? (string) $kb : self::CUSTOM,
            'kb' => $kb,
            // Dokumen pendaftar juga punya aturan wajib/opsional dan jenis berkas
            ...(($type = DocumentType::tryFrom($name)) ? DocumentRules::for($type) : []),
        ])->all());
    }

    public function form(Form $form): Form
    {
        $documents = array_map(
            fn (DocumentType $type): Grid => $this->limitRow($type->value, $type->getLabel(), '', withTemplate: true, document: $type),
            DocumentType::cases(),
        );

        return $form
            ->statePath('data')
            ->schema([
                Section::make(__('admin.uploads.sections.documents'))
                    ->description(__('admin.uploads.sections.documents_hint'))
                    ->schema([$this->headerRow(documents: true), ...$documents]),
                Section::make(__('admin.uploads.sections.other'))
                    ->description(__('admin.uploads.sections.other_hint'))
                    ->schema([
                        $this->headerRow(documents: false),
                        $this->limitRow(UploadLimits::PAYMENT_PROOF, __('admin.uploads.fields.payment_proof'), __('admin.uploads.hints.payment_proof')),
                        $this->limitRow(UploadLimits::MOU, __('admin.uploads.fields.mou'), __('admin.uploads.hints.mou'), withTemplate: true),
                        $this->limitRow(UploadLimits::TEACHING_DECREE, __('admin.uploads.fields.teaching_decree'), __('admin.uploads.hints.teaching_decree')),
                    ]),
            ]);
    }

    /**
     * Judul kolom sekali di atas baris (layar lebar saja; di HP tiap kolom memberi judulnya sendiri).
     * Lebar kolom harus sama dengan limitRow().
     */
    private function headerRow(bool $documents): Placeholder
    {
        $columns = $documents
            ? [[__('admin.uploads.columns.document'), 5], [__('admin.uploads.columns.status'), 4], [__('admin.uploads.columns.formats'), 4], [__('admin.uploads.columns.size'), 4], [__('admin.uploads.columns.template'), 7]]
            : [[__('admin.uploads.columns.file'), 13], [__('admin.uploads.columns.size'), 4], [__('admin.uploads.columns.template'), 7]];

        return Placeholder::make($documents ? 'documentsHead' : 'otherHead')
            ->hiddenLabel()
            ->content(new HtmlString('<div class="sipma-limit-head" aria-hidden="true">'.collect($columns)
                ->map(fn (array $column): string => '<span style="grid-column: span '.$column[1].' / span '.$column[1].'">'.e($column[0]).'</span>')
                ->implode('').'</div>'));
    }

    /**
     * Satu baris ringkas per berkas: nama | status wajib | jenis berkas | ukuran | template.
     * Baris non-dokumen (pembayaran, MOU, SK) tanpa status & jenis berkas: nama melebar.
     */
    private function limitRow(string $name, string $label, string $hint, bool $withTemplate = false, ?DocumentType $document = null): Grid
    {
        $cell = fn (string $title, string $class = ''): array => ['class' => trim('sipma-limit-cell '.$class), 'data-label' => $title];

        // Grid 24 kolom agar kolom template cukup lebar untuk tombolnya (lihat headerRow)
        return Grid::make(['default' => 1, 'md' => 24])
            ->statePath($name)
            ->extraAttributes(['class' => 'sipma-limit-row'])
            ->schema([
                Placeholder::make('info')
                    ->hiddenLabel()
                    ->content(new HtmlString('<span class="sipma-limit-name">'.e($label).'</span>'
                        .($hint !== '' ? '<span class="sipma-limit-hint">'.e($hint).'</span>' : '')))
                    ->columnSpan(['md' => $document ? 5 : 13]),
                ...($document ? [
                    Group::make($this->requiredCell($document, $label))
                        ->extraAttributes($cell(__('admin.uploads.columns.status'), 'sipma-limit-status'))
                        ->columnSpan(['md' => 4]),
                    Group::make([$this->formatsField($document, $label)])
                        ->extraAttributes($cell(__('admin.uploads.columns.formats'), 'sipma-limit-formats'))
                        ->columnSpan(['md' => 4]),
                ] : []),
                Group::make([
                    Select::make('preset')
                        ->label(__('admin.uploads.size_of', ['name' => $label]))
                        ->hiddenLabel()
                        ->options(collect(UploadLimits::PRESETS)
                            ->mapWithKeys(fn (int $kb): array => [(string) $kb => UploadLimits::label($kb)])
                            ->put(self::CUSTOM, __('admin.uploads.custom'))
                            ->all())
                        ->selectablePlaceholder(false)
                        ->live()
                        ->required(),
                    TextInput::make('kb')
                        ->label(__('admin.uploads.custom_of', ['name' => $label]))
                        ->hiddenLabel()
                        ->visible(fn (Get $get): bool => $get('preset') === self::CUSTOM)
                        ->helperText(fn (?string $state): ?string => is_numeric($state) ? '= '.UploadLimits::label((int) $state) : null)
                        ->numeric()
                        ->integer()
                        ->minValue(UploadLimits::MIN_KB)
                        ->maxValue(UploadLimits::MAX_KB)
                        ->suffix('KB')
                        ->live(onBlur: true)
                        ->required(),
                ])
                    ->extraAttributes($cell(__('admin.uploads.columns.size'), 'sipma-limit-size'))
                    ->columnSpan(['md' => 4]),
                Group::make($withTemplate ? $this->templateCell($name, $label) : [
                    Placeholder::make('template')
                        ->hiddenLabel()
                        ->content(new HtmlString('<span class="sipma-limit-file is-empty">'.e(__('admin.uploads.templates.not_used')).'</span>')),
                ])
                    ->extraAttributes($cell(__('admin.uploads.columns.template'), 'sipma-limit-template'))
                    ->columnSpan(['md' => 7]),
            ]);
    }

    /**
     * Kolom template: berkas yang berlaku (atau "belum ada"), lalu Unggah/Ganti, Unduh, Hapus.
     *
     * @return list<Component>
     */
    private function templateCell(string $name, string $label): array
    {
        $template = fn (): ?FileTemplate => $this->templates()[$name] ?? null;
        // MOU selalu bisa diunduh: template bawaan dipakai selama belum ada unggahan
        $downloadable = fn (): bool => $template() !== null || $name === FileTemplates::MOU;

        return [
            Placeholder::make('template')
                ->hiddenLabel()
                ->content(fn (): HtmlString => $this->templateStatus($template(), $name)),
            Actions::make([
                // Di bawah nama berkas: Unggah (primary) atau Ganti & Unduh (tombol bergaris), Hapus (tautan merah)
                FormModal::apply(FormAction::make('uploadTemplate'))
                    ->label(fn (): string => $template() ? __('admin.uploads.templates.replace') : __('admin.uploads.templates.upload'))
                    ->icon(fn (): string => $template() ? 'lucide-refresh-cw' : 'lucide-upload')
                    ->color(fn (): string => $template() ? 'gray' : 'primary')
                    ->size('sm')
                    ->modalHeading(fn (): string => ($template() ? __('admin.uploads.templates.replace') : __('admin.uploads.templates.upload')).' · '.$label)
                    ->modalDescription(fn (): string => $template()
                        ? __('admin.uploads.templates.replace_hint', ['file' => FileTemplates::downloadName($name, $template()->file_path)])
                        : __('admin.uploads.templates.upload_hint'))
                    ->modalIcon('lucide-file-up')
                    ->modalWidth(MaxWidth::Large)
                    ->modalSubmitActionLabel(__('admin.master.save'))
                    ->form([
                        FileUpload::make('file')
                            ->label(__('admin.uploads.templates.file'))
                            ->helperText(__('admin.uploads.templates.rules', ['max' => UploadLimits::label(FileTemplates::MAX_KB)]))
                            ->acceptedFileTypes(FileTemplates::MIME_TYPES)
                            ->maxSize(FileTemplates::MAX_KB)
                            ->storeFiles(false) // FileTemplates menyimpannya di disk privat
                            ->required(),
                    ])
                    ->action(function (array $data, FormAction $action) use ($name): void {
                        abort_unless(static::canAccess(), 403);

                        try {
                            FileTemplates::store($name, $data['file'], Filament::auth()->user());
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title($e->validator->errors()->first())->send();
                            $action->halt();
                        }

                        $this->templates = null;
                        Notification::make()->success()->title(__('admin.uploads.templates.saved'))->send();
                    }),
                FormAction::make('downloadTemplate')
                    ->label(__('admin.uploads.templates.download'))
                    ->icon('lucide-download')
                    ->color('gray')
                    ->size('sm')
                    ->visible($downloadable)
                    ->url(fn (): string => FileTemplates::url($name)),
                FormAction::make('deleteTemplate')
                    ->label(__('admin.uploads.templates.delete'))
                    ->icon('lucide-trash-2')
                    ->color('danger')
                    ->size('sm')
                    ->link()
                    ->visible(fn (): bool => $template() !== null)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.uploads.templates.delete_heading', ['name' => $label]))
                    ->modalDescription(fn (): string => $name === FileTemplates::MOU
                        ? __('admin.uploads.templates.delete_mou_hint')
                        : __('admin.uploads.templates.delete_hint'))
                    ->modalSubmitActionLabel(__('admin.uploads.templates.delete'))
                    ->action(function () use ($name): void {
                        abort_unless(static::canAccess(), 403);

                        FileTemplates::delete($name);
                        $this->templates = null;
                        Notification::make()->success()->title(__('admin.uploads.templates.deleted'))->send();
                    }),
            ]),
        ];
    }

    /**
     * Nama berkas (unduhan baku) lalu "Diunggah dari: <nama asli>"; jenis, ukuran, dan tanggal
     * ada di tooltip nama.
     */
    private function templateStatus(?FileTemplate $template, string $name): HtmlString
    {
        if ($template === null) {
            $text = $name === FileTemplates::MOU ? __('admin.uploads.templates.mou_fallback') : __('admin.uploads.templates.none');

            return new HtmlString('<span class="sipma-limit-file is-empty">'.e($text).'</span>');
        }

        $details = implode(' · ', [
            mb_strtoupper(pathinfo($template->file_path, PATHINFO_EXTENSION)),
            UploadLimits::label((int) ceil($template->file_size / 1024)),
            __('admin.uploads.templates.updated', ['date' => $template->updated_at->translatedFormat('j M Y')]),
        ]);
        $original = __('admin.uploads.templates.original', ['name' => $template->original_name]);

        return new HtmlString('<span class="sipma-limit-file" x-data x-tooltip="{ content: '.e(json_encode($details)).', theme: $store.theme }">'
            .e(FileTemplates::downloadName($name, $template->file_path)).'</span>'
            .'<span class="sipma-limit-hint is-truncate" title="'.e($template->original_name).'">'.e($original).'</span>');
    }

    /**
     * @return array<string, FileTemplate>
     */
    private function templates(): array
    {
        return $this->templates ??= FileTemplates::all();
    }

    /**
     * Status wajib/opsional. Foto & Paspor (selalu wajib) dan "Dokumen lain" (selalu opsional)
     * tampil sebagai badge bergembok dengan alasan di tooltip, bukan switch mati.
     * Ikon "Kembalikan bawaan" muncul bila wajib/opsional atau jenis berkas diubah.
     *
     * @return list<Component>
     */
    private function requiredCell(DocumentType $type, string $label): array
    {
        $locked = DocumentRules::lockedRequired($type);
        $defaults = DocumentRules::defaults($type);

        $status = $locked !== null
            ? Placeholder::make('locked')
                ->hiddenLabel()
                ->content(new HtmlString('<span class="sipma-limit-lock" x-data x-tooltip="{ content: '
                    .e(json_encode(__("admin.uploads.rules.locked.{$type->value}"))).', theme: $store.theme }">'
                    .svg('lucide-lock', 'sipma-limit-lock-icon')->toHtml()
                    .e($locked ? __('admin.uploads.rules.always_required') : __('admin.uploads.rules.always_optional')).'</span>'))
            : Toggle::make('required')
                ->label(fn (Get $get): string => $get('required') ? __('admin.uploads.rules.required') : __('admin.uploads.rules.optional'))
                ->validationAttribute(__('admin.uploads.rules.required_of', ['name' => $label]))
                ->inline()
                ->live();

        return [
            $status,
            Actions::make([
                FormAction::make('resetRules')
                    ->label(__('admin.uploads.rules.reset'))
                    ->icon('lucide-rotate-ccw')
                    ->iconButton()
                    ->size('sm')
                    ->color('gray')
                    ->tooltip(__('admin.uploads.rules.reset_hint'))
                    ->visible(fn (Get $get): bool => ($locked === null && (bool) $get('required') !== $defaults['required'])
                        || array_values(array_intersect(DocumentRules::FORMATS, (array) $get('formats'))) !== $defaults['formats'])
                    ->action(function (Set $set) use ($defaults, $locked): void {
                        if ($locked === null) {
                            $set('required', $defaults['required']);
                        }
                        $set('formats', $defaults['formats']);
                    }),
            ]),
        ];
    }

    /**
     * Jenis berkas yang diterima, sebagai chip kecil yang bisa dipilih lebih dari satu (Foto: gambar saja).
     */
    private function formatsField(DocumentType $type, string $label): ToggleButtons
    {
        return ToggleButtons::make('formats')
            ->label(__('admin.uploads.rules.formats_of', ['name' => $label]))
            ->hiddenLabel()
            ->validationAttribute(__('admin.uploads.rules.formats_of', ['name' => $label]))
            ->options(collect(DocumentRules::selectableFormats($type))
                ->mapWithKeys(fn (string $format): array => [$format => mb_strtoupper($format)])
                ->all())
            ->multiple()
            ->inline()
            ->live()
            ->required();
    }

    /**
     * Aturan dokumen dari isian di layar.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array{required: bool, formats: list<string>}>
     */
    private static function rulesFrom(array $rows): array
    {
        return collect(DocumentType::cases())
            ->filter(fn (DocumentType $type): bool => isset($rows[$type->value]))
            ->mapWithKeys(fn (DocumentType $type): array => [$type->value => [
                'required' => (bool) ($rows[$type->value]['required'] ?? false),
                'formats' => array_values((array) ($rows[$type->value]['formats'] ?? [])),
            ]])
            ->all();
    }

    /**
     * Batas yang berlaku per nama, dari pilihan cepat atau isian Custom.
     *
     * @param  array<string, array{preset?: string, kb?: int|string|null}>  $rows
     * @return array<string, int>
     */
    private static function limitsFrom(array $rows): array
    {
        return collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row)) // judul kolom bukan baris berkas
            ->map(fn (array $row): ?int => ($row['preset'] ?? null) === self::CUSTOM
                ? (is_numeric($row['kb'] ?? null) ? (int) $row['kb'] : null)
                : (is_numeric($row['preset'] ?? null) ? (int) $row['preset'] : null))
            ->filter()
            ->all();
    }

    /**
     * @return list<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')->label(__('admin.master.save'))->submit('save')->keyBindings(['mod+s']),
        ];
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();

        UploadLimits::save(self::limitsFrom($state));
        DocumentRules::save(self::rulesFrom($state));

        Notification::make()->success()->title(__('admin.uploads.saved'))->send();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $server = UploadLimits::serverMaxKb();

        return [
            'server' => $server,
            // Isian yang melebihi batas server (dihitung dari isian di layar, belum tentu tersimpan)
            'overServer' => collect(self::limitsFrom($this->data))
                ->filter(fn (int $kb): bool => $kb > $server)
                ->keys()
                ->map(fn (string $name): string => DocumentType::tryFrom($name)?->getLabel() ?? __("admin.uploads.fields.{$name}"))
                ->when($server < FileTemplates::MAX_KB, fn ($names) => $names->push(__('admin.uploads.templates.title')))
                ->values(),
        ];
    }
}

@php
    use App\Enums\DocumentStatus;
    use App\Enums\PaymentStatus;
    use App\Enums\StudentStatus;

    $record = $this->record;
    $tabs = $canVerify
        ? ['profile' => __('admin.applicant.tabs.profile'), 'documents' => __('admin.applicant.tabs.documents'), 'payments' => __('admin.applicant.tabs.payments'), 'history' => __('admin.applicant.tabs.history')]
        : ['profile' => __('admin.applicant.tabs.profile'), 'history' => __('admin.applicant.tabs.history')];
@endphp

<x-filament-panels::page class="sipma-applicant">
    <div class="sipma-applicant-status">
        <x-sipma.status-badge :status="$record->status" />
        <x-sipma.status-timeline :status="$record->status" />
    </div>

    @if ($record->status === StudentStatus::Revision && filled($record->revision_note))
        <x-sipma.notice tone="danger" icon="lucide-triangle-alert" :title="__('admin.applicant.revision_note')" role="status" class="sipma-page-alert">
            {{ $record->revision_note }}
        </x-sipma.notice>
    @endif

    {{-- Biaya program / VA belum siap: tombol Setujui nonaktif, beri tahu sebabnya di muka --}}
    @if ($paymentSetupProblem)
        <x-sipma.notice tone="warning" icon="lucide-triangle-alert" :title="__('admin.applicant.payment_setup_title')" class="sipma-page-alert">{{ $paymentSetupProblem }}</x-sipma.notice>
    @endif

    <div class="sipma-card sipma-clip" x-data="{ tab: 'profile' }">
        <nav class="sipma-master-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button
                    type="button"
                    role="tab"
                    class="sipma-master-tab"
                    x-on:click="tab = @js($key)"
                    x-bind:class="{ 'is-active': tab === @js($key) }"
                    x-bind:aria-selected="(tab === @js($key)).toString()"
                >
                    <span>{{ $label }}</span>
                    @if ($key === 'documents')
                        <span class="sipma-master-tab-count">{{ $documents->filter(fn ($d) => $d['type']->isRequired() && $d['document']?->status === DocumentStatus::Approved)->count() }}/{{ count(\App\Enums\DocumentType::required()) }}</span>
                    @elseif ($key === 'payments' && $paymentsOpen)
                        @if ($bill['status'] === PaymentStatus::Pending)
                            <span class="sipma-master-tab-dot" title="{{ __('admin.payment.awaiting_verification') }}"></span>
                        @endif
                    @endif
                </button>
            @endforeach
        </nav>

        {{-- Profil --}}
        <section x-show="tab === 'profile'" class="sipma-section">
            <dl class="sipma-def-grid">
                @foreach ($profile as $row)
                    <div>
                        <dt>{{ $row['label'] }}</dt>
                        <dd @class(['sipma-mono' => $row['mono'] ?? false])>{{ $row['value'] ?? '—' }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        @if ($canVerify)
            {{-- Dokumen --}}
            <section x-show="tab === 'documents'" x-cloak class="sipma-section">
                {{-- Rapat KUI 1 Des 2026: semua berkas (dokumen, bukti bayar, LOA) sekali unduh --}}
                <div class="sipma-subsection-head">
                    <div>
                        <h3 class="sipma-card-title">{{ __('admin.applicant.archive.title') }}</h3>
                        <p class="sipma-card-desc">{{ $archiveFiles > 0 ? trans_choice('admin.applicant.archive.summary', $archiveFiles, ['count' => $archiveFiles]) : __('admin.applicant.archive.empty') }}</p>
                    </div>
                    {{ $this->downloadDocumentsAction }}
                </div>

                @if ($canUpload)
                    <x-sipma.notice :title="__('admin.applicant.upload_on_behalf_title')">{{ __('admin.applicant.upload_on_behalf') }}</x-sipma.notice>
                @elseif (! $canReview)
                    <x-sipma.notice tone="warning" icon="lucide-lock" :title="__('admin.applicant.review_locked_title')">{{ __('admin.applicant.review_locked', ['status' => $record->status->getLabel()]) }}</x-sipma.notice>
                @endif

                <ul class="sipma-rows">
                    @foreach ($documents as $item)
                        @php
                            $doc = $item['document'];
                        @endphp
                        <x-sipma.document-row :item="$item" wire:key="doc-{{ $item['type']->value }}-{{ $doc?->getKey() }}">
                            {{-- Template dari KUI: hanya unduh; dikelola di Sistem → Unggahan berkas --}}
                            @if (in_array($item['type']->value, $templates, true))
                                {{ ($this->downloadTemplateAction)(['type' => $item['type']->value]) }}
                            @endif
                            @if ($doc)
                                {{ ($this->previewDocumentAction)(['document' => $doc->getKey()]) }}
                            @endif
                            @if ($canUpload && $doc?->status !== DocumentStatus::Approved)
                                {{ ($this->uploadDocumentAction)(['type' => $item['type']->value]) }}
                            @endif
                            @if ($doc && $canReview)
                                @if ($doc->status !== DocumentStatus::Approved)
                                    {{ ($this->approveDocumentAction)(['document' => $doc->getKey()]) }}
                                @endif
                                @if ($doc->status !== DocumentStatus::Revision)
                                    {{ ($this->reviseDocumentAction)(['document' => $doc->getKey()]) }}
                                @endif
                                @if ($doc->status !== DocumentStatus::Rejected)
                                    {{ ($this->rejectDocumentAction)(['document' => $doc->getKey()]) }}
                                @endif
                            @endif
                        </x-sipma.document-row>
                    @endforeach
                </ul>
            </section>

            {{-- Pembayaran --}}
            <section x-show="tab === 'payments'" x-cloak class="sipma-section">
                @if (! $paymentsOpen)
                    <x-sipma.payments-locked :buttons="false" />
                @else
                    @php
                        $payment = $bill['payment'];
                    @endphp
                    <ul class="sipma-rows">
                        <x-sipma.bill-row :bill="$bill" wire:key="bill-{{ $payment?->getKey() }}-{{ $payment?->status?->value }}">
                            @if ($payment?->hasProof())
                                {{ ($this->previewPaymentAction)(['payment' => $payment->getKey()]) }}
                            @endif
                            {{-- KUI bisa mengunggah bukti atas nama pendaftar selama tagihan belum lunas --}}
                            {{ $this->uploadPaymentAction }}
                            @if ($payment?->status === PaymentStatus::Pending)
                                {{ ($this->verifyPaymentAction)(['payment' => $payment->getKey()]) }}
                                {{ ($this->rejectPaymentAction)(['payment' => $payment->getKey()]) }}
                            @endif
                        </x-sipma.bill-row>
                    </ul>

                    <x-sipma.loa-row :loa="$record->loa" />
                @endif
            </section>
        @endif

        {{-- Riwayat --}}
        <section x-show="tab === 'history'" x-cloak class="sipma-section">
            @if ($history->isEmpty())
                <x-sipma.empty icon="lucide-history" :title="__('admin.dashboard.activity_empty')" />
            @else
                <x-sipma.activity-timeline :items="$history" with-date />
            @endif
        </section>
    </div>
</x-filament-panels::page>

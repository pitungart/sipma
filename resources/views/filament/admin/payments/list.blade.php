{{-- Daftar pembayaran (kartu bertab status). Tab "Belum dibayar" menjelaskan asal tagihan dan tombol unggah. --}}
<x-filament-panels::page
    @class([
        'fi-resource-list-records-page',
        'fi-resource-' . str_replace('/', '-', $this->getResource()::getSlug()),
    ])
>
    <div class="flex flex-col gap-y-6">
        @if ($this->activeTab === \App\Enums\PaymentStatus::Unpaid->value)
            <x-sipma.notice icon="lucide-wallet" :title="__('admin.payment.unpaid_notice_title')">
                {{ __('admin.payment.unpaid_notice') }}
            </x-sipma.notice>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>

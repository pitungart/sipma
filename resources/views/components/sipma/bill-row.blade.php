{{-- Tagihan program (admin, agen, mahasiswa): satu transaksi dengan rincian biaya pendaftaran +
     biaya kuliah, rekening tujuan, dan bukti bayarnya. Data dari ApplicantDetails::bill();
     tombol dikirim lewat slot. --}}
@props(['bill'])

@php
    use App\Enums\PaymentStatus;

    $payment = $bill['payment'];
    $account = $bill['account'];
    $va = $payment?->va_number ?? $account?->va_number;
@endphp

<li {{ $attributes->class('sipma-row') }}>
    <span @class(['sipma-tile', 'sipma-tone-'.($payment?->status->getColor() ?? 'gray')])>
        <x-filament::icon icon="lucide-receipt" class="sipma-tile-icon" />
    </span>
    <div class="sipma-row-main">
        <div class="sipma-row-title">
            {{ __('admin.payment.bill_title') }}
            @if ($payment?->receipt_number)
                <span class="sipma-row-tag sipma-mono">{{ __('admin.payment.fields.receipt_number') }} {{ $payment->receipt_number }}</span>
            @endif
        </div>
        <div class="sipma-row-meta">
            @if ($account || $va)
                {{ $account?->bank_name }} · {{ $account?->account_name }} ·
                <span class="sipma-mono sipma-pay-va">VA {{ $va }}</span>
            @else
                {{ __('agent.students.payments.no_account') }}
            @endif
            @if ($payment?->hasProof())
                · {{ __('agent.students.payments.uploaded_at', ['date' => ($payment->submitted_at ?? $payment->updated_at)->translatedFormat('j M Y, H.i')]) }}
            @endif
        </div>
        <dl class="sipma-bill-items" aria-label="{{ __('admin.payment.breakdown') }}">
            @foreach ($bill['items'] as $item)
                <div>
                    <dt>{{ $item['label'] }}</dt>
                    <dd>{{ $item['amount'] }}</dd>
                </div>
            @endforeach
            <div class="is-total">
                <dt>{{ __('admin.payment.total') }}</dt>
                <dd>{{ $bill['total'] }}</dd>
            </div>
        </dl>
        @if ($payment?->status === PaymentStatus::Rejected && filled($payment->rejection_note))
            <div class="sipma-row-note"><b>{{ __('agent.mou.note') }}</b> {{ $payment->rejection_note }}</div>
        @endif
    </div>
    @if ($payment)
        <x-sipma.status-badge :status="$payment->status" />
    @else
        <x-sipma.status-badge :status="PaymentStatus::Unpaid" />
    @endif
    @if ($slot->isNotEmpty())
        <div class="sipma-row-actions">{{ $slot }}</div>
    @endif
</li>

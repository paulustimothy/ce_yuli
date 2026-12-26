<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Surat Penawaran {{ $quotation->number ?? 'DRAFT' }}</title>
<style>
    @page { margin: 8mm 10mm; }
    body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9px; color: #111; margin: 0; line-height: 1.25; }
    table { border-collapse: collapse; width: 100%; }
    .watermark {
        position: fixed; top: 40%; left: 0; right: 0; text-align: center; transform: rotate(-28deg);
        font-size: 64px; font-weight: bold; color: rgba(200, 0, 0, 0.22);
        letter-spacing: 6px; z-index: 999; pointer-events: none;
    }
    .doc-title { font-size: 13px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4px; }
    .kop-title { font-size: 10.5px; font-weight: bold; text-transform: uppercase; }
    .kop-contact { font-size: 8px; color: #333; margin-top: 1px; }
    .header-meta { border-top: 1px solid #000; margin-top: 4px; padding-top: 3px; font-size: 8.5px; }
    .header-meta td { padding: 1px 0; vertical-align: top; }
    .items-table { margin-top: 4px; }
    .items-table thead { display: table-header-group; }
    .items-table th {
        padding: 3px 4px; font-size: 8.5px; font-weight: bold;
        border-top: 1.5px solid #000; border-bottom: 1.5px double #000;
    }
    .items-table tbody td { padding: 2px 4px; vertical-align: top; font-size: 8.5px; line-height: 1.2; }
    .items-table tbody tr { page-break-inside: avoid; }
    .bottom-section { margin-top: 6px; border-top: 1px solid #000; padding-top: 5px; page-break-inside: avoid; }
    .bottom-section td { vertical-align: top; font-size: 8.5px; }
    .sign-space { height: 34px; }
    .kv-table td { padding: 1px 2px; font-size: 8.5px; vertical-align: top; }
    .kv-label { width: 72px; white-space: nowrap; }
    .kv-colon { width: 8px; text-align: center; }
    .totals-table td { padding: 1px 2px; font-size: 8.5px; }
    .totals-label { width: 72px; white-space: nowrap; }
    .totals-colon { width: 8px; text-align: center; }
    .totals-val { text-align: right; white-space: nowrap; }
    .totals-grand td { border-top: 1px solid #000; padding-top: 2px; font-weight: bold; }
    .notes-line { margin-top: 5px; font-size: 8px; line-height: 1.3; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
    .italic { font-style: italic; }
    .muted { color: #444; }
</style>
</head>
<body>
@if($quotation->status === 'void')
    <div class="watermark">DIBATALKAN</div>
@elseif($quotation->status === 'draft')
    <div class="watermark" style="color: rgba(120,120,120,0.18);">DRAFT</div>
@endif

@php
    $logoFile = ($setting->show_logo_on_print && $setting->logo_path)
        ? storage_path('app/public/' . $setting->logo_path)
        : null;
    $hasLogo = $logoFile && file_exists($logoFile);
    $ppnLabel = 'PPN ' . rtrim(rtrim(number_format((float) ($quotation->ppn_rate ?: $setting->ppn_rate), 2, ',', '.'), '0'), ',') . '%';
    $totalQty = $quotation->items->sum('quantity');
    $customerAddressOneLine = $quotation->customer_address ? preg_replace('/\s*\R\s*/', ', ', trim($quotation->customer_address)) : null;
@endphp

<table>
    <tr>
        @if($hasLogo)
            <td style="width: 44px; vertical-align: middle;">
                <img src="{{ $logoFile }}" style="max-height: 32px; max-width: 40px;">
            </td>
        @endif
        <td style="vertical-align: middle;">
            <div class="kop-title">{{ $setting->company_name }}</div>
            @if($setting->company_address || $setting->company_phone)
                <div class="kop-contact">
                    {{ $setting->company_address }}@if($setting->company_phone) · Telp: {{ $setting->company_phone }}@endif
                </div>
            @endif
        </td>
        <td style="width: 260px; vertical-align: middle; text-align: right; white-space: nowrap;">
            <div class="doc-title">Surat Penawaran Harga</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 28%;">Penawaran No. : <span class="bold">{{ $quotation->number ?? '(DRAFT)' }}</span></td>
            <td style="width: 28%;">Tanggal : <span class="bold">{{ \App\Helpers\FormatHelper::dateIndonesian($quotation->date) }}</span></td>
            <td style="width: 44%;">Pelanggan : <span class="bold">{{ $quotation->customer_name }}</span></td>
        </tr>
        <tr>
            <td>Berlaku : {{ \App\Helpers\FormatHelper::dateIndonesian($quotation->valid_until) }}</td>
            <td>Pembayaran : <span class="bold">{{ $quotation->payment_type === 'credit' ? 'Kredit' : 'Cash' }}</span></td>
            <td>@if($customerAddressOneLine)Alamat : {{ $customerAddressOneLine }}@endif</td>
        </tr>
        @if($quotation->revised_at || $quotation->subject)
            <tr>
                <td colspan="2">@if($quotation->subject)Perihal : {{ $quotation->subject }}@endif</td>
                <td>@if($quotation->revised_at)TANGGAL REVISI : <span class="bold">{{ \App\Helpers\FormatHelper::dateIndonesian($quotation->revised_at) }}</span>@endif</td>
            </tr>
        @endif
    </table>
</div>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 22px;">No.</th>
            <th style="width: 82px; text-align: left;">Kode Item</th>
            <th style="text-align: left;">Nama Item</th>
            <th class="text-right" style="width: 62px;">Jml Satuan</th>
            <th class="text-right" style="width: 78px;">Harga</th>
            <th class="text-right" style="width: 86px;">Total</th>
        </tr>
    </thead>
    <tbody>
        @foreach($quotation->items as $idx => $item)
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td>{{ $item->item_code }}</td>
                <td>
                    {{ $item->item_name }}@if(!empty($item->item_alt_code) && $item->item_alt_code !== '-') <span class="muted">({{ $item->item_alt_code }})</span>@endif
                </td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::qty($item->quantity) }} {{ $item->unit }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($item->unit_price) }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($item->sub_total) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="bottom-section">
    <table>
        <tr>
            <td style="width: 34%; padding-right: 10px;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $quotation->signer_name ?: ($setting->signer_name ?: '................') }} )</div>
            </td>
            <td style="width: 33%; padding-right: 10px;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label">Jml Item</td>
                        <td class="kv-colon">:</td>
                        <td>{{ \App\Helpers\FormatHelper::qty($totalQty) }}</td>
                    </tr>
                </table>
            </td>
            <td style="width: 33%;">
                <table class="totals-table">
                    <tr>
                        <td class="totals-label">Sub Total</td>
                        <td class="totals-colon">:</td>
                        <td class="totals-val">{{ \App\Helpers\FormatHelper::number($quotation->sub_total) }}</td>
                    </tr>
                    @if($quotation->discount_amount > 0)
                        <tr>
                            <td class="totals-label">Diskon</td>
                            <td class="totals-colon">:</td>
                            <td class="totals-val">{{ \App\Helpers\FormatHelper::number($quotation->discount_amount) }}</td>
                        </tr>
                    @endif
                    @if($quotation->ppn_active)
                        <tr>
                            <td class="totals-label">{{ $ppnLabel }}</td>
                            <td class="totals-colon">:</td>
                            <td class="totals-val">{{ \App\Helpers\FormatHelper::number($quotation->ppn_amount) }}</td>
                        </tr>
                    @endif
                    <tr class="totals-grand">
                        <td class="totals-label">Total Akhir</td>
                        <td class="totals-colon">:</td>
                        <td class="totals-val">Rp {{ \App\Helpers\FormatHelper::number($quotation->total) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="notes-line">
        <div>Terbilang : <span class="italic bold">{{ \App\Helpers\Terbilang::convert((int) $quotation->total) }}</span></div>
        @if($quotation->terms)
            <div style="margin-top: 2px;"><span class="bold">Syarat &amp; Ketentuan :</span> {!! nl2br(e($quotation->terms)) !!}</div>
        @endif
    </div>
</div>
</body>
</html>

<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Surat Penawaran {{ $quotation->number ?? 'DRAFT' }}</title>
<style>
    @page { margin: 4mm 16mm 4mm 8mm; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 9.5pt; color: #000; margin: 0; line-height: 1.2; letter-spacing: 0.2pt; }
    table { border-collapse: collapse; width: 100%; }
    .sheet { position: relative; height: 131mm; }
    .sheet-break { page-break-before: always; }
    .watermark {
        position: fixed; top: 40%; left: 0; right: 0; text-align: center; transform: rotate(-28deg);
        font-size: 48pt; font-weight: bold; color: rgba(200, 0, 0, 0.22);
        letter-spacing: 4pt; z-index: 999; pointer-events: none;
    }
    .doc-title { font-size: 11.5pt; font-weight: normal; text-transform: uppercase; letter-spacing: 0.6pt; color: #000; }
    .kop-title { font-size: 11.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.3pt; }
    .kop-contact { font-size: 9pt; color: #000; margin-top: 1pt; }
    .header-meta { border-top: 0.75pt solid #000; margin-top: 3pt; padding-top: 2pt; font-size: 9.5pt; }
    .header-meta td { padding: 0.4pt 0; vertical-align: top; }
    .items-table { margin-top: 3pt; }
    .items-table thead { display: table-header-group; }
    .items-table th {
        padding: 2pt 3pt; font-size: 9.5pt; font-weight: normal;
        border-top: 0.75pt solid #000; border-bottom: 0.75pt solid #000;
    }
    .items-table tbody td { padding: 1.8pt 3pt; vertical-align: top; font-size: 9.5pt; line-height: 1.15; }
    .items-table tbody tr { page-break-inside: avoid; }
    .bottom-section {
        position: absolute; bottom: 0; left: 0; right: 0;
        border-top: 0.75pt solid #000; padding-top: 3pt;
    }
    .bottom-section td { vertical-align: top; font-size: 9.5pt; }
    .sign-space { height: 10mm; }
    .kv-table td { padding: 0.8pt 2pt; font-size: 9.5pt; vertical-align: top; }
    .kv-label { width: 42pt; white-space: nowrap; }
    .kv-colon { width: 8pt; text-align: center; }
    .totals-table td { padding: 0.8pt 2pt; font-size: 9.5pt; }
    .totals-label { width: 50pt; white-space: nowrap; }
    .totals-colon { width: 8pt; text-align: center; }
    .totals-val { text-align: right; white-space: nowrap; }
    .totals-grand td { border-top: 0.75pt solid #000; padding-top: 2pt; font-weight: normal; }
    .notes-line { margin-top: 3pt; font-size: 9pt; line-height: 1.25; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
    .italic { font-style: italic; }
    .muted { color: #000; }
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
    $rightLabelWidth = $quotation->revised_at ? '84pt' : '49pt';
    $itemChunks = $quotation->items->isEmpty() ? collect([collect()]) : $quotation->items->chunk(10);
@endphp

@foreach($itemChunks as $chunk)
<div class="sheet {{ !$loop->first ? 'sheet-break' : '' }}">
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
        <td style="width: 220px; vertical-align: middle; text-align: right; white-space: nowrap;">
            <div class="doc-title">Surat Penawaran Harga</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 41%; padding-right: 4pt;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: 72pt; padding-left: 0;">Penawaran No.</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $quotation->number ?? '(DRAFT)' }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 72pt; padding-left: 0;">Tanggal</td>
                        <td class="kv-colon">:</td>
                        <td>{{ \App\Helpers\FormatHelper::dateIndonesian($quotation->date) }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 72pt; padding-left: 0;">Berlaku</td>
                        <td class="kv-colon">:</td>
                        <td>{{ \App\Helpers\FormatHelper::dateIndonesian($quotation->valid_until) }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 72pt; padding-left: 0;">Pembayaran</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $quotation->payment_type === 'credit' ? 'Kredit' : 'Cash' }}</td>
                    </tr>
                    @if($quotation->subject)
                        <tr>
                            <td class="kv-label" style="width: 72pt; padding-left: 0;">Perihal</td>
                            <td class="kv-colon">:</td>
                            <td>{{ $quotation->subject }}</td>
                        </tr>
                    @endif
                </table>
            </td>
            <td style="width: 59%;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: {{ $rightLabelWidth }}; padding-left: 0;">Pelanggan</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $quotation->customer_name }}</td>
                    </tr>
                    @if($customerAddressOneLine)
                        <tr>
                            <td class="kv-label" style="width: {{ $rightLabelWidth }}; padding-left: 0;">Alamat</td>
                            <td class="kv-colon">:</td>
                            <td>{{ $customerAddressOneLine }}</td>
                        </tr>
                    @endif
                    @if($quotation->revised_at)
                        <tr>
                            <td class="kv-label" style="width: {{ $rightLabelWidth }}; padding-left: 0;">TANGGAL REVISI</td>
                            <td class="kv-colon">:</td>
                            <td>{{ \App\Helpers\FormatHelper::dateIndonesian($quotation->revised_at) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</div>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 18pt;">No.</th>
            <th style="width: 72pt; text-align: left;">Kode Item</th>
            <th style="text-align: left;">Nama Item</th>
            <th class="text-right" style="width: 54pt;">Jml Satuan</th>
            <th class="text-right" style="width: 68pt;">Harga</th>
            <th class="text-right" style="width: 72pt;">Total</th>
        </tr>
    </thead>
    <tbody>
        @foreach($chunk as $idx => $item)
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

@if($loop->last)
<div class="bottom-section">
    <table>
        <tr>
            <td class="text-center" style="width: 30%; padding: 0 4pt;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $quotation->signer_name ?: ($setting->signer_name ?: '................') }} )</div>
            </td>
            <td style="width: 45%; padding-right: 4pt;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label">Jml Item</td>
                        <td class="kv-colon">:</td>
                        <td>{{ \App\Helpers\FormatHelper::qty($totalQty) }}</td>
                    </tr>
                </table>
            </td>
            <td style="width: 25%;">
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
        <div>Terbilang : <span class="italic">{{ \App\Helpers\Terbilang::convert((int) $quotation->total) }}</span></div>
        @if($quotation->terms)
            <div style="margin-top: 2pt;">Syarat &amp; Ketentuan : {!! nl2br(e($quotation->terms)) !!}</div>
        @endif
    </div>
</div>
@endif
</div>
@endforeach
</body>
</html>

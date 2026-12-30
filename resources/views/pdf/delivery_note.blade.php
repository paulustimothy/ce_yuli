<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Surat Jalan {{ $deliveryNote->number ?? 'DRAFT' }}</title>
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
    .header-meta { border-top: 0.75pt solid #000; margin-top: 3pt; padding-top: 2.5pt; font-size: 9.5pt; }
    .header-meta td { padding: 1pt 0; vertical-align: top; }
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
        border-top: 0.75pt solid #000; padding-top: 4pt;
    }
    .bottom-section td { vertical-align: top; font-size: 9.5pt; }
    .sign-space { height: 12mm; }
    .kv-table td { padding: 0.8pt 2pt; font-size: 9.5pt; vertical-align: top; }
    .kv-label { width: 42pt; white-space: nowrap; }
    .kv-colon { width: 8pt; text-align: center; }
    .notes-line { margin-top: 3pt; font-size: 9pt; line-height: 1.25; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
    .muted { color: #000; }
</style>
</head>
<body>
@if($deliveryNote->status === 'void')
    <div class="watermark">DIBATALKAN</div>
@elseif($deliveryNote->status === 'draft')
    <div class="watermark" style="color: rgba(120,120,120,0.18);">DRAFT</div>
@endif

@php
    $logoFile = ($setting->show_logo_on_print && $setting->logo_path)
        ? storage_path('app/public/' . $setting->logo_path)
        : null;
    $hasLogo = $logoFile && file_exists($logoFile);
    $totalQty = $deliveryNote->items->sum('quantity');
    $addressOneLine = $deliveryNote->shipping_address ? preg_replace('/\s*\R\s*/', ', ', trim($deliveryNote->shipping_address)) : null;
    $refNo = $deliveryNote->reference_no ?: ($deliveryNote->quotation?->number ?? null);
    $itemChunks = $deliveryNote->items->isEmpty() ? collect([collect()]) : $deliveryNote->items->chunk(10);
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
        <td style="width: 190px; vertical-align: middle; text-align: right;">
            <div class="doc-title">Surat Jalan</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 45%; padding-right: 6pt;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: 74pt; padding-left: 0;">Surat Jalan No.</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $deliveryNote->number ?? '(DRAFT)' }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 74pt; padding-left: 0;">Tanggal</td>
                        <td class="kv-colon">:</td>
                        <td>{{ \App\Helpers\FormatHelper::dateIndonesian($deliveryNote->date) }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 74pt; padding-left: 0;">Ref. / PO</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $refNo ?: '-' }}</td>
                    </tr>
                    <tr>
                        <td class="kv-label" style="width: 74pt; padding-left: 0;">Sopir / Kend.</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $deliveryNote->driver_name ?: '-' }}@if($deliveryNote->vehicle_number) / {{ $deliveryNote->vehicle_number }}@endif</td>
                    </tr>
                </table>
            </td>
            <td style="width: 55%;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: 49pt; padding-left: 0;">Pelanggan</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $deliveryNote->customer_name }}</td>
                    </tr>
                    @if($addressOneLine)
                        <tr>
                            <td class="kv-label" style="width: 49pt; padding-left: 0;">Alamat</td>
                            <td class="kv-colon">:</td>
                            <td>{{ $addressOneLine }}</td>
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
            <th style="width: 84pt; text-align: left;">Kode Item</th>
            <th style="text-align: left;">Nama Item</th>
            <th class="text-right" style="width: 68pt;">Jml Satuan</th>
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
            </tr>
        @endforeach
    </tbody>
</table>

@if($loop->last)
<div class="bottom-section">
    <table>
        <tr>
            <td class="text-center" style="width: 26%; padding: 0 4pt;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $deliveryNote->signer_name ?: ($setting->signer_name ?: '................') }} )</div>
            </td>
            <td class="text-center" style="width: 25%; padding: 0 4pt;">
                <div>Pengirim,</div>
                <div class="sign-space"></div>
                <div>( {{ $deliveryNote->driver_name ?: '................' }} )</div>
            </td>
            <td class="text-center" style="width: 25%; padding: 0 4pt;">
                <div>Penerima,</div>
                <div class="sign-space"></div>
                <div>( ................ )</div>
            </td>
            <td style="width: 24%; text-align: right;">
                <div>Jml Item : {{ \App\Helpers\FormatHelper::qty($totalQty) }}</div>
            </td>
        </tr>
    </table>

    @if($deliveryNote->notes)
        <div class="notes-line">Keterangan : {{ $deliveryNote->notes }}</div>
    @endif
</div>
@endif
</div>
@endforeach
</body>
</html>

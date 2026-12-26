<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Surat Jalan {{ $deliveryNote->number ?? 'DRAFT' }}</title>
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
    .notes-line { margin-top: 5px; font-size: 8px; line-height: 1.3; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
    .muted { color: #444; }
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
        <td style="width: 190px; vertical-align: middle; text-align: right;">
            <div class="doc-title">Surat Jalan</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 28%;">Surat Jalan No. : <span class="bold">{{ $deliveryNote->number ?? '(DRAFT)' }}</span></td>
            <td style="width: 28%;">Tanggal : <span class="bold">{{ \App\Helpers\FormatHelper::dateIndonesian($deliveryNote->date) }}</span></td>
            <td style="width: 44%;">Pelanggan : <span class="bold">{{ $deliveryNote->customer_name }}</span></td>
        </tr>
        <tr>
            <td>Ref. / PO : {{ $refNo ?: '-' }}</td>
            <td>Sopir / Kend. : {{ $deliveryNote->driver_name ?: '-' }}@if($deliveryNote->vehicle_number) / {{ $deliveryNote->vehicle_number }}@endif</td>
            <td>@if($addressOneLine)Alamat : {{ $addressOneLine }}@endif</td>
        </tr>
    </table>
</div>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 22px;">No.</th>
            <th style="width: 96px; text-align: left;">Kode Item</th>
            <th style="text-align: left;">Nama Item</th>
            <th class="text-right" style="width: 78px;">Jml Satuan</th>
        </tr>
    </thead>
    <tbody>
        @foreach($deliveryNote->items as $idx => $item)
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

<div class="bottom-section">
    <table>
        <tr>
            <td style="width: 24%;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $deliveryNote->signer_name ?: ($setting->signer_name ?: '................') }} )</div>
            </td>
            <td style="width: 24%;">
                <div>Pengirim,</div>
                <div class="sign-space"></div>
                <div>( {{ $deliveryNote->driver_name ?: '................' }} )</div>
            </td>
            <td style="width: 24%;">
                <div>Penerima,</div>
                <div class="sign-space"></div>
                <div>( ................ )</div>
            </td>
            <td style="width: 28%; text-align: right;">
                <div>Jml Item : <span class="bold">{{ \App\Helpers\FormatHelper::qty($totalQty) }}</span></div>
            </td>
        </tr>
    </table>

    @if($deliveryNote->notes)
        <div class="notes-line">Keterangan : {{ $deliveryNote->notes }}</div>
    @endif
</div>
</body>
</html>

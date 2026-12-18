<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Surat Jalan {{ $deliveryNote->number ?? 'DRAFT' }}</title>
<style>
    @page { margin: 14mm 15mm; }
    body { font-family: "Times New Roman", DejaVu Serif, serif; font-size: 11px; color: #111; margin: 0; }
    table { border-collapse: collapse; width: 100%; }
    .watermark {
        position: fixed; top: 40%; left: 0; right: 0; text-align: center; transform: rotate(-28deg);
        font-size: 68px; font-weight: bold; color: rgba(200, 0, 0, 0.22);
        letter-spacing: 6px; z-index: 999; pointer-events: none;
    }
    .kop-title { font-size: 14px; font-weight: bold; text-transform: uppercase; }
    .kop-sub { font-size: 12px; text-transform: uppercase; margin-top: 2px; }
    .kop-contact { font-size: 9.5px; margin-top: 2px; color: #333; }
    .double-line { border-top: 2px solid #000; border-bottom: 1px solid #000; height: 2px; margin: 6px 0 10px 0; }
    .doc-title { text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; margin-bottom: 10px; text-decoration: underline; }
    .customer-box { border: 1.5px solid #000; padding: 6px 8px; vertical-align: top; font-size: 10px; line-height: 1.35; }
    .meta-table td { padding: 2px 3px; font-size: 11px; vertical-align: top; }
    .items-table { margin-top: 10px; }
    .items-table thead { display: table-header-group; }
    .items-table th {
        padding: 7px 6px; font-size: 11px; font-weight: bold;
        border-top: 1.5px solid #000; border-bottom: 1.5px solid #000;
    }
    .items-table th:first-child { border-left: 1.5px solid #000; }
    .items-table th:last-child { border-right: 1.5px solid #000; }
    .items-table tbody td { padding: 6px 6px; vertical-align: top; font-size: 10.5px; border-bottom: 1px solid #ddd; }
    .items-table tbody tr { page-break-inside: avoid; }
    .notes-box { margin-top: 12px; font-size: 10px; page-break-inside: avoid; }
    .footer-table { margin-top: 26px; page-break-inside: avoid; }
    .footer-table td { width: 33.3%; text-align: center; vertical-align: top; }
    .sign-space { height: 52px; }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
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
@endphp

<table>
    <tr>
        @if($hasLogo)
            <td style="width: 65px; vertical-align: middle;">
                <img src="{{ $logoFile }}" style="max-height: 48px; max-width: 60px;">
            </td>
        @endif
        <td>
            <div class="kop-title">{{ $setting->company_name }}</div>
            @if($setting->company_tagline)
                <div class="kop-sub">{{ $setting->company_tagline }}</div>
            @endif
            @if($setting->company_address || $setting->company_phone)
                <div class="kop-contact">{{ $setting->company_address }} @if($setting->company_phone)· Telp: {{ $setting->company_phone }}@endif</div>
            @endif
        </td>
    </tr>
</table>
<div class="double-line"></div>
<div class="doc-title">SURAT JALAN</div>

<table>
    <tr>
        <td style="width: 40%; vertical-align: top; padding-right: 16px;">
            <div class="customer-box">
                <div style="margin-bottom: 3px;">KEPADA YTH.</div>
                <div class="bold">{{ $deliveryNote->customer_name }}</div>
                @if($deliveryNote->shipping_address)
                    {!! nl2br(e($deliveryNote->shipping_address)) !!}
                @endif
            </div>
        </td>
        <td style="width: 60%; vertical-align: top;">
            <table class="meta-table">
                <tr><td style="width: 140px;">SURAT JALAN NO.</td><td style="width: 12px;">:</td><td class="bold">{{ $deliveryNote->number ?? '(DRAFT)' }}</td></tr>
                <tr><td>TANGGAL</td><td>:</td><td>{{ \App\Helpers\FormatHelper::dateIndonesian($deliveryNote->date) }}</td></tr>
                <tr><td>NO. PO / PENAWARAN</td><td>:</td><td>{{ $deliveryNote->reference_no ?: ($deliveryNote->quotation?->number ?? '-') }}</td></tr>
                <tr><td>SOPIR</td><td>:</td><td>{{ $deliveryNote->driver_name ?: '-' }}</td></tr>
                <tr><td>NO. KENDARAAN</td><td>:</td><td>{{ $deliveryNote->vehicle_number ?: '-' }}</td></tr>
            </table>
        </td>
    </tr>
</table>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 32px;">No.</th>
            <th style="width: 120px; text-align: left;">Kode Barang</th>
            <th style="text-align: left;">Nama Barang</th>
            <th class="text-right" style="width: 90px;">Jumlah</th>
            <th class="text-center" style="width: 70px;">Satuan</th>
        </tr>
    </thead>
    <tbody>
        @foreach($deliveryNote->items as $idx => $item)
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td>{{ $item->item_code }}</td>
                <td>
                    <div>{{ $item->item_name }}</div>
                    @if($item->item_alt_code)<div>{{ $item->item_alt_code }}</div>@endif
                </td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::qty($item->quantity) }}</td>
                <td class="text-center">{{ $item->unit }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

@if($deliveryNote->notes)
    <div class="notes-box">
        <span class="bold">Catatan:</span> {{ $deliveryNote->notes }}
    </div>
@endif

<table class="footer-table">
    <tr>
        <td>
            <div>Hormat kami,</div>
            <div class="sign-space"></div>
            <div>( {{ $deliveryNote->signer_name ?: ($setting->signer_name ?: '...........................') }} )</div>
        </td>
        <td>
            <div>Pengirim,</div>
            <div class="sign-space"></div>
            <div>( {{ $deliveryNote->driver_name ?: '...........................' }} )</div>
        </td>
        <td>
            <div>Diterima oleh,</div>
            <div class="sign-space"></div>
            <div>(...........................)</div>
        </td>
    </tr>
</table>
</body>
</html>


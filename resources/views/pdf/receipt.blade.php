<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Tanda Terima {{ $number }}</title>
<style>
    @page { margin: 8mm 10mm; }
    body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9px; color: #111; margin: 0; line-height: 1.25; }
    table { border-collapse: collapse; width: 100%; }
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
    .items-table tbody tr.total-row td {
        border-top: 1px solid #000;
        border-bottom: 1.5px solid #000;
        font-weight: bold;
        padding: 3px 4px;
    }
    .bottom-section { margin-top: 6px; padding-top: 4px; page-break-inside: avoid; }
    .bottom-section td { vertical-align: top; font-size: 8.5px; }
    .sign-space { height: 34px; }
    .text-center { text-align: center; }
    .text-right { text-align: right; }
    .bold { font-weight: bold; }
</style>
</head>
<body>
@php
    $addressOneLine = $customer->address ? preg_replace('/\s*\R\s*/', ', ', trim($customer->address)) : null;
@endphp

<table>
    <tr>
        <td style="vertical-align: middle;">
            <div class="kop-title">{{ strtoupper($setting->company_name) }}</div>
            @if(filled($setting->company_city))
                <div class="kop-contact">{{ $setting->company_city }}</div>
            @endif
        </td>
        <td style="width: 240px; vertical-align: middle; text-align: right;">
            <div class="doc-title">TANDA TERIMA : {{ $number }}</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 40%;">Tanggal : <span class="bold">@if(filled($setting->company_city)){{ $setting->company_city }}, @endif{{ \App\Helpers\FormatHelper::dateIndonesian($receiptDate) }}</span></td>
            <td style="width: 60%;">Pelanggan : <span class="bold">{{ $customer->name }}</span></td>
        </tr>
        @if($addressOneLine)
            <tr>
                <td></td>
                <td>Alamat : {{ $addressOneLine }}</td>
            </tr>
        @endif
    </table>
</div>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 26px;">No.</th>
            <th class="text-center" style="width: 90px;">Tanggal</th>
            <th style="width: 110px; text-align: left;">No. Faktur</th>
            <th class="text-right" style="width: 110px;">Jumlah</th>
            <th>&nbsp;</th>
        </tr>
    </thead>
    <tbody>
        @foreach($invoices as $idx => $invoice)
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td class="text-center">{{ $invoice->date->format('j-M-y') }}</td>
                <td>{{ $invoice->number }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($invoice->total) }}</td>
                <td>&nbsp;</td>
            </tr>
        @endforeach
        <tr class="total-row">
            <td colspan="3" class="text-center">Total</td>
            <td class="text-right">{{ \App\Helpers\FormatHelper::number($totalAmount) }}</td>
            <td>&nbsp;</td>
        </tr>
    </tbody>
</table>

<div class="bottom-section">
    <table>
        <tr>
            <td style="width: 26%;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $setting->signer_name ?: '................' }} )</div>
            </td>
            <td style="width: 46%;">
                @if($setting->bank_account_number)
                    <div>No rek : {{ $setting->bank_account_number }}</div>
                    <div>{{ $setting->bank_account_name ?: $setting->company_name }}</div>
                    <div>{{ $setting->bank_name }}</div>
                @endif
            </td>
            <td style="width: 28%;">
                <div>Penerima,</div>
                <div class="sign-space"></div>
                <div>( ................ )</div>
            </td>
        </tr>
    </table>
</div>
</body>
</html>

<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Tanda Terima {{ $number }}</title>
<style>
    @page { margin: 4mm 16mm 4mm 8mm; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 9.5pt; color: #000; margin: 0; line-height: 1.2; letter-spacing: 0.2pt; }
    table { border-collapse: collapse; width: 100%; }
    .sheet { position: relative; height: 131mm; }
    .sheet-break { page-break-before: always; }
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
    .items-table tbody tr.total-row td {
        border-top: 0.75pt solid #000;
        padding: 2pt 3pt;
    }
    .bottom-section {
        position: absolute; bottom: 0; left: 0; right: 0;
        border-top: 0.75pt solid #000; padding-top: 4pt;
    }
    .bottom-section td { vertical-align: top; font-size: 9.5pt; }
    .sign-space { height: 12mm; }
    .kv-table td { padding: 0.8pt 2pt; font-size: 9.5pt; vertical-align: top; }
    .kv-label { width: 42pt; white-space: nowrap; }
    .kv-colon { width: 8pt; text-align: center; }
    .text-center { text-align: center; }
    .text-right { text-align: right; }
    .bold { font-weight: bold; }
</style>
</head>
<body>
@php
    $addressOneLine = $customer->address ? preg_replace('/\s*\R\s*/', ', ', trim($customer->address)) : null;
    $invoiceChunks = $invoices->isEmpty() ? collect([collect()]) : $invoices->chunk(10);
@endphp

@foreach($invoiceChunks as $chunk)
<div class="sheet {{ !$loop->first ? 'sheet-break' : '' }}">
<table>
    <tr>
        <td style="vertical-align: middle;">
            <div class="kop-title">{{ strtoupper($setting->company_name) }}</div>
            @if(filled($setting->company_city))
                <div class="kop-contact">{{ $setting->company_city }}</div>
            @endif
        </td>
        <td style="width: 240px; vertical-align: middle; text-align: right; white-space: nowrap;">
            <div class="doc-title">TANDA TERIMA : {{ $number }}</div>
        </td>
    </tr>
</table>

<div class="header-meta">
    <table>
        <tr>
            <td style="width: 42%; padding-right: 6pt;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: 44pt; padding-left: 0;">Tanggal</td>
                        <td class="kv-colon">:</td>
                        <td>@if(filled($setting->company_city)){{ $setting->company_city }}, @endif{{ \App\Helpers\FormatHelper::dateIndonesian($receiptDate) }}</td>
                    </tr>
                </table>
            </td>
            <td style="width: 58%;">
                <table class="kv-table">
                    <tr>
                        <td class="kv-label" style="width: 49pt; padding-left: 0;">Pelanggan</td>
                        <td class="kv-colon">:</td>
                        <td>{{ $customer->name }}</td>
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
            <th class="text-center" style="width: 22pt;">No.</th>
            <th class="text-center" style="width: 72pt;">Tanggal</th>
            <th style="width: 96pt; text-align: left;">No. Faktur</th>
            <th class="text-right" style="width: 88pt;">Jumlah</th>
            <th>&nbsp;</th>
        </tr>
    </thead>
    <tbody>
        @foreach($chunk as $idx => $invoice)
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td class="text-center">{{ $invoice->date->format('j-M-y') }}</td>
                <td>{{ $invoice->number }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($invoice->total) }}</td>
                <td>&nbsp;</td>
            </tr>
        @endforeach
        @if($loop->last)
            <tr class="total-row">
                <td colspan="3" class="text-center">Total</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($totalAmount) }}</td>
                <td>&nbsp;</td>
            </tr>
        @endif
    </tbody>
</table>

@if($loop->last)
<div class="bottom-section">
    <table>
        <tr>
            <td class="text-center" style="width: 26%; padding: 0 4pt;">
                <div>Hormat Kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $setting->signer_name ?: '................' }} )</div>
            </td>
            <td style="width: 48%; padding: 0 6pt;">
                @if($setting->bank_account_number)
                    <div>No rek : {{ $setting->bank_account_number }}</div>
                    <div>{{ $setting->bank_account_name ?: $setting->company_name }}</div>
                    <div>{{ $setting->bank_name }}</div>
                @endif
            </td>
            <td class="text-center" style="width: 26%; padding: 0 4pt;">
                <div>Penerima,</div>
                <div class="sign-space"></div>
                <div>( ................ )</div>
            </td>
        </tr>
    </table>
</div>
@endif
</div>
@endforeach
</body>
</html>

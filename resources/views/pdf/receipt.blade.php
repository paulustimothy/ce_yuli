<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Tanda Terima {{ $number }}</title>
<style>
    @page { margin: 16mm 18mm; }
    body { font-family: "Times New Roman", DejaVu Serif, serif; font-size: 11px; color: #111; margin: 0; }
    table { border-collapse: collapse; width: 100%; }
    .header-meta { margin-bottom: 12px; line-height: 1.4; font-weight: bold; }
    .receipt-title { text-align: center; font-weight: bold; font-size: 12px; margin-bottom: 4px; }
    .receipt-table { width: 100%; table-layout: fixed; border: 1.5px solid #000; }
    .receipt-table thead { display: table-header-group; }
    .receipt-table th,
    .receipt-table td { border-left: 1px solid #000; border-right: 1px solid #000; padding: 3px 6px; vertical-align: top; }
    .receipt-table tr.recipient-row th {
        border-bottom: 1.5px solid #000;
        text-align: left;
        padding: 4px 6px;
        line-height: 1.35;
    }
    .receipt-table tr.col-header th {
        border-bottom: 1.5px solid #000;
        text-align: center;
        font-weight: bold;
        padding: 4px 6px;
    }
    .receipt-table tbody tr { page-break-inside: avoid; }
    .receipt-table tbody td { font-size: 10.5px; padding: 3px 6px; }
    .receipt-table tbody tr.last-item td { padding-bottom: 14px; }
    .receipt-table tbody tr.total-row td {
        border-top: 1.5px solid #000;
        border-bottom: 1.5px solid #000;
        font-weight: bold;
        padding: 4px 6px;
    }
    .footer-table { margin-top: 22px; page-break-inside: avoid; }
    .footer-table td { vertical-align: top; font-size: 11px; }
    .sign-space { height: 52px; }
    .text-center { text-align: center; }
    .text-right { text-align: right; }
    .bold { font-weight: bold; }
    .italic { font-style: italic; }
</style>
</head>
<body>
    <div class="header-meta">
        <div>@if(filled($setting->company_city)){{ $setting->company_city }}, @endif{{ \App\Helpers\FormatHelper::dateIndonesian($receiptDate) }}</div>
        <div>{{ strtoupper($setting->company_name) }}</div>
        @if(filled($setting->company_city))
            <div>{{ $setting->company_city }}</div>
        @endif
    </div>

    <div class="receipt-title">TANDA TERIMA : {{ $number }}</div>

    <table class="receipt-table">
        <thead>
            <tr class="recipient-row">
                <th colspan="2" style="width: 20%;">Kepada Yth :</th>
                <th colspan="4" style="width: 80%;">
                    <div class="bold italic">{{ $customer->name }}</div>
                    @if($customer->address)
                        <div class="bold">{!! nl2br(e($customer->address)) !!}</div>
                    @endif
                </th>
            </tr>
            <tr class="col-header">
                <th style="width: 6%;">No.</th>
                <th style="width: 14%;">Tanggal</th>
                <th style="width: 16%;">No. Faktur</th>
                <th style="width: 21%;">Total</th>
                <th style="width: 21%;">Sudah Dibayar</th>
                <th style="width: 22%;">Sisa Tagihan</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoices as $idx => $invoice)
                <tr @class(['last-item' => $loop->last])>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td class="text-center">{{ $invoice->date->format('j-M-y') }}</td>
                    <td class="text-center">{{ $invoice->number }}</td>
                    <td class="text-right">{{ \App\Helpers\FormatHelper::number($invoice->total) }}</td>
                    <td class="text-right">{{ \App\Helpers\FormatHelper::number($invoice->paid_amount) }}</td>
                    <td class="text-right">{{ \App\Helpers\FormatHelper::number($invoice->remainingAmount()) }}</td>
                </tr>
            @endforeach
            <tr class="total-row">
                <td colspan="3" class="text-center">Jumlah</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($totalAmount) }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($paidAmount) }}</td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::number($remainingAmount) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="footer-table">
        <tr>
            <td style="width: 30%;">
                <div>Hormat kami,</div>
                <div class="sign-space"></div>
                <div>( {{ $setting->signer_name ?: '...........................' }} )</div>
            </td>
            <td style="width: 42%;">
                @if($setting->bank_account_number)
                    <div>No rek : {{ $setting->bank_account_number }}</div>
                    <div>{{ $setting->bank_account_name ?: $setting->company_name }}</div>
                    <div>{{ $setting->bank_name }}</div>
                @endif
            </td>
            <td style="width: 28%;">
                <div>Diterima oleh,</div>
                <div class="sign-space"></div>
                <div>(...........................)</div>
            </td>
        </tr>
    </table>
</body>
</html>

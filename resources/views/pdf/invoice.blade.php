<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Faktur {{ $invoice->number ?? 'DRAFT' }}</title>
<style>
    @page { margin: 14mm 15mm; }
    body { font-family: "Times New Roman", DejaVu Serif, serif; font-size: 11px; color: #111; margin: 0; }
    table { border-collapse: collapse; width: 100%; }
    .watermark {
        position: fixed; top: 40%; left: 0; right: 0; text-align: center; transform: rotate(-28deg);
        font-size: 68px; font-weight: bold; color: rgba(200, 0, 0, 0.22);
        letter-spacing: 6px; z-index: 999; pointer-events: none;
    }
    .kop-title { font-size: 14px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.3px; }
    .kop-sub { font-size: 12px; text-transform: uppercase; margin-top: 2px; }
    .kop-contact { font-size: 9.5px; margin-top: 2px; color: #333; }
    .double-line { border-top: 2px solid #000; border-bottom: 1px solid #000; height: 2px; margin: 6px 0 10px 0; }
    .info-wrap { width: 100%; margin-bottom: 14px; }
    .customer-box { border: 1.5px solid #000; padding: 6px 8px; vertical-align: top; font-size: 10px; line-height: 1.35; }
    .meta-table td { padding: 2px 3px; font-size: 11px; vertical-align: top; }
    .items-table { margin-top: 4px; }
    .items-table thead { display: table-header-group; }
    .items-table thead tr { border: 1.5px solid #000; }
    .items-table th {
        padding: 7px 6px; font-size: 11px; font-weight: bold;
        border-top: 1.5px solid #000; border-bottom: 1.5px solid #000;
    }
    .items-table th:first-child { border-left: 1.5px solid #000; }
    .items-table th:last-child { border-right: 1.5px solid #000; }
    .items-table tbody td { padding: 6px 6px; vertical-align: top; font-size: 10.5px; }
    .items-table tbody tr { page-break-inside: avoid; }
    .summary-section { margin-top: 24px; page-break-inside: avoid; }
    .terbilang-box { border: 1px solid #000; padding: 6px 8px; vertical-align: top; width: 52%; }
    .totals-box { border: 1px solid #000; width: 48%; vertical-align: top; padding: 0; }
    .totals-inner td { padding: 3px 6px; font-size: 10.5px; border-bottom: 1px solid #000; }
    .totals-inner tr:last-child td { border-bottom: none; }
    .totals-label { width: 45%; border-right: 1px solid #000; }
    .totals-rp { width: 12%; }
    .totals-val { width: 43%; text-align: right; }
    .footer-table { margin-top: 18px; page-break-inside: avoid; }
    .footer-table td { vertical-align: top; font-size: 10.5px; }
    .sign-space { height: 52px; position: relative; }
    .stamp-box {
        display: inline-block; border: 1px dashed #888; width: 62px; padding: 10px 0;
        margin-top: 6px; font-size: 8px; color: #777; text-align: center;
    }
    .text-right { text-align: right; }
    .text-center { text-align: center; }
    .bold { font-weight: bold; }
    .italic { font-style: italic; }
</style>
</head>
<body>
@if($invoice->status === 'void')
    <div class="watermark">DIBATALKAN</div>
@elseif($invoice->status === 'draft' && !$isTest)
    <div class="watermark" style="color: rgba(120,120,120,0.18);">DRAFT</div>
@endif

@php
    $logoFile = ($setting->show_logo_on_print && $setting->logo_path)
        ? storage_path('app/public/' . $setting->logo_path)
        : null;
    $hasLogo = $logoFile && file_exists($logoFile);
    $showStamp = $invoice->effectiveShowStampDuty($setting->stamp_duty_threshold);
    $ppnLabel = 'PPN ' . rtrim(rtrim(number_format((float) ($invoice->ppn_rate ?: $setting->ppn_rate), 2, ',', '.'), '0'), ',') . '%';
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
                <div class="kop-contact">
                    {{ $setting->company_address }}
                    @if($setting->company_phone) · Telp: {{ $setting->company_phone }} @endif
                </div>
            @endif
        </td>
    </tr>
</table>
<div class="double-line"></div>

<table class="info-wrap">
    <tr>
        <td style="width: 36%; vertical-align: top; padding-right: 16px;">
            <div class="customer-box">
                <div style="margin-bottom: 3px;">KEPADA YTH.</div>
                <div>{{ $invoice->customer_name }}</div>
                @if($invoice->customer_address)
                    {!! nl2br(e($invoice->customer_address)) !!}
                @endif
            </div>
        </td>
        <td style="width: 64%; vertical-align: top;">
            <table class="meta-table">
                <tr>
                    <td style="width: 135px;">FAKTUR NO.</td>
                    <td style="width: 12px;">:</td>
                    <td class="bold">{{ $invoice->number ?? '(DRAFT)' }}</td>
                </tr>
                <tr>
                    <td>TANGGAL</td>
                    <td>:</td>
                    <td class="bold">{{ \App\Helpers\FormatHelper::dateIndonesian($invoice->date) }}</td>
                </tr>
                <tr>
                    <td>SURAT JALAN NO.</td>
                    <td>:</td>
                    <td>{{ $invoice->delivery_note_no }}</td>
                </tr>
                <tr>
                    <td>PO NO.</td>
                    <td>:</td>
                    <td>{{ $invoice->po_no }}</td>
                </tr>
                <tr>
                    <td>PEMBAYARAN</td>
                    <td>:</td>
                    <td class="bold">
                        @if($invoice->payment_type === 'credit')
                            Kredit @if($invoice->due_date)(Jatuh Tempo: {{ \App\Helpers\FormatHelper::dateIndonesian($invoice->due_date) }})@endif
                        @else
                            Cash
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table class="items-table">
    <thead>
        <tr>
            <th class="text-center" style="width: 28px;">No.</th>
            <th style="width: 105px; text-align: left;"></th>
            <th style="text-align: left;">Nama Barang</th>
            <th class="text-center" style="width: 72px;">Jumlah</th>
            <th class="text-center" style="width: 105px;">H/Satuan</th>
            <th class="text-center" style="width: 112px;">Sub Total</th>
        </tr>
    </thead>
    <tbody>
        @foreach($invoice->items as $idx => $item)
            <tr>
                <td class="text-center">{{ $idx + 1 }}</td>
                <td>{{ $item->item_code }}</td>
                <td>
                    <div>{{ $item->item_name }}</div>
                    @if($item->item_alt_code)
                        <div>{{ $item->item_alt_code }}</div>
                    @endif
                </td>
                <td class="text-right">{{ \App\Helpers\FormatHelper::qty($item->quantity) }} {{ $item->unit }}</td>
                <td>
                    <table>
                        <tr>
                            <td style="padding: 0; width: 22px;">Rp</td>
                            <td style="padding: 0; text-align: right;">{{ \App\Helpers\FormatHelper::number($item->unit_price) }}</td>
                        </tr>
                    </table>
                </td>
                <td>
                    <table>
                        <tr>
                            <td style="padding: 0; width: 22px;">Rp</td>
                            <td style="padding: 0; text-align: right;">{{ \App\Helpers\FormatHelper::number($item->sub_total) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="summary-section">
    <table>
        <tr>
            <td class="terbilang-box">
                <div class="italic" style="margin-bottom: 4px;">Terbilang :</div>
                <div class="italic bold" style="padding-left: 14px; line-height: 1.4;">
                    {{ \App\Helpers\Terbilang::convert((int) $invoice->total) }}
                </div>
            </td>
            <td class="totals-box">
                <table class="totals-inner">
                    <tr>
                        <td class="totals-label">Sub Total</td>
                        <td class="totals-rp bold">Rp</td>
                        <td class="totals-val bold">{{ \App\Helpers\FormatHelper::number($invoice->sub_total) }}</td>
                    </tr>
                    <tr>
                        <td class="totals-label">{{ $invoice->discount_amount > 0 ? 'Diskon' : '' }}&nbsp;</td>
                        <td class="totals-rp">{{ $invoice->discount_amount > 0 ? 'Rp' : '' }}&nbsp;</td>
                        <td class="totals-val">{{ $invoice->discount_amount > 0 ? \App\Helpers\FormatHelper::number($invoice->discount_amount) : '' }}&nbsp;</td>
                    </tr>
                    <tr>
                        <td class="totals-label">{{ $invoice->ppn_active ? $ppnLabel : '' }}&nbsp;</td>
                        <td class="totals-rp bold">{{ $invoice->ppn_active ? 'Rp' : '' }}&nbsp;</td>
                        <td class="totals-val bold">{{ $invoice->ppn_active ? \App\Helpers\FormatHelper::number($invoice->ppn_amount) : '' }}&nbsp;</td>
                    </tr>
                    <tr>
                        <td class="totals-label bold">Total</td>
                        <td class="totals-rp bold">Rp</td>
                        <td class="totals-val bold">{{ \App\Helpers\FormatHelper::number($invoice->total) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</div>

<table class="footer-table">
    <tr>
        <td style="width: 28%;">
            <div>Hormat kami,</div>
            <div class="sign-space">
                @if($showStamp)
                    <div class="stamp-box">Meterai</div>
                @endif
            </div>
            <div>( {{ $invoice->signer_name ?: ($setting->signer_name ?: '...........................') }} )</div>
        </td>
        <td style="width: 46%;">
            @if($setting->bank_account_number)
                <div>NO REK : {{ $setting->bank_account_number }}</div>
                <div>{{ $setting->bank_account_name ?: $setting->company_name }}</div>
                <div>{{ $setting->bank_name }}</div>
            @endif
        </td>
        <td style="width: 26%; text-align: left;">
            <div>Diterima oleh,</div>
            <div class="sign-space"></div>
            <div>(...........................)</div>
        </td>
    </tr>
</table>
</body>
</html>

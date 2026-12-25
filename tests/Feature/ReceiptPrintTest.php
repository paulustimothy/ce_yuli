<?php

namespace Tests\Feature;

use App\Filament\Pages\ReceiptPrintPage;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DocumentCounter;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReceiptPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Customer $customer;

    private Customer $otherCustomer;

    private Setting $setting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting = Setting::current();
        $this->setting->update([
            'company_name' => 'GEMMA MAKMUR',
            'bank_name' => 'BCA',
            'bank_account_number' => '285-305-2868',
            'bank_account_name' => 'TJONG ERWIN KUSUMA',
            'signer_name' => 'BUDI SANTOSO',
        ]);

        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);
        $this->actingAs($this->owner);

        $this->customer = Customer::create([
            'name' => 'YULI (CAHAYA TERANG)',
            'address' => 'JL.GUNUNG SAHARI 6 NO.18 BLK GOLDEN HOTEL',
        ]);
        $this->otherCustomer = Customer::create(['name' => 'TOKO LAIN']);
    }

    public function test_document_number_service_generates_sequential_receipt_numbers_per_year(): void
    {
        $service = app(DocumentNumberService::class);

        $this->assertSame('TT-00001', $service->generate('receipt', 2026));
        $this->assertSame('TT-00002', $service->generate('receipt', 2026));
        $this->assertSame('TT-00001', $service->generate('receipt', 2027));
    }

    public function test_receipt_pdf_endpoint_renders_and_filters_to_customer_issued_unpaid_invoices(): void
    {
        $invUnpaid = $this->makeInvoice($this->customer, '00057', '2026-10-01', 5875000, 'terbit', 'belum_lunas');
        $invPartial = $this->makeInvoice($this->customer, '00479', '2026-10-08', 12500000, 'terbit', 'sebagian', 5000000);
        $invPaid = $this->makeInvoice($this->customer, '00517', '2026-10-08', 615000, 'terbit', 'lunas', 615000);
        $invDraft = $this->makeInvoice($this->customer, null, '2026-10-09', 100000, 'draft', 'belum_lunas');
        $invVoid = $this->makeInvoice($this->customer, '00520', '2026-10-10', 200000, 'void', 'belum_lunas');
        $invOther = $this->makeInvoice($this->otherCustomer, '00521', '2026-10-10', 300000, 'terbit', 'belum_lunas');

        // Default company_city kosong: tidak mencetak nama kota maupun koma di depan tanggal
        $htmlNoCity = view('pdf.receipt', [
            'customer' => $this->customer,
            'invoices' => collect([$invUnpaid, $invPartial]),
            'totalAmount' => 18375000,
            'paidAmount' => 5000000,
            'remainingAmount' => 13375000,
            'receiptDate' => now()->setDate(2026, 11, 2),
            'number' => 'TT-00001',
            'setting' => $this->setting,
        ])->render();
        $this->assertStringNotContainsString('Jakarta Pusat', $htmlNoCity);
        $this->assertStringNotContainsString(', 2 November 2026', $htmlNoCity);
        $this->assertStringContainsString('2 November 2026', $htmlNoCity);

        $this->setting->update(['company_city' => 'Surabaya']);
        $html = view('pdf.receipt', [
            'customer' => $this->customer,
            'invoices' => collect([$invUnpaid, $invPartial]),
            'totalAmount' => 18375000,
            'paidAmount' => 5000000,
            'remainingAmount' => 13375000,
            'receiptDate' => now()->setDate(2026, 11, 2),
            'number' => 'TT-00001',
            'setting' => $this->setting,
        ])->render();

        $this->assertStringContainsString('Surabaya, 2 November 2026', $html);
        $this->assertStringContainsString('GEMMA MAKMUR', $html);
        $this->assertStringContainsString('Surabaya', $html);
        $this->assertStringContainsString('TANDA TERIMA : TT-00001', $html);
        $this->assertStringContainsString('YULI (CAHAYA TERANG)', $html);
        $this->assertStringContainsString('JL.GUNUNG SAHARI 6 NO.18 BLK GOLDEN HOTEL', $html);
        $this->assertStringContainsString('1-Oct-26', $html);
        $this->assertStringContainsString('8-Oct-26', $html);
        $this->assertStringContainsString('Total', $html);
        $this->assertStringContainsString('Sudah Dibayar', $html);
        $this->assertStringContainsString('Sisa Tagihan', $html);
        $this->assertStringContainsString('5.875.000', $html);
        $this->assertStringContainsString('12.500.000', $html);
        $this->assertStringContainsString('5.000.000', $html);
        $this->assertStringContainsString('7.500.000', $html);
        $this->assertStringContainsString('18.375.000', $html);
        $this->assertStringContainsString('13.375.000', $html);
        $this->assertStringContainsString('BUDI SANTOSO', $html);
        $this->assertStringContainsString('No rek : 285-305-2868', $html);
        $this->assertStringContainsString('TJONG ERWIN KUSUMA', $html);
        $this->assertStringContainsString('BCA', $html);

        $response = $this->get(route('print.receipt', [
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-11-02',
            'number' => 'TT-00001',
            'invoice_ids' => implode(',', [
                $invUnpaid->id,
                $invPartial->id,
                $invPaid->id,
                $invDraft->id,
                $invVoid->id,
                $invOther->id,
            ]),
        ]));

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());

        // Only ineligible IDs -> 404
        $this->get(route('print.receipt', [
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-11-02',
            'number' => 'TT-00001',
            'invoice_ids' => implode(',', [$invPaid->id, $invDraft->id, $invVoid->id, $invOther->id]),
        ]))->assertNotFound();

        // Non-numeric IDs -> 422
        $this->get(route('print.receipt', [
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-11-02',
            'number' => 'TT-00001',
            'invoice_ids' => 'abc,0,-5',
        ]))->assertStatus(422);
    }

    public function test_receipt_print_route_requires_authentication(): void
    {
        auth()->logout();

        foreach ([
            route('print.test-invoice'),
            route('print.invoice', ['invoice' => 1]),
            route('print.quotation', ['quotation' => 1]),
            route('print.delivery-note', ['deliveryNote' => 1]),
            route('print.receipt', [
                'customer_id' => $this->customer->id,
                'receipt_date' => '2026-11-02',
                'number' => 'TT-00001',
                'invoice_ids' => '1',
            ]),
        ] as $url) {
            $this->get($url)->assertRedirect('/admin/login');
        }

        $this->getJson(route('print.receipt', [
            'customer_id' => $this->customer->id,
            'receipt_date' => '2026-11-02',
            'number' => 'TT-00001',
            'invoice_ids' => '1',
        ]))->assertUnauthorized();
    }

    public function test_receipt_print_page_filters_auto_selects_and_generates_receipt_number_once(): void
    {
        $octUnpaid1 = $this->makeInvoice($this->customer, '00057', '2026-10-01', 5875000, 'terbit', 'belum_lunas');
        $octUnpaid2 = $this->makeInvoice($this->customer, '00479', '2026-10-08', 12500000, 'terbit', 'sebagian', 1000000);
        $this->makeInvoice($this->customer, '00517', '2026-10-08', 615000, 'terbit', 'lunas', 615000);
        $this->makeInvoice($this->customer, null, '2026-10-09', 100000, 'draft', 'belum_lunas');
        $this->makeInvoice($this->customer, '00520', '2026-10-10', 200000, 'void', 'belum_lunas');
        $novUnpaid = $this->makeInvoice($this->customer, '00999', '2026-11-05', 500000, 'terbit', 'belum_lunas');
        $this->makeInvoice($this->otherCustomer, '00521', '2026-10-10', 300000, 'terbit', 'belum_lunas');

        // Empty print must not increment DocumentCounter
        Livewire::test(ReceiptPrintPage::class)
            ->assertSet('data.period_mode', 'month')
            ->set('data.customer_id', $this->customer->id)
            ->set('data.month', 10)
            ->set('data.year', 2026)
            ->set('data.invoice_ids', [])
            ->call('print')
            ->assertNotified();

        $this->assertSame(0, DocumentCounter::where('type', 'receipt')->count());

        // Month mode auto-selects only October unpaid issued invoices of selected customer
        $component = Livewire::test(ReceiptPrintPage::class)
            ->set('data.receipt_date', '2026-11-02')
            ->set('data.month', 10)
            ->set('data.year', 2026)
            ->set('data.customer_id', $this->customer->id)
            ->assertSet('data.invoice_ids', [(string) $octUnpaid1->id, (string) $octUnpaid2->id])
            ->assertSee('Total: Rp 18.375.000')
            ->assertSee('Sudah Dibayar: Rp 1.000.000')
            ->assertSee('Sisa Tagihan: Rp 17.375.000');

        // Uncheck one invoice and print -> consumes TT-00001 and logs activity
        $component
            ->set('data.invoice_ids', [(string) $octUnpaid1->id])
            ->call('print')
            ->assertNotified('Tanda terima TT-00001 siap dicetak');

        $this->assertSame(1, DocumentCounter::where('type', 'receipt')->where('year', 2026)->value('last_number'));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'cetak',
            'subject_type' => Customer::class,
            'subject_id' => $this->customer->id,
        ]);
        $log = ActivityLog::where('action', 'cetak')->firstOrFail();
        $this->assertSame('TT-00001', $log->properties['receipt_number']);
        $this->assertSame([$octUnpaid1->id], $log->properties['invoice_ids']);

        // Custom range mode includes November invoice too
        Livewire::test(ReceiptPrintPage::class)
            ->set('data.customer_id', $this->customer->id)
            ->set('data.period_mode', 'custom')
            ->set('data.start_date', '2026-10-01')
            ->set('data.end_date', '2026-11-30')
            ->assertSet('data.invoice_ids', [
                (string) $octUnpaid1->id,
                (string) $octUnpaid2->id,
                (string) $novUnpaid->id,
            ]);
    }

    public function test_invoice_pdf_leaves_ppn_row_blank_when_ppn_is_inactive(): void
    {
        $inv = $this->makeInvoice($this->customer, '00777', '2026-11-10', 100000, 'terbit', 'belum_lunas');
        $inv->setRelation('items', collect());

        $htmlNonPpn = view('pdf.invoice', [
            'invoice' => $inv,
            'setting' => $this->setting,
            'isTest' => false,
        ])->render();
        $this->assertStringNotContainsString('PPN 11%', $htmlNonPpn);

        $inv->ppn_active = true;
        $inv->ppn_rate = 11;
        $inv->ppn_amount = 11000;
        $inv->total = 111000;
        $htmlPpn = view('pdf.invoice', [
            'invoice' => $inv,
            'setting' => $this->setting,
            'isTest' => false,
        ])->render();
        $this->assertStringContainsString('PPN 11%', $htmlPpn);
        $this->assertStringContainsString('11.000', $htmlPpn);
    }

    private function makeInvoice(
        Customer $customer,
        ?string $number,
        string $date,
        int $total,
        string $status,
        string $paymentStatus,
        int $paidAmount = 0,
    ): Invoice {
        return Invoice::create([
            'number' => $number,
            'date' => $date,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'payment_type' => 'credit',
            'due_date' => $date,
            'sub_total' => $total,
            'dpp' => $total,
            'ppn_active' => false,
            'ppn_rate' => 0,
            'ppn_amount' => 0,
            'total' => $total,
            'paid_amount' => $paidAmount,
            'payment_status' => $paymentStatus,
            'status' => $status,
        ]);
    }
}

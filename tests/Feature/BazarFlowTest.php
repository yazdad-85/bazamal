<?php

namespace Tests\Feature;

use App\Livewire\Admin\OrderTable;
use App\Livewire\CheckoutForm;
use App\Models\DeliveryVillage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\CartService;
use App\Services\WhatsAppLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class BazarFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_and_catalog_render(): void
    {
        $this->seed();

        $this->get('/')
            ->assertOk()
            ->assertSee('Menu Bazar')
            ->assertSee('Infak & Sedekah')
            ->assertDontSee('Bazar Kecil')
            ->assertDontSee('2 Tombol Menu Utama')
            ->assertDontSee('Toko amal untuk siswa')
            ->assertSee('Copyright '.now()->year)
            ->assertDontSee('Login Panitia')
            ->assertDontSee('>Admin<', false)
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->get('/bazar?bazar=infak')->assertOk()->assertSee('Infak & Sedekah');
    }

    public function test_checkout_siswa_creates_order_and_reduces_stock(): void
    {
        $this->seed();

        $product = Product::where('slug', 'tote-bag-kanvas-amal')->firstOrFail();
        $stockBefore = $product->stock;

        $cart = app(CartService::class);
        $cart->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->assertDontSee('Tunai (Cash/COD)')
            ->set('full_name', 'Andi Pembeli')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'tunai')
            ->call('submit')
            ->assertHasErrors(['payment_method']);

        $this->assertSame(0, Order::count());

        config(['bazar.cash_payment_enabled' => true]);

        Livewire::test(CheckoutForm::class)
            ->assertDontSee('Siswa')
            ->assertDontSee('Ambil di Lokasi')
            ->assertSee('Tunai (Cash/COD)')
            ->set('full_name', 'Andi Pembeli')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'tunai')
            ->call('submit')
            ->assertRedirect();

        $order = Order::first();
        $this->assertNotNull($order);
        $this->assertSame('umum', $order->buyer_type);
        $this->assertSame('kirim_alamat', $order->pickup_method);
        $this->assertSame('081234567890', $order->phone);
        $this->assertSame('2026-12-16', $order->delivery_date->toDateString());
        $this->assertNull($order->institution);
        $this->assertSame('diproses', $order->status);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame($stockBefore - 1, $product->fresh()->stock);

        $this->get(route('checkout.success', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee($order->order_code)
            ->assertSee('Pesanan Tersimpan')
            ->assertSee('id="push-order-prompt"', false);

        $this->get(route('orders.show', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee('Barang yang dipesan')
            ->assertSee($order->status_label);
    }

    public function test_menu_checkout_requires_a_delivery_date(): void
    {
        $this->seed();
        config(['bazar.cash_payment_enabled' => true]);

        $menu = Product::where('bazar_type', Product::TYPE_MENU)->firstOrFail();
        app(CartService::class)->add($menu, 1);

        Livewire::test(CheckoutForm::class)
            ->assertSee('Hari pengiriman')
            ->assertSee('Rabu, 16 Desember 2026')
            ->assertSee('Kamis, 17 Desember 2026')
            ->assertSee('Jumat, 18 Desember 2026')
            ->set('full_name', 'Pembeli Menu')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('payment_method', 'tunai')
            ->call('submit')
            ->assertHasErrors(['delivery_date' => ['required']])
            ->assertSee('Pilih hari pengiriman untuk Menu Bazar.');

        $this->assertSame(0, Order::count());
    }

    public function test_menu_checkout_rejects_a_date_outside_the_available_delivery_dates(): void
    {
        $this->seed();
        config(['bazar.cash_payment_enabled' => true]);

        $menu = Product::where('bazar_type', Product::TYPE_MENU)->firstOrFail();
        app(CartService::class)->add($menu, 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Pembeli Menu')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-19')
            ->set('payment_method', 'tunai')
            ->call('submit')
            ->assertHasErrors(['delivery_date' => ['in']])
            ->assertSee('Pilih salah satu hari pengiriman yang tersedia.');

        $this->assertSame(0, Order::count());
    }

    public function test_infak_checkout_does_not_request_or_store_a_delivery_date(): void
    {
        $this->seed();
        config(['bazar.cash_payment_enabled' => true]);

        $infak = Product::where('bazar_type', Product::TYPE_INFAK)->firstOrFail();
        app(CartService::class)->add($infak, 1);

        Livewire::test(CheckoutForm::class)
            ->assertDontSee('Hari pengiriman')
            ->set('full_name', 'Pemberi Infak')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'tunai')
            ->call('submit')
            ->assertRedirect();

        $order = Order::firstOrFail();
        $this->assertNull($order->delivery_date);
    }

    public function test_buyer_can_lookup_saved_order_by_code_and_name(): void
    {
        $this->seed();

        $product = Product::firstOrFail();
        $cart = app(CartService::class);
        $cart->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Budi Umum')
            ->set('phone', '081111111111')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->set('payment_proof', UploadedFile::fake()->image('qris.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('menunggu_verifikasi', $order->status);
        $this->assertGreaterThan(0, $order->items()->count());

        $this->post(route('orders.lookup'), [
            'order_code' => $order->order_code,
            'full_name' => 'Budi Umum',
        ])->assertRedirect(route('orders.show', ['orderCode' => $order->order_code]));

        $this->get(route('orders.show', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('Menunggu Verifikasi')
            ->assertSee('Batalkan dan ganti menu');
    }

    public function test_buyer_can_cancel_an_unverified_order_and_stock_returns(): void
    {
        $this->seed();

        $product = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        $stockBefore = $product->stock;
        app(CartService::class)->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Salah Klik')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->set('payment_proof', UploadedFile::fake()->image('qris.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame($stockBefore - 1, $product->fresh()->stock);

        $this->get(route('checkout.success', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee('Batalkan dan ganti menu');

        $this->post(route('orders.cancel', ['orderCode' => $order->order_code]))
            ->assertRedirect(route('products.index', ['bazar' => 'menu']))
            ->assertSessionHas('success');

        $this->assertSame('batal', $order->fresh()->status);
        $this->assertSame($stockBefore, $product->fresh()->stock);

        $order->update(['status' => 'diproses']);
        $this->post(route('orders.cancel', ['orderCode' => $order->order_code]))
            ->assertRedirect(route('orders.show', ['orderCode' => $order->order_code]))
            ->assertSessionHas('error');
        $this->assertSame('diproses', $order->fresh()->status);
    }

    public function test_mixed_cart_is_delivered_and_charged_one_delivery_fee(): void
    {
        $this->seed();

        $besar = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        $infak = Product::where('slug', 'infak-sedekah')->firstOrFail();
        $price = $besar->price + $infak->price;

        $cart = app(CartService::class);
        $cart->add($besar, 1);
        $cart->add($infak, 1);

        Livewire::test(CheckoutForm::class)
            ->assertDontSee('Ambil di Lokasi')
            ->assertSee('Hari pengiriman')
            ->set('full_name', 'Siti Umum')
            ->set('phone', '081222222222')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8, RT 02/RW 03, Kelurahan Sumber')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->set('payment_proof', UploadedFile::fake()->image('qris.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('kirim_alamat', $order->pickup_method);
        $this->assertSame('Jl. Melati No. 8, RT 02/RW 03, Kelurahan Sumber', $order->delivery_address);
        $this->assertSame('2026-12-16', $order->delivery_date->toDateString());
        $this->assertSame($price, $order->subtotal);
        $this->assertSame(10000, $order->delivery_fee);

        $this->get(route('checkout.success', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee('Rp 10.000')
            ->assertSee('Kirim ke Alamat')
            ->assertSee('Jl. Melati No. 8')
            ->assertSee('Rabu, 16 Desember 2026');

        $this->get(route('orders.show', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee('Rabu, 16 Desember 2026');

        $message = app(WhatsAppLinkService::class)->message($order);
        $this->assertStringContainsString('Hari pengiriman: Rabu, 16 Desember 2026', $message);

        $admin = User::where('email', 'admin@bazar.test')->firstOrFail();
        $this->actingAs($admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee('Rabu, 16 Desember 2026');
    }

    public function test_order_details_are_not_visible_from_another_session(): void
    {
        $this->seed();

        $product = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        app(CartService::class)->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Rahasia Pembeli')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->set('payment_proof', UploadedFile::fake()->image('qris.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame(26, strlen($order->order_code));

        $this->flushSession();

        $this->get(route('checkout.success', ['orderCode' => $order->order_code]))
            ->assertRedirect(route('orders.index'))
            ->assertDontSee('Rahasia Pembeli');

        $this->get(route('orders.show', ['orderCode' => $order->order_code]))
            ->assertRedirect(route('orders.index'))
            ->assertDontSee('Rahasia Pembeli');

        $this->get(route('checkout.success', ['orderCode' => 'BA-000101-TIDAKADA']))
            ->assertRedirect(route('orders.index'));
    }

    public function test_saving_status_after_viewing_the_proof_returns_to_the_order_page(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('payment-proofs/bukti.jpg', UploadedFile::fake()->image('bukti.jpg')->getContent());
        $order = Order::create([
            'order_code' => 'BA-PROOF-BACK',
            'buyer_type' => 'umum',
            'full_name' => 'Pembeli Bukti',
            'phone' => '081234567890',
            'pickup_method' => 'kirim_alamat',
            'payment_method' => 'transfer',
            'payment_proof' => 'payment-proofs/bukti.jpg',
            'subtotal' => 25000,
            'status' => 'menunggu_verifikasi',
        ]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_INTI]));

        $this->get(route('admin.orders.show', $order))->assertOk();
        $this->get(route('admin.orders.proof', $order))->assertOk();

        $this->patch(route('admin.orders.status', $order), ['status' => 'diproses'])
            ->assertRedirect(route('admin.orders.show', $order))
            ->assertSessionHas('success', 'Status pesanan diperbarui.');

        $this->assertSame('diproses', $order->fresh()->status);
    }

    public function test_order_list_and_report_link_only_orders_that_have_a_proof(): void
    {
        $withProof = $this->createOrderForProofListing('BA-WITH-PROOF', 'payment-proofs/ada.jpg');
        $withoutProof = $this->createOrderForProofListing('BA-NO-PROOF', null);
        $admin = User::factory()->create(['role' => User::ROLE_INTI]);
        $proofUrlAttribute = 'data-proof-url="'.route('admin.orders.proof', $withProof).'"';
        $missingProofUrlAttribute = 'data-proof-url="'.route('admin.orders.proof', $withoutProof).'"';

        Livewire::actingAs($admin)
            ->test(OrderTable::class)
            ->assertSeeHtml($proofUrlAttribute)
            ->assertDontSeeHtml($missingProofUrlAttribute);

        $this->actingAs($admin)
            ->get(route('admin.reports.index'))
            ->assertOk()
            ->assertSee($proofUrlAttribute, false)
            ->assertDontSee($missingProofUrlAttribute, false);

        $export = $this->actingAs($admin)->get(route('admin.reports.export'));
        $export->assertOk();
        $export->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        $sheet = $this->xlsxSheetContents($export->streamedContent());

        $this->assertStringContainsString('Bukti Pembayaran', $sheet);
        $this->assertStringContainsString(route('admin.orders.proof', $withProof), $sheet);
        $this->assertStringNotContainsString(route('admin.orders.proof', $withoutProof), $sheet);
    }

    public function test_coordinator_report_hides_the_proof_of_orders_from_other_institutions(): void
    {
        $otherOrder = $this->createOrderForProofListing('BA-OTHER-PROOF', 'payment-proofs/lain.jpg');
        $coordinator = User::factory()->create(['role' => User::ROLE_KOORDINATOR, 'institution' => 'SMP']);

        $this->actingAs($coordinator)
            ->get(route('admin.reports.index'))
            ->assertOk()
            ->assertDontSee(route('admin.orders.proof', $otherOrder));

        $this->actingAs($coordinator)
            ->get(route('admin.orders.proof', $otherOrder))
            ->assertForbidden();
    }

    private function configuredVillageId(): string
    {
        Setting::setMany(['delivery_rate_per_km' => '2000', 'delivery_min_fee' => '5000', 'delivery_fee_rounding' => '1000']);

        $village = DeliveryVillage::query()->where('district', 'Cerme')->firstOrFail();
        $village->update(['distance_km' => 5]);

        return (string) $village->id;
    }

    private function createOrderForProofListing(string $orderCode, ?string $proofPath): Order
    {
        return Order::create([
            'order_code' => $orderCode,
            'buyer_type' => 'umum',
            'full_name' => 'Pembeli Bukti',
            'phone' => '081234567890',
            'pickup_method' => 'kirim_alamat',
            'payment_method' => $proofPath ? 'transfer' : 'tunai',
            'payment_proof' => $proofPath,
            'subtotal' => 25000,
            'status' => 'menunggu_verifikasi',
        ]);
    }

    public function test_transfer_proof_is_not_public(): void
    {
        $this->seed();
        Storage::fake('local');
        Storage::fake('public');

        $product = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        app(CartService::class)->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Pembeli Transfer')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'transfer')
            ->set('payment_proof', UploadedFile::fake()->image('bukti.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        Storage::disk('local')->assertExists($order->payment_proof);
        Storage::disk('public')->assertMissing($order->payment_proof);

        $this->get(route('admin.orders.proof', $order))->assertNotFound();

        $admin = User::where('email', 'admin@bazar.test')->firstOrFail();
        $this->actingAs($admin)
            ->get(route('admin.orders.proof', $order))
            ->assertOk();
    }

    public function test_checkout_rejects_an_oversized_payment_proof_with_a_clear_message(): void
    {
        $this->seed();
        Storage::fake('local');

        app(CartService::class)->add(Product::where('slug', 'tote-bag-kanvas-amal')->firstOrFail(), 1);

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Pembeli Foto Besar')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'transfer')
            ->set('payment_proof', UploadedFile::fake()->image('bukti.jpg')->size(2049))
            ->call('submit')
            ->assertHasErrors(['payment_proof' => 'max'])
            ->assertSee('Ukuran bukti pembayaran terlalu besar.');

        $this->assertSame(0, Order::count());
    }

    public function test_qris_checkout_requires_a_payment_proof(): void
    {
        $this->seed();
        Storage::fake('local');
        Storage::fake('public');

        $product = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        app(CartService::class)->add($product, 1);

        Livewire::test(CheckoutForm::class)
            ->assertSee('Bukti pembayaran berhasil')
            ->set('full_name', 'Pembeli QRIS')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->call('submit')
            ->assertHasErrors(['payment_proof']);

        $this->assertSame(0, Order::count());

        Livewire::test(CheckoutForm::class)
            ->set('full_name', 'Pembeli QRIS')
            ->set('phone', '081234567890')
            ->set('delivery_district', 'Cerme')
            ->set('delivery_village_id', $this->configuredVillageId())
            ->set('delivery_address', 'Jl. Melati No. 8')
            ->set('delivery_date', '2026-12-16')
            ->set('payment_method', 'online')
            ->set('payment_proof', UploadedFile::fake()->image('qris-berhasil.jpg'))
            ->call('submit')
            ->assertRedirect();

        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('online', $order->payment_method);
        $this->assertSame('menunggu_verifikasi', $order->status);
        Storage::disk('local')->assertExists($order->payment_proof);
        Storage::disk('public')->assertMissing($order->payment_proof);
    }

    public function test_menu_orders_close_on_1_december_while_infak_stays_open(): void
    {
        $this->seed();

        $menu = Product::where('slug', 'kaos-kebaikan')->firstOrFail();
        $infak = Product::where('slug', 'infak-sedekah')->firstOrFail();

        $this->travelTo(Carbon::parse('2026-11-30 21:00:00', 'Asia/Jakarta'));
        $this->post(route('cart.store'), ['product_id' => $menu->id, 'qty' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'Asia/Jakarta'));
        $this->post(route('cart.store'), ['product_id' => $menu->id, 'qty' => 1])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->post(route('cart.store'), ['product_id' => $infak->id, 'qty' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_cart_is_the_place_to_review_and_add_another_menu(): void
    {
        $this->seed();

        $product = Product::where('slug', 'kaos-kebaikan')->firstOrFail();

        $this->post(route('cart.store'), ['product_id' => $product->id, 'qty' => 2])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee($product->name)
            ->assertSee('Lanjutkan pembayaran')
            ->assertSee('Tambah menu');

        $this->get(route('checkout.show'))
            ->assertOk()
            ->assertSee('Metode Pembayaran')
            ->assertSee('alt="'.$product->name.'"', false);
    }

    public function test_admin_can_access_dashboard_and_export(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@bazar.test')->firstOrFail();
        $menu = Product::where('bazar_type', Product::TYPE_MENU)->firstOrFail();
        $infak = Product::where('bazar_type', Product::TYPE_INFAK)->firstOrFail();
        $order = Order::create([
            'order_code' => 'BA-DASH-1',
            'buyer_type' => 'umum',
            'full_name' => 'Pembeli Dashboard',
            'phone' => '081234567890',
            'pickup_method' => 'ambil_stand',
            'payment_method' => 'tunai',
            'subtotal' => 25000,
            'status' => 'diproses',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $menu->id,
            'product_name' => $menu->name,
            'price' => 15000,
            'qty' => 1,
            'line_total' => 15000,
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $infak->id,
            'product_name' => $infak->name,
            'price' => 10000,
            'qty' => 1,
            'line_total' => 10000,
        ]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Total Menu Bazar')
            ->assertSee('Rp 15.000')
            ->assertSee('Total Infak & Sedekah', false)
            ->assertSee('Rp 10.000');

        $export = $this->actingAs($admin)->get('/admin/reports/export');

        $export->assertOk();
        $export->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );
        $export->assertDownload();
        $this->assertStringEndsWith('.xlsx', $export->headers->get('content-disposition'));
    }

    public function test_incoming_order_badge_disappears_when_the_order_is_processed(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@bazar.test')->firstOrFail();
        $order = Order::create([
            'order_code' => 'BA-BADGE-1',
            'buyer_type' => 'umum',
            'full_name' => 'Pembeli Baru',
            'phone' => '081234567890',
            'pickup_method' => 'kirim_alamat',
            'delivery_address' => 'Jl. Melati No. 8',
            'payment_method' => 'online',
            'subtotal' => 10000,
            'status' => 'menunggu_verifikasi',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('1 pesanan masuk', false)
            ->assertSee('Baru');

        Livewire::actingAs($admin)
            ->test(OrderTable::class)
            ->call('updateStatus', $order->id, 'diproses');

        $this->assertSame('diproses', $order->fresh()->status);

        $this->actingAs($admin)
            ->get(route('admin.orders.index'))
            ->assertOk()
            ->assertDontSee('pesanan masuk', false)
            ->assertDontSee('>Baru<', false);
    }

    public function test_admin_can_update_settings(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@bazar.test')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin/settings')
            ->assertOk()
            ->assertSee('Bendahara Inti')
            ->assertSee('Gambar QRIS')
            ->assertDontSee('WA Panitia');

        $this->actingAs($admin)
            ->put('/admin/settings', [
                'site_name' => 'Bazar Amal Yayasan',
                'bank_info' => 'BSI 111 a.n. Bendahara',
                'wa_bendahara' => '6281111111111',
            ])
            ->assertRedirect();

        $this->assertSame('Bazar Amal Yayasan', Setting::siteName());
        $this->assertSame('6281111111111', Setting::bendaharaWhatsApp());
    }

    private function xlsxSheetContents(string $binary): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $this->assertNotFalse($path);
        file_put_contents($path, $binary);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        $this->assertNotFalse($sheet);

        return $sheet;
    }
}

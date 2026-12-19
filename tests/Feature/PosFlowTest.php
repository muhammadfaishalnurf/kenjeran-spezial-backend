<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PosFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'password-hash',
            'role' => 'admin',
        ]);
        $this->authenticate($this->admin);
    }

    public function test_sale_is_atomic_and_idempotent_when_stock_is_insufficient_or_request_repeats(): void
    {
        $product = Product::create([
            'code' => '10001',
            'name' => 'Blus Motif',
            'category' => 'Atasan',
            'cost_price' => 50000,
            'sale_price' => 90000,
            'stock' => 1,
        ]);
        $payment = PaymentMethod::where('name', 'Cash')->firstOrFail();
        $key = (string) Str::uuid();

        $this->postJson('/api/sales', [
            'idempotency_key' => $key,
            'payment_method_id' => $payment->id,
            'channel' => 'offline',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertUnprocessable();

        $this->assertSame(1, $product->fresh()->stock);
        $this->assertSame(0, Sale::count());

        $payload = [
            'idempotency_key' => $key,
            'payment_method_id' => $payment->id,
            'channel' => 'offline',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];

        $this->postJson('/api/sales', $payload)->assertCreated()->assertJsonPath('data.total', '90000.00');
        $this->postJson('/api/sales', $payload)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, StockMovement::where('type', 'sale')->count());

        $this->getJson('/api/reports/financial?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('total_income', 90000)
            ->assertJsonPath('by_payment_method.0.payment_method_name', 'Cash')
            ->assertJsonPath('by_channel.0.channel', 'offline')
            ->assertJsonPath('products_sold.0.profit', 40000);

        $response = $this->get('/api/reports/financial/export?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->assertStringStartsWith('PK', $response->streamedContent());
    }

    public function test_stock_report_can_be_exported_as_an_xlsx_workbook(): void
    {
        Product::create([
            'code' => '10005',
            'name' => '=1+1',
            'category' => 'Atasan',
            'pattern' => 'Bunga',
            'size' => 'M',
            'cost_price' => 50000,
            'sale_price' => 90000,
            'stock' => 1,
        ]);

        $response = $this->get('/api/reports/stock/export')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $content = $response->streamedContent();
        $this->assertStringStartsWith('PK', $content);

        $path = tempnam(sys_get_temp_dir(), 'pos-report-');
        try {
            $this->assertNotFalse(file_put_contents($path, $content));
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame('=1+1', $sheet->getCell('B2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
        } finally {
            unlink($path);
        }
    }

    public function test_excel_stock_event_is_idempotent_and_rejects_stale_version(): void
    {
        config(['pos.sync_token' => 'test-sync-token']);
        $product = Product::create([
            'code' => '10002',
            'name' => 'Rok Motif',
            'category' => 'Bawahan',
            'cost_price' => 40000,
            'sale_price' => 80000,
            'stock' => 2,
            'stock_version' => 1,
        ]);
        $this->withToken('test-sync-token');

        $this->postJson('/api/sync/agent/movements', [
            'event_uuid' => (string) Str::uuid(),
            'product_code' => $product->code,
            'quantity_delta' => 1,
            'expected_stock_version' => 0,
            'reason' => 'Restock Excel',
        ])->assertStatus(409);

        $eventId = (string) Str::uuid();
        $payload = [
            'event_uuid' => $eventId,
            'product_code' => $product->code,
            'quantity_delta' => 1,
            'expected_stock_version' => 1,
            'reason' => 'Restock Excel',
        ];

        $this->postJson('/api/sync/agent/movements', $payload)->assertCreated();
        $this->postJson('/api/sync/agent/movements', $payload)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(3, $product->fresh()->stock);
        $this->assertSame(1, StockMovement::where('event_uuid', $eventId)->count());
    }

    public function test_stock_adjustment_requires_a_current_version_and_records_the_reason(): void
    {
        $product = Product::create([
            'code' => '10004',
            'name' => 'Cardigan',
            'category' => 'Atasan',
            'cost_price' => 10000,
            'sale_price' => 20000,
            'stock' => 3,
        ]);

        $this->postJson('/api/products/'.$product->id.'/stock', [
            'quantity_delta' => -1,
            'reason' => 'Barang rusak',
            'expected_stock_version' => 0,
        ])->assertCreated();

        $this->postJson('/api/products/'.$product->id.'/stock', [
            'quantity_delta' => 1,
            'reason' => 'Stok masuk',
            'expected_stock_version' => 0,
        ])->assertStatus(409);

        $this->assertSame(2, $product->fresh()->stock);
        $this->assertSame('Barang rusak', StockMovement::where('product_id', $product->id)->latest()->value('reason'));
    }

    public function test_cashier_cannot_create_products(): void
    {
        $cashier = User::create([
            'name' => 'Kasir',
            'email' => 'cashier@example.test',
            'password' => 'password-hash',
            'role' => 'cashier',
        ]);
        $this->authenticate($cashier);

        $this->postJson('/api/products', [
            'code' => '10003',
            'name' => 'Dress',
            'category' => 'Dress',
            'cost_price' => 50000,
            'sale_price' => 100000,
            'stock' => 1,
        ])->assertForbidden();
    }

    public function test_admin_can_create_users_with_roles_and_hashed_passwords(): void
    {
        $this->postJson('/api/users', [
            'name' => 'Kasir Baru',
            'email' => 'new-cashier@example.test',
            'password' => 'a-strong-password',
            'role' => 'cashier',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'cashier')
            ->assertJsonMissingPath('data.password');

        $user = User::where('email', 'new-cashier@example.test')->firstOrFail();
        $this->assertNotSame('a-strong-password', $user->password);
    }

    public function test_login_sets_an_httponly_cookie_without_returning_the_session_token(): void
    {
        $this->admin->update(['password' => 'a-strong-password']);

        $response = $this->postJson('/api/auth/login', [
            'email' => $this->admin->email,
            'password' => 'a-strong-password',
        ])->assertOk()->assertJsonMissingPath('token');

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'pos_session');

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());

        $this->withCookie('pos_session', $cookie->getValue())
            ->getJson('/api/auth/session')
            ->assertOk()
            ->assertJsonPath('user.id', $this->admin->id);
    }

    private function authenticate(User $user): void
    {
        $token = Str::random(64);
        ApiToken::create([
            'user_id' => $user->id,
            'name' => 'feature-test',
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);
        $this->withToken($token);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpenseReceiptUploadTest extends TestCase
{
    use RefreshDatabase;

    private function deviceToken(): string
    {
        Tenant::create(['id' => 'tenant-slips', 'business_name' => 'Slips', 'owner_email' => 'slips@example.com']);
        $user = User::factory()->create();
        $plain = $user->createToken('device')->plainTextToken;
        Device::create([
            'tenant_id' => 'tenant-slips',
            'name' => 'Till',
            'device_identifier' => (string) Str::uuid(),
            'token_id' => (int) explode('|', $plain)[0],
            'is_revoked' => false,
        ]);

        return $plain;
    }

    public function test_a_till_uploads_a_pay_out_slip_under_the_expense_id(): void
    {
        Storage::fake('public');
        $token = $this->deviceToken();
        $expenseId = (string) Str::uuid();

        $this->withToken($token)
            ->post("/api/v1/expense-receipts/{$expenseId}", [
                'receipt' => UploadedFile::fake()->image('slip.jpeg', 300, 400),
            ])
            ->assertOk()
            ->assertJsonPath('path', "expense-receipts/{$expenseId}.jpg");

        Storage::disk('public')->assertExists("expense-receipts/{$expenseId}.jpg");
    }

    public function test_only_an_expense_id_names_the_file(): void
    {
        Storage::fake('public');
        $token = $this->deviceToken();

        $this->withToken($token)
            ->post('/api/v1/expense-receipts/evil.php', [
                'receipt' => UploadedFile::fake()->image('slip.png'),
            ])
            ->assertStatus(422);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_an_unpaired_caller_cannot_upload(): void
    {
        Storage::fake('public');

        $this->post('/api/v1/expense-receipts/'.Str::uuid(), [
            'receipt' => UploadedFile::fake()->image('slip.png'),
        ], ['Accept' => 'application/json'])->assertUnauthorized();
    }
}

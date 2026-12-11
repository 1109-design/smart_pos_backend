<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateBackOfficeUser;
use App\Models\Accounting\GlAccount;
use App\Models\BankAccount;
use App\Models\Business;
use App\Models\SyncRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accounting\BankAccountService;
use App\Services\Accounting\ChartOfAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackOfficeBankAccountEditTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId = 'tenant-bank-edit-1';

    private function actingBackOfficeSession(string $role = 'business_owner'): void
    {
        $this->withoutMiddleware(AuthenticateBackOfficeUser::class);

        Tenant::firstOrCreate(['id' => $this->tenantId], ['business_name' => $this->tenantId, 'owner_email' => $this->tenantId.'@example.com', 'pairing_code' => substr(md5($this->tenantId), 0, 6)]);
        Business::firstOrCreate(['id' => $this->tenantId], ['name' => $this->tenantId, 'currency_code' => 'USD', 'accounting_go_live_date' => '2026-01-01']);
        (new ChartOfAccountsSeeder)->seedForBusiness($this->tenantId);

        $user = User::factory()->create([
            'id' => (string) Str::uuid(), 'business_id' => $this->tenantId,
            'email' => $this->tenantId.'-user@example.com', 'is_active' => true,
        ]);

        session(['backoffice' => [
            'tenant_id' => $this->tenantId, 'user_id' => $user->id, 'user_name' => $user->name,
            'user_email' => $user->email, 'role' => $role, 'business_name' => $this->tenantId,
            'currency_code' => 'USD',
        ]]);
    }

    public function test_update_changes_details_renames_minted_gl_and_keeps_currency_and_gl_link(): void
    {
        $this->actingBackOfficeSession();
        $bank = app(BankAccountService::class)->create($this->tenantId, 'CBZ Main', '111', 'Harare', null, null, 'ZWG');
        $bank->update(['accepts_card_swipe' => false, 'show_on_documents' => false]);
        $glId = $bank->gl_account_id;

        $this->put("/office/bank-accounts/{$bank->id}", [
            'name' => 'CBZ Operations',
            'account_number' => '222',
            'branch' => 'Bulawayo',
            'branch_code' => 'B1',
            'swift_code' => 'COBZZWHA',
            'currency_code' => 'USD', // must be ignored
            'gl_account_id' => (string) Str::uuid(), // must be ignored
        ])->assertRedirect();

        $bank->refresh();
        $this->assertSame('CBZ Operations', $bank->name);
        $this->assertSame('222', $bank->account_number);
        $this->assertSame('B1', $bank->branch_code);
        $this->assertSame('ZWG', $bank->currency_code);
        $this->assertSame($glId, $bank->gl_account_id);
        $this->assertSame('CBZ Operations', GlAccount::find($glId)->name);

        $payload = SyncRecord::where('table_name', 'bank_accounts')->where('record_uuid', $bank->id)->latest('id')->first()->payload;
        $this->assertFalse($payload['accepts_card_swipe']);
        $this->assertFalse($payload['show_on_documents']);
    }

    public function test_update_does_not_rename_a_hand_linked_gl_account(): void
    {
        $this->actingBackOfficeSession();
        $gl = GlAccount::where('business_id', $this->tenantId)->where('code', '1010')->firstOrFail();
        $bank = app(BankAccountService::class)->create($this->tenantId, 'Old Name', null, null, null, null, 'USD', $gl->id);
        $originalGlName = $gl->name;

        $this->put("/office/bank-accounts/{$bank->id}", ['name' => 'New Name'])->assertRedirect();

        $this->assertSame('New Name', $bank->fresh()->name);
        $this->assertSame($originalGlName, $gl->fresh()->name);
    }

    public function test_update_requires_a_name_and_the_right_tenant(): void
    {
        $this->actingBackOfficeSession();
        $bank = app(BankAccountService::class)->create($this->tenantId, 'Mine');
        $this->put("/office/bank-accounts/{$bank->id}", ['name' => ''])->assertSessionHasErrors('name');

        $other = BankAccount::create(['business_id' => 'someone-else', 'name' => 'Theirs', 'currency_code' => 'USD', 'gl_account_id' => (string) Str::uuid()]);
        $this->put("/office/bank-accounts/{$other->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->assertSame('Theirs', $other->fresh()->name);
    }
}

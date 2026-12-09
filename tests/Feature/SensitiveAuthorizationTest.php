<?php

namespace Tests\Feature;

use App\Models\company;
use App\Models\User;
use App\Models\UserAclPermission;
use App\Services\CyberneticAdminAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SensitiveAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken);
    }

    public function test_employee_cannot_create_or_delete_users(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $victim = User::factory()->create(['role' => 'hr']);

        $this->as($employee)->postJson('/api/users', [
            'name' => 'Escalated',
            'email' => 'escalated@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'hr',
        ])->assertForbidden();

        $this->as($employee)->deleteJson('/api/users/'.$victim->id)->assertForbidden();
        $this->assertNotSoftDeleted($victim);
    }

    public function test_admin_can_create_a_user_and_hr_cannot_delete_an_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $hr = User::factory()->create(['role' => 'hr']);

        $this->as($admin)->postJson('/api/users', [
            'name' => 'Payroll Clerk',
            'email' => 'clerk@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'user',
        ])->assertCreated()
            ->assertJsonPath('user.role', 'user');

        $this->as($hr)->deleteJson('/api/users/'.$admin->id)->assertForbidden();
        $this->assertNotSoftDeleted($admin);

        $this->as($admin)->deleteJson('/api/users/'.$hr->id)->assertStatus(204);
    }

    public function test_employee_cannot_read_payroll_but_hr_can(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $hr = User::factory()->create(['role' => 'hr']);

        $this->as($employee)->getJson('/api/salary')->assertForbidden();
        $this->as($employee)->getJson('/api/allowances')->assertForbidden();
        $this->as($employee)->getJson('/api/loans')->assertForbidden();

        $this->as($hr)->getJson('/api/salary')->assertOk();
        $this->as($hr)->getJson('/api/allowances')->assertOk();
    }

    public function test_user_role_keeps_bonus_access_and_loses_salary_access(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $hr = User::factory()->create(['role' => 'hr']);

        $this->as($user)->getJson('/api/salary')->assertForbidden();
        $this->as($user)->getJson('/api/bonuses')->assertOk();
        $this->as($hr)->getJson('/api/bonuses')->assertOk();
    }

    public function test_guest_cannot_manage_users(): void
    {
        $this->deleteJson('/api/users/1')->assertUnauthorized();
        $this->getJson('/api/salary')->assertUnauthorized();
    }

    public function test_upload_rejects_html_and_cors_rejects_unknown_origins(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);

        $this->as($employee)->withHeader('Accept', 'application/json')->post('/api/media/firebase', [
            'file' => UploadedFile::fake()->create('shell.html', 20, 'text/html'),
        ])->assertStatus(422);

        $this->as($employee)->postJson('/api/media/firebase-base64', [
            'file_base64' => base64_encode('<html><script>alert(1)</script></html>'),
            'mime' => 'text/html',
            'file_name' => 'shell.html',
        ])->assertStatus(422);

        $this->as($employee)->postJson('/api/media/firebase-base64', [
            'file_base64' => base64_encode('<html><script>alert(1)</script></html>'),
            'mime' => 'image/jpeg',
            'file_name' => 'photo.jpg',
        ])->assertStatus(422);

        config([
            'cors.allowed_origins' => ['https://exihr.insourceit.cc'],
            'cors.allowed_origins_patterns' => [],
        ]);

        $blocked = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/public/branding');

        $this->assertNotSame('https://evil.example', $blocked->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $blocked->headers->get('Access-Control-Allow-Origin'));

        $allowed = $this->withHeaders([
            'Origin' => 'https://exihr.insourceit.cc',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/public/branding');

        $allowed->assertHeader('Access-Control-Allow-Origin', 'https://exihr.insourceit.cc');
    }

    public function test_signed_in_user_can_change_own_password_without_employee_master(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);

        $this->as($employee)->postJson('/api/employees/change-password', [])
            ->assertStatus(422);
    }

    public function test_salary_edit_follows_edit_permission_not_add(): void
    {
        $clerk = User::factory()->create(['role' => 'user', 'acl_customized' => true]);
        UserAclPermission::query()->create([
            'user_id' => $clerk->id,
            'module_key' => 'SalaryProcessPage',
            'can_view' => true,
            'can_add' => false,
            'can_edit' => true,
            'can_delete' => false,
            'can_approve' => false,
        ]);

        $this->as($clerk)->postJson('/api/salary', [])->assertForbidden();
        $this->assertNotSame(403, $this->as($clerk)->putJson('/api/salary/1', [])->status());

        $this->as($clerk)->putJson('/api/salary/1', [
            'basic_salary' => 50000,
            'status' => 'pending',
            'month' => '01',
            'year' => '2026',
        ])->assertForbidden();

        $hr = User::factory()->create(['role' => 'hr']);
        $this->assertNotSame(403, $this->as($hr)->putJson('/api/salary/1', [
            'basic_salary' => 50000,
            'status' => 'pending',
            'month' => '01',
            'year' => '2026',
        ])->status());
    }

    public function test_employee_cannot_list_company_employees(): void
    {
        $company = company::create([
            'company_code' => 'CTL',
            'name' => 'Control Plane',
            'location' => 'Colombo',
        ]);
        $employee = User::factory()->create(['role' => 'employee']);

        $this->as($employee)->getJson('/api/apiData/companies/'.$company->id.'/employees')->assertForbidden();
    }

    public function test_cybernetic_admin_can_list_company_employees_without_a_user_account(): void
    {
        $company = company::create([
            'company_code' => 'CTL2',
            'name' => 'Control Plane Two',
            'location' => 'Colombo',
        ]);

        $this->mock(CyberneticAdminAuth::class, function ($mock) {
            $mock->shouldReceive('checkRequest')->andReturn(true);
        });

        $this->getJson('/api/apiData/companies/'.$company->id.'/employees')->assertOk();
    }
}

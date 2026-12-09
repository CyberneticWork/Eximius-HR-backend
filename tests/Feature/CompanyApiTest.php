<?php

namespace Tests\Feature;

use App\Models\company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_companies_endpoint_returns_company_code_and_display_label(): void
    {
        company::create([
            'company_code' => 'SPM-S',
            'name' => 'Sample Company',
            'location' => 'Colombo',
            'established' => 2020,
        ]);

        $user = User::factory()->create(['role' => 'admin']);
        $response = $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken)
            ->getJson('/api/companies');

        $response->assertOk();
        $response->assertJsonFragment([
            'company_code' => 'SPM-S',
            'name' => 'Sample Company',
            'location' => 'Colombo',
        ]);
    }
}

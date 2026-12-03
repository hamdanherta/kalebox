<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Bonus;
use App\Models\Career;
use App\Models\Client;
use App\Models\Content;
use App\Models\Cutting;
use App\Models\Division;
use App\Models\Employee;
use App\Models\EmployeeStatus;
use App\Models\FinanceTransaction;
use App\Models\Finishing;
use App\Models\LeaveRequest;
use App\Models\Material;
use App\Models\Member;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Overtime;
use App\Models\Payroll;
use App\Models\Position;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PromotionPlatform;
use App\Models\QrisSetting;
use App\Models\RegistrationCode;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WorkSchedule;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ComprehensiveSystemAuditTest extends TestCase
{
    protected array $users = [];
    protected array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Hard safety guard: NEVER run against live kalebox database
        $dbName = config('database.connections.mysql.database');
        if ($dbName !== 'kalebox_test') {
            $this->fail("SAFETY ABORT: Refusing to run audit test against database '{$dbName}'. Must be 'kalebox_test'.");
        }

        Storage::fake('public');

        // Fresh schema & seed for isolated deterministic test
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
    }

    /**
     * Helper to register all 6 internal roles + 2 members through real API endpoints
     */
    protected function bootstrapAllRoleAccounts(): void
    {
        $internalAccounts = [
            'owner'    => ['name' => 'Budi Owner', 'role' => 'owner', 'email' => 'budi@ownerkalebox.id'],
            'manager'  => ['name' => 'Siti Manager', 'role' => 'manager', 'email' => 'siti@managerkalebox.id'],
            'admin'    => ['name' => 'Rina Admin', 'role' => 'admin', 'email' => 'rina@adminkalebox.id'],
            'design'   => ['name' => 'Andi Desain', 'role' => 'design', 'email' => 'andi@desainkalebox.id'],
            'staff'    => ['name' => 'Joko Produksi', 'role' => 'staff', 'email' => 'joko@produksikalebox.id'],
            'keuangan' => ['name' => 'Dewi Keuangan', 'role' => 'keuangan', 'email' => 'dewi@keuangankalebox.id'],
        ];

        foreach ($internalAccounts as $key => $payload) {
            $res = $this->postJson('/api/auth/internal/register', [
                'name' => $payload['name'],
                'role' => $payload['role'],
                'email' => $payload['email'],
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'phone' => '08123456789' . rand(0, 9),
            ]);
            $res->assertStatus(201);
            $this->tokens[$key] = $res->json('data.token');
            $this->users[$key] = User::with(['role', 'employee'])->find($res->json('data.user.id'));
        }

        foreach (['member1' => 'member1@gmail.com', 'member2' => 'member2@gmail.com'] as $key => $email) {
            $res = $this->postJson('/api/auth/member/register', [
                'name' => ucfirst($key) . ' Pelanggan',
                'email' => $email,
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'phone' => '08198765432',
                'address' => 'Jl. Jenderal Sudirman No. 10, Jambi',
            ]);
            $res->assertStatus(201);
            $this->tokens[$key] = $res->json('data.token');
            $this->users[$key] = User::with(['role', 'member'])->find($res->json('data.user.id'));
        }
    }

    protected function authHeaders(string $roleKey): array
    {
        app('auth')->forgetGuards();
        return [
            'Authorization' => 'Bearer ' . $this->tokens[$roleKey],
            'Accept' => 'application/json',
        ];
    }

    protected function asGuest()
    {
        app('auth')->forgetGuards();
        return $this->withHeaders(['Accept' => 'application/json']);
    }

    protected function fakePngBase64(): string
    {
        // Minimal valid 1x1 PNG image base64
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    }

    /**
     * TEST 1: Auth, All 7 Roles Registration/Login, Domain/Limit Validation, Profile & Password
     */
    public function test_01_auth_all_roles_profile_and_password_flows(): void
    {
        $this->bootstrapAllRoleAccounts();

        // 2nd Owner must be rejected (422)
        $this->postJson('/api/auth/internal/register', [
            'name' => 'Owner Kedua',
            'role' => 'owner',
            'email' => 'owner2@ownerkalebox.id',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(422);

        // 2nd Manager must be rejected (422)
        $this->postJson('/api/auth/internal/register', [
            'name' => 'Manager Kedua',
            'role' => 'manager',
            'email' => 'manager2@managerkalebox.id',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(422);

        // Wrong domain for role must be rejected (422)
        $this->postJson('/api/auth/internal/register', [
            'name' => 'Admin Salah Domain',
            'role' => 'admin',
            'email' => 'salah@gmail.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertStatus(422);

        // Member cannot login via internal login (403)
        $this->postJson('/api/auth/internal/login', [
            'email' => 'member1@gmail.com',
            'password' => 'secret123',
        ])->assertStatus(403);

        // Internal login & Member login work
        $this->postJson('/api/auth/internal/login', [
            'email' => 'dewi@keuangankalebox.id',
            'password' => 'secret123',
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->postJson('/api/auth/member/login', [
            'email' => 'member1@gmail.com',
            'password' => 'secret123',
        ])->assertStatus(200)->assertJsonPath('success', true);

        // Auth me, updateProfile, changePassword (supporting both new_password and password)
        $this->withHeaders($this->authHeaders('admin'))
            ->getJson('/api/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.user.role.name', 'admin');

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson('/api/auth/profile', [
                'name' => 'Rina Admin Updated',
                'phone' => '081111222333',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Rina Admin Updated');

        // Change password with `new_password`
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson('/api/auth/password', [
                'current_password' => 'secret123',
                'new_password' => 'newpass123',
                'new_password_confirmation' => 'newpass123',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        // Change password back with `password`
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson('/api/auth/password', [
                'current_password' => 'newpass123',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Member profile GET & PUT
        $this->withHeaders($this->authHeaders('member1'))
            ->getJson('/api/member/profile')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->withHeaders($this->authHeaders('member1'))
            ->putJson('/api/member/profile', [
                'name' => 'Member1 Baru',
                'phone' => '081999888777',
                'address' => 'Jl. Baru No. 99',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Member1 Baru');

        // Invitation code creation & verification
        $codeRes = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/registration-codes', [
                'role_id' => Role::where('name', 'design')->first()->id,
                'expires_at' => now()->addDays(3)->toDateTimeString(),
            ]);
        $codeRes->assertStatus(201);
        $codeVal = $codeRes->json('data.code');

        $this->postJson('/api/auth/internal/verify-invitation', ['code' => $codeVal])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    /**
     * TEST 2: Complete RBAC Permission Matrix across all 7 roles + Guest
     */
    public function test_02_rbac_permissions_matrix_all_roles(): void
    {
        $this->bootstrapAllRoleAccounts();

        // Guest cannot access protected routes
        $this->getJson('/api/dashboard')->assertStatus(401);
        $this->getJson('/api/finance')->assertStatus(401);
        $this->getJson('/api/member/orders')->assertStatus(401);

        // Member is blocked (403) from all internal routes
        $this->withHeaders($this->authHeaders('member1'))->getJson('/api/dashboard')->assertStatus(403);
        $this->withHeaders($this->authHeaders('member1'))->getJson('/api/orders')->assertStatus(403);
        $this->withHeaders($this->authHeaders('member1'))->getJson('/api/finance')->assertStatus(403);
        $this->withHeaders($this->authHeaders('member1'))->getJson('/api/employees')->assertStatus(403);

        // Dashboard works for all 6 internal roles (including Keuangan!)
        foreach (['owner', 'manager', 'admin', 'design', 'staff', 'keuangan'] as $role) {
            $res = $this->withHeaders($this->authHeaders($role))->getJson('/api/dashboard');
            $res->assertStatus(200)->assertJsonPath('success', true);
        }

        // Keuangan role specific dashboard fields
        $this->withHeaders($this->authHeaders('keuangan'))
            ->getJson('/api/dashboard')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'role',
                    'total_revenue',
                    'this_month_income',
                    'pending_payments_count',
                ],
            ]);

        // Keuangan: allowed on finance & payrolls & bonuses(GET), forbidden on employees write, settings, audit-logs, products write, finance DELETE
        $this->withHeaders($this->authHeaders('keuangan'))->getJson('/api/finance')->assertStatus(200);
        $this->withHeaders($this->authHeaders('keuangan'))->getJson('/api/finance/summary')->assertStatus(200);
        $this->withHeaders($this->authHeaders('keuangan'))->getJson('/api/payrolls')->assertStatus(200);
        $this->withHeaders($this->authHeaders('keuangan'))->getJson('/api/bonuses')->assertStatus(200);
        $this->withHeaders($this->authHeaders('keuangan'))->getJson('/api/audit-logs')->assertStatus(403);
        $this->withHeaders($this->authHeaders('keuangan'))->putJson('/api/settings', ['company_name' => 'Hack'])->assertStatus(403);
        $this->withHeaders($this->authHeaders('keuangan'))->postJson('/api/products', ['name' => 'Hack'])->assertStatus(403);
        $this->withHeaders($this->authHeaders('keuangan'))->postJson('/api/employees', ['name' => 'Hack'])->assertStatus(403);

        // Admin: allowed on products/clients/members/orders/contents/vendors(GET), forbidden on finance, payrolls, employees write, settings, audit-logs, vendors write
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/clients')->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/members')->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/vendors')->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/finance')->assertStatus(403);
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/payrolls')->assertStatus(403);
        $this->withHeaders($this->authHeaders('admin'))->getJson('/api/audit-logs')->assertStatus(403);
        $this->withHeaders($this->authHeaders('admin'))->postJson('/api/vendors', ['name' => 'Hack'])->assertStatus(403);
        $this->withHeaders($this->authHeaders('admin'))->postJson('/api/promotion-platforms', ['name' => 'Hack'])->assertStatus(403);

        // Design & Staff: forbidden on finance, payrolls, clients, products write, employees write, audit logs
        foreach (['design', 'staff'] as $role) {
            $this->withHeaders($this->authHeaders($role))->getJson('/api/finance')->assertStatus(403);
            $this->withHeaders($this->authHeaders($role))->getJson('/api/payrolls')->assertStatus(403);
            $this->withHeaders($this->authHeaders($role))->getJson('/api/clients')->assertStatus(403);
            $this->withHeaders($this->authHeaders($role))->postJson('/api/products', ['name' => 'Hack'])->assertStatus(403);
            $this->withHeaders($this->authHeaders($role))->getJson('/api/audit-logs')->assertStatus(403);
            $this->withHeaders($this->authHeaders($role))->getJson('/api/attendance/all')->assertStatus(403);
        }

        // Manager cannot DELETE finance (Owner exclusive)
        $trxRes = $this->withHeaders($this->authHeaders('keuangan'))
            ->postJson('/api/finance', [
                'type' => 'income',
                'category' => 'Penjualan',
                'amount' => 100000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Test RBAC Finance Delete',
            ])->assertStatus(201);
        $trxId = $trxRes->json('data.id');

        $this->withHeaders($this->authHeaders('manager'))->deleteJson("/api/finance/{$trxId}")->assertStatus(403);
        $this->withHeaders($this->authHeaders('keuangan'))->deleteJson("/api/finance/{$trxId}")->assertStatus(403);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/finance/{$trxId}")->assertStatus(200);
    }

    /**
     * TEST 3: Full CRUD (Tambah, Lihat, Edit, Hapus) on Master Produk, Kemitraan, HR, Karir, Settings, AuditLog
     */
    public function test_03_full_crud_masters_hr_partners_careers_settings(): void
    {
        $this->bootstrapAllRoleAccounts();

        // 1. Product Categories CRUD (by Admin)
        $catCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/product-categories', [
                'category_code' => 'CAT-TEST-01',
                'name' => 'Kategori Uji Coba',
                'description' => 'Deskripsi awal',
            ])->assertStatus(201);
        $catId = $catCreate->json('data.id');
        $catSlug = strtolower((string) $catCreate->json('data.category_code'));
        $this->assertEquals($catSlug, $catCreate->json('data.slug'));

        $this->withHeaders($this->authHeaders('admin'))
            ->getJson("/api/product-categories/{$catId}")
            ->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/product-categories/{$catId}", ['name' => 'Kategori Diedit'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Kategori Diedit');

        // 2. Materials CRUD (by Admin)
        $matCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/materials', [
                'material_code' => 'MAT-TEST-01',
                'name' => 'Ivory 350gsm Test',
                'price' => 2500,
                'unit' => 'lembar',
            ])->assertStatus(201);
        $matId = $matCreate->json('data.id');
        $this->assertEquals(2500, $matCreate->json('data.price_per_unit'));

        $this->withHeaders($this->authHeaders('admin'))
            ->getJson("/api/materials/{$matId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/materials/{$matId}", ['name' => 'Ivory 350gsm Edit', 'price' => 2700])
            ->assertStatus(200);

        // 3. Finishings CRUD (by Admin)
        $finCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/finishings', [
                'finishing_code' => 'FIN-TEST-01',
                'name' => 'Spot UV Test',
                'price' => 800,
            ])->assertStatus(201);
        $finId = $finCreate->json('data.id');
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/finishings/{$finId}", ['name' => 'Spot UV Edit', 'price' => 950])
            ->assertStatus(200);

        // 4. Cuttings CRUD (by Admin)
        $cutCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/cuttings', [
                'cutting_code' => 'CUT-TEST-01',
                'name' => 'Die Cut Test',
                'price' => 600,
            ])->assertStatus(201);
        $cutId = $cutCreate->json('data.id');
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/cuttings/{$cutId}", ['name' => 'Die Cut Edit', 'price' => 750])
            ->assertStatus(200);

        // 5. Products CRUD + Public endpoints + byCategory + category filter
        $prodCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/products', [
                'category_id' => $catId,
                'material_id' => $matId,
                'name' => 'Box Brownies Premium Test',
                'unit_price' => 4500,
                'min_order' => 50,
                'description' => 'Box tebal anti minyak',
                'is_active' => true,
            ])->assertStatus(201);
        $prodId = $prodCreate->json('data.id');
        $this->assertEquals(4500, $prodCreate->json('data.base_price'));

        $this->asGuest()->getJson("/api/products?category={$catSlug}")->assertStatus(200)->assertJsonPath('data.data.0.id', $prodId);
        $this->getJson("/api/products/category/{$catId}")->assertStatus(200)->assertJsonPath('success', true);
        $this->getJson("/api/products/{$prodId}")->assertStatus(200)->assertJsonPath('data.id', $prodId);

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/products/{$prodId}", ['name' => 'Box Brownies Edited', 'unit_price' => 5000])
            ->assertStatus(200);

        // Delete product & masters cleanly
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/products/{$prodId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/cuttings/{$cutId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/finishings/{$finId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/materials/{$matId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/product-categories/{$catId}")->assertStatus(200);

        // 6. Clients CRUD (Admin)
        $clientCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/clients', [
                'name' => 'CV Kuliner Jambi',
                'phone' => '0812777888',
                'email' => 'kuliner@jambi.id',
                'client_type' => 'Baru',
                'notes' => 'Jl. Sipin No. 1',
            ])->assertStatus(201);
        $clientId = $clientCreate->json('data.id');
        $this->withHeaders($this->authHeaders('admin'))->getJson("/api/clients/{$clientId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->putJson("/api/clients/{$clientId}", [
            'name' => 'CV Kuliner Jambi Baru',
            'phone' => '0812777888',
            'client_type' => 'Lama',
        ])->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/clients/{$clientId}")->assertStatus(200);

        // 7. Members CRUD (Admin)
        $memCreate = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/members', [
                'name' => 'Member Admin Created',
                'email' => 'member.admin@gmail.com',
                'password' => 'secret123',
                'phone' => '0813444555',
                'address' => 'Telanaipura',
            ])->assertStatus(201);
        $memId = $memCreate->json('data.id');
        $this->withHeaders($this->authHeaders('admin'))->putJson("/api/members/{$memId}", [
            'name' => 'Member Admin Updated',
            'phone' => '0813444555',
            'email' => 'member.admin@gmail.com',
        ])->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))->deleteJson("/api/members/{$memId}")->assertStatus(200);

        // 8. Vendors CRUD (Owner) & QRIS CRUD + setActive (Owner)
        $vendCreate = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/vendors', [
                'name' => 'Percetakan Offset Baru',
                'phone' => '0812111222',
                'address' => 'Jl. Gatot Subroto',
                'specialization' => 'Cetak Offset',
            ])->assertStatus(201);
        $vendId = $vendCreate->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/vendors/{$vendId}", ['name' => 'Percetakan Offset Edit'])->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/vendors/{$vendId}")->assertStatus(200);

        $qrisCreate = $this->withHeaders($this->authHeaders('owner'))
            ->post('/api/qris', [
                'account_name' => 'Kalebox QRIS BCA',
                'qr_image' => UploadedFile::fake()->image('qris.png', 200, 200),
                'is_active' => 0,
            ])->assertStatus(201);
        $qrisId = $qrisCreate->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/qris/{$qrisId}/active")->assertStatus(200);
        $this->getJson('/api/qris/active')->assertStatus(200)->assertJsonPath('data.id', $qrisId);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/qris/{$qrisId}")->assertStatus(200);

        // 9. HR Masters CRUD: Divisions, Positions, EmployeeStatuses, WorkSchedules, Bonuses, Employees
        $divId = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/divisions', ['name' => 'Divisi QA'])
            ->assertStatus(201)->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/divisions/{$divId}", ['name' => 'Divisi QA Edit'])->assertStatus(200);

        $posId = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/positions', ['division_id' => $divId, 'name' => 'QA Engineer'])
            ->assertStatus(201)->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/positions/{$posId}", [
            'division_id' => $divId,
            'name' => 'Senior QA',
        ])->assertStatus(200);

        $esId = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/employee-statuses', ['name' => 'Freelance QA'])
            ->assertStatus(201)->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/employee-statuses/{$esId}", ['name' => 'Kontrak QA'])->assertStatus(200);

        $wsId = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/work-schedules', [
                'name' => 'Shift Siang',
                'start_time' => '13:00',
                'end_time' => '21:00',
                'is_default' => false,
            ])->assertStatus(201)->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/work-schedules/{$wsId}", ['name' => 'Shift Sore'])->assertStatus(200);

        $bonusId = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/bonuses', ['name' => 'Bonus Target QA', 'amount' => 300000])
            ->assertStatus(201)->json('data.id');
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/bonuses/{$bonusId}", ['name' => 'Bonus Target QA Edit', 'amount' => 350000])->assertStatus(200);

        // Employee CRUD (creating Keuangan staff via EmployeeController with work_schedule_id)
        $empCreate = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/employees', [
                'name' => 'Kasir Baru',
                'email' => 'kasir2@keuangankalebox.id',
                'password' => 'secret123',
                'role_id' => Role::where('name', 'keuangan')->first()->id,
                'position_id' => $posId,
                'employee_status_id' => $esId,
                'work_schedule_id' => $wsId,
                'daily_salary' => 140000,
                'phone' => '0812333444',
                'nik' => '1571010101990009',
            ])->assertStatus(201);
        $empId = $empCreate->json('data.id');
        $this->assertEquals(3500000, (float)$empCreate->json('data.basic_salary'));

        $this->withHeaders($this->authHeaders('owner'))->getJson("/api/employees/{$empId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->putJson("/api/employees/{$empId}", [
            'name' => 'Kasir Baru Updated',
            'phone' => '0812333444',
            'position_id' => $posId,
            'employee_status_id' => $esId,
            'daily_salary' => 150000,
        ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/employees/{$empId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/bonuses/{$bonusId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/work-schedules/{$wsId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/employee-statuses/{$esId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/positions/{$posId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))->deleteJson("/api/divisions/{$divId}")->assertStatus(200);

        // 10. Careers CRUD + Public Apply + Application Status Update
        $carCreate = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/internal/careers', [
                'title' => 'Desainer Grafis Junior',
                'department' => 'Desain',
                'location' => 'Jambi',
                'employment_type' => 'Full-time',
                'description' => 'Membuat desain kemasan.',
                'requirements' => 'Menguasai CorelDRAW & Illustrator.',
                'is_active' => true,
            ])->assertStatus(201);
        $carId = $carCreate->json('data.id');

        $this->getJson('/api/careers')->assertStatus(200);
        $this->getJson("/api/careers/{$carId}")->assertStatus(200);

        $applyRes = $this->post("/api/careers/{$carId}/apply", [
            'applicant_name' => 'Pelamar Uji',
            'email' => 'pelamar@gmail.com',
            'phone' => '081200011122',
            'cover_letter' => 'Saya berminat melamar.',
            'cv_file' => UploadedFile::fake()->create('cv_pelamar.pdf', 100, 'application/pdf'),
        ])->assertStatus(201);
        $appId = $applyRes->json('data.id');

        $this->withHeaders($this->authHeaders('owner'))->getJson('/api/internal/job-applications')->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))
            ->putJson("/api/internal/job-applications/{$appId}/status", ['status' => 'reviewed'])
            ->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))
            ->putJson("/api/internal/careers/{$carId}", [
                'title' => 'Desainer Grafis Senior',
                'department' => 'Desain',
                'location' => 'Jambi',
                'employment_type' => 'Full-time',
                'description' => 'Membuat desain kemasan lanjutan.',
                'requirements' => 'Berpengalaman 2 tahun.',
                'is_active' => false,
            ])
            ->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))
            ->deleteJson("/api/internal/careers/{$carId}")->assertStatus(200);

        // 11. Settings & Audit Logs & Notifications
        $this->withHeaders($this->authHeaders('owner'))
            ->putJson('/api/settings', ['company_name' => 'Kalebox Packaging Pro'])
            ->assertStatus(200);
        $this->getJson('/api/settings')->assertStatus(200);

        $auditRes = $this->withHeaders($this->authHeaders('owner'))->getJson('/api/audit-logs');
        $auditRes->assertStatus(200);
        $this->assertNotEmpty($auditRes->json('data.data.0.description'));
    }

    /**
     * TEST 4: Attendance (Geofence + CheckIn/Out + Manual CRUD + Daily PDF), Leaves, Overtimes, Payroll & Payslip PDF, Finance CRUD
     */
    public function test_04_attendance_leaves_overtime_payroll_and_finance_workflows(): void
    {
        $this->bootstrapAllRoleAccounts();

        $officeLat = (float) Setting::get('office_lat', Attendance::OFFICE_LAT);
        $officeLng = (float) Setting::get('office_lng', Attendance::OFFICE_LNG);

        // 1. Attendance Geofence Rejection (far away coordinates)
        $this->withHeaders($this->authHeaders('design'))
            ->postJson('/api/attendance/check-in', [
                'latitude' => -6.200000,
                'longitude' => 106.816666,
                'photo' => $this->fakePngBase64(),
            ])->assertStatus(422);

        // 2. Attendance Check-In & Check-Out within radius
        $this->withHeaders($this->authHeaders('design'))
            ->postJson('/api/attendance/check-in', [
                'latitude' => $officeLat,
                'longitude' => $officeLng,
                'photo' => $this->fakePngBase64(),
            ])->assertStatus(200)->assertJsonPath('success', true);

        $this->withHeaders($this->authHeaders('design'))
            ->getJson('/api/attendance/today')
            ->assertStatus(200)
            ->assertJsonPath('data.has_checked_in', true);

        // Set employee end_time earlier than now so check-out doesn't mark early leave, OR verify check-out succeeds
        $this->withHeaders($this->authHeaders('design'))
            ->postJson('/api/attendance/check-out', [
                'latitude' => $officeLat,
                'longitude' => $officeLng,
                'photo' => $this->fakePngBase64(),
            ])->assertStatus(200)->assertJsonPath('success', true);

        $this->withHeaders($this->authHeaders('design'))
            ->getJson('/api/attendance/history')
            ->assertStatus(200);

        // 3. Manual Attendance CRUD (by Manager) & Daily PDF
        $staffEmpId = $this->users['staff']->employee->id;
        $manualAtt = $this->withHeaders($this->authHeaders('manager'))
            ->postJson('/api/attendance/manual', [
                'employee_id' => $staffEmpId,
                'date' => now()->subDay()->toDateString(),
                'status' => 'Masuk',
                'check_in_time' => '08:00',
                'check_out_time' => '17:00',
                'notes' => 'Input manual test',
            ])->assertStatus(200);
        $attId = $manualAtt->json('data.id');

        $this->withHeaders($this->authHeaders('manager'))
            ->putJson("/api/attendance/{$attId}", [
                'status' => 'Masuk',
                'notes' => 'Diedit oleh Manager',
            ])->assertStatus(200);

        $pdfAtt = $this->withHeaders($this->authHeaders('manager'))
            ->get('/api/attendance/daily-pdf?date=' . now()->toDateString());
        $pdfAtt->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $pdfAtt->headers->get('content-type'));

        // Keep one attendance record for payroll, test delete on another date
        $attDelRes = $this->withHeaders($this->authHeaders('manager'))
            ->postJson('/api/attendance/manual', [
                'employee_id' => $staffEmpId,
                'date' => now()->subDays(2)->toDateString(),
                'status' => 'Izin',
            ])->assertStatus(200);
        $this->withHeaders($this->authHeaders('manager'))
            ->deleteJson('/api/attendance/' . $attDelRes->json('data.id'))
            ->assertStatus(200);

        // 4. Leave Request Workflow (Submit -> Approve -> Delete restriction)
        $leave1 = $this->withHeaders($this->authHeaders('staff'))
            ->postJson('/api/leaves', [
                'type' => 'Sakit',
                'start_date' => now()->addDays(2)->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'reason' => 'Demam tinggi',
            ])->assertStatus(201);
        $leave1Id = $leave1->json('data.id');

        $leave2 = $this->withHeaders($this->authHeaders('staff'))
            ->postJson('/api/leaves', [
                'type' => 'Izin',
                'start_date' => now()->addDays(5)->toDateString(),
                'end_date' => now()->addDays(5)->toDateString(),
                'reason' => 'Urusan keluarga (akan dibatalkan)',
            ])->assertStatus(201);
        $leave2Id = $leave2->json('data.id');

        // Employee can cancel own pending leave
        $this->withHeaders($this->authHeaders('staff'))
            ->deleteJson("/api/leaves/{$leave2Id}")->assertStatus(200);

        // Manager approves leave1
        $this->withHeaders($this->authHeaders('manager'))
            ->putJson("/api/leaves/{$leave1Id}/status", ['status' => 'disetujui'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'disetujui');

        // Employee cannot delete already approved leave (422)
        $this->withHeaders($this->authHeaders('staff'))
            ->deleteJson("/api/leaves/{$leave1Id}")->assertStatus(422);

        // 5. Overtime Workflow: 1 Approved (2 hours @ 20000 = 40000), 1 Rejected (3 hours @ 20000 = 60000)
        $otDate = now()->startOfMonth()->addDay()->toDateString();
        $otApproved = $this->withHeaders($this->authHeaders('staff'))
            ->postJson('/api/overtimes', [
                'date' => $otDate,
                'start_time' => '17:00',
                'end_time' => '19:00',
                'rate_per_hour' => 20000,
                'notes' => 'Lembur Cetak Urgent',
            ])->assertStatus(201);
        $ot1Id = $otApproved->json('data.id');

        $otRejected = $this->withHeaders($this->authHeaders('staff'))
            ->postJson('/api/overtimes', [
                'date' => now()->startOfMonth()->addDays(2)->toDateString(),
                'start_time' => '17:00',
                'end_time' => '20:00',
                'rate_per_hour' => 20000,
                'notes' => 'Lembur Tidak Valid',
            ])->assertStatus(201);
        $ot2Id = $otRejected->json('data.id');

        $this->withHeaders($this->authHeaders('manager'))
            ->putJson("/api/overtimes/{$ot1Id}/status", ['status' => 'disetujui'])->assertStatus(200);
        $this->withHeaders($this->authHeaders('manager'))
            ->putJson("/api/overtimes/{$ot2Id}/status", ['status' => 'ditolak'])->assertStatus(200);

        // Test overtime delete on a 3rd pending overtime
        $otPending = $this->withHeaders($this->authHeaders('staff'))
            ->postJson('/api/overtimes', [
                'date' => now()->startOfMonth()->addDays(3)->toDateString(),
                'start_time' => '17:00',
                'end_time' => '18:00',
            ])->assertStatus(201);
        $this->withHeaders($this->authHeaders('staff'))
            ->deleteJson('/api/overtimes/' . $otPending->json('data.id'))->assertStatus(200);

        // 6. Payroll Generate + Verify ONLY Approved Overtime Included + Bonus + Status + Payslip PDF (by Keuangan!)
        $month = (int) now()->format('n');
        $year = (int) now()->format('Y');

        $genRes = $this->withHeaders($this->authHeaders('keuangan'))
            ->postJson('/api/payrolls/generate', [
                'period_month' => $month,
                'period_year' => $year,
            ])->assertStatus(200);

        $staffPayroll = Payroll::where('employee_id', $staffEmpId)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->firstOrFail();

        // CRITICAL ASSERTION: Only approved overtime (40000, 2 hours) should be included, NOT the rejected 60000!
        $this->assertEquals(40000.0, (float) $staffPayroll->overtime_total);
        $this->assertEquals(2.0, (float) $staffPayroll->overtime_hours);

        // Add bonus to payroll
        $bonus = Bonus::first();
        $this->withHeaders($this->authHeaders('keuangan'))
            ->postJson("/api/payrolls/{$staffPayroll->id}/bonus", [
                'bonus_id' => $bonus->id,
                'amount' => 150000,
            ])->assertStatus(200);

        // Update status Draft -> Final -> Dibayar
        $this->withHeaders($this->authHeaders('keuangan'))
            ->putJson("/api/payrolls/{$staffPayroll->id}/status", ['status' => 'Final'])
            ->assertStatus(200);
        $this->withHeaders($this->authHeaders('keuangan'))
            ->putJson("/api/payrolls/{$staffPayroll->id}/status", ['status' => 'Dibayar'])
            ->assertStatus(200);

        // Payslip PDF
        $slipRes = $this->withHeaders($this->authHeaders('keuangan'))
            ->get("/api/payrolls/{$staffPayroll->id}/slip-pdf");
        $slipRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $slipRes->headers->get('content-type'));

        // 7. Finance CRUD (Create, Edit via POST+_method=PUT, Summary, Delete by Owner)
        $trxCreate = $this->withHeaders($this->authHeaders('keuangan'))
            ->post('/api/finance', [
                'type' => 'expense',
                'category' => 'Bahan Baku',
                'amount' => 250000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Beli Kertas Kraft 500 lbr',
                'proof_file' => UploadedFile::fake()->image('struk.jpg'),
            ])->assertStatus(201);
        $trxId = $trxCreate->json('data.id');

        $editTrxRes = $this->withHeaders($this->authHeaders('keuangan'))
            ->post("/api/finance/{$trxId}", [
                '_method' => 'PUT',
                'type' => 'expense',
                'category' => 'Bahan Baku',
                'amount' => 275000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Beli Kertas Kraft 550 lbr (Edited)',
            ])->assertStatus(200);
        $this->assertEquals(275000.0, (float) $editTrxRes->json('data.amount'));

        $summaryRes = $this->withHeaders($this->authHeaders('keuangan'))
            ->getJson('/api/finance/summary')
            ->assertStatus(200);
        $this->assertGreaterThanOrEqual(275000, (float) $summaryRes->json('data.total_expense'));

        $this->withHeaders($this->authHeaders('owner'))
            ->deleteJson("/api/finance/{$trxId}")->assertStatus(200);
    }

    /**
     * TEST 5: Complete End-to-End Order Lifecycle (Public + Member + DP/Lunas Finance Delta + Design Revision + Print + Ready + PDFs + Edit/Delete)
     */
    public function test_05_full_order_lifecycle_and_pdfs(): void
    {
        $this->bootstrapAllRoleAccounts();

        $product = Product::firstOrFail();
        $finishing = Finishing::first();
        $cutting = Cutting::first();
        $vendor = Vendor::firstOrFail();

        // 1. Member Checkout (verify min_order rejection, then valid order with automatic 5% member discount!)
        if ($product->min_order > 1) {
            $this->withHeaders($this->authHeaders('member1'))
                ->postJson('/api/orders', [
                    'customer_name' => 'Member1 Pelanggan',
                    'customer_phone' => '08198765432',
                    'product_id' => $product->id,
                    'quantity' => $product->min_order - 1,
                ])->assertStatus(422);
        }

        $orderQty = max(100, (int) $product->min_order);
        $memberOrderRes = $this->withHeaders($this->authHeaders('member1'))
            ->postJson('/api/orders', [
                'customer_name' => 'Member1 Pelanggan',
                'customer_phone' => '08198765432',
                'customer_email' => 'member1@gmail.com',
                'customer_address' => 'Jl. Sudirman Jambi',
                'product_id' => $product->id,
                'finishing_id' => $finishing?->id,
                'cutting_id' => $cutting?->id,
                'quantity' => $orderQty,
                'design_notes' => 'Logo di tengah tutup box',
                'member_id' => $this->users['member1']->member->id,
            ]);
        $memberOrderRes->assertStatus(201);
        $orderId = $memberOrderRes->json('data.order.id');
        $trackingToken = $memberOrderRes->json('data.tracking_token');
        $totalPrice = (float) $memberOrderRes->json('data.order.total_price');
        $this->assertGreaterThan(0, (float) $memberOrderRes->json('data.order.discount_amount'));
        $this->assertEquals('Logo di tengah tutup box', $memberOrderRes->json('data.order.notes'));

        // Member1 sees own order in /api/member/orders
        $this->withHeaders($this->authHeaders('member1'))
            ->getJson('/api/member/orders')
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.id', $orderId);

        // Invoice PDF authorization: Member1 allowed, Member2 forbidden (403)
        $inv1 = $this->withHeaders($this->authHeaders('member1'))->get("/api/orders/{$orderId}/invoice-pdf");
        $inv1->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $inv1->headers->get('content-type'));

        $this->withHeaders($this->authHeaders('member2'))
            ->get("/api/orders/{$orderId}/invoice-pdf")
            ->assertStatus(403);

        // 2. Public Track & Upload Payment Proof
        $this->getJson("/api/orders/track/{$trackingToken}")->assertStatus(200);

        $this->post("/api/orders/track/{$trackingToken}/payment", [
            'payment_proof' => UploadedFile::fake()->image('bukti_transfer.jpg', 300, 300),
            'paid_amount' => round($totalPrice * 0.5, 2),
        ])->assertStatus(200);

        // 3. Payment Verification DP 50% then Lunas (Check NO double-counting in FinanceTransaction!)
        $dpAmount = round($totalPrice * 0.5, 2);

        // Design cannot verify payment (403)
        $this->withHeaders($this->authHeaders('design'))
            ->putJson("/api/orders/{$orderId}/verify-payment", ['payment_status' => 'DP 50%', 'paid_amount' => $dpAmount])
            ->assertStatus(403);

        // Keuangan verifies DP 50%
        $this->withHeaders($this->authHeaders('keuangan'))
            ->putJson("/api/orders/{$orderId}/verify-payment", [
                'payment_status' => 'DP 50%',
                'paid_amount' => $dpAmount,
            ])->assertStatus(200);

        // Keuangan upgrades to Lunas
        $this->withHeaders($this->authHeaders('keuangan'))
            ->putJson("/api/orders/{$orderId}/verify-payment", [
                'payment_status' => 'Lunas',
                'paid_amount' => $totalPrice,
            ])->assertStatus(200);

        // Verify FinanceTransaction sum for this order equals EXACTLY totalPrice (no double counting!)
        $recordedSum = (float) FinanceTransaction::where('order_id', $orderId)
            ->where('type', 'income')
            ->sum('amount');
        $this->assertEquals(round($totalPrice, 2), round($recordedSum, 2));

        // 4. Admin assigns Designer + Staff + Deadline & Toggles Priority
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/assign", [
                'designer_id' => $this->users['design']->id,
                'staff_id' => $this->users['staff']->id,
                'deadline' => now()->addDays(5)->toDateString(),
            ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/priority")
            ->assertStatus(200)
            ->assertJsonPath('data.is_high_priority', true);

        // 5. Designer starts work & submits Design V1
        $this->withHeaders($this->authHeaders('design'))
            ->putJson("/api/orders/{$orderId}/start-work")
            ->assertStatus(200);

        $this->withHeaders($this->authHeaders('design'))
            ->post("/api/orders/{$orderId}/submit-design", [
                'preview_image' => UploadedFile::fake()->image('desain_v1.png', 500, 500),
                'source_file' => UploadedFile::fake()->create('master_v1.pdf', 100, 'application/pdf'),
                'notes' => 'Draft pertama',
            ])->assertStatus(200);

        // 6. Admin sends Design V1 to Client -> Client requests revision ("Belum Pas")
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/send-to-client")
            ->assertStatus(200);

        $this->postJson("/api/orders/track/{$trackingToken}/review-design", [
            'decision' => 'revision',
            'revision_notes' => 'Perbesar logo 20% dan warna lebih cerah',
        ])->assertStatus(200);

        // CRITICAL: Verify Admin Dashboard immediately shows this client revision in my_assigned_tasks!
        $adminDash = $this->withHeaders($this->authHeaders('admin'))
            ->getJson('/api/dashboard')
            ->assertStatus(200);
        $adminTasks = collect($adminDash->json('data.my_assigned_tasks', []));
        $revTask = $adminTasks->firstWhere('task_type', 'order_revision_forward');
        $this->assertNotNull($revTask, 'Admin dashboard must display order_revision_forward task after client requests revision');
        $this->assertStringContainsString('Perbesar logo 20% dan warna lebih cerah', $revTask['description']);

        // 7. Admin forwards revision -> Designer submits V2 -> Admin sends to Client -> Client approves!
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/forward-revision", [
                'admin_notes' => 'Sesuai catatan klien ya',
            ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('design'))
            ->post("/api/orders/{$orderId}/submit-design", [
                'preview_image' => UploadedFile::fake()->image('desain_v2.png', 500, 500),
                'notes' => 'Sudah diperbesar',
            ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/send-to-client")
            ->assertStatus(200);

        $this->postJson("/api/orders/track/{$trackingToken}/review-design", [
            'decision' => 'approved',
        ])->assertStatus(200);

        // 8. Admin sends to Print (Vendor) -> SPK PDF -> Staff marks Ready
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$orderId}/send-to-print", [
                'vendor_id' => $vendor->id,
                'print_notes' => 'Cetak 2 sisi warna CMYK tajam',
            ])->assertStatus(200);

        $spkRes = $this->withHeaders($this->authHeaders('admin'))
            ->get("/api/orders/{$orderId}/spk-pdf");
        $spkRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $spkRes->headers->get('content-type'));

        $this->withHeaders($this->authHeaders('staff'))
            ->putJson("/api/orders/{$orderId}/mark-ready")
            ->assertStatus(200);

        // 9. Internal Order Create, Edit & Delete
        $intOrderRes = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/orders/internal', [
                'customer_name' => 'Walk-in Client',
                'customer_phone' => '0812555666',
                'product_id' => $product->id,
                'quantity' => $orderQty,
                'notes' => 'Order langsung di toko',
            ])->assertStatus(201);
        $intOrderId = $intOrderRes->json('data.order.id');

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/orders/{$intOrderId}", [
                'customer_name' => 'Walk-in Client Edited',
                'notes' => 'Catatan diperbarui',
            ])->assertStatus(200)
            ->assertJsonPath('data.customer_name', 'Walk-in Client Edited');

        // Design cannot delete order (403)
        $this->withHeaders($this->authHeaders('design'))
            ->deleteJson("/api/orders/{$intOrderId}")->assertStatus(403);

        // Admin deletes internal order
        $this->withHeaders($this->authHeaders('admin'))
            ->deleteJson("/api/orders/{$intOrderId}")->assertStatus(200);
    }

    /**
     * TEST 6: Complete 10-Step Content Workflow + Promotion Platform CRUD
     */
    public function test_06_full_content_workflow_and_promotion_platforms(): void
    {
        $this->bootstrapAllRoleAccounts();

        // 1. Promotion Platform CRUD (by Owner)
        $platCreate = $this->withHeaders($this->authHeaders('owner'))
            ->postJson('/api/promotion-platforms', [
                'name' => 'YouTube Shorts',
                'description' => 'Video pendek promosi kemasan',
                'is_active' => true,
            ])->assertStatus(201);
        $platId = $platCreate->json('data.id');

        $this->withHeaders($this->authHeaders('owner'))
            ->getJson("/api/promotion-platforms/{$platId}")->assertStatus(200);
        $this->withHeaders($this->authHeaders('owner'))
            ->putJson("/api/promotion-platforms/{$platId}", ['name' => 'YouTube Shorts Pro'])
            ->assertStatus(200);

        // 2. Step 1: Create Content Idea (by Staff/Admin)
        $contentRes = $this->withHeaders($this->authHeaders('admin'))
            ->postJson('/api/contents', [
                'title' => 'Video Unboxing Box Kue Lebaran',
                'platform_id' => $platId,
                'content_type' => 'reels',
                'brief' => 'Menampilkan kekuatan kardus foodgrade.',
            ])->assertStatus(201);
        $contentId = $contentRes->json('data.id');

        // Step 2: Queue & Assign Team (Admin)
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/queue", [
                'designer_user_id' => $this->users['design']->id,
                'pic_user_id' => $this->users['design']->id,
                'production_user_id' => $this->users['staff']->id,
                'uploader_user_id' => $this->users['admin']->id,
                'deadline' => now()->addDays(4)->toDateString(),
            ])->assertStatus(200);

        // Designer can see assigned content in index
        $this->withHeaders($this->authHeaders('design'))
            ->getJson('/api/contents')
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.id', $contentId);

        // Step 3: Designer starts work
        $this->withHeaders($this->authHeaders('design'))
            ->putJson("/api/contents/{$contentId}/start-work")
            ->assertStatus(200);

        // Step 4: Designer submits draft link
        $this->withHeaders($this->authHeaders('design'))
            ->putJson("/api/contents/{$contentId}/submit-work", [
                'result_link' => 'https://drive.google.com/file/d/draft-v1',
            ])->assertStatus(200);

        // Step 5: Admin Review -> Revisi -> Designer re-submits -> Admin Oke
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/admin-review", [
                'decision' => 'revisi',
                'notes' => 'Tambahkan teks promo diskon 10%',
            ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('design'))
            ->putJson("/api/contents/{$contentId}/submit-work", [
                'result_link' => 'https://drive.google.com/file/d/draft-v2',
            ])->assertStatus(200);

        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/admin-review", [
                'decision' => 'oke',
                'notes' => 'Sudah oke',
            ])->assertStatus(200);

        // Step 6: Submit to Manager
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/submit-to-manager")
            ->assertStatus(200);

        // Admin cannot do Manager Review (403!)
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/manager-review", ['decision' => 'oke'])
            ->assertStatus(403);

        // Step 7: Manager Review -> ACC
        $this->withHeaders($this->authHeaders('manager'))
            ->putJson("/api/contents/{$contentId}/manager-review", [
                'decision' => 'oke',
                'notes' => 'Bagus, siap tayang',
            ])->assertStatus(200);

        // Step 8: Ready to Publish
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/ready-to-publish", [
                'caption' => 'Kemasan keren dari Kalebox!',
                'scheduled_at' => now()->addHour()->toDateTimeString(),
            ])->assertStatus(200);

        // Step 9: Mark Published
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/mark-published", [
                'publish_link' => 'https://youtube.com/shorts/kalebox123',
            ])->assertStatus(200);

        // Priority toggle, Edit, Delete (Design forbidden to delete, Admin allowed)
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}/priority")->assertStatus(200);
        $this->withHeaders($this->authHeaders('admin'))
            ->putJson("/api/contents/{$contentId}", ['title' => 'Video Unboxing Updated'])
            ->assertStatus(200);
        $this->withHeaders($this->authHeaders('design'))
            ->deleteJson("/api/contents/{$contentId}")->assertStatus(403);
        $this->withHeaders($this->authHeaders('admin'))
            ->deleteJson("/api/contents/{$contentId}")->assertStatus(200);

        // Delete test platform
        $this->withHeaders($this->authHeaders('owner'))
            ->deleteJson("/api/promotion-platforms/{$platId}")->assertStatus(200);

        // Notifications: check list, markAsRead, markAllAsRead
        $notifs = $this->withHeaders($this->authHeaders('manager'))
            ->getJson('/api/notifications')->assertStatus(200);
        if (!empty($notifs->json('data.0.id'))) {
            $nId = $notifs->json('data.0.id');
            $this->withHeaders($this->authHeaders('manager'))
                ->putJson("/api/notifications/{$nId}/read")->assertStatus(200);
        }
        $this->withHeaders($this->authHeaders('manager'))
            ->putJson('/api/notifications/read-all')->assertStatus(200);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeStatus;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\ImageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class EmployeeController extends Controller
{
    protected ImageService $imageService;

    public function __construct(ImageService $imageService)
    {
        $this->imageService = $imageService;
    }

    public function index(Request $request)
    {
        $query = Employee::with(['user.role', 'position.division', 'employeeStatus']);

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->search . '%')
                  ->orWhere('nik', 'like', '%' . $request->search . '%')
                  ->orWhere('employee_id_number', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('position_id')) {
            $query->where('position_id', $request->position_id);
        }

        $employees = $query->orderBy('name')->paginate($request->get('per_page', 100));

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $employees,
        ]);
    }

    public function all()
    {
        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => Employee::with(['user.role', 'position.division'])->orderBy('name')->get(),
        ]);
    }

    public function show($id)
    {
        $employee = $id instanceof Employee ? $id : Employee::findOrFail($id);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $employee->load([
                'user.role',
                'position.division',
                'employeeStatus',
                'attendances' => fn($q) => $q->orderBy('date', 'desc')->limit(30),
                'leaveRequests' => fn($q) => $q->orderBy('created_at', 'desc')->limit(10),
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email|unique:users,email',
            'position_id' => 'required|exists:positions,id',
        ]);

        // Default email jika tidak diisi
        $email = $request->email;
        if (empty($email)) {
            $cleanName = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $request->name));
            $email = ($cleanName ?: 'karyawan') . rand(100, 999) . '@kalebox.id';
        }

        // Tentukan Role ID otomatis jika tidak diisi
        $roleId = $request->role_id;
        if (empty($roleId) && $request->filled('role_name')) {
            $roleId = Role::where('name', strtolower($request->role_name))->value('id');
        }
        if (empty($roleId)) {
            $pos = Position::with('division')->find($request->position_id);
            $posName = strtolower(($pos?->name ?? '') . ' ' . ($pos?->division?->name ?? ''));
            if (str_contains($posName, 'keuangan') || str_contains($posName, 'finance') || str_contains($posName, 'akuntan')) {
                $roleId = Role::where('name', 'keuangan')->value('id') ?? 7;
            } elseif (str_contains($posName, 'desain') || str_contains($posName, 'design') || str_contains($posName, 'grafis')) {
                $roleId = Role::where('name', 'design')->value('id') ?? 4;
            } elseif (str_contains($posName, 'manager') || str_contains($posName, 'manajer')) {
                $roleId = Role::where('name', 'manager')->value('id') ?? 2;
            } elseif (str_contains($posName, 'admin')) {
                $roleId = Role::where('name', 'admin')->value('id') ?? 3;
            } else {
                $roleId = Role::where('name', 'staff')->value('id') ?? 5;
            }
        }

        // Hitung gaji harian dari gaji pokok bulanan (standar 25 hari kerja)
        $dailySalary = $request->daily_salary;
        if (empty($dailySalary) && $request->filled('basic_salary')) {
            $dailySalary = round(floatval($request->basic_salary) / 25, 2);
        }
        if (empty($dailySalary)) {
            $dailySalary = 120000; // Rp 3.000.000 / 25
        }

        // NIK KTP (jika tidak diisi buat 16 digit default)
        $nik = $request->nik;
        if (empty($nik) || strlen($nik) !== 16) {
            $nik = '1571' . date('ymd') . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        }

        $photoPath = null;
        if ($request->hasFile('profile_photo')) {
            $photoPath = $this->imageService->convertToWebp($request->file('profile_photo'), 'employees', 800, 88);
        }

        $password = $request->filled('password') ? $request->password : 'kalebox123';

        $user = User::create([
            'name' => $request->name,
            'email' => $email,
            'password' => Hash::make($password),
            'role_id' => $roleId,
            'phone' => $request->phone,
            'avatar' => $photoPath,
            'is_active' => true,
        ]);

        $hireDate = $request->get('hire_date', now()->toDateString());
        $years = Carbon::parse($hireDate)->diffInYears(now());
        $employeeIdNumber = '-';
        if ($years >= 1) {
            $yearStr = Carbon::parse($hireDate)->format('Y');
            $employeeIdNumber = "NIK-{$yearStr}-" . str_pad($user->id, 4, '0', STR_PAD_LEFT);
        }

        $defaultStatusId = EmployeeStatus::value('id') ?? 1;
        $startTime = $request->get('start_time', '08:00:00');
        $endTime = $request->get('end_time', '17:00:00');
        if ($request->filled('work_schedule_id')) {
            $ws = WorkSchedule::find($request->work_schedule_id);
            if ($ws) {
                $startTime = $ws->start_time;
                $endTime = $ws->end_time;
            }
        }

        $employee = Employee::create([
            'user_id' => $user->id,
            'employee_id_number' => $employeeIdNumber,
            'nik' => $nik,
            'name' => $request->name,
            'address' => $request->get('address', 'Kota Jambi'),
            'domicile' => $request->get('domicile', 'Kota Jambi'),
            'position_id' => $request->position_id,
            'employee_status_id' => $request->get('employee_status_id') ?: $defaultStatusId,
            'hire_date' => $hireDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'daily_salary' => $dailySalary,
            'profile_photo' => $photoPath,
            'emergency_contact' => $request->emergency_contact,
        ]);

        AuditLog::log('create_employee', 'employees', $employee->id, null, $employee->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Data karyawan berhasil ditambahkan.',
            'data' => $employee->load(['user.role', 'position.division', 'employeeStatus']),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $employee = $id instanceof Employee ? $id : Employee::findOrFail($id);

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'nullable|email|unique:users,email,' . ($employee->user_id ?? 'NULL'),
            'position_id' => 'required|exists:positions,id',
        ]);

        $old = $employee->toArray();

        $photoPath = $employee->profile_photo;
        if ($request->hasFile('profile_photo')) {
            $this->imageService->deleteImage($employee->profile_photo);
            $photoPath = $this->imageService->convertToWebp($request->file('profile_photo'), 'employees', 800, 88);
        }

        // Cek update NIKaryawan jika masa kerja sudah 1 tahun
        $employee->checkAndAssignEmployeeIdNumber();

        $dailySalary = $employee->daily_salary;
        if ($request->filled('basic_salary')) {
            $dailySalary = round(floatval($request->basic_salary) / 25, 2);
        } elseif ($request->filled('daily_salary')) {
            $dailySalary = $request->daily_salary;
        }

        $startTime = $request->get('start_time', $employee->start_time);
        $endTime = $request->get('end_time', $employee->end_time);
        if ($request->filled('work_schedule_id')) {
            $ws = WorkSchedule::find($request->work_schedule_id);
            if ($ws) {
                $startTime = $ws->start_time;
                $endTime = $ws->end_time;
            }
        }

        $employee->update([
            'name' => $request->name,
            'nik' => $request->get('nik', $employee->nik),
            'address' => $request->get('address', $employee->address),
            'domicile' => $request->get('domicile', $employee->domicile),
            'position_id' => $request->position_id,
            'employee_status_id' => $request->get('employee_status_id', $employee->employee_status_id),
            'hire_date' => $request->get('hire_date', $employee->hire_date),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'daily_salary' => $dailySalary,
            'profile_photo' => $photoPath,
            'emergency_contact' => $request->get('emergency_contact', $employee->emergency_contact),
        ]);

        $user = $employee->user;
        if ($user) {
            $userUpdate = [
                'name' => $request->name,
                'phone' => $request->phone,
            ];
            if ($request->filled('email') && $request->email !== $user->email) {
                $userUpdate['email'] = $request->email;
            }
            if ($request->filled('password')) {
                $userUpdate['password'] = Hash::make($request->password);
            }
            if ($request->filled('role_id')) {
                $userUpdate['role_id'] = $request->role_id;
            } elseif ($request->filled('role_name')) {
                $resolvedRoleId = Role::where('name', strtolower($request->role_name))->value('id');
                if ($resolvedRoleId) {
                    $userUpdate['role_id'] = $resolvedRoleId;
                }
            }
            if ($photoPath) {
                $userUpdate['avatar'] = $photoPath;
            }
            $user->update($userUpdate);
        }

        AuditLog::log('update_employee', 'employees', $employee->id, $old, $employee->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Data karyawan berhasil diperbarui.',
            'data' => $employee->load(['user.role', 'position.division', 'employeeStatus']),
        ]);
    }

    public function destroy($id)
    {
        $employee = $id instanceof Employee ? $id : Employee::findOrFail($id);

        $employee->user?->delete();
        $employee->delete();
        AuditLog::log('delete_employee', 'employees', $employee->id);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Data karyawan berhasil dihapus.',
        ]);
    }
}

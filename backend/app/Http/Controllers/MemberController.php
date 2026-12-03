<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Order;
use Illuminate\Http\Request;

class MemberController extends Controller
{
    public function index(Request $request)
    {
        $query = Member::with('user');

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('member_no', 'like', "%{$s}%")
                  ->orWhere('phone', 'like', "%{$s}%")
                  ->orWhere('email', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $query->orderBy('created_at', 'desc')->paginate($request->get('per_page', 20)),
        ]);
    }

    /**
     * Member Portal: Daftar Pesanan Milik Member yang Sedang Login
     */
    public function orders(Request $request)
    {
        $user = $request->user();
        $member = $user->member;

        $query = Order::with(['product.material', 'category', 'finishing', 'cutting', 'designs', 'revisions']);

        if ($member) {
            $query->where(function ($q) use ($member, $user) {
                $q->where('member_id', $member->id)
                  ->orWhere('customer_email', $user->email);
            });
        } else {
            $query->where('customer_email', $user->email);
        }

        $orders = $query->orderBy('created_at', 'desc')->paginate($request->get('per_page', 20));

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    /**
     * Member Portal: Profil Member Aktif
     */
    public function profile(Request $request)
    {
        $user = $request->user()->load(['role', 'member']);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'user' => $user,
                'member' => $user->member,
            ],
        ]);
    }

    /**
     * Member Portal: Perbarui Profil Member Aktif
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'address' => 'nullable|string',
        ]);

        $user->update([
            'name' => trim($request->name),
            'phone' => trim($request->phone),
        ]);

        $member = $user->member;
        if ($member) {
            $member->update([
                'name' => trim($request->name),
                'phone' => trim($request->phone),
                'address' => $request->address ?? $member->address,
            ]);
        } else {
            $member = Member::create([
                'member_no' => Member::generateMemberNo(),
                'user_id' => $user->id,
                'name' => trim($request->name),
                'email' => $user->email,
                'phone' => trim($request->phone),
                'address' => $request->address,
                'discount_percent' => 5.00,
            ]);
        }

        AuditLog::log('update_member_profile', 'members', $member->id);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Profil member berhasil diperbarui.',
            'data' => $user->fresh(['role', 'member']),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'required|email|max:255',
            'address' => 'nullable|string',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        $member = Member::create([
            'member_no' => Member::generateMemberNo(),
            'name' => $request->name,
            'phone' => $request->phone,
            'email' => $request->email,
            'address' => $request->address,
            'discount_percent' => $request->get('discount_percent', 5.00),
        ]);

        AuditLog::log('create_member', 'members', $member->id, null, $member->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Member baru berhasil didaftarkan.',
            'data' => $member,
        ], 201);
    }

    public function update(Request $request, $member)
    {
        $member = $member instanceof Member ? $member : Member::findOrFail($member);

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'email' => 'required|email|max:255',
            'address' => 'nullable|string',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
        ]);

        $old = $member->toArray();
        $member->update($request->only(['name', 'phone', 'email', 'address', 'discount_percent']));

        if ($member->user) {
            $member->user->update([
                'name' => $request->name,
                'phone' => $request->phone,
            ]);
        }

        AuditLog::log('update_member', 'members', $member->id, $old, $member->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Data member berhasil diperbarui.',
            'data' => $member->load('user'),
        ]);
    }

    public function destroy($member)
    {
        $member = $member instanceof Member ? $member : Member::findOrFail($member);
        $member->delete();
        AuditLog::log('delete_member', 'members', $member->id);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Data member berhasil dihapus.',
        ]);
    }
}

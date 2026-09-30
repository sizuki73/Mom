<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class UserController extends Controller
{
    /**
     * List all users for the admin management page.
     */
    public function index(): View
    {
        return view('admin.users', [
            'users' => User::orderBy('name')->get(),
        ]);
    }

    /**
     * Create a new user from explicitly validated fields.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();

        User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
        ]);

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil ditambahkan.');
    }

    /**
     * Update the role and/or password of the given user.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(
            [
                'role' => ['sometimes', 'in:admin,user'],
                'password' => ['sometimes', 'min:8'],
            ],
            [
                'role.in' => 'Peran tidak valid.',
                'password.min' => 'Kata sandi minimal 8 karakter.',
            ],
        );

        if (isset($data['role'])) {
            $user->role = $data['role'];
        }

        if (isset($data['password'])) {
            $user->password = $data['password'];
        }

        $user->save();

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil diperbarui.');
    }

    /**
     * Delete the given user, never the acting admin's own account.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 422, 'Tidak dapat menghapus akun sendiri');

        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil dihapus.');
    }
}

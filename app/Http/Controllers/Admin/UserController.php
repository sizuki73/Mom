<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use App\Services\UserFilePurger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
     * Create a new user from explicitly validated fields and send the
     * account activation email via SMTP2GO.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
        ]);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('admin.users.index')
                ->with('status', 'Pengguna ditambahkan, tetapi email aktivasi GAGAL terkirim. Periksa konfigurasi SMTP lalu buat ulang atau hubungi admin sistem.');
        }

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil ditambahkan. Email aktivasi telah dikirim ke '.$user->email.' — minta pengguna membukanya untuk mengaktifkan akun.');
    }

    /**
     * Update the given user (name, email, role, and/or optional password).
     * Kosongkan password = sandi lama dipertahankan.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(
            [
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'role' => ['sometimes', 'in:admin,user'],
                'password' => ['sometimes', 'nullable', 'string', 'min:8'],
            ],
            [
                'role.in' => 'Peran tidak valid.',
                'password.min' => 'Kata sandi minimal 8 karakter.',
                'email.unique' => 'Email sudah digunakan pengguna lain.',
            ],
        );

        if (isset($data['name'])) {
            $user->name = $data['name'];
        }

        if (isset($data['email'])) {
            $user->email = $data['email'];
        }

        if (isset($data['role'])) {
            $user->role = $data['role'];
        }

        if (! empty($data['password'] ?? null)) {
            $user->password = $data['password'];
        }

        $user->save();

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil diperbarui.');
    }

    /**
     * Delete the given user, never the acting admin's own account.
     *
     * Berkas milik pengguna (audio, PDF, artefak chunk) ikut dihapus;
     * cascade database saja tidak menghapus berkas di storage.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 422, 'Tidak dapat menghapus akun sendiri');

        $purged = app(UserFilePurger::class)->purgeForUser($user);

        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'Pengguna berhasil dihapus'.($purged > 0 ? ' beserta '.$purged.' berkas terkait.' : '.'));
    }
}

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Kelola Pengguna - Sekretariat Rapat</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,400;8..60,600;8..60,700&family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/mom.css') }}">
    <style>
        .admin-wrap {
            max-width: 880px;
            margin: 0 auto;
            padding: 28px 20px 60px;
        }
        .admin-head { margin-bottom: 18px; }
        .admin-head h2 {
            font-family: var(--font-display);
            font-size: 1.3rem;
            font-weight: 600;
            margin: 0 0 4px;
            color: var(--ink);
        }
        .admin-head .sub {
            font-size: 0.8rem;
            color: var(--ink-faint);
            margin: 0;
            line-height: 1.5;
        }
        .admin-card { padding: 22px; margin-bottom: 18px; }
        .admin-card h3 {
            font-family: var(--font-display);
            font-size: 1rem;
            font-weight: 600;
            margin: 0 0 14px;
            color: var(--ink);
        }
        .table-wrap { overflow-x: auto; }
        .user-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.85rem;
        }
        .user-table th {
            text-align: left;
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--ink-soft);
            padding: 8px 10px;
            border-bottom: 1px solid var(--line-strong);
        }
        .user-table td {
            padding: 10px;
            border-bottom: 1px solid var(--line);
            color: var(--ink);
            vertical-align: middle;
        }
        .user-table tr:last-child td { border-bottom: none; }
        .user-table .col-aksi { text-align: right; white-space: nowrap; }
        .you-badge {
            display: inline-block;
            font-size: 0.66rem;
            font-weight: 600;
            color: var(--green-deep);
            background: var(--green-wash);
            border: 1px solid var(--green);
            border-radius: var(--radius);
            padding: 1px 6px;
            margin-left: 6px;
            vertical-align: middle;
        }
        input[type=email], input[type=password], select {
            width: 100%;
            font-family: var(--font-body);
            font-size: 0.88rem;
            color: var(--ink);
            background: var(--paper);
            border: 1px solid var(--line-strong);
            border-radius: var(--radius);
            padding: 8px 10px;
        }
        input[type=email]:focus, input[type=password]:focus, select:focus {
            outline: 2px solid var(--green);
            outline-offset: 0;
            border-color: var(--green);
        }
        .notice-ok {
            background: var(--green-wash);
            color: var(--green-deep);
            border: 1px solid var(--green);
        }
        .btn-danger {
            background: transparent;
            border-color: var(--red);
            color: var(--red);
        }
        .btn-danger:hover:not(:disabled) { background: var(--red); color: #FBFAF6; }
        .edit-row td {
            background: var(--paper);
            border-bottom: 1px solid var(--line-strong);
            padding: 16px 14px;
        }
        .edit-row .btn { margin-top: 4px; }
        .col-aksi .btn { margin-left: 6px; }
        .col-aksi form { display: inline-block; }
        .col-aksi .hint { display: inline-block; }
        .back-link {
            display: inline-block;
            font-family: var(--font-body);
            font-size: 0.78rem;
            font-weight: 500;
            color: var(--green-deep);
            text-decoration: none;
            margin-left: 12px;
            vertical-align: middle;
        }
        .back-link:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="admin-wrap">
        <div class="admin-head">
            <h2>
                Kelola Pengguna
                <a class="back-link" href="{{ route('mom.index') }}">← Halaman Utama</a>
            </h2>
            <p class="sub">Tambah pengguna baru, ubah peran, atau hapus pengguna yang sudah tidak aktif.</p>
        </div>

        @if (session('status'))
            <div class="notice notice-ok">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="notice notice-error">
                <ul style="margin: 0; padding-left: 18px;">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="panel admin-card">
            <div class="table-wrap">
                <table class="user-table">
                    <thead>
                        <tr>
                            <th>Nama</th>
                            <th>Email</th>
                            <th>Peran</th>
                            <th class="col-aksi">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($users as $user)
                            <tr>
                                <td>
                                    {{ $user->name }}
                                    @if (auth()->user()->is($user))
                                        <span class="you-badge">Anda</span>
                                    @endif
                                </td>
                                <td>{{ $user->email }}</td>
                                <td>{{ $user->role === 'admin' ? 'Admin' : 'Pengguna' }}</td>
                                <td class="col-aksi">
                                    <button type="button" class="btn btn-sm" onclick="toggleEdit({{ $user->id }})">Edit</button>
                                    @if (auth()->user()->is($user))
                                        <span class="hint" style="margin-top: 0;">Tidak dapat menghapus akun sendiri</span>
                                    @else
                                        <form method="POST" action="{{ route('admin.users.destroy', $user) }}"
                                              onsubmit="return confirm({{ \Illuminate\Support\Js::from('Hapus pengguna '.$user->name.'?') }});"
                                              style="display:inline;">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-danger">Hapus</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                            <tr id="edit-{{ $user->id }}" class="edit-row" style="display: none;">
                                <td colspan="4">
                                    <form method="POST" action="{{ route('admin.users.update', $user) }}">
                                        @csrf
                                        @method('PATCH')
                                        <div class="field-row">
                                            <div class="field">
                                                <label for="edit-name-{{ $user->id }}">Nama</label>
                                                <input id="edit-name-{{ $user->id }}" type="text" name="name"
                                                       value="{{ old('name', $user->name) }}" required>
                                            </div>
                                            <div class="field">
                                                <label for="edit-email-{{ $user->id }}">Email</label>
                                                <input id="edit-email-{{ $user->id }}" type="email" name="email"
                                                       value="{{ old('email', $user->email) }}" autocomplete="off" required>
                                            </div>
                                        </div>
                                        <div class="field-row">
                                            <div class="field">
                                                <label for="edit-password-{{ $user->id }}">Kata Sandi (kosongkan jika tidak diganti)</label>
                                                <input id="edit-password-{{ $user->id }}" type="password" name="password"
                                                       autocomplete="new-password" minlength="8">
                                            </div>
                                            <div class="field">
                                                <label for="edit-role-{{ $user->id }}">Peran</label>
                                                <select id="edit-role-{{ $user->id }}" name="role" required>
                                                    <option value="user" @selected(old('role', $user->role) === 'user')">Pengguna</option>
                                                    <option value="admin" @selected(old('role', $user->role) === 'admin')">Admin</option>
                                                </select>
                                            </div>
                                        </div>
                                        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                                        <button type="button" class="btn btn-ghost" onclick="toggleEdit({{ $user->id }})">Batal</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4">Belum ada pengguna.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="panel admin-card">
            <h3>Tambah Pengguna</h3>
            <form method="POST" action="{{ route('admin.users.store') }}">
                @csrf
                <div class="field-row">
                    <div class="field">
                        <label for="name">Nama</label>
                        <input id="name" type="text" name="name" value="{{ old('name') }}" required>
                    </div>
                    <div class="field">
                        <label for="email">Email</label>
                        <input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="off" required>
                    </div>
                </div>
                <div class="field-row">
                    <div class="field">
                        <label for="password">Kata Sandi</label>
                        <input id="password" type="password" name="password" autocomplete="new-password" required>
                    </div>
                    <div class="field">
                        <label for="role">Peran</label>
                        <select id="role" name="role" required>
                            <option value="user" @selected(old('role') === 'user' || old('role') === null)>Pengguna</option>
                            <option value="admin" @selected(old('role') === 'admin')>Admin</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Tambah Pengguna</button>
            </form>
        </div>
    </div>
    <script>
        function toggleEdit(id) {
            var row = document.getElementById('edit-' + id);
            row.style.display = row.style.display === 'none' ? '' : 'none';
        }
    </script>
</body>
</html>

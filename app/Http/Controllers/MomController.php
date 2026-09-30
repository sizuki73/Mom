<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMeetingRequest;
use App\Models\Meeting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class MomController extends Controller
{
    /**
     * Halaman utama MoM (riwayat/detail diisi Task 10).
     */
    public function index(): View
    {
        return view('mom.index');
    }

    /**
     * Riwayat meeting: user biasa hanya miliknya, admin melihat semua.
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();

        $meetings = Meeting::query()
            ->when(! $user->isAdmin(), fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('created_at', 'desc')
            ->get(['id', 'title', 'meeting_date', 'status', 'created_at']);

        return response()->json([
            'success' => true,
            'data' => ['items' => $meetings],
        ]);
    }

    /**
     * Detail lengkap satu meeting untuk mengisi kembali form.
     */
    public function show(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        return response()->json([
            'success' => true,
            'data' => $meeting,
        ]);
    }

    /**
     * Simpan perubahan field form (Simpan ke Riwayat).
     */
    public function save(StoreMeetingRequest $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        $meeting->update($request->validated());

        return response()->json(['success' => true]);
    }

    /**
     * Hapus meeting beserta file audio dan PDF-nya.
     */
    public function destroy(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        Storage::disk('local')->delete(
            array_filter([$meeting->audio_path, $meeting->pdf_path])
        );

        $meeting->delete();

        return response()->json(['success' => true]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\SettingsController as WebSettingsController;
use App\Http\Requests\SettingsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function __construct(private readonly WebSettingsController $web) {}

    public function show(Request $request): JsonResponse
    {
        return $this->envelope($this->web->show($request), 'Pengaturan AI dimuat.');
    }

    public function update(SettingsRequest $request): JsonResponse
    {
        return $this->envelope($this->web->update($request), 'Pengaturan AI tersimpan.');
    }

    public function models(Request $request): JsonResponse
    {
        return $this->envelope($this->web->models($request), 'Daftar model dimuat.');
    }

    public function modelsStt(Request $request): JsonResponse
    {
        return $this->envelope($this->web->modelsStt($request), 'Daftar model STT dimuat.');
    }

    public function test(Request $request): JsonResponse
    {
        return $this->envelope($this->web->test($request), 'Tes koneksi selesai.');
    }
}

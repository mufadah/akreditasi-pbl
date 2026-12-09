<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\RasioDosenMahasiswaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class RasioDosenMahasiswaController extends Controller
{
    public function __construct(private RasioDosenMahasiswaService $service) {}

    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'tahun' => ['nullable', 'integer', 'digits:4'],
            'prodi' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        $hasil = $this->service->hitung($validated['tahun'] ?? today()->year, $validated['prodi'] ?? null);

        return $this->respond(true, 200, 'Rasio dosen dan mahasiswa per prodi berhasil dihitung.', $hasil);
    }

    private function respond($success, $code, $message, $data = null)
    {
        return response()->json([
            'success' => $success,
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ], $code);
    }
}

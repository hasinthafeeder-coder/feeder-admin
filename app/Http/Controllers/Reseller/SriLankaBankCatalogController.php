<?php

namespace App\Http\Controllers\Reseller;

use App\Http\Controllers\Controller;
use Feeder\Core\Services\Bank\SriLankaBankBranchCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SriLankaBankCatalogController extends Controller
{
    public function __construct(
        private readonly SriLankaBankBranchCatalog $catalog,
    ) {}

    public function banks(): JsonResponse
    {
        try {
            return response()->json([
                'banks' => $this->catalog->listBanks(),
            ]);
        } catch (RuntimeException) {
            return response()->json([
                'message' => 'Unable to load banks.',
                'banks' => [],
            ], 503);
        }
    }

    public function branches(string $bankCode): JsonResponse
    {
        try {
            $branches = $this->catalog->listBranchesForBank($bankCode);
        } catch (RuntimeException) {
            return response()->json([
                'message' => 'Unable to load branches.',
                'branches' => [],
            ], 503);
        }

        if ($branches === null) {
            throw ValidationException::withMessages([
                'bank_code' => 'Select a valid bank.',
            ]);
        }

        return response()->json([
            'bank_code' => $bankCode,
            'branches' => $branches,
        ]);
    }
}

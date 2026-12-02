<?php

namespace App\Http\Controllers;

use App\Services\IncidentCategoryClassifierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncidentClassificationController extends Controller
{
    public function __construct(
        private readonly IncidentCategoryClassifierService $classifier
    ) {
    }

    public function classify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'description' => 'nullable|string|max:5000',
        ]);

        $result = $this->classifier->classify($validated['description'] ?? null);

        return response()->json([
            'suggestion' => $result->toArray(),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\PoliceStation;
use App\Models\Category;
use App\Services\IncidentService;
use App\Services\ReminderService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected IncidentService $incidentService,
        protected ReminderService $reminderService,
        protected \App\Services\MapService $mapService
    ) {}

    public function index(): JsonResponse
    {
        $stats = $this->incidentService->getStatistics();
        $reminders = $this->reminderService->getReminders(auth()->user());

        return response()->json([
            'stats' => $stats,
            'totalUsers' => User::count(),
            'totalStations' => PoliceStation::count(),
            'totalCategories' => Category::count(),
            'reminders' => $reminders['reminders'],
        ]);
    }

    public function incidentsMap(\Illuminate\Http\Request $request): JsonResponse
    {
        $this->authorize('viewAny', \App\Models\Incident::class);

        $filters = $request->only(['category_id', 'priority', 'status', 'neighborhood', 'unclassified']);
        $geoJson = $this->mapService->getIncidentsGeoJson(
            null,
            $filters,
            null,
            $request->boolean('area_de_estudo', true),
            $request->filled('area_de_atuacao') ? $request->integer('area_de_atuacao') : null,
            $request->filled('area_de_estudo_id') ? $request->integer('area_de_estudo_id') : null,
            $request->filled('jurisdiction_station_id') ? $request->integer('jurisdiction_station_id') : null,
            [
                'public_only' => false,
                'include_private' => true,
                'viewer_user_id' => auth()->id(),
            ]
        );

        return response()->json($geoJson);
    }
}

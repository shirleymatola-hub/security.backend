<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\IncidentAttachment;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncidentAttachmentController extends Controller
{
    use AuthorizesRequests;

    public function show(Incident $incident, IncidentAttachment $attachment): StreamedResponse
    {
        $this->authorize('view', $incident);

        if ((int) $attachment->incident_id !== (int) $incident->id) {
            abort(404);
        }

        $disk = Storage::disk('public');
        if (!$disk->exists($attachment->file_path)) {
            abort(404, 'Ficheiro de anexo não encontrado.');
        }

        $name = $attachment->original_name ?: basename($attachment->file_path);
        return $disk->download($attachment->file_path, $name);
    }
}

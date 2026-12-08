<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\IncidentAttachment;
use App\Services\IncidentAttachmentStorage;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IncidentAttachmentController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly IncidentAttachmentStorage $storage)
    {
    }

    public function show(Incident $incident, IncidentAttachment $attachment): StreamedResponse
    {
        $this->authorize('view', $incident);

        if ((int) $attachment->incident_id !== (int) $incident->id) {
            abort(404);
        }

        $this->authorizeAnonymousAudio($incident, $attachment);

        if (!$this->storage->exists($attachment->file_path)) {
            abort(404, 'Ficheiro de anexo não encontrado.');
        }

        $name = $attachment->original_name ?: basename($attachment->file_path);
        $inline = $this->isAudio($attachment);

        return $this->storage->response($attachment->file_path, $name, $attachment->mime_type, $inline);
    }

    private function isAudio(IncidentAttachment $attachment): bool
    {
        return $attachment->file_type === 'audio'
            || str_starts_with((string) $attachment->mime_type, 'audio/');
    }

    private function authorizeAnonymousAudio(Incident $incident, IncidentAttachment $attachment): void
    {
        if (!$incident->is_anonymous || !$this->isAudio($attachment)) {
            return;
        }

        $user = request()->user();

        if ($user === null || !$user->hasAnyRole([
            'admin',
            'district_commander',
            'squad_commander',
            'post_commander',
            'manager',
            'police',
            'sernic_officer',
        ])) {
            abort(403, 'Acesso restrito a utilizadores operacionais.');
        }
    }
}

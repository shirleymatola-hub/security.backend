<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\IncidentAttachment;
use App\Models\SuperAdminUser;
use App\Services\IncidentAttachmentStorage;
use App\Services\SuperAdmin\SuperAdminAuditService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contrato de acesso a anexos compatível com o guard "super_admin".
 *
 * O endpoint comum (`GET /api/incidents/{incident}/attachments/{attachment}`)
 * usa `auth:sanctum` (utilizadores SMP). O Super Administrador usa tokens do
 * provider `super_admin_users`, pelo que necessita de uma rota dedicada.
 *
 * Acesso estritamente autenticado; o anexo tem de pertencer à ocorrência.
 * Não expõe caminhos internos nem transforma anexos em recursos públicos.
 */
class IncidentAttachmentController extends Controller
{
    public function __construct(private readonly IncidentAttachmentStorage $storage)
    {
    }

    public function show(Request $request, Incident $incident, IncidentAttachment $attachment): StreamedResponse
    {
        // Defesa em profundidade: a rota já exige auth:super_admin + activo.
        if (! $request->user('super_admin') instanceof SuperAdminUser) {
            abort(403, 'Acesso restrito ao Super Administrador.');
        }

        // O anexo tem de pertencer à ocorrência indicada.
        if ((int) $attachment->incident_id !== (int) $incident->id) {
            abort(404);
        }

        if (! $this->storage->exists($attachment->file_path)) {
            abort(404, 'Ficheiro de anexo não encontrado.');
        }

        // Auditoria sem expor o caminho interno do ficheiro.
        SuperAdminAuditService::log(
            event: 'incident_attachment_accessed',
            entityType: Incident::class,
            entityId: $incident->id,
            description: "Anexo consultado no painel Super Admin (ocorrência {$incident->reference_code}).",
            newValues: [
                'attachment_id' => $attachment->id,
                'reference_code' => $incident->reference_code,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
            ],
            request: $request,
        );

        $name = $attachment->original_name ?: basename($attachment->file_path);
        $inline = $attachment->file_type === 'audio'
            || str_starts_with((string) $attachment->mime_type, 'audio/');

        return $this->storage->response($attachment->file_path, $name, $attachment->mime_type, $inline);
    }
}

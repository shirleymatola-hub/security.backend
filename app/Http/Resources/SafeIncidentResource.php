<?php

namespace App\Http\Resources;

use App\Models\Incident;

/**
 * Serialização segura de ocorrências destinada ao cidadão e a contextos públicos.
 *
 * Aplica-se apenas a respostas não operacionais. Os contratos dos perfis
 * autorizados (manager, police, sernic, etc.) não são alterados por esta classe.
 *
 * Nunca expõe: observações internas, identificação de agentes, contactos,
 * autoria de outros denunciantes, caminhos internos de ficheiros, eventos
 * operacionais nem identificadores internos desnecessários.
 */
class SafeIncidentResource
{
    public static function present(Incident $incident): array
    {
        $data = [
            'id' => $incident->id,
            'reference_code' => $incident->reference_code,
            'title' => $incident->title,
            'description' => $incident->description,
            'category_id' => $incident->category_id,
            'category_name' => $incident->category_name,
            'is_classified' => $incident->is_classified,
            'priority' => $incident->priority,
            'status' => $incident->status,
            'latitude' => $incident->latitude,
            'longitude' => $incident->longitude,
            'address_detail' => $incident->address_detail,
            'neighborhood' => $incident->neighborhood,
            'area_estudo_id' => $incident->area_estudo_id,
            'incident_date' => $incident->incident_date,
            'resolved_at' => $incident->resolved_at,
            'is_anonymous' => (bool) $incident->is_anonymous,
            'is_public' => (bool) $incident->is_public,
            'created_at' => $incident->created_at,
            'updated_at' => $incident->updated_at,
            'is_mine' => (int) $incident->reported_by === (int) auth()->id(),
        ];

        if ($incident->relationLoaded('category')) {
            $data['category'] = $incident->category ? [
                'id' => $incident->category->id,
                'name' => $incident->category->name,
                'slug' => $incident->category->slug,
                'color' => $incident->category->color,
                'icon' => $incident->category->icon,
            ] : null;
        }

        if ($incident->relationLoaded('updates')) {
            $data['updates'] = $incident->updates
                ->map(static fn ($update): array => [
                    'id' => $update->id,
                    'status' => $update->status,
                    'created_at' => $update->created_at,
                    'updated_at' => $update->updated_at,
                ])
                ->values()
                ->all();
        }

        if ($incident->relationLoaded('attachments')) {
            $data['attachments'] = $incident->attachments
                ->map(static fn ($attachment): array => [
                    'id' => $attachment->id,
                    'file_type' => $attachment->file_type,
                    'original_name' => $attachment->original_name,
                    'mime_type' => $attachment->mime_type,
                    'size' => $attachment->size,
                    'created_at' => $attachment->created_at,
                    'updated_at' => $attachment->updated_at,
                ])
                ->values()
                ->all();
        }

        return $data;
    }
}

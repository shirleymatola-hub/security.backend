<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class IncidentAssignmentService
{
    public function assertAssignablePoliceOfficer(User $actor, Incident $incident, int $assigneeId): User
    {
        $assignee = User::query()->find($assigneeId);
        if (!$assignee) {
            throw ValidationException::withMessages(['assigned_to' => 'Agente selecionado inválido.']);
        }

        if (!$assignee->hasRole('police')) {
            throw ValidationException::withMessages(['assigned_to' => 'O destinatário deve ser um agente policial.']);
        }

        if (($assignee->status ?? 'active') !== 'active') {
            throw ValidationException::withMessages(['assigned_to' => 'O agente selecionado não possui conta activa.']);
        }

        if (!$assignee->police_station_id) {
            throw ValidationException::withMessages(['assigned_to' => 'O agente selecionado não está associado a uma subunidade policial.']);
        }

        if (!$incident->police_station_id) {
            throw ValidationException::withMessages(['assigned_to' => 'A ocorrência não possui subunidade policial responsável.']);
        }

        if ((int) $assignee->police_station_id !== (int) $incident->police_station_id) {
            throw ValidationException::withMessages(['assigned_to' => 'O agente deve pertencer à subunidade policial responsável pela ocorrência.']);
        }

        $this->assertActorCanAssignToIncidentStation($actor, $incident);

        return $assignee;
    }

    public function assertAssignableSernicOfficer(User $actor, Incident $incident, int $assigneeId): User
    {
        $assignee = User::query()->find($assigneeId);
        if (!$assignee) {
            throw ValidationException::withMessages(['assigned_to' => 'Destinatário SERNIC inválido.']);
        }

        if (!$assignee->hasRole('sernic_officer')) {
            throw ValidationException::withMessages(['assigned_to' => 'O destinatário deve possuir o perfil SERNIC.']);
        }

        if (($assignee->status ?? 'active') !== 'active') {
            throw ValidationException::withMessages(['assigned_to' => 'O destinatário SERNIC não possui conta activa.']);
        }

        // Actor scope is enforced by policy/controller; do not invent SERNIC territorial competence.
        $this->assertActorCanForwardToSernic($actor, $incident);

        return $assignee;
    }

    private function assertActorCanAssignToIncidentStation(User $actor, Incident $incident): void
    {
        if ($actor->hasRole('admin')) {
            return;
        }

        if ($actor->hasRole('district_commander')) {
            $districtId = $actor->district_id;
            $stationDistrict = $incident->policeStation?->district_id;
            if (!$districtId || !$stationDistrict || (int) $districtId !== (int) $stationDistrict) {
                throw ValidationException::withMessages(['assigned_to' => 'Fora do âmbito distrital autorizado.']);
            }
            return;
        }

        if ($actor->hasRole('manager') || $actor->hasRole('squad_commander') || $actor->hasRole('post_commander')) {
            if (!$actor->police_station_id || (int) $actor->police_station_id !== (int) $incident->police_station_id) {
                throw ValidationException::withMessages(['assigned_to' => 'Só pode atribuir ocorrências da sua subunidade.']);
            }
            return;
        }

        throw ValidationException::withMessages(['assigned_to' => 'Perfil não autorizado para atribuir ocorrências.']);
    }

    private function assertActorCanForwardToSernic(User $actor, Incident $incident): void
    {
        // Preserve existing capability: manager flow (and admin via policy where allowed) can forward when authorized.
        if ($actor->hasRole('admin') || $actor->hasRole('manager')) {
            $this->assertActorCanAssignToIncidentStation($actor, $incident);
            return;
        }

        throw ValidationException::withMessages(['assigned_to' => 'Perfil não autorizado para encaminhar ao SERNIC.']);
    }
}

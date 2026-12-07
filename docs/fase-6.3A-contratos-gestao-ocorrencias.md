# FASE 6.3A - Contratos de gestão/acompanhamento de ocorrências (backend)

> Documento factual baseado no código em `main` (workspace local). Sem dados pessoais/credenciais. Sem alterações frontend, sem commit/push/publicação Render.

## 1. Ambiente verificado
- `APP_ENV=local`, `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE=smp_test` (`.env`).
- PHP: `D:\php83\php.exe` (Laravel 12.62.0).
- Migrações: até `2026_12_05_000001_add_parent_station_id_to_police_stations_table` em estado `Ran`. Nenhuma migração nova criada/aplicada na 6.3A.
- Testes com escrita: executados apenas na BD descartável `smp_55a_descartavel_rw` (clone controlado de `smp_test`) com `SMP_TEST_DISPOSABLE_DB=1` e marcador `smp_55a_disposable_marker`. `smp_test` não foi alterada.

## 2. Estados e transições (efectivo)
- Estados: `pending`, `investigating`, `resolved`, `archived`.
- Prioridades: `low`, `medium`, `high`, `urgent`.
- Não existe máquina de estados formal. Transições são validadas por autorização + regras mínimas de negócio.
- Regra 6.3A aplicada: ocorrências `resolved/archived` **não podem ser reabertas/reatribuídas silenciosamente** pelos endpoints de update/assign cobertos (Manager/Post/Squad/District/Police). Resposta: `422` com erro de validação (`status`).
- `resolved_at`: definido quando passa para `resolved` (se ainda não resolvida); não é limpo por fluxo normal coberto porque reabertura é bloqueada. Se uma reabertura autorizada for instituída no futuro, deve limpar/ajustar `resolved_at` e registar evento/auditoria na mesma transação.
- `archived`: sem timestamp próprio.
- Atribuição normal (Manager/Post/Squad/District): define destinatário elegível e estado `investigating` (uniformizado com lógica do Chefe de Permanência), regista update+evento e notifica agente. Distingue-se de “início efetivo de atendimento” apenas ao nível operacional; não foram criados novos estados.

## 3. Regras finais de atribuição (implementadas)
Validação central: `App\Services\IncidentAssignmentService`.

### Atribuição normal (agente policial)
Destinatário aceite apenas quando:
- utilizador existe;
- tem perfil `police`;
- conta activa (`users.status == active`; default existente `active`);
- tem `police_station_id`;
- pertence à **mesma subunidade policial responsável pela ocorrência** (`incident.police_station_id`);
- ocorrência tem subunidade responsável;
- ator tem autorização por policy/escopo.

Rejeições: `422` (erro de validação `assigned_to`/`status`) ou `403` (policy/escopo). Não usa proximidade geográfica/raio. Não altera subunidade responsável da ocorrência.

### Escopo por perfil (ator)
- **Manager / squad_commander / post_commander**: só atribui ocorrência da sua subunidade; só para agente `police` activo da mesma subunidade.
- **District commander**: só ocorrência de subunidade no seu distrito (policy) e só para agente `police` activo da subunidade responsável pela ocorrência (que já deve estar no distrito autorizado).
- **Admin**: pode atribuir quando a policy/endpoint existente permitir; validação de destinatário mantém regra da subunidade responsável da ocorrência. (Não existe endpoint admin dedicado de atribuição; sem ampliação de superfície.)
- **Police**: não pode atribuir (policy `assign` false; rota existente devolve 403).
- **SERNIC / citizen / super_admin**: sem ampliação de permissões de atribuição.

Sem atribuição entre subunidades distintas sem mecanismo autorizado de transferência/encaminhamento.

## 4. Encaminhamento ao SERNIC (operação distinta)
Endpoint: `POST /api/manager/incidents/{incident}/forward-sernic` (mantido).

Validações:
- actor autenticado + policy `update` (manager/admin conforme policy; serviço restringe encaminhamento a admin/manager no fluxo actual).
- `assigned_to` deve ser utilizador com role `sernic_officer`, conta activa.
- `reason` obrigatório; `priority` obrigatório; `observation` opcional.
- não inventa competência territorial SERNIC.

Efeitos (transação): atualiza incidente (`assigned_to` SERNIC, `status=investigating`, `priority`, `resolved_at=null`), cria `incident_update`, cria `incident_event` `forwarded_to_sernic` (metadata inclui motivo/observação/nome SERNIC). Notificação SERNIC preservada.

## 5. Matriz de permissões (efectiva)
Fonte: `app/Policies/IncidentPolicy.php` + `IncidentAssignmentService`.

| Perfil | viewAny | view | update | assign | delete |
|---|---|---|---|---|---|
| admin | sim | todas | todas | sim (policy) | sim (policy; sem rota) |
| district_commander | sim (com distrito) | ocorrência de estação no distrito | mesma condição | mesma condição | não |
| squad_commander | sim (com estação) | mesma estação | mesma estação | mesma estação | não |
| post_commander | sim (com estação) | mesma estação | mesma estação | mesma estação | não |
| manager | sim (com estação) | mesma estação | mesma estação | mesma estação | não |
| police | sim (com estação) | atribuída a si OU mesma estação | apenas atribuída a si | não | não |
| sernic_officer | sim | **apenas incidente atribuído a si** (corrigido 6.3A) | não | não | não |
| citizen/outros | true no método | pública ou reportada por si | não | não | não |

Notas:
- Controladores aplicam filtros adicionais (ex.: SERNIC lista por `assigned_to=user`; show SERNIC exige policy e também confirmação de atribuição).
- Acesso por ID direto não contorna policy: SERNIC `show` usa `authorize('view')`; outros já usavam.

## 6. Contratos cartográficos
### Públicos (sem campos sensíveis)
- `GET /api/map/incidents` — apenas `is_public=true`; sem `is_assigned_to_me`, sem PII/reporter/assignee IDs.
- `GET /api/map/heatmap` — público agregado/canónico (sem IDs privados).
- `GET /api/map/stations`, `GET /api/map/stations/coverage` — públicos, analíticos.

### Operacionais autenticados
- `GET /api/map/operational-context` — `auth:sanctum`.
- `GET /api/map/heatmap/operational` — `auth:sanctum` + escopo por role.
- GeoJSON operacional (dashboards/controllers): usa `MapService::getIncidentsGeoJson(..., options)`.
  - `public_only=true` (default): mantém compatibilidade pública.
  - modo autenticado opt-in: `public_only=false, include_private=true, viewer_user_id=<auth id>`.
  - `is_assigned_to_me` só quando `viewer_user_id` é fornecido (bool). Sem IDs pessoais.
  - Em modo privado autenticado pode incluir `is_public`, `police_station_id` (metadados operacionais).

### Novos contratos autenticados 6.3A
- `GET /api/admin/incidents-map` (`auth:sanctum`, `role:admin`, `can:viewAny,App\Models\Incident`) — GeoJSON com privadas autorizadas; default `area_de_estudo=1`.
- `GET /api/super-admin/map/incidents` (guard `super_admin` activo) — GeoJSON com privadas; default `area_de_estudo=1`.

Ambos: excluem soft-deleted por Eloquent; suportam filtros; respeitam delimitação canónica; não expõem PII.

## 7. Contrato de anexos (6.3A)
- Armazenamento atual: disco `public` (`storage/app/public`), servido por symlink `public/storage` quando existente. **Risco identificado**: ficheiros em disco público podem ficar acessíveis por URL direta se o caminho for conhecido; ocorrência pública não implica divulgação de anexos.
- Não foram movidos/eliminados ficheiros históricos.
- Novo endpoint autenticado de download (contrato para frontend 6.3B):
  - `GET /api/incidents/{incident}/attachments/{attachment}` (`auth:sanctum`)
  - Autorização: `view` no incidente; anexo deve pertencer ao incidente.
  - Resposta: download binário (`200`) ou `403/404`.
  - Frontend deve deixar de depender de URL pública direta para anexos protegidos.

## 8. Auditoria/updates/eventos
- `incident_updates`: observação/mudança de estado por utilizador.
- `incident_events`: eventos de negócio (assigned/reassigned/status_changed/priority_changed/resolved/forwarded_to_sernic/category_*, etc.).
- `audit_logs`: usado em fluxos existentes (ex.: categoria manual no manager). Não duplicado.
- Operações cobertas 6.3A usam transação para atualização+evento+update quando aplicável.

## 9. Casos históricos preservados (verificados)
- `ANON-6B0EFD58589F5` (id 186): público, anónimo, sem `category_id`, pending, sem updates/events, criado em 2026-10-15 — preservado.
- `MC-2026-0061` (id 187): público, `is_anonymous=true` mas `reported_by` preenchido (22), sem `category_id`, pending, sem updates/events, criado em 2026-10-15 — preservado. **Inconsistência documentada**: flag de anonimato e autoria coexistem; não corrigido retroativamente. Indica anonimato na comunicação/fluxo de registo mas não apaga o vínculo interno de autor (a confirmar com regra de negócio).
- Ausência de categoria/eventos: compatível com criação antes da classificação automática/eventos uniformizados; não alterar retroativamente.

## 10. Testes executados (BD descartável)
Comando base: `APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=smp_55a_descartavel_rw DB_USERNAME=postgres DB_PASSWORD=*** DB_URL= SMP_TEST_DISPOSABLE_DB=1 D:\php83\php.exe vendor/bin/phpunit --do-not-cache-result ...`

- `tests/Feature/Phase61cCartographicConsolidationTest.php`
- `tests/Feature/Phase61dHierarchySecurityTest.php`
- `tests/Feature/Phase63aIncidentManagementSecurityTest.php` (novo)
- `tests/Feature/IncidentClassificationFlowTest.php`

Resultado: **PASS** — 35 testes, 128 assertions, 8 skipped (skips por pré-condições/dados indisponíveis em cenários específicos).

Cobertura 6.3A nova inclui:
- atribuição válida a agente `police` activo da mesma subunidade;
- rejeição de perfil inválido, agente inactivo, agente de outra subunidade;
- rejeição de atribuição em ocorrência resolvida (sem reabertura);
- atribuição fora de âmbito distrital coberta por teste (skip se BD descartável não tiver dois distritos distintos utilizáveis);
- police não atribui;
- forward SERNIC rejeita não-SERNIC e aceita SERNIC activo com evento;
- SERNIC só vê incidente atribuído;
- GeoJSON: `is_assigned_to_me` só em contexto autenticado opt-in; privada não aparece no público; admin map protegido e inclui privada autorizada; super_admin endpoint protegido;
- `resolved_at` consistente e bloqueio de reabertura;
- anexo exige autorização de visualização da ocorrência.

## 11. Limitações / pendentes para 6.3B+
- Frontend deve adotar `/api/admin/incidents-map`, `/api/super-admin/map/incidents` e endpoint autenticado de anexos.
- Não há endpoint admin de atribuição/gestão completa de incidentes.
- Sem máquina de estados formal; transições futuras (reabertura/arquivamento) precisam confirmação institucional.
- SERNIC policy foi restringida para incidente atribuído (segurança); validar impacto operacional com dados reais.
- Anexos históricos permanecem no disco `public`; migração para disco privado requer plano de compatibilidade.
- `profileNow is not defined` não tratado (frontend).
- Não executar `php artisan config:clear` automaticamente sem necessidade; em ambiente de teste foi usado isolamento por variáveis.

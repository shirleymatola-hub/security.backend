# FASE 6.3C — Validação integrada do fluxo de atendimento (registo progressivo)

Estado: concluído no âmbito desta fase (sem avanço para 6.4).

## 1. Contexto e limites
- Backend: `D:\security\security.backend-atualizado` (Laravel 12.62.0 / PHP 8.3.36, executado com `D:\php83\php.exe`).
- Base descartável para testes com escrita: `smp_55a_descartavel_rw` (marcador `smp_55a_disposable_marker` presente) com `SMP_TEST_DISPOSABLE_DB=1`.
- Base `smp_test`: leitura apenas; sem migrações/seeders destrutivos/alterações de utilizadores.
- Registos históricos preservados (confirmados read-only): `ANON-6B0EFD58589F5` (anónimo, público, pending, 2026-12-01, sem reported_by) e `MC-2026-0061` (anónimo, público, pending, 2026-12-01, reported_by=22).
- Frontend não modificado. Sem commit/push/Render.

## 2. Correcções efectuadas

### 2.1 Confidencialidade do cidadão (SafeIncidentResource)
- `app/Http/Resources/SafeIncidentResource.php`: serialização explícita para respostas não operacionais (cidadão/público).
- Aplicado em: `Citizen/IncidentController` (`index`, `show`, `myIncidents`, `store`) e `Api/IncidentController::show`.
- Contrato final (campos disponibilizados): `id, reference_code, title, description, category_id, category_name, is_classified, priority, status, latitude, longitude, address_detail, neighborhood, area_estudo_id, incident_date, resolved_at, is_anonymous, is_public, created_at, updated_at, is_mine`.
- `area_estudo_id`: mantido explicitamente por compatibilidade de contrato (esperado por `IncidentLocationValidationTest`) e por ser identificador espacial de contexto já exposto nos contratos cartográficos públicos (GeoJSON); não revela atribuição operacional interna, agente, observação ou autoria.
- Relações sanitizadas: `category` (id,name,slug,color,icon); `updates` (id,status,created_at,updated_at — **sem** `observation`, `user_id`, `user`); `attachments` (id,file_type,original_name,mime_type,size,created_at,updated_at — **sem** `file_path`).
- Campos protegidos (nunca expostos neste contrato): `reported_by`, `assigned_to`, `police_station_id`, `area_de_atuacao_id`/internos não necessários, `neighborhood_id`, observações internas, identificação/contactos de agentes, dados de outros denunciantes, caminhos internos de ficheiros, eventos administrativos.

### 2.2 Anexos (armazenamento privado + contrato Super Admin)
- `app/Services/IncidentAttachmentStorage.php`: disco configurável (`incident_attachments_disk`), `store()`, `resolveDisk()` (privado com fallback `public` para legados), `exists()`, `response()` com disposição inline/download e `download()`.
- `config/filesystems.php`: disco privado `incident_attachments` (`storage/app/private/incident-attachments`, `serve=false`).
- Novos anexos de fotos (cidadão/anónimo): armazenados no disco privado.
- `Api/IncidentAttachmentController`: autorização `view` + verificação de pertença do anexo à ocorrência + resolução privado/legado; 403/404; ficheiro inexistente => 404. Áudio servido inline; áudio de ocorrência anónima restrito a perfis operacionais (admin, comandos, gestor, polícia, SERNIC), negando cidadão autenticado.
- Novo `SuperAdmin/IncidentAttachmentController` + rota `GET /api/super-admin/incidents/{incident}/attachments/{attachment}` (middleware `auth:super_admin`, `super_admin.active`), verificação de pertença, auditoria `incident_attachment_accessed` (sem caminho interno), 401 sem sessão, 404 quando anexo não pertence/inexistente.

### 2.4 Áudio novo (anónimo e autenticado)
- `PublicSite/AnonymousReportController` e `Citizen/IncidentController`: áudio deixa de ser gravado no disco `public` e deixa de ser registado em `incidents.description` (`[Audio: ...]`).
- Todos os novos áudios usam `IncidentAttachmentStorage` e são gravados no disco privado `incident_attachments` como `IncidentAttachment` (`file_type=audio`, `mime_type`, `size`, `original_name`, associado à ocorrência).
- `Citizen/IncidentController` cobre comunicações autenticadas; `PublicSite/AnonymousReportController` cobre comunicações anónimas. Não foi encontrado outro endpoint de upload de áudio.
- Endpoint de submissão anónima continua público; a protecção aplica-se ao ficheiro e ao acesso posterior.
- `Api/IncidentAttachmentController`: respostas de áudio inline; para ocorrências anónimas não operacionais recebem 403. Super Admin mantém endpoint dedicado auditado.
- Contracto de cidadão (`SafeIncidentResource`) continua sem `file_path`; metadados de anexo permanecem apenas `id,file_type,original_name,mime_type,size,created_at,updated_at`.

### 2.5 Mecanismo de migração (preparado, não executado em `smp_test`)
- `app/Services/IncidentAttachmentMigrationService.php`: simulação sem escrita; execução por stream com SHA-256/tamanho, validação de caminho, colisões sem overwrite, idempotência e recuperação de cópia privada já existente.
- `app/Console/Commands/IncidentAttachmentsMigrateCommand.php`: `incident-attachments:migrate` (dry-run por omissão), `--execute`, `--rollback={run_id}`, `--json`.
- Manifestos em disco `local`: `incident-attachment-migrations/{run_id}.json`, com estados `planned`, `migrated`, `recovered`, `already_migrated`, `missing_source`, `invalid_path`, `collision`, `failed`, `rolled_back`.
- Destino `incidents/migrated/{incident_id}/{attachment_id}/{basename}`; alternativa com sufixo hash em colisão.
- Prefixo de origem configurável: `INCIDENT_ATTACHMENTS_MIGRATION_SOURCE_PREFIX` (default `incidents`).
- Quarentena privada: `incident-attachments:migrate --quarantine={run_id} --execute` copia o original público para o disco `incident_attachments_recovery` (`quarantine/{run_id}/...`), verifica hash/tamanho e só depois remove o original público. O ficheiro ativo privado permanece.
- Rollback após quarentena restaura o original a partir da cópia de recuperação, mantém a cópia privada ativa e a cópia de recuperação, e repõe a referência pública.
- Originais são preservados; rollback sem quarentena restaura referência pública e mantém cópia privada; destino público é recusado.
- Simulação real em `smp_test` (leitura): 4 linhas — 1 `planned`, 3 `missing_source`; sem escrita/manifesto.

### 2.3 Erros de sintaxe (exportações)
- Corrigido em `app/Http/Controllers/SuperAdmin/ExportController.php`, `app/Http/Controllers/Admin/ReportController.php` e `app/Http/Controllers/PostCommander/ReportController.php`: `'Por classificar'',` => aspas simples única.
- Verificação `php -l` nos controladores Super Admin e nos dois controladores corrigidos: sem erros de sintaxe. Sem reformulação de exportações (FASE 6.5).

### 2.6 Testes ajustados/corrigidos (sem enfraquecer segurança)
- `tests/Feature/Phase63aIncidentManagementSecurityTest.php`: fixture controlada de distritos/subunidades remove dependência de dados preexistentes (elimina skip de escopo).
- `tests/Feature/SuperAdminAuthTest.php`: marcado para execução no contexto SQLite isolado (`:memory:`) para o qual foi desenhado (cria schema próprio); evita falso erro de ambiente ao correr contra base pgsql já populada. Asserções de segurança/auth mantidas.
- `tests/Feature/Phase57bAuthValidationTest.php`: mesmo guard de contexto SQLite isolado (`:memory:`), pois cria schema próprio (`users`, `password_reset_tokens`); impede colisão com tabelas da base pgsql. Asserções de validação de auth mantidas e executadas em SQLite.
- `tests/Feature/MapPublicPrivacyTest.php`: mantém validação de privacidade; em SQLite valida feeds/incidentes e marca como skipped apenas o caso de heatmap que depende de PostGIS/"Area de Estudo" (coberto em pgsql). Em pgsql descartável usa fixtures controladas, limpa dados criados e valida heatmap+incidentes+feeds sem exposição de identificadores internos.
- `tests/Feature/Phase63cIncidentFlowSecurityTest.php`: alinhado com contrato explícito (`area_estudo_id` permitido; campos operacionais continuam proibidos).
- `tests/Feature/Phase63cAttachmentMigrationTest.php`: 9 testes SQLite isolado para simulação, execução, idempotência, colisão, source em falta, path inválido, recuperação, rollback e preservação de recursos públicos fora de `incidents/`.
- `tests/Feature/Phase63cAnonymousAudioSecurityTest.php`: teste pgsql descartável para áudio anónimo privado, sem caminho em `description`, 401 sem sessão, 403 para cidadão e 200 inline para admin.
- `tests/Feature/IncidentClassificationFlowTest.php`: `Storage::fake` nos discos `public` e `incident_attachments` para impedir artefactos reais durante o teste de áudio anónimo.

## 3. Situação dos anexos (novos e históricos)

| Tipo | Armazenamento novo | Acesso | Situação |
|---|---|---|---|
| Foto (cidadão/anónimo) | Disco privado `incident_attachments` | Endpoint autenticado (policy `view`) / Super Admin dedicado auditado | Protegido para novos uploads |
| Áudio (anónimo) | Disco privado `incident_attachments` (`file_type=audio`) | Endpoint autenticado com inline; restrito a perfis operacionais; Super Admin auditado | Protegido para novos uploads |
| Anexos históricos | Disco `public` (legado) | Fallback no endpoint autenticado; ficheiros existentes podem permanecer acessíveis por URL pública directa se o caminho for conhecido | **Não totalmente resolvido** |

**Não declarar segurança dos anexos completamente resolvida** enquanto existirem ficheiros históricos no disco público acessíveis por URL directa.

### 3.1 Inventário read-only de `smp_test` (antes da migração)
- `incident_attachments`: 4 linhas; 3 `file`, 1 `photo`; `mime_type=image/jpeg` em todas.
- Referências: 1 encontrada no disco público, 3 sem ficheiro, 0 no disco privado; 0 caminhos duplicados.
- `storage/app/public`: 9 ficheiros, 103218 bytes; 8 em `incidents/` (1 JPG de 103204 bytes, 7 OGG de 0 bytes) e 1 `.gitignore`.
- `storage/app/private/incident-attachments`: 0 ficheiros.
- 7 ficheiros públicos em `incidents/anonymous` sem referência na BD; 1 ficheiro público fora de `incidents/`; 6 cópias extra duplicadas (OGG vazios).
- 0 marcadores `[Audio: ...]` em `incidents.description`; não há áudio histórico referenciado na BD actual.
- Prefixos encontrados: `incidents/anonymous` (8). Não existem ficheiros privados históricos.

### 3.2 Mecanismo de migração preparado
- Simulação (`incident-attachments:migrate`) não escreve ficheiros, BD ou manifestos.
- Execução (`--execute`) copia para `incidents/migrated/{incident_id}/{attachment_id}/{basename}`, actualiza `file_path` apenas após cópia validada e preserva o original público.
- Idempotente: detecta cópia privada existente, valida hash/tamanho e recupera referência sem recopiar.
- Colisões: usa caminho alternativo com sufixo hash; nunca sobrescreve.
- Rollback (`--rollback={run_id}`): restaura a referência pública registada no manifesto e mantém a cópia privada; não elimina originais.
- Manifesto privado em `storage/app/private/incident-attachment-migrations/{run_id}.json` (disco `local`), sem conteúdo dos ficheiros.
- Recusa destino `public`/disco servido publicamente; valida caminhos relativos e ausência de `..`.
- Plano operacional detalhado: `docs/plano-migracao-anexos-privados.md`.
- **Migração efectiva de `smp_test` e remoção de originais continuam não autorizadas.**

## 4. Resultados de testes

### PostgreSQL/PostGIS — `smp_55a_descartavel_rw` (SMP_TEST_DISPOSABLE_DB=1)
Execução com `D:\php83\php.exe`; credenciais lidas da configuração local (não impressas).

| Suite/teste | Testes | Asserções | Falhas | Erros | Skipped |
|---|---:|---:|---:|---:|---:|
| Phase63cIncidentFlowSecurityTest | 14 | 106 | 0 | 0 | 0 |
| Phase63cAnonymousAudioSecurityTest | 1 | 11 | 0 | 0 | 0 |
| Phase63aIncidentManagementSecurityTest | 11 | 55 | 0 | 0 | 0 |
| IncidentLocationValidationTest | 6 | 26 | 0 | 0 | 0 |
| MapPublicPrivacyTest | 3 | 26 | 0 | 0 | 0 |
| Phase61c + Phase61d + Phase55c + SuperAdminPdfExportTest + Phase2SpatialIntegrationTest | 49 | 648 | 0 | 0 | 0 |

Nota: a suite PDF exigiu `-d memory_limit=512M` por consumo do DomPDF (limitação de execução, sem alteração funcional).

Suite completa (pgsql descartável): **164 testes, 946 asserções, 0 falhas, 0 erros, 54 skipped**.
- 54 skipped: `IncidentClassificationFlowTest` (7), `Phase57bAuthValidationTest` (14), `Phase63cAttachmentMigrationTest` (9), `SuperAdminAuthTest` (10), `IncidentCategoryClassifierTest` unit (14). São testes desenhados para SQLite isolado ou ambiente específico, cobertos na suite SQLite.

### SQLite `:memory:` (phpunit.xml)
| Suite/teste | Testes | Asserções | Falhas | Erros | Skipped |
|---|---:|---:|---:|---:|---:|
| IncidentClassificationFlowTest | 7 | 29 | 0 | 0 | 0 |
| Phase57bAuthValidationTest | 14 | 47 | 0 | 0 | 0 |
| Phase63cAttachmentMigrationTest | 9 | 47 | 0 | 0 | 0 |
| SuperAdminAuthTest | 10 | 87 | 0 | 0 | 0 |
| MapPublicPrivacyTest | 3 | 13 | 0 | 0 | 1 |
| Suite completa | 164 | 376 | 0 | 0 | 84 |

### Relação pgsql vs SQLite (mesma lista de 164 testes)
| Situação | Testes |
|---|---:|
| Aprovados em ambos | 26 |
| Aprovados apenas em pgsql/PostGIS | 84 |
| Aprovados apenas em SQLite | 54 |
| Ignorados em ambos | 0 |

- Aprovados apenas em pgsql: suites espaciais/cartográficas, gestão de ocorrências, áudio anónimo privado, StationAccess e exportações Super Admin que dependem de PostGIS/`smp_test`.
- Aprovados apenas em SQLite: `IncidentClassificationFlowTest` (7), `Phase57bAuthValidationTest` (14), `Phase63cAttachmentMigrationTest` (9), `SuperAdminAuthTest` (10) e `IncidentCategoryClassifierTest` unit (14).
- Aprovados em ambos: 26 testes de contrato, localização, privacidade pública e guardas de base de dados.
- Nenhum teste ficou ignorado simultaneamente nas duas execuções.

## 5. Alterações necessárias no frontend (não implementadas)
- Super Admin: usar `GET /api/super-admin/incidents/{incident}/attachments/{attachment}` com Bearer token (não URL pública `/storage/...`).
- Cidadão: respostas continuam sanitizadas (`area_estudo_id` preservado). **Áudio anónimo novo deixou de ter URL pública**; reprodução terá de usar endpoint autenticado, o que exige alteração futura no frontend cidadão. Não foi modificado nesta fase.
- Áudio anónimo não deve ser apresentado a cidadãos autenticados sem papel operacional; o backend responde 403.
- Não modificar frontend nesta fase.

## 6. Limitações
- Anexos históricos no disco `public` podem permanecer acessíveis por URL directa; migração segura preparada mas não executada.
- Migração cobre referências em `incident_attachments`; 7 OGG públicos órfãos/duplicados e 1 ficheiro fora de `incidents/` não são migrados automaticamente.
- 3 referências da BD não têm ficheiro correspondente; não foram criadas referências nem movidos órfãos sem autorização.
- Áudio autenticado de ocorrências não anónimas e áudio histórico existente continuam no disco `public`; não foram alterados para evitar quebra de frontend.
- `Phase57bAuthValidationTest`/`SuperAdminAuthTest`/`Phase63cAttachmentMigrationTest` são desenhados para SQLite isolado; não correm sobre pgsql populado.
- Suite PDF em pgsql exigiu memória PHP elevada (DomPDF).
- Não foi executada reformulação de exportações/relatórios (FASE 6.5).

## 7. Preparação para validação interactiva
- Contratos de confidencialidade e anexos estabilizados no backend; novos áudios anónimos privados.
- Fluxo integrado validado por teste (recepção → atribuição → atendimento → resolução → acompanhamento cidadão sem dados internos).
- Antes da validação interactiva: confirmar frontend Super Admin consome endpoint autenticado de anexos; adaptar reprodução de áudio anónimo ao endpoint autenticado; executar migração planeada apenas com autorização explícita.

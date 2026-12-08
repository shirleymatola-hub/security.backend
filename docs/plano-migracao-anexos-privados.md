# Plano de migração de anexos históricos para armazenamento privado

Estado: **preparado, não executado**. Este documento não autoriza alterações em `smp_test` nem eliminação de ficheiros.

## 1. Objectivo e âmbito
- Copiar anexos históricos referenciados em `incident_attachments` do disco `public` para o disco privado `incident_attachments`.
- Actualizar `file_path` apenas depois de validar a cópia privada.
- Preservar os originais públicos até nova autorização explícita.
- Não alterar ocorrências históricas, utilizadores, categorias, estados ou dados operacionais.
- Não migrar automaticamente ficheiros órfãos, duplicados ou fora do prefixo `incidents/`.
- Não remover o symlink `public/storage`, logótipos, imagens institucionais ou outros recursos públicos.

## 2. Inventário de referência (`smp_test`, leitura)
- `incident_attachments`: 4 linhas; 3 `file`, 1 `photo`; todas `image/jpeg`.
- 1 referência com ficheiro público encontrado; 3 sem ficheiro; 0 referências privadas; 0 caminhos duplicados.
- Disco público: 9 ficheiros / 103218 bytes; 8 em `incidents/` (1 JPG de 103204 bytes, 7 OGG de 0 bytes); 1 `.gitignore`.
- Disco privado: 0 ficheiros.
- 7 OGG públicos sem referência; 6 cópias extra duplicadas; 1 ficheiro público fora de `incidents/`.
- 0 marcadores `[Audio: ...]` em `incidents.description`.
- Prefixo observado: `incidents/anonymous` (8).

Conclusão: a migração automatizável actual é de **1 ficheiro referenciado**. Os restantes 3 registos serão reportados como `missing_source` e exigem decisão manual. Órfãos/duplicados não são movidos.

### 2.1 Backup executado antes da migração (2026-12-08)
- Directório privado, fora do repositório e de `public/`: `C:\Users\User\AppData\Local\Temp\opencode\smp63c_backup_20261208_125509`.
- ACL restringida ao utilizador actual e `SYSTEM`.
- Base `smp_test`: dump custom PostgreSQL, `703365` bytes, SHA-256 `E1C7C501AC8215D4EEC555A6916EDF5E549FEEF07D986210B075DC6BD4A717C7`, 357 entradas de TOC verificadas com `pg_restore -l`.
- Referências `incident_attachments`: JSON com 4 linhas, SHA-256 `F8A79F2050C20E06311277308898CA99A6B32B96703113B83B63B1E5D1CA14B8`.
- Ficheiros públicos `incidents/`: 8 ficheiros, 103204 bytes, todos com SHA-256 origem = cópia.
- Ficheiros privados ativos no momento do backup: 0.
- Configuração: cópia privada de `.env` (hash registado, conteúdo não apresentado), `config/filesystems.php` e `recovery-config.json`.
- Manifesto: `backup-manifest.json`.
- Primeira tentativa de backup foi interrompida por divergência de layout de cópia; o directório incompleto foi removido e o backup foi repetido com verificação de hashes. Nenhuma migração foi executada nessa altura.

## 3. Pré-requisitos
1. Autorização escrita para migrar `smp_test` e para a janela de manutenção.
2. Backup verificado de:
   - `storage/app/public/incidents/`
   - `storage/app/private/incident-attachments/` (se existir)
   - tabela `incident_attachments`
3. Confirmação de que o frontend deixou de depender de URLs públicas para os ficheiros a migrar.
4. Confirmação de que os endpoints autenticados de anexos estão disponíveis e testados.
5. Espaço livre suficiente e permissões de escrita no destino privado.
6. `INCIDENT_ATTACHMENTS_MIGRATION_SOURCE_PREFIX` correcto (default `incidents`).
7. Execução com `D:\php83\php.exe`; sem exposição de credenciais em logs.

## 4. Estratégia técnica
- Comando: `php artisan incident-attachments:migrate`.
- Por omissão é **simulação**: não copia, não actualiza BD, não grava manifesto.
- Destino determinístico: `incidents/migrated/{incident_id}/{attachment_id}/{basename}`.
- Colisão: caminho alternativo com sufixo hash; nunca sobrescreve.
- Validações por ficheiro: caminho relativo sem `..`, origem existente, leitura por stream, SHA-256, tamanho, escrita privada e confirmação de existência.
- Idempotência: se a cópia privada existir e o hash/tamanho coincidirem, a referência é recuperada sem recopiar.
- Manifesto: `storage/app/private/incident-attachment-migrations/{run_id}.json` no disco `local`.
- Estados: `planned`, `migrated`, `recovered`, `already_migrated`, `missing_source`, `invalid_path`, `collision`, `failed`, `rolled_back`.
- O original público é mantido.

## 5. Execução faseada
### 5.1 Simulação
```powershell
& "D:\php83\php.exe" artisan incident-attachments:migrate --json
```
- Guardar a saída como evidência.
- Confirmar contagens esperadas: 4 total, 1 `planned`, 3 `missing_source`.
- Confirmar que não foi criado manifesto nem ficheiro privado.
- Abortar se houver `invalid_path`, `collision` inesperada ou contagem divergente.

### 5.1.1 Simulação confirmada (2026-12-08)
- Total 4; `planned=1`; `missing_source=3`; `invalid_path=0`; `collision=0`; `failed=0`.
- Ficheiro planeado: `attachment_id=4`, `incident_id=186`, origem `incidents/anonymous/b25sKhexQzFnRDzuPbH957da0Rf9sYNPIr2a1DlJ.jpg`, destino `incidents/migrated/186/4/b25sKhexQzFnRDzuPbH957da0Rf9sYNPIr2a1DlJ.jpg`, SHA-256 `52db86ce3aa7faa1407d7f9813d8cf820de6da9ed32a3702b6123329be493e26`, tamanho 103204.
- As 3 referências sem ficheiro correspondem aos anexos 1, 2 e 3; não foram criados ficheiros fictícios.
- Resultado compatível com o inventário anterior.

### 5.2 Execução controlada
```powershell
& "D:\php83\php.exe" artisan incident-attachments:migrate --execute --json
```
- Registar o `run_id` devolvido.
- Confirmar no manifesto: 1 `migrated`, 3 `missing_source`, 0 `failed`.
- Confirmar que o ficheiro privado existe e que o hash/tamanho coincidem com o original.
- Confirmar que `incident_attachments.file_path` do registo migrado aponta para o destino privado.
- Confirmar que a ocorrência histórica não foi alterada em campos funcionais.

### 5.3 Repetição de segurança
```powershell
& "D:\php83\php.exe" artisan incident-attachments:migrate --execute --json
```
- O registo já migrado deve aparecer como `already_migrated` e não deve ser recopiado.
- Confirmar que não há duplicação de ficheiros.

### 5.4 Rollback (se necessário)
```powershell
& "D:\php83\php.exe" artisan incident-attachments:migrate --rollback={run_id} --json
```
- O rollback restaura a referência pública registada no manifesto.
- A cópia privada é mantida.
- O original público não é eliminado.
- Não usar rollback sem confirmar o `run_id` e o manifesto correspondente.

## 6. Validação pós-migração
1. Download via endpoint autenticado para perfil autorizado: 200 e conteúdo íntegro.
2. Acesso sem sessão: 401.
3. Acesso por perfil não autorizado: 403/404 conforme contrato.
4. Super Admin: endpoint dedicado, auditoria sem caminho interno e 404 para anexo de outra ocorrência.
5. Cidadão: metadados continuam sem `file_path`.
6. Ocorrências históricas: estado, categoria, atribuição, descrição e datas inalterados.
7. Ficheiros fora de `incidents/` e logótipos continuam intactos.
8. Confirmar que os originais públicos continuam presentes até à fase de remoção autorizada.

## 7. Remoção posterior das cópias públicas (fora desta fase)
Só após:
- migração validada;
- confirmação de que nenhum consumidor usa URLs públicas;
- nova autorização explícita;
- backup adicional;
- janela de reversão definida.

Procedimento sugerido:
1. Bloquear/limitar acesso web directo a `/storage/incidents/*` sem remover outros recursos públicos.
2. Monitorizar erros e pedidos legítimos.
3. Remover apenas ficheiros com referência privada validada.
4. Manter backup e registo do que foi removido.
5. Não remover globalmente `public/storage` nem `storage/app/public`.

## 8. Critérios de paragem
- Qualquer `failed`, `invalid_path` ou colisão não prevista.
- Divergência de hash/tamanho.
- Alteração inesperada em ocorrências históricas.
- Falha nos endpoints autenticados.
- Indício de acesso público indevido a ficheiros migrados.
- Falta de backup ou de autorização.

## 9. Fora de âmbito
- Migração efectiva de `smp_test` neste ciclo.
- Eliminação de originais.
- Criação de referências para ficheiros órfãos.
- Decisão sobre os 3 registos sem ficheiro.
- Alterações de frontend.
- FASE 6.4 ou reformulação de exportações/relatórios.

<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class IncidentAttachmentMigrationService
{
    private const SOURCE_DISK = 'public';

    private const MANIFEST_DIRECTORY = 'incident-attachment-migrations';

    public function __construct(private readonly IncidentAttachmentStorage $attachmentStorage)
    {
    }

    public function simulate(): array
    {
        return $this->run(true);
    }

    public function execute(): array
    {
        return $this->run(false);
    }

    public function quarantine(string $runId, bool $dryRun = true): array
    {
        $this->assertRecoveryIsPrivate();

        $manifest = $this->loadManifest($runId);
        $recovery = $this->recoveryDisk();
        $actions = [];
        $updatedEntries = [];
        $manifestChanged = false;

        foreach (($manifest['entries'] ?? []) as $entry) {
            if (! in_array($entry['status'] ?? null, ['migrated', 'recovered'], true)) {
                $updatedEntries[] = $entry;
                continue;
            }

            [$updatedEntry, $action] = $this->quarantineEntry($entry, $runId, $recovery, $dryRun);
            $updatedEntries[] = $updatedEntry;
            $actions[] = $action;

            if (($updatedEntry['quarantine']['status'] ?? null) === 'quarantined') {
                $manifestChanged = true;
            }
        }

        $summary = $this->summarize(
            $actions,
            $dryRun,
            $runId,
            $this->hasBlockingFailures($actions) ? 'completed_with_issues' : 'completed'
        );
        $summary['operation'] = 'quarantine';

        if (! $dryRun) {
            if ($manifestChanged) {
                $manifest['entries'] = $updatedEntries;
                $manifest['quarantine_updated_at'] = now()->toIso8601String();
                $this->writeManifest($runId, $manifest);
            }

            $this->writeManifest($runId . '_quarantine_' . now()->format('Ymd_His'), $summary);
        }

        return $summary;
    }

    public function rollback(string $runId, bool $dryRun = true): array
    {
        $manifest = $this->loadManifest($runId);
        $entries = [];

        foreach (($manifest['entries'] ?? []) as $entry) {
            if (! in_array($entry['status'] ?? null, ['migrated', 'recovered'], true)) {
                continue;
            }

            $result = $this->rollbackEntry($entry, $dryRun);
            $entries[] = $result;
        }

        $summary = $this->summarize($entries, $dryRun, $runId, 'rolled_back');

        if (! $dryRun) {
            $this->writeManifest($runId . '_rollback_' . now()->format('Ymd_His'), $summary);
        }

        return $summary;
    }

    private function run(bool $dryRun): array
    {
        $this->assertDestinationIsPrivate();

        $runId = $dryRun ? null : now()->format('Ymd_His') . '_' . Str::lower(Str::random(8));
        $entries = [];

        if (! $dryRun) {
            $this->writeManifest($runId, $this->summarize([], false, $runId, 'running'));
        }

        $rows = DB::table('incident_attachments')
            ->select('id', 'incident_id', 'file_path', 'file_type', 'original_name', 'mime_type', 'size')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $entry = $dryRun
                ? $this->inspectAttachment($row)
                : $this->migrateAttachment($row, $runId);

            $entries[] = $entry;

            if (! $dryRun) {
                $summary = $this->summarize($entries, false, $runId, 'running');
                $this->writeManifest($runId, $summary);
            }
        }

        $status = $this->hasBlockingFailures($entries) ? 'completed_with_issues' : 'completed';
        $summary = $this->summarize($entries, $dryRun, $runId, $status);

        if (! $dryRun) {
            $this->writeManifest($runId, $summary);
        }

        return $summary;
    }

    private function inspectAttachment(object $row): array
    {
        $base = [
            'attachment_id' => (int) $row->id,
            'incident_id' => (int) $row->incident_id,
            'file_type' => $row->file_type,
            'mime_type' => $row->mime_type,
            'original_name' => $row->original_name,
        ];

        $sourcePath = $this->normalizeSourcePath((string) $row->file_path);

        if ($sourcePath === null) {
            return $base + [
                'status' => 'invalid_path',
                'source_path' => (string) $row->file_path,
                'reason' => 'Caminho inválido ou fora do prefixo permitido.',
            ];
        }

        $source = Storage::disk(self::SOURCE_DISK);
        $destination = $this->attachmentStorage->disk();
        $destinationPath = $this->destinationPath($row, $sourcePath);

        if (! $source->exists($sourcePath)) {
            if ($destination->exists($destinationPath)) {
                return $base + [
                    'status' => 'already_migrated',
                    'source_path' => $sourcePath,
                    'destination_path' => $destinationPath,
                    'reason' => 'Ficheiro já existe no armazenamento privado.',
                ];
            }

            return $base + [
                'status' => 'missing_source',
                'source_path' => $sourcePath,
                'reason' => 'Referência sem ficheiro correspondente no disco público.',
            ];
        }

        $sourceHash = $this->hashDisk($source, $sourcePath);
        $sourceSize = (int) $source->size($sourcePath);
        $mimeType = $row->mime_type ?: $source->mimeType($sourcePath);

        if ($destination->exists($destinationPath)) {
            $destinationHash = $this->hashDisk($destination, $destinationPath);

            if ($sourceHash !== null && $destinationHash === $sourceHash) {
                return $base + [
                    'status' => 'already_migrated',
                    'source_path' => $sourcePath,
                    'destination_path' => $destinationPath,
                    'sha256' => $sourceHash,
                    'size' => $sourceSize,
                    'mime_type' => $mimeType,
                    'reason' => 'Ficheiro privado já coincide com o original.',
                ];
            }

            $destinationPath = $this->collisionPath($destinationPath, (string) $sourceHash);

            if ($destination->exists($destinationPath)) {
                $destinationHash = $this->hashDisk($destination, $destinationPath);

                if ($destinationHash !== $sourceHash) {
                    return $base + [
                        'status' => 'collision',
                        'source_path' => $sourcePath,
                        'destination_path' => $destinationPath,
                        'sha256' => $sourceHash,
                        'size' => $sourceSize,
                        'mime_type' => $mimeType,
                        'reason' => 'Destino alternativo também ocupado por conteúdo diferente.',
                    ];
                }

                return $base + [
                    'status' => 'already_migrated',
                    'source_path' => $sourcePath,
                    'destination_path' => $destinationPath,
                    'sha256' => $sourceHash,
                    'size' => $sourceSize,
                    'mime_type' => $mimeType,
                    'reason' => 'Ficheiro privado já coincide com o original.',
                ];
            }
        }

        return $base + [
            'status' => 'planned',
            'source_path' => $sourcePath,
            'destination_path' => $destinationPath,
            'sha256' => $sourceHash,
            'size' => $sourceSize,
            'mime_type' => $mimeType,
        ];
    }

    private function migrateAttachment(object $row, string $runId): array
    {
        $inspection = $this->inspectAttachment($row);

        if ($inspection['status'] === 'already_migrated') {
            $updated = $this->syncReference($row, $inspection);

            if ($updated) {
                $inspection['status'] = 'recovered';
                $inspection['reason'] = 'Referência actualizada após cópia privada já existente.';
            }

            return $inspection;
        }

        if ($inspection['status'] !== 'planned') {
            return $inspection;
        }

        $source = Storage::disk(self::SOURCE_DISK);
        $destination = $this->attachmentStorage->disk();
        $sourcePath = $inspection['source_path'];
        $destinationPath = $inspection['destination_path'];
        $sourceHash = $inspection['sha256'];
        $sourceSize = (int) $inspection['size'];
        $temporaryPath = 'incidents/migrated/.tmp/' . $runId . '_' . $row->id . '.part';

        $stream = $source->readStream($sourcePath);

        if ($stream === false) {
            return $this->failed($inspection, 'Não foi possível abrir o ficheiro de origem.');
        }

        try {
            if (! $destination->writeStream($temporaryPath, $stream)) {
                return $this->failed($inspection, 'Não foi possível escrever a cópia temporária.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $temporaryHash = $this->hashDisk($destination, $temporaryPath);
        $temporarySize = (int) $destination->size($temporaryPath);

        if ($sourceHash === null || $temporaryHash !== $sourceHash || $temporarySize !== $sourceSize) {
            $destination->delete($temporaryPath);

            return $this->failed($inspection, 'A cópia temporária não passou na verificação de integridade.');
        }

        if ($destination->exists($destinationPath)) {
            $existingHash = $this->hashDisk($destination, $destinationPath);

            if ($existingHash !== $sourceHash) {
                $destination->delete($temporaryPath);

                return $this->failed($inspection, 'O destino ficou ocupado por conteúdo diferente durante a cópia.');
            }

            $destination->delete($temporaryPath);
        } elseif (! $destination->move($temporaryPath, $destinationPath)) {
            $destination->delete($temporaryPath);

            return $this->failed($inspection, 'Não foi possível publicar a cópia privada.');
        }

        $finalHash = $this->hashDisk($destination, $destinationPath);

        if ($finalHash !== $sourceHash) {
            $destination->delete($destinationPath);

            return $this->failed($inspection, 'A cópia final não passou na verificação de integridade.');
        }

        $updated = DB::transaction(function () use ($row, $inspection): bool {
            $values = ['file_path' => $inspection['destination_path']];

            if (empty($row->mime_type) && ! empty($inspection['mime_type'])) {
                $values['mime_type'] = $inspection['mime_type'];
            }

            if (empty($row->size) && ! empty($inspection['size'])) {
                $values['size'] = $inspection['size'];
            }

            return DB::table('incident_attachments')
                ->where('id', $row->id)
                ->where('file_path', $row->file_path)
                ->update($values) === 1;
        });

        if (! $updated) {
            return $this->failed($inspection, 'A referência na base de dados foi alterada durante a migração.');
        }

        $inspection['status'] = 'migrated';

        return $inspection;
    }

    private function syncReference(object $row, array $inspection): bool
    {
        if ((string) $row->file_path === (string) $inspection['destination_path']) {
            return false;
        }

        $values = ['file_path' => $inspection['destination_path']];

        if (empty($row->mime_type) && ! empty($inspection['mime_type'])) {
            $values['mime_type'] = $inspection['mime_type'];
        }

        if (empty($row->size) && ! empty($inspection['size'])) {
            $values['size'] = $inspection['size'];
        }

        return DB::table('incident_attachments')
            ->where('id', $row->id)
            ->where('file_path', $row->file_path)
            ->update($values) === 1;
    }

    private function quarantineEntry(array $entry, string $runId, Filesystem $recovery, bool $dryRun): array
    {
        $source = Storage::disk(self::SOURCE_DISK);
        $destination = $this->attachmentStorage->disk();
        $sourcePath = (string) ($entry['source_path'] ?? '');
        $destinationPath = (string) ($entry['destination_path'] ?? '');
        $expectedHash = $entry['sha256'] ?? null;
        $expectedSize = isset($entry['size']) ? (int) $entry['size'] : null;
        $recoveryPath = $this->quarantinePath($runId, $sourcePath);

        $base = [
            'attachment_id' => (int) ($entry['attachment_id'] ?? 0),
            'incident_id' => (int) ($entry['incident_id'] ?? 0),
            'source_path' => $sourcePath,
            'destination_path' => $destinationPath,
            'recovery_path' => $recoveryPath,
            'sha256' => $expectedHash,
            'size' => $expectedSize,
        ];

        if ($sourcePath === '' || $destinationPath === '') {
            return [$entry, $base + ['status' => 'invalid_entry']];
        }

        if (! $destination->exists($destinationPath)) {
            return [$entry, $base + ['status' => 'destination_missing']];
        }

        $destinationHash = $this->hashDisk($destination, $destinationPath);

        if ($destinationHash === null || ($expectedHash !== null && $destinationHash !== $expectedHash)) {
            return [$entry, $base + ['status' => 'destination_hash_mismatch']];
        }

        if ($recovery->exists($recoveryPath)) {
            $recoveryHash = $this->hashDisk($recovery, $recoveryPath);

            if ($recoveryHash === null || $destinationHash !== $recoveryHash) {
                return [$entry, $base + ['status' => 'recovery_collision']];
            }

            if ($source->exists($sourcePath)) {
                $sourceHash = $this->hashDisk($source, $sourcePath);

                if ($sourceHash === null || $sourceHash !== $recoveryHash) {
                    return [$entry, $base + ['status' => 'source_hash_mismatch']];
                }

                if ($dryRun) {
                    return [$entry, $base + ['status' => 'quarantine_planned']];
                }

                if (! $source->delete($sourcePath)) {
                    return [$entry, $base + ['status' => 'source_delete_failed']];
                }
            }

            return [$this->markQuarantined($entry, $recoveryPath, $recoveryHash, $expectedSize), $base + [
                'status' => 'already_quarantined',
            ]];
        }

        if (! $source->exists($sourcePath)) {
            return [$entry, $base + ['status' => 'source_missing']];
        }

        $sourceHash = $this->hashDisk($source, $sourcePath);
        $sourceSize = (int) $source->size($sourcePath);

        if ($sourceHash === null
            || $sourceHash !== $destinationHash
            || ($expectedHash !== null && $sourceHash !== $expectedHash)
            || ($expectedSize !== null && $sourceSize !== $expectedSize)) {
            return [$entry, $base + ['status' => 'source_hash_mismatch']];
        }

        if ($dryRun) {
            return [$entry, $base + ['status' => 'quarantine_planned']];
        }

        $temporaryPath = $recoveryPath . '.' . Str::lower(Str::random(10)) . '.part';
        $stream = $source->readStream($sourcePath);

        if ($stream === false) {
            return [$entry, $base + ['status' => 'failed', 'reason' => 'Não foi possível abrir o original público.']];
        }

        try {
            if (! $recovery->writeStream($temporaryPath, $stream)) {
                return [$entry, $base + ['status' => 'failed', 'reason' => 'Não foi possível escrever a cópia de recuperação.']];
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $temporaryHash = $this->hashDisk($recovery, $temporaryPath);
        $temporarySize = (int) $recovery->size($temporaryPath);

        if ($temporaryHash !== $sourceHash || $temporarySize !== $sourceSize) {
            $recovery->delete($temporaryPath);

            return [$entry, $base + ['status' => 'failed', 'reason' => 'A cópia de recuperação não passou na verificação de integridade.']];
        }

        if (! $recovery->move($temporaryPath, $recoveryPath)) {
            $recovery->delete($temporaryPath);

            return [$entry, $base + ['status' => 'failed', 'reason' => 'Não foi possível publicar a cópia de recuperação.']];
        }

        $finalHash = $this->hashDisk($recovery, $recoveryPath);

        if ($finalHash !== $sourceHash) {
            $recovery->delete($recoveryPath);

            return [$entry, $base + ['status' => 'failed', 'reason' => 'A cópia de recuperação final não passou na verificação.']];
        }

        if (! $source->delete($sourcePath)) {
            return [$entry, $base + ['status' => 'source_delete_failed', 'reason' => 'A cópia privada existe, mas o original público não foi removido.']];
        }

        return [$this->markQuarantined($entry, $recoveryPath, $sourceHash, $sourceSize), $base + [
            'status' => 'quarantined',
        ]];
    }

    private function markQuarantined(array $entry, string $recoveryPath, string $sha256, ?int $size): array
    {
        $entry['quarantine'] = [
            'status' => 'quarantined',
            'disk' => $this->recoveryDiskName(),
            'recovery_path' => $recoveryPath,
            'sha256' => $sha256,
            'size' => $size,
            'quarantined_at' => now()->toIso8601String(),
        ];

        return $entry;
    }

    private function rollbackEntry(array $entry, bool $dryRun): array
    {
        $base = [
            'attachment_id' => (int) ($entry['attachment_id'] ?? 0),
            'incident_id' => (int) ($entry['incident_id'] ?? 0),
            'source_path' => $entry['source_path'] ?? null,
            'destination_path' => $entry['destination_path'] ?? null,
            'recovery_path' => $entry['quarantine']['recovery_path'] ?? null,
        ];

        $row = DB::table('incident_attachments')->where('id', $entry['attachment_id'] ?? 0)->first();

        if ($row === null) {
            return $base + ['status' => 'missing_reference'];
        }

        if ((string) $row->file_path !== (string) ($entry['destination_path'] ?? '')) {
            return $base + ['status' => 'skipped_reference_changed'];
        }

        $source = Storage::disk(self::SOURCE_DISK);
        $sourcePath = (string) ($entry['source_path'] ?? '');
        $status = $dryRun ? 'rollback_planned' : 'rolled_back';

        if (! $source->exists($sourcePath)) {
            $recoveryPath = (string) ($entry['quarantine']['recovery_path'] ?? '');

            if ($recoveryPath === '') {
                return $base + ['status' => 'source_missing'];
            }

            $recovery = $this->recoveryDisk();

            if (! $recovery->exists($recoveryPath)) {
                return $base + ['status' => 'source_and_recovery_missing'];
            }

            $recoveryHash = $this->hashDisk($recovery, $recoveryPath);

            if ($recoveryHash === null || (! empty($entry['sha256']) && $recoveryHash !== $entry['sha256'])) {
                return $base + ['status' => 'recovery_changed'];
            }

            if ($dryRun) {
                return $base + ['status' => 'rollback_planned_from_recovery'];
            }

            $temporaryPath = dirname($sourcePath) . '/.rollback_' . Str::lower(Str::random(12)) . '.part';
            $stream = $recovery->readStream($recoveryPath);

            if ($stream === false) {
                return $base + ['status' => 'failed', 'reason' => 'Não foi possível abrir a cópia de recuperação.'];
            }

            try {
                if (! $source->writeStream($temporaryPath, $stream)) {
                    return $base + ['status' => 'failed', 'reason' => 'Não foi possível restaurar o original público.'];
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $temporaryHash = $this->hashDisk($source, $temporaryPath);

            if ($temporaryHash !== $recoveryHash) {
                $source->delete($temporaryPath);

                return $base + ['status' => 'failed', 'reason' => 'A restauração não passou na verificação de integridade.'];
            }

            if (! $source->move($temporaryPath, $sourcePath)) {
                $source->delete($temporaryPath);

                return $base + ['status' => 'failed', 'reason' => 'Não foi possível publicar o original restaurado.'];
            }

            $restoredHash = $this->hashDisk($source, $sourcePath);

            if ($restoredHash !== $recoveryHash) {
                return $base + ['status' => 'failed', 'reason' => 'O original restaurado não passou na verificação final.'];
            }

            $status = 'rolled_back_from_recovery';
        } else {
            $sourceHash = $this->hashDisk($source, $sourcePath);

            if (! empty($entry['sha256']) && $sourceHash !== $entry['sha256']) {
                return $base + ['status' => 'source_changed'];
            }
        }

        if (! $dryRun) {
            DB::table('incident_attachments')
                ->where('id', $row->id)
                ->where('file_path', $row->file_path)
                ->update(['file_path' => $sourcePath]);
        }

        return $base + ['status' => $status];
    }

    private function quarantinePath(string $runId, string $sourcePath): string
    {
        $safeRunId = preg_replace('/[^A-Za-z0-9_-]/', '_', $runId) ?: 'run';

        return 'quarantine/' . $safeRunId . '/' . ltrim($sourcePath, '/');
    }

    private function recoveryDisk(): Filesystem
    {
        return Storage::disk($this->recoveryDiskName());
    }

    private function recoveryDiskName(): string
    {
        return (string) config('filesystems.incident_attachments_recovery_disk', 'incident_attachments_recovery');
    }

    private function destinationPath(object $row, string $sourcePath): string
    {
        $basename = basename($sourcePath);
        $basename = preg_replace('/[^A-Za-z0-9._-]/', '_', $basename) ?: 'attachment';

        return 'incidents/migrated/' . (int) $row->incident_id . '/' . (int) $row->id . '/' . $basename;
    }

    private function collisionPath(string $path, string $hash): string
    {
        $directory = dirname($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $filename = pathinfo($path, PATHINFO_FILENAME);
        $suffix = substr($hash, 0, 12);

        return $directory . '/' . $filename . '-' . $suffix . ($extension !== '' ? '.' . $extension : '');
    }

    private function normalizeSourcePath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));

        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return null;
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        $prefix = trim((string) config('filesystems.incident_attachments_migration_source_prefix', 'incidents'), '/') . '/';

        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        return $path;
    }

    private function hashDisk(Filesystem $disk, string $path): ?string
    {
        if (! $disk->exists($path)) {
            return null;
        }

        $stream = $disk->readStream($path);

        if ($stream === false) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function assertDestinationIsPrivate(): void
    {
        $destination = $this->attachmentStorage->diskName();

        if ($destination === self::SOURCE_DISK) {
            throw new RuntimeException('O disco de destino da migração não pode ser o disco público.');
        }

        if ((bool) config('filesystems.disks.' . $destination . '.serve', false)) {
            throw new RuntimeException('O disco de destino da migração não pode ser servido publicamente.');
        }
    }

    private function assertRecoveryIsPrivate(): void
    {
        $recovery = $this->recoveryDiskName();

        if ($recovery === self::SOURCE_DISK) {
            throw new RuntimeException('O disco de recuperação não pode ser o disco público.');
        }

        if ((bool) config('filesystems.disks.' . $recovery . '.serve', false)) {
            throw new RuntimeException('O disco de recuperação não pode ser servido publicamente.');
        }
    }

    private function failed(array $inspection, string $reason): array
    {
        $inspection['status'] = 'failed';
        $inspection['reason'] = $reason;

        return $inspection;
    }

    private function hasBlockingFailures(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (in_array($entry['status'] ?? null, [
                'failed',
                'collision',
                'invalid_path',
                'missing_source',
                'invalid_entry',
                'destination_missing',
                'destination_hash_mismatch',
                'recovery_collision',
                'source_hash_mismatch',
                'source_delete_failed',
                'source_and_recovery_missing',
                'recovery_changed',
            ], true)) {
                return true;
            }
        }

        return false;
    }

    private function summarize(array $entries, bool $dryRun, ?string $runId, string $status): array
    {
        $counts = [];

        foreach ($entries as $entry) {
            $entryStatus = $entry['status'] ?? 'unknown';
            $counts[$entryStatus] = ($counts[$entryStatus] ?? 0) + 1;
        }

        ksort($counts);

        $migratedBytes = 0;

        foreach ($entries as $entry) {
            if (in_array($entry['status'] ?? null, ['migrated', 'recovered'], true)) {
                $migratedBytes += (int) ($entry['size'] ?? 0);
            }
        }

        return [
            'run_id' => $runId,
            'dry_run' => $dryRun,
            'status' => $status,
            'started_at' => $runId !== null ? now()->toIso8601String() : null,
            'completed_at' => now()->toIso8601String(),
            'source_disk' => self::SOURCE_DISK,
            'destination_disk' => $this->attachmentStorage->diskName(),
            'total' => count($entries),
            'counts' => $counts,
            'migrated_bytes' => $migratedBytes,
            'entries' => $entries,
        ];
    }

    private function loadManifest(string $runId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $runId) !== 1) {
            throw new RuntimeException('Identificador de manifesto inválido.');
        }

        $disk = $this->manifestDisk();
        $path = $this->manifestPath($runId);

        if (! $disk->exists($path)) {
            throw new RuntimeException('Manifesto de migração não encontrado.');
        }

        $manifest = json_decode((string) $disk->get($path), true);

        if (! is_array($manifest)) {
            throw new RuntimeException('Manifesto de migração inválido.');
        }

        return $manifest;
    }

    private function writeManifest(string $runId, array $summary): void
    {
        $disk = $this->manifestDisk();
        $path = $this->manifestPath($runId);
        $temporaryPath = $path . '.tmp';

        $payload = json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $disk->put($temporaryPath, (string) $payload);
        $disk->move($temporaryPath, $path);
    }

    private function manifestDisk(): Filesystem
    {
        return Storage::disk('local');
    }

    private function manifestPath(string $runId): string
    {
        return self::MANIFEST_DIRECTORY . '/' . $runId . '.json';
    }
}

<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Armazenamento de anexos de ocorrências.
 *
 * Os anexos novos são gravados no disco configurado em
 * `filesystems.incident_attachments_disk` (por defeito um disco privado).
 * Os ficheiros históricos continuam no disco `public` e são resolvidos em
 * leitura como fallback, sem mover nem alterar os caminhos existentes.
 *
 * A consulta direta por URL pública deixa de ser necessária: o download é
 * feito exclusivamente através dos controladores autenticados.
 */
class IncidentAttachmentStorage
{
    /** Disco de destino para novos anexos. */
    public function diskName(): string
    {
        return (string) config('filesystems.incident_attachments_disk', 'incident_attachments');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /**
     * Grava um anexo novo e devolve o caminho relativo a persistir em file_path.
     */
    public function store(UploadedFile $file, string $directory): string
    {
        return $file->store($directory, $this->diskName());
    }

    /**
     * Discos onde o ficheiro pode estar, por ordem de prioridade.
     * Inclui sempre o disco `public` para compatibilidade com anexos históricos.
     *
     * @return array<int, string>
     */
    public function candidateDisks(): array
    {
        $disks = [$this->diskName()];

        if (! in_array('public', $disks, true)) {
            $disks[] = 'public';
        }

        return $disks;
    }

    /**
     * Descobre o disco que contém o ficheiro, sem expor o caminho interno.
     */
    public function resolveDisk(string $path): ?string
    {
        foreach ($this->candidateDisks() as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    public function exists(string $path): bool
    {
        return $this->resolveDisk($path) !== null;
    }

    /**
     * Faz download do ficheiro a partir do disco onde existe.
     */
    public function download(string $path, string $name): StreamedResponse
    {
        return $this->response($path, $name);
    }

    public function response(string $path, string $name, ?string $mimeType = null, bool $inline = false): StreamedResponse
    {
        $disk = $this->resolveDisk($path);

        if ($disk === null) {
            abort(404, 'Ficheiro de anexo não encontrado.');
        }

        $headers = $mimeType !== null && $mimeType !== '' ? ['Content-Type' => $mimeType] : [];
        $storage = Storage::disk($disk);

        return $inline
            ? $storage->response($path, $name, $headers)
            : $storage->download($path, $name, $headers);
    }
}

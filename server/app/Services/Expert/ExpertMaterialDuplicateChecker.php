<?php

namespace App\Services\Expert;

use App\Models\Expert\ExpertProject;
use App\Models\Expert\ExpertProjectMaterial;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class ExpertMaterialDuplicateChecker
{
    public function __construct(private readonly ExpertMaterialIdentityService $identities) {}

    public function hashUploadedFile(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        $sha256 = $path === false ? false : hash_file('sha256', $path);

        if (! is_string($sha256)) {
            throw new \RuntimeException('Не удалось вычислить SHA-256 загружаемого файла.');
        }

        return strtolower($sha256);
    }

    /** @return list<array{id: string, name: string}> */
    public function findDuplicates(ExpertProject $project, int $size, string $sha256): array
    {
        $duplicates = [];
        $candidates = $project->materials()
            ->where('size', $size)
            ->with('identity')
            ->latest('id')
            ->get();

        foreach ($candidates as $candidate) {
            try {
                $identity = $candidate->identity;
                if ($identity === null || preg_match('/^[a-f0-9]{64}$/i', (string) $identity->source_sha256) !== 1) {
                    $identity = $this->identities->ensureBasic($candidate);
                }
            } catch (\Throwable $exception) {
                Log::warning('Expert material duplicate scan failed for a candidate.', [
                    'material_public_id' => (string) $candidate->public_id,
                    'exception_class' => $exception::class,
                ]);

                continue;
            }

            $candidateHash = strtolower((string) $identity->source_sha256);
            if (strlen($candidateHash) !== 64 || ! hash_equals($sha256, $candidateHash)) {
                continue;
            }

            $duplicates[] = [
                'id' => (string) $candidate->public_id,
                'name' => (string) $candidate->original_name,
            ];
        }

        return $duplicates;
    }

    public function remember(ExpertProjectMaterial $material, string $sha256): void
    {
        try {
            $this->identities->ensureBasic($material, $sha256);
        } catch (\Throwable $exception) {
            Log::warning('Expert material checksum could not be saved.', [
                'material_public_id' => (string) $material->public_id,
                'exception_class' => $exception::class,
            ]);
        }
    }
}

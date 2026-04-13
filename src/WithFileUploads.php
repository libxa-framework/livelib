<?php

declare(strict_types=1);

namespace Libxa\LiveLib;

use Libxa\Http\UploadedFile;

/**
 * Trait WithFileUploads
 *
 * Add to any LiveLib component to enable reactive file-upload support.
 *
 * HOW IT WORKS
 * ─────────────
 * 1. The browser uploads the file to POST /livelib/upload.
 * 2. The server stores it under storage/app/livelib-tmp/{hash}/{filename}
 *    and returns {"path":"livelib-tmp/…"} to the client.
 * 3. The client stores that path string as the property value (e.g. $photo).
 * 4. On every subsequent request the controller calls booted() which resolves
 *    the token string → UploadedFile instance so methods like save() work.
 * 5. When the component is dehydrated, Hydrator::stripObjects() strips the
 *    UploadedFile instance so the TOKEN string is sent back to the client
 *    (not the object), keeping state serialisable and the checksum stable.
 *
 * IMPORTANT: $resolvedFiles stores the actual UploadedFile instances.
 *            Public properties keep their token STRING so getState() /
 *            dehydration stay clean.
 */
trait WithFileUploads
{
    /**
     * Map of property name → resolved UploadedFile instance.
     * These are NOT part of public state and never leave the server.
     *
     * @var array<string, UploadedFile|array<int,UploadedFile>>
     */
    private array $resolvedFiles = [];

    /**
     * Called after every hydration + fill cycle.
     * Resolves any livelib-tmp token strings found in public properties.
     */
    public function booted(): void
    {
        foreach ($this->getState() as $property => $value) {
            // Single file token
            if (is_string($value) && str_starts_with($value, 'livelib-tmp/')) {
                $file = $this->resolveToken($value);
                if ($file !== null) {
                    $this->resolvedFiles[$property] = $file;
                }
                continue;
            }

            // Array that may contain file tokens
            if (is_array($value)) {
                foreach ($value as $index => $item) {
                    if (is_string($item) && str_starts_with($item, 'livelib-tmp/')) {
                        $file = $this->resolveToken($item);
                        if ($file !== null) {
                            $this->resolvedFiles["{$property}.{$index}"] = $file;
                        }
                    }
                }
            }
        }
    }

    /**
     * Retrieve a resolved UploadedFile for a property.
     *
     * Usage inside your component method:
     *   $file = $this->getUploadedFile('photo');
     *   $path = $file?->store('avatars');
     *
     * @param string $property  The public property name (e.g. 'photo').
     * @param int|null $index   Array index for multi-upload properties.
     */
    public function getUploadedFile(string $property, ?int $index = null): ?UploadedFile
    {
        $key = $index !== null ? "{$property}.{$index}" : $property;
        return $this->resolvedFiles[$key] ?? null;
    }

    /**
     * Check whether the property has a resolved file ready to use.
     */
    public function hasUploadedFile(string $property, ?int $index = null): bool
    {
        return $this->getUploadedFile($property, $index) !== null;
    }

    /**
     * Store the uploaded file for a property and return the storage path.
     *
     * @param string      $property   Public property name.
     * @param string      $directory  Storage directory.
     * @param string      $disk       Storage disk name.
     * @param int|null    $index      Array index for multi-upload.
     */
    public function storeUpload(
        string $property,
        string $directory = 'uploads',
        string $disk = 'public',
        ?int   $index = null
    ): ?string {
        $file = $this->getUploadedFile($property, $index);
        if ($file === null) {
            return null;
        }
        return $file->store($directory, $disk);
    }

    /**
     * Resolve a livelib-tmp path token to an UploadedFile.
     */
    private function resolveToken(string $token): ?UploadedFile
    {
        // token format: "livelib-tmp/{hash}/{filename}"
        $fullPath = app()->basePath('src/storage/app/' . $token);

        if (! file_exists($fullPath)) {
            // Also try without "src/" prefix (depends on storage config)
            $alt = app()->basePath('storage/app/' . $token);
            if (file_exists($alt)) {
                $fullPath = $alt;
            } else {
                return null;
            }
        }

        return new UploadedFile(
            name:    basename($fullPath),
            type:    mime_content_type($fullPath) ?: 'application/octet-stream',
            tmpName: $fullPath,
            error:   UPLOAD_ERR_OK,
            size:    (int) filesize($fullPath),
        );
    }
}
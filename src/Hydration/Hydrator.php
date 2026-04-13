<?php

declare(strict_types=1);

namespace Libxa\LiveLib\Hydration;

use Libxa\LiveLib\ReactiveComponent;
use Exception;

/**
 * Handles component state hydration and dehydration.
 *
 * KEY RULES:
 *  - State sent to/from the client must contain only scalars + arrays (JSON-safe).
 *  - Object properties (UploadedFile, etc.) are NEVER serialised into client state.
 *  - File upload tokens ("livelib-tmp/…") are kept as plain strings in state.
 *  - The checksum is computed ONLY over the stripped (object-free) state, so it
 *    never breaks when WithFileUploads resolves a token → UploadedFile on booted().
 */
class Hydrator
{
    /**
     * Dehydrate a component into a client-safe, serialisable array.
     */
    public static function dehydrate(ReactiveComponent $component): array
    {
        $component->dehydrate();

        $rawState  = $component->getState();
        $safeState = static::stripObjects($rawState);
        $class     = get_class($component);
        $checksum  = static::generateChecksum($class, $safeState);

        return [
            'class'    => $class,
            'id'       => $component->id,
            'state'    => $safeState,
            'checksum' => $checksum,
        ];
    }

    /**
     * Hydrate a component from client-supplied state.
     *
     * Checksum is verified against the stripped state only — never against
     * object instances — so upload tokens round-trip safely.
     */
    public static function hydrate(
        string $class,
        string $id,
        array  $state,
        string $checksum
    ): ReactiveComponent {
        if (! class_exists($class)) {
            throw new Exception("Component class [{$class}] not found.");
        }

        $safeState = static::stripObjects($state);

        if ($checksum !== static::generateChecksum($class, $safeState)) {
            throw new Exception(
                'Component state integrity check failed. '
                . 'The request may have been tampered with.'
            );
        }

        /** @var ReactiveComponent $component */
        $component     = new $class();
        $component->id = $id;

        $component->hydrate();
        $component->fill($safeState);

        // Note: booted() is intentionally NOT called here.
        // The controller calls it after merging fresh $inputs so that
        // WithFileUploads resolves tokens at the correct moment.

        return $component;
    }

    /**
     * Remove object instances from state recursively.
     * Keeps scalars, arrays, and null — everything JSON-safe.
     */
    public static function stripObjects(array $state): array
    {
        $clean = [];
        foreach ($state as $key => $value) {
            if (is_object($value)) {
                // Object (e.g. UploadedFile) — omit from client state.
                continue;
            }
            $clean[$key] = is_array($value)
                ? static::stripObjects($value)
                : $value;
        }
        return $clean;
    }

    /**
     * Generate an HMAC checksum for class + state.
     */
    protected static function generateChecksum(string $class, array $state): string
    {
        $appKey = env('APP_KEY', 'base64:unsecured-temporary-key');
        static::recursiveSort($state);
        return hash_hmac('sha256', $class . json_encode($state), $appKey);
    }

    /**
     * Recursively sort array keys for deterministic serialisation.
     */
    protected static function recursiveSort(array &$array): void
    {
        ksort($array);
        foreach ($array as &$value) {
            if (is_array($value)) {
                static::recursiveSort($value);
            }
        }
    }
}
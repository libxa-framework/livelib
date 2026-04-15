<?php

declare(strict_types=1);

namespace Libxa\LiveLib\Http;

use Libxa\Http\Request;
use Libxa\Http\Response;
use Libxa\LiveLib\ComponentRegistry;
use Libxa\LiveLib\Hydration\Hydrator;
use Libxa\Foundation\Application;
use Throwable;

/**
 * Handles LiveLib reactive messages via AJAX.
 *
 * REQUEST LIFECYCLE
 * ─────────────────
 * 1.  Decode JSON payload.
 * 2.  Resolve component class from registry.
 * 3.  Hydrate component from client state (checksum-verified).
 *     → booted() is NOT called yet so UploadedFile resolution happens at
 *       the right time.
 * 4.  Merge fresh $inputs (unverified DOM values) into the instance.
 * 5.  Call booted() — WithFileUploads resolves token strings here.
 * 6.  Execute the requested action (update_property or call).
 * 7.  Dehydrate → Hydrator::stripObjects() removes UploadedFile instances
 *     before state is serialised so the checksum stays stable.
 * 8.  Re-render and return patch response.
 */
class LiveLibController
{
    public function __construct(protected Application $app) {}

    public function handle(Request $request): Response
    {
        $id = null; // kept for error responses

        try {
            $payload = $request->all();

            $type      = $payload['type']      ?? null;
            $component = $payload['component'] ?? null;
            $id        = $payload['id']        ?? null;
            $state     = $payload['state']     ?? [];
            $checksum  = $payload['checksum']  ?? '';
            $method    = $payload['method']    ?? null;
            $params    = $payload['params']    ?? [];
            $property  = $payload['property']  ?? null;
            $value     = $payload['value']     ?? null;
            $inputs    = $payload['inputs']    ?? [];

            // ── 1. Resolve component class ────────────────────────────────
            $class = ComponentRegistry::getClass($component);

            if (! $class || ! class_exists($class)) {
                return $this->error("Component [{$component}] not found.", $id);
            }

            // ── 2. Hydrate from verified client state ─────────────────────
            // Hydrator::hydrate() does NOT call booted() internally.
            $instance = Hydrator::hydrate($class, $id, $state, $checksum);

            // ── 3. Merge fresh DOM inputs (bypass checksum for text inputs) ─
            foreach ($inputs as $prop => $val) {
                if (property_exists($instance, $prop)) {
                    $instance->$prop = $val;
                }
            }

            // ── 4. booted() — WithFileUploads resolves token → UploadedFile ─
            $instance->booted();

            // ── 5. Execute action ─────────────────────────────────────────
            if ($type === 'update_property') {
                $this->handlePropertyUpdate($instance, $property, $value);
            } elseif ($type === 'call') {
                $this->handleMethodCall($instance, $method, $params, $component);
            } else {
                return $this->error("Unknown action type [{$type}].", $id);
            }

            // ── 6. Re-render ──────────────────────────────────────────────
            $html = $instance->render();

            // ── 7. Dehydrate (strips UploadedFile objects automatically) ──
            $dehydrated = Hydrator::dehydrate($instance);

            return json([
                'type'     => 'patch',
                'id'       => $id,
                'html'     => $html,
                'state'    => $dehydrated['state'],
                'checksum' => $dehydrated['checksum'],
                'events'   => $instance->pullDispatched(),
            ]);

        } catch (\Libxa\Validation\ValidationException $e) {
            return json([
                'type'    => 'error',
                'id'      => $id,
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return $this->error($e->getMessage(), $id);
        }
    }

    /**
     * Handle file uploads for reactive components.
     * Returns the temporary storage path token to the client.
     */
    public function upload(): Response
    {
        try {
            $file = request()->file('file');

            if (! $file) {
                return json(['error' => 'No file uploaded.'], 400);
            }

            // Validate file is actually an uploaded file object
            if (! ($file instanceof \Libxa\Http\UploadedFile)) {
                return json(['error' => 'Invalid file upload.'], 400);
            }

            // Store under a unique subdirectory so filenames never collide
            $tmpDir = 'livelib-tmp/' . bin2hex(random_bytes(8));
            $path   = $file->store($tmpDir);

            if ($path === false || $path === null) {
                return json(['error' => 'Failed to store uploaded file.'], 500);
            }

            return json(['path' => $path]);

        } catch (Throwable $e) {
            return json(['error' => $e->getMessage()], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────
    //  Private helpers
    // ──────────────────────────────────────────────────────────────────────

    private function handlePropertyUpdate(
        \Libxa\LiveLib\ReactiveComponent $instance,
        ?string $property,
        mixed   $value
    ): void {
        if ($property === null) {
            return;
        }

        $instance->updating($property, $value);
        $instance->$property = $value;

        // If a file token was just set, re-run booted() so WithFileUploads
        // resolves it before updated() / updatedXxx() hooks fire.
        if (is_string($value) && str_starts_with($value, 'livelib-tmp/')) {
            $instance->booted();
        }

        $instance->updated($property, $value);
    }

    private function handleMethodCall(
        \Libxa\LiveLib\ReactiveComponent $instance,
        ?string $method,
        array   $params,
        string  $component
    ): void {
        if (! $method) {
            throw new \InvalidArgumentException('No method name provided.');
        }

        if (! method_exists($instance, $method)) {
            throw new \BadMethodCallException(
                "Method [{$method}] not found on component [{$component}]."
            );
        }

        $instance->$method(...$params);
    }

    private function error(string $message, ?string $id = null): Response
    {
        return json([
            'type'    => 'error',
            'id'      => $id,
            'message' => $message,
        ], 400);
    }
}
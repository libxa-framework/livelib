<?php

declare(strict_types=1);

namespace Libxa\LiveLib;

use ReflectionClass;
use ReflectionProperty;

/**
 * Base class for all LiveLib reactive components.
 *
 * PUBLIC PROPERTIES  = synced state (must be JSON-serialisable: scalars / arrays).
 * PROTECTED/PRIVATE  = server-side only, never sent to the browser.
 */
abstract class ReactiveComponent
{
    /** Unique component instance ID injected at render time. */
    public string $id = '';

    /**
     * Public properties that must NOT be synced with the client.
     * @var string[]
     */
    protected array $except = [];

    /**
     * Browser events this component reacts to.
     * Format: ['browser-event' => 'methodName']
     * @var array<string, string>
     */
    protected array $listeners = [];

    /**
     * Queued browser events to dispatch after the current action.
     * @var array<int, array{event: string, data: array<mixed>}>
     */
    private array $dispatched = [];

    /**
     * Per-field validation error messages (exposed to Blade via $errors).
     * @var array<string, list<string>>
     */
    public array $errors = [];

    public function __construct(array $props = [])
    {
        $this->fill($props);
    }

    // ── State ─────────────────────────────────────────────────────────────

    /** Fill public properties from an associative array (safe – only existing props). */
    public function fill(array $props): void
    {
        foreach ($props as $key => $value) {
            if (is_string($key) && $key !== 'id' && property_exists($this, $key)) {
                $this->$key = $value;
            }
        }
    }

    /**
     * Return the component's client-visible state.
     * Object-typed values are silently skipped so the state is always
     * JSON-serialisable. (UploadedFile etc. live in resolvedFiles instead.)
     *
     * @return array<string, mixed>
     */
    public function getState(): array
    {
        $reflection = new ReflectionClass($this);
        $state      = [];

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
            $name = $prop->getName();
            if ($name === 'id' || in_array($name, $this->except, true)) {
                continue;
            }
            $value = $this->$name;
            if (is_object($value)) {
                continue; // server-side only
            }
            $state[$name] = $value;
        }

        return $state;
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────

    /** Called once when the component is first created (initial page render). */
    public function mount(array $props = []): void {}

    /** Called when the component is being re-hydrated from client state. */
    public function hydrate(): void {}

    /**
     * Called after hydrate() + fill().
     * WithFileUploads overrides this to resolve token strings → UploadedFile.
     */
    public function booted(): void {}

    /** Called immediately before a property value changes. */
    public function updating(string $name, mixed $value): void {}

    /**
     * Called immediately after a property value changes.
     * Also auto-dispatches to updated{PropertyName}($value) if it exists.
     */
    public function updated(string $name, mixed $value): void
    {
        $hook = 'updated' . ucfirst($name);
        if (method_exists($this, $hook)) {
            $this->$hook($value);
        }
    }

    /** Called immediately before the component is serialised for the response. */
    public function dehydrate(): void {}

    // ── Abstract ──────────────────────────────────────────────────────────

    /** Render and return the component HTML. */
    abstract public function render(): string;

    // ── Event dispatching ─────────────────────────────────────────────────

    /**
     * Queue a browser CustomEvent to be fired after this action completes.
     *
     * JS usage:  window.addEventListener('my-event', e => console.log(e.detail));
     */
    public function dispatch(string $event, array $data = []): void
    {
        $this->dispatched[] = ['event' => $event, 'data' => $data];
    }

    /**
     * Drain and return all queued events, clearing the internal buffer.
     * @return array<int, array{event: string, data: array<mixed>}>
     */
    public function pullDispatched(): array
    {
        $events          = $this->dispatched;
        $this->dispatched = [];
        return $events;
    }

    // ── Navigation ────────────────────────────────────────────────────────

    /**
     * Instruct the client to navigate to $url (full-page redirect).
     * livelib.js intercepts the 'll:redirect' event.
     */
    protected function redirect(string $url): void
    {
        $this->dispatch('ll:redirect', ['url' => $url]);
    }

    /**
     * Redirect to a named route.
     */
    protected function redirectRoute(string $name, array $params = []): void
    {
        $this->redirect(route($name, $params));
    }

    // ── Validation ────────────────────────────────────────────────────────

    /**
     * Validate $data against $rules.
     * Populates $this->errors and dispatches 'll:validation-error' on failure.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string> $rules
     * @param  array<string, string> $messages
     * @return array<string, mixed>  Validated, clean data.
     * @throws \Libxa\Validation\ValidationException
     */
    protected function validate(array $data, array $rules, array $messages = []): array
    {
        $validator = new \Libxa\Validation\Validator($data, $rules, $messages);

        if ($validator->fails()) {
            $this->errors = $validator->errors();
            $this->dispatch('ll:validation-error', ['errors' => $this->errors]);
            throw new \Libxa\Validation\ValidationException($this->errors);
        }

        $this->errors = [];
        return $validator->validated();
    }

    /**
     * Validate using the component's current public state.
     */
    protected function validateState(array $rules, array $messages = []): array
    {
        $data = $this->getState();

        // If the component uses WithFileUploads, we merge resolved files into the data
        // bag so that rules like 'image' and 'max_size' work on the actual objects.
        if (method_exists($this, 'getUploadedFile')) {
            foreach ($rules as $field => $rule) {
                if (method_exists($this, 'hasUploadedFile') && $this->hasUploadedFile($field)) {
                    $data[$field] = $this->getUploadedFile($field);
                }
            }
        }

        return $this->validate($data, $rules, $messages);
    }

    public function getErrors(): array  { return $this->errors; }
    public function resetErrorBag(): void { $this->errors = []; }
    public function resetError(string $field): void { unset($this->errors[$field]); }
}
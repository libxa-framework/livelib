<?php

declare(strict_types=1);

namespace Libxa\LiveLib;

use RuntimeException;

/**
 * Registry for LiveLib reactive components.
 *
 * Maps string aliases (used in @livelib directives) to fully-qualified
 * class names. Components in App\Components are discovered automatically
 * by LiveLibServiceProvider::boot().
 */
class ComponentRegistry
{
    /** @var array<string, string>  alias → FQCN */
    protected static array $components = [];

    // ── Registration ──────────────────────────────────────────────────────

    /**
     * Manually register an alias → class mapping.
     *
     * @param string $alias  Short name used in @livelib('MyCounter')
     * @param string $class  Fully-qualified class name
     */
    public static function register(string $alias, string $class): void
    {
        static::$components[$alias] = $class;
    }

    /**
     * Resolve an alias or FQCN to a concrete class name.
     *
     * @throws RuntimeException when the component cannot be found.
     */
    public static function getClass(string $alias): string
    {
        if (isset(static::$components[$alias])) {
            return static::$components[$alias];
        }

        // Allow passing the full class name directly
        if (class_exists($alias)) {
            return $alias;
        }

        throw new RuntimeException(
            "Reactive component [{$alias}] is not registered and no matching class was found. "
            . 'Did you forget to run ComponentRegistry::discover() or register it manually?'
        );
    }

    /**
     * Check whether an alias has been registered.
     */
    public static function has(string $alias): bool
    {
        return isset(static::$components[$alias]) || class_exists($alias);
    }

    /**
     * Return all registered aliases.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return static::$components;
    }

    /**
     * Clear all registered components (useful in tests).
     */
    public static function flush(): void
    {
        static::$components = [];
    }

    // ── Auto-discovery ────────────────────────────────────────────────────

    /**
     * Scan a directory for PHP files and register them under the given namespace.
     *
     * Supports one level of sub-directories so you can organise components
     * into sub-folders (e.g. App\Components\Forms\LoginForm → alias "LoginForm").
     *
     * @param string $directory  Absolute filesystem path to scan.
     * @param string $namespace  PHP namespace corresponding to that directory.
     * @param bool   $recursive  Also scan sub-directories.
     */
    public static function discover(
        string $directory,
        string $namespace,
        bool   $recursive = false
    ): void {
        if (! is_dir($directory)) {
            return;
        }

        /** @var string[] $files */
        $files = glob($directory . '/*.php') ?: [];

        foreach ($files as $file) {
            $className = pathinfo($file, PATHINFO_FILENAME);
            $fullClass = rtrim($namespace, '\\') . '\\' . $className;

            if (class_exists($fullClass)) {
                static::register($className, $fullClass);
            }
        }

        if ($recursive) {
            $subDirs = glob($directory . '/*', GLOB_ONLYDIR) ?: [];
            foreach ($subDirs as $subDir) {
                $subName = basename($subDir);
                static::discover(
                    $subDir,
                    rtrim($namespace, '\\') . '\\' . $subName,
                    true
                );
            }
        }
    }
}
<?php

declare(strict_types=1);

namespace Libxa\LiveLib;

use Libxa\Container\ServiceProvider;

/**
 * Service Provider for LibxaFrame LiveLib package.
 */
class LiveLibServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Nothing to bind in the container for now.
    }

    public function boot(): void
    {
        $this->publishAssets();
        $this->registerRoutes();
        $this->registerBladeDirectives();

        // Auto-discover components in App\Components (recursive)
        ComponentRegistry::discover(
            $this->app->appPath('Components'),
            'App\\Components',
            recursive: true,
        );
    }

    // ── Routes ────────────────────────────────────────────────────────────

    protected function registerRoutes(): void
    {
        /** @var \Libxa\Router\Router $router */
        $router = $this->app->make('router');

        $router->post(
            '/livelib/message',
            [\Libxa\LiveLib\Http\LiveLibController::class, 'handle']
        );

        $router->post(
            '/livelib/upload',
            [\Libxa\LiveLib\Http\LiveLibController::class, 'upload']
        );
    }

    // ── Assets ────────────────────────────────────────────────────────────

    protected function publishAssets(): void
    {
        $source  = __DIR__ . '/../resources/js/livelib.js';
        $destDir = $this->app->publicPath('vendor/livelib');
        $dest    = $destDir . '/livelib.js';

        if (! is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        if (file_exists($source)) {
            // Only copy when the source is newer to avoid unnecessary disk writes
            if (! file_exists($dest) || filemtime($source) > filemtime($dest)) {
                copy($source, $dest);
            }
        }
    }

    // ── Blade directives ─────────────────────────────────────────────────

    protected function registerBladeDirectives(): void
    {
        /** @var \Libxa\Blade\BladeEngine $blade */
        $blade    = $this->app->make('blade');
        $compiler = $blade->getCompiler();

        // ── @livelib('ComponentName', ['prop' => 'value']) ────────────────
        //
        // Uses a uniquely prefixed variable name (__ll_*) to avoid any risk
        // of collision with user template variables.
        //
        $compiler->directive('livelib', static function (?string $expression): string {
            if ($expression === null || trim($expression) === '') {
                return '';
            }

            // Split only on the first comma so array props work correctly
            $parts = explode(',', $expression, 2);
            $name  = trim($parts[0]);         // e.g. 'Counter' or Counter::class
            $props = isset($parts[1]) ? trim($parts[1]) : '[]';

            return <<<PHP
<?php
    \$__ll_class   = \\Libxa\\LiveLib\\ComponentRegistry::getClass({$name});
    \$__ll_id      = 'll-' . uniqid();
    \$__ll_inst    = new \$__ll_class();
    \$__ll_inst->id = \$__ll_id;

    \$__ll_props = {$props};
    \$__ll_props = is_array(\$__ll_props) ? \$__ll_props : [];
    \$__ll_inst->fill(\$__ll_props);
    \$__ll_inst->mount(\$__ll_props);

    \$__ll_dh = \\Libxa\\LiveLib\\Hydration\\Hydrator::dehydrate(\$__ll_inst);

    echo '<div'
       . ' data-ll-component="' . htmlspecialchars({$name}, ENT_QUOTES) . '"'
       . ' data-ll-id="'        . htmlspecialchars(\$__ll_id, ENT_QUOTES) . '"'
       . ' data-ll-state="'     . htmlspecialchars(json_encode(\$__ll_dh['state']), ENT_QUOTES) . '"'
       . ' data-ll-checksum="'  . htmlspecialchars(\$__ll_dh['checksum'], ENT_QUOTES) . '"'
       . '>';
    echo \$__ll_inst->render();
    echo '</div>';
?>
PHP;
        });

        // ── @livelibScripts ───────────────────────────────────────────────
        $compiler->directive('livelibScripts', function (): string {
            $endpoint = env('LIVELIB_ENDPOINT', '/livelib/message');
            $jsPath   = '/vendor/livelib/livelib.js';
            $token    = $this->app->has('session')
                ? $this->app->make('session')->token()
                : '';

            // The backslash in the CSS selector must be a literal single backslash
            // in the rendered HTML: [lib\:loading]
            $css = '[lib\\:loading]{display:none!important}';

            return "<style>{$css}</style>"
                . "<script src=\"{$jsPath}\"></script>"
                . "<script>"
                . "document.addEventListener('DOMContentLoaded',function(){"
                . "if(window.LiveLib){"
                . "window.LiveLib.init('{$endpoint}','{$token}');"
                . "}"
                . "});"
                . "</script>";
        });

        // ── @livelibStyles (optional standalone include) ──────────────────
        $compiler->directive('livelibStyles', function (): string {
            $css = '[lib\\:loading]{display:none!important}';
            return "<style>{$css}</style>";
        });
    }
}
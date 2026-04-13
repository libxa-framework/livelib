<?php

declare(strict_types=1);

namespace Libxa\LiveLib\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Libxa\Foundation\Application;

/**
 * Scaffolds a new LiveLib reactive component with its Blade view.
 *
 * Usage:
 *   php libxa livelib:make Counter
 *   php libxa livelib:make UploadForm --with-uploads
 */
class MakeComponentCommand extends Command
{
    protected static $defaultName = 'livelib:make';

    public function __construct(protected Application $app)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('livelib:make')
            ->setAliases(['livelib:component', 'make:livelib'])
            ->setDescription('Create a new LiveLib reactive component')
            ->addArgument('name', InputArgument::REQUIRED, 'Component class name (e.g. Counter, SearchBar)')
            ->addOption('with-uploads', null, InputOption::VALUE_NONE, 'Add the WithFileUploads trait');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name       = $input->getArgument('name');
        $uploads    = $input->getOption('with-uploads');

        // Normalise: PascalCase class name
        $className = str_replace(['-', '_', ' '], '', ucwords($name, '-_ '));

        // kebab-case for the Blade view file name
        $viewName  = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $className));

        $classPath = $this->app->appPath("Components/{$className}.php");
        $viewPath  = $this->app->resourcePath("views/components/live/{$viewName}.blade.php");

        $ok = true;

        if (file_exists($classPath)) {
            $output->writeln("<comment>Component already exists:</comment> {$classPath}");
        } else {
            $this->ensureDir(dirname($classPath));
            file_put_contents($classPath, $this->classStub($className, $viewName, $uploads));
            $output->writeln("<info>Component created:</info> {$classPath}");
        }

        if (file_exists($viewPath)) {
            $output->writeln("<comment>View already exists:</comment> {$viewPath}");
        } else {
            $this->ensureDir(dirname($viewPath));
            file_put_contents($viewPath, $this->viewStub($className, $uploads));
            $output->writeln("<info>View created:</info> {$viewPath}");
        }

        $output->writeln('');
        $output->writeln('Include it in any Blade template:');
        $output->writeln("  <comment>@livelib('{$className}')</comment>");
        $output->writeln('');
        $output->writeln('Add <comment>@livelibScripts</comment> before </body> if not already present.');

        return Command::SUCCESS;
    }

    // ── Stubs ─────────────────────────────────────────────────────────────

    private function classStub(string $class, string $view, bool $uploads): string
    {
        $trait = $uploads
            ? "\n    use \\Libxa\\LiveLib\\WithFileUploads;\n"
            : '';

        $uploadProp   = $uploads ? "\n    /** Holds the upload token after the user picks a file. */\n    public string \$photo = '';\n" : '';
        $mountExtras  = '';
        $methodExtras = $uploads ? $this->uploadMethodStub() : '';

        return <<<PHP
<?php

declare(strict_types=1);

namespace App\\Components;

use Libxa\\LiveLib\\ReactiveComponent;

class {$class} extends ReactiveComponent
{{$trait}
    // ── Public state (synced with the browser) ──────────────────────────
    public string \$message = 'Hello from LiveLib!';
    public int    \$count   = 0;{$uploadProp}

    // ── Lifecycle ────────────────────────────────────────────────────────

    public function mount(array \$props = []): void
    {
        // Called once on the initial page render.
        // Initialise state from \$props if needed.
    }

    // ── Methods (callable from lib:click / lib:submit) ───────────────────

    public function increment(): void
    {
        \$this->count++;
    }

    public function decrement(): void
    {
        \$this->count = max(0, \$this->count - 1);
    }

    public function save(): void
    {
        \$validated = \$this->validateState([
            'message' => 'required|min:2|max:255',
        ]);

        // … persist \$validated …

        \$this->dispatch('saved', ['message' => \$this->message]);
        \$this->message = '';
    }
{$methodExtras}
    // ── Render ────────────────────────────────────────────────────────────

    public function render(): string
    {
        return app('blade')->render('components.live.{$view}', [
            'message' => \$this->message,
            'count'   => \$this->count,
            'errors'  => \$this->errors,
        ]);
    }
}
PHP;
    }

    private function uploadMethodStub(): string
    {
        return <<<'PHP'

    public function uploadPhoto(): void
    {
        if (!$this->hasUploadedFile('photo')) {
            $this->errors['photo'] = ['Please select a file first.'];
            return;
        }

        // Validate the upload
        $file = $this->getUploadedFile('photo');
        // Optional: validate mime type / size manually here
        // $file->getMimeType(), $file->getSize()

        // Store the file and record the path
        $path = $this->storeUpload('photo', directory: 'photos', disk: 'public');

        // Clear the token so the input resets
        $this->photo = '';

        $this->dispatch('ll:success', ['message' => 'Photo uploaded: ' . $path]);
    }

PHP;
    }

    private function viewStub(string $class, bool $uploads): string
    {
        $uploadSection = $uploads ? <<<'HTML'

    <div class="mt-4">
        <label class="block text-sm font-medium text-gray-700">Upload photo</label>
        <input type="file"
               lib:model="photo"
               accept="image/*"
               class="mt-1 block w-full text-sm text-gray-500
                      file:mr-4 file:py-2 file:px-4 file:rounded
                      file:border-0 file:text-sm file:font-semibold
                      file:bg-indigo-50 file:text-indigo-700
                      hover:file:bg-indigo-100">
        @if(!empty($errors['photo']))
            <p class="mt-1 text-xs text-red-500">{{ $errors['photo'][0] }}</p>
        @endif

        <button lib:click="uploadPhoto"
                class="mt-2 px-4 py-2 bg-indigo-600 text-white rounded text-sm hover:bg-indigo-700">
            Upload
        </button>
    </div>
HTML
        : '';

        return <<<HTML
<div class="p-6 bg-white rounded-lg shadow border border-gray-100">

    {{-- Counter --}}
    <div class="flex items-center gap-4 mb-4">
        <button lib:click="decrement"
                class="w-8 h-8 rounded-full bg-gray-200 text-gray-700 font-bold hover:bg-gray-300">−</button>
        <span class="text-2xl font-semibold">{{ \$count }}</span>
        <button lib:click="increment"
                class="w-8 h-8 rounded-full bg-indigo-600 text-white font-bold hover:bg-indigo-700">+</button>
    </div>

    {{-- Input + save --}}
    <div class="mt-4">
        <label class="block text-sm font-medium text-gray-700">Message</label>
        <input type="text"
               lib:model="message"
               value="{{ \$message }}"
               class="mt-1 block w-full rounded-md border-gray-300 shadow-sm
                      focus:border-indigo-500 focus:ring-indigo-500 text-sm
                      @if(!empty(\$errors['message'])) border-red-500 @endif">
        @if(!empty(\$errors['message']))
            <p class="mt-1 text-xs text-red-500">{{ \$errors['message'][0] }}</p>
        @endif
    </div>

    <button lib:click="save"
            class="mt-3 px-4 py-2 bg-indigo-600 text-white rounded-md text-sm hover:bg-indigo-700">
        <span lib:loading.remove>Save</span>
        <span lib:loading>Saving…</span>
    </button>
{$uploadSection}
</div>
HTML;
    }

    private function ensureDir(string $path): void
    {
        if (! is_dir($path)) {
            mkdir($path, 0755, true);
        }
    }
}
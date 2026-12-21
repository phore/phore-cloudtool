<?php

namespace Phore\CloudTool;

use Psr\Log\LoggerInterface;
use RuntimeException;

class PhoreCloudTool
{
    private static $config;
    private $configOptions;
    private $templates;
    private $target;
    private $logger;
    private $state = [];
    private $changed = [];

    /**
     * Configure the CLI from --autoload, e.g. self::Config()->watchFiles = ['/data/app.yml'].
     * @see PhoreCloudToolConfig
     */
    public static function Config(): PhoreCloudToolConfig
    {
        return self::$config ?? (self::$config = new PhoreCloudToolConfig());
    }

    /**
     * Use a separate config per application or the shared CLI configuration.
     * Example: new PhoreCloudTool('/opt/etc', '/etc', phore_log()).
     * @see self::apply()
     */
    public function __construct(
        string $templateDir,
        string $targetDir,
        LoggerInterface $logger,
        ?PhoreCloudToolConfig $config = null
    ) {
        $this->templates = rtrim($templateDir, '/');
        $this->target = rtrim($targetDir, '/');
        $this->logger = $logger;
        $this->configOptions = $config ?? self::Config();
    }

    /**
     * Paths written this run, including files excluded from global reloads.
     * Example: foreach ($tool->getChangedFiles() as $path) { echo $path; }
     * @return string[]
     * @see self::apply()
     */
    public function getChangedFiles(): array
    {
        return $this->changed;
    }

    /**
     * Validate, render, install and run pending hooks under one exclusive lock.
     * Example: $changed = $tool->apply(true); // force the global hook
     * @return string[] Targets rewritten this run, empty on cache hits and pure retries.
     * @throws RuntimeException On lock, I/O or command failure. Callback exceptions propagate.
     * @see PhoreCloudToolConfig
     */
    public function apply(bool $force = false): array
    {
        $this->changed = [];
        $config = $this->configOptions;
        $lock = $config->lockFile ?? ($config->stateFile ? $config->stateFile . '.lock' : null);
        if ($lock === null) {
            return $this->run($force);
        }
        if ($lock === $config->stateFile) {
            throw new RuntimeException("Lock and state require distinct files: $lock");
        }

        // Close-on-exec verhindert, dass gestartete Dienste den Lock behalten.
        phore_file($lock)->createPath(0755);
        $handle = @fopen($lock, 'ce');
        if (!$handle) {
            throw new RuntimeException("Cannot open apply lock $lock");
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot acquire apply lock $lock");
            }
            return $this->run($force);
        } finally {
            fclose($handle);
        }
    }

    private function run(bool $force): array
    {
        clearstatcache();
        $config = $this->configOptions;
        $path = $config->stateFile;
        if ($path !== null) {
            $this->state = [];
            if (file_exists($path)) {
                $saved = file_get_contents($path);
                $state = json_decode((string) $saved, true);
                if (!is_array($state) || !isset($state['pending'], $state['reload'])
                    || !is_array($state['pending']) || !is_bool($state['reload'])
                    || (isset($state['applied']) && !is_array($state['outputs'] ?? null))) {
                    throw new RuntimeException("Invalid or unreadable apply state $path");
                }
                $this->state = $state;
            }
        }

        $started = microtime(true);
        $sources = $this->sources();
        $digest = $this->fingerprint($sources);
        if (!empty($this->state['reload']) || !empty($this->state['pending'])) {
            $this->logger->warning("Retrying pending actions for $this->target");
        }
        if (!$force && $config->watchFiles && ($this->state['applied'] ?? null) === $digest
            && $this->outputsMatch()) {
            $this->logger->debug("Inputs and targets unchanged for $this->templates");
            return [];
        }

        $this->logger->notice("Rendering $this->templates into $this->target");
        $this->hook('beforeRender', $config->beforeRender);
        $env = $config->environmentLoader === null ? [] : ($config->environmentLoader)();
        if (!is_array($env)) {
            throw new RuntimeException('environmentLoader must return an array');
        }

        // Erst alle Templates rendern. Ein Parserfehler lässt sämtliche Ziele unberührt.
        $files = [];
        $outputs = [];
        $pending = $this->state['pending'] ?? [];
        $reload = $force || ($this->state['reload'] ?? false);
        foreach ($sources as $source) {
            $target = $this->target . substr($source, strlen($this->templates));
            $file = new PhoreInputFile($source, $target, $env, $this->logger);
            $name = $file->target;
            if (isset($files[$name])) {
                throw new RuntimeException("Multiple templates target $name (including $source)");
            }
            $files[$name] = $file;
            $outputs[$name] = hash('sha256', $file->contents);
            if ($file->changed) {
                $reload = $reload || !$file->ignoreReload;
                if ($file->callback !== null) {
                    $pending[$name] = true;
                }
            }
        }

        // Offene Aktionen vor dem ersten Schreiben sichern, auch bei erzwungenem Reload.
        $this->assertStable($digest);
        $this->save(['pending' => $pending, 'reload' => $reload]);
        foreach ($files as $name => $file) {
            if ($file->changed) {
                phore_file($name)->createPath(0755)->set_contents($file->contents, atomic: true, ifChanged: true);
                $this->changed[] = $name;
            }
        }
        $this->hook('afterRender', $config->afterRender);
        $this->assertStable($digest);
        foreach ($pending as $name => $_) {
            if (isset($files[$name]->callback)) {
                $this->hook("onChange $name", $files[$name]->callback, $files[$name]);
            }
        }
        if ($reload) {
            $this->hook('onChange', $config->onChange);
        }
        $this->assertStable($digest);
        $this->save(['applied' => $digest, 'outputs' => $outputs, 'pending' => [], 'reload' => false]);
        $this->logger->notice(sprintf(
            'Applied %d templates to %s, %d changed in %.3fs',
            count($files), $this->target, count($this->changed), microtime(true) - $started
        ));
        return $this->changed;
    }

    private function save(array $state): void
    {
        $path = $this->configOptions->stateFile;
        if ($path !== null) {
            $json = json_encode($state);
            if ($json === false) {
                throw new RuntimeException("Cannot encode state $path: " . json_last_error_msg());
            }
            phore_file($path)->createPath(0700)->set_contents($json, atomic: true, ifChanged: true);
        }
        $this->state = $state;
    }

    private function sources(): array
    {
        $paths = [];
        $iterator = new \RecursiveDirectoryIterator($this->templates, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($iterator) as $entry) {
            if ($entry->isFile()) {
                $paths[] = $entry->getPathname();
            }
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    private function digest(string $path): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Cannot hash missing or unreadable file $path");
        }
        return $hash;
    }

    private function fingerprint(array $sources): string
    {
        $inputs = [];
        foreach (array_merge($sources, $this->configOptions->watchFiles) as $path) {
            $inputs[$path] = $this->digest($path);
        }
        return hash('sha256', serialize([$this->templates, $this->target, $inputs]));
    }

    private function assertStable(string $digest): void
    {
        clearstatcache();
        if ($this->fingerprint($this->sources()) !== $digest) {
            throw new RuntimeException("Inputs changed during apply of $this->templates; retry required");
        }
    }

    private function outputsMatch(): bool
    {
        foreach ($this->state['outputs'] as $path => $hash) {
            if (!is_file($path) || $this->digest($path) !== $hash) {
                return false;
            }
        }
        return true;
    }

    private function hook(string $phase, $action, ?PhoreInputFile $file = null): void
    {
        if ($action === null) {
            return;
        }
        $start = microtime(true);
        $this->logger->notice("Starting $phase for $this->target");
        if ($file === null && is_string($action)) {
            $process = proc_open($action, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
            $exit = is_resource($process) ? proc_close($process) : -1;
            if ($exit !== 0) {
                throw new RuntimeException("$phase failed for $this->target cwd=" . getcwd() . " exit=$exit", $exit);
            }
        } elseif ($action($file ?? $this) === false) {
            throw new RuntimeException("$phase returned false for $this->target");
        }
        $this->logger->notice(sprintf('Completed %s in %.3fs', $phase, microtime(true) - $start));
    }
}

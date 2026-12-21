<?php

namespace spec\Phore\CloudTool;

use Phore\CloudTool\PhoreCloudTool;
use Phore\CloudTool\PhoreCloudToolConfig;
use PhpSpec\ObjectBehavior;
use Psr\Log\NullLogger;
use RuntimeException;

class PhoreCloudToolSpec extends ObjectBehavior
{
    private $dir;
    private $config;
    private $source;
    private $target;

    public function let(): void
    {
        $this->dir = sys_get_temp_dir() . '/cloudtool-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/in');
        $this->source = $this->dir . '/in/app.php';
        $this->target = $this->dir . '/out/app';
        $this->config = new PhoreCloudToolConfig();
        $this->config->stateFile = $this->dir . '/state';
        $this->config->watchFiles = [$this->dir . '/input'];
        file_put_contents($this->dir . '/input', 'one');
        file_put_contents($this->source, 'hello');
        $this->beConstructedWith(
            $this->dir . '/in', $this->dir . '/out', new NullLogger(), $this->config
        );
    }

    public function letGo(): void
    {
        $items = new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($items, \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    public function it_defaults_to_five_seconds_and_only_replaces_changed_targets(): void
    {
        if ($this->config->watchInterval !== 5) {
            throw new RuntimeException('Unexpected default watch interval');
        }
        $this->config->watchFiles = [];
        $this->apply()->shouldReturn([$this->target]);
        $inode = fileinode($this->target);
        $this->apply()->shouldReturn([]);
        clearstatcache();
        if (fileinode($this->target) !== $inode || (fileperms($this->config->stateFile) & 0077) !== 0) {
            throw new RuntimeException('Unchanged target rewritten or non-private journal');
        }
        file_put_contents($this->source, 'updated');
        $this->apply()->shouldReturn([$this->target]);
        clearstatcache();
        if (fileinode($this->target) === $inode || file_get_contents($this->target) !== 'updated') {
            throw new RuntimeException('Expected an atomic target replacement');
        }
    }

    public function it_orders_hooks_and_skips_unchanged_inputs_until_forced(): void
    {
        $events = [];
        foreach (['beforeRender', 'afterRender', 'onChange'] as $name) {
            $this->config->$name = static function () use (&$events, $name) {
                $events[] = $name;
            };
        }
        $this->apply()->shouldReturn([$this->target]);
        $this->apply()->shouldReturn([]);
        $this->apply(true)->shouldReturn([]);
        $order = ['beforeRender', 'afterRender', 'onChange'];
        if ($events !== array_merge($order, $order)) {
            throw new RuntimeException('Unexpected hooks: ' . implode(',', $events));
        }
    }

    public function it_reloads_the_environment_and_repairs_target_drift(): void
    {
        $input = $this->dir . '/input';
        $this->config->environmentLoader = static function () use ($input) {
            return ['name' => file_get_contents($input)];
        };
        file_put_contents($this->source, '<?php echo $environment["name"];');
        $this->apply()->shouldReturn([$this->target]);
        file_put_contents($input, 'two');
        $this->apply()->shouldReturn([$this->target]);
        chmod($this->target, 0600);
        file_put_contents($this->target, 'manual edit');
        $this->apply()->shouldReturn([$this->target]);
        if (file_get_contents($this->target) !== 'two' || (fileperms($this->target) & 0777) !== 0600) {
            throw new RuntimeException('Wrong rendered content or permissions');
        }
    }

    public function it_retries_failed_commands_across_process_boundaries_without_rewriting(): void
    {
        $this->config->onChange = 'exit 23';
        $this->shouldThrow(RuntimeException::class)->during('apply');
        $this->getChangedFiles()->shouldReturn([$this->target]);
        $next = new PhoreCloudTool(
            $this->dir . '/in', $this->dir . '/out', new NullLogger(), $this->config
        );
        $this->config->onChange = 'echo done >> ' . escapeshellarg($this->dir . '/log');
        if ($next->apply() !== [] || $next->apply() !== []
            || file_get_contents($this->dir . '/log') !== "done\n") {
            throw new RuntimeException('Expected exactly one pending reload');
        }
    }

    public function it_rejects_bad_inputs_before_writes(): void
    {
        $this->config->beforeRender = static function () {
            return false;
        };
        $this->shouldThrow(RuntimeException::class)->during('apply');
        if (file_exists($this->target)) {
            throw new RuntimeException('Wrote target despite invalid inputs');
        }
    }

    public function it_retries_after_failed_validation_before_reloading(): void
    {
        $this->config->afterRender = 'exit 7';
        $this->config->onChange = 'touch ' . escapeshellarg($this->dir . '/done');
        $this->shouldThrow(RuntimeException::class)->during('apply');
        if (file_exists($this->dir . '/done')) {
            throw new RuntimeException('Reloaded invalid output');
        }
        $this->config->afterRender = null;
        $this->apply()->shouldReturn([]);
        if (!file_exists($this->dir . '/done')) {
            throw new RuntimeException('Lost pending reload');
        }
    }

    public function it_preserves_outputs_and_buffer_depth_when_a_later_template_fails(): void
    {
        $this->apply();
        file_put_contents($this->source, 'changed');
        file_put_contents($this->dir . '/in/z.php', '<?php throw new \Exception("bad");');
        $depth = ob_get_level();
        $this->shouldThrow(RuntimeException::class)->during('apply');
        if (ob_get_level() !== $depth || file_get_contents($this->target) !== 'hello') {
            throw new RuntimeException('Leaked output buffer or partial update');
        }
    }

    public function it_rejects_inputs_changed_during_rendering(): void
    {
        $input = $this->dir . '/input';
        $this->config->beforeRender = static function () use ($input) {
            file_put_contents($input, 'changed');
        };
        $this->shouldThrow(RuntimeException::class)->during('apply');
        $this->config->beforeRender = null;
        $this->apply()->shouldReturn([$this->target]);
    }

    public function it_holds_the_lock_through_hooks_and_releases_it_on_error(): void
    {
        $path = $this->config->lockFile = $this->dir . '/custom.lock';
        $blocked = false;
        $this->config->afterRender = static function () use ($path, &$blocked) {
            $probe = fopen($path, 'c');
            $blocked = !flock($probe, LOCK_EX | LOCK_NB);
            fclose($probe);
            return false;
        };
        $this->shouldThrow(RuntimeException::class)->during('apply');
        $probe = fopen($path, 'c');
        if (!$blocked || !flock($probe, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Unexpected lock lifetime');
        }
        fclose($probe);
    }

    public function it_honours_per_template_callbacks_and_reload_exclusions(): void
    {
        file_put_contents($this->source, <<<'PHP'
<?php
\Phore\CloudTool\CloudToolTemplate::Get()->ignoreGlobalChangeAction()
    ->setOnChangeAction(static function ($file) {
        touch($file->target . '.done');
    });
echo 'local';
PHP
        );
        $this->config->onChange = 'exit 42';
        $this->apply()->shouldReturn([$this->target]);
        if (!file_exists($this->target . '.done')) {
            throw new RuntimeException('Missing per-file callback');
        }
    }

    public function it_runs_the_cli_with_bootstrap_text_templates_and_forced_reload(): void
    {
        file_put_contents($this->dir . '/in/port.conf', "port=8080\n");
        file_put_contents($this->dir . '/bootstrap.php', <<<'PHP'
<?php
$config = \Phore\CloudTool\PhoreCloudTool::Config();
$config->stateFile = __DIR__ . '/state';
$config->watchFiles = [__FILE__];
$config->onChange = static function () {
    file_put_contents(__DIR__ . '/reloads', 'x', FILE_APPEND);
};
PHP
        );
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/bin/cloudtool')
            . ' --tpldir ' . escapeshellarg($this->dir . '/in')
            . ' --target ' . escapeshellarg($this->dir . '/out')
            . ' --autoload ' . escapeshellarg($this->dir . '/bootstrap.php');
        foreach (['', '', ' --force'] as $flags) {
            $lines = [];
            exec($command . $flags . ' 2>&1', $lines, $code);
            if ($code !== 0) {
                throw new RuntimeException("CLI failed ($code): " . implode("\n", $lines));
            }
        }
        if (file_get_contents($this->dir . '/reloads') !== 'xx'
            || trim(file_get_contents($this->dir . '/out/port.conf')) !== 'port=8080') {
            throw new RuntimeException('Unexpected CLI reload count or plain template output');
        }
    }
}

# CloudTool

Render trusted container templates, validate the installed files and reload
services. Requires PHP CLI 8.5+, ext-yaml and Composer. Run `composer install` in this
checkout and `composer test` to run PhpSpec.

## 1. Render a directory

From the repository root:

```sh
mkdir -p example/in
printf '%s\n' 'port=8080' > example/in/server.conf
echo 'host=<?= getenv("SERVER_NAME") ?>' > example/in/host.conf.php
SERVER_NAME=example.org php bin/cloudtool --tpldir example/in --target example/out
cat example/out/host.conf
# host=example.org
```

In an installed project use `vendor/bin/cloudtool`. Subdirectories are mirrored.
PHP templates execute with `$environment` in scope and lose their final
`.php` suffix. Other files use TextTemplate with `{{` and `}}` delimiters,
for example `{{load env="USER"}}`. Only changed files are replaced.
Removing a template does not delete the installed file.

## 2. Load configuration and validate changes

Continue the example with `echo api.example.org > example/hostname`.
Replace the contents of `example/in/host.conf.php` with:

```php
host=<?= $environment['host'] ?>
```

Create `example/bootstrap.php`:

```php
<?php

use Phore\CloudTool\PhoreCloudTool;

$config = PhoreCloudTool::Config();
$input = __DIR__ . '/hostname';
$config->watchFiles = [$input, __FILE__];
$config->stateFile = __DIR__ . '/run/app.json';
$config->beforeRender = static function () use ($input) {
    return trim(file_get_contents($input)) !== '';
};
$config->environmentLoader = static function () use ($input) {
    return ['host' => trim(file_get_contents($input))];
};
$config->afterRender = 'grep -q "^host=." example/out/host.conf';
$config->onChange = static function (PhoreCloudTool $tool) {
    echo 'Reload requested: ' . implode(', ', $tool->getChangedFiles()) . PHP_EOL;
};
```

```sh
php bin/cloudtool --tpldir example/in --target example/out --autoload example/bootstrap.php
# host.conf now contains host=api.example.org. The reload callback runs.
```

Repeat the command to skip unchanged inputs. In a container replace the
example callback with an idempotent restart command, e.g.
`$config->onChange = '/opt/scripts/restart-services.sh';`.

## 3. Apply and retry

| Setting | Behaviour |
| --- | --- |
| `lockFile` | Blocking exclusive lock around the entire run. Defaults to `stateFile.lock` if state is configured. |
| `stateFile` | JSON journal shared across invocations. Without it pending work lives only on the current instance. |
| `watchFiles` | Additional required input paths. A nonempty list enables skipping when input, template and output hashes match the last success. |
| `watchInterval` | Positive integer seconds between watch attempts, default 5. |
| `beforeRender` | Validate input before calling `environmentLoader`, which returns an array. |
| `afterRender` | Validate installed outputs before running file callbacks or reloading. |
| `onChange` | Run after eligible changes, a pending reload or `--force`. |

Hooks take a trusted shell command string or a callable receiving the tool.
Return false, throw or exit nonzero to fail. Commands inherit standard streams.
Keep diagnostics free of secrets. Bootstrap runs once per process. Read dynamic
inputs inside the loader. Include all external file dependencies in
`watchFiles`. Environment changes require a fresh process and forced run
when caching is enabled. Leave the list empty for unconditional rendering.

CloudTool renders everything in memory first, journals pending actions, then
replaces each changed file by rename, preserving existing owner, group and
basic permissions. CloudTool uses phore/filesystem ^1.2.0 for atomic writes.
New files start at 0600 or stricter. Pre-create targets with the desired
owner and permissions for services running as another user. Use regular files in trusted
directories. Symlink targets are unsupported. ACLs, extended attributes and
hard links are not preserved. Keep the journal and lock outside both trees
in a private writable directory unique to the deployment.

**No multi-file rollback.** Invalid installed files can remain after a failed
check. Only successful runs with stable inputs are marked applied. The next
attempt revalidates and replays pending actions even if no bytes change.
Hooks may run more than once. Do not rely on a nonempty changed list for
retries. Use `--force` on startup if services must start with identical files.

## 4. CLI and PHP

| Option | Purpose |
| --- | --- |
| `--tpldir DIR --target DIR` | Required template and output directories |
| `--autoload FILE` | Load trusted PHP configuration |
| `--onchange CMD` | Override the global hook |
| `--force` | Render and trigger global hook until first success |
| `--watch` | Run immediately, then wait 5 seconds after each attempt by default. Only changed targets are rewritten. |
| `--debug`, `-s` | Per-file logging or errors only. Debug wins. |
| `-h`, `--help` | Print usage |

One-shot runs exit zero on success, nonzero on failure. Hook command exit
codes from 1 through 255 propagate. With Composer autoloading active, use
the same bootstrap from PHP:

```php
require 'example/bootstrap.php';
$tool = new Phore\CloudTool\PhoreCloudTool('example/in', 'example/out', phore_log());
$paths = $tool->apply(true); // [] if all files already matched
```

Inside a PHP template, `Phore\CloudTool\CloudToolTemplate::Get()` exposes
`getEnvironment()`, `getTargetFile()`, `setTargetFile($path)`,
`ignoreGlobalChangeAction()` and `setOnChangeAction($callback)`. The callback
receives the rendered file with its `target` path after validation.

### Migration from 1.x

Replace `parseRecursive()` and `isFileModified()` with `apply()` and its
returned target paths. Move `setEnvironment()` data into `environmentLoader`.
Rename `watchSleepInval` to `watchInterval`. Per-file actions now run after
all outputs are installed and validated. Review file permissions and paths
before switching to atomic replacement.

<?php

namespace Phore\CloudTool;

use Psr\Log\LoggerInterface;

/** @internal Rendered output and its template-specific actions. */
class PhoreInputFile
{
    public $target;
    public $contents;
    public $callback;
    public $ignoreReload;
    public $changed;

    public function __construct(string $source, string $target, array $environment, LoggerInterface $logger)
    {
        $php = substr($source, -4) === '.php';
        $parser = $php ? new PhorePhpTemplateParser() : new PhoreCloudToolParser('', $logger);
        CloudToolTemplate::__Reset($environment, phore_file($php ? substr($target, 0, -4) : $target));
        $this->contents = $parser->parseFile(phore_file($source), $environment);
        $status = CloudToolTemplate::Get()->__getStatus();
        $this->target = (string) $status['target_file'];
        $this->callback = $status['on_file_change_action'];
        $this->ignoreReload = $status['ignore_global_reload'];
        $this->changed = !is_file($this->target)
            || AtomicFile::digest($this->target) !== hash('sha256', $this->contents);
        $result = $this->changed ? 'changed' : 'unchanged';
        $logger->debug("Rendered $source -> $this->target ($result)");
    }
}

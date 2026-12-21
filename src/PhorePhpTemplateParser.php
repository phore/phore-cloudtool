<?php

namespace Phore\CloudTool;

use Phore\FileSystem\PhoreFile;

class PhorePhpTemplateParser
{
    /** @internal Execute a trusted PHP template with $environment in scope. */
    public function parseFile(PhoreFile $inputFile, $environment): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            require (string) $inputFile;
            return ob_get_contents();
        } catch (\Throwable $error) {
            throw new \RuntimeException(
                "Rendering $inputFile failed at {$error->getFile()}:{$error->getLine()}",
                0,
                $error
            );
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}

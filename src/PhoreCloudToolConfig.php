<?php

namespace Phore\CloudTool;

class PhoreCloudToolConfig
{
    /** @var callable|null Returns the template environment once per render. */
    public $environmentLoader;

    /** @var string[] Additional input paths. Set with stateFile to skip unchanged runs. */
    public $watchFiles = [];

    /** @var string|null Private JSON journal, outside the template and target trees. */
    public $stateFile;

    /** @var string|null Defaults to stateFile + ".lock" when persistence is enabled. */
    public $lockFile;

    /** @var callable|string|null Validate inputs before loading the environment. */
    public $beforeRender;

    /** @var callable|string|null Validate installed files before change actions. */
    public $afterRender;

    /** @var callable|string|null Apply changes after successful validation. */
    public $onChange;

    /** @var int Poll interval in seconds. */
    public $watchInterval = 2;
}

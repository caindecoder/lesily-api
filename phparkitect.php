<?php

use Arkitect\CLI\Config;
use Conventions\Arkitect\LesilyArchitecture;

return static function (Config $config): void {
    $config->add(LesilyArchitecture::classSet(__DIR__.'/app'), ...LesilyArchitecture::rules('App', LesilyArchitecture::MODULES));
};

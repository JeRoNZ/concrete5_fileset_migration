<?php

namespace Concrete\Package\Fileset;

use Concrete\Core\Package\Package;
use Fileset\Console\Command\ImportFilesetsCommand;

class Controller extends Package
{
    protected $pkgHandle = 'fileset';
    protected $appVersionRequired = '9.0.0';
    protected $pkgVersion = '0.1';

    protected $pkgAutoloaderRegistries = [
        'src' => '\Fileset',
    ];

    public function getPackageName()
    {
        return t('Fileset');
    }

    public function getPackageDescription()
    {
        return t('File set migration');
    }

    public function on_start()
    {
        if ($this->app->isRunThroughCommandLineInterface()) {
            try {
                $console = $this->app->make('console');
                $console->add(new ImportFilesetsCommand());
            } catch (\Exception $e) {
            }
        }
    }
}

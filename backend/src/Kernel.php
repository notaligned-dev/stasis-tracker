<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        configureContainer as private configureApplication;
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $this->configureApplication($container);
        $container->import($this->getConfigDir().'/database/'.$this->databaseDriver().'.yaml');
    }

    protected function getContainerClass(): string
    {
        // Keep compiled containers separate when the same release is prepared for both drivers.
        return parent::getContainerClass().'_'.$this->databaseDriver();
    }

    private function databaseDriver(): string
    {
        $driver = $_SERVER['STASIS_DB_DRIVER'] ?? $_ENV['STASIS_DB_DRIVER'] ?? (getenv('STASIS_DB_DRIVER') ?: 'pgsql');
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new \InvalidArgumentException('STASIS_DB_DRIVER must be pgsql or mysql.');
        }

        return $driver;
    }
}

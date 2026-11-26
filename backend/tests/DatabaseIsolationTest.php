<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DatabaseIsolationTest extends KernelTestCase
{
    public function testDoctrineUsesTheDedicatedTestDatabase(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);
        $identity = $connection->fetchNumeric('SELECT current_database(), current_user');

        self::assertSame(['stasis_test', 'stasis_test'], $identity);
    }
}

<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Enum;

use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

class EnvironmentTest extends TestCase
{
    public function test_production_uses_the_production_directory_and_openpeppol_sml_zone(): void
    {
        $environment = Environment::production();

        $this->assertSame('https://directory.peppol.eu', $environment->peppolDirectoryUrl());
        $this->assertSame('participant.sml.prod.tech.peppol.org.', $environment->peppolSmlDnsZoneName());
    }

    public function test_testing_uses_the_test_directory_and_openpeppol_sml_zone(): void
    {
        $environment = Environment::testing();

        $this->assertSame('https://test-directory.peppol.eu', $environment->peppolDirectoryUrl());
        $this->assertSame('participant.sml.test.tech.peppol.org.', $environment->peppolSmlDnsZoneName());
    }

    public function test_the_constants_keep_their_values(): void
    {
        $this->assertSame('production', Environment::Production);
        $this->assertSame('testing', Environment::Testing);
    }
}

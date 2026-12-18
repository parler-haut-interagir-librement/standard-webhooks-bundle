<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Phil\SecretsRotationBundle\PhilSecretsRotationBundle;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

return [
    FrameworkBundle::class => ['all' => true],
    DoctrineBundle::class => ['all' => true],
    PhilSecretsRotationBundle::class => ['all' => true],
    PhilStandardWebhooksBundle::class => ['all' => true],
];

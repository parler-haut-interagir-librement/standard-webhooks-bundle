<?php

declare(strict_types=1);

/*
 * What phil/dev-tools reads of this package: its paths and its exceptions to the shared configurations.
 */
return [
    'paths' => ['src', 'tests'],
    'phpstan' => [
        // La dette de phil/dev-tools v2 : ce que ses règles relèvent et qui reste à corriger.
        'ignoreErrors' => [
            // à corriger : API interne de Doctrine à remplacer par une API publique.
            [
                'identifier' => 'method.internal',
                'path' => 'tests/Unit/Infrastructure/DoctrineTest.php',
                'count' => 2,
            ],
            // à corriger : API interne de Doctrine à remplacer par une API publique.
            [
                'identifier' => 'new.internalClass',
                'path' => 'tests/Unit/PhilStandardWebhooksBundleTest.php',
                'count' => 1,
            ],
            // à corriger : constructeur d’exception restreint sous le constructeur public d’Exception, à revoir avec les constructeurs nommés.
            [
                'identifier' => 'symplify.parentMethodVisibilityOverride',
                'path' => 'src/Infrastructure/Http/DeliveryFailed.php',
                'count' => 1,
            ],
            // à corriger : déplacer les exceptions dans un espace de noms Exception (rupture de l’API publique).
            [
                'identifier' => 'symplify.requireExceptionNamespace',
                'path' => 'src/Infrastructure/Http/DeliveryFailed.php',
                'count' => 1,
            ],
        ],
    ],
    'infection' => [
        'mutators' => [
            // The webhook_transport option is a boolean: `true !== $enabled && !interface_exists(...)` and `true === $enabled
            // && !interface_exists(...)` differ only where symfony/webhook is absent, which the suite, that requires it,
            // never reaches; the other mutants of the line are killed.
            'Identical' => [
                'ignoreSourceCodeByRegex' => ['->ifTrue\\(static fn \\(mixed \\$enabled\\): bool => true === \\$enabled && !interface_exists\\(.*'],
            ],
            // signing_key_ring is refused without phil/secrets-rotation-bundle, which the suite requires: the mutants of
            // the check differ only where KeyRings does not exist; the other mutants of the line are killed.
            'NotIdentical' => [
                'ignoreSourceCodeByRegex' => ['->ifTrue\\(static fn \\(mixed \\$secret\\): bool => null !== \\$secret && !class_exists\\(KeyRings::class\\)\\)'],
            ],
            'LogicalAndAllSubExprNegation' => [
                'ignoreSourceCodeByRegex' => ['->ifTrue\\(static fn \\(mixed \\$secret\\): bool => null !== \\$secret && !class_exists\\(KeyRings::class\\)\\)'],
            ],
            // A declared length of digits alone is compared to the limit: PHP compares a numeric string to an integer
            // by value, so the cast changes no outcome.
            'CastInt' => [
                'ignoreSourceCodeByRegex' => [
                    'if \\(null !== \\$length && 1 === preg_match\\(.*\\) && \\(int\\) \\$length > \\$this->maxBodyBytes\\) \\{',
                ],
            ],
        ],
    ],
    // The package is released from its own repository: its CHANGELOG uses every section.
    'docs' => ['public' => true],
];
